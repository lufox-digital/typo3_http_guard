<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;

/** @internal Reporting period of the control center, counted in whole hour buckets. */
enum Period: string
{
    case Day   = '24h';
    case Week  = '7d';
    case Month = '30d';

    public static function fromInput(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::Day) : self::Day;
    }

    public function hours(): int
    {
        return match ($this) {
            self::Day   => 24,
            self::Week  => 168,
            self::Month => 720,
        };
    }

    /** Start of the first hour bucket of the period that ends with the current hour. */
    public function start(int $now): int
    {
        return StatisticsEntry::hour($now) - ($this->hours() - 1) * 3600;
    }
}
