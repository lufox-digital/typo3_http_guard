<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Statistics\CallerResolverInterface;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;
use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Tests\Fixtures\RecorderHarness;
use Netresearch\NrHttpGuard\Tests\Fixtures\StatisticsDatabase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Log\LogManagerInterface;

// A process that records one decision and ends without writing it itself, as a web request does.
// It prints what the table holds after the recorder's own shutdown function ran.
// Usage: record-and-end.php [fork|exhaust]
//   fork     a child process ends first; both print what their copy of the table holds
//   exhaust  the process ends because it has used up its memory
require dirname(__DIR__) . '/bootstrap.php';

$GLOBALS['TYPO3_CONF_VARS'] = ['HTTP' => [], 'EXTCONF' => []];
$database                   = StatisticsDatabase::create();
$loader                     = new ConfigurationLoader();
$configuration              = StatisticsConfiguration::fixed(new StatisticsSettings(enabled: true));
$layer                      = '';
$recorder                   = new DecisionRecorder(
    $configuration,
    $loader,
    new class implements CallerResolverInterface {
        public function resolve(): string
        {
            return 'demo';
        }
    },
    new DestinationIdentifier($loader, $configuration),
    new StatisticsRepository(static function () use ($database, &$layer): StatisticsDatabase {
        // Loading the database layer of TYPO3 takes more memory than PHP leaves after a memory error.
        $layer = str_repeat('x', 5_000_000);

        return $database;
    }),
    new class implements LogManagerInterface {
        public function getLogger(string $name = ''): LoggerInterface
        {
            return new NullLogger();
        }
    },
);
// Registered after the function of the recorder, so it runs after it.
register_shutdown_function(static function () use ($database): void {
    ini_set('memory_limit', '-1');
    echo json_encode($database->rows(), JSON_THROW_ON_ERROR), PHP_EOL;
});
$recorder->record(RecorderHarness::event(time: gmdate('Y-m-d\TH:i:s.000P')));

if (($argv[1] ?? '') === 'fork' && ($child = pcntl_fork()) > 0) {
    pcntl_waitpid($child, $status);
}
if (($argv[1] ?? '') === 'exhaust') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    ini_set('memory_limit', (string) (memory_get_usage(true) + 4_000_000));
    for ($chain = [], $length = 0; $length >= 0; ++$length) {
        $chain = [$chain];
    }
}
