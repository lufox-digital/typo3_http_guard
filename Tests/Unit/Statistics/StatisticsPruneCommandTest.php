<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use DateTimeImmutable;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\NrHttpGuard\Command\StatisticsPruneCommand;
use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use Netresearch\NrHttpGuard\Tests\Fixtures\StatisticsDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use TYPO3\CMS\Core\Database\ConnectionPool;

final class StatisticsPruneCommandTest extends TestCase
{
    /** 2026-10-09T12:20:00Z */
    private const NOW  = 1_791_548_400;
    private const HOUR = 1_791_547_200;

    private ?StatisticsDatabase $database = null;

    protected function tearDown(): void
    {
        $this->database?->close();
    }

    public function testCountersOlderThanTheRetentionPeriodAreRemoved(): void
    {
        $tester = $this->tester(new StatisticsSettings(retentionDays: 2));
        $this->seed(0, 47, 48, 49, 500);
        self::assertSame(0, $tester->execute([]));
        self::assertSame(['status' => 'ok', 'retentionDays' => 2, 'removedCounters' => 2], $this->payload($tester));
        // The hour that contains the cut-off is kept completely.
        self::assertSame([self::HOUR - 48 * 3600, self::HOUR - 47 * 3600, self::HOUR], $this->buckets());
        self::assertSame(0, $tester->execute([]));
        self::assertSame(0, $this->payload($tester)['removedCounters']);
    }

    public function testCountersMoreThanADayAheadOfTheClockAreRemoved(): void
    {
        $tester = $this->tester(new StatisticsSettings(retentionDays: 2));
        // Stored by a process whose clock was ahead: by a time zone, by a day, by a day and an hour, by a year.
        $this->seed(-8760, -25, -24, -11, 0, 49);
        self::assertSame(0, $tester->execute(['--days' => '730']));
        self::assertSame(['status' => 'ok', 'retentionDays' => 730, 'removedCounters' => 2], $this->payload($tester));
        self::assertSame([self::HOUR - 49 * 3600, self::HOUR, self::HOUR + 11 * 3600, self::HOUR + 24 * 3600], $this->buckets());
        $this->seed(-25);
        self::assertSame(0, $tester->execute([]));
        self::assertSame(['status' => 'ok', 'retentionDays' => 2, 'removedCounters' => 2], $this->payload($tester), 'expired and ahead of the clock');
    }

    public function testTheDaysOptionOverridesTheConfiguredPeriod(): void
    {
        $tester = $this->tester(new StatisticsSettings(retentionDays: 90));
        $this->seed(0, 30, 200);
        self::assertSame(0, $tester->execute(['--days' => '1']));
        self::assertSame(['status' => 'ok', 'retentionDays' => 1, 'removedCounters' => 2], $this->payload($tester));
        self::assertSame([self::HOUR], $this->buckets());
    }

    public function testTheAllOptionRemovesEveryCounterTheCurrentHourIncluded(): void
    {
        $tester = $this->tester(new StatisticsSettings(retentionDays: 90));
        $this->seed(0, 30, 200);
        // A period with or without a retention period: both make no sense together and remove nothing.
        self::assertSame(2, $tester->execute(['--all' => true, '--days' => '1']));
        self::assertSame(['status' => 'error', 'reason' => 'all_with_days'], $this->payload($tester));
        self::assertCount(3, $this->buckets());
        self::assertSame(0, $tester->execute(['--all' => true]));
        self::assertSame(['status' => 'ok', 'removed' => 'all', 'removedCounters' => 3], $this->payload($tester));
        self::assertSame([], $this->buckets());
    }

    public function testAnInvalidDaysOptionRemovesNothing(): void
    {
        $tester = $this->tester(new StatisticsSettings(retentionDays: 1));
        $this->seed(0, 500);
        foreach (['0', '-1', '731', '1.5', 'all', '', '1 OR 1=1', '00001'] as $days) {
            self::assertSame(2, $tester->execute(['--days' => $days]), $days);
            self::assertSame(['status' => 'error', 'reason' => 'invalid_days'], $this->payload($tester), $days);
        }
        self::assertCount(2, $this->buckets());
    }

    public function testAnUnavailableStoreIsReportedWithoutDetails(): void
    {
        $tester = $this->tester(new StatisticsSettings(), false);
        self::assertSame(3, $tester->execute([]));
        $output = $this->payload($tester);
        self::assertSame(['status', 'reason', 'exception'], array_keys($output));
        self::assertSame(['error', 'storage_unavailable'], [$output['status'], $output['reason']]);
        self::assertIsString($output['exception']);
        self::assertTrue(class_exists($output['exception']));
    }

