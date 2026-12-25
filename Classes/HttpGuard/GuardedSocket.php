<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use LogicException;

/**
 * A connected byte stream to one bound destination.
 *
 * The guard chose the peer address. Everything spoken over the stream is the caller's protocol:
 * the guard does not parse it. A socket of an SSH profile exists only after the server key that
 * the caller's SSH library reported was found among the keys pinned in the profile.
 *
 * @api
 */
final class GuardedSocket
{
    /** @var resource|closed-resource|null */
    private $stream;

    /**
     * @param resource    $stream
     * @param bool        $pinned             True when the peer is an address approved by the policy engine
     * @param string|null $hostKeyFingerprint SHA-256 fingerprint of the verified SSH server key in OpenSSH notation; null for tcp and tls
     */
    public function __construct(
        $stream,
        public readonly string $connectionId,
        public readonly string $scheme,
        public readonly string $host,
        public readonly int $port,
        public readonly string $peerAddress,
        public readonly bool $pinned,
        public readonly bool $encrypted,
        public readonly ?string $hostKeyFingerprint,
    ) {
        $this->stream = $stream;
    }

    /**
     * The open stream. The socket object keeps ownership: call close() when the protocol is done.
     *
     * @return resource
     *
     * @throws LogicException after close()
     */
    public function stream()
    {
        if (!is_resource($this->stream)) {
            throw new LogicException('The guarded socket is closed.');
        }

        return $this->stream;
    }

    public function close(): void
    {
        $stream       = $this->stream;
        $this->stream = null;
        if (is_resource($stream)) {
            NativeOperation::attempt(static fn (): bool => fclose($stream));
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    /** @return array<string,mixed> */
    public function __debugInfo(): array
    {
        return [
            'connectionId' => $this->connectionId,
            'scheme'       => $this->scheme,
            'port'         => $this->port,
            'pinned'       => $this->pinned,
            'encrypted'    => $this->encrypted,
            'open'         => is_resource($this->stream),
        ];
    }
}
