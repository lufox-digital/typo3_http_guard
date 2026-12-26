<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/**
 * One page of a sorted result.
 *
 * @internal
 *
 * @template-covariant T
 */
final readonly class ResultPage
{
    /**
     * @param list<T>     $rows  rows of this page
     * @param int         $total rows over all pages
     * @param PeriodFacts $facts what holds for the whole period
     */
    public function __construct(
        public array $rows,
        public int $total,
        public int $page,
        public int $pages,
        public PeriodFacts $facts = new PeriodFacts(),
    ) {}

    /**
     * @template R
     *
     * @param list<R> $rows
     *
     * @return self<R>
     */
    public static function of(array $rows, int $page, int $pageSize, PeriodFacts $facts): self
    {
        $total = count($rows);
        $pages = max(1, (int) ceil($total / max(1, $pageSize)));
        $page  = max(1, min($page, $pages));

        return new self(array_slice($rows, ($page - 1) * $pageSize, $pageSize), $total, $page, $pages, $facts);
    }
}
