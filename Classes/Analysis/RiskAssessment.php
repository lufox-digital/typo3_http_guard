<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** Score, level and the factors that explain them. An indicator, never a verdict. */
final readonly class RiskAssessment
{
    /** @param list<RiskFactor> $factors highest contribution first */
    public function __construct(public int $score, public string $level, public array $factors) {}

    public function rank(): int
    {
        return RiskAssessor::rank($this->level);
    }
}
