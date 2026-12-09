<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ViewQueryTest extends TestCase
{
    public function testWithoutInputTheDefaultsApply(): void
    {
        self::assertEquals(new ViewQuery(), ViewQuery::fromInput([]));
        self::assertEquals(new ViewQuery(Period::Day, '', '', '', '', 'risk', true, 1), new ViewQuery());
        self::assertSame(['period' => '24h'], (new ViewQuery())->arguments());
        self::assertFalse((new ViewQuery())->filtered());
    }

    public function testValidInputIsTakenOver(): void
    {
        $query = ViewQuery::fromInput(
            [
                'period'    => '30d',
                'caller'    => 'vendor/importer',
                'decision'  => 'would_deny',
                'level'     => 'high',
                'search'    => '  api.example  ',
                'sort'      => 'lastSeen',
                'direction' => 'asc',
                'page'      => '3',
            ],
        );
        self::assertEquals(new ViewQuery(Period::Month, 'vendor/importer', 'would_deny', 'high', 'api.example', 'lastSeen', false, 3), $query);
        self::assertSame(
            ['period' => '30d', 'caller' => 'vendor/importer', 'decision' => 'would_deny', 'level' => 'high', 'search' => 'api.example', 'sort' => 'lastSeen', 'direction' => 'asc', 'page' => '3'],
            $query->arguments(),
        );
        self::assertTrue($query->filtered());
        self::assertEquals($query, ViewQuery::fromInput($query->arguments()));
    }

    /** @param array<array-key,mixed> $input */
    #[DataProvider('rejected')]
    public function testAnythingElseFallsBackToTheDefault(array $input): void
    {
        self::assertEquals(new ViewQuery(), ViewQuery::fromInput($input));
    }

    /** @return iterable<string,array{array<array-key,mixed>}> */
    public static function rejected(): iterable
    {
        yield 'unknown period' => [['period' => '1y']];
        yield 'period as array' => [['period' => ['24h']]];
        yield 'caller with markup' => [['caller' => '<script>alert(1)</script>']];
        yield 'caller with two slashes' => [['caller' => 'a/b/c']];
        yield 'caller with line break' => [['caller' => "news\n"]];
        yield 'caller too long' => [['caller' => str_repeat('a', 61)]];
        yield 'caller as array' => [['caller' => ['news']]];
        yield 'unknown decision' => [['decision' => 'approve']];
        yield 'decision in upper case' => [['decision' => 'DENY']];
        yield 'unknown level' => [['level' => 'low']];
        yield 'unknown sort column' => [['sort' => 'hits; DROP TABLE x']];
        yield 'direction other than asc' => [['direction' => 'ASC; --']];
        yield 'search with control character' => [['search' => "a\x00b"]];
        yield 'search with a line break' => [['search' => "a\nb"]];
        yield 'search with invalid UTF-8' => [['search' => "a\xffb"]];
        yield 'search with an invisible format character' => [['search' => "a\u{200B}b"]];
        yield 'search of white space only' => [['search' => "  \t "]];
        yield 'search too long' => [['search' => str_repeat('a', 256)]];
        yield 'search as array' => [['search' => ['x']]];
        yield 'page zero' => [['page' => '0']];
        yield 'negative page' => [['page' => '-1']];
        yield 'page with text' => [['page' => '2 OR 1=1']];
        yield 'page with too many digits' => [['page' => '1234567']];
        yield 'page as float' => [['page' => 2.5]];
        yield 'page as array' => [['page' => [2]]];
    }

    public function testSearchKeepsPrintableTextForTheTemplateToEscape(): void
    {
        self::assertSame('"><svg/onload=1>', ViewQuery::fromInput(['search' => '"><svg/onload=1>'])->search);
        self::assertSame('Zahlungsdienst Prüfung', ViewQuery::fromInput(['search' => ' Zahlungsdienst Prüfung '])->search);
        self::assertSame(str_repeat('ä', 255), ViewQuery::fromInput(['search' => str_repeat('ä', 255)])->search);
        self::assertSame('', ViewQuery::fromInput(['search' => str_repeat('ä', 256)])->search);
        self::assertSame(100000, ViewQuery::fromInput(['page' => '999999'])->page);
        self::assertSame(7, ViewQuery::fromInput(['page' => 7])->page);
    }

    public function testDerivedQueriesKeepTheFiltersAndResetThePage(): void
    {
        $query = new ViewQuery(Period::Week, 'news', 'deny', 'medium', 'api', 'total', true, 4);
        self::assertEquals(new ViewQuery(Period::Week, 'news', 'deny', 'medium', 'api', 'total', true, 2), $query->withPage(2));
        self::assertSame(1, $query->withPage(-5)->page);
        self::assertEquals(new ViewQuery(Period::Day, 'news', 'deny', 'medium', 'api', 'total', true, 1), $query->withPeriod(Period::Day));
        self::assertEquals(new ViewQuery(Period::Week), $query->reset());
        // The current column toggles its direction, another column starts descending, labels ascending.
        self::assertEquals(new ViewQuery(Period::Week, 'news', 'deny', 'medium', 'api', 'total', false, 1), $query->withSort('total'));
        self::assertTrue($query->withSort('total')->withSort('total')->descending);
        self::assertEquals(new ViewQuery(Period::Week, 'news', 'deny', 'medium', 'api', 'blocked', true, 1), $query->withSort('blocked'));
        self::assertFalse($query->withSort('label')->descending);
        self::assertTrue($query->withSort('label')->withSort('label')->descending);
    }
}
