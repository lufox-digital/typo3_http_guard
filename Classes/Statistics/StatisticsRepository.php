<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Throwable;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;

/**
 * Storage of the aggregated decision counters. Every statement is built with the TYPO3
 * QueryBuilder and bound parameters; no value is ever concatenated into SQL.
 */
final readonly class StatisticsRepository
{
    public const TABLE = 'tx_nrhttpguard_decision_stat';

    /** Hour and decision pairs decisionsByHour() reads at most; 30 days hold up to 2880. */
    public const MAX_HOURLY_GROUPS = 10000;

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

    public function __construct(private ConnectionPool $connectionPool) {}

    /**
     * Adds counters to their hour buckets.
     *
     * A bucket keeps at most $maxRowsPerHour counters with a destination. Further new counters
     * lose destination and port, and beyond twice the limit they are not stored at all.
     *
     * @param array<StatisticsEntry> $entries
     *
     * @return int decisions that were not stored
     */
    public function add(array $entries, int $maxRowsPerHour): int
    {
        $dropped = 0;
        $sizes   = [];
        foreach ($entries as $entry) {
            if ($this->increment($entry) > 0) {
                continue;
            }
            $sizes[$entry->bucket] ??= $this->size($entry->bucket);
            $specific = $entry->hostMode !== StatisticsEntry::HOST_FOLDED && ($entry->host !== '' || $entry->port !== 0);
            if ($specific && $sizes[$entry->bucket] >= $maxRowsPerHour) {
                $entry = $entry->folded();
                if ($this->increment($entry) > 0) {
                    continue;
                }
            }
            if ($sizes[$entry->bucket] >= 2 * $maxRowsPerHour) {
                $dropped += $entry->hits;
                continue;
            }
            try {
                $this->insert($entry);
                ++$sizes[$entry->bucket];
            } catch (UniqueConstraintViolationException) {
                // Another process created the same counter in the meantime.
                $this->increment($entry);
            }
        }

        return $dropped;
    }

    /**
     * True while the calling code has a transaction open on the connection of the statistics
     * table. Counters written now would become part of it: their rows stay locked until it
     * ends, they disappear with a rollback, and a statement that fails can abort it.
     */
    public function inTransaction(): bool
    {
        try {
            return $this->connectionPool->getConnectionForTable(self::TABLE)->isTransactionActive();
        } catch (Throwable) {
            // Without a connection there is no transaction; storing then fails for the same reason.
            return false;
        }
    }

    /** Removes all buckets that ended before the given time. */
    public function prune(int $before): int
    {
        $query = $this->connectionPool->getQueryBuilderForTable(self::TABLE);

        return $query
            ->delete(self::TABLE)
            ->where(
                $query->expr()->lt(
                    'bucket',
                    $query->createNamedParameter($before - $before % 3600, Connection::PARAM_INT),
                ),
            )
            ->executeStatement();
    }

    /**
     * @return array<int,array<string,int>> hour bucket => decision => decisions
     */
    public function decisionsByHour(int $from): array
    {
        $query  = $this->select();
        $result = $query
            ->select('bucket', 'decision')
            ->addSelectLiteral($query->expr()->sum('hits', 'hits_sum'))
            ->from(self::TABLE)
            ->where($query->expr()->gte('bucket', $query->createNamedParameter($from, Connection::PARAM_INT)))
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
     * All counters since $from with their hour buckets merged, the most frequent first.
     * Decisions other than "allow" come before the allowed ones, so that a truncated result
     * still holds every violation it can.
     *
     * @return array{entries:list<StatisticsEntry>,truncated:bool}
     */
    public function collapsed(int $from, int $limit): array
    {
        $query  = $this->select();
        $result = $query
            ->select(...self::DIMENSIONS)
            ->addSelectLiteral(
                $query->expr()->sum('hits', 'hits_sum'),
                $query->expr()->min('first_seen', 'first_seen_min'),
                $query->expr()->max('last_seen', 'last_seen_max'),
                $this->either($query->quoteIdentifier('decision') . ' = ' . $query->createNamedParameter('allow'), '1', '0')
                . ' AS ' . $query->quoteIdentifier('allowed_last'),
            )
            ->from(self::TABLE)
            ->where($query->expr()->gte('bucket', $query->createNamedParameter($from, Connection::PARAM_INT)))
            ->groupBy(...self::DIMENSIONS)
            ->orderBy('allowed_last', 'ASC')
            ->addOrderBy('hits_sum', 'DESC')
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

    /** @return array{rows:int,oldest:?int,newest:?int} */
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

    private function increment(StatisticsEntry $entry): int
    {
        $query = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $hits  = $query->quoteIdentifier('hits');
        $first = $query->quoteIdentifier('first_seen');
        $last  = $query->quoteIdentifier('last_seen');
        $seen  = static fn (int $value): string => $query->createNamedParameter($value, Connection::PARAM_INT);

        return $query
            ->update(self::TABLE)
            ->set('hits', $hits . ' + ' . $seen($entry->hits), false)
            ->set('first_seen', $this->either($first . ' > ' . $seen($entry->firstSeen), $seen($entry->firstSeen), $first), false)
            ->set('last_seen', $this->either($last . ' < ' . $seen($entry->lastSeen), $seen($entry->lastSeen), $last), false)
            ->where(
                $query->expr()->eq('bucket', $query->createNamedParameter($entry->bucket, Connection::PARAM_INT)),
                $query->expr()->eq('key_hash', $query->createNamedParameter($entry->key())),
            )
            ->executeStatement();
    }

    private function insert(StatisticsEntry $entry): void
    {
        $query  = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $text   = static fn (string $value): string => $query->createNamedParameter($value);
        $number = static fn (int $value): string => $query->createNamedParameter($value, Connection::PARAM_INT);
        $query
            ->insert(self::TABLE)
            ->values(
                [
                    'bucket'        => $number($entry->bucket),
                    'key_hash'      => $text($entry->key()),
                    'caller'        => $text($entry->caller),
                    'host'          => $text($entry->host),
                    'host_mode'     => $text($entry->hostMode),
                    'scheme'        => $text($entry->scheme),
                    'port'          => $number($entry->port),
                    'guard_mode'    => $text($entry->guardMode),
                    'decision'      => $text($entry->decision),
                    'reason_code'   => $text($entry->reasonCode),
                    'profile_id'    => $text($entry->profileId),
                    'address_class' => $text($entry->addressClass),
                    'hits'          => $number($entry->hits),
                    'first_seen'    => $number($entry->firstSeen),
                    'last_seen'     => $number($entry->lastSeen),
                ],
                false,
            )
            ->executeStatement();
    }

    private function size(int $bucket): int
    {
        $query = $this->select();

        return StoredValue::number($query
            ->count('*')
            ->from(self::TABLE)
            ->where($query->expr()->eq('bucket', $query->createNamedParameter($bucket, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne());
    }

    /** SQL that yields $then where the condition holds and $else otherwise. */
    private function either(string $condition, string $then, string $else): string
    {
        return 'CASE WHEN ' . $condition . ' THEN ' . $then . ' ELSE ' . $else . ' END';
    }

    /** The table has no enable fields; the default record restrictions do not apply to it. */
    private function select(): QueryBuilder
    {
        $query = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $query->getRestrictions()->removeAll();

        return $query;
    }
}
