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
 * the guard does not parse it. For an SSH profile the caller must compare the server host key with
 * the pinned keys before it sends credentials; assertHostKey() does that comparison.
 */
final class GuardedSocket
{
    /** @var resource|closed-resource|null */
    private $stream;

    /**
     * @param resource     $stream
     * @param list<string> $hostPublicKeys Pinned "<key type> <base64>" keys of the profile
     * @param bool         $pinned         True when the peer is an address approved by the policy engine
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
        private readonly array $hostPublicKeys,
    ) {
        $this->stream = $stream;
    }

    /**
     * The open stream. The socket object keeps ownership: call close() when the protocol is done.
     *
     * @return resource
     */
    public function stream()
    {
        if (!is_resource($this->stream)) {
            throw new LogicException('The guarded socket is closed.');
        }

        return $this->stream;
    }

    /** @return list<string> SHA-256 fingerprints of the pinned host keys in OpenSSH notation */
    public function pinnedHostKeyFingerprints(): array
    {
        $fingerprints = [];
        foreach ($this->hostPublicKeys as $pinned) {
            $key = SshHostKey::parse($pinned);
            if ($key instanceof SshHostKey) {
                $fingerprints[] = $key->fingerprint();
            }
        }

        return $fingerprints;
    }

    /** True when the presented server key is one of the keys pinned in the profile. */
    public function matchesHostKey(string $presentedPublicKey): bool
    {
        $presented = SshHostKey::parse($presentedPublicKey);
        if (!$presented instanceof SshHostKey) {
            return false;
        }
        $matched = false;
        foreach ($this->hostPublicKeys as $pinned) {
            $key = SshHostKey::parse($pinned);
            // No early exit: the comparison time does not depend on the position of the match.
            $matched = $key instanceof SshHostKey && $key->equals($presented) || $matched;
        }

        return $matched;
    }

    /** Closes the stream and throws unless the presented server key is pinned. */
    public function assertHostKey(string $presentedPublicKey): void
    {
        if (!$this->matchesHostKey($presentedPublicKey)) {
            $this->close();
            throw new OutboundConnectionException('host_key_rejected');
        }
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            NativeOperation::attempt(fn (): bool => is_resource($this->stream) && fclose($this->stream));
        }
        $this->stream = null;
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
