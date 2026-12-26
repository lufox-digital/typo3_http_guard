<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use DateTimeImmutable;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\NrHttpGuard\Analysis\CallerCatalog;
use Netresearch\NrHttpGuard\Analysis\ControlCenter;
use Netresearch\NrHttpGuard\Analysis\CounterReader;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;
use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use RuntimeException;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * A control center on an in-memory SQLite store with the clock fixed at
 * 2026-10-09T12:20:00Z, twenty minutes into the hour bucket CENTER_HOUR.
 */
trait ControlCenters
{
    use PackageStubs;

    private const CENTER_NOW  = 1_791_548_400;
    private const CENTER_HOUR = 1_791_547_200;

    private ?StatisticsDatabase $statistics             = null;
    private ?StatisticsRepository $statisticsRepository = null;
    private ?DestinationIdentifier $destinationNames    = null;
    private ?MemoryLogger $centerLog                    = null;
    private mixed $centerGlobals                        = null;
    private bool $centerHadGlobals                      = false;
    private bool $centerStarted                         = false;

    /** @param array<string,mixed> $extension guard configuration of the extension */
    private function controlCenter(array $extension = [], ?StatisticsSettings $settings = null, bool $withTable = true, int $limit = CounterReader::LIMIT, int $now = self::CENTER_NOW): ControlCenter
    {
        if (!$this->centerStarted) {
            $this->centerHadGlobals = array_key_exists('TYPO3_CONF_VARS', $GLOBALS);
            $this->centerGlobals    = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
            $this->centerStarted    = true;
        }
        $this->statistics?->close();
        $GLOBALS['TYPO3_CONF_VARS'] = [
            'EXTCONF' => ['nr_http_guard' => $extension + ['logging' => ['hostMode' => 'plain']]],
            'SYS'     => ['encryptionKey' => 'installation secret'],
        ];
        $this->statistics           = StatisticsDatabase::create($withTable);
        $this->statisticsRepository = new StatisticsRepository(fn (): ConnectionPool => $this->statistics);
        $loader                     = new ConfigurationLoader();
        $configuration              = StatisticsConfiguration::fixed($settings ?? new StatisticsSettings(enabled: true));
        $this->destinationNames     = new DestinationIdentifier($loader, $configuration);
        $clock                      = new class ($now) implements ClockInterface {
            public function __construct(private readonly int $now) {}

            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('@' . $this->now);
            }

            public function monotonic(): float
            {
                return 0.0;
            }
        };

        return new ControlCenter(
            new CounterReader($this->statisticsRepository, $configuration, $loader, $this->destinationNames, $clock, $this->centerLog = new MemoryLogger(), $limit),
            $loader,
            $this->destinationNames,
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
            $clock,
        );
    }

    /** @param array<string,int|string> $overrides */
    private function decided(int $hoursAgo, array $overrides = []): StatisticsEntry
    {
        return Entries::entry($overrides + ['bucket' => self::CENTER_HOUR - $hoursAgo * 3600]);
    }

    private function record(StatisticsEntry ...$entries): void
    {
        if (!$this->statisticsRepository instanceof StatisticsRepository || $this->statisticsRepository->add(array_values($entries), 1000) !== 0) {
            throw new RuntimeException('The statistics fixture could not store the entries.');
        }
    }

    /** From now on, a query of the present control center whose SQL matches the pattern fails. */
    private function failing(string $query): void
    {
        $connection = $this->statistics?->getConnectionForTable(StatisticsRepository::TABLE);
        if (!$connection instanceof RecordingConnection) {
            throw new RuntimeException('There is no statistics fixture.');
        }
        $connection->failingQuery = $query;
    }

    /** The stored form of a host name in the present control center. */
    private function stored(string $host): string
    {
        return $this->destinationNames instanceof DestinationIdentifier ? $this->destinationNames->identify($host)[0] : '';
    }

    /**
     * A valid endpoint profile for https://erp.test.
     *
     * @param array<string,mixed> $overrides
     *
     * @return array<string,mixed>
     */
    private static function profile(array $overrides = []): array
    {
        return $overrides + [
            'origin'       => 'https://erp.test',
            'allowedCidrs' => ['10.23.5.12/32'],
            'methods'      => ['GET', 'POST'],
            'purpose'      => 'Offline contract fixture',
            'owner'        => 'Test maintainers',
        ];
    }

    /**
     * A valid connection profile for ftpes://files.test.
     *
     * @param array<string,mixed> $overrides
     *
     * @return array<string,mixed>
     */
    private static function connection(array $overrides = []): array
    {
        return $overrides + [
            'target'       => 'ftpes://files.test',
            'allowedCidrs' => ['10.23.5.13/32'],
            'purpose'      => 'Offline contract fixture',
            'owner'        => 'Test maintainers',
        ];
    }

    private function closeControlCenter(): void
    {
        $this->statistics?->close();
        $this->statistics = null;
        if (!$this->centerStarted) {
            return;
        }
        if ($this->centerHadGlobals) {
            $GLOBALS['TYPO3_CONF_VARS'] = $this->centerGlobals;
        } else {
            unset($GLOBALS['TYPO3_CONF_VARS']);
        }
        $this->centerStarted = false;
    }
}
