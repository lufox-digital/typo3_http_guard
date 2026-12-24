<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

/**
 * What a call to StatisticsRepository::add() has done so far. The calling code creates it and
 * hands it in, so that the figures are still there when the call fails half way.
 *
 * @internal
 */
final class StoreTally
{
    /** Decisions that reached the table. */
    public int $stored = 0;

    /** Decisions that were left out because their hour was full. */
    public int $dropped = 0;

    /** True when the call stored the first counter of an hour. */
    public bool $opened = false;
}
