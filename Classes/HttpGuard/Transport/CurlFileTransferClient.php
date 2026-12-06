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
use Netresearch\HttpGuard\FileTransferClientInterface;
use Netresearch\HttpGuard\NativeOperation;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\HttpGuard\PinnedConnectionPlan;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\RemotePath;
use Netresearch\HttpGuard\TransferCredentials;
use Throwable;

/**
 * FTP and FTPS operations through libcurl, one single-use easy handle per operation.
 *
 * Enforcing mode pins the transfer to the addresses the policy engine approved and checks the
 * connected peer afterwards. Path and credential validation, passive mode without the address of
 * the PASV reply, TLS verification and the proxy ban are properties of this client and hold in
 * every mode.
 */
final readonly class CurlFileTransferClient implements FileTransferClientInterface
{
    public function __construct(
        private PolicyEngine $engine,
        private PolicyRegistry $registry,
        private ConnectionPolicyContext $context,
        private TransferCredentials $credentials,
        private int $connectTimeoutMs = 10000,
        private int $timeoutMs = 300000,
    ) {
        $this->local(function (): void {
            if ($this->connectTimeoutMs < 1 || $this->connectTimeoutMs > 600000 || $this->timeoutMs < 1 || $this->timeoutMs > 86400000) {
                throw new PolicyException('option_forbidden');
            }
            $this->profile();
        });
    }

    public function download(string $path, int $maxBytes): string
    {
        $buffer = '';
        $this->receive('download', $this->path($path, false), $maxBytes, static function (string $chunk) use (&$buffer): bool {
            $buffer .= $chunk;

            return true;
        });

        return $buffer;
    }

    public function downloadTo(string $path, $sink, int $maxBytes): int
    {
        $this->local(static function () use ($sink): void {
            if (!is_resource($sink) || get_resource_type($sink) !== 'stream') {
                throw new PolicyException('option_forbidden');
            }
        });

        return $this->receive(
            'download',
            $this->path($path, false),
            $maxBytes,
            static fn (string $chunk): bool => NativeOperation::attempt(static fn () => fwrite($sink, $chunk)) === strlen($chunk),
        );
    }

    public function upload(string $path, string $contents): void
    {
        $offset = 0;
        $this->send($this->path($path, false), strlen($contents), static function (int $length) use ($contents, &$offset): string {
            $chunk = substr($contents, $offset, $length);
            $offset += strlen($chunk);

            return $chunk;
        });
    }

    public function uploadFrom(string $path, $source, int $bytes): void
    {
        $this->local(static function () use ($source): void {
            if (!is_resource($source) || get_resource_type($source) !== 'stream') {
                throw new PolicyException('option_forbidden');
            }
        });
        $this->send($this->path($path, false), $bytes, static function (int $length) use ($source): string {
            $chunk = $length > 0 ? NativeOperation::attempt(static fn () => fread($source, $length)) : '';

            return is_string($chunk) ? $chunk : '';
        });
    }

    public function listDirectory(string $path, int $maxBytes = 1048576): array
    {
        $buffer = '';
        $this->receive('list', $this->path($path, true), $maxBytes, static function (string $chunk) use (&$buffer): bool {
            $buffer .= $chunk;

            return true;
        });
        $entries = [];
        foreach (explode("\n", $buffer) as $line) {
            $line = rtrim($line, "\r");
            if ($line !== '') {
                $entries[] = $line;
            }
        }

        return $entries;
    }

    public function delete(string $path): void
    {
        $this->perform('delete', $this->path($path, false), null, static fn (string $chunk): int => strlen($chunk), null);
    }

    /**
     * @param 'download'|'list'    $operation
     * @param Closure(string):bool $consume
     */
    private function receive(string $operation, RemotePath $path, int $maxBytes, Closure $consume): int
    {
        $this->local(static function () use ($maxBytes): void {
            if ($maxBytes < 0) {
                throw new PolicyException('option_forbidden');
            }
        });
        $received = 0;
        $exceeded = false;
        try {
            $this->perform(
                $operation,
                $path,
                $maxBytes,
                static function (string $chunk) use (&$received, &$exceeded, $maxBytes, $consume): int {
                    if (strlen($chunk) > $maxBytes - $received) {
                        $exceeded = true;

                        return 0;
                    }
                    if (!$consume($chunk)) {
                        return 0;
                    }
                    $received += strlen($chunk);

                    return strlen($chunk);
                },
                null,
            );
        } catch (OutboundConnectionException $failure) {
            throw $exceeded ? new OutboundConnectionException('size_limit_exceeded', $failure->nativeCode()) : $failure;
        }

        return $received;
    }

    /** @param Closure(int):string $produce */
    private function send(RemotePath $path, int $bytes, Closure $produce): void
    {
        $this->local(static function () use ($bytes): void {
            if ($bytes < 0) {
                throw new PolicyException('option_forbidden');
            }
        });
        $remaining = $bytes;
        $this->perform(
            'upload',
            $path,
            $bytes,
            static fn (string $chunk): int => strlen($chunk),
            static function (int $length) use (&$remaining, $produce): string {
                $chunk = substr($produce(max(0, min($length, $remaining))), 0, $remaining);
                $remaining -= strlen($chunk);

                return $chunk;
            },
        );
        if ($remaining !== 0) {
            throw new OutboundConnectionException('transfer_failed');
        }
    }

    /**
     * @param 'download'|'upload'|'list'|'delete' $operation
     * @param Closure(string):int                 $write
     * @param Closure(int):string|null            $read
     */
    private function perform(string $operation, RemotePath $path, ?int $size, Closure $write, ?Closure $read): void
    {
        $profile = $this->local(function (): ConnectionProfile {
            $profile = $this->profile();
            ConnectionRuntime::assertFileTransferSupported($profile->scheme);
            if ($this->context->mode === 'enforce' && ConnectionRuntime::processProxyNames() !== []) {
                throw new PolicyException('proxy_unsupported');
            }

            return $profile;
        });
        // The engine reports its own decision; everything around it is reported by local().
        $plan   = $this->plan();
        $handle = $this->local(function () use ($operation, $path, $size, $write, $read, $profile, $plan) {
            $options = FileTransferOptions::build(
                $operation,
                $profile,
                $plan?->addresses,
                $path,
                $this->credentials,
                $this->connectTimeoutMs,
                $this->timeoutMs,
                $size,
            );
            $options[CURLOPT_WRITEFUNCTION] = static fn (mixed $handle, string $chunk): int => $write($chunk);
            if ($read instanceof Closure) {
                $options[CURLOPT_READFUNCTION] = static fn (mixed $handle, mixed $stream, int $length): string => $read($length);
            }
            $handle = curl_init();
            try {
                $configured = $handle !== false && NativeOperation::attempt(static fn (): bool => curl_setopt_array($handle, $options)) === true;
            } catch (Throwable) {
                // The native error is dropped: its trace would carry the option values.
                $configured = false;
            }
            if ($handle === false || !$configured) {
                throw new PolicyException('transport_unsupported');
            }
            if ($plan instanceof PinnedConnectionPlan) {
                $this->engine->assertCurrentConnection($plan, $this->context);
            }

            return $handle;
        });
        $succeeded = curl_exec($handle) === true;
        $errno     = curl_errno($handle);
        $peer      = curl_getinfo($handle, CURLINFO_PRIMARY_IP);
        unset($handle);
        if ($plan instanceof PinnedConnectionPlan) {
            // A connected peer must be an approved address, and a finished transfer must name its peer.
            $connected = is_string($peer) && $peer !== '';
            if ($connected ? !ConnectionRuntime::addressIn($peer, $plan->addresses) : $succeeded) {
                $this->local(static fn () => throw new PolicyException('transport_unsupported'));
            }
        }
        if (!$succeeded || $errno !== 0) {
            throw new OutboundConnectionException($this->category($errno), $errno);
        }
    }

    /** Enforcing mode plans and pins. Observing mode evaluates and reports. Disabled mode does neither. */
    private function plan(): ?PinnedConnectionPlan
    {
        if ($this->context->mode === 'enforce') {
            return $this->engine->planConnection($this->context);
        }
        if ($this->context->mode === 'observe') {
            $this->engine->evaluateConnection($this->context);
            if (ConnectionRuntime::processProxyNames() !== []) {
                $this->engine->reportConnectionDiagnostic($this->context, 'unverifiable', 'proxy_unsupported');
            }
        }

        return null;
    }

    private function profile(): ConnectionProfile
    {
        $profile = $this->registry->issuedConnectionProfile($this->context);
        if (!$profile instanceof ConnectionProfile) {
            throw new PolicyException('grant_invalid');
        }
        if (!in_array($profile->scheme, ConnectionProfile::FILE_TRANSFER_SCHEMES, true)) {
            throw new PolicyException('endpoint_mismatch');
        }

        return $profile;
    }

    private function path(string $path, bool $directory): RemotePath
    {
        return $this->local(static fn (): RemotePath => $directory ? RemotePath::directory($path) : RemotePath::file($path));
    }

    /**
     * Runs a step outside the policy engine and reports its refusal. Disabled mode reports nothing.
     *
     * @template T
     *
     * @param Closure():T $step
     *
     * @return T
     */
    private function local(Closure $step): mixed
    {
        try {
            return $step();
        } catch (PolicyException $error) {
            if ($this->context->mode !== 'disabled') {
                $this->engine->reportConnectionDiagnostic($this->context, 'deny', $error->reasonCode());
            }
            throw $error;
        }
    }

    private function category(int $errno): string
    {
        return match ($errno) {
            5, 6, 7                                                        => 'connect_failed',
            28                                                             => 'timeout',
            35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91, 98 => 'tls_failed',
            67, 94                                                         => 'authentication_failed',
            19, 78                                                         => 'remote_not_found',
            9, 21, 25, 70, 73                                              => 'remote_denied',
            63                                                             => 'size_limit_exceeded',
            default                                                        => 'transfer_failed',
        };
    }
}
