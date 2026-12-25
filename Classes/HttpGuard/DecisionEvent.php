<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

/** @internal */
final readonly class DecisionEvent
{
    /** The version of the event format, in the event as in its log record. */
    public const VERSION = 1;

    public function __construct(
        public int $version,
        public string $time,
        public string $mode,
        public string $decision,
        public ?string $reasonCode,
        public ?string $profileId,
        public string $policyRevision,
        public ?string $addressClass,
        public ?string $scheme,
        public ?int $port,
        public ?string $resolverSource,
        public string $correlationId,
        public ?string $host = null,
        /** The request started while the decision reporter handled another event, so it is most likely one of its log writer. */
        public bool $nested = false,
    ) {}

    /** A random identifier for the events of one request. It tells nothing about the request. */
    public static function newCorrelationId(): string
    {
        return bin2hex(random_bytes(12));
    }
}
