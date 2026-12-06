<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Result;
use TYPO3\CMS\Core\Database\Connection;

/**
 * The Core connection, keeping the text of every statement it is asked to run. A test can
 * then tell which statements a piece of code sent, also those that need no query builder.
 */
final class RecordingConnection extends Connection
{
    /** @var list<string> */
    public array $statements = [];

    public function executeQuery(string $sql, array $params = [], array $types = [], ?QueryCacheProfile $qcp = null): Result
    {
        $this->statements[] = $sql;

        return parent::executeQuery($sql, $params, $types, $qcp);
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $this->statements[] = $sql;

        return parent::executeStatement($sql, $params, $types);
    }
}
