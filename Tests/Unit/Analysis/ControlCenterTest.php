<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use DateTimeImmutable;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\NrHttpGuard\Analysis\CallerCatalog;
use Netresearch\NrHttpGuard\Analysis\ControlCenter;
use Netresearch\NrHttpGuard\Analysis\DenialReport;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Analysis\TrendPoint;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;
use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use Netresearch\NrHttpGuard\Tests\Fixtures\PackageStubs;
use Netresearch\NrHttpGuard\Tests\Fixtures\RecordingConnection;
use Netresearch\NrHttpGuard\Tests\Fixtures\StatisticsDatabase;
use PHPUnit\Framework\TestCase;

final class ControlCenterTest extends TestCase
{
    use PackageStubs;

    /** 2026-10-09T12:20:00Z, twenty minutes into the hour bucket HOUR. */
    private const NOW  = 1_791_548_400;
    private const HOUR = 1_791_547_200;

    private ?StatisticsDatabase $database      = null;
    private ?StatisticsRepository $repository  = null;
    private ?DestinationIdentifier $identifier = null;
    private mixed $originalGlobals             = null;
    private bool $hadGlobals                   = false;
    private string $timezone                   = 'UTC';

    protected function setUp(): void
    {
        $this->hadGlobals      = array_key_exists('TYPO3_CONF_VARS', $GLOBALS);
        $this->originalGlobals = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $this->timezone        = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        $this->database?->close();
        $this->database = null;
        date_default_timezone_set($this->timezone);
        if ($this->hadGlobals) {
            $GLOBALS['TYPO3_CONF_VARS'] = $this->originalGlobals;
        } else {
            unset($GLOBALS['TYPO3_CONF_VARS']);
        }
    }

