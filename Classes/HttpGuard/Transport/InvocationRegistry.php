<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use GuzzleHttp\HandlerStack;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\RequestPolicyContext;
use WeakMap;

/** @internal */
final class InvocationRegistry
{
    /** @var WeakMap<RequestEnvelope,array{token:InvocationToken,context:RequestPolicyContext}> */
    private WeakMap $live;

    /** @var WeakMap<RequestEnvelope,array{string,string}> Texts only: an exception leads back to its request, and PHP 8.2 would never free the entry. */
    private WeakMap $refused;

    public function __construct()
    {
        $this->live    = new WeakMap();
        $this->refused = new WeakMap();
    }

    /**
     * @param HandlerStack<covariant callable(\Psr\Http\Message\RequestInterface, array<array-key, mixed>): \GuzzleHttp\Promise\PromiseInterface>|null $handler
     *
     * @return array{RequestEnvelope,InvocationToken}
     */
    public function open(
        RequestPolicyContext $context,
        string $origin,
        string $scheme,
        ?HandlerStack $handler,
        bool $publicFetch = false,
        ?string $correlationId = null,
    ): array {
        $envelope              = new RequestEnvelope($origin, $scheme, $handler, $publicFetch, $correlationId);
        $token                 = new InvocationToken();
        $this->live[$envelope] = ['token' => $token, 'context' => $context];

        return [$envelope, $token];
    }

    public function assert(
        mixed $envelope,
        mixed $token,
        mixed $context,
        RequestPolicyContext $expected,
    ): RequestEnvelope {
        if (!$envelope instanceof RequestEnvelope || !$token instanceof InvocationToken || $context !== $expected || !isset($this->live[$envelope]) || $this->live[$envelope]['token'] !== $token || $this->live[$envelope]['context'] !== $expected) {
            throw new PolicyException('grant_invalid');
        }

        return $envelope;
    }

    public function close(RequestEnvelope $envelope): void
    {
        unset($this->live[$envelope]);
    }

    public function refuse(RequestEnvelope $envelope, PolicyException $refusal): void
    {
        $this->close($envelope);
        $this->refused[$envelope] = [$refusal->reasonCode(), $refusal->explanation];
    }

    /** The refusal of a request that the guard has refused before, null for any other request. */
    public function refusal(mixed $envelope): ?PolicyException
    {
        $refused = $envelope instanceof RequestEnvelope ? $this->refused[$envelope] ?? null : null;

        return $refused === null ? null : new PolicyException(...$refused);
    }

    public function activeCount(): int
    {
        return count($this->live);
    }
}
