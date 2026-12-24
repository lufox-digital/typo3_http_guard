<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** One reason for the level of a subject, with the decisions behind it. */
final readonly class RiskFactor
{
    /**
     * @param string       $id      a violated rule as in Reason::of(), or one of the RiskAssessor::HINT_* values
     * @param string       $level   RiskAssessor::LEVEL_* value
     * @param int          $blocked decisions that stopped the request
     * @param int          $sent    decisions after which the request was sent
     * @param list<string> $details address classes or profile identifiers behind the factor
     */
    public function __construct(
        public string $id,
        public string $level,
        public int $blocked,
        public int $sent,
        public array $details = [],
    ) {}
}
