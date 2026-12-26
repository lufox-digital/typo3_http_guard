<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use GuzzleHttp\Promise\PromiseInterface;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\RequestPolicyContext;
use Psr\Http\Message\RequestInterface;

/** @internal */
final readonly class GuardedTransferFactory
{
    public function __construct(
        private PolicyEngine $engine,
        private RequestPolicyContext $context,
        private TransferDriver $driver,
    ) {}

    /** The transfers of one client, which it drives on its own. */
    public function forClient(): self
    {
        return new self($this->engine, $this->context, $this->driver->forClient());
    }

    /**
     * @param array<string,mixed> $leafOptions
     * @param string|null         $correlationId the identifier that the events of this request share, null for a new one
     */
    public function send(RequestInterface $request, array $leafOptions, ?string $correlationId = null): PromiseInterface
    {
        return (new TransferLease($this->driver, $this->engine, $this->context, $request, $leafOptions, $correlationId))->promise();
    }
}
