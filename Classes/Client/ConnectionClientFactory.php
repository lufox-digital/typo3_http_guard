<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Client;

use Closure;
use Lufox\HttpGuard\Client\GuardedConnectionFactory;
use Lufox\HttpGuard\ConnectionClientFactoryInterface;
use Lufox\HttpGuard\FileTransferClientInterface;
use Lufox\HttpGuard\GuardedSocket;
use Lufox\HttpGuard\PolicyException;
use Lufox\HttpGuard\TransferCredentials;
use Lufox\LfHttpGuard\Diagnostics\DiagnosticBootState;
use SensitiveParameter;

/** @internal The service behind ConnectionClientFactoryInterface. */
final readonly class ConnectionClientFactory implements ConnectionClientFactoryInterface
{
    /** @param Closure(): GuardedConnectionFactory $factory An invalid policy refuses the connections, not the construction of a service that needs this object. */
    public function __construct(private Closure $factory, private DiagnosticBootState $boot) {}

    public function fileTransfer(
        string $configuredConnectionId,
        TransferCredentials $credentials,
        int $connectTimeoutMs = 10000,
        int $timeoutMs = 300000,
    ): FileTransferClientInterface {
        return $this->factory()->fileTransfer($configuredConnectionId, $credentials, $connectTimeoutMs, $timeoutMs);
    }

    public function openSocket(string $configuredConnectionId, int $connectTimeoutMs = 10000): GuardedSocket
    {
        return $this->factory()->openSocket($configuredConnectionId, $connectTimeoutMs);
    }

    public function openSshSocket(string $configuredConnectionId, #[SensitiveParameter] Closure $keyExchange, int $connectTimeoutMs = 10000): GuardedSocket
    {
        return $this->factory()->openSshSocket($configuredConnectionId, $keyExchange, $connectTimeoutMs);
    }

    /** The few commands that start although HTTP Guard cannot register open no connection, as they send no request. */
    private function factory(): GuardedConnectionFactory
    {
        if ($this->boot->failureReason !== null) {
            throw new PolicyException($this->boot->failureReason, $this->boot->failureExplanation);
        }

        return ($this->factory)();
    }
}
