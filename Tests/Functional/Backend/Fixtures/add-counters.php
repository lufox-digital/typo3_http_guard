<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Statistics\StoreTally;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use Netresearch\NrHttpGuard\Tests\Fixtures\RecordingConnection;
use Netresearch\NrHttpGuard\Tests\Fixtures\StatisticsDatabase;
use TYPO3\CMS\Core\Database\ConnectionPool;

/*
 * One of the processes of ConcurrentCountersTest, each of which stands for web requests. Arguments:
 * the number of requests, the counters of each request, and all counters to choose from. Without a
 * request the process stands for the command that removes every counter. Input: the settings of the
 * database as JSON.
 */
require dirname(__DIR__, 3) . '/bootstrap.php';

[, $requests, $size, $all] = $argv;
$settings                  = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
assert(is_array($settings));
// TYPO3 defines it when it starts, and needs it to prepare a connection to MariaDB or MySQL.
define('LF', "\n");
$database   = StatisticsDatabase::at($settings);
$connection = $database->getConnectionForTable(StatisticsRepository::TABLE);
assert($connection instanceof RecordingConnection);
$repository = new StatisticsRepository(static fn (): ConnectionPool => $database);
$tally      = new StoreTally();
if ((int) $requests === 0) {
    $repository->removeAll();
}
for ($request = 0; $request < (int) $requests; ++$request) {
    $hosts = range(1, (int) $all);
    shuffle($hosts);
    $repository->add(array_map(static fn (int $host): StatisticsEntry => Entries::entry(['host' => $host . '.example']), array_slice($hosts, 0, (int) $size)), 1000, $tally);
}
echo json_encode(['stored' => $tally->stored, 'deadlocks' => $connection->deadlocked], JSON_THROW_ON_ERROR);
