<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Backend;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/** Web requests that end at the same moment add to the same counters. */
final class ConcurrentCountersTest extends FunctionalTestCase
{
    private const TABLE = StatisticsRepository::TABLE;

    protected array $coreExtensionsToLoad = ['backend', 'fluid'];

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard'];

    #[Test]
    public function processesThatAddToTheSameCountersLoseNoDecision(): void
    {
        $processes = [];
        for ($number = 0; $number < 8; ++$number) {
            $processes[] = $this->start('40', '3', '6');
        }
        foreach ($processes as $process) {
            self::assertSame(120, $this->outcome($process)['stored']);
        }
        self::assertSame(
            [6, 8 * 120],
            array_map(intval(...), (array) $this->connection()->executeQuery('SELECT COUNT(*), SUM(hits) FROM ' . self::TABLE)->fetchNumeric()),
        );
    }

    /**
     * PostgreSQL locks the rows of an UPDATE in the order in which it finds them, and an UPDATE
     * changes that order. Two processes could then wait for each other. The server notices that
     * only after a second and ends one of them.
     */
    #[Test]
    public function aProcessThatWaitsForACounterHoldsNoneThatComesLater(): void
    {
        $connection = $this->connection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('MariaDB, MySQL and SQLite find the rows by their key.');
        }
        $entries = [];
        foreach (['1.example', '2.example'] as $host) {
            $entry                  = Entries::entry(['host' => $host]);
            $entries[$entry->key()] = $entry;
        }
        ksort($entries, SORT_STRING);
        [$first, $second] = array_keys($entries);
        $repository       = new StatisticsRepository(fn (): ConnectionPool => $this->getConnectionPool());
        $repository->add(array_values($entries), 1000);
        // The UPDATE moves the first counter behind the second one. Once the server has statistics
        // about the table it reads a table this small from its start to its end.
        $repository->add([$entries[$first]], 1000);
        $connection->executeStatement('ANALYZE ' . self::TABLE);
        self::assertSame([$second, $first], $connection->executeQuery('SELECT key_hash FROM ' . self::TABLE)->fetchFirstColumn());

        $lock = 'SELECT hits FROM ' . self::TABLE . ' WHERE key_hash = ? FOR UPDATE';
        $connection->beginTransaction();
        $connection->executeQuery($lock, [$first])->fetchOne();
        $process = $this->start('1', '2', '2');
        $this->waitUntilAProcessWaitsFor($connection);
        // This statement fails if the waiting process holds the second counter.
        self::assertSame(1, (int) $connection->executeQuery($lock . ' NOWAIT', [$second])->fetchOne());
        $connection->commit();
        self::assertSame(['stored' => 2, 'deadlocks' => 0], $this->outcome($process));
    }

    private function waitUntilAProcessWaitsFor(Connection $connection): void
    {
        $until = microtime(true) + 20;
        do {
            usleep(20_000);
            $waiting = (int) $connection->executeQuery('SELECT COUNT(*) FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))')->fetchOne();
        } while ($waiting === 0 && microtime(true) < $until);
        self::assertSame(1, $waiting);
    }

    /** @return array{resource,resource} the process and its output */
    private function start(string ...$arguments): array
    {
        // Controlled argv uses PHP_BINARY, a repository fixture and fixed arguments of the tests above.
        // nosemgrep: php.lang.security.exec-use.exec-use
        $process = proc_open([PHP_BINARY, __DIR__ . '/Fixtures/add-counters.php', ...$arguments], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($GLOBALS['TYPO3_CONF_VARS']['DB']['Connections']['Default'], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);

        return [$process, $pipes[1]];
    }

    /**
     * @param array{resource,resource} $process
     *
     * @return array{stored:int,deadlocks:int}
     */
    private function outcome(array $process): array
    {
        $output = (string) stream_get_contents($process[1]);
        fclose($process[1]);
        self::assertSame(0, proc_close($process[0]), $output);
        $result = json_decode($output, true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        return $result;
    }

    private function connection(): Connection
    {
        return $this->getConnectionPool()->getConnectionForTable(self::TABLE);
    }
}
