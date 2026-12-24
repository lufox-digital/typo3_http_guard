<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Statistics\StatisticsStatus;
use Netresearch\NrHttpGuard\Tests\Fixtures\StatisticsDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TYPO3\CMS\Core\Database\ConnectionPool;

final class StatisticsStatusTest extends TestCase
{
    public function testTheStatusTellsWhetherDecisionsCanBeRecorded(): void
    {
        self::assertSame(['enabled' => true, 'tableAvailable' => true], $this->report(true, true));
        self::assertSame(['enabled' => false, 'tableAvailable' => true], $this->report(false, true));
        // Installed or updated without "extension:setup": the table is missing.
        self::assertSame(['enabled' => true, 'tableAvailable' => false], $this->report(true, false));
    }

    public function testATableThatLacksAColumnIsNotAvailable(): void
    {
        // Updated without "extension:setup": the table is there, the column of the new version is not.
        self::assertSame(['enabled' => true, 'tableAvailable' => false], $this->report(true, true, 'ALTER TABLE ' . StatisticsRepository::TABLE . ' DROP COLUMN address_class'));
    }

    public function testAnUnreachableDatabaseIsNoFailureOfTheDiagnosis(): void
    {
        $repository = new StatisticsRepository(static fn (): ConnectionPool => throw new RuntimeException('no database configured'));
        self::assertSame(
            ['enabled' => true, 'tableAvailable' => false],
            (new StatisticsStatus(StatisticsConfiguration::fixed(new StatisticsSettings(enabled: true)), $repository))->report(),
        );
    }

    /** @return array{enabled:bool,tableAvailable:bool} */
    private function report(bool $enabled, bool $withTable, string $change = ''): array
    {
        $database = StatisticsDatabase::create($withTable);
        try {
            if ($change !== '') {
                $database->getConnectionForTable(StatisticsRepository::TABLE)->executeStatement($change);
            }

            return (new StatisticsStatus(
                StatisticsConfiguration::fixed(new StatisticsSettings(enabled: $enabled)),
                new StatisticsRepository(static fn (): ConnectionPool => $database),
            ))->report();
        } finally {
            $database->close();
        }
    }
}
