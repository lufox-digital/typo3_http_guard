<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\NrHttpGuard\Analysis\PeriodFacts;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use PHPUnit\Framework\TestCase;

final class ResultPageTest extends TestCase
{
    public function testRowsThatDoNotFillAPageStillGetAPageOfTheirOwn(): void
    {
        $page = ResultPage::of(range(1, 26), 2, 25, new PeriodFacts());
        self::assertSame([[26], 26, 2, 2], [$page->rows, $page->total, $page->page, $page->pages]);
        $first = ResultPage::of(range(1, 26), 1, 25, new PeriodFacts());
        self::assertSame([range(1, 25), 26, 1, 2], [$first->rows, $first->total, $first->page, $first->pages]);
    }

    public function testARequestedPageOutsideTheListIsMovedToTheNearestPage(): void
    {
        $rows = ['a', 'b', 'c', 'd', 'e'];
        self::assertSame([['a', 'b'], 1], [ResultPage::of($rows, 0, 2, new PeriodFacts())->rows, ResultPage::of($rows, 0, 2, new PeriodFacts())->page]);
        self::assertSame([['a', 'b'], 1], [ResultPage::of($rows, -4, 2, new PeriodFacts())->rows, ResultPage::of($rows, -4, 2, new PeriodFacts())->page]);
        self::assertSame([['e'], 3, 3], [ResultPage::of($rows, 9, 2, new PeriodFacts())->rows, ResultPage::of($rows, 9, 2, new PeriodFacts())->page, ResultPage::of($rows, 9, 2, new PeriodFacts())->pages]);
    }

    public function testAPageCanHoldASingleRow(): void
    {
        $page = ResultPage::of(['a', 'b', 'c'], 3, 1, new PeriodFacts());
        self::assertSame([['c'], 3, 3], [$page->rows, $page->page, $page->pages]);
    }

    public function testAPageSizeBelowOneYieldsNoRowsInsteadOfFailing(): void
    {
        $page = ResultPage::of(['a', 'b'], 1, 0, new PeriodFacts());
        self::assertSame([[], 2, 1, 2], [$page->rows, $page->total, $page->page, $page->pages]);
    }

    public function testAnEmptyListHasOnePageWithoutRows(): void
    {
        $page = ResultPage::of([], 3, 25, new PeriodFacts());
        self::assertSame([[], 0, 1, 1], [$page->rows, $page->total, $page->page, $page->pages]);
    }

    public function testAPageCarriesWhatTheAnalysisKnowsAboutThePeriod(): void
    {
        $facts = new PeriodFacts(1000, 900, true, true);
        self::assertSame($facts, ResultPage::of(['a'], 1, 25, $facts)->facts);
    }
}
