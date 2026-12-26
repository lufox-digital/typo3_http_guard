<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use Doctrine\DBAL\Driver\PDO\Exception as PDOException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Statistics\StoreTally;
use Netresearch\NrHttpGuard\Tests\Fixtures\AddressClasses;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use Netresearch\NrHttpGuard\Tests\Fixtures\RecordingConnection;
use Netresearch\NrHttpGuard\Tests\Fixtures\StatisticsDatabase;
use PDO;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

final class StatisticsRepositoryTest extends TestCase
{
    private StatisticsDatabase $database;
    private StatisticsRepository $repository;

    protected function setUp(): void
    {
        $this->database   = StatisticsDatabase::create();
        $this->repository = new StatisticsRepository(fn (): ConnectionPool => $this->database);
    }

    protected function tearDown(): void
    {
        $this->database->close();
    }

    public function testTheShippedTableDefinitionCreatesTheTableTheRepositoryUses(): void
    {
        // The fixture created the table from ext_tables.sql through the Core schema parser.
        $columns = $this->database
            ->getConnectionForTable(StatisticsRepository::TABLE)
            ->executeQuery('PRAGMA table_info(' . StatisticsRepository::TABLE . ')')
            ->fetchAllAssociative();
        self::assertSame(StatisticsDatabase::COLUMNS, array_column($columns, 'name'));
        $primary = array_filter($columns, static fn (array $column): bool => (int) $column['pk'] > 0);
        usort($primary, static fn (array $left, array $right): int => (int) $left['pk'] <=> (int) $right['pk']);
        self::assertSame(['bucket', 'key_hash'], array_column($primary, 'name'));
        foreach ($columns as $column) {
            self::assertSame(1, (int) $column['notnull'], (string) $column['name']);
        }
        self::assertSame(1, substr_count((string) file_get_contents(dirname(__DIR__, 3) . '/ext_tables.sql'), 'CREATE TABLE'));
    }

    /**
     * The fixture database ignores the width of a column. Others refuse a longer value, and a
     * process then loses its counters.
     */
    public function testEveryCodeTheGuardReportsFitsItsColumn(): void
    {
        self::assertSame(10, preg_match_all('/^\s(\w+) varchar\(([0-9]+)\)/m', (string) file_get_contents(dirname(__DIR__, 3) . '/ext_tables.sql'), $columns));
        $widths = array_combine($columns[1], array_map(intval(...), $columns[2]));
        foreach ([
            'host_mode'     => [StatisticsEntry::HOST_PLAIN, StatisticsEntry::HOST_HMAC, StatisticsEntry::HOST_NONE, StatisticsEntry::HOST_FOLDED],
            'scheme'        => ['http', 'https'],
            'guard_mode'    => ['disabled', 'observe', 'enforce'],
            'decision'      => ['allow', 'deny', 'would_deny', 'unverifiable'],
            'reason_code'   => PolicyException::REASONS,
            'address_class' => AddressClasses::all(),
            'key_hash'      => [$this->entry()->key()],
        ] as $column => $codes) {
            foreach ($codes as $code) {
                self::assertLessThanOrEqual($widths[$column], strlen($code), $column . ': ' . $code);
            }
        }
    }

    public function testAddCreatesACounterAndLaterAddsToIt(): void
    {
        self::assertSame(0, $this->repository->add([$this->entry(['hits' => 2, 'firstSeen' => 3700, 'lastSeen' => 3800])], 1000));
        self::assertSame(0, $this->repository->add([$this->entry(['hits' => 5, 'firstSeen' => 3650, 'lastSeen' => 3750])], 1000));
        self::assertSame(0, $this->repository->add([$this->entry(['hits' => 1, 'firstSeen' => 3900, 'lastSeen' => 3950])], 1000));
        $rows = $this->database->rows();
        self::assertCount(1, $rows);
        self::assertEquals(
            [
                'bucket'        => 3600,
                'key_hash'      => $this->entry()->key(),
                'caller'        => 'news',
                'host'          => 'a.example',
                'host_mode'     => 'plain',
                'scheme'        => 'https',
                'port'          => 443,
                'guard_mode'    => 'enforce',
                'decision'      => 'allow',
                'reason_code'   => '',
                'profile_id'    => '',
                'address_class' => 'ordinary_global_unicast',
                'hits'          => 8,
                'first_seen'    => 3650,
                'last_seen'     => 3950,
            ],
            $rows[0],
        );
    }

    public function testTheSameCounterInAnotherHourIsAnotherRow(): void
    {
        $this->repository->add([$this->entry(), $this->entry(['bucket' => 7200]), $this->entry(['bucket' => 7200, 'hits' => 3])], 1000);
        self::assertSame([[3600, 1], [7200, 4]], array_map(static fn (array $row): array => [(int) $row['bucket'], (int) $row['hits']], $this->database->rows()));
    }

    public function testAFullHourFoldsNewDestinationsButStillCountsKnownOnes(): void
    {
        $dropped = $this->repository->add(
            [
                $this->entry(['host' => 'a.example']),
                $this->entry(['host' => 'b.example']),
                $this->entry(['host' => 'c.example', 'port' => 8443, 'hits' => 2]),
                $this->entry(['host' => 'd.example', 'hits' => 3]),
                $this->entry(['host' => 'a.example', 'hits' => 4]),
                // Another hour has its own limit.
                $this->entry(['bucket' => 7200, 'host' => 'c.example']),
            ],
            2,
        );
        self::assertSame(0, $dropped);
        $rows = array_map(
            static fn (array $row): array => [(int) $row['bucket'], $row['host'], $row['host_mode'], (int) $row['port'], (int) $row['hits']],
            $this->database->rows(),
        );
        self::assertSame(
            [
                [3600, '', 'folded', 0, 5],
                [3600, 'a.example', 'plain', 443, 5],
                [3600, 'b.example', 'plain', 443, 1],
                [7200, 'c.example', 'plain', 443, 1],
            ],
            $rows,
        );
    }

