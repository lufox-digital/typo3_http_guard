<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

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

    /** For profiles with the scheme tcp, tls, ssh or sftp. Returns a connected byte stream. */
    public function openSocket(string $configuredConnectionId, int $connectTimeoutMs = 10000): GuardedSocket;
}
