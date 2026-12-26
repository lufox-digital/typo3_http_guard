<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Backend;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/** Web requests that end at the same moment add to the same counters, and a command may remove them. */
final class ConcurrentCountersTest extends FunctionalTestCase
{
    private const TABLE = StatisticsRepository::TABLE;

    protected array $coreExtensionsToLoad = ['backend', 'fluid'];

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard'];

    #[Test]
    public function processesThatAddToTheSameCountersLoseNoDecision(): void
    {
        $connection = $this->connection();
        $this->repository()->add(array_map(static fn (int $host): StatisticsEntry => Entries::entry(['host' => $host . '.example']), range(1, 6)), 1000);
        $postgreSql = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        if ($postgreSql) {
            $connection->executeStatement('ANALYZE ' . self::TABLE);
        }
        $processes = [];
        for ($number = 0; $number < 8; ++$number) {
            $processes[] = $this->start('40', '3', '6');
        }
        foreach ($processes as $process) {
            $outcome = $this->outcome($process);
            self::assertSame(120, $outcome['stored']);
            // The other servers may still end a statement now and then, and the process repeats it.
            self::assertSame(0, $postgreSql ? $outcome['deadlocks'] : 0);
        }
        self::assertSame(
            [6, 6 + 8 * 120],
            array_map(intval(...), (array) $this->connection()->executeQuery('SELECT COUNT(*), SUM(hits) FROM ' . self::TABLE)->fetchNumeric()),
        );
    }

    /** @return iterable<string,array{list<string>,int}> the arguments of the process and the counters it adds to */
    public static function changesOfSeveralCounters(): iterable
    {
        yield 'a request that adds to both' => [['1', '2', '2'], 2];
        yield 'the command that removes all' => [['0', '0', '0'], 0];
    }

    /**
     * PostgreSQL locks the rows of an UPDATE or DELETE in the order in which it finds them, and
     * an UPDATE changes that order. Two processes could then wait for each other. The server
     * notices that only after a second and ends one of them.
     *
     * @param list<string> $arguments
     */
    #[DataProvider('changesOfSeveralCounters')]
    #[Test]
    public function aProcessThatWaitsForACounterHoldsNoneThatComesLater(array $arguments, int $stored): void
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
        $repository       = $this->repository();
        $repository->add(array_values($entries), 1000);
        // The UPDATE moves the first counter behind the second one. Once the server has statistics
        // about the table it reads a table this small from its start to its end.
        $repository->add([$entries[$first]], 1000);
        $connection->executeStatement('ANALYZE ' . self::TABLE);
        self::assertSame([$second, $first], $connection->executeQuery('SELECT key_hash FROM ' . self::TABLE)->fetchFirstColumn());

        $lock = 'SELECT hits FROM ' . self::TABLE . ' WHERE key_hash = ? FOR UPDATE';
        $connection->beginTransaction();
        try {
            $connection->executeQuery($lock, [$first])->fetchOne();
            $process = $this->start(...$arguments);
            $this->waitUntilAProcessWaitsFor($connection);
            // This statement fails if the waiting process holds the second counter.
            self::assertSame(1, (int) $connection->executeQuery($lock . ' NOWAIT', [$second])->fetchOne());
        } finally {
            $connection->rollBack();
        }
        self::assertSame(['stored' => $stored, 'deadlocks' => 0], $this->outcome($process));
        self::assertSame($stored, (int) $connection->executeQuery('SELECT COUNT(*) FROM ' . self::TABLE)->fetchOne());
    }

    /** Doctrine does not notice such a transaction. A counter in it that fails would make it unusable. */
    #[Test]
    public function aTransactionThatTheCallingCodeBeganWithPlainSqlIsNoticed(): void
    {
        $connection = $this->connection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('The driver mysqli does not tell, and SQLite does so only from PHP 8.4 on.');
        }
        $connection->executeStatement('BEGIN');
        try {
            self::assertFalse($connection->isTransactionActive());
            self::assertTrue($this->repository()->inTransaction());
        } finally {
            $connection->executeStatement('ROLLBACK');
        }
        self::assertFalse($this->repository()->inTransaction());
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

    private function repository(): StatisticsRepository
    {
        return new StatisticsRepository(fn (): ConnectionPool => $this->getConnectionPool());
    }

    private function connection(): Connection
    {
        return $this->getConnectionPool()->getConnectionForTable(self::TABLE);
    }
}
