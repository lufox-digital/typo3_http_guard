<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

use Closure;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PDO;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Throwable;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;

/**
 * Storage of the aggregated decision counters. Every statement binds its values; no value is
 * ever concatenated into SQL.
 *
 * @internal
 */
final readonly class StatisticsRepository
{
    public const TABLE = 'tx_nrhttpguard_decision_stat';

    /** Hour and decision pairs decisionsByHour() reads at most; 30 days hold up to 2880. */
    public const MAX_HOURLY_GROUPS = 10000;

    /**
     * Counters one writing statement carries. A new counter binds 15 values, so a statement
     * stays below 999 of them, the limit of SQLite before version 3.32.
     */
    public const WRITE_CHUNK = 50;

    /** Counters one lookup asks for; each binds one value. */
    public const LOOKUP_CHUNK = 500;

    /** How far ahead of the clock an hour may lie before pruneAhead() removes it. */
    public const AHEAD_SECONDS = 86400;

    private const DIMENSIONS = [
        'caller',
        'host',
        'host_mode',
        'scheme',
        'port',
        'guard_mode',
        'decision',
        'reason_code',
        'profile_id',
        'address_class',
    ];

    private const COLUMNS = ['bucket', 'key_hash', ...self::DIMENSIONS, 'hits', 'first_seen', 'last_seen'];

    private const EMPTY_HOUR = ['allowed' => 0, 'other' => 0];

    /**
     * TYPO3 refuses to create its connection pool while ext_localconf.php files and TCA are
     * loaded, but an extension may create a request factory there, and that creates this class.
     * The pool is therefore fetched when the table is used, not before.
     *
     * The attribute stands for an argument in Services.yaml. When somebody copies an earlier version over this one and
     * this file stays, TYPO3 could not build its container without the argument.
     *
     * @param Closure():ConnectionPool $connections
     */
    public function __construct(#[AutowireServiceClosure(ConnectionPool::class)] private Closure $connections) {}

    /**
     * Adds counters to their hour buckets, with as few statements as their number allows.
     *
     * The limit applies twice in every bucket: to the counters of allowed decisions and,
     * separately, to the counters of all other decisions. Each of the two kinds keeps at most
     * $maxRowsPerHour counters with a destination; counters without one do not count towards
     * that. Further new counters lose destination and port, and beyond twice the limit of
     * counters of a kind, with or without destination, they are not stored at all. Processes that
     * write at the same moment do not see each other's new counters and exceed the limit by them.
     *
     * @param array<StatisticsEntry> $entries
     * @param StoreTally|null        $tally   receives what was stored, also when the call fails
     *
     * @return int decisions that were not stored because their hour was full
     */
    public function add(array $entries, int $maxRowsPerHour, ?StoreTally $tally = null): int
    {
        $tally ??= new StoreTally();
        $hours = [];
        foreach ($entries as $entry) {
            $key                         = $entry->key();
            $hours[$entry->bucket][$key] = isset($hours[$entry->bucket][$key]) ? $hours[$entry->bucket][$key]->merged($entry) : $entry;
        }
        foreach ($hours as $bucket => $counters) {
            $this->addToHour($bucket, $counters, $maxRowsPerHour, $tally);
        }

        return $tally->dropped;
    }

    /**
     * True while the calling code has a transaction open on the connection of the statistics
     * table. Counters written now would become part of it: their rows stay locked until it
     * ends, they disappear with a rollback, and a statement that fails can abort it. Doctrine
     * knows only the transactions begun through it; PDO also knows one begun with plain SQL.
     */
    public function inTransaction(): bool
    {
        try {
            $connection = ($this->connections)()->getConnectionForTable(self::TABLE);
            $native     = $connection->isConnected() ? $connection->getNativeConnection() : null;

            return $connection->isTransactionActive() || ($native instanceof PDO && $native->inTransaction());
        } catch (Throwable) {
            // Without a connection there is no transaction; storing then fails for the same reason.
            return false;
        }
    }

    /**
     * Removes the hours that ended before the given time. With $maxHours only that many hours,
     * counted from the oldest stored one, are removed: this bounds the work of one call.
     */
    public function prune(int $before, ?int $maxHours = null): int
    {
        $limit = StatisticsEntry::hour($before);
        if ($maxHours !== null) {
            $oldest = $this->firstHour();
            if ($oldest === null || $oldest >= $limit) {
                return 0;
            }
            $limit = min($limit, $oldest + $maxHours * 3600);
        }
        $query = ($this->connections)()->getQueryBuilderForTable(self::TABLE)->delete(self::TABLE);

        return $this->change($query, [$query->expr()->lt('bucket', $query->createNamedParameter($limit, Connection::PARAM_INT))]);
    }

    /**
     * Removes the hours that lie more than a day after the given time. A process whose clock was
     * ahead stored them. No period reports them, and prune() would keep them until that time has
     * come. Hours of a clock that is wrong by a time zone stay.
     */
    public function pruneAhead(int $now): int
    {
        $query = ($this->connections)()->getQueryBuilderForTable(self::TABLE)->delete(self::TABLE);
        $limit = StatisticsEntry::hour($now) + self::AHEAD_SECONDS;

        return $this->change($query, [$query->expr()->gt('bucket', $query->createNamedParameter($limit, Connection::PARAM_INT))]);
    }

    /** Removes every counter, the current hour included. */
    public function removeAll(): int
    {
        return $this->change(($this->connections)()->getQueryBuilderForTable(self::TABLE)->delete(self::TABLE), []);
    }

    /**
     * Whether the table is missing or lacks a column: after an installation or an update, until
     * "extension:setup" has run. Any other failure is thrown, because that command does not
     * repair it. The name of the table stands before each column, because SQLite takes an unknown
     * column without it for a text.
     */
    public function isOutdated(): bool
    {
        try {
            $this->select()
                ->select(...array_map(static fn (string $column): string => self::TABLE . '.' . $column, self::COLUMNS))
                ->from(self::TABLE)
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchOne();
        } catch (DriverException $error) {
            // Doctrine has no name of its own for a column that a query on SQLite does not find.
            if ($error instanceof TableNotFoundException || $error instanceof InvalidFieldNameException || str_contains($error->getMessage(), 'no such column')) {
                return true;
            }

            throw $error;
        }

        return false;
    }

    /** The oldest stored hour that is not before $from, null without one. The primary key answers this. */
    public function firstHour(int $from = 0): ?int
    {
        $query = $this->select();
        $value = $query
            ->selectLiteral($query->expr()->min('bucket', 'oldest'))
            ->from(self::TABLE)
            ->where($query->expr()->gte('bucket', $query->createNamedParameter($from, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();

        return is_numeric($value) ? StoredValue::number($value) : null;
    }

    /**
     * The counters of the hours from $from to $until, both included. Without $until later hours
     * count as well: a process whose clock was ahead may have stored some.
     *
     * @return array<int,array<string,int>> hour bucket => decision => decisions
     */
    public function decisionsByHour(int $from, ?int $until = null): array
    {
        $query  = $this->select();
        $result = $query
            ->select('bucket', 'decision')
            ->addSelectLiteral($query->expr()->sum('hits', 'hits_sum'))
            ->from(self::TABLE)
            ->where(...$this->within($query, $from, $until))
            ->groupBy('bucket', 'decision')
            ->orderBy('bucket', 'ASC')
            ->setMaxResults(self::MAX_HOURLY_GROUPS)
            ->executeQuery();
        $hours = [];
        foreach ($result->fetchAllAssociative() as $row) {
            $hours[StoredValue::number($row['bucket'] ?? null)][StoredValue::text($row['decision'] ?? null)] = StoredValue::number($row['hits_sum'] ?? null);
        }

        return $hours;
    }

    /**
     * All counters from $from to $until, as in decisionsByHour(), with their hour buckets merged.
     * Policy failures whose request was sent (would_deny, unverifiable) come first, then blocked
     * ones, then the allowed decisions, each the most frequent first, so that a truncated result
     * still holds every violation it can, the sent ones above all. The key hash orders counters
     * with as many decisions.
     *
     * @return array{entries:list<StatisticsEntry>,truncated:bool}
     */
    public function collapsed(int $from, int $limit, ?int $until = null): array
    {
        $query  = $this->select();
        $result = $query
            ->select(...self::DIMENSIONS)
            ->addSelectLiteral(
                $query->expr()->sum('hits', 'hits_sum'),
                $query->expr()->min('first_seen', 'first_seen_min'),
                $query->expr()->max('last_seen', 'last_seen_max'),
                $this->either(
                    $query->quoteIdentifier('decision') . ' = ' . $query->createNamedParameter('allow'),
                    '2',
                    $this->either($query->quoteIdentifier('decision') . ' = ' . $query->createNamedParameter('deny'), '1', '0'),
                ) . ' AS ' . $query->quoteIdentifier('failure_rank'),
            )
            ->from(self::TABLE)
            ->where(...$this->within($query, $from, $until))
            // The key tells counters apart by the exact text of their values. The dimensions alone
            // would merge endpoint ids that differ only in case on databases that ignore case.
            ->groupBy('key_hash', ...self::DIMENSIONS)
            ->orderBy('failure_rank', 'ASC')
            ->addOrderBy('hits_sum', 'DESC')
            ->addOrderBy('key_hash', 'ASC')
            ->setMaxResults($limit + 1)
            ->executeQuery();
        $entries = [];
        foreach ($result->fetchAllAssociative() as $row) {
            $entries[] = new StatisticsEntry(
                0,
                StoredValue::text($row['caller'] ?? null),
                StoredValue::text($row['host'] ?? null),
                StoredValue::text($row['host_mode'] ?? null),
                StoredValue::text($row['scheme'] ?? null),
                StoredValue::number($row['port'] ?? null),
                StoredValue::text($row['guard_mode'] ?? null),
                StoredValue::text($row['decision'] ?? null),
                StoredValue::text($row['reason_code'] ?? null),
                StoredValue::text($row['profile_id'] ?? null),
                StoredValue::text($row['address_class'] ?? null),
                StoredValue::number($row['hits_sum'] ?? null),
                StoredValue::number($row['first_seen_min'] ?? null),
                StoredValue::number($row['last_seen_max'] ?? null),
            );
        }

        return ['entries' => array_slice($entries, 0, $limit), 'truncated' => count($entries) > $limit];
    }

    /**
     * What a truncated analysis must still judge from every counter from $from to $until, as in
     * decisionsByHour(): when the last decision was taken, when a request was last sent although
     * it failed a check, whether a counter holds a host name in clear text, and which of the
     * given profile identifiers a decision named. A database that compares text without regard
     * to case returns one spelling for identifiers that differ only in case.
     *
     * @param list<string> $profiles
     *
     * @return array{lastDecision:int,sentUntil:int,plainHosts:bool,profiles:list<string>}
     */
    public function periodFacts(int $from, array $profiles, ?int $until = null): array
    {
        $query = $this->select();
        $row   = $query
            ->selectLiteral(
                $query->expr()->max('last_seen', 'last_decision'),
                'MAX(' . $this->either($query->expr()->in('decision', $query->createNamedParameter(StatisticsEntry::SENT_ANYWAY, Connection::PARAM_STR_ARRAY)), $query->quoteIdentifier('last_seen'), '0')
                . ') AS ' . $query->quoteIdentifier('sent_until'),
                'MAX(' . $this->either($query->quoteIdentifier('host_mode') . ' = ' . $query->createNamedParameter(StatisticsEntry::HOST_PLAIN), '1', '0')
                . ') AS ' . $query->quoteIdentifier('plain_hosts'),
            )
            ->from(self::TABLE)
            ->where(...$this->within($query, $from, $until))
            ->executeQuery()
            ->fetchAllAssociative()[0] ?? [];
        $used = [];
        if ($profiles !== []) {
            $query  = $this->select();
            $result = $query
                ->select('profile_id')
                ->from(self::TABLE)
                ->where(
                    $query->expr()->in('profile_id', $query->createNamedParameter($profiles, Connection::PARAM_STR_ARRAY)),
                    ...$this->within($query, $from, $until),
                )
                ->groupBy('profile_id')
                ->executeQuery();
            foreach ($result->fetchFirstColumn() as $value) {
                $used[] = StoredValue::text($value);
            }
        }

        return [
            'lastDecision' => StoredValue::number($row['last_decision'] ?? null),
            'sentUntil'    => StoredValue::number($row['sent_until'] ?? null),
            'plainHosts'   => StoredValue::number($row['plain_hosts'] ?? null) > 0,
            'profiles'     => $used,
        ];
    }

    /**
     * Size and range of the table. Counting reads every row once.
     *
     * @return array{rows:int,oldest:?int,newest:?int}
     */
    public function summary(): array
    {
        $query = $this->select();
        $row   = $query
            ->selectLiteral(
                'COUNT(*) AS ' . $query->quoteIdentifier('row_count'),
                $query->expr()->min('bucket', 'oldest'),
                $query->expr()->max('last_seen', 'newest'),
            )
            ->from(self::TABLE)
            ->executeQuery()
            ->fetchAllAssociative()[0] ?? [];
        $rows = StoredValue::number($row['row_count'] ?? null);

        return [
            'rows'   => $rows,
            'oldest' => $rows > 0 ? StoredValue::number($row['oldest'] ?? null) : null,
            'newest' => $rows > 0 ? StoredValue::number($row['newest'] ?? null) : null,
        ];
    }

    /**
     * Stores the counters of one hour: a lookup tells which of them exist, one UPDATE adds to
     * those and one INSERT creates the others.
     *
     * @param non-empty-array<string,StatisticsEntry> $counters key hash => counter
     */
    private function addToHour(int $bucket, array $counters, int $maxRowsPerHour, StoreTally $tally): void
    {
        // The usual case of a web request is one counter that exists: that takes one statement.
        if (count($counters) === 1 && $this->increase($bucket, $counters) > 0) {
            $tally->stored += $this->hits($counters);

            return;
        }
        $known   = $this->known($bucket, $counters);
        $updates = array_intersect_key($counters, $known);
        $inserts = [];
        $new     = array_diff_key($counters, $known);
        if ($new !== []) {
            $sizes               = $this->sizes($bucket);
            $tally->opened       = $tally->opened || $sizes['counters'] === self::EMPTY_HOUR;
            [$inserts, $updates] = $this->allot($new, $known, $updates, $sizes, $maxRowsPerHour, $tally);
        }
        foreach (array_chunk($updates, self::WRITE_CHUNK) as $chunk) {
            $this->increase($bucket, $chunk);
            $tally->stored += $this->hits($chunk);
        }
        // Every process creates its counters in the same order. Two processes that create the same
        // counters then mostly wait for each other in one direction only.
        ksort($inserts, SORT_STRING);
        foreach (array_chunk($inserts, self::WRITE_CHUNK) as $chunk) {
            $this->create($chunk);
            $tally->stored += $this->hits($chunk);
        }
    }

    /**
     * Decides what becomes of the counters an hour does not have yet: each is created, added
     * to the counter without destination of its kind, or left out because the hour is full.
     *
     * @param array<string,StatisticsEntry>                                                          $new     counters without a row, by key hash
     * @param array<string,true>                                                                     $known   key hashes that have a row
     * @param array<string,StatisticsEntry>                                                          $updates counters to add to their rows, by key hash
     * @param array{counters:array{allowed:int,other:int},destinations:array{allowed:int,other:int}} $sizes   rows of the hour by kind, and those of them with a destination
     *
     * @return array{0:array<string,StatisticsEntry>,1:array<string,StatisticsEntry>} counters to create, and all counters to add to their rows
     */
    private function allot(array $new, array $known, array $updates, array $sizes, int $maxRowsPerHour, StoreTally $tally): array
    {
        ['counters' => $counters, 'destinations' => $destinations] = $sizes;
        $inserts                                                   = [];
        foreach ($new as $key => $entry) {
            $kind = $entry->violation() ? 'other' : 'allowed';
            if ($entry->specific() && $destinations[$kind] >= $maxRowsPerHour) {
                $entry = $entry->folded();
                $key   = $entry->key();
            }
            if (isset($known[$key])) {
                $updates[$key] = isset($updates[$key]) ? $updates[$key]->merged($entry) : $entry;
            } elseif (isset($inserts[$key])) {
                $inserts[$key] = $inserts[$key]->merged($entry);
            } elseif ($counters[$kind] >= 2 * $maxRowsPerHour) {
                $tally->dropped += $entry->hits;
            } else {
                ++$counters[$kind];
                $destinations[$kind] += (int) $entry->specific();
                $inserts[$key] = $entry;
            }
        }

        return [$inserts, $updates];
    }

    /** @param array<StatisticsEntry> $counters */
    private function hits(array $counters): int
    {
        return array_sum(array_map(static fn (StatisticsEntry $entry): int => $entry->hits, $counters));
    }

    /**
     * Which of the counters, and of the counters they would be folded into, the hour has.
     *
     * @param array<string,StatisticsEntry> $counters
     *
     * @return array<string,true> key hash => true
     */
    private function known(int $bucket, array $counters): array
    {
        $keys = [];
        foreach ($counters as $entry) {
            $keys[] = $entry->key();
            if ($entry->specific()) {
                $keys[] = $entry->folded()->key();
            }
        }
        $known = [];
        foreach (array_chunk(array_unique($keys), self::LOOKUP_CHUNK) as $chunk) {
            $query  = $this->select();
            $hashes = $query
                ->select('key_hash')
                ->from(self::TABLE)
                ->where(
                    $query->expr()->eq('bucket', $query->createNamedParameter($bucket, Connection::PARAM_INT)),
                    $query->expr()->in('key_hash', $query->createNamedParameter($chunk, Connection::PARAM_STR_ARRAY)),
                )
                ->executeQuery()
                ->fetchFirstColumn();
            foreach ($hashes as $hash) {
                $known[StoredValue::text($hash)] = true;
            }
        }

        return $known;
    }

    /**
     * Adds to counters of one hour that exist, all of them in one statement.
     *
     * @param non-empty-array<StatisticsEntry> $counters
     *
     * @return int counters that were found
     */
    private function increase(int $bucket, array $counters): int
    {
        $query  = ($this->connections)()->getQueryBuilderForTable(self::TABLE);
        $key    = $query->quoteIdentifier('key_hash');
        $first  = $query->quoteIdentifier('first_seen');
        $last   = $query->quoteIdentifier('last_seen');
        $text   = static fn (string $value): string => $query->createNamedParameter($value);
        $number = static fn (int $value): string => $query->createNamedParameter($value, Connection::PARAM_INT);
        $keys   = [];
        $hits   = '';
        $firsts = '';
        $lasts  = '';
        foreach ($counters as $entry) {
            $hash   = $entry->key();
            $keys[] = $hash;
            $hits .= $this->when($text($hash), $number($entry->hits));
            $firsts .= $this->when($text($hash), $this->either($first . ' > ' . $number($entry->firstSeen), $number($entry->firstSeen), $first));
            $lasts .= $this->when($text($hash), $this->either($last . ' < ' . $number($entry->lastSeen), $number($entry->lastSeen), $last));
        }

        $query
            ->update(self::TABLE)
            ->set('hits', $query->quoteIdentifier('hits') . ' + ' . $this->perCounter($key, $hits, '0'), false)
            ->set('first_seen', $this->perCounter($key, $firsts, $first), false)
            ->set('last_seen', $this->perCounter($key, $lasts, $last), false);

        return $this->change(
            $query,
            [
                $query->expr()->eq('bucket', $number($bucket)),
                $query->expr()->in('key_hash', $query->createNamedParameter($keys, Connection::PARAM_STR_ARRAY)),
            ],
            count($keys) > 1,
        );
    }

    /**
     * Runs an UPDATE or DELETE of the counters that meet all conditions, so that two processes
     * lock their rows in the same order. If each held a row that the other one needs, the
     * database would have to end one of them.
     *
     * MySQL, MariaDB and SQLite walk along the primary key. PostgreSQL takes the rows as it finds
     * them, and every UPDATE moves them, so there the statement locks several rows by key before
     * it changes them. This is one statement, because a transaction of its own could get in the
     * way of one of the calling code.
     *
     * @param list<string> $conditions
     */
    private function change(QueryBuilder $query, array $conditions, bool $several = true): int
    {
        $connection = $query->getConnection();
        if (!$several || !$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $query->where(...$conditions);

            return $this->afterDeadlock(static fn (): int => $query->executeStatement());
        }
        $lock = $this->select()
            ->select('bucket', 'key_hash')
            ->from(self::TABLE)
            ->where(...$conditions)
            ->orderBy('bucket')
            ->addOrderBy('key_hash');
        $key = $query->quoteIdentifier('bucket') . ', ' . $query->quoteIdentifier('key_hash');
        $query->where(sprintf('(%1$s) IN (SELECT %1$s FROM locked)', $key));
        $sql = 'WITH locked AS (' . $lock->getSQL() . ' FOR UPDATE) ' . $query->getSQL();

        return $this->afterDeadlock(static fn (): int => (int) $connection->executeStatement($sql, $query->getParameters(), $query->getParameterTypes()));
    }

    /**
     * Creates counters with one INSERT.
     *
     * @param non-empty-array<StatisticsEntry> $counters
     */
    private function create(array $counters): void
    {
        try {
            $this->insert($counters);
        } catch (UniqueConstraintViolationException) {
            // Another process created one of these counters in the meantime: take them one by one.
            foreach ($counters as $entry) {
                try {
                    $this->insert([$entry]);
                } catch (UniqueConstraintViolationException) {
                    $this->increase($entry->bucket, [$entry]);
                }
            }
        }
    }

    /**
     * One INSERT with a row per counter. The statement is written out here: the bulk insert of
     * the Core connection reads the table schema from a cache first, which a shutdown function
     * should not depend on.
     *
     * @param non-empty-array<StatisticsEntry> $counters
     */
    private function insert(array $counters): void
    {
        $text       = Connection::PARAM_STR;
        $number     = Connection::PARAM_INT;
        $rowTypes   = [$number, $text, $text, $text, $text, $text, $number, $text, $text, $text, $text, $text, $number, $number, $number];
        $connection = ($this->connections)()->getConnectionForTable(self::TABLE);
        $values     = [];
        $types      = [];
        foreach ($counters as $entry) {
            $values[] = $entry->bucket;
            $values[] = $entry->key();
            $values[] = $entry->caller;
            $values[] = $entry->host;
            $values[] = $entry->hostMode;
            $values[] = $entry->scheme;
            $values[] = $entry->port;
            $values[] = $entry->guardMode;
            $values[] = $entry->decision;
            $values[] = $entry->reasonCode;
            $values[] = $entry->profileId;
            $values[] = $entry->addressClass;
            $values[] = $entry->hits;
            $values[] = $entry->firstSeen;
            $values[] = $entry->lastSeen;
            array_push($types, ...$rowTypes);
        }
        $row      = '(' . implode(', ', array_fill(0, count(self::COLUMNS), '?')) . ')';
        $platform = $connection->getDatabasePlatform();
        $sql      = sprintf(
            'INSERT INTO %s (%s) VALUES %s',
            $platform->quoteSingleIdentifier(self::TABLE),
            implode(', ', array_map($platform->quoteSingleIdentifier(...), self::COLUMNS)),
            implode(', ', array_fill(0, count($counters), $row)),
        );
        $this->afterDeadlock(static fn (): int|string => $connection->executeStatement($sql, $values, $types));
    }

    /**
     * Runs a statement again when the database ended it to resolve a deadlock. It was then rolled
     * back completely, so that nothing is counted twice. A second deadlock is a storage failure.
     *
     * @template T
     *
     * @param Closure(): T $statement
     *
     * @return T
     */
    private function afterDeadlock(Closure $statement): mixed
    {
        try {
            return $statement();
        } catch (DeadlockException) {
            return $statement();
        }
    }

    /**
     * Counters of an hour, of allowed decisions and of all others, and how many of them have a
     * destination: a host or a port that was not folded, as StatisticsEntry::specific() says.
     *
     * @return array{counters:array{allowed:int,other:int},destinations:array{allowed:int,other:int}}
     */
    private function sizes(int $bucket): array
    {
        $query       = $this->select();
        $destination = $query->quoteIdentifier('host_mode') . ' <> ' . $query->createNamedParameter(StatisticsEntry::HOST_FOLDED)
            . ' AND (' . $query->quoteIdentifier('host') . ' <> ' . $query->createNamedParameter('')
            . ' OR ' . $query->quoteIdentifier('port') . ' <> ' . $query->createNamedParameter(0, Connection::PARAM_INT) . ')';
        $rows = $query
            ->select('decision')
            ->addSelectLiteral(
                'COUNT(*) AS ' . $query->quoteIdentifier('counters'),
                'SUM(' . $this->either($destination, '1', '0') . ') AS ' . $query->quoteIdentifier('destinations'),
            )
            ->from(self::TABLE)
            ->where($query->expr()->eq('bucket', $query->createNamedParameter($bucket, Connection::PARAM_INT)))
            ->groupBy('decision')
            ->executeQuery()
            ->fetchAllAssociative();
        $sizes = ['counters' => self::EMPTY_HOUR, 'destinations' => self::EMPTY_HOUR];
        foreach ($rows as $row) {
            $kind = StoredValue::text($row['decision'] ?? null) === 'allow' ? 'allowed' : 'other';
            $sizes['counters'][$kind] += StoredValue::number($row['counters'] ?? null);
            $sizes['destinations'][$kind] += StoredValue::number($row['destinations'] ?? null);
        }

        return $sizes;
    }

    /** One branch of perCounter(): the value for the counter with this key. */
    private function when(string $key, string $value): string
    {
        return ' WHEN ' . $key . ' THEN ' . $value;
    }

    /** SQL that yields for each counter the value of its branch, and $else for a row without one. */
    private function perCounter(string $keyColumn, string $branches, string $else): string
    {
        return 'CASE ' . $keyColumn . $branches . ' ELSE ' . $else . ' END';
    }

    /** SQL that yields $then where the condition holds and $else otherwise. */
    private function either(string $condition, string $then, string $else): string
    {
        return 'CASE WHEN ' . $condition . ' THEN ' . $then . ' ELSE ' . $else . ' END';
    }

    /** @return list<string> the conditions for the hours from $from to $until, both included */
    private function within(QueryBuilder $query, int $from, ?int $until): array
    {
        $conditions = [$query->expr()->gte('bucket', $query->createNamedParameter($from, Connection::PARAM_INT))];
        if ($until !== null) {
            $conditions[] = $query->expr()->lte('bucket', $query->createNamedParameter($until, Connection::PARAM_INT));
        }

        return $conditions;
    }

    /** The table has no enable fields; the default record restrictions do not apply to it. */
    private function select(): QueryBuilder
    {
        $query = ($this->connections)()->getQueryBuilderForTable(self::TABLE);
        $query->getRestrictions()->removeAll();

        return $query;
    }
}
