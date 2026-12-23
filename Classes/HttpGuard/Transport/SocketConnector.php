<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use Netresearch\HttpGuard\ConnectionPolicyContext;
use Netresearch\HttpGuard\ConnectionProfile;
use Netresearch\HttpGuard\GuardedSocket;
use Netresearch\HttpGuard\NativeOperation;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\HttpGuard\PinnedConnectionPlan;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;

/**
 * Opens the TCP connection of a bound tcp, tls, ssh or sftp profile.
 *
 * Enforcing mode connects to the approved IP literals only, so the operating system resolves
 * nothing, and it accepts the stream only when the connected peer is the literal it dialled.
 * A tls profile is handshaken here and verified against the configured host name in every mode.
 */
final readonly class SocketConnector
{
    public function __construct(private PolicyEngine $engine, private PolicyRegistry $registry) {}

    public function connect(ConnectionPolicyContext $context, int $connectTimeoutMs = 10000): GuardedSocket
    {
        $mode = $context->mode;
        try {
            $profile = $this->registry->issuedConnectionProfile($context);
            if (!$profile instanceof ConnectionProfile) {
                throw new PolicyException('grant_invalid');
            }
            if (!in_array($profile->scheme, ConnectionProfile::SOCKET_SCHEMES, true)) {
                throw new PolicyException('endpoint_mismatch');
            }
            if ($connectTimeoutMs < 1 || $connectTimeoutMs > 600000) {
                throw new PolicyException('option_forbidden');
            }
            ConnectionRuntime::assertSocketSupported($profile->scheme === 'tls');
            if ($mode === 'enforce' && ConnectionRuntime::processProxyNames() !== []) {
                throw new PolicyException('proxy_unsupported');
            }
        } catch (PolicyException $error) {
            $this->refuse($context, $error);
        }
        $plan = null;
        if ($mode === 'enforce') {
            $plan = $this->engine->planConnection($context);
        } elseif ($mode === 'observe') {
            $this->engine->evaluateConnection($context);
            if (ConnectionRuntime::processProxyNames() !== []) {
                $this->engine->reportConnectionDiagnostic($context, 'unverifiable', 'proxy_unsupported');
            }
        }
        $deadline = hrtime(true) + $connectTimeoutMs * 1000000;
        // Without a plan the mode does not pin: the configured host is dialled by name.
        foreach ($plan instanceof PinnedConnectionPlan ? $plan->addresses : [$profile->host] as $candidate) {
            $remaining = ($deadline - hrtime(true)) / 1000000000;
            if ($remaining <= 0) {
                throw new OutboundConnectionException('timeout');
            }
            if ($plan instanceof PinnedConnectionPlan) {
                try {
                    $this->engine->assertCurrentConnection($plan, $context);
                } catch (PolicyException $error) {
                    $this->refuse($context, $error);
                }
            }
            $stream = $this->dial($candidate, $profile, $remaining);
            if ($stream === null) {
                continue;
            }
            $peer = $this->peer($stream);
            if ($plan instanceof PinnedConnectionPlan && ($peer === null || $peer[1] !== $profile->port || !ConnectionRuntime::addressIn($peer[0], [$candidate]))) {
                NativeOperation::attempt(static fn (): bool => fclose($stream));
                $this->refuse($context, new PolicyException('transport_unsupported'));
            }
            if ($profile->scheme === 'tls' && !$this->handshake($stream)) {
                NativeOperation::attempt(static fn (): bool => fclose($stream));
                // The handshake has the time budget of the dial; a silent server exhausts it.
                throw new OutboundConnectionException(hrtime(true) >= $deadline ? 'timeout' : 'tls_failed');
            }

            return new GuardedSocket(
                $stream,
                $profile->id,
                $profile->scheme,
                $profile->host,
                $profile->port,
                $peer[0] ?? '',
                $plan instanceof PinnedConnectionPlan,
                $profile->scheme === 'tls',
                $profile->hostPublicKeys,
            );
        }
        throw new OutboundConnectionException((($deadline - hrtime(true)) <= 0) ? 'timeout' : 'connect_failed');
    }

    /** @return resource|null */
    private function dial(string $candidate, ConnectionProfile $profile, float $timeout)
    {
        $options = ['socket' => ['tcp_nodelay' => true]];
        if ($profile->scheme === 'tls') {
            $options['ssl'] = [
                'peer_name'           => $profile->host,
                'verify_peer'         => true,
                'verify_peer_name'    => true,
                'allow_self_signed'   => false,
                'SNI_enabled'         => $profile->literalIp() === null,
                'disable_compression' => true,
                'capture_peer_cert'   => false,
                'crypto_method'       => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ];
            if ($profile->caFile !== null) {
                $options['ssl']['cafile'] = $profile->caFile;
            }
        }
        $address = 'tcp://' . (str_contains($candidate, ':') ? '[' . $candidate . ']' : $candidate) . ':' . $profile->port;
        $stream  = NativeOperation::attempt(
            static fn () => stream_socket_client($address, $errorNumber, $errorText, $timeout, STREAM_CLIENT_CONNECT, stream_context_create($options)),
        );

        return is_resource($stream) ? $stream : null;
    }

    /**
     * @param resource $stream
     *
     * @return array{string,int}|null Peer address literal and port
     */
    private function peer($stream): ?array
    {
        $name = NativeOperation::attempt(static fn () => stream_socket_get_name($stream, true));
        if (!is_string($name) || preg_match('/^\[?([0-9A-Fa-f:.]+)\]?:([0-9]{1,5})$/D', $name, $parts) !== 1) {
            return null;
        }

        return [$parts[1], (int) $parts[2]];
    }

    /** @param resource $stream */
    private function handshake($stream): bool
    {
        return NativeOperation::attempt(
            static fn () => stream_set_blocking($stream, true) && stream_socket_enable_crypto(
                $stream,
                true,
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ) === true,
        ) === true;
    }

    private function refuse(ConnectionPolicyContext $context, PolicyException $error): never
    {
        if ($context->mode !== 'disabled') {
            $this->engine->reportConnectionDiagnostic($context, 'deny', $error->reasonCode());
        }
        throw $error;
    }
}
