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
        /**
         * A request of the decision reporter itself, for example of a log writer that sends its records over HTTP. A
         * permitted request of unclear origin counts as one of these, because logging it could go on for ever.
         */
        public bool $nested = false,
    ) {}
}
