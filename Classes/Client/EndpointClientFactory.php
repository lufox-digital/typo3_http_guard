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
    /**
     * An invalid policy refuses the clients, not the construction of a service that needs this object.
     *
     * @param GuardedClientFactory|(Closure(): GuardedClientFactory) $factory the object itself comes only from a container that TYPO3
     *                                                                        cached with release 0.1.5, see RawRequestGuardTrait
     */
    public function __construct(private Closure|GuardedClientFactory $factory, private ?DiagnosticBootState $boot = null) {}

    public function forEndpoint(string $configuredEndpointId): ClientInterface
    {
        $this->boot?->assertRegistered();
        $factory = $this->factory instanceof Closure ? ($this->factory)() : $this->factory;

        return $factory->forEndpoint($configuredEndpointId);
    }
}
