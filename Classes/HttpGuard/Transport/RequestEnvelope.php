<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use GuzzleHttp\HandlerStack;
use LogicException;

/** @internal */
final readonly class RequestEnvelope
{
    /** Request options that only the guard may set, between its two handlers. */
    public const RESERVED_OPTIONS = [
        'nr_http_guard_context'    => true,
        'nr_http_guard_envelope'   => true,
        'nr_http_guard_invocation' => true,
        'nr_http_guard_grant'      => true,
    ];

    /** @param HandlerStack<covariant callable(\Psr\Http\Message\RequestInterface, array<array-key, mixed>): \GuzzleHttp\Promise\PromiseInterface>|null $expectedHandler */
    public function __construct(
        public string $origin,
        public string $scheme,
        public ?HandlerStack $expectedHandler,
        public bool $publicFetch = false,
        public ?string $correlationId = null,
    ) {}

    private function __clone() {}

    public function __serialize(): array
    {
        throw new LogicException('Guard context is not serializable');
    }

    /** @param array<string,mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('Guard context is not serializable');
    }
}
