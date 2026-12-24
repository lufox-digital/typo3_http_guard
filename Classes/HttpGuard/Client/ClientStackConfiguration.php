<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Client;

use Closure;
use GuzzleHttp\HandlerStack;

/** @internal */
final readonly class ClientStackConfiguration
{
    /**
     * @param HandlerStack<covariant callable(\Psr\Http\Message\RequestInterface, array<array-key, mixed>): \GuzzleHttp\Promise\PromiseInterface> $stack
     * @param array<string,mixed>                                                                                                                 $defaultOptions
     * @param (Closure(): void)|null                                                                                                              $registryAssertion called before each request; it throws when the guard is no longer registered
     * @param array<string,class-string>                                                                                                          $outerMiddleware   name => class; one of them may stand directly before the boundary
     */
    public function __construct(
        public HandlerStack $stack,
        public array $defaultOptions = [],
        public ?Closure $registryAssertion = null,
        public array $outerMiddleware = [],
    ) {}
}
