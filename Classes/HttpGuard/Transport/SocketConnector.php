<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use Closure;
use Netresearch\HttpGuard\ConnectionPolicyContext;
use Netresearch\HttpGuard\ConnectionProfile;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\GuardedSocket;
use Netresearch\HttpGuard\NativeOperation;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\HttpGuard\PinnedConnectionPlan;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\SshHostKey;
use OpenSSLCertificate;
use SensitiveParameter;
use Throwable;

/**
 * Opens the TCP connection of a bound tcp, tls, ssh or sftp profile.
 *
 * Enforcing mode connects to the approved IP literals only, so the operating system resolves
 * nothing, and it accepts the stream only when the connected peer is the literal it dialled.
 * A tls profile is handshaken here and verified against the configured host name in every mode.
 * For an ssh or sftp profile the caller's SSH library runs its key exchange on the stream before
 * the socket is handed out, and the server key it reports must be pinned in the profile, in every
 * mode. There is no path that returns the stream of such a profile without that comparison.
 *
 * @internal
 */
final readonly class SocketConnector
{
    public function __construct(private PolicyEngine $engine, private PolicyRegistry $registry) {}

    /**
     * @param (Closure(resource):mixed)|null $keyExchange Runs the SSH key exchange on the stream and returns the server
     *                                                    public key. Needed for ssh and sftp, refused for tcp and tls.
     */
    public function connect(ConnectionPolicyContext $context, int $connectTimeoutMs, #[SensitiveParameter] ?Closure $keyExchange): GuardedSocket
    {
        $mode          = $context->mode;
        $correlationId = DecisionEvent::newCorrelationId();
        try {
            $profile = $this->registry->issuedConnectionProfile($context);
            if (!$profile instanceof ConnectionProfile) {
                throw new PolicyException('grant_invalid');
            }
            // An SSH profile is served with a key exchange only, every other profile without one.
            if (!in_array($profile->scheme, ConnectionProfile::SOCKET_SCHEMES, true) || in_array($profile->scheme, ConnectionProfile::SSH_SCHEMES, true) !== $keyExchange instanceof Closure) {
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
            $this->refuse($context, $error, $correlationId);
        }
        $plan = null;
        if ($mode === 'enforce') {
            $plan = $this->engine->planConnection($context, $correlationId);
        } elseif ($mode === 'observe') {
            $this->engine->evaluateConnection($context, correlationId: $correlationId);
            if (ConnectionRuntime::processProxyNames() !== []) {
                $this->engine->reportConnectionDiagnostic($context, 'unverifiable', 'proxy_unsupported', correlationId: $correlationId);
            }
        }
        $deadline = ConnectionRuntime::deadline(hrtime(true), $connectTimeoutMs);
        // Without a plan the mode does not pin: the configured host is dialled by name.
        $candidates = $plan instanceof PinnedConnectionPlan ? $plan->addresses : [$profile->host];
        $left       = count($candidates);
        foreach ($candidates as $candidate) {
            $now       = hrtime(true);
            $remaining = ConnectionRuntime::secondsLeft($deadline, $now);
            if ($remaining === null) {
                throw new OutboundConnectionException('timeout');
            }
            if ($plan instanceof PinnedConnectionPlan) {
                try {
                    $this->engine->assertCurrentConnection($plan, $context);
                } catch (PolicyException $error) {
                    $this->refuse($context, $error, $correlationId);
                }
            }
            // An address that does not answer must not use up the time of the addresses after it:
            // each attempt has an equal share of the time that is left, the last one all of it.
            $share  = $remaining / $left--;
            $stream = $this->dial($candidate, $profile, $share);
            if ($stream === null) {
                continue;
            }
            $connected = hrtime(true);
            $peer      = $this->peer($stream);
            if ($plan instanceof PinnedConnectionPlan && ($peer === null || $peer[1] !== $profile->port || !ConnectionRuntime::addressIn($peer[0], [$candidate]))) {
                $this->close($stream);
                $this->refuse($context, new PolicyException('transport_unsupported'), $correlationId);
            }
            if ($profile->scheme === 'tls' && !$this->handshake($stream, $profile)) {
                $this->close($stream);
                // The handshake has the share of its attempt again, counted from the established connection;
                // a silent server exhausts it, a refused certificate ends it early.
                throw new OutboundConnectionException(ConnectionRuntime::spent($connected + (int) ($share * 1e9), hrtime(true)) ? 'timeout' : 'tls_failed');
            }
            // No socket of an SSH profile exists before its server key was found among the pinned keys.
            $hostKey = $keyExchange instanceof Closure ? $this->hostKey($stream, $profile, $keyExchange, $context, $correlationId) : null;

            return new GuardedSocket(
                $stream,
                $profile->id,
                $profile->scheme,
                $profile->host,
                $profile->port,
                $peer[0] ?? '',
                $plan instanceof PinnedConnectionPlan,
                $profile->scheme === 'tls',
                $hostKey?->fingerprint(),
            );
        }
        throw new OutboundConnectionException(ConnectionRuntime::spent($deadline, hrtime(true)) ? 'timeout' : 'connect_failed');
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
                // The names of the certificate are checked once more after the handshake.
                'capture_peer_cert' => true,
            ];
            if ($profile->caFile !== null) {
                $options['ssl']['cafile'] = $profile->caFile;
            }
        }
        $address = ConnectionRuntime::socketAddress($candidate, $profile->port);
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

        return is_string($name) ? ConnectionRuntime::socketName($name) : null;
    }

    /** @param resource $stream */
    private function handshake($stream, ConnectionProfile $profile): bool
    {
        $verified = NativeOperation::attempt(
            static fn () => stream_set_blocking($stream, true) && stream_socket_enable_crypto(
                $stream,
                true,
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ) === true,
        ) === true;
        if (!$verified) {
            return false;
        }
        // PHP also accepts the common name of the subject, and for an address a DNS name that spells it. Only
        // a dNSName entry certifies a name and only an iPAddress entry an address (RFC 9525, section 6).
        $der = NativeOperation::attempt(static function () use ($stream): ?string {
            $ssl         = stream_context_get_options($stream)['ssl'] ?? null;
            $certificate = is_array($ssl) ? $ssl['peer_certificate'] ?? null : null;
            if (!$certificate instanceof OpenSSLCertificate || !openssl_x509_export($certificate, $pem) || !is_string($pem)) {
                return null;
            }
            $body = preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem);
            $der  = is_string($body) ? base64_decode($body, true) : false;

            return is_string($der) ? $der : null;
        });

        $literal = $profile->literalIp();

        return is_string($der) && ($literal === null ? ConnectionRuntime::certifiesName($der, $profile->host) : ConnectionRuntime::certifiesAddress($der, $literal));
    }

    /**
     * Runs the key exchange of the caller's SSH library and returns the server key it reports,
     * provided that key is pinned in the profile. In every other case the stream is closed before
     * the caller regains control.
     *
     * @param resource                $stream
     * @param Closure(resource):mixed $keyExchange
     */
    private function hostKey($stream, ConnectionProfile $profile, #[SensitiveParameter] Closure $keyExchange, ConnectionPolicyContext $context, string $correlationId): SshHostKey
    {
        // The callback gets a copy of the handle: a parameter taken by reference cannot replace the
        // handle this method closes.
        $handle = $stream;
        try {
            $key = SshHostKey::pinned($keyExchange($handle), $profile->hostPublicKeys);
        } catch (Throwable $failure) {
            $this->close($stream);
            throw $failure;
        }
        if (!$key instanceof SshHostKey) {
            $this->close($stream);
            // The pinned keys are part of the profile, so their refusal is a decision of the guard.
            if ($context->mode !== 'disabled') {
                $this->engine->reportConnectionDiagnostic($context, 'deny', 'endpoint_mismatch', correlationId: $correlationId);
            }
            throw new OutboundConnectionException('host_key_rejected');
        }
        if (!is_resource($stream)) {
            // The library gave the connection up after the key exchange.
            throw new OutboundConnectionException('connect_failed');
        }

        return $key;
    }

    /**
     * An SSH library may have closed the stream itself.
     *
     * @param resource|closed-resource $stream
     */
    private function close($stream): void
    {
        if (is_resource($stream)) {
            NativeOperation::attempt(static fn (): bool => fclose($stream));
        }
    }

    private function refuse(ConnectionPolicyContext $context, PolicyException $error, string $correlationId): never
    {
        if ($context->mode !== 'disabled') {
            $this->engine->reportConnectionDiagnostic($context, 'deny', $error->reasonCode(), correlationId: $correlationId);
        }
        throw $error;
    }
}
