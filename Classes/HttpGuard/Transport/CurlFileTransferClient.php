<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use Closure;
use CurlHandle;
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
use SensitiveParameter;
use Throwable;

/**
 * FTP and FTPS operations through libcurl, one single-use easy handle per operation.
 *
 * Enforcing mode pins the transfer to the addresses the policy engine approved and checks the
 * connected peer before a data connection opens and once more afterwards. The replies that open
 * the data connection must stay with that peer and inside the data ports of the profile; see
 * FtpReplyCheck. Path and credential validation, passive mode without the address of
 * the PASV reply, TLS verification and the proxy ban are properties of this client and hold in
 * every mode.
 *
 * Paths, contents and the closures that carry them are marked sensitive in every signature here,
 * so that the trace of a failure holds placeholders for them.
 *
 * @internal
 */
final readonly class CurlFileTransferClient implements FileTransferClientInterface
{
    public function __construct(
        private PolicyEngine $engine,
        private PolicyRegistry $registry,
        private ConnectionPolicyContext $context,
        private TransferCredentials $credentials,
        private int $connectTimeoutMs,
        private int $timeoutMs,
    ) {
        $this->local(function (): void {
            if ($this->connectTimeoutMs < 1 || $this->connectTimeoutMs > 600000 || $this->timeoutMs < 1 || $this->timeoutMs > 86400000) {
                throw new PolicyException('option_forbidden');
            }
            $this->profile();
        });
    }

    public function download(#[SensitiveParameter] string $path, int $maxBytes): string
    {
        $buffer = '';
        $this->receive('download', $this->path($path, false), $maxBytes, static function (#[SensitiveParameter] string $chunk) use (&$buffer): bool {
            $buffer .= $chunk;

            return true;
        });

        return $buffer;
    }

    public function downloadTo(#[SensitiveParameter] string $path, $sink, int $maxBytes): int
    {
        $this->local(static function () use ($sink): void {
            if (!is_resource($sink) || get_resource_type($sink) !== 'stream') {
                throw new PolicyException('option_forbidden');
            }
        });

        return $this->receive('download', $this->path($path, false), $maxBytes, static function (#[SensitiveParameter] string $chunk) use ($sink): bool {
            try {
                return NativeOperation::attempt(static fn () => fwrite($sink, $chunk)) === strlen($chunk);
            } catch (Throwable) {
                // A stream of the caller can throw. Its error is dropped: the trace would carry the chunk.
                return false;
            }
        });
    }

    public function upload(#[SensitiveParameter] string $path, #[SensitiveParameter] string $contents): void
    {
        $offset = 0;
        $this->send($this->path($path, false), strlen($contents), static function (int $length) use ($contents, &$offset): string {
            $chunk = substr($contents, $offset, $length);
            $offset += strlen($chunk);

            return $chunk;
        });
    }

    public function uploadFrom(#[SensitiveParameter] string $path, $source, int $bytes): void
    {
        $this->local(static function () use ($source): void {
            if (!is_resource($source) || get_resource_type($source) !== 'stream') {
                throw new PolicyException('option_forbidden');
            }
        });
        $this->send($this->path($path, false), $bytes, static function (int $length) use ($source): string {
            try {
                $chunk = $length > 0 ? NativeOperation::attempt(static fn () => fread($source, $length)) : '';
            } catch (Throwable) {
                // A stream of the caller can throw. The upload then ends short and fails.
                $chunk = false;
            }

            return is_string($chunk) ? $chunk : '';
        });
    }

    public function listDirectory(#[SensitiveParameter] string $path, int $maxBytes = 1048576): array
    {
        $buffer = '';
        $this->receive('list', $this->path($path, true), $maxBytes, static function (#[SensitiveParameter] string $chunk) use (&$buffer): bool {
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

    public function delete(#[SensitiveParameter] string $path): void
    {
        $this->perform('delete', $this->path($path, false), null, static fn (#[SensitiveParameter] string $chunk): int => strlen($chunk), null);
    }

    /**
     * @param 'download'|'list'    $operation
     * @param Closure(string):bool $consume
     */
    private function receive(string $operation, #[SensitiveParameter] RemotePath $path, int $maxBytes, #[SensitiveParameter] Closure $consume): int
    {
        $this->local(static function () use ($maxBytes): void {
            if ($maxBytes < 0) {
                throw new PolicyException('option_forbidden');
            }
        });
        $received = 0;
        $exceeded = false;
        $stated   = 0;
        try {
            $this->perform(
                $operation,
                $path,
                $maxBytes,
                static function (#[SensitiveParameter] string $chunk) use (&$received, &$exceeded, $maxBytes, $consume): int {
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
                $operation !== 'download' ? null : static function (#[SensitiveParameter] string $reply) use (&$stated, &$exceeded, $maxBytes): bool {
                    // SIZE is the only command of a transfer that is answered with 213. A server without
                    // it, or with 0 for an unknown size, can state the size in the later opening reply.
                    if (preg_match('/^213 (?:.*\D)?(\d+)\s*$/D', $reply, $size) === 1 || $stated === 0 && preg_match('/^1(?:25|50) .*\((\d+) bytes\)/', $reply, $size) === 1) {
                        // The cast skips leading zeros and stops at PHP_INT_MAX.
                        $stated   = (int) $size[1];
                        $exceeded = $stated > $maxBytes;
                    }

                    return !$exceeded;
                },
            );
        } catch (OutboundConnectionException $failure) {
            // A stated size above the limit keeps the number libcurl has for it.
            $native = $stated > $maxBytes ? CURLE_FILESIZE_EXCEEDED : $failure->nativeCode();

            throw $exceeded ? new OutboundConnectionException('size_limit_exceeded', $native) : $failure;
        }
        // Servers also answer 0 for a size they do not know.
        if ($stated > 0 && $stated !== $received) {
            throw new OutboundConnectionException('transfer_failed', CURLE_PARTIAL_FILE);
        }

        return $received;
    }

    /** @param Closure(int):string $produce */
    private function send(#[SensitiveParameter] RemotePath $path, int $bytes, #[SensitiveParameter] Closure $produce): void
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
            static fn (#[SensitiveParameter] string $chunk): int => strlen($chunk),
            static function (int $length) use (&$remaining, $produce): string {
                // Both producers return at most the requested number of bytes.
                $chunk = $produce(min($length, $remaining));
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
     * @param Closure(string):bool|null           $inspect   Receives each reply line; false ends the transfer
     */
    private function perform(
        string $operation,
        #[SensitiveParameter] RemotePath $path,
        ?int $size,
        #[SensitiveParameter] Closure $write,
        #[SensitiveParameter] ?Closure $read,
        #[SensitiveParameter] ?Closure $inspect = null,
    ): void {
        // Everything that is reported from here on belongs to this one operation.
        $correlationId = $this->engine->newCorrelationId();
        $profile       = $this->local(function (): ConnectionProfile {
            $profile = $this->profile();
            ConnectionRuntime::assertFileTransferSupported($profile->scheme, $profile->literalIp() !== null);
            if ($this->context->mode === 'enforce' && ConnectionRuntime::processProxyNames() !== []) {
                throw new PolicyException('proxy_unsupported');
            }

            return $profile;
        }, $correlationId);
        // The engine reports its own decision; everything around it is reported by local().
        $plan     = $this->plan($correlationId);
        $replies  = $this->context->mode === 'disabled' ? null : new FtpReplyCheck($plan?->addresses, $profile->dataPorts ?? FtpReplyCheck::DEFAULT_DATA_PORTS);
        $codes    = '';
        $expired  = false;
        $deadline = ConnectionRuntime::deadline(hrtime(true), $this->timeoutMs);
        $handle   = $this->local(function () use ($operation, $path, $size, $write, $read, $inspect, $profile, $plan, $replies, $deadline, &$codes, &$expired) {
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
            $options[CURLOPT_WRITEFUNCTION] = static fn (mixed $handle, #[SensitiveParameter] string $chunk): int => $write($chunk);
            if ($read instanceof Closure) {
                $options[CURLOPT_READFUNCTION] = static fn (mixed $handle, mixed $stream, int $length): string => $read($length);
            }
            $enforced                        = $plan instanceof PinnedConnectionPlan;
            $options[CURLOPT_HEADERFUNCTION] = static function (CurlHandle $handle, #[SensitiveParameter] string $chunk) use ($replies, $enforced, $inspect, $deadline, &$codes, &$expired): int {
                // libcurl before 8.6.0 does not look at its own time limit while more lines of a reply arrive.
                if (hrtime(true) >= $deadline) {
                    $expired = true;

                    return -1;
                }
                // The last line of a reply has a space behind its code.
                if (preg_match('/^\d{3} /', $chunk, $code) === 1) {
                    $codes .= $code[0];
                }
                $peer = curl_getinfo($handle, CURLINFO_PRIMARY_IP);
                if ($replies instanceof FtpReplyCheck && !$replies->accepts($chunk, is_string($peer) ? $peer : '') && $enforced) {
                    return -1;
                }
                if ($inspect instanceof Closure && !$inspect($chunk)) {
                    return -1;
                }

                return strlen($chunk);
            };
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
        }, $correlationId);
        $succeeded = curl_exec($handle) === true;
        $errno     = curl_errno($handle);
        $peer      = curl_getinfo($handle, CURLINFO_PRIMARY_IP);
        unset($handle);
        $refusal = $replies?->refusal();
        if ($refusal !== null) {
            if ($plan instanceof PinnedConnectionPlan) {
                $this->local(static fn () => throw new PolicyException($refusal), $correlationId);
            }
            $this->engine->reportConnectionDiagnostic($this->context, 'would_deny', $refusal, correlationId: $correlationId);
        }
        if ($plan instanceof PinnedConnectionPlan) {
            // A connected peer must be an approved address, and a finished transfer must name its peer.
            $connected = is_string($peer) && $peer !== '';
            if ($connected ? !ConnectionRuntime::addressIn($peer, $plan->addresses) : $succeeded) {
                $this->local(static fn () => throw new PolicyException('transport_unsupported'), $correlationId);
            }
        }
        if (!$succeeded || $errno !== 0) {
            if ($expired && $errno === CURLE_WRITE_ERROR) {
                $errno = CURLE_OPERATION_TIMEDOUT;
            } elseif ($this->refusesFile($operation, $errno, $codes)) {
                // The numbers that libcurl has for a refused transfer.
                $errno = match ($operation) {
                    'upload' => 25,
                    'list'   => 19,
                    default  => 78,
                };
            }
            throw OutboundConnectionException::forTransferError($errno);
        }
    }

    /**
     * Whether the server refused the file although libcurl names another cause. Some servers close the data
     * connection together with the refusal, which breaks its TLS handshake. A download ends there, and what
     * libcurl has read last is the reply to SIZE. For an upload or a listing libcurl asks for another
     * passive reply and takes the refusal for it.
     *
     * The first reply that concerns the file comes behind the passive reply and the one to TYPE. A 55x
     * before them answers another command, such as EPSV. A 1xx behind it opens the transfer.
     *
     * @param string $codes The codes of all replies in their order, each with a space behind it
     */
    private function refusesFile(string $operation, int $errno, string $codes): bool
    {
        return $errno === ($operation === 'download' ? CURLE_SSL_CONNECT_ERROR : CURLE_FTP_WEIRD_PASV_REPLY)
            && preg_match('/22[79] 2\d\d 55\d (?!1)/', $codes) === 1;
    }

    /** Enforcing mode plans and pins. Observing mode evaluates and reports. Disabled mode does neither. */
    private function plan(string $correlationId): ?PinnedConnectionPlan
    {
        if ($this->context->mode === 'enforce') {
            return $this->engine->planConnection($this->context, $correlationId);
        }
        if ($this->context->mode === 'observe') {
            $this->engine->evaluateConnection($this->context, correlationId: $correlationId);
            if (ConnectionRuntime::processProxyNames() !== []) {
                $this->engine->reportConnectionDiagnostic($this->context, 'unverifiable', 'proxy_unsupported', correlationId: $correlationId);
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

    private function path(#[SensitiveParameter] string $path, bool $directory): RemotePath
    {
        return $this->local(static fn (): RemotePath => $directory ? RemotePath::directory($path) : RemotePath::file($path));
    }

    /**
     * Runs a step outside the policy engine and reports its refusal. Disabled mode reports nothing.
     *
     * @template T
     *
     * @param Closure():T $step
     * @param string|null $correlationId the identifier that the events of one operation share, null for a new one
     *
     * @return T
     */
    private function local(#[SensitiveParameter] Closure $step, ?string $correlationId = null): mixed
    {
        try {
            return $step();
        } catch (PolicyException $error) {
            if ($this->context->mode !== 'disabled') {
                $this->engine->reportConnectionDiagnostic($this->context, 'deny', $error->reasonCode(), correlationId: $correlationId);
            }
            throw $error;
        }
    }
}