    public function testTotalsCountTheDecisionsOfEachPeriodAndNothingOlder(): void
    {
        $center = $this->center();
        $this->seed(
            $this->at(0, ['hits' => 5]),
            $this->at(23, ['decision' => 'deny', 'reasonCode' => 'address_forbidden', 'hits' => 2]),
            $this->at(24, ['hits' => 100]),
            $this->at(167, ['decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'endpoint_mismatch', 'hits' => 3]),
            $this->at(168, ['hits' => 1000]),
            $this->at(719, ['decision' => 'unverifiable', 'guardMode' => 'observe', 'reasonCode' => 'resolution_unverified', 'hits' => 4]),
            $this->at(720, ['hits' => 9999]),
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
        $center = $this->center();
        $this->seed(
            $this->at(0, ['hits' => 5]),
            $this->at(23, ['decision' => 'deny', 'reasonCode' => 'address_forbidden', 'hits' => 2]),
            $this->at(24, ['hits' => 100]),
            $this->at(167, ['decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'endpoint_mismatch', 'hits' => 3]),
            $this->at(168, ['hits' => 1000]),
            $this->at(719, ['decision' => 'unverifiable', 'guardMode' => 'observe', 'reasonCode' => 'resolution_unverified', 'hits' => 4]),
        );
        $day = $center->trend(Period::Day);
        self::assertCount(24, $day);
        self::assertEquals(new TrendPoint(self::HOUR - 23 * 3600, '13:00', 0, 2, 0, TrendPoint::COVERAGE_FULL, self::HOUR - 22 * 3600), $day[0]);
        // The current hour is still running.
        self::assertEquals(new TrendPoint(self::HOUR, '12:00', 5, 0, 0, TrendPoint::COVERAGE_PARTIAL, self::NOW), $day[23]);
        self::assertSame(7, array_sum(array_map(static fn (TrendPoint $point): int => $point->total(), $day)));

        $week = $center->trend(Period::Week);
        self::assertSame(['10-02', '10-03', '10-04', '10-05', '10-06', '10-07', '10-08', '10-09'], array_column($week, 'label'));
        self::assertSame([0, 0, 3], [$week[0]->allowed, $week[0]->blocked, $week[0]->notBlocked]);
        self::assertSame([100, 2, 0], [$week[6]->allowed, $week[6]->blocked, $week[6]->notBlocked]);
        self::assertSame([5, 0, 0], [$week[7]->allowed, $week[7]->blocked, $week[7]->notBlocked]);
        self::assertSame(self::HOUR - 167 * 3600, $week[0]->start);

        $month = $center->trend(Period::Month);
        self::assertCount(31, $month);
        self::assertSame(['09-09', 4], [$month[0]->label, $month[0]->notBlocked]);
        self::assertSame(1114, array_sum(array_map(static fn (TrendPoint $point): int => $point->total(), $month)));
    }

    public function testTheTrendMarksColumnsThatCoverOnlyPartOfTheirDay(): void
    {
        $center = $this->center();
        $week   = $center->trend(Period::Week);
        // The period begins at 13:00 on the first day and the current day is still running.
        self::assertSame(
            [
                ['10-02', TrendPoint::COVERAGE_PARTIAL, self::HOUR - 167 * 3600, self::HOUR - 156 * 3600],
                ['10-03', TrendPoint::COVERAGE_FULL, self::HOUR - 156 * 3600, self::HOUR - 132 * 3600],
                ['10-08', TrendPoint::COVERAGE_FULL, self::HOUR - 36 * 3600, self::HOUR - 12 * 3600],
                ['10-09', TrendPoint::COVERAGE_PARTIAL, self::HOUR - 12 * 3600, self::NOW],
            ],
            array_map(static fn (TrendPoint $point): array => [$point->label, $point->coverage, $point->start, $point->until], [$week[0], $week[1], $week[6], $week[7]]),
        );
        // Where the period begins at midnight, the first day is complete: 12:20 UTC is 23:20 in Noumea.
        date_default_timezone_set('Pacific/Noumea');
        $local = $this->center()->trend(Period::Week);
        self::assertSame(['10-03', '10-04', '10-05', '10-06', '10-07', '10-08', '10-09'], array_column($local, 'label'));
        self::assertSame(
            [TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_FULL, TrendPoint::COVERAGE_PARTIAL],
            array_column($local, 'coverage'),
        );
        // Where it begins at 01:00, the first day lacks its first hour: 12:20 UTC is 00:20 in Tarawa.
        date_default_timezone_set('Pacific/Tarawa');
        $first = $this->center()->trend(Period::Week)[0];
        self::assertSame(['10-03', TrendPoint::COVERAGE_PARTIAL, self::HOUR - 167 * 3600], [$first->label, $first->coverage, $first->start]);
    }

    public function testTheTrendMarksTheDaysBeforeTheRetentionPeriod(): void
    {
        $center = $this->center([], new StatisticsSettings(retentionDays: 7));
        // The hours 200 and 170 lie before the retention period and are not yet removed.
        $this->seed($this->at(200, ['hits' => 4]), $this->at(170, ['hits' => 2]), $this->at(160, ['hits' => 1]));
        $month = $center->trend(Period::Month);
        self::assertCount(31, $month);
        self::assertSame(array_fill(0, 23, TrendPoint::COVERAGE_EXPIRED), array_column(array_slice($month, 0, 23), 'coverage'));
        self::assertSame(['10-01', 0], [$month[22]->label, $month[22]->total()]);
        // The retention period begins at 12:00 on 10-02: that day is only partly kept.
        self::assertSame(['10-02', TrendPoint::COVERAGE_PARTIAL, self::HOUR - 168 * 3600, self::HOUR - 156 * 3600, 1], [$month[23]->label, $month[23]->coverage, $month[23]->start, $month[23]->until, $month[23]->total()]);
        self::assertSame(TrendPoint::COVERAGE_FULL, $month[24]->coverage);
        // The figures of the period leave those hours out as well, whether they are removed yet or not.
        self::assertSame(1, $center->totals()['30d']['total']);
        self::assertSame(1, $center->extensions(new ViewQuery(Period::Month))->rows[0]->facts->total);
        // A week fits into seven days of retention: only the period cuts its first day.
        $week = $center->trend(Period::Week);
        self::assertSame([TrendPoint::COVERAGE_PARTIAL, self::HOUR - 167 * 3600, 1], [$week[0]->coverage, $week[0]->start, $week[0]->total()]);
    }

    public function testADayWhoseLastHourBeginsTheRetentionPeriodIsPartlyKept(): void
    {
        // 12:20 UTC is 23:20 in Noumea: one day of retention begins at 23:00 on the day before.
        date_default_timezone_set('Pacific/Noumea');
        $center = $this->center([], new StatisticsSettings(retentionDays: 1));
        $this->seed($this->at(24, ['hits' => 3]), $this->at(25, ['hits' => 5]));
        $week = $center->trend(Period::Week);
        self::assertSame(
            [['10-07', TrendPoint::COVERAGE_EXPIRED, 0], ['10-08', TrendPoint::COVERAGE_PARTIAL, 3], ['10-09', TrendPoint::COVERAGE_PARTIAL, 0]],
            array_map(static fn (TrendPoint $point): array => [$point->label, $point->coverage, $point->total()], array_slice($week, 4)),
        );
        self::assertSame([self::HOUR - 24 * 3600, self::HOUR - 23 * 3600], [$week[5]->start, $week[5]->until]);
    }

    public function testTheRetentionPeriodBeginsWithTheHourThatHoldsTheSameMomentDaysAgo(): void
    {
        $settings = new StatisticsSettings(retentionDays: 1);
        // At 12:00:00 sharp, one day of retention begins with the hour from 12:00 the day before.
        $sharp = $this->center([], $settings, now: self::HOUR);
        $this->seed($this->at(24, ['hits' => 3]), $this->at(25, ['hits' => 5]));
        self::assertSame(3, $sharp->totals()['7d']['total']);
        // At 12:59:59 that hour still counts: the period reaches back 86400 seconds into it.
        $late = $this->center([], $settings, now: self::HOUR + 3599);
        $this->seed($this->at(24, ['hits' => 3]), $this->at(25, ['hits' => 5]));
        self::assertSame(3, $late->totals()['7d']['total']);
    }

    public function testExtensionsAreReportedPerCallerAndOrderedByRiskFirst(): void
    {
        $center = $this->center();
        $this->standardData();
        $page = $center->extensions(new ViewQuery());
        self::assertSame([5, 1, 1, false], [$page->total, $page->page, $page->pages, $page->truncated]);
        self::assertSame(
            [
                ['.unknown', SubjectReport::KIND_UNKNOWN, '', 100, 'critical', 1],
                ['shop', SubjectReport::KIND_EXTENSION, 'Shop', 30, 'medium', 10],
                ['vendor/importer', SubjectReport::KIND_LIBRARY, '', 30, 'medium', 3],
                ['core', SubjectReport::KIND_CORE, 'TYPO3 Core', 10, 'low', 2],
                ['news', SubjectReport::KIND_EXTENSION, 'News', 0, 'low', 40],
            ],
            array_map(
                static fn (SubjectReport $row): array => [$row->key, $row->kind, $row->title, $row->assessment->score, $row->assessment->level, $row->facts->total],
                $page->rows,
            ),
        );
        self::assertSame(
            ['metadata_target', 'cleartext', 'unreviewed_destination'],
            array_column($page->rows[0]->assessment->factors, 'id'),
        );
        self::assertSame(['.unknown', 'core', 'news', 'shop', 'vendor/importer'], $center->callerLabels(Period::Day));
    }

    public function testExtensionFiltersNarrowTheResult(): void
    {
        $center = $this->center();
        $this->standardData();
        $keys = static fn (ViewQuery $query): array => array_column($center->extensions($query)->rows, 'key');
        self::assertSame(['shop'], $keys(new ViewQuery(caller: 'shop')));
        self::assertSame([], $keys(new ViewQuery(caller: 'not_recorded')));
        self::assertSame(['vendor/importer'], $keys(new ViewQuery(decision: 'deny')));
        self::assertSame(['.unknown'], $keys(new ViewQuery(decision: 'would_deny')));
        self::assertSame([], $keys(new ViewQuery(decision: 'unverifiable')));
        self::assertSame(['shop', 'core', 'news'], $keys(new ViewQuery(decision: 'allow')));
        self::assertSame(['.unknown', 'shop', 'vendor/importer'], $keys(new ViewQuery(level: RiskAssessor::LEVEL_MEDIUM)));
        self::assertSame(['.unknown'], $keys(new ViewQuery(level: RiskAssessor::LEVEL_HIGH)));
        self::assertSame(['.unknown'], $keys(new ViewQuery(level: RiskAssessor::LEVEL_CRITICAL)));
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
        $center = $this->center();
        $this->standardData();
        $keys = static fn (string $sort, bool $descending = true): array => array_column(
            $center->extensions(new ViewQuery(sort: $sort, descending: $descending))->rows,
            'key',
        );
        self::assertSame(['news', 'shop', 'vendor/importer', 'core', '.unknown'], $keys('total'));
        self::assertSame(['.unknown', 'core', 'vendor/importer', 'shop', 'news'], $keys('total', false));
        self::assertSame(['.unknown', 'core', 'news', 'shop', 'vendor/importer'], $keys('label', false));
        self::assertSame(['vendor/importer', 'shop', 'news', 'core', '.unknown'], $keys('label'));
        self::assertSame(['news', 'vendor/importer', 'shop', '.unknown', 'core'], $keys('lastSeen'));
        self::assertSame(['vendor/importer', 'news', 'shop', 'core', '.unknown'], $keys('blocked'));
        self::assertSame(['.unknown', 'news', 'shop', 'vendor/importer', 'core'], $keys('notBlocked'));
        self::assertSame(['shop', '.unknown', 'news', 'vendor/importer', 'core'], $keys('cleartext'));
        self::assertSame(['shop', 'core', '.unknown', 'news', 'vendor/importer'], $keys('unreviewed'));
        self::assertSame(['news', 'shop', 'vendor/importer', 'core', '.unknown'], $keys('destinations'));
        self::assertSame(['news', 'core', 'vendor/importer', 'shop', '.unknown'], $keys('risk', false));
    }

    public function testResultsArePagedAndThePageIsClampedToTheExistingPages(): void
    {
        $center = $this->center();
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

    public function testDestinationsAreReportedPerHostWithTheProfilesThatNameThem(): void
    {
        $center = $this->center(['endpoints' => ['erp' => self::endpoint(), 'erp-write' => self::endpoint(), 'pay' => self::endpoint(['origin' => 'https://pay.example'])]]);
        $this->standardData();
        $this->seed(
            $this->at(0, ['caller' => 'shop', 'host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'scheme' => '', 'port' => 0, 'decision' => 'deny', 'reasonCode' => 'option_forbidden', 'addressClass' => 'unknown']),
            $this->at(0, ['caller' => 'shop', 'host' => '', 'hostMode' => StatisticsEntry::HOST_FOLDED, 'port' => 0, 'hits' => 7]),
        );
        $page = $center->destinations(new ViewQuery(sort: 'label', descending: false));
        self::assertSame(
            [
                ['folded:', '', SubjectReport::KIND_FOLDED, []],
                ['none:', '', SubjectReport::KIND_NONE, []],
                ['plain:169.254.169.254', '169.254.169.254', SubjectReport::KIND_HOST, []],
                ['plain:erp.test', 'erp.test', SubjectReport::KIND_HOST, ['erp', 'erp-write']],
                ['plain:get.typo3.org', 'get.typo3.org', SubjectReport::KIND_HOST, []],
                ['plain:intranet.test', 'intranet.test', SubjectReport::KIND_HOST, []],
                ['plain:pay.example', 'pay.example', SubjectReport::KIND_HOST, ['pay']],
            ],
            array_map(static fn (SubjectReport $row): array => [$row->key, $row->label, $row->kind, $row->aliases], $page->rows),
        );
        $byKey = [];
        foreach ($page->rows as $row) {
            $byKey[$row->key] = $row;
        }
        self::assertSame([100, 'critical'], [$byKey['plain:169.254.169.254']->assessment->score, $byKey['plain:169.254.169.254']->assessment->level]);
        self::assertSame(['shop' => 10], $byKey['plain:pay.example']->facts->callers);
        self::assertSame(7, $byKey['folded:']->facts->folded);

        $keys = static fn (ViewQuery $query): array => array_column($center->destinations($query)->rows, 'key');
        self::assertSame(['plain:pay.example'], $keys(new ViewQuery(search: 'Example')));
        self::assertSame(['plain:erp.test', 'plain:intranet.test'], $keys(new ViewQuery(search: '.test', sort: 'label', descending: false)));
        // Equal scores: the subject with more decisions comes first.
        self::assertSame(['plain:pay.example', 'folded:', 'none:'], $keys(new ViewQuery(caller: 'shop')));
        self::assertSame(['plain:intranet.test', 'none:'], $keys(new ViewQuery(decision: 'deny')));
        self::assertSame(['plain:169.254.169.254'], $keys(new ViewQuery(level: RiskAssessor::LEVEL_HIGH)));
    }

    public function testPseudonymisedDestinationsAreFoundByExactHostIdentifierPrefixOrProfile(): void
    {
        $center = $this->center(['logging' => ['hostMode' => 'hash'], 'endpoints' => ['billing' => self::endpoint()]], new StatisticsSettings(deriveDestinationKey: true));
        $erp    = $this->identify('erp.test');
        $other  = $this->identify('partner.example');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $erp);
        $this->seed(
            $this->at(0, ['host' => $erp, 'hostMode' => StatisticsEntry::HOST_HMAC, 'profileId' => 'billing', 'hits' => 4]),
            $this->at(0, ['host' => $other, 'hostMode' => StatisticsEntry::HOST_HMAC, 'hits' => 2]),
        );
        $page = $center->destinations(new ViewQuery(sort: 'total'));
        self::assertSame(
            [
                ['hmac:' . $erp, substr($erp, 0, 12), SubjectReport::KIND_HMAC, $erp, ['billing']],
                ['hmac:' . $other, substr($other, 0, 12), SubjectReport::KIND_HMAC, $other, []],
            ],
            array_map(static fn (SubjectReport $row): array => [$row->key, $row->label, $row->kind, $row->title, $row->aliases], $page->rows),
        );
        self::assertSame('hmac:' . $erp, $center->destinationKeyFor('ERP.test.'));
        self::assertSame('', $center->destinationKeyFor('not a host'));

        $keys = static fn (string $search): array => array_column($center->destinations(new ViewQuery(search: $search))->rows, 'key');
        self::assertSame(['hmac:' . $erp], $keys('erp.test'));
        self::assertSame(['hmac:' . $erp], $keys('ERP.TEST'));
        self::assertSame(['hmac:' . $other], $keys('partner.example'));
        self::assertSame(['hmac:' . $erp], $keys(substr($erp, 0, 6)));
        self::assertSame(['hmac:' . $erp], $keys(strtoupper(substr($erp, 0, 20))));
        self::assertSame(['hmac:' . $erp], $keys('Bill'));
        // A pseudonym cannot be searched by a part of the host name.
        self::assertSame([], $keys('erp'));
        self::assertSame([], $keys('partner'));
        self::assertSame([], $keys(substr($other, 0, 5)));
        self::assertSame([], $keys(substr($other, 1, 12)));
    }

    public function testDenialsAreGroupedByReasonWithTheirRiskFactor(): void
    {
        $center = $this->center();
        $this->standardData();
        $this->seed(
            $this->at(1, ['caller' => 'news', 'host' => 'erp.test', 'decision' => 'deny', 'reasonCode' => 'endpoint_mismatch', 'addressClass' => 'unknown', 'hits' => 2, 'lastSeen' => self::NOW - 50]),
            $this->at(2, ['caller' => 'news', 'host' => 'old.example', 'decision' => 'deny', 'reasonCode' => 'endpoint_mismatch', 'addressClass' => 'unknown', 'hits' => 1, 'lastSeen' => self::NOW - 7000]),
        );
        $rows = $center->denials(new ViewQuery())->rows;
        self::assertEquals(
            [
                new DenialReport('address_forbidden', 'metadata_target', 3, 1, ['private_ipv4' => 3, 'metadata_hard_deny' => 1], ['vendor/importer' => 3, '.unknown' => 1], 2, self::NOW - 100),
                new DenialReport('endpoint_mismatch', 'policy_violation', 3, 0, [], ['news' => 3], 2, self::NOW - 50),
            ],
            $rows,
        );
        self::assertSame(4, $rows[0]->total());

        // Only blocked decisions: the metadata target was not among them.
        $denied = $center->denials(new ViewQuery(decision: 'deny'))->rows;
        self::assertSame(
            [['address_forbidden', 'internal_target', 3, 0], ['endpoint_mismatch', 'policy_violation', 3, 0]],
            array_map(static fn (DenialReport $row): array => [$row->reason, $row->factor, $row->blocked, $row->notBlocked], $denied),
        );
        self::assertSame(['address_forbidden'], array_column($center->denials(new ViewQuery(decision: 'would_deny'))->rows, 'reason'));
        self::assertSame([], $center->denials(new ViewQuery(decision: 'allow'))->rows);
        self::assertSame(['endpoint_mismatch'], array_column($center->denials(new ViewQuery(search: 'Endpoint'))->rows, 'reason'));
        self::assertSame(['endpoint_mismatch'], array_column($center->denials(new ViewQuery(caller: 'news'))->rows, 'reason'));
        self::assertSame(['endpoint_mismatch', 'address_forbidden'], array_column($center->denials(new ViewQuery(sort: 'lastSeen'))->rows, 'reason'));
        self::assertSame(['address_forbidden', 'endpoint_mismatch'], array_column($center->denials(new ViewQuery(sort: 'label', descending: false))->rows, 'reason'));
        self::assertSame(['endpoint_mismatch', 'address_forbidden'], array_column($center->denials(new ViewQuery(sort: 'total', descending: false))->rows, 'reason'));
        self::assertSame(['address_forbidden', 'endpoint_mismatch'], array_column($center->denials(new ViewQuery(sort: 'notBlocked'))->rows, 'reason'));
    }

    public function testADenialOfAnAnswerWithSeveralAddressClassesTakesTheFactorOfThatAnswer(): void
    {
        $center = $this->center();
        $this->seed(
            $this->at(0, ['caller' => 'news', 'host' => 'rebind.example', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'mixed', 'hits' => 1]),
            $this->at(0, ['caller' => 'news', 'host' => 'intranet.test', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'private_ipv4', 'hits' => 4]),
        );
        self::assertSame(['mixed_addresses'], array_column($center->denials(new ViewQuery())->rows, 'factor'));

        $center = $this->center();
        $this->seed(
            $this->at(0, ['caller' => 'news', 'host' => 'rebind.example', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'mixed', 'hits' => 1]),
            $this->at(1, ['caller' => 'news', 'host' => 'metadata.test', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'metadata_hard_deny', 'hits' => 1]),
        );
        self::assertSame(['metadata_target'], array_column($center->denials(new ViewQuery())->rows, 'factor'));
    }

    public function testDenialsCanBeSortedByEveryColumnInBothDirections(): void
    {
        $center  = $this->center();
        $failure = fn (string $reason, string $decision, int $hits, int $lastSeen): StatisticsEntry => $this->at(
            0,
            [
                'decision'     => $decision,
                'guardMode'    => $decision === 'deny' ? 'enforce' : 'observe',
                'reasonCode'   => $reason,
                'addressClass' => 'unknown',
                'hits'         => $hits,
                'lastSeen'     => $lastSeen,
            ],
        );
        $this->seed(
            $failure('endpoint_mismatch', 'deny', 5, self::NOW - 300),
            $failure('scheme_forbidden', 'deny', 1, self::NOW - 900),
            $failure('scheme_forbidden', 'would_deny', 4, self::NOW - 200),
            $failure('option_forbidden', 'would_deny', 2, self::NOW - 100),
            $failure('resolution_unverified', 'deny', 6, self::NOW - 400),
        );
        $reasons = static fn (string $sort, bool $descending = true): array => array_column(
            $center->denials(new ViewQuery(sort: $sort, descending: $descending))->rows,
            'reason',
        );
        // Points of the risk factor: 25 and 20 where a request was sent, 15 and 10 where all were blocked.
        self::assertSame(['scheme_forbidden', 'option_forbidden', 'endpoint_mismatch', 'resolution_unverified'], $reasons('risk'));
        self::assertSame(['resolution_unverified', 'endpoint_mismatch', 'option_forbidden', 'scheme_forbidden'], $reasons('risk', false));
        // Equal totals: the reason code decides, ascending in both directions.
        self::assertSame(['resolution_unverified', 'endpoint_mismatch', 'scheme_forbidden', 'option_forbidden'], $reasons('total'));
        self::assertSame(['option_forbidden', 'endpoint_mismatch', 'scheme_forbidden', 'resolution_unverified'], $reasons('total', false));
        self::assertSame(['resolution_unverified', 'endpoint_mismatch', 'scheme_forbidden', 'option_forbidden'], $reasons('blocked'));
        self::assertSame(['option_forbidden', 'scheme_forbidden', 'endpoint_mismatch', 'resolution_unverified'], $reasons('blocked', false));
        // Equal values: the reason with more decisions comes first, and last when ascending.
        self::assertSame(['scheme_forbidden', 'option_forbidden', 'resolution_unverified', 'endpoint_mismatch'], $reasons('notBlocked'));
        self::assertSame(['endpoint_mismatch', 'resolution_unverified', 'option_forbidden', 'scheme_forbidden'], $reasons('notBlocked', false));
        self::assertSame(['option_forbidden', 'scheme_forbidden', 'endpoint_mismatch', 'resolution_unverified'], $reasons('lastSeen'));
        self::assertSame(['resolution_unverified', 'endpoint_mismatch', 'scheme_forbidden', 'option_forbidden'], $reasons('lastSeen', false));
        self::assertSame(['scheme_forbidden', 'resolution_unverified', 'option_forbidden', 'endpoint_mismatch'], $reasons('label'));
        self::assertSame(['endpoint_mismatch', 'option_forbidden', 'resolution_unverified', 'scheme_forbidden'], $reasons('label', false));
    }

    public function testDenialsListAddressClassesAndCallersByTheirDecisions(): void
    {
        $center = $this->center();
        $denied = fn (string $caller, string $host, string $addressClass, int $hits): StatisticsEntry => $this->at(
            0,
            ['caller' => $caller, 'host' => $host, 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => $addressClass, 'hits' => $hits],
        );
        $this->seed(
            $denied('news', 'a.test', 'private_ipv4', 3),
            $denied('shop', 'b.test', 'loopback', 2),
            $denied('shop', 'c.test', 'loopback', 2),
            $denied('shop', 'd.test', '', 1),
        );
        $row = $center->denials(new ViewQuery())->rows[0];
        self::assertSame(['loopback' => 4, 'private_ipv4' => 3], $row->addressClasses);
        self::assertSame(['shop' => 5, 'news' => 3], $row->callers);
        self::assertSame([8, 4], [$row->blocked, $row->destinations]);
    }

    public function testProfilesCanBeSortedByObservedUseInBothDirections(): void
    {
        $center = $this->center(['endpoints' => ['a' => self::endpoint(), 'b' => self::endpoint(), 'c' => self::endpoint()]]);
        $this->seed(
            $this->at(0, ['profileId' => 'a', 'hits' => 5]),
            $this->at(0, ['profileId' => 'b', 'decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'redirect_forbidden', 'addressClass' => 'unknown', 'hits' => 3]),
            $this->at(0, ['profileId' => 'b', 'decision' => 'deny', 'reasonCode' => 'redirect_forbidden', 'addressClass' => 'unknown', 'hits' => 1]),
            $this->at(0, ['profileId' => 'c', 'decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'redirect_forbidden', 'addressClass' => 'unknown', 'hits' => 1]),
            $this->at(0, ['profileId' => 'c', 'hits' => 9]),
        );
        $ids = static fn (string $sort, bool $descending = true): array => array_column(
            $center->profiles(new ViewQuery(sort: $sort, descending: $descending))->rows,
            'id',
        );
        self::assertSame(['b', 'c', 'a'], $ids('notBlocked'));
        self::assertSame(['a', 'c', 'b'], $ids('notBlocked', false));
        self::assertSame(['c', 'a', 'b'], $ids('total'));
        self::assertSame(['b', 'a', 'c'], $ids('total', false));
        // Equal values: the identifier decides, ascending in both directions.
        self::assertSame(['b', 'a', 'c'], $ids('blocked'));
        self::assertSame(['a', 'c', 'b'], $ids('blocked', false));
        self::assertSame(['a', 'b', 'c'], $ids('risk'));
        self::assertSame(['a', 'b', 'c'], $ids('risk', false));
    }

    public function testADestinationKeepsEverythingAfterItsKindAsTheHost(): void
    {
        $center = $this->center();
        $this->seed($this->at(0, ['host' => '[2001:db8::1]']));
        $row = $center->destinations(new ViewQuery())->rows[0];
        self::assertSame(['plain:[2001:db8::1]', '[2001:db8::1]', '[2001:db8::1]'], [$row->key, $row->label, $row->title]);
    }

    public function testProfilesShowReviewStateExpiryAndObservedUse(): void
    {
        $center = $this->center(
            [
                'endpoints' => [
                    'erp'     => self::endpoint(),
                    'legacy'  => self::endpoint(['reviewAfter' => '2026-10-08', 'owner' => 'Legacy team']),
                    'today'   => self::endpoint(['reviewAfter' => '2026-10-09', 'owner' => 'Büro für ärztliche Dienste']),
                    'gone'    => self::endpoint(['expiresAt' => '2026-10-09T12:20:00+00:00']),
                    'soon'    => self::endpoint(['expiresAt' => '2026-11-08T12:20:00Z', 'purpose' => 'Temporary migration']),
                    'later'   => self::endpoint(['expiresAt' => '2026-11-08T12:20:01Z', 'origin' => 'https://later.example:8443']),
                    'archive' => self::endpoint(['reviewAfter' => '2026-01-01', 'expiresAt' => '2026-02-01T00:00:00Z']),
                ],
            ],
        );
        $this->seed(
            $this->at(0, ['profileId' => 'erp', 'host' => 'erp.test', 'hits' => 9, 'lastSeen' => self::NOW - 5]),
            $this->at(1, ['profileId' => 'erp', 'host' => 'erp.test', 'decision' => 'deny', 'reasonCode' => 'redirect_forbidden', 'addressClass' => 'unknown', 'hits' => 1]),
            // A client bound to an expired profile: the guard rejects the grant before it names the
            // profile, so the decision carries none. This is how the engine records such a call.
            $this->at(0, ['profileId' => '', 'host' => 'erp.test', 'decision' => 'deny', 'reasonCode' => 'grant_invalid', 'addressClass' => 'unknown', 'hits' => 2]),
            $this->at(0, ['profileId' => 'removed', 'host' => 'gone.example', 'hits' => 3]),
            $this->at(0, ['profileId' => '', 'host' => 'public.example', 'hits' => 50]),
        );
        $page = $center->profiles(new ViewQuery());
        self::assertSame(
            [
                // Use after expiry cannot be attributed: an expired profile is never reported as unused.
                ['archive', true, ['expired', 'review_overdue'], 0],
                ['gone', true, ['expired'], 0],
                ['legacy', true, ['review_overdue', 'unused'], 0],
                ['removed', false, ['not_configured'], 3],
                ['erp', true, ['ok'], 10],
                ['later', true, ['unused'], 0],
                ['soon', true, ['expires_soon', 'unused'], 0],
                ['today', true, ['unused'], 0],
            ],
            array_map(static fn (ProfileReport $row): array => [$row->id, $row->configured, $row->statuses, $row->facts->total], $page->rows),
        );
        $erp = $page->rows[4];
        self::assertSame(
            ['https://erp.test', 'Test maintainers', 'Offline contract fixture', ['GET', 'POST'], 'none', '', '', 9, 1, self::NOW - 5],
            [$erp->origin, $erp->owner, $erp->purpose, $erp->methods, $erp->redirects, $erp->reviewAfter, $erp->expiresAt, $erp->facts->allowed, $erp->facts->blocked, $erp->facts->lastSeen],
        );
        self::assertSame(['2026-10-08', ''], [$page->rows[2]->reviewAfter, $page->rows[2]->expiresAt]);
        self::assertSame(['', '2026-10-09T12:20:00+00:00'], [$page->rows[1]->reviewAfter, $page->rows[1]->expiresAt]);
        self::assertSame(['', '', []], [$page->rows[3]->origin, $page->rows[3]->owner, $page->rows[3]->methods]);
        self::assertSame(['archive', 'legacy'], $center->overdueProfiles());

        $ids = static fn (ViewQuery $query): array => array_column($center->profiles($query)->rows, 'id');
        self::assertSame(['legacy'], $ids(new ViewQuery(search: 'TEAM')));
        self::assertSame(['today'], $ids(new ViewQuery(search: 'ÄRZTLICHE')));
        self::assertSame(['archive'], $ids(new ViewQuery(search: 'archive')));
        self::assertSame([], $ids(new ViewQuery(search: 'erphttps')));
        self::assertSame(['soon'], $ids(new ViewQuery(search: 'migration')));
        self::assertSame(['later'], $ids(new ViewQuery(search: 'later.example:8443')));
        self::assertSame(['erp', 'removed', 'archive', 'gone', 'later', 'legacy', 'soon', 'today'], $ids(new ViewQuery(sort: 'total')));
        self::assertSame(['archive', 'erp', 'gone', 'later', 'legacy', 'removed', 'soon', 'today'], $ids(new ViewQuery(sort: 'label', descending: false)));
        self::assertSame(['erp', 'archive', 'gone'], array_slice($ids(new ViewQuery(sort: 'blocked')), 0, 3));
        self::assertSame(['erp', 'removed'], array_slice($ids(new ViewQuery(sort: 'lastSeen')), 0, 2));
        // Another extension used no profile: its rows count nothing, but whether a profile was used
        // at all in the period does not depend on the extension filter.
        $filtered = $center->profiles(new ViewQuery(caller: 'nobody', sort: 'label', descending: false))->rows;
        self::assertSame(['archive', 'erp', 'gone', 'later', 'legacy', 'soon', 'today'], array_column($filtered, 'id'));
        self::assertSame([['ok'], 0], [$filtered[1]->statuses, $filtered[1]->facts->total]);
        self::assertSame([['unused'], 0], [$filtered[6]->statuses, $filtered[6]->facts->total]);
    }

    public function testATrafficFactorNamesTheOverdueProfileItRunsThrough(): void
    {
        $center = $this->center(['endpoints' => ['legacy' => self::endpoint(['reviewAfter' => '2026-10-08'])]]);
        $this->seed($this->at(0, ['caller' => 'news', 'profileId' => 'legacy', 'host' => 'erp.test', 'hits' => 6]));
        $row = $center->extensions(new ViewQuery())->rows[0];
        self::assertSame([10, 'low'], [$row->assessment->score, $row->assessment->level]);
        self::assertSame(['review_overdue', ['legacy'], 6], [$row->assessment->factors[0]->id, $row->assessment->factors[0]->details, $row->assessment->factors[0]->notBlocked]);
    }

    public function testATruncatedDatasetIsMarkedOnEveryReport(): void
    {
        $center = $this->center(limit: 3);
        $this->standardData();
        foreach ([$center->extensions(new ViewQuery()), $center->destinations(new ViewQuery()), $center->denials(new ViewQuery()), $center->profiles(new ViewQuery())] as $page) {
            self::assertInstanceOf(ResultPage::class, $page);
            self::assertTrue($page->truncated);
        }
        // Violations are read first, so they survive the truncation.
        self::assertSame(['address_forbidden'], array_column($center->denials(new ViewQuery())->rows, 'reason'));
        self::assertSame(4, $center->denials(new ViewQuery())->rows[0]->total());
        self::assertSame(['vendor/importer', 'news', '.unknown'], array_column($center->extensions(new ViewQuery(sort: 'blocked'))->rows, 'key'));

        $complete = $this->center(limit: 5);
        $this->standardData();
        self::assertFalse($complete->extensions(new ViewQuery())->truncated);
        self::assertSame(5, $complete->extensions(new ViewQuery())->total);
    }

    public function testStorageReportsSettingsSizeAndAvailability(): void
    {
        $center = $this->center([], new StatisticsSettings(retentionDays: 45, maxRowsPerHour: 700));
        self::assertSame(
            [
                'enabled'            => true,
                'available'          => true,
                'rows'               => 0,
                'oldest'             => null,
                'newest'             => null,
                'retentionDays'      => 45,
                'maxRowsPerHour'     => 700,
                'recordDestinations' => true,
                'destinationSource'  => DestinationIdentifier::SOURCE_PLAIN,
                'guardMode'          => 'enforce',
            ],
            $center->storage(),
        );
        $this->seed($this->at(30, ['lastSeen' => self::NOW - 100000]), $this->at(0, ['lastSeen' => self::NOW - 7]));
        $storage = $center->storage();
        self::assertSame([2, self::HOUR - 30 * 3600, self::NOW - 7], [$storage['rows'], $storage['oldest'], $storage['newest']]);

        // In hash mode without a configured key the decision log keeps no destination, and so do the statistics.
        $hashed = $this->center(['logging' => ['hostMode' => 'hash']], new StatisticsSettings(enabled: false))->storage();
        self::assertSame([false, DestinationIdentifier::SOURCE_NONE], [$hashed['enabled'], $hashed['destinationSource']]);
        $derived = $this->center(['logging' => ['hostMode' => 'hash']], new StatisticsSettings(deriveDestinationKey: true))->storage();
        self::assertSame([true, DestinationIdentifier::SOURCE_DERIVED], [$derived['recordDestinations'], $derived['destinationSource']]);
        $neither = $this->center(['logging' => ['hostMode' => 'hash']], new StatisticsSettings(recordDestinations: false, deriveDestinationKey: true))->storage();
        self::assertSame(DestinationIdentifier::SOURCE_NONE, $neither['destinationSource']);
        $without = $this->center([], new StatisticsSettings(recordDestinations: false))->storage();
        self::assertSame([false, DestinationIdentifier::SOURCE_NONE], [$without['recordDestinations'], $without['destinationSource']]);
    }

    public function testAMissingTableIsReportedAsUnavailableStorage(): void
    {
        $center = $this->center(withTable: false);
        self::assertSame([false, 0, null], [$center->storage()['available'], $center->storage()['rows'], $center->storage()['oldest']]);
        foreach ([$center->extensions(new ViewQuery()), $center->destinations(new ViewQuery()), $center->denials(new ViewQuery()), $center->profiles(new ViewQuery())] as $page) {
            self::assertSame([[], 0, 1, false], [$page->rows, $page->total, $page->pages, $page->truncated]);
        }
        self::assertSame([], $center->callerLabels(Period::Day));
        self::assertSame(0, array_sum(array_column($center->totals(), 'total')));
    }

    public function testAnInvalidGuardConfigurationLeavesTheReportsUsable(): void
    {
        $center = $this->center(['unknownKey' => true]);
        $this->seed($this->at(0, ['profileId' => 'erp', 'host' => 'erp.test', 'hits' => 2]));
        self::assertSame([], $center->overdueProfiles());
        self::assertSame(['not_configured'], $center->profiles(new ViewQuery())->rows[0]->statuses);
        self::assertSame(2, $center->extensions(new ViewQuery())->rows[0]->facts->total);
        self::assertSame([], $center->destinations(new ViewQuery())->rows[0]->aliases);
        self::assertSame('', $center->destinationKeyFor('erp.test'));
    }

    public function testNumericLabelsAndIdentifiersStayDistinctStrings(): void
    {
        $center = $this->center();
        $this->seed(
            $this->at(0, ['caller' => '123', 'profileId' => '2024', 'host' => '10.0.0.1']),
            $this->at(0, ['caller' => '0123', 'profileId' => '2024', 'host' => '10.0.0.2']),
            $this->at(0, ['caller' => '123', 'profileId' => '02024', 'host' => '10.0.0.3']),
        );
        self::assertSame(['0123', '123'], $center->callerLabels(Period::Day));
        self::assertSame(['0123', '123'], array_column($center->extensions(new ViewQuery(sort: 'label', descending: false))->rows, 'key'));
        self::assertSame(['plain:10.0.0.1', 'plain:10.0.0.2', 'plain:10.0.0.3'], array_column($center->destinations(new ViewQuery(sort: 'label', descending: false))->rows, 'key'));
        $profiles = $center->profiles(new ViewQuery(sort: 'label', descending: false))->rows;
        self::assertSame([['02024', 1], ['2024', 2]], array_map(static fn (ProfileReport $row): array => [$row->id, $row->facts->total], $profiles));
    }

    public function testTheListsOnlyProbeTheStoreInsteadOfCountingItsRows(): void
    {
        $center = $this->center();
        $this->seed($this->at(30), $this->at(0, ['lastSeen' => self::NOW - 7]));
        self::assertNotNull($this->database);
        $before  = $this->database->queryBuilders;
        $storage = $center->storage(false);
        self::assertSame(1, $this->database->queryBuilders - $before);
        self::assertSame([true, 0, self::HOUR - 30 * 3600, null], [$storage['available'], $storage['rows'], $storage['oldest'], $storage['newest']]);
        self::assertSame([2, self::NOW - 7], [$center->storage()['rows'], $center->storage()['newest']]);
        self::assertFalse($this->center([], null, ControlCenter::DATASET_LIMIT, false)->storage(false)['available']);
    }

    public function testStorageTellsTheConfiguredGuardMode(): void
    {
        self::assertSame('observe', $this->center(['mode' => 'observe'])->storage()['guardMode']);
        self::assertSame('disabled', $this->center(['mode' => 'disabled'])->storage()['guardMode']);
        self::assertSame('', $this->center(['unknownKey' => true])->storage()['guardMode'], 'an invalid configuration states no mode');
    }

    public function testEveryReportTellsWhetherThePeriodHoldsHostNamesInClearText(): void
    {
        $center = $this->center(['logging' => ['hostMode' => 'hash', 'hostHmacKeyEnv' => 'NO_SUCH_KEY']]);
        // Recorded in plain mode two days ago, before the switch to hash mode.
        $this->seed(
            $this->at(48, ['host' => 'customer-42.shop.example']),
            $this->at(0, ['hostMode' => 'hmac', 'host' => str_repeat('a', 64)]),
            $this->at(1, ['hostMode' => 'folded', 'host' => '', 'port' => 0]),
            $this->at(2, ['hostMode' => 'hmac', 'host' => str_repeat('b', 64)]),
        );
        $query = new ViewQuery(Period::Week);
        self::assertSame(
            [true, true, true, true],
            [$center->extensions($query)->plainHosts, $center->destinations($query)->plainHosts, $center->denials($query)->plainHosts, $center->profiles($query)->plainHosts],
        );
        // The last 24 hours hold only pseudonyms and a counter without a destination.
        self::assertFalse($center->destinations(new ViewQuery())->plainHosts);
    }

    public function testEveryReportTellsHowManyDecisionsOfThePeriodWereOnlyObserved(): void
    {
        $center = $this->center();
        $this->seed(
            $this->at(0, ['hits' => 5]),
            $this->at(1, ['guardMode' => 'observe', 'hits' => 7]),
            $this->at(2, ['guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'endpoint_mismatch', 'hits' => 2]),
            $this->at(30, ['guardMode' => 'observe', 'profileId' => 'erp', 'hits' => 100]),
        );
        $day = new ViewQuery();
        self::assertSame(
            [9, 9, 9, 9],
            [$center->extensions($day)->observed, $center->destinations($day)->observed, $center->denials($day)->observed, $center->profiles($day)->observed],
        );
        self::assertSame(109, $center->extensions(new ViewQuery(Period::Week))->observed);
        // A filter narrows the rows, not what is said about the period.
        $nobody = $center->extensions(new ViewQuery(caller: 'nobody'));
        self::assertSame([0, 9], [$nobody->total, $nobody->observed]);
        self::assertSame(0, $this->center([], null, ControlCenter::DATASET_LIMIT, false)->extensions($day)->observed);
    }

    public function testATruncatedAnalysisStillJudgesUseObserveModeAndClearTextFromTheWholePeriod(): void
    {
        $profiles = ['payments' => self::endpoint(), 'feeds' => self::endpoint(), 'Payments' => self::endpoint(), 'idle' => self::endpoint()];
        $center   = $this->center(['endpoints' => $profiles], null, 3);
        $this->seed(
            $this->at(0, ['caller' => 'news', 'hostMode' => 'hmac', 'host' => str_repeat('a', 64), 'profileId' => 'feeds', 'hits' => 50]),
            $this->at(0, ['caller' => 'news', 'hostMode' => 'hmac', 'host' => str_repeat('b', 64), 'hits' => 40]),
            $this->at(0, ['caller' => 'news', 'hostMode' => 'hmac', 'host' => str_repeat('c', 64), 'hits' => 30]),
            // The one counter the shortened analysis leaves out.
            $this->at(1, ['caller' => 'shop', 'host' => 'pay.example', 'guardMode' => 'observe', 'profileId' => 'payments', 'hits' => 1]),
        );
        $page = $center->profiles(new ViewQuery());
        self::assertTrue($page->truncated);
        self::assertSame([1, true], [$page->observed, $page->plainHosts]);
        $statuses = array_column(array_map(static fn (ProfileReport $row): array => [$row->id, $row->statuses], $page->rows), 1, 0);
        ksort($statuses);
        // A database that ignores case cannot tell "Payments" from "payments": both count as used.
        self::assertSame(['Payments' => ['ok'], 'feeds' => ['ok'], 'idle' => ['unused'], 'payments' => ['ok']], $statuses);

        $complete = $this->center(['endpoints' => $profiles], null, 4);
        $this->seed($this->at(1, ['host' => 'pay.example', 'guardMode' => 'observe', 'profileId' => 'payments', 'hits' => 1]));
        $page = $complete->profiles(new ViewQuery());
        self::assertFalse($page->truncated);
        $statuses = array_column(array_map(static fn (ProfileReport $row): array => [$row->id, $row->statuses], $page->rows), 1, 0);
        ksort($statuses);
        // Read completely, the counters tell the spellings apart.
        self::assertSame(['Payments' => ['unused'], 'feeds' => ['unused'], 'idle' => ['unused'], 'payments' => ['ok']], $statuses);
    }

    public function testAProfileIsNotCalledUnusedWhenTheCountersCannotBeRead(): void
    {
        $center = $this->center(['endpoints' => ['payments' => self::endpoint()]], null, ControlCenter::DATASET_LIMIT, false);
        self::assertSame([['ok']], array_column($center->profiles(new ViewQuery())->rows, 'statuses'));

        // The shortened analysis was read, the look-up over the whole period failed.
        $center = $this->center(['endpoints' => ['payments' => self::endpoint(), 'feeds' => self::endpoint()]], null, 1);
        $this->seed($this->at(0, ['profileId' => 'feeds', 'hits' => 5]), $this->at(0, ['host' => 'b.example', 'guardMode' => 'observe', 'hits' => 2]));
        self::assertInstanceOf(StatisticsDatabase::class, $this->database);
        $connection = $this->database->getConnectionForTable(StatisticsRepository::TABLE);
        self::assertInstanceOf(RecordingConnection::class, $connection);
        $connection->failingQuery = '/observed/';
        $page                     = $center->profiles(new ViewQuery());
        self::assertSame([true, 0], [$page->truncated, $page->observed]);
        self::assertSame([['ok'], ['ok']], array_column($page->rows, 'statuses'));
    }

    public function testAHostRecordedBeforeAndAfterASwitchToHashModeCountsAsOneDestination(): void
    {
        $center = $this->center(['logging' => ['hostMode' => 'hash']], new StatisticsSettings(deriveDestinationKey: true));
        $erp    = $this->identify('erp.test');
        $other  = $this->identify('other.example');
        $this->seed(
            $this->at(480, ['host' => 'erp.test', 'hits' => 3]),
            $this->at(480, ['host' => 'other.example', 'hits' => 1]),
            $this->at(48, ['hostMode' => StatisticsEntry::HOST_HMAC, 'host' => $erp, 'hits' => 2]),
        );
        $month = new ViewQuery(Period::Month);
        $news  = $center->extensions($month)->rows[0];
        self::assertSame(['hmac:' . $erp => 5, 'hmac:' . $other => 1], $news->facts->destinations);
        // The list still shows the clear-text value apart from the pseudonym, as the notice says.
        self::assertSame(['hmac:' . $erp, 'plain:erp.test', 'plain:other.example'], array_column($center->destinations(new ViewQuery(Period::Month, sort: 'label', descending: false))->rows, 'key'));
        self::assertSame([['hmac:' . $erp => 3], ['hmac:' . $other => 1]], array_map(static fn (SubjectReport $row): array => $row->facts->destinations, array_slice($center->destinations(new ViewQuery(Period::Month, sort: 'label', descending: false))->rows, 1)));

        // Without a key the pseudonym of a host cannot be computed: the values stay apart.
        $keyless = $this->center(['logging' => ['hostMode' => 'hash', 'hostHmacKeyEnv' => 'NO_SUCH_KEY']]);
        $this->seed($this->at(480, ['host' => 'erp.test']), $this->at(48, ['hostMode' => StatisticsEntry::HOST_HMAC, 'host' => $erp]));
        self::assertSame(['plain:erp.test' => 1, 'hmac:' . $erp => 1], $keyless->extensions($month)->rows[0]->facts->destinations);
        // In plain mode a clear-text host is its own destination.
        $plain = $this->center();
        $this->seed($this->at(480, ['host' => 'erp.test']));
        self::assertSame(['plain:erp.test' => 1], $plain->extensions($month)->rows[0]->facts->destinations);
    }

    /** Five callers with one distinguishing behaviour each. */
    private function standardData(): void
    {
        $this->seed(
            $this->at(0, ['caller' => 'news', 'host' => 'erp.test', 'profileId' => 'erp', 'hits' => 40, 'lastSeen' => self::NOW - 10]),
            $this->at(1, ['caller' => 'shop', 'host' => 'pay.example', 'scheme' => 'http', 'port' => 80, 'hits' => 6, 'lastSeen' => self::NOW - 4000]),
            $this->at(2, ['caller' => 'shop', 'host' => 'pay.example', 'scheme' => 'http', 'port' => 80, 'hits' => 4, 'lastSeen' => self::NOW - 8000]),
            $this->at(0, ['caller' => 'vendor/importer', 'host' => 'intranet.test', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'private_ipv4', 'hits' => 3, 'lastSeen' => self::NOW - 100]),
            $this->at(3, ['caller' => '.unknown', 'host' => '169.254.169.254', 'scheme' => 'http', 'port' => 80, 'guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'metadata_hard_deny', 'hits' => 1, 'lastSeen' => self::NOW - 12000]),
            $this->at(5, ['caller' => 'core', 'host' => 'get.typo3.org', 'hits' => 2, 'lastSeen' => self::NOW - 20000]),
        );
    }

    /** @param array<string,int|string> $overrides */
    private function at(int $hoursAgo, array $overrides = []): StatisticsEntry
    {
        return Entries::entry($overrides + ['bucket' => self::HOUR - $hoursAgo * 3600]);
    }

    private function seed(StatisticsEntry ...$entries): void
    {
        self::assertInstanceOf(StatisticsRepository::class, $this->repository);
        self::assertSame(0, $this->repository->add(array_values($entries), 1000));
    }

    private function identify(string $host): string
    {
        self::assertInstanceOf(DestinationIdentifier::class, $this->identifier);

        return $this->identifier->identify($host)[0];
    }

    /** @param array<string,mixed> $extension */
    private function center(array $extension = [], ?StatisticsSettings $settings = null, int $limit = ControlCenter::DATASET_LIMIT, bool $withTable = true, int $now = self::NOW): ControlCenter
    {
        $this->database?->close();
        $GLOBALS['TYPO3_CONF_VARS'] = [
            'EXTCONF' => ['nr_http_guard' => $extension + ['logging' => ['hostMode' => 'plain']]],
            'SYS'     => ['encryptionKey' => 'installation secret'],
        ];
        $this->database   = StatisticsDatabase::create($withTable);
        $this->repository = new StatisticsRepository($this->database);
        $loader           = new ConfigurationLoader();
        $configuration    = StatisticsConfiguration::fixed($settings ?? new StatisticsSettings());
        $this->identifier = new DestinationIdentifier($loader, $configuration);

        return new ControlCenter(
            $this->repository,
            $configuration,
            $loader,
            $this->identifier,
            new CallerCatalog(
                $this->packageManager(
                    [
                        'news' => ['path' => '/app/ext/news', 'title' => 'News'],
                        'shop' => ['path' => '/app/ext/shop', 'title' => 'Shop'],
                        'core' => ['path' => '/app/core', 'title' => 'TYPO3 Core', 'framework' => true],
                    ],
                ),
            ),
            new RiskAssessor(),
            new class ($now) implements ClockInterface {
                public function __construct(private readonly int $now) {}

                public function now(): DateTimeImmutable
                {
                    return new DateTimeImmutable('@' . $this->now);
                }

                public function monotonic(): float
                {
                    return 0.0;
                }
            },
            $limit,
        );
    }

    /**
     * @param array<string,mixed> $overrides
     *
     * @return array<string,mixed>
     */
    private static function endpoint(array $overrides = []): array
    {
        return $overrides + [
            'origin'       => 'https://erp.test',
            'allowedCidrs' => ['10.23.5.12/32'],
            'methods'      => ['GET', 'POST'],
            'purpose'      => 'Offline contract fixture',
            'owner'        => 'Test maintainers',
        ];
    }
}
