<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use Closure;
use SensitiveParameter;

/**
 * Entry point for outbound connections that are not HTTP.
 *
 * A caller names a configured connection profile and nothing else. There is no method that takes
 * a host, a port or a URL, and no default that reaches an unconfigured destination.
 */
interface ConnectionClientFactoryInterface
{
    /** For profiles with the scheme ftp, ftpes or ftps. */
    public function fileTransfer(
        string $configuredConnectionId,
        TransferCredentials $credentials,
        int $connectTimeoutMs = 10000,
        int $timeoutMs = 300000,
    ): FileTransferClientInterface;

    /** For profiles with the scheme tcp or tls. Returns a connected byte stream. */
    public function openSocket(string $configuredConnectionId, int $connectTimeoutMs = 10000): GuardedSocket;

    /**
     * For profiles with the scheme ssh or sftp.
     *
     * $keyExchange receives the connected stream. It runs the key exchange of the caller's SSH
     * library on it and returns the server public key that the library verified, as
     * "<label> <base64>" or as the bare base64 blob. The socket is returned only when that key is
     * pinned in the profile. Otherwise the stream is closed and OutboundConnectionException with
     * the category host_key_rejected is thrown. Authenticate only after this method has returned.
     *
     * @param Closure(resource):mixed $keyExchange
     */
    public function openSshSocket(string $configuredConnectionId, #[SensitiveParameter] Closure $keyExchange, int $connectTimeoutMs = 10000): GuardedSocket;
}
