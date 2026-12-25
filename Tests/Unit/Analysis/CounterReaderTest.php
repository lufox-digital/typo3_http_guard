<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Closure;
use Doctrine\DBAL\Exception\DriverException;
use Netresearch\NrHttpGuard\Analysis\ControlCenter;
use Netresearch\NrHttpGuard\Analysis\CounterReader;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\PeriodFacts;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\TrendPoint;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Tests\Fixtures\ControlCenters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** What the control center knows about the store and about a period, see CounterReader. */
final class CounterReaderTest extends TestCase
{
    use ControlCenters;

    protected function tearDown(): void
    {
        $this->closeControlCenter();
    }

    public function testStorageReportsSettingsSizeAndAvailability(): void
    {
        $center  = $this->controlCenter([], new StatisticsSettings(enabled: true, retentionDays: 45, maxRowsPerHour: 700));
        $storage = $center->storage();
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $storage['policyRevision']);
        unset($storage['policyRevision']);
        self::assertSame(
            [
                'enabled'            => true,
                'available'          => true,
                'table'              => true,
                'rows'               => 0,
                'oldest'             => null,
                'newest'             => null,
                'retentionDays'      => 45,
                'maxRowsPerHour'     => 700,
                'recordDestinations' => true,
                'destinationSource'  => DestinationIdentifier::SOURCE_PLAIN,
                'destinationKey'     => '',
                'guardMode'          => 'enforce',
            ],
            $storage,
        );
        $this->record($this->decided(30, ['lastSeen' => self::CENTER_NOW - 100000]), $this->decided(0, ['lastSeen' => self::CENTER_NOW - 7]));
        $storage = $center->storage();
        self::assertSame([2, self::CENTER_HOUR - 30 * 3600, self::CENTER_NOW - 7], [$storage['rows'], $storage['oldest'], $storage['newest']]);
    }

    public function testStorageTellsHowDestinationsAreRecorded(): void
    {
        $hash = ['logging' => ['hostMode' => 'hash']];
        // In hash mode without a configured key the decision log keeps no destination, and so do the statistics.
        $storage = $this->controlCenter($hash, new StatisticsSettings(enabled: false))->storage();
        self::assertSame([false, DestinationIdentifier::SOURCE_NONE], [$storage['enabled'], $storage['destinationSource']]);
        $storage = $this->controlCenter($hash, new StatisticsSettings(enabled: true, deriveDestinationKey: true))->storage();
        self::assertSame([true, DestinationIdentifier::SOURCE_DERIVED], [$storage['recordDestinations'], $storage['destinationSource']]);
        $storage = $this->controlCenter($hash, new StatisticsSettings(enabled: true, recordDestinations: false, deriveDestinationKey: true))->storage();
        self::assertSame(DestinationIdentifier::SOURCE_NONE, $storage['destinationSource']);
        $storage = $this->controlCenter([], new StatisticsSettings(enabled: true, recordDestinations: false))->storage();
        self::assertSame([false, DestinationIdentifier::SOURCE_NONE], [$storage['recordDestinations'], $storage['destinationSource']]);
    }

    /** The module names the variable, so that the reader can look for it in the settings of PHP-FPM. */
    public function testStorageNamesTheVariableWhoseKeyDoesNotArrive(): void
    {
        $settings = ['logging' => ['hostMode' => 'hash', 'hostHmacKeyEnv' => 'NO_SUCH_KEY']];
        $source   = fn (array $extension, StatisticsSettings $statistics): array => array_values(array_intersect_key($this->controlCenter($extension, $statistics)->storage(), ['destinationSource' => '', 'destinationKey' => '']));
        self::assertSame([DestinationIdentifier::SOURCE_KEY_MISSING, 'NO_SUCH_KEY'], $source($settings, new StatisticsSettings(enabled: true)));
        // A key derived from the encryption key takes its place, and nothing is missing.
        self::assertSame([DestinationIdentifier::SOURCE_DERIVED, 'NO_SUCH_KEY'], $source($settings, new StatisticsSettings(enabled: true, deriveDestinationKey: true)));
        self::assertSame([DestinationIdentifier::SOURCE_NONE, 'NO_SUCH_KEY'], $source($settings, new StatisticsSettings(enabled: true, recordDestinations: false)));
        self::assertSame([DestinationIdentifier::SOURCE_NONE, ''], $source($settings + ['unknownKey' => true], new StatisticsSettings(enabled: true)));
    }

    public function testStorageTellsModeAndRevisionOfThePolicy(): void
    {
        $enforce = $this->controlCenter()->storage();
        $observe = $this->controlCenter(['mode' => 'observe'])->storage();
        self::assertSame(['enforce', 'observe'], [$enforce['guardMode'], $observe['guardMode']]);
        self::assertNotSame($enforce['policyRevision'], $observe['policyRevision']);
        self::assertSame('disabled', $this->controlCenter(['mode' => 'disabled'])->storage()['guardMode']);
        $invalid = $this->controlCenter(['unknownKey' => true])->storage();
        self::assertSame(['', ''], [$invalid['guardMode'], $invalid['policyRevision']], 'an invalid configuration states neither');
    }

    public function testMostViewsOnlyProbeTheStoreInsteadOfCountingItsRows(): void
    {
        $center = $this->controlCenter();
        $this->record($this->decided(30), $this->decided(0, ['lastSeen' => self::CENTER_NOW - 7]));
        self::assertNotNull($this->statistics);
        $before  = $this->statistics->queryBuilders;
        $storage = $center->storage(false);
        self::assertSame(1, $this->statistics->queryBuilders - $before);
        self::assertSame([true, 0, self::CENTER_HOUR - 30 * 3600, null], [$storage['available'], $storage['rows'], $storage['oldest'], $storage['newest']]);
        self::assertSame([2, self::CENTER_NOW - 7], [$center->storage()['rows'], $center->storage()['newest']]);
        self::assertFalse($this->controlCenter(withTable: false)->storage(false)['available']);
    }

    public function testAMissingTableIsReportedAsUnavailableStorage(): void
    {
        $center = $this->controlCenter(withTable: false);
        self::assertSame([false, false, 0, null], [$center->storage()['available'], $center->storage()['table'], $center->storage()['rows'], $center->storage()['oldest']]);
        // The module says what to do. A log entry for every page would add nothing.
        self::assertSame([], $this->centerLog?->records);
        foreach ($this->reports($center, new ViewQuery()) as $name => $page) {
            self::assertSame([[], 0, 1], [$page->rows, $page->total, $page->pages], $name);
            self::assertEquals(new PeriodFacts(covered: false), $page->facts, $name);
        }
        self::assertSame([], $center->callerLabels(Period::Day));
        self::assertSame(0, array_sum(array_column($center->totals(), 'total')));
    }

    public function testEveryReportTellsWhenSomethingWasRecordedAndSentAnyway(): void
    {
        $center = $this->controlCenter();
        $this->record(
            $this->decided(0, ['hits' => 5, 'lastSeen' => self::CENTER_NOW - 60]),
            $this->decided(1, ['guardMode' => 'observe', 'hits' => 7, 'lastSeen' => self::CENTER_NOW - 5000]),
            $this->decided(1, ['decision' => 'deny', 'reasonCode' => 'endpoint_mismatch', 'lastSeen' => self::CENTER_NOW - 5500]),
            $this->decided(1, ['guardMode' => 'observe', 'decision' => 'unverifiable', 'reasonCode' => 'resolution_unverified', 'lastSeen' => self::CENTER_NOW - 6000]),
            $this->decided(2, ['guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'endpoint_mismatch', 'lastSeen' => self::CENTER_NOW - 7000]),
            $this->decided(22, ['guardMode' => 'disabled', 'lastSeen' => self::CENTER_NOW - 9000]),
        );
        // Neither an allowed request in observe mode nor a blocked one was sent although it failed.
        $expected = new PeriodFacts(self::CENTER_NOW - 60, self::CENTER_NOW - 6000, false, true, true, self::CENTER_HOUR - 22 * 3600);
        foreach ($this->reports($center, new ViewQuery()) as $name => $page) {
            self::assertEquals($expected, $page->facts, $name);
        }
        self::assertEquals($expected, $center->facts(Period::Day));
        // A filter narrows the rows, not what is said about the period.
        $nobody = $center->extensions(new ViewQuery(caller: 'nobody'));
        self::assertSame(0, $nobody->total);
        self::assertEquals($expected, $nobody->facts);
    }

    /** @param int $early hours ago, in the first tenth of the period: the counters cover it */
    #[DataProvider('periods')]
    public function testHoursAheadOfTheClockCountInNoFigure(Period $period, int $early): void
    {
        $profiles = ['endpoints' => ['payments' => self::profile(), 'feeds' => self::profile()]];
        foreach ([CounterReader::LIMIT, 1] as $limit) {
            $center = $this->controlCenter($profiles, limit: $limit);
            $this->record(
                $this->decided(0, ['hostMode' => 'hmac', 'host' => str_repeat('a', 64), 'hits' => 2, 'lastSeen' => self::CENTER_NOW - 30]),
                $this->decided(1, ['hostMode' => 'hmac', 'host' => str_repeat('b', 64), 'hits' => 1, 'profileId' => 'feeds', 'lastSeen' => self::CENTER_NOW - 4000]),
                $this->decided($early, ['hostMode' => 'hmac', 'host' => str_repeat('c', 64), 'hits' => 4, 'lastSeen' => self::CENTER_NOW - $early * 3600]),
                // Stored by a process whose clock was ahead: one hour, and a year.
                $this->decided(-1, ['caller' => 'shop', 'host' => 'b.example', 'hits' => 30, 'profileId' => 'payments', 'lastSeen' => self::CENTER_NOW + 3600]),
                $this->decided(-8760, ['caller' => 'shop', 'guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'invalid_target', 'hits' => 500, 'lastSeen' => self::CENTER_NOW + 8760 * 3600]),
            );
            self::assertSame(7, $center->totals()[$period->value]['total']);
            self::assertSame(7, array_sum(array_map(static fn (TrendPoint $point): int => $point->total(), $center->trend($period))));
            self::assertSame(['news'], $center->callerLabels($period));
            self::assertEquals(new PeriodFacts(self::CENTER_NOW - 30, 0, $limit === 1, false, true, self::CENTER_HOUR - $early * 3600), $center->facts($period));
            self::assertSame(['feeds' => ['ok'], 'payments' => ['unused']], $this->statuses($center->profiles(new ViewQuery(period: $period))));
            self::assertSame(5, $center->storage()['rows'], 'the size of the table counts them');
        }
    }

    /** @return iterable<string,array{Period,int}> */
    public static function periods(): iterable
    {
        yield 'day' => [Period::Day, 22];
        yield 'week' => [Period::Week, 160];
        yield 'month' => [Period::Month, 690];
    }

    public function testClearTextIsReportedForThePeriodThatHoldsIt(): void
    {
        $center = $this->controlCenter(['logging' => ['hostMode' => 'hash', 'hostHmacKeyEnv' => 'NO_SUCH_KEY']]);
        // Recorded in plain mode two days ago, before the switch to hash mode.
        $this->record(
            $this->decided(48, ['host' => 'customer-42.shop.example']),
            $this->decided(0, ['hostMode' => 'hmac', 'host' => str_repeat('a', 64)]),
            $this->decided(1, ['hostMode' => 'folded', 'host' => '', 'port' => 0]),
            $this->decided(2, ['hostMode' => 'hmac', 'host' => str_repeat('b', 64)]),
        );
        self::assertTrue($center->facts(Period::Week)->plainHosts);
        self::assertFalse($center->facts(Period::Day)->plainHosts, 'the last 24 hours hold only pseudonyms and a counter without a destination');
    }

    public function testAnIncompleteAnalysisIsMarkedOnEveryReport(): void
    {
        $data = function (): void {
            $this->record(
                $this->decided(0, ['caller' => 'news', 'host' => 'erp.test', 'profileId' => 'erp', 'hits' => 40]),
                $this->decided(1, ['caller' => 'shop', 'host' => 'pay.example', 'hits' => 6]),
                $this->decided(0, ['caller' => 'vendor/importer', 'host' => 'intranet.test', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'private_ipv4', 'hits' => 3]),
                $this->decided(3, ['caller' => '.unknown', 'host' => '169.254.169.254', 'guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'metadata_hard_deny']),
                $this->decided(5, ['caller' => 'core', 'host' => 'get.typo3.org', 'hits' => 2]),
            );
        };
        $center = $this->controlCenter(limit: 3);
        $data();
        foreach ($this->reports($center, new ViewQuery()) as $name => $page) {
            self::assertTrue($page->facts->truncated, $name);
        }
        // Violations are read first, so that they survive a cut.
        self::assertSame(['169.254.169.254', 'intranet.test'], array_map(static fn ($row): string => $row->destination->host, $center->violations(new ViewQuery())->rows));
        self::assertSame(['.unknown', 'vendor/importer', 'news'], array_column($center->extensions(new ViewQuery())->rows, 'key'));

        $complete = $this->controlCenter(limit: 5);
        $data();
        self::assertSame([false, 5], [$complete->extensions(new ViewQuery())->facts->truncated, $complete->extensions(new ViewQuery())->total]);
    }

    public function testAnIncompleteAnalysisStillKnowsUseSentRequestsAndClearTextOfTheWholePeriod(): void
    {
        $profiles = ['payments' => self::profile(), 'feeds' => self::profile(), 'Payments' => self::profile(), 'idle' => self::profile()];
        $center   = $this->controlCenter(['endpoints' => $profiles], limit: 3);
        $sent     = ['guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'redirect_forbidden'];
        $this->record(
            $this->decided(0, $sent + ['caller' => 'news', 'hostMode' => 'hmac', 'host' => str_repeat('a', 64), 'profileId' => 'feeds', 'hits' => 50, 'lastSeen' => self::CENTER_NOW - 900]),
            $this->decided(0, $sent + ['caller' => 'news', 'hostMode' => 'hmac', 'host' => str_repeat('b', 64), 'hits' => 40, 'lastSeen' => self::CENTER_NOW - 900]),
            $this->decided(0, $sent + ['caller' => 'news', 'hostMode' => 'hmac', 'host' => str_repeat('c', 64), 'hits' => 30, 'lastSeen' => self::CENTER_NOW - 900]),
            // The one counter that the shortened analysis leaves out.
            $this->decided(22, $sent + ['caller' => 'shop', 'host' => 'pay.example', 'profileId' => 'payments', 'hits' => 1, 'lastSeen' => self::CENTER_NOW - 700]),
        );
        $page = $center->profiles(new ViewQuery());
        self::assertEquals(new PeriodFacts(self::CENTER_NOW - 700, self::CENTER_NOW - 700, true, true, true, self::CENTER_HOUR - 22 * 3600), $page->facts);
        // A database that ignores case cannot tell "Payments" from "payments": both count as used.
        self::assertSame(['Payments' => ['ok'], 'feeds' => ['ok'], 'idle' => ['unused'], 'payments' => ['ok']], $this->statuses($page));

        $complete = $this->controlCenter(['endpoints' => $profiles], limit: 4);
        $this->record($this->decided(22, ['host' => 'pay.example', 'guardMode' => 'observe', 'profileId' => 'payments', 'hits' => 1]));
        // Read completely, the counters tell the spellings apart.
        self::assertSame(['Payments' => ['unused'], 'feeds' => ['unused'], 'idle' => ['unused'], 'payments' => ['ok']], $this->statuses($complete->profiles(new ViewQuery())));
    }

    /**
     * A query that fails must not look like a period without decisions.
     *
     * @param Closure(ControlCenter): mixed $view
     */
    #[DataProvider('failingQueries')]
    public function testAQueryThatFailsMakesTheFiguresUnavailableAndGoesToTheLog(string $query, Closure $view): void
    {
        $center = $this->controlCenter(['endpoints' => ['payments' => self::profile()]], limit: 1);
        $this->record($this->decided(0), $this->decided(0, ['host' => 'b.example']));
        $this->failing($query);
        $view($center);
        $storage = $center->storage(false);
        self::assertSame([true, false, true], [$storage['enabled'], $storage['available'], $storage['table']]);
        self::assertCount(1, $this->centerLog->records ?? []);
        [$level, $message, $context] = $this->centerLog->records[0] ?? [null, '', []];
        self::assertSame(['error', 'The decision statistics could not be read.'], [$level, $message]);
        self::assertInstanceOf(RuntimeException::class, $context['exception'] ?? null);
        self::assertSame('Query 1 was rejected.', $context['exception']->getMessage());
    }

    public function testTheLogNamesTheFirstOfSeveralFailures(): void
    {
        $views = [
            static fn (ControlCenter $center): mixed => $center->violations(new ViewQuery()),
            static fn (ControlCenter $center): mixed => $center->totals(),
        ];
        foreach ([$views, array_reverse($views)] as $order) {
            $center = $this->controlCenter();
            $this->failing('/SELECT/');
            foreach ($order as $view) {
                $view($center);
            }
            self::assertFalse($center->storage(false)['available']);
            self::assertCount(1, $this->centerLog->records ?? []);
            $failure = $this->centerLog->records[0][2]['exception'] ?? null;
            self::assertInstanceOf(RuntimeException::class, $failure);
            self::assertSame('Query 1 was rejected.', $failure->getMessage());
        }
    }

    /** @return iterable<string,array{string,Closure(ControlCenter): mixed}> */
    public static function failingQueries(): iterable
    {
        yield 'the counters of the period' => ['/failure_rank/', static fn (ControlCenter $center): mixed => $center->violations(new ViewQuery())];

        yield 'the facts about a shortened analysis' => ['/sent_until/', static fn (ControlCenter $center): mixed => $center->profiles(new ViewQuery())];

        yield 'the decisions per hour' => ['/GROUP BY "bucket"/', static fn (ControlCenter $center): mixed => $center->totals()];

        yield 'the first hour' => ['/AS "oldest"/', static fn (ControlCenter $center): mixed => null];
    }

    public function testAFailureBecauseOfAnOutdatedTableIsNamedAsSuch(): void
    {
        $center = $this->controlCenter();
        self::assertNotNull($this->statistics);
        $this->statistics->getConnectionForTable(StatisticsRepository::TABLE)->executeStatement('ALTER TABLE ' . StatisticsRepository::TABLE . ' DROP COLUMN address_class');
        $this->failing('/failure_rank/');
        self::assertSame([], $center->violations(new ViewQuery())->rows);
        self::assertSame([false, false], [$center->storage()['available'], $center->storage()['table']]);
        self::assertSame([], $this->centerLog?->records);
    }

    public function testADamagedTableIsNotCalledOutdated(): void
    {
        $center = $this->controlCenter();
        $this->record($this->decided(0));
        $this->statistics?->damageTable();
        self::assertSame([], $center->violations(new ViewQuery())->rows);
        // "extension:setup" would not repair it, so the module must not recommend that.
        self::assertSame([false, true], [$center->storage()['available'], $center->storage()['table']]);
        $failure = $this->centerLog?->records[0][2]['exception'] ?? null;
        self::assertInstanceOf(DriverException::class, $failure);
        self::assertStringContainsString('integer overflow', $failure->getMessage());
    }

    public function testAProfileIsNotCalledUnusedWhenTheCountersCannotBeRead(): void
    {
        $center = $this->controlCenter(['endpoints' => ['payments' => self::profile()]], withTable: false);
        self::assertSame(['payments' => ['ok']], $this->statuses($center->profiles(new ViewQuery())));

        // The shortened analysis was read, the look-up over the whole period failed.
        $center = $this->controlCenter(['endpoints' => ['payments' => self::profile(), 'feeds' => self::profile()]], limit: 1);
        $this->record(
            $this->decided(0, ['profileId' => 'feeds', 'hits' => 5, 'lastSeen' => self::CENTER_NOW - 40]),
            $this->decided(0, ['host' => 'b.example', 'guardMode' => 'observe', 'hits' => 2]),
        );
        $this->failing('/sent_until/');
        $page = $center->profiles(new ViewQuery());
        // What was read is still reported, and marked as incomplete. An allowed decision in observe
        // mode is no request that was sent although it failed.
        self::assertEquals(new PeriodFacts(self::CENTER_NOW - 40, 0, true, true, false, self::CENTER_HOUR), $page->facts);
        self::assertSame(['feeds' => ['ok'], 'payments' => ['ok']], $this->statuses($page));
    }

    /**
     * Soon after recording was switched on, or while it is off, a missing counter means nothing:
     * no profile is called unused, and the period is marked as not covered.
     */
    public function testAMissingCounterMeansSomethingOnlyWhenRecordingCoversThePeriod(): void
    {
        $state = function (?int $hoursAgo, bool $enabled, ?int $older = null, Period $period = Period::Day): array {
            $center = $this->controlCenter(['endpoints' => ['idle' => self::profile()]], new StatisticsSettings(enabled: $enabled));
            foreach (array_filter([$hoursAgo, $older], is_int(...)) as $hour) {
                $this->record($this->decided($hour));
            }
            $page = $center->profiles(new ViewQuery($period));

            return [$page->facts->covered, $page->facts->firstHour, $this->statuses($page)['idle']];
        };
        $hour = static fn (int $ago): int => self::CENTER_HOUR - $ago * 3600;
        // The day began 23 hours and 20 minutes ago; a tenth of that is 2 hours and 20 minutes.
        self::assertSame([true, $hour(21), ['unused']], $state(21, true));
        self::assertSame([false, $hour(20), ['ok']], $state(20, true));
        // The week began 167 hours and 20 minutes ago; a tenth of that is 16 hours and 44 minutes.
        self::assertSame([true, $hour(151), ['unused']], $state(151, true, period: Period::Week));
        self::assertSame([false, $hour(150), ['ok']], $state(150, true, period: Period::Week));
        self::assertSame([false, $hour(0), ['ok']], $state(0, true), 'one hour after switching on');
        self::assertSame([false, 0, ['ok']], $state(null, true), 'nothing recorded yet');
        self::assertSame([false, $hour(0), ['ok']], $state(0, true, 200), 'recording may have been off since an older counter');
        self::assertSame([false, $hour(23), ['ok']], $state(23, false), 'recording is off');
        self::assertSame([false, 0, ['ok']], $state(-2, true), 'only a clock that was ahead stored counters');

        // The same holds when the analysis was shortened.
        $center = $this->controlCenter(['endpoints' => ['idle' => self::profile()]], limit: 1);
        $this->record($this->decided(0), $this->decided(0, ['host' => 'b.example']));
        $page = $center->profiles(new ViewQuery());
        self::assertSame([true, false, ['idle' => ['ok']]], [$page->facts->truncated, $page->facts->covered, $this->statuses($page)]);
    }

    public function testTheCountersOfAPeriodAreReadOnce(): void
    {
        $center = $this->controlCenter();
        $this->record($this->decided(0));
        $center->extensions(new ViewQuery());
        self::assertNotNull($this->statistics);
        $before = $this->statistics->queryBuilders;
        foreach ($this->reports($center, new ViewQuery(search: 'news')) as $page) {
            self::assertFalse($page->facts->truncated);
        }
        self::assertSame($before, $this->statistics->queryBuilders);
        $center->extensions(new ViewQuery(Period::Week));
        self::assertGreaterThan($before, $this->statistics->queryBuilders);
    }

    /** @return array<string,ResultPage<covariant object>> */
    private function reports(ControlCenter $center, ViewQuery $query): array
    {
        return [
            'extensions'   => $center->extensions($query),
            'destinations' => $center->destinations($query),
            'violations'   => $center->violations($query),
            'profiles'     => $center->profiles($query),
        ];
    }

    /**
     * @param ResultPage<ProfileReport> $page
     *
     * @return array<string,list<string>> identifier => states
     */
    private function statuses(ResultPage $page): array
    {
        $statuses = [];
        foreach ($page->rows as $row) {
            $statuses[$row->id] = $row->statuses;
        }
        ksort($statuses);

        return $statuses;
    }
}