    public function testBeyondTwiceTheLimitNewCountersAreDroppedAndReported(): void
    {
        $dropped = $this->repository->add(
            [
                $this->entry(['caller' => 'one', 'host' => 'a.example']),
                $this->entry(['caller' => 'two', 'host' => 'b.example']),
                $this->entry(['caller' => 'three', 'host' => 'c.example', 'hits' => 7]),
                $this->entry(['caller' => 'four', 'host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'port' => 0, 'hits' => 2]),
                $this->entry(['caller' => 'two', 'host' => 'z.example', 'hits' => 5]),
            ],
            1,
        );
        self::assertSame(9, $dropped);
        self::assertSame(
            [['one', 'a.example', 'plain', 1], ['two', '', 'folded', 6]],
            array_map(static fn (array $row): array => [$row['caller'], $row['host'], $row['host_mode'], (int) $row['hits']], $this->database->rows()),
        );
    }

    public function testCountersWithoutADestinationAreKeptAsTheyAreInAFullHour(): void
    {
        $none    = ['host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'port' => 0, 'scheme' => '', 'decision' => 'deny', 'reasonCode' => 'option_forbidden'];
        $dropped = $this->repository->add(
            [
                $this->entry(['decision' => 'deny', 'reasonCode' => 'address_forbidden']),
                $this->entry($none),
                $this->entry(['caller' => 'other', 'hits' => 4] + $none),
            ],
            1,
        );
        self::assertSame(4, $dropped, 'the second destination-less counter exceeds twice the limit and is dropped');
        self::assertSame(
            [['news', 'none'], ['news', 'plain']],
            array_map(static fn (array $row): array => [$row['caller'], $row['host_mode']], $this->database->rows()),
        );
    }

    public function testDecisionsThatFailedThePolicyHaveTheirOwnShareOfAnHour(): void
    {
        $failed  = ['decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'private_ipv4'];
        $dropped = $this->repository->add(
            [
                $this->entry(['host' => 'a.example']),
                $this->entry(['host' => 'b.example']),
                // The hour is full for allowed decisions: this one loses its destination.
                $this->entry(['host' => 'c.example', 'hits' => 3]),
                // Decisions that failed the policy are counted on their own and keep theirs.
                $this->entry(['host' => '10.0.0.5', 'port' => 8080, 'hits' => 2] + $failed),
                $this->entry(['host' => 'observed.example', 'decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'endpoint_mismatch']),
                $this->entry(['host' => 'third.example', 'decision' => 'unverifiable', 'reasonCode' => 'resolution_unverified', 'hits' => 5]),
                $this->entry(['host' => 'fourth.example', 'hits' => 6] + $failed),
                // Their hard stop is their own as well: a fifth counter of this kind is left out.
                $this->entry(['caller' => 'other', 'host' => 'fifth.example', 'hits' => 7] + $failed),
                // The allowed share is not used up by them.
                $this->entry(['caller' => 'other', 'host' => 'd.example', 'hits' => 8]),
            ],
            2,
        );
        self::assertSame(7, $dropped);
        self::assertSame(
            [
                ['news', '', 'folded', 0, 'allow', 3],
                ['news', '', 'folded', 0, 'deny', 6],
                ['news', '', 'folded', 0, 'unverifiable', 5],
                ['news', '10.0.0.5', 'plain', 8080, 'deny', 2],
                ['news', 'a.example', 'plain', 443, 'allow', 1],
                ['news', 'b.example', 'plain', 443, 'allow', 1],
                ['news', 'observed.example', 'plain', 443, 'would_deny', 1],
                ['other', '', 'folded', 0, 'allow', 8],
            ],
            array_map(
                static fn (array $row): array => [$row['caller'], $row['host'], $row['host_mode'], (int) $row['port'], $row['decision'], (int) $row['hits']],
                $this->database->rows(),
            ),
        );
    }

    public function testAllowedDecisionsWrittenEarlierLeaveTheShareOfAllOtherDecisionsUntouched(): void
    {
        // An earlier request filled the allowed share of the hour up to its hard stop.
        $this->repository->add([$this->entry(), $this->entry(['host' => 'b.example']), $this->entry(['host' => 'c.example']), $this->entry(['caller' => 'other', 'host' => 'd.example'])], 2);
        $dropped = $this->repository->add(
            [
                $this->entry(['host' => '10.0.0.5', 'port' => 8080, 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'private_ipv4']),
                $this->entry(['host' => 'observed.example', 'decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'endpoint_mismatch']),
                // The share of these decisions is full now: the third one loses its destination.
                $this->entry(['host' => 'third.example', 'decision' => 'unverifiable', 'reasonCode' => 'resolution_unverified', 'hits' => 5]),
            ],
            2,
        );
        self::assertSame(0, $dropped);
        self::assertSame(
            [['', 'folded', 0, 'unverifiable', 5], ['10.0.0.5', 'plain', 8080, 'deny', 1], ['observed.example', 'plain', 443, 'would_deny', 1]],
            array_map(
                static fn (array $row): array => [$row['host'], $row['host_mode'], (int) $row['port'], $row['decision'], (int) $row['hits']],
                array_values(array_filter($this->database->rows(), static fn (array $row): bool => $row['decision'] !== 'allow')),
            ),
        );
    }

    public function testDecisionsThatFailedThePolicyWrittenEarlierLeaveTheAllowedShareUntouched(): void
    {
        $failed = ['decision' => 'deny', 'reasonCode' => 'address_forbidden'];
        $this->repository->add(
            [$this->entry(['host' => 'x.example'] + $failed), $this->entry(['host' => 'y.example'] + $failed), $this->entry(['host' => 'z.example'] + $failed), $this->entry(['caller' => 'other', 'host' => 'w.example'] + $failed)],
            2,
        );
        $dropped = $this->repository->add([$this->entry(), $this->entry(['host' => 'b.example', 'port' => 8443]), $this->entry(['host' => 'c.example', 'hits' => 3])], 2);
        self::assertSame(0, $dropped);
        self::assertSame(
            [['', 'folded', 0, 3], ['a.example', 'plain', 443, 1], ['b.example', 'plain', 8443, 1]],
            array_map(
                static fn (array $row): array => [$row['host'], $row['host_mode'], (int) $row['port'], (int) $row['hits']],
                array_values(array_filter($this->database->rows(), static fn (array $row): bool => $row['decision'] === 'allow')),
            ),
        );
    }

    public function testTheDestinationsOfEveryDecisionThatFailedThePolicyAddUpInTheirShare(): void
    {
        // An earlier request stored a denial and an observed decision, each with its destination.
        $this->repository->add(
            [
                $this->entry(['host' => 'denied.example', 'decision' => 'deny', 'reasonCode' => 'address_forbidden']),
                $this->entry(['host' => 'observed.example', 'decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'endpoint_mismatch']),
            ],
            2,
        );
        // Together they fill the room for destinations of their share: a later one loses its destination.
        $dropped = $this->repository->add([$this->entry(['host' => 'late.example', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'hits' => 4])], 2);
        self::assertSame(0, $dropped);
        self::assertSame(
            [['', 'folded', 0, 'deny', 4], ['denied.example', 'plain', 443, 'deny', 1], ['observed.example', 'plain', 443, 'would_deny', 1]],
            array_map(
                static fn (array $row): array => [$row['host'], $row['host_mode'], (int) $row['port'], $row['decision'], (int) $row['hits']],
                $this->database->getConnectionForTable(StatisticsRepository::TABLE)->executeQuery('SELECT * FROM ' . StatisticsRepository::TABLE . ' ORDER BY host')->fetchAllAssociative(),
            ),
        );
    }

    public function testCountersWithoutADestinationDoNotUseTheRoomOfCountersWithOne(): void
    {
        $none = ['host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'port' => 0, 'scheme' => '', 'decision' => 'deny', 'reasonCode' => 'option_forbidden'];
        // Two denials without a target, for example of addresses that could not be read.
        $this->repository->add([$this->entry(['caller' => 'one'] + $none), $this->entry(['caller' => 'two'] + $none)], 2);
        $failed  = ['decision' => 'deny', 'reasonCode' => 'address_forbidden'];
        $dropped = $this->repository->add(
            [
                $this->entry(['host' => 'b.example'] + $failed),
                $this->entry(['host' => 'c.example', 'port' => 8443] + $failed),
                // Two counters with a destination fill that room. Folded, this one would need a fifth row: twice the limit is the hard stop.
                $this->entry(['host' => 'd.example', 'hits' => 3] + $failed),
            ],
            2,
        );
        self::assertSame(3, $dropped);
        self::assertSame(
            [['one', '', 'none', 0], ['two', '', 'none', 0], ['news', 'b.example', 'plain', 443], ['news', 'c.example', 'plain', 8443]],
            array_map(
                static fn (array $row): array => [$row['caller'], $row['host'], $row['host_mode'], (int) $row['port']],
                $this->database->getConnectionForTable(StatisticsRepository::TABLE)->executeQuery('SELECT * FROM ' . StatisticsRepository::TABLE . ' ORDER BY host, caller')->fetchAllAssociative(),
            ),
        );
    }

    public function testEndpointIdsThatDifferOnlyInCaseStayApartWhereTheDatabaseIgnoresCase(): void
    {
        // MySQL and MariaDB compare the text columns of a TYPO3 table without regard to case.
        $this->database->close();
        $this->database   = StatisticsDatabase::create(caseInsensitive: true);
        $this->repository = new StatisticsRepository(fn (): ConnectionPool => $this->database);
        $this->repository->add([$this->entry(['profileId' => 'ERP', 'hits' => 9]), $this->entry(['profileId' => 'erp', 'hits' => 5]), $this->entry(['bucket' => 7200, 'profileId' => 'erp', 'hits' => 2])], 1000);
        $merged = array_map(static fn (StatisticsEntry $entry): array => [$entry->profileId, $entry->hits], $this->repository->collapsed(0, 10)['entries']);
        self::assertSame([['ERP', 9], ['erp', 7]], $merged);
    }

    public function testATallyReceivesWhatWasStoredAndWhatWasLeftOut(): void
    {
        $tally   = new StoreTally();
        $dropped = $this->repository->add(
            [
                $this->entry(['hits' => 4]),
                // Folded: the hour is full.
                $this->entry(['host' => 'b.example', 'hits' => 2]),
                // Left out: twice the limit.
                $this->entry(['caller' => 'other', 'host' => 'c.example', 'hits' => 7]),
                // A counter that exists.
                $this->entry(['hits' => 3]),
            ],
            1,
            $tally,
        );
        self::assertSame([7, 9, 7], [$dropped, $tally->stored, $tally->dropped]);
    }

    public function testTheTallyStillTellsWhatWasStoredWhenTheCallFails(): void
    {
        $tally                          = new StoreTally();
        $gone                           = false;
        $this->database->onQueryBuilder = function () use (&$gone): void {
            // The table disappears as soon as the counter of the first hour has been stored.
            if (!$gone && $this->database->rows() !== []) {
                $gone = true;
                $this->database->dropTable();
            }
        };
        try {
            $this->repository->add([$this->entry(['hits' => 2]), $this->entry(['bucket' => 7200, 'hits' => 5])], 1000, $tally);
            self::fail('The missing table must not be hidden by the repository');
        } catch (TableNotFoundException) {
            self::assertSame([2, 0], [$tally->stored, $tally->dropped]);
        }
    }

    public function testACounterCreatedConcurrentlyIsIncrementedInsteadOfFailing(): void
    {
        $entry                          = $this->entry(['hits' => 2]);
        $this->database->onQueryBuilder = function (int $number) use ($entry): void {
            // After the lookup found nothing, another process inserts the same counter.
            if ($number === 3) {
                $this->database->getConnectionForTable(StatisticsRepository::TABLE)->executeStatement(
                    'INSERT INTO ' . StatisticsRepository::TABLE . ' (bucket, key_hash, caller, hits, first_seen, last_seen) VALUES (?, ?, ?, ?, ?, ?)',
                    [$entry->bucket, $entry->key(), 'news', 40, 3601, 3602],
                );
            }
        };
        self::assertSame(0, $this->repository->add([$entry], 1000));
        $rows = $this->database->rows();
        self::assertCount(1, $rows);
        self::assertSame([42, 3601, 3620], [(int) $rows[0]['hits'], (int) $rows[0]['first_seen'], (int) $rows[0]['last_seen']]);
    }

    public function testEveryValueOfSeveralNewCountersIsBoundWithItsType(): void
    {
        $connection        = $this->connection();
        $connection->bound = [];
        $this->repository->add([Entries::entry(['host' => 'a.example']), Entries::entry(['host' => 'b.example'])], 1000);
        self::assertCount(1, $connection->bound);
        [$values, $types] = $connection->bound[0];
        self::assertCount(30, $values);
        self::assertSame(
            array_map(static fn (mixed $value): ParameterType => is_int($value) ? Connection::PARAM_INT : Connection::PARAM_STR, $values),
            $types,
        );
    }

    public function testAStatementThatADeadlockEndedRunsOnceMore(): void
    {
        $connection = $this->connection();
        $entries    = [Entries::entry(['host' => 'a.example', 'hits' => 2]), Entries::entry(['host' => 'b.example', 'hits' => 3])];
        // The first call creates the counters, the second one adds to them.
        foreach ([5, 10] as $expected) {
            $connection->deadlocks = 1;
            self::assertSame(0, $this->repository->add($entries, 1000));
            self::assertSame($expected, (int) $connection->executeQuery('SELECT SUM(hits) FROM ' . StatisticsRepository::TABLE)->fetchOne());
        }
        // The statements that remove counters: expired hours, hours ahead of the clock, everything.
        $removals = [
            fn (): int => $this->repository->prune(3600),
            fn (): int => $this->repository->pruneAhead(-StatisticsRepository::AHEAD_SECONDS - 3600),
            $this->repository->removeAll(...),
        ];
        foreach ($removals as $removal) {
            $connection->deadlocks = 1;
            self::assertSame(2, $removal());
            $this->repository->add($entries, 1000);
        }
        foreach ([fn (): int => $this->repository->add($entries, 1000), ...$removals] as $statement) {
            $connection->deadlocks = 2;
            try {
                $statement();
                self::fail('The second deadlock must not be hidden by the repository');
            } catch (DeadlockException) {
                self::assertSame([2, 3], array_map(static fn (array $row): int => (int) $row['hits'], $this->database->rows()));
            }
        }
    }

    /**
     * PostgreSQL locks the rows of an UPDATE in the order in which it finds them. Two processes
     * that add to the same counters could then each hold a row that the other one needs.
     */
    public function testOnPostgreSqlTheCountersAreLockedInTheOrderOfTheirKeys(): void
    {
        $connection = $this->connection();
        $entries    = [Entries::entry(['host' => 'a.example', 'hits' => 2]), Entries::entry(['host' => 'b.example', 'hits' => 3])];
        $this->repository->add($entries, 1000);
        // Another hour has the same counters.
        $this->repository->add([Entries::entry(['bucket' => 3600, 'host' => 'a.example', 'hits' => 7])], 1000);
        self::assertSame(['SELECT', 'UPDATE'], $this->sent(fn (): int => $this->repository->add($entries, 1000)));

        $connection->claimed = new PostgreSQLPlatform();
        // One statement, because a transaction could get into the way of one of the calling code.
        self::assertSame(['SELECT', 'WITH'], $this->sent(fn (): int => $this->repository->add($entries, 1000)));
        $this->assertLocksByKey('("bucket" = ?) AND ("key_hash" IN (?))', 'UPDATE');
        self::assertSame([[0, 6], [0, 9], [3600, 7]], array_map(static fn (array $row): array => [(int) $row['bucket'], (int) $row['hits']], $this->database->rows()));
    }

    /** While they add to counters, the command removes all of them, or a process the expired ones. */
    public function testOnPostgreSqlARemovalLocksTheCountersInTheSameOrder(): void
    {
        $connection          = $this->connection();
        $connection->claimed = new PostgreSQLPlatform();
        foreach ([0, 3600, 7200] as $hour) {
            $this->repository->add([Entries::entry(['bucket' => $hour, 'host' => 'a.example']), Entries::entry(['bucket' => $hour, 'host' => 'b.example'])], 1000);
        }
        self::assertSame(['WITH'], $this->sent(fn (): int => $this->repository->prune(3600)));
        $this->assertLocksByKey('"bucket" < ?', 'DELETE FROM');
        self::assertSame(['WITH'], $this->sent(fn (): int => $this->repository->pruneAhead(3600 - StatisticsRepository::AHEAD_SECONDS)));
        $this->assertLocksByKey('"bucket" > ?', 'DELETE FROM');
        self::assertSame([3600, 3600], array_map(static fn (array $row): int => (int) $row['bucket'], $this->database->rows()));
        self::assertSame(['WITH'], $this->sent(fn (): int => $this->repository->removeAll()));
        $this->assertLocksByKey(null, 'DELETE FROM');
        self::assertSame([], $this->database->rows());
    }

    public function testOnPostgreSqlASingleCounterNeedsNoLockOfItsOwn(): void
    {
        $this->repository->add([$this->entry(['hits' => 2])], 1000);
        $this->connection()->claimed = new PostgreSQLPlatform();
        self::assertSame(['UPDATE'], $this->sent(fn (): int => $this->repository->add([$this->entry(['hits' => 3])], 1000)));
        self::assertSame([5], array_map(static fn (array $row): int => (int) $row['hits'], $this->database->rows()));
    }

    public function testAnOpenTransactionOfTheCallingCodeIsReported(): void
    {
        $connection = $this->database->getConnectionForTable(StatisticsRepository::TABLE);
        self::assertFalse($this->repository->inTransaction());
        $connection->beginTransaction();
        self::assertTrue($this->repository->inTransaction());
        $connection->commit();
        self::assertFalse($this->repository->inTransaction());

        // Doctrine does not know of this one.
        $native = $connection->getNativeConnection();
        self::assertInstanceOf(PDO::class, $native);
        $native->beginTransaction();
        self::assertFalse($connection->isTransactionActive());
        self::assertTrue($this->repository->inTransaction());
        $native->commit();
        self::assertFalse($this->repository->inTransaction());
    }

    public function testAskingForATransactionOpensNoConnection(): void
    {
        $connection = $this->connection();
        $connection->close();
        self::assertFalse($this->repository->inTransaction());
        self::assertFalse($connection->isConnected());
    }

    public function testWithoutAConnectionThereIsNoTransactionToRespect(): void
    {
        $this->database->unavailable = true;
        self::assertFalse($this->repository->inTransaction());
    }

    public function testValuesAreBoundAndNeverInterpretedAsSql(): void
    {
        $hostile = "x'; DROP TABLE " . StatisticsRepository::TABLE . '; --';
        $entry   = $this->entry(['caller' => $hostile, 'host' => '" OR 1=1 --', 'reasonCode' => "\\'", 'profileId' => '%_', 'addressClass' => '`']);
        $this->repository->add([$entry, $entry], 1000);
        $rows = $this->database->rows();
        self::assertCount(1, $rows);
        self::assertSame([$hostile, '" OR 1=1 --', "\\'", '%_', '`', 2], [$rows[0]['caller'], $rows[0]['host'], $rows[0]['reason_code'], $rows[0]['profile_id'], $rows[0]['address_class'], (int) $rows[0]['hits']]);
        $collapsed = $this->repository->collapsed(0, 10)['entries'];
        self::assertSame($hostile, $collapsed[0]->caller);
        self::assertSame($entry->key(), $collapsed[0]->key());
    }

    public function testEveryWritingStatementConsistsOfQuotedNamesAndPlaceholdersOnly(): void
    {
        $connection = $this->database->getConnectionForTable(StatisticsRepository::TABLE);
        $hostile    = "x'; DROP TABLE " . StatisticsRepository::TABLE . '; --';
        $entries    = [$this->entry(['caller' => $hostile, 'host' => '" OR 1=1 --']), $this->entry(['host' => 'b.example', 'hits' => 7])];
        $before     = count($this->database->statements());
        $this->repository->add($entries, 1000);
        $this->repository->add($entries, 1000);
        $written = array_values(array_filter(array_slice($this->database->statements(), $before), static fn (string $sql): bool => !str_starts_with($sql, 'SELECT')));
        self::assertCount(2, $written);
        // The INSERT is written by hand: the quoted table, the quoted columns in the order of the table, and one row of placeholders for each counter.
        $row = '(' . implode(', ', array_fill(0, count(StatisticsDatabase::COLUMNS), '?')) . ')';
        self::assertSame(
            'INSERT INTO ' . $connection->quoteIdentifier(StatisticsRepository::TABLE)
            . ' (' . implode(', ', array_map($connection->quoteIdentifier(...), StatisticsDatabase::COLUMNS)) . ') VALUES ' . $row . ', ' . $row,
            $written[0],
        );
        // Neither statement carries a value of a counter. The UPDATE numbers its placeholders; apart from
        // them and the zero of "ELSE 0" a statement holds no digit, so neither a number nor a key hash.
        foreach ($written as $sql) {
            self::assertStringNotContainsString("'", $sql);
            self::assertStringNotContainsString('DROP', $sql);
            self::assertStringNotContainsString('b.example', $sql);
            self::assertDoesNotMatchRegularExpression('/[1-9]/', (string) preg_replace('/:dcValue[0-9]+/', '?', $sql));
        }
        self::assertStringStartsWith('UPDATE ' . $connection->quoteIdentifier(StatisticsRepository::TABLE) . ' SET ', $written[1]);
        self::assertSame([['news', 14], [$hostile, 2]], array_map(static fn (array $row): array => [$row['caller'], (int) $row['hits']], $this->database->rows()));
    }

    public function testPruneRemovesOnlyHoursThatEndedBeforeTheGivenTime(): void
    {
        $this->repository->add([$this->entry(['bucket' => 3600]), $this->entry(['bucket' => 7200]), $this->entry(['bucket' => 10800])], 1000);
        self::assertSame(0, $this->repository->prune(3600));
        self::assertSame(0, $this->repository->prune(7199));
        self::assertSame(1, $this->repository->prune(7200));
        self::assertSame(1, $this->repository->prune(14399));
        self::assertSame([10800], array_map(static fn (array $row): int => (int) $row['bucket'], $this->database->rows()));
    }

    public function testHoursMoreThanADayAheadAreRemoved(): void
    {
        $day = StatisticsRepository::AHEAD_SECONDS;
        self::assertSame(86400, $day, 'the manual and the help of the command state one day');
        $this->repository->add(array_map(fn (int $bucket): StatisticsEntry => $this->entry(['bucket' => $bucket]), [3600, 7200, $day + 3600, $day + 7200, $day * 400]), 1000);
        self::assertSame(0, $this->repository->pruneAhead($day * 400));
        self::assertSame(1, $this->repository->pruneAhead(7200));
        self::assertSame(1, $this->repository->pruneAhead(7199), 'the hour of the given time decides, not the second');
        self::assertSame(0, $this->repository->pruneAhead(3600));
        self::assertSame([3600, 7200, $day + 3600], array_map(static fn (array $row): int => (int) $row['bucket'], $this->database->rows()));
    }

    public function testEveryFigureOfAPeriodCanEndWithAnHour(): void
    {
        $sent = ['guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'invalid_target'];
        $this->repository->add(
            [
                $this->entry(['bucket' => 3600, 'hostMode' => 'hmac', 'host' => str_repeat('a', 64), 'hits' => 5, 'lastSeen' => 3700]),
                $this->entry(['bucket' => 7200, 'hostMode' => 'hmac', 'host' => str_repeat('a', 64), 'hits' => 2, 'profileId' => 'payments', 'lastSeen' => 7300]),
                $this->entry($sent + ['bucket' => 10800, 'host' => 'later.example', 'profileId' => 'feeds', 'lastSeen' => 10900]),
            ],
            1000,
        );
        self::assertSame([3600 => ['allow' => 5], 7200 => ['allow' => 2]], $this->repository->decisionsByHour(0, 7200));
        self::assertSame([3600 => ['allow' => 5]], $this->repository->decisionsByHour(0, 7199));
        self::assertSame([5, 2], array_map(static fn (StatisticsEntry $entry): int => $entry->hits, $this->repository->collapsed(0, 10, 7200)['entries']));
        self::assertCount(3, $this->repository->collapsed(0, 10, 10800)['entries']);
        self::assertSame(
            ['lastDecision' => 7300, 'sentUntil' => 0, 'plainHosts' => false, 'profiles' => ['payments']],
            $this->repository->periodFacts(0, ['payments', 'feeds'], 7200),
        );
        self::assertSame([10900, 10900, true], array_values(array_slice($this->repository->periodFacts(0, [], 10800), 0, 3)));
    }

    public function testDecisionsByHourSumsPerBucketAndDecisionFromTheStart(): void
    {
        $this->repository->add(
            [
                $this->entry(['bucket' => 3600, 'hits' => 5]),
                $this->entry(['bucket' => 7200, 'hits' => 2]),
                $this->entry(['bucket' => 7200, 'host' => 'b.example', 'hits' => 3]),
                $this->entry(['bucket' => 7200, 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'hits' => 4]),
                $this->entry(['bucket' => 10800, 'decision' => 'would_deny', 'reasonCode' => 'invalid_target', 'guardMode' => 'observe']),
            ],
            1000,
        );
        self::assertSame(
            [7200 => ['allow' => 5, 'deny' => 4], 10800 => ['would_deny' => 1]],
            $this->repository->decisionsByHour(7200),
        );
        self::assertSame([], $this->repository->decisionsByHour(14400));
    }

    public function testCollapsedMergesHoursAndKeepsViolationsWhenTheResultIsTruncated(): void
    {
        $this->repository->add(
            [
                $this->entry(['bucket' => 3600, 'hits' => 100, 'firstSeen' => 3601, 'lastSeen' => 3602]),
                $this->entry(['bucket' => 7200, 'hits' => 50, 'firstSeen' => 7201, 'lastSeen' => 7202]),
                $this->entry(['bucket' => 7200, 'host' => 'b.example', 'hits' => 70]),
                $this->entry(['bucket' => 7200, 'host' => 'c.example', 'hits' => 60]),
                $this->entry(['bucket' => 7200, 'host' => '10.0.0.1', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'private_ipv4', 'hits' => 1, 'firstSeen' => 7300, 'lastSeen' => 7300]),
                $this->entry(['bucket' => 10800, 'host' => '10.0.0.1', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'private_ipv4', 'hits' => 2, 'firstSeen' => 10900, 'lastSeen' => 10950]),
            ],
            1000,
        );
        $all = $this->repository->collapsed(0, 10);
        self::assertFalse($all['truncated']);
        self::assertSame(
            [['10.0.0.1', 'deny', 3, 7300, 10950], ['a.example', 'allow', 150, 3601, 7202], ['b.example', 'allow', 70, 3610, 3620], ['c.example', 'allow', 60, 3610, 3620]],
            array_map(static fn (StatisticsEntry $entry): array => [$entry->host, $entry->decision, $entry->hits, $entry->firstSeen, $entry->lastSeen], $all['entries']),
        );
        self::assertSame(0, $all['entries'][0]->bucket);

        $recent = $this->repository->collapsed(7200, 10);
        self::assertSame([3, 70, 60, 50], array_map(static fn (StatisticsEntry $entry): int => $entry->hits, $recent['entries']));

        $limited = $this->repository->collapsed(0, 2);
        self::assertTrue($limited['truncated']);
        self::assertSame(['10.0.0.1', 'a.example'], array_map(static fn (StatisticsEntry $entry): string => $entry->host, $limited['entries']));

        self::assertFalse($this->repository->collapsed(0, 4)['truncated']);
        self::assertTrue($this->repository->collapsed(0, 3)['truncated']);
        self::assertSame(['entries' => [], 'truncated' => false], $this->repository->collapsed(20000, 10));
    }

    public function testCollapsedReadsSentFailuresBeforeBlockedOnesAndBreaksTiesByKey(): void
    {
        $deny = ['decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'private_ipv4'];
        $this->repository->add(
            [
                $this->entry(['host' => 'allowed.example', 'hits' => 90]),
                $this->entry(['host' => 'd1.example', 'hits' => 5] + $deny),
                $this->entry(['host' => 'd2.example', 'hits' => 2] + $deny),
                $this->entry(['host' => 'd3.example', 'hits' => 2] + $deny),
                $this->entry(['host' => 'observed.example', 'guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'metadata_hard_deny', 'hits' => 1]),
                $this->entry(['host' => 'unverified.example', 'decision' => 'unverifiable', 'reasonCode' => 'dns_unverifiable', 'hits' => 3]),
            ],
            1000,
        );
        $hosts = static fn (array $entries): array => array_map(static fn (StatisticsEntry $entry): string => $entry->host, $entries);
        $ties  = [
            $this->entry(['host' => 'd2.example', 'hits' => 2] + $deny)->key() => 'd2.example',
            $this->entry(['host' => 'd3.example', 'hits' => 2] + $deny)->key() => 'd3.example',
        ];
        ksort($ties, SORT_STRING);
        self::assertSame(
            ['unverified.example', 'observed.example', 'd1.example', ...array_values($ties), 'allowed.example'],
            $hosts($this->repository->collapsed(0, 10)['entries']),
        );
        // However many blocked failures there are, a failure whose request was sent is kept.
        $cut = $this->repository->collapsed(0, 2);
        self::assertTrue($cut['truncated']);
        self::assertSame(['unverified.example', 'observed.example'], $hosts($cut['entries']));
        self::assertSame(['unverified.example', 'observed.example', 'd1.example', array_values($ties)[0]], $hosts($this->repository->collapsed(0, 4)['entries']));
    }

    public function testPeriodFactsReadEveryCounterOfThePeriod(): void
    {
        $nothing = ['lastDecision' => 0, 'sentUntil' => 0, 'plainHosts' => false, 'profiles' => []];
        self::assertSame($nothing, $this->repository->periodFacts(0, ['payments']));
        $this->repository->add(
            [
                $this->entry(['bucket' => 3600, 'guardMode' => 'observe', 'lastSeen' => 3700, 'profileId' => 'old']),
                $this->entry(['bucket' => 7200, 'guardMode' => 'observe', 'lastSeen' => 7300, 'hostMode' => StatisticsEntry::HOST_HMAC, 'host' => str_repeat('a', 64), 'profileId' => 'payments']),
                $this->entry(['bucket' => 7200, 'guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'scheme_forbidden', 'lastSeen' => 7250, 'hostMode' => StatisticsEntry::HOST_HMAC, 'host' => str_repeat('b', 64)]),
                $this->entry(['bucket' => 7200, 'lastSeen' => 9000, 'hostMode' => StatisticsEntry::HOST_NONE, 'host' => '', 'profileId' => 'feeds']),
                $this->entry(['bucket' => 10800, 'lastSeen' => 10900, 'hostMode' => StatisticsEntry::HOST_FOLDED, 'host' => '', 'profileId' => 'unknown']),
            ],
            1000,
        );
        self::assertSame(
            // An allowed decision in observe mode is no request that was sent although it failed.
            ['lastDecision' => 10900, 'sentUntil' => 7250, 'plainHosts' => true, 'profiles' => ['feeds', 'old', 'payments']],
            self::sortedProfiles($this->repository->periodFacts(0, ['payments', 'feeds', 'old', 'missing'])),
        );
        // From the second hour on the host in clear text and the profile "old" are outside the period.
        self::assertSame(
            ['lastDecision' => 10900, 'sentUntil' => 7250, 'plainHosts' => false, 'profiles' => ['feeds', 'payments']],
            self::sortedProfiles($this->repository->periodFacts(7200, ['payments', 'feeds', 'old'])),
        );
        self::assertSame(['lastDecision' => 10900, 'sentUntil' => 0, 'plainHosts' => false, 'profiles' => []], $this->repository->periodFacts(10800, ['payments']));
        // Only the profiles asked for are looked up; without any, no lookup is made.
        self::assertSame(['payments'], $this->repository->periodFacts(0, ['payments'])['profiles']);
        self::assertSame([], $this->repository->periodFacts(0, [])['profiles']);
        self::assertSame($nothing, $this->repository->periodFacts(14400, ['payments']));
        // What could not be checked was sent as well, a blocked request was not.
        $this->repository->add(
            [
                $this->entry(['bucket' => 18000, 'decision' => 'unverifiable', 'reasonCode' => 'resolution_unverified', 'lastSeen' => 18100]),
                $this->entry(['bucket' => 18000, 'decision' => 'deny', 'reasonCode' => 'scheme_forbidden', 'lastSeen' => 18200]),
            ],
            1000,
        );
        self::assertSame([18200, 18100], array_values(array_slice($this->repository->periodFacts(18000, []), 0, 2)));
    }

    /**
     * @param array{observed:int,plainHosts:bool,profiles:list<string>} $facts
     *
     * @return array{observed:int,plainHosts:bool,profiles:list<string>}
     */
    private static function sortedProfiles(array $facts): array
    {
        sort($facts['profiles'], SORT_STRING);

        return $facts;
    }

    public function testSummaryDescribesTheStoredRange(): void
    {
        self::assertSame(['rows' => 0, 'oldest' => null, 'newest' => null], $this->repository->summary());
        $this->repository->add([$this->entry(['bucket' => 7200, 'lastSeen' => 7300]), $this->entry(['bucket' => 3600, 'host' => 'b.example', 'lastSeen' => 3700])], 1000);
        self::assertSame(['rows' => 2, 'oldest' => 3600, 'newest' => 7300], $this->repository->summary());
    }

    public function testAMissingTableSurfacesAsAnExceptionForTheCallerToContain(): void
    {
        $this->database->dropTable();
        foreach (
            [
                fn () => $this->repository->add([$this->entry()], 1000),
                fn () => $this->repository->summary(),
                fn () => $this->repository->collapsed(0, 10),
                fn () => $this->repository->decisionsByHour(0),
                fn () => $this->repository->prune(7200),
                fn () => $this->repository->prune(7200, 2),
                fn () => $this->repository->firstHour(),
            ] as $operation
        ) {
            try {
                $operation();
                self::fail('The missing table must not be hidden by the repository');
            } catch (TableNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function connection(): RecordingConnection
    {
        $connection = $this->database->getConnectionForTable(StatisticsRepository::TABLE);
        self::assertInstanceOf(RecordingConnection::class, $connection);

        return $connection;
    }

    /** @return list<string> the kind of each statement sent while the work ran: SELECT, INSERT, UPDATE, DELETE, BEGIN, COMMIT or ROLLBACK */
    private function sent(callable $work): array
    {
        $before = count($this->database->statements());
        $work();

        return array_map(static fn (string $sql): string => explode(' ', $sql, 2)[0], array_slice($this->database->statements(), $before));
    }

    /** The last statement locked the counters that meet the condition by key and changed just these. */
    private function assertLocksByKey(?string $condition, string $change): void
    {
        $statements = $this->database->statements();
        $sql        = (string) preg_replace('/:dcValue[0-9]+/', '?', $statements[array_key_last($statements)]);
        $table      = '"' . StatisticsRepository::TABLE . '"';
        self::assertStringStartsWith(
            'WITH locked AS (SELECT "bucket", "key_hash" FROM ' . $table . ($condition === null ? '' : ' WHERE ' . $condition)
            . ' ORDER BY "bucket", "key_hash" FOR UPDATE) ' . $change . ' ' . $table,
            $sql,
        );
        self::assertStringEndsWith(' WHERE ("bucket", "key_hash") IN (SELECT "bucket", "key_hash" FROM locked)', $sql);
    }

    /** @param array<string,int|string> $overrides */
    private function entry(array $overrides = []): StatisticsEntry
    {
        $values = $overrides + [
            'bucket'       => 3600,
            'caller'       => 'news',
            'host'         => 'a.example',
            'hostMode'     => StatisticsEntry::HOST_PLAIN,
            'scheme'       => 'https',
            'port'         => 443,
            'guardMode'    => 'enforce',
            'decision'     => 'allow',
            'reasonCode'   => '',
            'profileId'    => '',
            'addressClass' => 'ordinary_global_unicast',
            'hits'         => 1,
            'firstSeen'    => 3610,
            'lastSeen'     => 3620,
        ];

        return new StatisticsEntry(...$values);
    }

    public function testAHostOrAPortAloneTiesACounterToItsDestination(): void
    {
        $dropped = $this->repository->add(
            [
                $this->entry(),
                $this->entry(['host' => 'b.example']),
                // The hour is full now: a host without a port and a port without a host are folded too.
                $this->entry(['caller' => 'host_only', 'host' => 'c.example', 'port' => 0]),
                $this->entry(['caller' => 'port_only', 'host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'port' => 8443]),
            ],
            2,
        );
        self::assertSame(0, $dropped);
        self::assertSame(
            [['host_only', '', 'folded', 0], ['news', 'a.example', 'plain', 443], ['news', 'b.example', 'plain', 443], ['port_only', '', 'folded', 0]],
            array_map(static fn (array $row): array => [$row['caller'], $row['host'], $row['host_mode'], (int) $row['port']], $this->database->rows()),
        );
    }

    public function testSeveralCountersOfAnHourTakeOneLookupAndOneStatementOfEachKind(): void
    {
        $entries = [];
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $entries[] = $this->entry(['host' => $name . '.example']);
        }
        // New counters: one lookup, one count of the hour, and one INSERT for all of them, which needs no query builder.
        self::assertSame(['SELECT', 'SELECT', 'INSERT'], $this->sent(fn () => self::assertSame(0, $this->repository->add($entries, 1000))));
        self::assertSame(2, $this->database->queryBuilders);
        self::assertCount(4, $this->database->rows());

        // Counters that exist: one lookup and one UPDATE for all of them.
        self::assertSame(['SELECT', 'UPDATE'], $this->sent(fn () => self::assertSame(0, $this->repository->add($entries, 1000))));
        self::assertSame(4, $this->database->queryBuilders);
        self::assertSame([2, 2, 2, 2], array_map(static fn (array $row): int => (int) $row['hits'], $this->database->rows()));

        // A single counter that exists is the usual case and takes one statement.
        $single = [$this->entry(['hits' => 5, 'firstSeen' => 3605, 'lastSeen' => 3700])];
        self::assertSame(['UPDATE'], $this->sent(fn () => self::assertSame(0, $this->repository->add($single, 1000))));
        self::assertSame(5, $this->database->queryBuilders);
        $first = $this->database->rows()[0];
        self::assertSame([7, 3605, 3700], [(int) $first['hits'], (int) $first['first_seen'], (int) $first['last_seen']]);

        // A single new counter: the attempt, the lookup, the count of the hour and the INSERT.
        $new = [$this->entry(['host' => 'e.example'])];
        self::assertSame(['UPDATE', 'SELECT', 'SELECT', 'INSERT'], $this->sent(fn () => self::assertSame(0, $this->repository->add($new, 1000))));
        self::assertSame(8, $this->database->queryBuilders);
        self::assertCount(5, $this->database->rows());
    }

    public function testOneStatementAddsToEveryCounterItsOwnValues(): void
    {
        $this->repository->add(
            [
                $this->entry(['host' => 'a.example', 'hits' => 1, 'firstSeen' => 3700, 'lastSeen' => 3800]),
                $this->entry(['host' => 'b.example', 'hits' => 10, 'firstSeen' => 3700, 'lastSeen' => 3800]),
                $this->entry(['host' => 'c.example', 'hits' => 100, 'firstSeen' => 3700, 'lastSeen' => 3800]),
                $this->entry(['bucket' => 7200, 'host' => 'a.example', 'hits' => 1000, 'firstSeen' => 7300, 'lastSeen' => 7400]),
            ],
            1000,
        );
        $tally = new StoreTally();
        $this->repository->add(
            [
                // Seen earlier and later than the stored counter.
                $this->entry(['host' => 'c.example', 'hits' => 200, 'firstSeen' => 3640, 'lastSeen' => 3900]),
                // Seen earlier than the stored counter, and not later.
                $this->entry(['host' => 'a.example', 'hits' => 2, 'firstSeen' => 3650, 'lastSeen' => 3750]),
                // Seen later, and not earlier.
                $this->entry(['host' => 'b.example', 'hits' => 20, 'firstSeen' => 3750, 'lastSeen' => 3850]),
                $this->entry(['host' => 'd.example', 'hits' => 7]),
                // The same counter twice in one call counts twice.
                $this->entry(['host' => 'b.example', 'hits' => 5, 'firstSeen' => 3760, 'lastSeen' => 3860]),
            ],
            1000,
            $tally,
        );
        self::assertSame(
            [
                [3600, 'a.example', 3, 3650, 3800],
                [3600, 'b.example', 35, 3700, 3860],
                [3600, 'c.example', 300, 3640, 3900],
                [3600, 'd.example', 7, 3610, 3620],
                [7200, 'a.example', 1000, 7300, 7400],
            ],
            array_map(
                static fn (array $row): array => [(int) $row['bucket'], $row['host'], (int) $row['hits'], (int) $row['first_seen'], (int) $row['last_seen']],
                $this->database->rows(),
            ),
        );
        self::assertSame([234, 0, false], [$tally->stored, $tally->dropped, $tally->opened]);
    }

    public function testManyCountersAreWrittenInChunks(): void
    {
        self::assertSame([50, 500], [StatisticsRepository::WRITE_CHUNK, StatisticsRepository::LOOKUP_CHUNK]);
        $make = fn (int $bucket, int $count, int $hits): array => array_map(
            fn (int $index): StatisticsEntry => $this->entry(['bucket' => $bucket, 'host' => 'host-' . $index . '.example', 'hits' => $hits]),
            range(1, $count),
        );
        $used = function (callable $work): int {
            $before = $this->database->queryBuilders;
            $work();

            return $this->database->queryBuilders - $before;
        };
        // Fifty counters fit into one writing statement, fifty-one need two.
        $this->repository->add($make(3600, 50, 1), 1000);
        self::assertSame(2, $used(fn () => $this->repository->add($make(3600, 50, 2), 1000)), 'one lookup and one UPDATE');
        $this->repository->add($make(7200, 51, 1), 1000);
        self::assertSame(3, $used(fn () => $this->repository->add($make(7200, 51, 2), 1000)), 'one lookup and two UPDATEs');
        self::assertCount(101, $this->database->rows());
        self::assertSame([3], array_values(array_unique(array_map(static fn (array $row): int => (int) $row['hits'], $this->database->rows()))));

        // A lookup asks for 500 counters: 499 hosts and the counter they would be folded into.
        self::assertSame(2, $used(fn () => $this->repository->add($make(10800, 499, 1), 1000)), 'one lookup and the count of the hour');
        self::assertSame(3, $used(fn () => $this->repository->add($make(14400, 500, 1), 1000)), 'two lookups and the count of the hour');
        self::assertSame(1100, $this->repository->summary()['rows']);
    }

    public function testEveryChunkTakesOneWritingStatementAndTheTallyAddsThemUp(): void
    {
        $make = fn (int $bucket, int $count, int $hits): array => array_map(
            fn (int $index): StatisticsEntry => $this->entry(['bucket' => $bucket, 'host' => 'host-' . $index . '.example', 'hits' => $hits]),
            range(1, $count),
        );
        $kinds = fn (callable $work): array => array_count_values($this->sent($work));
        // An INSERT needs no query builder, so the statements themselves are counted here.
        self::assertSame(['SELECT' => 2, 'INSERT' => 1], $kinds(fn () => $this->repository->add($make(3600, 50, 1), 1000)));
        $created = new StoreTally();
        self::assertSame(['SELECT' => 2, 'INSERT' => 2], $kinds(fn () => $this->repository->add($make(7200, 51, 1), 1000, $created)));
        $added = new StoreTally();
        self::assertSame(['SELECT' => 1, 'UPDATE' => 2], $kinds(fn () => $this->repository->add($make(7200, 51, 2), 1000, $added)));
        self::assertSame([51, 102], [$created->stored, $added->stored]);
        // The fifty counters of the first hour were created once, the others were created and then added to.
        self::assertSame([1, 3], array_values(array_unique(array_map(static fn (array $row): int => (int) $row['hits'], $this->database->rows()))));
    }

    public function testATallyAlsoCountsCountersThatTookTheSingleStatement(): void
    {
        $this->repository->add([$this->entry(), $this->entry(['bucket' => 7200])], 1000);
        $tally = new StoreTally();
        // Each of the two hours has one counter, and it exists: each takes the single UPDATE.
        $again = [$this->entry(['hits' => 2]), $this->entry(['bucket' => 7200, 'hits' => 5])];
        self::assertSame(['UPDATE', 'UPDATE'], $this->sent(fn () => $this->repository->add($again, 1000, $tally)));
        self::assertSame([7, 0, false], [$tally->stored, $tally->dropped, $tally->opened]);
        self::assertSame([3, 6], array_map(static fn (array $row): int => (int) $row['hits'], $this->database->rows()));
    }

    public function testALaterWriteIntoAFullHourAddsToTheCounterWithoutDestination(): void
    {
        // The first write fills the hour: two counters keep their destination, the third loses it.
        $this->repository->add([$this->entry(), $this->entry(['host' => 'b.example']), $this->entry(['host' => 'c.example', 'hits' => 2])], 2);
        $tally = new StoreTally();
        $later = [
            $this->entry(['host' => 'd.example', 'hits' => 3]),
            $this->entry(['host' => 'b.example', 'hits' => 10]),
            $this->entry(['host' => 'e.example', 'port' => 8443, 'hits' => 4]),
        ];
        // The lookup finds the counter without destination, so both new destinations are added to it: no INSERT is tried.
        self::assertSame(['SELECT', 'SELECT', 'UPDATE'], $this->sent(fn () => self::assertSame(0, $this->repository->add($later, 2, $tally))));
        self::assertSame([17, 0], [$tally->stored, $tally->dropped]);
        self::assertSame(
            [['', 'folded', 0, 9], ['a.example', 'plain', 443, 1], ['b.example', 'plain', 443, 11]],
            array_map(static fn (array $row): array => [$row['host'], $row['host_mode'], (int) $row['port'], (int) $row['hits']], $this->database->rows()),
        );
    }

    public function testBeyondTwiceTheLimitCountersThatExistStillCount(): void
    {
        // Two rows are twice the limit of one: a counter with its destination and the counter without.
        $this->repository->add([$this->entry(), $this->entry(['host' => 'b.example', 'hits' => 2])], 1);
        $dropped = $this->repository->add(
            [
                $this->entry(['hits' => 10]),
                // Loses its destination and is added to the counter without destination that exists.
                $this->entry(['host' => 'c.example', 'hits' => 20]),
                // Would need a new counter without destination: the hour takes no more counters.
                $this->entry(['caller' => 'shop', 'host' => 'c.example', 'hits' => 40]),
            ],
            1,
        );
        self::assertSame(40, $dropped);
        self::assertSame(
            [['news', '', 'folded', 22], ['news', 'a.example', 'plain', 11]],
            array_map(static fn (array $row): array => [$row['caller'], $row['host'], $row['host_mode'], (int) $row['hits']], $this->database->rows()),
        );
    }

    public function testACounterAmongSeveralCreatedConcurrentlyIsIncrementedAndTheOthersAreCreated(): void
    {
        $taken                          = $this->entry(['host' => 'a.example', 'hits' => 2]);
        $this->database->onQueryBuilder = function (int $number) use ($taken): void {
            // After the lookup found nothing, another process inserts one of the counters.
            if ($number === 2) {
                $this->database->getConnectionForTable(StatisticsRepository::TABLE)->executeStatement(
                    'INSERT INTO ' . StatisticsRepository::TABLE . ' (bucket, key_hash, caller, host, hits, first_seen, last_seen) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$taken->bucket, $taken->key(), 'news', 'a.example', 40, 3601, 3602],
                );
            }
        };
        $tally = new StoreTally();
        self::assertSame(0, $this->repository->add([$taken, $this->entry(['host' => 'b.example', 'hits' => 3])], 1000, $tally));
        self::assertSame(
            [['a.example', 42], ['b.example', 3]],
            array_map(static fn (array $row): array => [$row['host'], (int) $row['hits']], $this->database->rows()),
        );
        self::assertSame(5, $tally->stored);
    }

    public function testNewCountersAreCreatedInTheOrderOfTheirKeys(): void
    {
        $entries = array_map(fn (string $name): StatisticsEntry => $this->entry(['host' => $name . '.example']), ['d', 'a', 'c', 'e', 'b', 'f']);
        $keys    = array_map(static fn (StatisticsEntry $entry): string => $entry->key(), $entries);
        $sorted  = $keys;
        sort($sorted, SORT_STRING);
        self::assertNotSame($sorted, $keys, 'the counters must not arrive in the order of their keys');
        $this->repository->add($entries, 1000);
        // SQLite numbers the rows of one INSERT in the order they were given.
        self::assertSame(
            $sorted,
            $this->database->getConnectionForTable(StatisticsRepository::TABLE)
                ->executeQuery('SELECT key_hash FROM ' . StatisticsRepository::TABLE . ' ORDER BY rowid')
                ->fetchFirstColumn(),
        );
    }

    public function testATallyTellsWhenAnHourGotItsFirstCounter(): void
    {
        $opened = function (StatisticsEntry ...$entries): bool {
            $tally = new StoreTally();
            $this->repository->add(array_values($entries), 1000, $tally);

            return $tally->opened;
        };
        self::assertTrue($opened($this->entry(), $this->entry(['host' => 'b.example'])));
        self::assertFalse($opened($this->entry(), $this->entry(['host' => 'c.example'])), 'the hour had counters already');
        self::assertFalse($opened($this->entry()), 'nothing new was stored');
        self::assertTrue($opened($this->entry(['bucket' => 7200])), 'a single counter opens its hour as well');
        self::assertTrue($opened($this->entry(['bucket' => 10800]), $this->entry(['host' => 'd.example'])), 'one new hour is enough');
    }

    public function testABoundedPruneRemovesOnlyTheOldestHours(): void
    {
        self::assertNull($this->repository->firstHour());
        self::assertSame(0, $this->repository->prune(18000, 2));
        $this->repository->add(array_map(fn (int $bucket): StatisticsEntry => $this->entry(['bucket' => $bucket]), [3600, 7200, 10800, 14400, 18000]), 1000);
        self::assertSame(3600, $this->repository->firstHour());
        $queries = $this->database->queryBuilders;
        self::assertSame(0, $this->repository->prune(3600, 2));
        self::assertSame(0, $this->repository->prune(7199, 2));
        self::assertSame($queries + 2, $this->database->queryBuilders, 'nothing has expired: the oldest hour is looked up and nothing is deleted');
        self::assertSame(2, $this->repository->prune(18000, 2));
        self::assertSame(2, $this->repository->prune(18000, 2));
        self::assertSame(0, $this->repository->prune(18000, 2));
        self::assertSame(1, $this->repository->prune(21600, 2), 'a bound beyond what has expired removes what has expired');
        self::assertSame([], $this->database->rows());
    }

    public function testCollapsedReadsOneCounterMoreThanTheLimitToKnowThatItIsTruncated(): void
    {
        $violations = [];
        foreach ([5, 4, 3] as $index => $hits) {
            $violations[] = $this->entry(['host' => 'v' . $index . '.example', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'hits' => $hits]);
        }
        $this->repository->add($violations, 1000);
        $hits  = static fn (array $result): array => array_map(static fn (StatisticsEntry $entry): int => $entry->hits, $result['entries']);
        $exact = $this->repository->collapsed(0, 3);
        self::assertFalse($exact['truncated']);
        self::assertSame([5, 4, 3], $hits($exact));
        $short = $this->repository->collapsed(0, 2);
        self::assertTrue($short['truncated'], 'three violations do not fit into two entries');
        self::assertSame([5, 4], $hits($short));

        // Allowed counters follow every violation, however often they were counted.
        $this->repository->add([$this->entry(['hits' => 900]), $this->entry(['host' => 'b.example', 'hits' => 800])], 1000);
        $all = $this->repository->collapsed(0, 5);
        self::assertFalse($all['truncated']);
        self::assertSame([5, 4, 3, 900, 800], $hits($all));
        $four = $this->repository->collapsed(0, 4);
        self::assertTrue($four['truncated']);
        self::assertSame([5, 4, 3, 900], $hits($four));
        $three = $this->repository->collapsed(0, 3);
        self::assertTrue($three['truncated']);
        self::assertSame(['deny', 'deny', 'deny'], array_map(static fn (StatisticsEntry $entry): string => $entry->decision, $three['entries']));
    }

    public function testOnlyAMissingTableOrColumnMakesTheTableOutdated(): void
    {
        self::assertFalse($this->repository->isOutdated(), 'without a counter');
        $this->repository->add([$this->entry()], 1000);
        self::assertFalse($this->repository->isOutdated());
        $this->database->renameTable(false);
        self::assertTrue($this->repository->isOutdated(), 'without the table');
        $this->database->renameTable(true);
        $this->database->getConnectionForTable(StatisticsRepository::TABLE)->executeStatement('ALTER TABLE ' . StatisticsRepository::TABLE . ' DROP COLUMN address_class');
        self::assertTrue($this->repository->isOutdated(), 'without a column');
        // MySQL, MariaDB and PostgreSQL report an unknown column by a code that Doctrine knows.
        $unknown = new InvalidFieldNameException(new PDOException('Unknown column'), null);
        self::assertTrue((new StatisticsRepository(static fn (): ConnectionPool => throw $unknown))->isOutdated());
    }

    public function testADamagedTableIsNoOutdatedOne(): void
    {
        $this->repository->add([$this->entry()], 1000);
        $this->database->damageTable();
        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('integer overflow');
        $this->repository->isOutdated();
    }

    public function testDecisionsByHourReadsABoundedNumberOfGroups(): void
    {
        self::assertSame(10000, StatisticsRepository::MAX_HOURLY_GROUPS);
        $this->database->getConnectionForTable(StatisticsRepository::TABLE)->executeStatement(
            'INSERT INTO ' . StatisticsRepository::TABLE . ' (bucket, key_hash, decision, hits, first_seen, last_seen)'
            . ' WITH RECURSIVE hours(n) AS (SELECT 0 UNION ALL SELECT n + 1 FROM hours WHERE n < 10000)'
            . " SELECT n * 3600, 'key', 'allow', 2, 0, 0 FROM hours",
        );
        self::assertSame(10001, $this->repository->summary()['rows']);
        $hours = $this->repository->decisionsByHour(0);
        self::assertCount(10000, $hours);
        self::assertSame([0, 9999 * 3600], [array_key_first($hours), array_key_last($hours)]);
        self::assertSame(['allow' => 2], $hours[3600]);
    }
}
