<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Client;

use Closure;
use Netresearch\HttpGuard\Client\GuardedConnectionFactory;
use Netresearch\HttpGuard\ConnectionClientFactoryInterface;
use Netresearch\HttpGuard\FileTransferClientInterface;
use Netresearch\HttpGuard\GuardedSocket;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\TransferCredentials;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use SensitiveParameter;

/** Public service for outbound connections that are not HTTP; every one is bound to a connection profile. */
final readonly class ConnectionClientFactory implements ConnectionClientFactoryInterface
{
    /**
     * An invalid policy refuses the connections, not the construction of a service that needs this object.
     *
     * @param GuardedConnectionFactory|(Closure(): GuardedConnectionFactory) $factory the object itself comes only from a container that TYPO3
     *                                                                                cached with release 0.2.0, see RawRequestGuardTrait
     */
    public function __construct(private Closure|GuardedConnectionFactory $factory, private ?DiagnosticBootState $boot = null) {}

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
        if ($this->boot?->failureReason !== null) {
            throw new PolicyException($this->boot->failureReason, $this->boot->failureExplanation);
        }

        return $this->factory instanceof Closure ? ($this->factory)() : $this->factory;
    }
}
