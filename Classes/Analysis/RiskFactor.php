<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** One contributing indicator of a risk assessment, with the decisions it is based on. */
final readonly class RiskFactor
{
    /**
     * @param list<string> $details reason codes, address classes or profile identifiers behind the factor
     */
    public function __construct(
        public string $id,
        public int $points,
        public int $blocked,
        public int $notBlocked,
        public array $details = [],
    ) {}
}