    public function testTheBoundsOfTheDaysOptionAreAcceptedAndTheResultIsOneJsonLine(): void
    {
        $tester = $this->tester(new StatisticsSettings(retentionDays: 90));
        $this->seed(0, 730 * 24, 730 * 24 + 1);
        self::assertSame(0, $tester->execute(['--days' => '730']));
        self::assertSame('{"status":"ok","retentionDays":730,"removedCounters":1}', trim($tester->getDisplay()));
        self::assertSame(0, $tester->execute(['--days' => '0001']));
        self::assertSame('{"status":"ok","retentionDays":1,"removedCounters":1}', trim($tester->getDisplay()));
        self::assertSame(0, $tester->execute([]));
        self::assertSame('{"status":"ok","retentionDays":90,"removedCounters":0}', trim($tester->getDisplay()));
    }

    public function testOnlyPlainDayNumbersInsideTheAllowedRangeAreAccepted(): void
    {
        $tester = $this->tester(new StatisticsSettings(retentionDays: 1));
        $this->seed(0, 500);
        foreach (['0', '0000', '731', '7300', '00030', "30\n", ' 30', '30 ', '+30', '3e1', '0x1e', '१'] as $days) {
            self::assertSame(2, $tester->execute(['--days' => $days]), var_export($days, true));
            self::assertSame('{"status":"error","reason":"invalid_days"}', trim($tester->getDisplay()), var_export($days, true));
        }
        self::assertCount(2, $this->buckets());
    }

    #[DataProvider('clocks')]
    public function testTheCutOffIsExactlyTheRetentionPeriodBeforeNow(string $now): void
    {
        $tester = $this->tester(new StatisticsSettings(retentionDays: 2), true, $now);
        $this->seed(0, 47, 48, 49);
        self::assertSame(0, $tester->execute([]));
        // The hour that contains the cut-off is kept completely, the hour before it is removed.
        self::assertSame([self::HOUR - 48 * 3600, self::HOUR - 47 * 3600, self::HOUR], $this->buckets());
    }

    /** @return iterable<string,array{string}> */
    public static function clocks(): iterable
    {
        yield 'on the hour' => ['2026-10-09T12:00:00Z'];
        yield 'two seconds before the next hour' => ['2026-10-09T12:59:58Z'];
    }

    public function testAnUnavailableStoreNamesTheExceptionClassOnly(): void
    {
        $tester = $this->tester(new StatisticsSettings(), false);
        self::assertSame(3, $tester->execute(['--days' => '30']));
        self::assertMatchesRegularExpression(
            '/^\{"status":"error","reason":"storage_unavailable","exception":"[A-Za-z0-9_]+(?:\\\\\\\\[A-Za-z0-9_]+)*"\}$/D',
            trim($tester->getDisplay()),
        );
    }

    private function tester(StatisticsSettings $settings, bool $withTable = true, string $now = '2026-10-09T12:20:00Z'): CommandTester
    {
        $this->database = StatisticsDatabase::create($withTable);
        $command        = new StatisticsPruneCommand(
            new StatisticsRepository(fn (): ConnectionPool => $this->database),
            StatisticsConfiguration::fixed($settings),
            new class ($now) implements ClockInterface {
                public function __construct(private readonly string $now) {}

                public function now(): DateTimeImmutable
                {
                    return new DateTimeImmutable($this->now);
                }

                public function monotonic(): float
                {
                    return 0.0;
                }
            },
        );
        self::assertSame('http-guard:statistics-prune', $command->getName());

        return new CommandTester($command);
    }

    private function seed(int ...$hoursAgo): void
    {
        self::assertInstanceOf(StatisticsDatabase::class, $this->database);
        $entries = [];
        foreach ($hoursAgo as $hours) {
            $entries[] = Entries::entry(['bucket' => self::HOUR - $hours * 3600, 'lastSeen' => self::NOW - $hours * 3600]);
        }
        self::assertSame(0, (new StatisticsRepository(fn (): ConnectionPool => $this->database))->add($entries, 1000));
    }

    /** @return list<int> */
    private function buckets(): array
    {
        self::assertInstanceOf(StatisticsDatabase::class, $this->database);

        return array_map(static fn (array $row): int => (int) $row['bucket'], $this->database->rows());
    }

    /** @return array<string,mixed> */
    private function payload(CommandTester $tester): array
    {
        $decoded = json_decode(trim($tester->getDisplay()), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
