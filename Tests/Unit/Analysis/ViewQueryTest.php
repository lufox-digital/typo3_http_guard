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
        self::assertEquals(new ViewQuery(Period::Day, '', '', '', '', '', 'level', true, 1), new ViewQuery());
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
                'binding'   => 'without',
                'search'    => '  api.example  ',
                'sort'      => 'lastViolation',
                'direction' => 'asc',
                'page'      => '3',
            ],
        );
        self::assertEquals(new ViewQuery(Period::Month, 'vendor/importer', 'would_deny', 'high', 'without', 'api.example', 'lastViolation', false, 3), $query);
        self::assertSame(
            ['period' => '30d', 'caller' => 'vendor/importer', 'decision' => 'would_deny', 'level' => 'high', 'binding' => 'without', 'search' => 'api.example', 'sort' => 'lastViolation', 'direction' => 'asc', 'page' => '3'],
            $query->arguments(),
        );
        self::assertTrue($query->filtered());
        self::assertEquals($query, ViewQuery::fromInput($query->arguments()));
    }

    /** @param array<string,string> $input */
    #[DataProvider('exact')]
    public function testALinkSelectsOneProfileAndOneDestination(array $input): void
    {
        $query = ViewQuery::fromInput($input);
        self::assertSame(['period' => '24h'] + $input, $query->arguments());
        self::assertSame([$input['profile'] ?? '', $input['destination'] ?? ''], [$query->profile, $query->destination]);
        self::assertTrue($query->filtered());
    }

    /** @return iterable<string,array{array<string,string>}> */
    public static function exact(): iterable
    {
        yield 'profile' => [['profile' => 'erp']];
        yield 'profile with every permitted character' => [['profile' => '0Erp_v2.write-A']];
        yield 'longest profile name' => [['profile' => str_repeat('a', 64)]];
        yield 'profile and destination' => [['profile' => 'erp', 'destination' => 'https://erp.example']];
        yield 'host with a port' => [['destination' => 'https://erp.example:8443']];
        yield 'another scheme' => [['destination' => 'ftpes://files.example:21']];
        yield 'IPv4 address' => [['destination' => 'http://192.0.2.10']];
        yield 'IPv6 address' => [['destination' => 'https://[2001:db8::1]:8443']];
        yield 'mapped IPv6 address' => [['destination' => 'https://[::ffff:192.0.2.10]']];
        yield 'pseudonym' => [['destination' => 'https://' . str_repeat('0a', 32) . ':8443']];
        yield 'host without scheme' => [['destination' => 'erp.example']];
        yield 'longest host name' => [['destination' => 'https://' . str_repeat('a', 253)]];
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
        yield 'profile with markup' => [['profile' => '<b>erp</b>']];
        yield 'profile that begins with a hyphen' => [['profile' => '-erp']];
        yield 'profile with line break' => [['profile' => "erp\n"]];
        yield 'profile too long' => [['profile' => str_repeat('a', 65)]];
        yield 'profile as array' => [['profile' => ['erp']]];
        yield 'destination with a path' => [['destination' => 'https://erp.example/orders']];
        yield 'destination with credentials' => [['destination' => 'https://user@erp.example']];
        yield 'destination with markup' => [['destination' => 'https://<script>']];
        yield 'destination in upper case' => [['destination' => 'https://ERP.example']];
        yield 'destination with line break' => [['destination' => "https://erp.example\n"]];
        yield 'destination with port zero' => [['destination' => 'https://erp.example:0']];
        yield 'destination with too long a port' => [['destination' => 'https://erp.example:123456']];
        yield 'IPv6 address without brackets' => [['destination' => 'https://2001:db8::1']];
        yield 'destination that is only a scheme' => [['destination' => 'https://']];
        yield 'host name too long' => [['destination' => 'https://' . str_repeat('a', 254)]];
        yield 'destination as array' => [['destination' => ['https://erp.example']]];
        yield 'unknown decision' => [['decision' => 'approve']];
        yield 'decision in upper case' => [['decision' => 'DENY']];
        yield 'level of a subject without anything to check' => [['level' => 'none']];
        yield 'unknown profile filter' => [['binding' => 'maybe']];
        yield 'profile filter as array' => [['binding' => ['with']]];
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

    public function testEveryFilterCountsAsOne(): void
    {
        foreach (['caller' => 'news', 'profile' => 'erp', 'destination' => 'https://api.example', 'decision' => 'sent_anyway', 'level' => 'low', 'binding' => 'with', 'search' => 'api'] as $name => $value) {
            $query = ViewQuery::fromInput([$name => $value]);
            self::assertTrue($query->filtered(), $name);
            self::assertSame(['period' => '24h', $name => $value], $query->arguments());
        }
        self::assertFalse((new ViewQuery(Period::Month, sort: 'total', descending: false, page: 3))->filtered());
    }

    public function testThePeriodOfTheUserAppliesOnlyWithoutOneInTheAddress(): void
    {
        self::assertSame(Period::Month, ViewQuery::fromInput([], Period::Month)->period);
        self::assertSame(Period::Week, ViewQuery::fromInput(['period' => '7d'], Period::Month)->period);
        self::assertSame(Period::Day, ViewQuery::fromInput(['period' => 'nonsense'], Period::Month)->period);
    }

    public function testDerivedQueriesKeepTheFiltersAndResetThePage(): void
    {
        $query = new ViewQuery(Period::Week, 'news', 'deny', 'medium', 'with', 'api', 'total', true, 4);
        self::assertEquals($query, $query->with([]));
        self::assertEquals(new ViewQuery(Period::Week, 'news', 'deny', 'medium', 'with', 'api', 'total', true, 2), $query->withPage(2));
        self::assertSame(1, $query->withPage(-5)->page);
        self::assertEquals(new ViewQuery(Period::Day, 'news', 'deny', 'medium', 'with', 'api', 'total', true, 1), $query->withPeriod(Period::Day));
        self::assertEquals(new ViewQuery(Period::Week), $query->reset());
        self::assertEquals(new ViewQuery(Period::Week, 'news', 'deny', 'medium', 'with'), $query->keep(['caller', 'decision', 'level', 'binding']));
        self::assertEquals(new ViewQuery(Period::Week, level: 'medium'), $query->keep(['level', 'search', 'sort']));
        self::assertEquals($query->reset(), $query->keep([]));
        self::assertEquals(
            new ViewQuery(Period::Month, 'shop', 'allow', 'low', 'without', 'erp', 'blocked', false, 9),
            $query->with(['period' => Period::Month, 'caller' => 'shop', 'decision' => 'allow', 'level' => 'low', 'binding' => 'without', 'search' => 'erp', 'sort' => 'blocked', 'descending' => false, 'page' => 9]),
        );
        $exact = new ViewQuery(Period::Week, 'news', sort: 'total', page: 4, profile: 'erp', destination: 'https://api.example');
        self::assertEquals($exact, $exact->with([]));
        self::assertEquals(new ViewQuery(Period::Week, 'news', sort: 'total', page: 2, profile: 'erp', destination: 'https://api.example'), $exact->withPage(2));
        self::assertEquals(new ViewQuery(Period::Week, 'news', sort: 'total', page: 4, profile: 'shop', destination: 'https://shop.example'), $exact->with(['profile' => 'shop', 'destination' => 'https://shop.example']));
        self::assertEquals(new ViewQuery(Period::Week, profile: 'erp'), $exact->keep(['profile']));
        self::assertEquals(new ViewQuery(Period::Week, 'news', destination: 'https://api.example'), $exact->keep(['caller', 'destination']));
        self::assertEquals(new ViewQuery(Period::Week), $exact->reset());
        // The current column toggles its direction, another column starts descending, a text ascending.
        self::assertEquals(new ViewQuery(Period::Week, 'news', 'deny', 'medium', 'with', 'api', 'total', false, 1), $query->withSort('total'));
        self::assertTrue($query->withSort('total')->withSort('total')->descending);
        self::assertEquals(new ViewQuery(Period::Week, 'news', 'deny', 'medium', 'with', 'api', 'blocked', true, 1), $query->withSort('blocked'));
        foreach (['label', 'destination'] as $text) {
            self::assertFalse($query->withSort($text)->descending);
            self::assertTrue($query->withSort($text)->withSort($text)->descending);
        }
    }
}
