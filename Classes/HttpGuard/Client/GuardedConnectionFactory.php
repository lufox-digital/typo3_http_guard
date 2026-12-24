<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Client;

use Closure;
use Netresearch\HttpGuard\ConnectionClientFactoryInterface;
use Netresearch\HttpGuard\FileTransferClientInterface;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\GuardedSocket;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\TransferCredentials;
use Netresearch\HttpGuard\Transport\CurlFileTransferClient;
use Netresearch\HttpGuard\Transport\SocketConnector;
use SensitiveParameter;

/**
 * Builds the guarded clients for bound non-HTTP connections.
 *
 * Every client is bound to exactly one configured connection profile. An identifier that is not a
 * connection profile, including the identifier of an HTTP endpoint profile, yields grant_invalid.
 *
 * @internal
 */
final readonly class GuardedConnectionFactory implements ConnectionClientFactoryInterface
{
    public function __construct(
        private PolicyEngine $engine,
        GuardConfig $config,
        private PolicyRegistry $registry,
    ) {
        if ($registry->configuration() !== $config) {
            throw new PolicyException('configuration_invalid');
        }
    }

    public function fileTransfer(
        string $configuredConnectionId,
        TransferCredentials $credentials,
        int $connectTimeoutMs = 10000,
        int $timeoutMs = 300000,
    ): FileTransferClientInterface {
        return new CurlFileTransferClient(
            $this->engine,
            $this->registry,
            $this->registry->newConnectionContext($configuredConnectionId),
            $credentials,
            $connectTimeoutMs,
            $timeoutMs,
        );
    }

    public function openSocket(string $configuredConnectionId, int $connectTimeoutMs = 10000): GuardedSocket
    {
        return (new SocketConnector($this->engine, $this->registry))->connect(
            $this->registry->newConnectionContext($configuredConnectionId),
            $connectTimeoutMs,
            null,
        );
    }

    public function openSshSocket(string $configuredConnectionId, #[SensitiveParameter] Closure $keyExchange, int $connectTimeoutMs = 10000): GuardedSocket
    {
        return (new SocketConnector($this->engine, $this->registry))->connect(
            $this->registry->newConnectionContext($configuredConnectionId),
            $connectTimeoutMs,
            $keyExchange,
        );
    }
}
