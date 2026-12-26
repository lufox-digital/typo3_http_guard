<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use DateTimeImmutable;

/**
 * The approved addresses of one bound connection. A transport connects to these literals only.
 *
 * @internal
 */
final readonly class PinnedConnectionPlan
{
    /** @param non-empty-list<string> $addresses Canonical IP literals, every one of them classified and approved */
    public function __construct(
        public ConnectionProfile $profile,
        public array $addresses,
        public string $policyRevision,
        public string $resolverGeneration,
        public DateTimeImmutable $issuedAt,
    ) {}
}
