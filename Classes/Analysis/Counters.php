<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;

/** @internal The stored counters of a period, added up over its hours. */
final readonly class Counters
{
    /**
     * @param list<StatisticsEntry>   $entries
     * @param array<string,true>|null $profiles identifiers of the profiles that a decision named, null when that cannot be told
     */
    public function __construct(public array $entries, public PeriodFacts $facts, public ?array $profiles) {}
}
