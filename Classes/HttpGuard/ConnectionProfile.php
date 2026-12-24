<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use DateTimeImmutable;

/**
 * One reviewed non-HTTP destination. There is no connection without such a profile.
 *
 * @internal
 */
final readonly class ConnectionProfile
{
    /** Cleartext FTP, FTP with explicit TLS (AUTH TLS) and FTP with implicit TLS. */
    public const FILE_TRANSFER_SCHEMES = ['ftp', 'ftpes', 'ftps'];

    /** Byte streams handed to the caller: plain TCP, TLS, and TCP towards an SSH server. */
    public const SOCKET_SCHEMES = ['sftp', 'ssh', 'tcp', 'tls'];

    /** Socket schemes whose server is identified by a pinned SSH host key. */
    public const SSH_SCHEMES = ['sftp', 'ssh'];

    /**
     * @param list<string>        $allowedCidrs   Every resolved address must be inside one of these networks
     * @param array{int,int}|null $dataPorts      First and last port an FTP server may name for the data connection; null when the profile names none
     * @param list<string>        $hostPublicKeys Canonical "<key type> <base64>" SSH host keys; empty for non-SSH schemes
     */
    public function __construct(
        public string $id,
        public string $scheme,
        public string $host,
        public int $port,
        public array $allowedCidrs,
        public bool $allowLoopback,
        public array $hostPublicKeys,
        public ?string $caFile,
        public string $purpose,
        public string $owner,
        public ?DateTimeImmutable $reviewAfter,
        public ?DateTimeImmutable $expiresAt,
        public ?array $dataPorts = null,
    ) {}

    /** The host is an IP literal; no name resolution takes part in the decision. */
    public function literalIp(): ?string
    {
        return str_contains($this->host, ':') || preg_match('/^[0-9.]+$/D', $this->host) === 1 ? $this->host : null;
    }

    /** Host in URI notation: IPv6 literals are bracketed. */
    public function uriHost(): string
    {
        return str_contains($this->host, ':') ? '[' . $this->host . ']' : $this->host;
    }

    public function target(): string
    {
        return $this->scheme . '://' . $this->uriHost() . ':' . $this->port;
    }
}
