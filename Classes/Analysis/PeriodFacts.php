<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** @internal What holds for all decisions of a period, whatever filter a list has. */
final readonly class PeriodFacts
{
    /**
     * @param int  $lastDecision time of the last decision, 0 when the period has none
     * @param int  $sentUntil    time of the last request that was sent although it failed a check, 0 when there was none
     * @param bool $truncated    true when the analysis could not read every stored counter
     * @param bool $plainHosts   true when counters of the period hold a host name in clear text
     * @param bool $covered      false when a missing counter does not mean that nothing happened, see CounterReader::covers()
     * @param int  $firstHour    the first stored hour of the period, 0 when the period has none
     */
    public function __construct(
        public int $lastDecision = 0,
        public int $sentUntil = 0,
        public bool $truncated = false,
        public bool $plainHosts = false,
        public bool $covered = true,
        public int $firstHour = 0,
    ) {}
}
