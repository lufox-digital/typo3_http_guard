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
use Psr\Log\NullLogger;

// A process that records one decision and ends without writing it itself, as a web request does.
// It prints what the table holds after the recorder's own shutdown function ran.
require dirname(__DIR__) . '/bootstrap.php';

$GLOBALS['TYPO3_CONF_VARS'] = ['HTTP' => [], 'EXTCONF' => []];
$database                   = StatisticsDatabase::create();
$loader                     = new ConfigurationLoader();
$configuration              = StatisticsConfiguration::fixed(new StatisticsSettings(enabled: true));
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
    new StatisticsRepository(static fn (): StatisticsDatabase => $database),
    new NullLogger(),
);
// Registered after the function of the recorder, so it runs after it.
register_shutdown_function(static function () use ($database): void {
    echo json_encode($database->rows(), JSON_THROW_ON_ERROR);
});
$recorder->record(RecorderHarness::event(time: gmdate('Y-m-d\TH:i:s.000P')));
if (($argv[1] ?? '') === 'exhaust') {
    // Ends the process with "Allowed memory size of ... bytes exhausted".
    str_repeat('x', 64 * 1024 * 1024);
}
