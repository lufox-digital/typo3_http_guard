<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** @internal Decisions of one hour or one day of a trend. */
final readonly class TrendPoint
{
    /** The point covers its whole hour or day. */
    public const COVERAGE_FULL = 'full';
    /** The point covers a part of its hour or day: the period or the retention period begins in it, or it is still running. */
    public const COVERAGE_PARTIAL = 'partial';
    /** The point lies before the retention period: it counts nothing, its hours are removed. */
    public const COVERAGE_EXPIRED = 'expired';

    /**
     * @param int              $start    first hour the point counts
     * @param int              $until    end of the time it covers: the end of its last hour, or now while that hour runs
     * @param self::COVERAGE_* $coverage
     */
    public function __construct(
        public int $start,
        public int $until,
        public int $allowed,
        public int $blocked,
        public int $sentAnyway,
        public string $coverage = self::COVERAGE_FULL,
    ) {}

    /** Decisions that found the policy violated, or could not check it. */
    public function violations(): int
    {
        return $this->blocked + $this->sentAnyway;
    }

    public function total(): int
    {
        return $this->allowed + $this->violations();
    }
}
