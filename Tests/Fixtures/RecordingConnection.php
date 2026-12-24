<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Driver\PDO\Exception as PDOException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Result;
use RuntimeException;
use TYPO3\CMS\Core\Database\Connection;

/**
 * The Core connection, keeping the text of every statement it is asked to run. A test can
 * then tell which statements a piece of code sent, also those that need no query builder.
 */
final class RecordingConnection extends Connection
{
    /** @var list<string> */
    public array $statements = [];

    /** @var list<array{array<mixed>,array<mixed>}> the values of each writing statement and their types */
    public array $bound = [];

    /** A query whose SQL matches this pattern fails, as a statement the database rejects. */
    public ?string $failingQuery = null;

    private int $rejected = 0;

    /** So many of the next writing statements end in a deadlock, which rolls them back. */
    public int $deadlocks = 0;

    public function executeQuery(string $sql, array $params = [], array $types = [], ?QueryCacheProfile $qcp = null): Result
    {
        $this->statements[] = $sql;
        if ($this->failingQuery !== null && preg_match($this->failingQuery, $sql) === 1) {
            throw new RuntimeException(sprintf('Query %d was rejected.', ++$this->rejected));
        }

        return parent::executeQuery($sql, $params, $types, $qcp);
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $this->statements[] = $sql;
        $this->bound[]      = [$params, $types];
        if ($this->deadlocks > 0) {
            --$this->deadlocks;

            throw new DeadlockException(new PDOException('Deadlock found when trying to get lock'), null);
        }

        return parent::executeStatement($sql, $params, $types);
    }
}
