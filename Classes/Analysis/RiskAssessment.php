<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** @internal */
final readonly class RiskAssessment
{
    /**
     * @param string           $level   level of the most serious factor, RiskAssessor::LEVEL_NONE without any
     * @param list<RiskFactor> $factors most serious first
     */
    public function __construct(public string $level, public array $factors) {}

    public function rank(): int
    {
        return RiskAssessor::rank($this->level);
    }

    /** The factor that decides the level, null when there is none. */
    public function main(): ?RiskFactor
    {
        return $this->factors[0] ?? null;
    }
}
