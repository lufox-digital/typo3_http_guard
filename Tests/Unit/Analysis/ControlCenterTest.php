<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use Netresearch\NrHttpGuard\Analysis\Destination;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\Profile;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\Reason;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Analysis\TrendPoint;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Analysis\ViolationReport;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Tests\Fixtures\ControlCenters;
use PHPUnit\Framework\TestCase;

/** The clock stands at 2026-10-09T12:20:00Z, see ControlCenters. */
final class ControlCenterTest extends TestCase
{
    use ControlCenters;

    private string $timezone = 'UTC';

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        $this->closeControlCenter();
    }

    public function testTotalsCountTheDecisionsOfEachPeriodAndNothingOlder(): void
    {
        $center = $this->controlCenter();
        $this->record(
            $this->decided(0, ['hits' => 5]),
            $this->decided(23, ['decision' => 'deny', 'reasonCode' => 'address_forbidden', 'hits' => 2]),
            $this->decided(24, ['hits' => 100]),
            $this->decided(167, ['decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'endpoint_mismatch', 'hits' => 3]),
            $this->decided(168, ['hits' => 1000]),
            $this->decided(719, ['decision' => 'unverifiable', 'guardMode' => 'observe', 'reasonCode' => 'resolution_unverified', 'hits' => 4]),
            $this->decided(720, ['hits' => 9999]),
        );
        self::assertSame(
            [
                '24h' => ['allowed' => 5, 'blocked' => 2, 'wouldDeny' => 0, 'unverifiable' => 0, 'total' => 7],
                '7d'  => ['allowed' => 105, 'blocked' => 2, 'wouldDeny' => 3, 'unverifiable' => 0, 'total' => 110],
                '30d' => ['allowed' => 1105, 'blocked' => 2, 'wouldDeny' => 3, 'unverifiable' => 4, 'total' => 1114],
            ],
            $center->totals(),
        );
        // The same periods limit the reports.
        self::assertSame([7, 110, 1114], array_map(
            static fn (Period $period): int => $center->extensions(new ViewQuery($period))->rows[0]->facts->total,
            Period::cases(),
        ));
    }

    public function testTheTrendHasOnePointPerHourForADayAndOnePerCalendarDayOtherwise(): void
    {
        $center = $this->controlCenter();
        $this->record(
            $this->decided(0, ['hits' => 5]),
            $this->decided(23, ['decision' => 'deny', 'reasonCode' => 'address_forbidden', 'hits' => 2]),
            $this->decided(24, ['hits' => 100]),
            $this->decided(167, ['decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'endpoint_mismatch', 'hits' => 3]),
            $this->decided(168, ['hits' => 1000]),
            $this->decided(719, ['decision' => 'unverifiable', 'guardMode' => 'observe', 'reasonCode' => 'resolution_unverified', 'hits' => 4]),
        );
        $day = $center->trend(Period::Day);
        self::assertCount(24, $day);
        self::assertEquals(new TrendPoint(self::CENTER_HOUR - 23 * 3600, self::CENTER_HOUR - 22 * 3600, 0, 2, 0), $day[0]);
        // The current hour is still running.
        self::assertEquals(new TrendPoint(self::CENTER_HOUR, self::CENTER_NOW, 5, 0, 0, TrendPoint::COVERAGE_PARTIAL), $day[23]);
        self::assertSame(7, array_sum(array_map(static fn (TrendPoint $point): int => $point->total(), $day)));

        $week = $center->trend(Period::Week);
        self::assertSame(['10-02', '10-03', '10-04', '10-05', '10-06', '10-07', '10-08', '10-09'], array_map(self::day(...), $week));
        self::assertSame([0, 0, 3], [$week[0]->allowed, $week[0]->blocked, $week[0]->sentAnyway]);
        self::assertSame([100, 2, 0], [$week[6]->allowed, $week[6]->blocked, $week[6]->sentAnyway]);
        self::assertSame([5, 0, 0], [$week[7]->allowed, $week[7]->blocked, $week[7]->sentAnyway]);
        self::assertSame(self::CENTER_HOUR - 167 * 3600, $week[0]->start);

        $month = $center->trend(Period::Month);
        self::assertCount(31, $month);
        self::assertSame(['09-09', 4], [self::day($month[0]), $month[0]->sentAnyway]);
        self::assertSame(1114, array_sum(array_map(static fn (TrendPoint $point): int => $point->total(), $month)));
    }

    public function testTheTrendMarksColumnsThatCoverOnlyPartOfTheirDay(): void
    {
        $center = $this->controlCenter();
        $week   = $center->trend(Period::Week);
        // The period begins at 13:00 on the first day and the current day is still running.
        self::assertSame(
            [
                ['10-02', TrendPoint::COVERAGE_PARTIAL, self::CENTER_HOUR - 167 * 3600, self::CENTER_HOUR - 156 * 3600],
                ['10-03', TrendPoint::COVERAGE_FULL, self::CENTER_HOUR - 156 * 3600, self::CENTER_HOUR - 132 * 3600],
                ['10-08', TrendPoint::COVERAGE_FULL, self::CENTER_HOUR - 36 * 3600, self::CENTER_HOUR - 12 * 3600],
                ['10-09', TrendPoint::COVERAGE_PARTIAL, self::CENTER_HOUR - 12 * 3600, self::CENTER_NOW],
            ],
            array_map(static fn (TrendPoint $point): array => [self::day($point), $point->coverage, $point->start, $point->until], [$week[0], $week[1], $week[6], $week[7]]),
        );
        // Where the period begins at midnight, the first day is complete: 12:20 UTC is 23:20 in Noumea.
        date_default_timezone_set('Pacific/Noumea');
        $local = $this->controlCenter()->trend(Period::Week);
        self::assertSame(['10-03', '10-04', '10-05', '10-06', '10-07', '10-08', '10-09'], array_map(self::day(...), $local));
        self::assertSame(
            [TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_PARTIAL],
            array_column($local, 'coverage'),
        );
        // Where it begins at 01:00, the first day lacks its first hour: 12:20 UTC is 00:20 in Tarawa.
        date_default_timezone_set('Pacific/Tarawa');
        $first = $this->controlCenter()->trend(Period::Week)[0];
        self::assertSame(['10-03', TrendPoint::COVERAGE_PARTIAL, self::CENTER_HOUR - 167 * 3600], [self::day($first), $first->coverage, $first->start]);
    }

    public function testTheTrendMarksTheDaysBeforeTheRetentionPeriod(): void
    {
        $center = $this->controlCenter([], new StatisticsSettings(enabled: true, retentionDays: 7));
        // The hours 200 and 170 lie before the retention period and are not yet removed.
        $this->record($this->decided(200, ['hits' => 4]), $this->decided(170, ['hits' => 2]), $this->decided(160, ['hits' => 1]));
        $month = $center->trend(Period::Month);
        self::assertCount(31, $month);
        self::assertSame(array_fill(0, 23, TrendPoint::COVERAGE_EXPIRED), array_column(array_slice($month, 0, 23), 'coverage'));
        self::assertSame(['10-01', 0], [self::day($month[22]), $month[22]->total()]);
        // The retention period begins at 12:00 on 10-02: that day is only partly kept.
        self::assertSame(['10-02', TrendPoint::COVERAGE_PARTIAL, self::CENTER_HOUR - 168 * 3600, self::CENTER_HOUR - 156 * 3600, 1], [self::day($month[23]), $month[23]->coverage, $month[23]->start, $month[23]->until, $month[23]->total()]);
        self::assertSame(TrendPoint::COVERAGE_FULL, $month[24]->coverage);
        // The figures of the period leave those hours out as well, whether they are removed yet or not.
        self::assertSame(1, $center->totals()['30d']['total']);
        self::assertSame(1, $center->extensions(new ViewQuery(Period::Month))->rows[0]->facts->total);
        // A week fits into seven days of retention: only the period cuts its first day.
        $week = $center->trend(Period::Week);
        self::assertSame([TrendPoint::COVERAGE_PARTIAL, self::CENTER_HOUR - 167 * 3600, 1], [$week[0]->coverage, $week[0]->start, $week[0]->total()]);
    }

    public function testADayWhoseLastHourBeginsTheRetentionPeriodIsPartlyKept(): void
    {
        // 12:20 UTC is 23:20 in Noumea: one day of retention begins at 23:00 on the day before.
        date_default_timezone_set('Pacific/Noumea');
        $center = $this->controlCenter([], new StatisticsSettings(enabled: true, retentionDays: 1));
        $this->record($this->decided(24, ['hits' => 3]), $this->decided(25, ['hits' => 5]));
        $week = $center->trend(Period::Week);
        self::assertSame(
            [['10-07', TrendPoint::COVERAGE_EXPIRED, 0], ['10-08', TrendPoint::COVERAGE_PARTIAL, 3], ['10-09', TrendPoint::COVERAGE_PARTIAL, 0]],
            array_map(static fn (TrendPoint $point): array => [self::day($point), $point->coverage, $point->total()], array_slice($week, 4)),
        );
        self::assertSame([self::CENTER_HOUR - 24 * 3600, self::CENTER_HOUR - 23 * 3600], [$week[5]->start, $week[5]->until]);
    }

    public function testTheRetentionPeriodBeginsWithTheHourThatHoldsTheSameMomentDaysAgo(): void
    {
        $settings = new StatisticsSettings(enabled: true, retentionDays: 1);
        // At 12:00:00 sharp, one day of retention begins with the hour from 12:00 the day before.
        $sharp = $this->controlCenter([], $settings, now: self::CENTER_HOUR);
        $this->record($this->decided(24, ['hits' => 3]), $this->decided(25, ['hits' => 5]));
        self::assertSame(3, $sharp->totals()['7d']['total']);
        // At 12:59:59 that hour still counts: the period reaches back 86400 seconds into it.
        $late = $this->controlCenter([], $settings, now: self::CENTER_HOUR + 3599);
        $this->record($this->decided(24, ['hits' => 3]), $this->decided(25, ['hits' => 5]));
        self::assertSame(3, $late->totals()['7d']['total']);
    }

    public function testTheFiguresOfAPeriodCoverOnlyHoursThatAreStillKept(): void
    {
        $center = $this->controlCenter([], new StatisticsSettings(enabled: true, retentionDays: 7));
        self::assertSame(['from' => self::CENTER_HOUR - 23 * 3600, 'until' => self::CENTER_NOW], $center->span(Period::Day));
        self::assertSame(['from' => self::CENTER_HOUR - 167 * 3600, 'until' => self::CENTER_NOW], $center->span(Period::Week));
        self::assertSame(['from' => self::CENTER_HOUR - 168 * 3600, 'until' => self::CENTER_NOW], $center->span(Period::Month));
    }

    public function testExtensionsAreReportedPerCallerAndOrderedByLevelFirst(): void
    {
        $center = $this->controlCenter();
        $this->standardData();
        $page = $center->extensions(new ViewQuery());
        self::assertSame([5, 1, 1, false], [$page->total, $page->page, $page->pages, $page->facts->truncated]);
        self::assertSame(
            [
                ['.unknown', SubjectReport::KIND_UNKNOWN, '', 'critical', 1],
                ['vendor/importer', SubjectReport::KIND_LIBRARY, '', 'medium', 3],
                ['shop', SubjectReport::KIND_EXTENSION, 'Shop', 'medium', 10],
                ['news', SubjectReport::KIND_EXTENSION, 'News', 'none', 40],
                ['core', SubjectReport::KIND_CORE, 'TYPO3 Core', 'none', 2],
            ],
            array_map(static fn (SubjectReport $row): array => [$row->key, $row->kind, $row->title, $row->assessment->level, $row->facts->total], $page->rows),
        );
        self::assertSame([Reason::ADDRESS_METADATA, RiskAssessor::HINT_CLEARTEXT], array_column($page->rows[0]->assessment->factors, 'id'));
        self::assertNull($page->rows[0]->destination);
        self::assertSame(['.unknown', 'core', 'news', 'shop', 'vendor/importer'], $center->callerLabels(Period::Day));
    }

    public function testExtensionFiltersNarrowTheResult(): void
    {
        $center = $this->controlCenter();
        $this->standardData();
        $keys = static fn (ViewQuery $query): array => array_column($center->extensions($query)->rows, 'key');
        self::assertSame(['shop'], $keys(new ViewQuery(caller: 'shop')));
        self::assertSame([], $keys(new ViewQuery(caller: 'not_recorded')));
        self::assertSame(['vendor/importer'], $keys(new ViewQuery(decision: 'deny')));
        self::assertSame(['.unknown'], $keys(new ViewQuery(decision: 'would_deny')));
        self::assertSame(['.unknown'], $keys(new ViewQuery(decision: ViewQuery::DECISION_SENT_ANYWAY)));
        self::assertSame([], $keys(new ViewQuery(decision: 'unverifiable')));
        self::assertSame(['shop', 'news', 'core'], $keys(new ViewQuery(decision: 'allow')));
        self::assertSame(['.unknown', 'vendor/importer', 'shop'], $keys(new ViewQuery(level: RiskAssessor::LEVEL_LOW)));
        self::assertSame(['.unknown', 'vendor/importer', 'shop'], $keys(new ViewQuery(level: RiskAssessor::LEVEL_MEDIUM)));
        self::assertSame(['.unknown'], $keys(new ViewQuery(level: RiskAssessor::LEVEL_HIGH)));
        self::assertSame(['.unknown'], $keys(new ViewQuery(level: RiskAssessor::LEVEL_CRITICAL)));
        self::assertSame(['news'], $keys(new ViewQuery(binding: ViewQuery::BINDING_WITH)));
        self::assertSame(['.unknown', 'vendor/importer', 'shop', 'core'], $keys(new ViewQuery(binding: ViewQuery::BINDING_WITHOUT)));
        self::assertSame(['shop'], $keys(new ViewQuery(search: 'SHO')));
        self::assertSame(['core'], $keys(new ViewQuery(search: 'typo3')));
        // Callers without a package title are found by their label.
        self::assertSame(['vendor/importer'], $keys(new ViewQuery(search: 'IMPORTER')));
        self::assertSame(['.unknown'], $keys(new ViewQuery(search: '.unknown')));
        self::assertSame([], $keys(new ViewQuery(search: 'shopshop')));
        self::assertSame([], $keys(new ViewQuery(search: 'shop', level: RiskAssessor::LEVEL_HIGH)));
    }

    public function testExtensionsCanBeSortedByEveryColumnInBothDirections(): void
    {
        $center = $this->controlCenter();
        $this->standardData();
        $keys = static fn (string $sort, bool $descending = true): array => array_column(
            $center->extensions(new ViewQuery(sort: $sort, descending: $descending))->rows,
            'key',
        );
        // Equal values: more violations first, then more decisions, whatever the direction.
        self::assertSame(['news', 'core', 'vendor/importer', 'shop', '.unknown'], $keys('level', false));
        self::assertSame(['news', 'shop', 'vendor/importer', 'core', '.unknown'], $keys('total'));
        self::assertSame(['.unknown', 'core', 'vendor/importer', 'shop', 'news'], $keys('total', false));
        self::assertSame(['.unknown', 'core', 'news', 'shop', 'vendor/importer'], $keys('label', false));
        self::assertSame(['vendor/importer', 'shop', 'news', 'core', '.unknown'], $keys('label'));
        self::assertSame(['vendor/importer', '.unknown', 'news', 'shop', 'core'], $keys('lastViolation'));
        self::assertSame(['news', 'shop', 'core', '.unknown', 'vendor/importer'], $keys('lastViolation', false));
        self::assertSame(['vendor/importer', '.unknown', 'news', 'shop', 'core'], $keys('blocked'));
        self::assertSame(['.unknown', 'news', 'shop', 'core', 'vendor/importer'], $keys('blocked', false));
        self::assertSame(['.unknown', 'vendor/importer', 'news', 'shop', 'core'], $keys('sentAnyway'));
        self::assertSame(['vendor/importer', 'news', 'shop', 'core', '.unknown'], $keys('sentAnyway', false));
    }

    public function testResultsArePagedAndThePageIsClampedToTheExistingPages(): void
    {
        $center = $this->controlCenter();
        $this->standardData();
        $query = new ViewQuery(sort: 'label', descending: false);
        $first = $center->extensions($query, 2);
        self::assertSame([['.unknown', 'core'], 5, 1, 3], [array_column($first->rows, 'key'), $first->total, $first->page, $first->pages]);
        $last = $center->extensions($query->withPage(3), 2);
        self::assertSame([['vendor/importer'], 3, 3], [array_column($last->rows, 'key'), $last->page, $last->pages]);
        $beyond = $center->extensions($query->withPage(99), 2);
        self::assertSame([['vendor/importer'], 3], [array_column($beyond->rows, 'key'), $beyond->page]);
        $empty = $center->extensions(new ViewQuery(caller: 'nobody', page: 4), 2);
        self::assertSame([[], 0, 1, 1], [$empty->rows, $empty->total, $empty->page, $empty->pages]);
    }

    public function testDestinationsAreReportedPerAddressWithTheProfilesThatNameThem(): void
    {
        $center = $this->controlCenter(['endpoints' => ['erp' => self::profile(), 'erp-write' => self::profile(), 'pay' => self::profile(['origin' => 'https://pay.example'])]]);
        $this->standardData();
        $this->record(
            $this->decided(0, ['caller' => 'shop', 'host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'scheme' => '', 'port' => 0, 'decision' => 'deny', 'reasonCode' => 'option_forbidden', 'addressClass' => 'unknown']),
            $this->decided(0, ['caller' => 'shop', 'host' => '', 'hostMode' => StatisticsEntry::HOST_FOLDED, 'port' => 0, 'hits' => 7]),
        );
        $page = $center->destinations(new ViewQuery(sort: 'label', descending: false));
        self::assertSame(
            [
                ['none  0 ', StatisticsEntry::HOST_NONE, '', []],
                ['folded https 0 ', StatisticsEntry::HOST_FOLDED, '', []],
                ['plain http 80 169.254.169.254', StatisticsEntry::HOST_PLAIN, 'http://169.254.169.254', []],
                // The profile "pay" names the origin with TLS, not this one.
                ['plain http 80 pay.example', StatisticsEntry::HOST_PLAIN, 'http://pay.example', []],
                ['plain https 443 erp.test', StatisticsEntry::HOST_PLAIN, 'https://erp.test', ['erp', 'erp-write']],
                ['plain https 443 get.typo3.org', StatisticsEntry::HOST_PLAIN, 'https://get.typo3.org', []],
                ['plain https 443 intranet.test', StatisticsEntry::HOST_PLAIN, 'https://intranet.test', []],
            ],
            array_map(static fn (SubjectReport $row): array => [$row->key, $row->kind, $row->destination?->address(), $row->profiles], $page->rows),
        );
        self::assertSame('critical', $page->rows[2]->assessment->level);
        self::assertSame(['shop' => 10], $page->rows[3]->facts->callers);

        $hosts = static fn (ViewQuery $query): array => array_map(static fn (SubjectReport $row): string => $row->destination?->host ?: $row->kind, $center->destinations($query)->rows);
        self::assertSame(['pay.example'], $hosts(new ViewQuery(search: 'Example')));
        self::assertSame(['erp.test', 'intranet.test'], $hosts(new ViewQuery(search: '.test', sort: 'label', descending: false)));
        self::assertSame(['intranet.test', 'erp.test', 'get.typo3.org'], $hosts(new ViewQuery(search: 'https://')));
        self::assertSame(['erp.test'], $hosts(new ViewQuery(search: 'ERP-Write')));
        self::assertSame([], $hosts(new ViewQuery(search: 'folded')));
        self::assertSame(['pay.example', 'none', 'folded'], $hosts(new ViewQuery(caller: 'shop')));
        self::assertSame(['intranet.test', 'none'], $hosts(new ViewQuery(decision: 'deny')));
        self::assertSame(['169.254.169.254'], $hosts(new ViewQuery(level: RiskAssessor::LEVEL_HIGH)));
        self::assertSame(['erp.test'], $hosts(new ViewQuery(binding: ViewQuery::BINDING_WITH)));
        self::assertSame(['169.254.169.254', 'intranet.test', 'pay.example', 'folded', 'get.typo3.org'], $hosts(new ViewQuery(binding: ViewQuery::BINDING_WITHOUT)));
    }

    public function testSchemeAndPortTellDestinationsApart(): void
    {
        $center = $this->controlCenter(['endpoints' => ['write' => self::profile(['origin' => 'https://erp.test:8443']), 'read' => self::profile(['origin' => 'https://erp.test'])]]);
        $this->record(
            $this->decided(0, ['host' => 'erp.test', 'hits' => 3]),
            $this->decided(0, ['host' => 'erp.test', 'port' => 8443, 'hits' => 2]),
            $this->decided(0, ['host' => 'erp.test', 'scheme' => 'http', 'port' => 80]),
            $this->decided(0, ['host' => '[2001:db8::1]', 'hits' => 9]),
        );
        self::assertSame(
            [['https://[2001:db8::1]', []], ['https://erp.test', ['read']], ['https://erp.test:8443', ['write']], ['http://erp.test', []]],
            array_map(static fn (SubjectReport $row): array => [$row->destination?->address(), $row->profiles], $center->destinations(new ViewQuery(sort: 'total'))->rows),
        );
        self::assertCount(4, $center->extensions(new ViewQuery())->rows[0]->facts->destinations);
    }

    public function testPseudonymsAreFoundByTheCompleteHostNameTheirStartOrTheirProfile(): void
    {
        $center = $this->controlCenter(['logging' => ['hostMode' => 'hash'], 'endpoints' => ['billing' => self::profile()]], new StatisticsSettings(enabled: true, deriveDestinationKey: true));
        $erp    = $this->stored('erp.test');
        $other  = $this->stored('partner.example');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $erp);
        $this->record(
            $this->decided(0, ['host' => $erp, 'hostMode' => StatisticsEntry::HOST_HMAC, 'profileId' => 'billing', 'hits' => 4]),
            $this->decided(0, ['host' => $other, 'hostMode' => StatisticsEntry::HOST_HMAC, 'hits' => 2]),
        );
        self::assertSame(
            [
                [StatisticsEntry::HOST_HMAC, $erp, 'https://' . substr($erp, 0, 12), ['billing']],
                [StatisticsEntry::HOST_HMAC, $other, 'https://' . substr($other, 0, 12), []],
            ],
            array_map(static fn (SubjectReport $row): array => [$row->kind, $row->destination?->host, $row->destination?->address(), $row->profiles], $center->destinations(new ViewQuery(sort: 'total'))->rows),
        );
        $hosts = static fn (string $search): array => array_map(static fn (SubjectReport $row): ?string => $row->destination?->host, $center->destinations(new ViewQuery(search: $search))->rows);
        self::assertSame([$erp], $hosts('erp.test'));
        self::assertSame([$erp], $hosts('ERP.TEST'));
        self::assertSame([$other], $hosts('partner.example'));
        self::assertSame([$erp], $hosts(substr($erp, 0, 6)));
        self::assertSame([$erp], $hosts(strtoupper(substr($erp, 0, 20))));
        // The address as the module shows it.
        self::assertSame([$other], $hosts('https://' . substr($other, 0, 12)));
        self::assertSame([$erp], $hosts('Bill'));
        // A pseudonym cannot be searched by a part of the host name, nor by a few characters.
        self::assertSame([], $hosts('erp'));
        self::assertSame([], $hosts('partner'));
        self::assertSame([], $hosts(substr($other, 0, 5)));
        self::assertSame([], $hosts(substr($other, 1, 12)));

        $this->record($this->decided(0, ['host' => $other, 'hostMode' => StatisticsEntry::HOST_HMAC, 'decision' => 'deny', 'reasonCode' => 'redirect_forbidden']));
        $violations = static fn (string $search): array => array_map(static fn (ViolationReport $row): string => $row->destination->host, $center->violations(new ViewQuery(Period::Week, search: $search))->rows);
        self::assertSame([[$other], []], [$violations('partner.example'), $violations('partner')]);
    }

    public function testViolationsAreReportedPerExtensionDestinationAndRule(): void
    {
        $center = $this->controlCenter();
        $this->violations();
        $rows = $center->violations(new ViewQuery())->rows;
        self::assertSame(
            [
                ['.unknown', 'http://169.254.169.254', Reason::ADDRESS_METADATA, 'critical', 0, 1],
                ['news', 'https://erp.test', 'endpoint_mismatch', 'medium', 2, 4],
                ['vendor/importer', 'https://intranet.test', Reason::ADDRESS_INTERNAL, 'medium', 3, 0],
                ['shop', 'https://pay.example', 'redirect_forbidden', 'low', 5, 0],
                ['news', 'https://old.example', 'endpoint_mismatch', 'low', 1, 0],
            ],
            array_map(static fn (ViolationReport $row): array => [$row->caller, $row->destination->address(), $row->reason, $row->level, $row->blocked, $row->sentAnyway()], $rows),
        );
        self::assertEquals(
            new ViolationReport(
                'news',
                SubjectReport::KIND_EXTENSION,
                'News',
                new Destination(StatisticsEntry::HOST_PLAIN, 'erp.test', 'https', 443),
                'endpoint_mismatch',
                '',
                '',
                'medium',
                2,
                3,
                1,
                self::CENTER_NOW - 11000,
                self::CENTER_NOW - 50,
                self::CENTER_NOW - 50,
                self::CENTER_NOW - 11000,
                self::CENTER_NOW - 10400,
            ),
            $rows[1],
        );
        self::assertSame([6, 2], [$rows[1]->total(), $rows[1]->rank()]);
        // Never blocked and never sent anyway have no time.
        self::assertSame(['metadata_hard_deny', 0, self::CENTER_NOW - 12500], [$rows[0]->addressClass, $rows[0]->blockedUntil, $rows[0]->sentSince]);
        self::assertSame(['private_ipv4', self::CENTER_NOW - 100, 0, 0], [$rows[2]->addressClass, $rows[2]->blockedUntil, $rows[2]->sentSince, $rows[2]->sentUntil]);
        self::assertSame(['pay', ''], [$rows[3]->profile, $rows[4]->profile]);
    }

    /** A profile for the destination has no effect until the extension uses it: the report tells both apart. */
    public function testAViolationWithoutAProfileKnowsTheProfilesOfItsDestination(): void
    {
        $center = $this->controlCenter(['endpoints' => ['erp' => self::profile(['origin' => 'https://erp.test']), 'erp-write' => self::profile(['origin' => 'https://erp.test']), 'port' => self::profile(['origin' => 'https://erp.test:8443'])]]);
        $denied = ['host' => 'erp.test', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'private_ipv4'];
        $this->record(
            $this->decided(0, $denied + ['caller' => 'news']),
            $this->decided(0, $denied + ['caller' => 'shop', 'profileId' => 'erp']),
            $this->decided(0, ['host' => 'other.test'] + $denied + ['caller' => 'core']),
        );
        $profiles = [];
        foreach ($center->violations(new ViewQuery())->rows as $row) {
            $profiles[$row->caller] = [$row->profile, $row->profiles];
        }
        ksort($profiles);
        self::assertSame(['core' => ['', []], 'news' => ['', ['erp', 'erp-write']], 'shop' => ['erp', []]], $profiles);
    }

    public function testViolationsFollowTheFilters(): void
    {
        $center = $this->controlCenter();
        $this->violations();
        $hosts = static fn (ViewQuery $query, array $names = []): array => array_map(static fn (ViolationReport $row): string => $row->destination->host, $center->violations($query, names: $names)->rows);
        self::assertSame(['erp.test', 'old.example'], $hosts(new ViewQuery(caller: 'news')));
        self::assertSame(['169.254.169.254', 'erp.test', 'intranet.test'], $hosts(new ViewQuery(level: RiskAssessor::LEVEL_MEDIUM)));
        self::assertSame(['169.254.169.254', 'erp.test'], $hosts(new ViewQuery(decision: ViewQuery::DECISION_SENT_ANYWAY)));
        self::assertSame(['169.254.169.254', 'erp.test'], $hosts(new ViewQuery(decision: 'would_deny')));
        self::assertSame(['erp.test'], $hosts(new ViewQuery(decision: 'unverifiable')));
        $this->record($this->decided(0, ['caller' => 'import', 'host' => 'mostly.unverifiable', 'guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'option_forbidden']));
        $this->record($this->decided(0, ['caller' => 'import', 'host' => 'mostly.unverifiable', 'guardMode' => 'observe', 'decision' => 'unverifiable', 'reasonCode' => 'option_forbidden', 'hits' => 2]));
        self::assertSame(['mostly.unverifiable'], $hosts(new ViewQuery(caller: 'import', decision: ViewQuery::DECISION_SENT_ANYWAY, period: Period::Week)));
        self::assertSame([], $hosts(new ViewQuery(decision: 'allow')));
        self::assertSame(['pay.example'], $hosts(new ViewQuery(binding: ViewQuery::BINDING_WITH)));
        self::assertSame(['169.254.169.254', 'erp.test', 'intranet.test', 'old.example'], $hosts(new ViewQuery(binding: ViewQuery::BINDING_WITHOUT)));
        // The filter selects rows and leaves their figures and levels alone: a 0 says that there was none.
        $blocked = $center->violations(new ViewQuery(decision: 'deny'))->rows;
        self::assertSame(
            [['erp.test', 'medium', 2, 4], ['intranet.test', 'medium', 3, 0], ['pay.example', 'low', 5, 0], ['old.example', 'low', 1, 0]],
            array_map(static fn (ViolationReport $row): array => [$row->destination->host, $row->level, $row->blocked, $row->sentAnyway()], $blocked),
        );

        foreach (['NEWS' => ['erp.test', 'old.example'], 'importer' => ['intranet.test'], 'pay' => ['pay.example'], 'Endpoint_mis' => ['erp.test', 'old.example'], 'private_ipv4' => ['intranet.test'], '169.254' => ['169.254.169.254'], 'nothing' => []] as $search => $expected) {
            self::assertSame($expected, $hosts(new ViewQuery(search: $search)), $search);
        }
        // The name of a rule in the language of the reader is found as well.
        self::assertSame([], $hosts(new ViewQuery(search: 'Interne')));
        self::assertSame(['intranet.test'], $hosts(new ViewQuery(search: 'Interne'), [Reason::ADDRESS_INTERNAL => 'Ziel im internen Netz, interne Adresse']));
    }

    public function testViolationsCanBeSortedByEveryColumnInBothDirections(): void
    {
        $center = $this->controlCenter();
        $this->violations();
        $hosts = static fn (string $sort, bool $descending = true): array => array_map(
            static fn (ViolationReport $row): string => strstr($row->destination->host, '.', true) ?: '',
            $center->violations(new ViewQuery(sort: $sort, descending: $descending))->rows,
        );
        self::assertSame(['169', 'erp', 'intranet', 'pay', 'old'], $hosts('level'));
        // Equal levels: the violation with more decisions first, whatever the direction.
        self::assertSame(['pay', 'old', 'erp', 'intranet', '169'], $hosts('level', false));
        // Equal totals: the extension decides.
        self::assertSame(['erp', 'pay', 'intranet', '169', 'old'], $hosts('total'));
        self::assertSame(['169', 'old', 'intranet', 'pay', 'erp'], $hosts('total', false));
        self::assertSame(['pay', 'intranet', 'erp', 'old', '169'], $hosts('blocked'));
        self::assertSame(['erp', '169', 'pay', 'intranet', 'old'], $hosts('sentAnyway'));
        self::assertSame(['pay', 'intranet', 'old', 'erp', '169'], $hosts('firstViolation'));
        self::assertSame(['169', 'erp', 'old', 'intranet', 'pay'], $hosts('firstViolation', false));
        self::assertSame(['erp', 'intranet', 'pay', 'old', '169'], $hosts('lastViolation'));
        self::assertSame(['169', 'erp', 'old', 'pay', 'intranet'], $hosts('label', false));
        self::assertSame(['intranet', 'pay', 'erp', 'old', '169'], $hosts('label'));
        self::assertSame(['169', 'erp', 'intranet', 'old', 'pay'], $hosts('destination', false));
        self::assertSame(['pay', 'old', 'intranet', 'erp', '169'], $hosts('destination'));
    }

    /** Loading a page again shows equal rows in the same order, whatever order the database returns. */
    public function testViolationsWithEqualFiguresHaveAFixedOrder(): void
    {
        $expected = [
            ['news', Reason::ADDRESS_INTERNAL, 'link_local', 'b'],
            ['news', Reason::ADDRESS_INTERNAL, 'private_ipv4', 'a'],
            ['news', Reason::ADDRESS_INTERNAL, 'private_ipv4', 'b'],
            ['news', 'redirect_forbidden', '', 'a'],
            // The same violation of another extension is a row of its own.
            ['shop', 'redirect_forbidden', '', 'a'],
        ];
        foreach ([$expected, array_reverse($expected)] as $recorded) {
            $center = $this->controlCenter();
            $this->record(...array_map(fn (array $row): StatisticsEntry => $this->decided(0, [
                'caller'       => $row[0],
                'decision'     => 'deny',
                'reasonCode'   => $row[1] === Reason::ADDRESS_INTERNAL ? Reason::CODE_ADDRESS : $row[1],
                'addressClass' => $row[2],
                'profileId'    => $row[3],
                'hits'         => 1,
            ]), $recorded));
            self::assertSame(
                $expected,
                array_map(static fn (ViolationReport $row): array => [$row->caller, $row->reason, $row->addressClass, $row->profile], $center->violations(new ViewQuery(sort: 'total'))->rows),
            );
        }
    }

    public function testOnlyAForbiddenAddressSplitsAViolationByAddressClass(): void
    {
        $center = $this->controlCenter();
        $denied = fn (string $reason, string $class, int $hits): StatisticsEntry => $this->decided(0, ['decision' => 'deny', 'reasonCode' => $reason, 'addressClass' => $class, 'hits' => $hits]);
        $this->record(
            $denied('address_forbidden', 'private_ipv4', 4),
            $denied('address_forbidden', 'link_local', 3),
            $denied('endpoint_mismatch', 'private_ipv4', 2),
            $denied('endpoint_mismatch', 'unknown', 5),
        );
        self::assertSame(
            [[Reason::ADDRESS_INTERNAL, 'private_ipv4', 4], [Reason::ADDRESS_INTERNAL, 'link_local', 3], ['endpoint_mismatch', '', 7]],
            array_map(static fn (ViolationReport $row): array => [$row->reason, $row->addressClass, $row->total()], $center->violations(new ViewQuery())->rows),
        );
    }

    /** Names often contain each other. A search finds all of them, a link from a row only what belongs to that row. */
    public function testOneProfileAndOneDestinationAreSelectedExactly(): void
    {
        $center = $this->controlCenter(['endpoints' => ['news' => self::profile(), 'news-test' => self::profile(), 'my.news' => self::profile()]]);
        $denied = ['caller' => 'shop', 'decision' => 'deny', 'reasonCode' => 'redirect_forbidden'];
        $this->record(
            $this->decided(0, $denied + ['host' => 'api.example', 'profileId' => 'news', 'hits' => 8]),
            $this->decided(0, $denied + ['host' => 'api.example.org', 'profileId' => 'news-test', 'hits' => 7]),
            $this->decided(0, $denied + ['host' => 'api.example', 'port' => 8443, 'profileId' => 'my.news', 'hits' => 6]),
            $this->decided(0, $denied + ['host' => 'api.example', 'scheme' => 'http', 'port' => 80, 'hits' => 5]),
            $this->decided(0, $denied + ['host' => '[2001:db8::1]', 'profileId' => 'news', 'hits' => 4]),
            $this->decided(0, $denied + ['host' => str_repeat('0a', 32), 'hostMode' => StatisticsEntry::HOST_HMAC, 'hits' => 3]),
            $this->decided(0, $denied + ['host' => str_repeat('0a', 31) . '0b', 'hostMode' => StatisticsEntry::HOST_HMAC, 'hits' => 2]),
            $this->decided(0, $denied + ['host' => '', 'hostMode' => StatisticsEntry::HOST_FOLDED]),
        );
        // The filter arrives through the address of the view, as a link sends it.
        $violations = static fn (array $filter): array => array_map(static fn (ViolationReport $row): string => $row->destination->address(true), $center->violations(ViewQuery::fromInput($filter + ['sort' => 'total']))->rows);
        self::assertCount(8, $violations([]));
        self::assertCount(4, $violations(['search' => 'api.example']));
        self::assertCount(4, $violations(['search' => 'news']));
        self::assertSame(['https://api.example', 'https://[2001:db8::1]'], $violations(['profile' => 'news']));
        self::assertSame(['https://api.example:8443'], $violations(['profile' => 'my.news']));
        self::assertSame([], $violations(['profile' => 'New']));
        foreach (array_filter($violations([])) as $address) {
            self::assertSame([$address], $violations(['destination' => $address]));
        }
        self::assertSame([], $violations(['destination' => 'api.example']));
        // Both filters apply, and the others as well.
        self::assertSame(['https://api.example'], $violations(['profile' => 'news', 'destination' => 'https://api.example']));
        self::assertSame([], $violations(['profile' => 'news-test', 'destination' => 'https://api.example']));
        self::assertSame([], $violations(['profile' => 'news', 'caller' => 'core']));

        $profiles = static fn (array $filter): array => array_column($center->profiles(ViewQuery::fromInput($filter))->rows, 'id');
        self::assertSame(['my.news', 'news', 'news-test'], $profiles(['search' => 'news']));
        self::assertSame(['news'], $profiles(['profile' => 'news']));
        self::assertSame(['my.news'], $profiles(['profile' => 'my.news']));
        self::assertSame([], $profiles(['profile' => 'unknown']));
    }

    public function testProfilesCanBeSortedByObservedUseInBothDirections(): void
    {
        $center   = $this->controlCenter(['endpoints' => ['a' => self::profile(), 'b' => self::profile(), 'c' => self::profile()]]);
        $observed = ['decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'redirect_forbidden', 'addressClass' => 'unknown'];
        $this->record(
            $this->decided(0, ['profileId' => 'a', 'hits' => 5]),
            $this->decided(0, $observed + ['profileId' => 'b', 'hits' => 3, 'lastSeen' => self::CENTER_NOW - 100]),
            $this->decided(0, $observed + ['profileId' => 'c', 'hits' => 1, 'lastSeen' => self::CENTER_NOW - 50]),
            $this->decided(0, ['profileId' => 'c', 'hits' => 9]),
        );
        $ids = static fn (string $sort, bool $descending = true): array => array_column(
            $center->profiles(new ViewQuery(sort: $sort, descending: $descending))->rows,
            'id',
        );
        self::assertSame(['b', 'c', 'a'], $ids('sentAnyway'));
        self::assertSame(['a', 'c', 'b'], $ids('sentAnyway', false));
        self::assertSame(['c', 'a', 'b'], $ids('total'));
        self::assertSame(['b', 'a', 'c'], $ids('total', false));
        self::assertSame(['c', 'b', 'a'], $ids('lastViolation'));
        // Equal values: the identifier decides, ascending in both directions.
        self::assertSame(['a', 'b', 'c'], $ids('blocked'));
        self::assertSame(['a', 'b', 'c'], $ids('blocked', false));
        self::assertSame(['a', 'b', 'c'], $ids('level'));
        self::assertSame(['a', 'b', 'c'], $ids('level', false));
        self::assertSame(['c', 'b', 'a'], $ids('label'));
    }

    public function testProfilesShowReviewStateExpiryAndObservedUse(): void
    {
        $center = $this->controlCenter(
            [
                'endpoints' => [
                    'erp'     => self::profile(),
                    'legacy'  => self::profile(['reviewAfter' => '2026-10-08', 'owner' => 'Legacy team']),
                    'today'   => self::profile(['reviewAfter' => '2026-10-09', 'owner' => 'Büro für ärztliche Dienste']),
                    'month'   => self::profile(['reviewAfter' => '2026-11-08']),
                    'calm'    => self::profile(['reviewAfter' => '2026-11-09']),
                    'gone'    => self::profile(['expiresAt' => '2026-10-09T12:20:00+00:00']),
                    'soon'    => self::profile(['expiresAt' => '2026-11-08T12:20:00Z', 'purpose' => 'Temporary migration']),
                    'later'   => self::profile(['expiresAt' => '2026-11-08T12:20:01Z', 'origin' => 'https://later.example:8443']),
                    'archive' => self::profile(['reviewAfter' => '2026-01-01', 'expiresAt' => '2026-02-01T00:00:00Z']),
                ],
            ],
        );
        $this->record(
            $this->decided(0, ['profileId' => 'erp', 'host' => 'erp.test', 'hits' => 9, 'lastSeen' => self::CENTER_NOW - 5]),
            $this->decided(1, ['profileId' => 'erp', 'host' => 'erp.test', 'decision' => 'deny', 'reasonCode' => 'redirect_forbidden', 'addressClass' => 'unknown', 'hits' => 1]),
            // It has just expired: the period holds what was sent before, and what a client from before still tries to send.
            $this->decided(3, ['profileId' => 'gone', 'host' => 'erp.test', 'hits' => 5]),
            $this->decided(0, ['profileId' => 'gone', 'host' => 'erp.test', 'decision' => 'deny', 'reasonCode' => 'grant_invalid', 'addressClass' => 'unknown', 'hits' => 2]),
            $this->decided(0, ['profileId' => 'removed', 'host' => 'gone.example', 'hits' => 3]),
            $this->decided(0, ['profileId' => '', 'host' => 'public.example', 'hits' => 50]),
            // Recording reaches back over the period: only then "unused" can be told.
            $this->decided(22, ['profileId' => '', 'host' => 'public.example', 'hits' => 1]),
        );
        $page = $center->profiles(new ViewQuery());
        self::assertSame(
            [
                // Use after the expiry cannot be told: an expired profile is never reported as unused.
                ['archive', true, ['expired', 'review_overdue'], 0, false],
                ['gone', true, ['expired'], 7, false],
                ['soon', true, ['expires_soon', 'unused'], 0, true],
                ['legacy', true, ['review_overdue', 'unused'], 0, true],
                ['removed', false, ['not_configured'], 3, true],
                ['month', true, ['review_due', 'unused'], 0, true],
                ['today', true, ['review_due', 'unused'], 0, true],
                ['calm', true, ['unused'], 0, true],
                ['erp', true, ['ok'], 10, true],
                ['later', true, ['unused'], 0, true],
            ],
            array_map(static fn (ProfileReport $row): array => [$row->id, $row->configured, $row->statuses, $row->facts->total, $row->countable], $page->rows),
        );
        self::assertSame([5, 5, 4, 3, 2, 1, 1, 0, 0, 0], array_map(static fn (ProfileReport $row): int => $row->urgency(), $page->rows));
        $erp = $page->rows[8];
        self::assertSame(
            ['https://erp.test', 9, 1, self::CENTER_NOW - 5],
            [$erp->profile->address, $erp->facts->allowed, $erp->facts->blocked, $erp->facts->lastSeen],
        );
        self::assertSame(['2026-10-08', 0], [$page->rows[3]->profile->reviewAfter, $page->rows[3]->profile->expiresAt]);
        self::assertSame(['', self::CENTER_NOW, self::CENTER_NOW + 30 * 86400], [$page->rows[1]->profile->reviewAfter, $page->rows[1]->profile->expiresAt, $page->rows[2]->profile->expiresAt]);
        self::assertEquals(new Profile(Profile::KIND_ENDPOINT), $page->rows[4]->profile);
        self::assertSame(['archive', 'legacy'], $center->overdueProfiles());

        $ids = static fn (ViewQuery $query): array => array_column($center->profiles($query)->rows, 'id');
        self::assertSame(['legacy'], $ids(new ViewQuery(search: 'TEAM')));
        self::assertSame(['today'], $ids(new ViewQuery(search: 'ÄRZTLICHE')));
        self::assertSame(['archive'], $ids(new ViewQuery(search: 'archive')));
        self::assertSame([], $ids(new ViewQuery(search: 'erphttps')));
        self::assertSame(['soon'], $ids(new ViewQuery(search: 'migration')));
        self::assertSame(['later'], $ids(new ViewQuery(search: 'later.example:8443')));
        self::assertSame(['erp', 'gone', 'removed', 'archive'], array_slice($ids(new ViewQuery(sort: 'total')), 0, 4));
        self::assertSame(['gone', 'erp', 'archive'], array_slice($ids(new ViewQuery(sort: 'blocked')), 0, 3));
        // With an extension selected the list holds the profiles that this extension used.
        self::assertSame([], $ids(new ViewQuery(caller: 'nobody')));
        $center = $this->controlCenter(['endpoints' => ['calm' => self::profile(), 'erp' => self::profile()]]);
        $this->record(
            $this->decided(0, ['caller' => 'shop', 'profileId' => 'calm', 'host' => 'erp.test', 'hits' => 2]),
            $this->decided(0, ['caller' => 'news', 'profileId' => 'erp', 'host' => 'erp.test']),
        );
        $shop = $center->profiles(new ViewQuery(caller: 'shop'))->rows;
        self::assertSame([['calm', ['ok'], 2]], array_map(static fn (ProfileReport $row): array => [$row->id, $row->statuses, $row->facts->total], $shop));
    }

    public function testObserveModeCountsTheUseOfAnExpiredEndpointProfile(): void
    {
        $expired = self::profile(['expiresAt' => '2026-10-01T00:00:00Z']);
        $states  = function (string $mode) use ($expired): array {
            $center = $this->controlCenter(['mode' => $mode, 'endpoints' => ['past' => $expired, 'quiet' => $expired]]);
            $this->record(
                $this->decided(0, ['profileId' => 'past', 'host' => 'erp.test', 'decision' => 'would_deny', 'reasonCode' => 'grant_invalid', 'addressClass' => 'unknown', 'hits' => 3]),
                $this->decided(22, ['profileId' => '', 'host' => 'public.example']),
            );

            return array_map(
                static fn (ProfileReport $row): array => [$row->id, $row->statuses, $row->facts->total, $row->countable],
                $center->profiles(new ViewQuery(sort: 'total'))->rows,
            );
        };
        self::assertSame([['past', ['expired'], 3, true], ['quiet', ['expired', 'unused'], 0, true]], $states('observe'));
        // Enforce mode creates no client, and disabled mode counts nothing at all.
        self::assertSame([['past', ['expired'], 3, false], ['quiet', ['expired'], 0, false]], $states('enforce'));
        self::assertSame([['past', ['expired'], 3, false], ['quiet', ['expired'], 0, false]], $states('disabled'));
    }

    public function testConnectionProfilesStandNextToEndpointProfilesWithTheirOwnRules(): void
    {
        $center = $this->controlCenter(
            [
                'endpoints'   => ['erp' => self::profile(), 'past' => self::profile(['expiresAt' => '2026-10-01T00:00:00Z'])],
                'connections' => [
                    'archive' => self::connection(['target' => 'sftp://archive.test', 'hostPublicKeys' => [HostKeys::ed25519()], 'expiresAt' => '2026-10-01T00:00:00Z']),
                    'files'   => self::connection(['reviewAfter' => '2026-10-08', 'owner' => 'Warehouse']),
                    'idle'    => self::connection(['target' => 'ftp://idle.test:2121', 'expiresAt' => '2026-10-02T00:00:00Z']),
                    'queue'   => self::connection(['target' => 'tcp://queue.test:5672']),
                ],
            ],
        );
        $this->record(
            // The guard refuses an expired connection profile by its name, so its use stays visible.
            $this->decided(0, ['profileId' => 'archive', 'scheme' => 'sftp', 'port' => 22, 'host' => 'archive.test', 'decision' => 'deny', 'reasonCode' => 'grant_invalid', 'addressClass' => 'unknown', 'hits' => 4]),
            $this->decided(0, ['profileId' => 'files', 'scheme' => 'ftpes', 'port' => 21, 'host' => 'files.test', 'addressClass' => 'private_ipv4', 'hits' => 6]),
            $this->decided(0, ['profileId' => 'queue', 'scheme' => 'tcp', 'port' => 5672, 'host' => 'queue.test', 'addressClass' => 'private_ipv4', 'hits' => 2, 'caller' => 'shop']),
            $this->decided(0, ['profileId' => 'removed', 'scheme' => 'tls', 'port' => 5671, 'host' => 'old.test', 'addressClass' => 'private_ipv4']),
            $this->decided(22, ['profileId' => 'erp', 'host' => 'erp.test']),
        );
        $page = $center->profiles(new ViewQuery());
        self::assertSame(
            [
                ['archive', 'connection', ['expired'], 4, true],
                ['idle', 'connection', ['expired', 'unused'], 0, true],
                ['past', 'endpoint', ['expired'], 0, false],
                ['files', 'connection', ['review_overdue'], 6, true],
                ['removed', 'connection', ['not_configured'], 1, true],
                ['erp', 'endpoint', ['ok'], 1, true],
                ['queue', 'connection', ['ok'], 2, true],
            ],
            array_map(static fn (ProfileReport $row): array => [$row->id, $row->profile->kind, $row->statuses, $row->facts->total, $row->countable], $page->rows),
        );
        self::assertSame(['files'], $center->overdueProfiles());
        $ids = static fn (string $search): array => array_column($center->profiles(new ViewQuery(search: $search))->rows, 'id');
        self::assertSame([['files'], ['queue'], ['files'], ['archive']], [$ids('warehouse'), $ids('queue.test:5672'), $ids('ftpes://'), $ids('archive.test')]);

        // The destination names the profile whose target it is.
        $destinations = [];
        foreach ($center->destinations(new ViewQuery())->rows as $row) {
            $destinations[$row->destination?->address() ?? ''] = $row->profiles;
        }
        ksort($destinations);
        self::assertSame(
            ['ftpes://files.test:21' => ['files'], 'https://erp.test' => ['erp', 'past'], 'sftp://archive.test:22' => ['archive'], 'tcp://queue.test:5672' => ['queue'], 'tls://old.test:5671' => []],
            $destinations,
        );
        // An overdue review raises a hint, and so does a connection that encrypts nothing.
        $factors = [];
        foreach ($center->extensions(new ViewQuery())->rows as $row) {
            $factors[$row->key] = array_column($row->assessment->factors, 'id');
        }
        self::assertSame(['shop' => [RiskAssessor::HINT_CLEARTEXT], 'news' => ['grant_invalid', RiskAssessor::HINT_REVIEW]], $factors);
    }

    public function testRequestsThroughAnOverdueProfileAreAHintOnTheExtension(): void
    {
        $center = $this->controlCenter(['endpoints' => ['legacy' => self::profile(['reviewAfter' => '2026-10-08'])]]);
        $this->record($this->decided(0, ['caller' => 'news', 'profileId' => 'legacy', 'host' => 'erp.test', 'hits' => 6]));
        foreach ([$center->extensions(new ViewQuery())->rows[0], $center->destinations(new ViewQuery())->rows[0]] as $row) {
            self::assertSame('low', $row->assessment->level);
            $factor = $row->assessment->main();
            self::assertSame(['review_overdue', 6], [$factor?->id, $factor?->sent]);
        }
    }

    public function testAnInvalidGuardConfigurationLeavesTheReportsUsable(): void
    {
        $center = $this->controlCenter(['unknownKey' => true]);
        $this->record($this->decided(0, ['profileId' => 'erp', 'host' => 'erp.test', 'hits' => 2]));
        self::assertSame([], $center->overdueProfiles());
        self::assertSame(['not_configured'], $center->profiles(new ViewQuery())->rows[0]->statuses);
        self::assertSame(2, $center->extensions(new ViewQuery())->rows[0]->facts->total);
        self::assertSame([], $center->destinations(new ViewQuery())->rows[0]->profiles);
    }

    public function testNumericLabelsAndIdentifiersStayDistinctStrings(): void
    {
        $center = $this->controlCenter();
        $this->record(
            $this->decided(0, ['caller' => '123', 'profileId' => '2024', 'host' => '10.0.0.1']),
            $this->decided(0, ['caller' => '0123', 'profileId' => '2024', 'host' => '10.0.0.2']),
            $this->decided(0, ['caller' => '123', 'profileId' => '02024', 'host' => '10.0.0.3']),
        );
        $byLabel = new ViewQuery(sort: 'label', descending: false);
        self::assertSame(['0123', '123'], $center->callerLabels(Period::Day));
        self::assertSame(['0123', '123'], array_column($center->extensions($byLabel)->rows, 'key'));
        self::assertCount(3, $center->destinations($byLabel)->rows);
        self::assertSame([['02024', 1], ['2024', 2]], array_map(static fn (ProfileReport $row): array => [$row->id, $row->facts->total], $center->profiles($byLabel)->rows));
    }

    public function testAHostRecordedBeforeAndAfterASwitchToHashModeIsOneDestination(): void
    {
        $center = $this->controlCenter(['logging' => ['hostMode' => 'hash']], new StatisticsSettings(enabled: true, deriveDestinationKey: true));
        $erp    = $this->stored('erp.test');
        $other  = $this->stored('other.example');
        $this->record(
            $this->decided(480, ['host' => 'erp.test', 'hits' => 3]),
            $this->decided(480, ['host' => 'other.example', 'hits' => 1]),
            $this->decided(48, ['hostMode' => StatisticsEntry::HOST_HMAC, 'host' => $erp, 'hits' => 2]),
        );
        $month = new ViewQuery(Period::Month);
        self::assertSame(['hmac https 443 ' . $erp => 5, 'hmac https 443 ' . $other => 1], $center->extensions($month)->rows[0]->facts->destinations);
        $page = $center->destinations(new ViewQuery(Period::Month, sort: 'total'));
        self::assertSame([[$erp, 5], [$other, 1]], array_map(static fn (SubjectReport $row): array => [$row->destination?->host, $row->facts->total], $page->rows));
        self::assertTrue($page->facts->plainHosts, 'the store still holds the name in clear text');

        // Without a key the pseudonym of a host cannot be computed: the values stay apart.
        $keyless = $this->controlCenter(['logging' => ['hostMode' => 'hash', 'hostHmacKeyEnv' => 'NO_SUCH_KEY']]);
        $this->record($this->decided(480, ['host' => 'erp.test']), $this->decided(48, ['hostMode' => StatisticsEntry::HOST_HMAC, 'host' => $erp]));
        self::assertSame(['plain https 443 erp.test' => 1, 'hmac https 443 ' . $erp => 1], $keyless->extensions($month)->rows[0]->facts->destinations);

        // In plain mode a host in clear text is its own destination.
        $plain = $this->controlCenter();
        $this->record($this->decided(480, ['host' => 'erp.test']));
        self::assertSame(['plain https 443 erp.test' => 1], $plain->extensions($month)->rows[0]->facts->destinations);
    }

    /** Five callers with one distinguishing behaviour each. */
    private function standardData(): void
    {
        $now = self::CENTER_NOW;
        $this->record(
            $this->decided(0, ['caller' => 'news', 'host' => 'erp.test', 'profileId' => 'erp', 'hits' => 40, 'lastSeen' => $now - 10]),
            $this->decided(1, ['caller' => 'shop', 'host' => 'pay.example', 'scheme' => 'http', 'port' => 80, 'hits' => 6, 'lastSeen' => $now - 4000]),
            $this->decided(2, ['caller' => 'shop', 'host' => 'pay.example', 'scheme' => 'http', 'port' => 80, 'hits' => 4, 'lastSeen' => $now - 8000]),
            $this->decided(0, ['caller' => 'vendor/importer', 'host' => 'intranet.test', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'private_ipv4', 'hits' => 3, 'firstSeen' => $now - 3000, 'lastSeen' => $now - 100]),
            $this->decided(3, ['caller' => '.unknown', 'host' => '169.254.169.254', 'scheme' => 'http', 'port' => 80, 'guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'metadata_hard_deny', 'hits' => 1, 'firstSeen' => $now - 12500, 'lastSeen' => $now - 12000]),
            $this->decided(5, ['caller' => 'core', 'host' => 'get.typo3.org', 'hits' => 2, 'lastSeen' => $now - 20000]),
        );
    }

    /** The standard data with violations of further rules, one of them blocked and sent anyway. */
    private function violations(): void
    {
        $now      = self::CENTER_NOW;
        $mismatch = ['caller' => 'news', 'host' => 'erp.test', 'reasonCode' => 'endpoint_mismatch', 'addressClass' => 'unknown'];
        $this->standardData();
        $this->record(
            $this->decided(1, $mismatch + ['decision' => 'deny', 'hits' => 2, 'firstSeen' => $now - 4000, 'lastSeen' => $now - 50]),
            $this->decided(3, $mismatch + ['guardMode' => 'observe', 'decision' => 'would_deny', 'hits' => 3, 'firstSeen' => $now - 11000, 'lastSeen' => $now - 10500]),
            $this->decided(3, $mismatch + ['guardMode' => 'observe', 'decision' => 'unverifiable', 'hits' => 1, 'firstSeen' => $now - 10400, 'lastSeen' => $now - 10400]),
            $this->decided(2, ['host' => 'old.example', 'decision' => 'deny', 'firstSeen' => $now - 7200, 'lastSeen' => $now - 7000] + $mismatch),
            $this->decided(0, ['caller' => 'shop', 'host' => 'pay.example', 'profileId' => 'pay', 'decision' => 'deny', 'reasonCode' => 'redirect_forbidden', 'addressClass' => 'unknown', 'hits' => 5, 'firstSeen' => $now - 900, 'lastSeen' => $now - 600]),
        );
    }

    private static function day(TrendPoint $point): string
    {
        return date('m-d', $point->start);
    }
}
