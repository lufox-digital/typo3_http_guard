<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Client;

use Closure;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\EndpointClientFactoryInterface;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use Psr\Http\Client\ClientInterface;

/** @internal */
final readonly class EndpointClientFactory implements EndpointClientFactoryInterface
{
    /** @param Closure(): GuardedClientFactory $factory An invalid policy refuses the clients, not the construction of a service that needs this object. */
    public function __construct(private Closure $factory, private DiagnosticBootState $boot) {}

    public function forEndpoint(string $configuredEndpointId): ClientInterface
    {
        $this->boot->assertRegistered();

        return ($this->factory)()->forEndpoint($configuredEndpointId);
    }
}
