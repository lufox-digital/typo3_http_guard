<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Client;

use Closure;
use Lufox\HttpGuard\Client\GuardedClientFactory;
use Lufox\HttpGuard\PublicFetchClientInterface;
use Lufox\HttpGuard\PublicFetchLimits;
use Lufox\LfHttpGuard\Diagnostics\DiagnosticBootState;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/** @internal */
final class PublicFetchClient implements PublicFetchClientInterface
{
    private ?PublicFetchClientInterface $client = null;

    /** @param Closure(): GuardedClientFactory $factory An invalid policy refuses the requests, not the construction of a service that needs this object. */
    public function __construct(private readonly Closure $factory, private readonly DiagnosticBootState $boot) {}

    public function fetch(
        UriInterface $uri,
        string $method = 'GET',
        PublicFetchLimits $limits = new PublicFetchLimits(),
    ): ResponseInterface {
        $this->boot->assertRegistered();
        $this->client ??= ($this->factory)()->publicFetch();

        return $this->client->fetch($uri, $method, $limits);
    }
}
