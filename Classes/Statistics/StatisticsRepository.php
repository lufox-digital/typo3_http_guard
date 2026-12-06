<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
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
     * @param list<StatisticsEntry> $entries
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
            ->setMaxResults(10000)
            ->executeQuery();
        $hours = [];
        foreach ($result->fetchAllAssociative() as $row) {
            $hours[$this->number($row['bucket'] ?? null)][$this->text($row['decision'] ?? null)] = $this->number($row['hits_sum'] ?? null);
        }

        return $hours;
    }

    /**
     * All counters since $from with their hour buckets merged. Decisions other than "allow"
     * are read first so that a truncated result still holds every kind of violation it can.
     *
     * @return array{entries:list<StatisticsEntry>,truncated:bool}
     */
    public function collapsed(int $from, int $limit): array
    {
        $violations = $this->collapse($from, true, $limit + 1);
        $allowed    = $this->collapse($from, false, max(1, $limit + 1 - count($violations)));
        $entries    = array_merge($violations, $allowed);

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
            ->fetchAssociative();
        $rows = is_array($row) ? $this->number($row['row_count'] ?? null) : 0;

        return [
            'rows'   => $rows,
            'oldest' => $rows > 0 && is_array($row) ? $this->number($row['oldest'] ?? null) : null,
            'newest' => $rows > 0 && is_array($row) ? $this->number($row['newest'] ?? null) : null,
        ];
    }

    /** @return list<StatisticsEntry> */
    private function collapse(int $from, bool $violations, int $limit): array
    {
        $query    = $this->select();
        $allow    = $query->createNamedParameter('allow');
        $decision = $violations ? $query->expr()->neq('decision', $allow) : $query->expr()->eq('decision', $allow);
        $result   = $query
            ->select(...self::DIMENSIONS)
            ->addSelectLiteral(
                $query->expr()->sum('hits', 'hits_sum'),
                $query->expr()->min('first_seen', 'first_seen_min'),
                $query->expr()->max('last_seen', 'last_seen_max'),
            )
            ->from(self::TABLE)
            ->where(
                $query->expr()->gte('bucket', $query->createNamedParameter($from, Connection::PARAM_INT)),
                $decision,
            )
            ->groupBy(...self::DIMENSIONS)
            ->orderBy('hits_sum', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery();
        $entries = [];
        foreach ($result->fetchAllAssociative() as $row) {
            $entries[] = new StatisticsEntry(
                0,
                $this->text($row['caller'] ?? null),
                $this->text($row['host'] ?? null),
                $this->text($row['host_mode'] ?? null),
                $this->text($row['scheme'] ?? null),
                $this->number($row['port'] ?? null),
                $this->text($row['guard_mode'] ?? null),
                $this->text($row['decision'] ?? null),
                $this->text($row['reason_code'] ?? null),
                $this->text($row['profile_id'] ?? null),
                $this->text($row['address_class'] ?? null),
                $this->number($row['hits_sum'] ?? null),
                $this->number($row['first_seen_min'] ?? null),
                $this->number($row['last_seen_max'] ?? null),
            );
        }

        return $entries;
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
            ->set(
                'first_seen',
                'CASE WHEN ' . $first . ' > ' . $seen($entry->firstSeen) . ' THEN ' . $seen($entry->firstSeen) . ' ELSE ' . $first . ' END',
                false,
            )
            ->set(
                'last_seen',
                'CASE WHEN ' . $last . ' < ' . $seen($entry->lastSeen) . ' THEN ' . $seen($entry->lastSeen) . ' ELSE ' . $last . ' END',
                false,
            )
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

        return $this->number($query
            ->count('*')
            ->from(self::TABLE)
            ->where($query->expr()->eq('bucket', $query->createNamedParameter($bucket, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne());
    }

    /** The table has no enable fields; the default record restrictions do not apply to it. */
    private function select(): QueryBuilder
    {
        $query = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $query->getRestrictions()->removeAll();

        return $query;
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) ? (string) $value : '');
    }

    private function number(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/^[0-9]{1,18}(?:\.0+)?$/D', $value) === 1 ? (int) $value : 0;
    }
}
