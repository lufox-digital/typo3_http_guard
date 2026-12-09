<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\NrHttpGuard\Analysis\ResultPage;
use PHPUnit\Framework\TestCase;

final class ResultPageTest extends TestCase
{
    public function testRowsThatDoNotFillAPageStillGetAPageOfTheirOwn(): void
    {
        $page = ResultPage::of(range(1, 26), 2, 25, false, 0);
        self::assertSame([[26], 26, 2, 2], [$page->rows, $page->total, $page->page, $page->pages]);
        $first = ResultPage::of(range(1, 26), 1, 25, false, 0);
        self::assertSame([range(1, 25), 26, 1, 2], [$first->rows, $first->total, $first->page, $first->pages]);
    }

    public function testARequestedPageOutsideTheListIsMovedToTheNearestPage(): void
    {
        $rows = ['a', 'b', 'c', 'd', 'e'];
        self::assertSame([['a', 'b'], 1], [ResultPage::of($rows, 0, 2, false, 0)->rows, ResultPage::of($rows, 0, 2, false, 0)->page]);
        self::assertSame([['a', 'b'], 1], [ResultPage::of($rows, -4, 2, false, 0)->rows, ResultPage::of($rows, -4, 2, false, 0)->page]);
        self::assertSame([['e'], 3, 3], [ResultPage::of($rows, 9, 2, false, 0)->rows, ResultPage::of($rows, 9, 2, false, 0)->page, ResultPage::of($rows, 9, 2, false, 0)->pages]);
    }

    public function testAPageCanHoldASingleRow(): void
    {
        $page = ResultPage::of(['a', 'b', 'c'], 3, 1, false, 0);
        self::assertSame([['c'], 3, 3], [$page->rows, $page->page, $page->pages]);
    }

    public function testAPageSizeBelowOneYieldsNoRowsInsteadOfFailing(): void
    {
        $page = ResultPage::of(['a', 'b'], 1, 0, false, 0);
        self::assertSame([[], 2, 1, 2], [$page->rows, $page->total, $page->page, $page->pages]);
    }

    public function testAnEmptyListHasOnePageWithoutRows(): void
    {
        $page = ResultPage::of([], 3, 25, false, 0);
        self::assertSame([[], 0, 1, 1], [$page->rows, $page->total, $page->page, $page->pages]);
    }

    public function testAPageCarriesWhatTheAnalysisKnowsAboutThePeriod(): void
    {
        $page = ResultPage::of(['a'], 1, 25, true, 7);
        self::assertSame([true, 7], [$page->truncated, $page->observed]);
        // Unless it is told otherwise, a page reports no decision in observe mode.
        self::assertSame(0, (new ResultPage([], 0, 1, 1, false))->observed);
    }
}
