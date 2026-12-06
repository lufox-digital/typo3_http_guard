<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** Decisions of one hour or one day of a trend. */
final readonly class TrendPoint
{
    /** The column covers its whole hour or day. */
    public const COVERAGE_FULL = 'full';
    /** The column covers part of its day or hour: the period or the retention period begins in it, or it is still running. */
    public const COVERAGE_PARTIAL = 'partial';
    /** The column lies before the retention period: it counts nothing, its hours are removed. */
    public const COVERAGE_EXPIRED = 'expired';

    /**
     * @param int              $start    first hour the column counts
     * @param self::COVERAGE_* $coverage
     * @param int              $until    end of the time the column covers: the end of its last hour, or now while that hour runs
     */
    public function __construct(
        public int $start,
        public string $label,
        public int $allowed,
        public int $blocked,
        public int $notBlocked,
        public string $coverage = self::COVERAGE_FULL,
        public int $until = 0,
    ) {}

    public function total(): int
    {
        return $this->allowed + $this->blocked + $this->notBlocked;
    }
}
