<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use Closure;
use Doctrine\DBAL\Types\StringType;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use RuntimeException;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\DriverMiddlewareService;
use TYPO3\CMS\Core\Database\Query\Expression\CompositeExpression;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\QueryRestrictionContainerInterface;
use TYPO3\CMS\Core\Database\Query\Restriction\QueryRestrictionInterface;
use TYPO3\CMS\Core\Database\Schema\Parser\Lexer;
use TYPO3\CMS\Core\Database\Schema\Parser\Parser;
use TYPO3\CMS\Core\Service\DependencyOrderingService;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The real Core connection pool and query builder on an in-memory SQLite database, composed
 * without the service container. The table is created from the shipped ext_tables.sql.
 * The connection records the text of its statements, see statements().
 * Record restrictions need the container on Core 14, so the builder gets its own restriction
 * container. It hides every row until the restrictions are removed: the statistics table has
 * no enable fields, and a reader that forgot to remove them would find nothing here.
 */
final class StatisticsDatabase extends ConnectionPool
{
    /** Columns of the statistics table in the order of ext_tables.sql; a unit test compares them. */
    public const COLUMNS = [
        'bucket',
        'key_hash',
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
        'hits',
        'first_seen',
        'last_seen',
    ];

    /** @var (Closure(int):void)|null called with the running number of each query builder request */
    public ?Closure $onQueryBuilder = null;
    public int $queryBuilders       = 0;

    /** True makes every request for a connection fail, as with a database that cannot be reached. */
    public bool $unavailable       = false;
    private mixed $originalGlobals = null;
    private bool $hadGlobals       = false;

    /**
     * @param bool $caseInsensitive gives every text column the collation NOCASE, so that SQLite
     *                              compares and groups text without regard to case, as MySQL and
     *                              MariaDB do with the collation of a TYPO3 installation
     */
    public static function create(bool $withTable = true, bool $caseInsensitive = false): self
    {
        $pool       = self::at(['driver' => 'pdo_sqlite', 'path' => ':memory:', 'charset' => 'utf8']);
        $connection = $pool->getConnectionForTable(StatisticsRepository::TABLE);
        if ($withTable) {
            // The shipped table definition, read by the Core schema parser as the database
            // analyser would read it.
            $definition = file_get_contents(dirname(__DIR__, 2) . '/ext_tables.sql');
            if ($definition === false) {
                throw new RuntimeException('ext_tables.sql is missing');
            }
            $tables = (new Parser(new Lexer()))->parse(trim((string) preg_replace('/^#.*$/m', '', $definition)));
            if (count($tables) !== 1 || $tables[0]->getName() !== StatisticsRepository::TABLE) {
                throw new RuntimeException('ext_tables.sql must define exactly the statistics table');
            }
            if ($caseInsensitive) {
                foreach ($tables[0]->getColumns() as $column) {
                    if ($column->getType() instanceof StringType) {
                        $column->setPlatformOption('collation', 'NOCASE');
                    }
                }
            }
            foreach ($connection->getDatabasePlatform()->getCreateTableSQL($tables[0]) as $statement) {
                $connection->executeStatement($statement);
            }
        }

        return $pool;
    }

    /**
     * The pool on a database that exists, for a process that has not started TYPO3.
     *
     * @param array<string,mixed> $settings the connection as TYPO3 configures it
     */
    public static function at(array $settings): self
    {
        $pool                       = new self();
        $pool->hadGlobals           = array_key_exists('TYPO3_CONF_VARS', $GLOBALS);
        $pool->originalGlobals      = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $configuration              = is_array($pool->originalGlobals) ? $pool->originalGlobals : [];
        $configuration['DB']        = ['Connections' => ['Default' => ['wrapperClass' => RecordingConnection::class] + $settings]];
        $configuration['SYS']       = (is_array($configuration['SYS'] ?? null) ? $configuration['SYS'] : []) + ['Objects' => []];
        $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
        $pool->resetConnections();
        GeneralUtility::addInstance(DriverMiddlewareService::class, new DriverMiddlewareService(new DependencyOrderingService()));

        return $pool;
    }

    public function getConnectionForTable(string $tableName): Connection
    {
        if ($this->unavailable) {
            throw new RuntimeException('database unavailable');
        }

        return parent::getConnectionForTable($tableName);
    }

    public function getQueryBuilderForTable(string $tableName): QueryBuilder
    {
        ++$this->queryBuilders;
        if ($this->onQueryBuilder instanceof Closure) {
            ($this->onQueryBuilder)($this->queryBuilders);
        }

        return new QueryBuilder(
            $this->getConnectionForTable($tableName),
            new class implements QueryRestrictionContainerInterface {
                private bool $removed = false;

                public function buildExpression(array $queriedTables, ExpressionBuilder $expressionBuilder): CompositeExpression
                {
                    return $this->removed ? $expressionBuilder->and() : $expressionBuilder->and('1 = 0');
                }

                public function removeAll(): static
                {
                    $this->removed = true;

                    return $this;
                }

                public function removeByType(string $restrictionType): static
                {
                    return $this;
                }

                public function add(QueryRestrictionInterface $restriction): static
                {
                    return $this;
                }
            },
        );
    }

    /** @return list<array<string,mixed>> every stored counter, ordered for stable assertions */
    public function rows(): array
    {
        return $this
            ->getConnectionForTable(StatisticsRepository::TABLE)
            ->executeQuery('SELECT * FROM ' . StatisticsRepository::TABLE . ' ORDER BY bucket, caller, host, decision, reason_code')
            ->fetchAllAssociative();
    }

    /**
     * The text of every statement sent to the database so far, in the order they were sent.
     * This includes the statements of the fixture itself, such as the one of rows().
     *
     * @return list<string>
     */
    public function statements(): array
    {
        $connection = $this->getConnectionForTable(StatisticsRepository::TABLE);
        if (!$connection instanceof RecordingConnection) {
            throw new RuntimeException('The fixture connection does not record its statements');
        }

        return $connection->statements;
    }

    /** Takes the table away for a while, as a schema update may do, or brings it back with its rows. */
    public function renameTable(bool $back): void
    {
        $names = [StatisticsRepository::TABLE, StatisticsRepository::TABLE . '_moved'];
        $this->getConnectionForTable(StatisticsRepository::TABLE)->executeStatement(vsprintf('ALTER TABLE %s RENAME TO %s', $back ? array_reverse($names) : $names));
    }

    /** Every query for a stored value fails from now on, as with a damaged file. The columns are still there. */
    public function damageTable(): void
    {
        $this->renameTable(false);
        $columns = array_map(static fn (string $column): string => 'abs(-9223372036854775808) AS ' . $column, self::COLUMNS);
        $this->getConnectionForTable(StatisticsRepository::TABLE)->executeStatement(sprintf('CREATE VIEW %1$s AS SELECT %2$s FROM %1$s_moved', StatisticsRepository::TABLE, implode(', ', $columns)));
    }

    public function dropTable(): void
    {
        $this->getConnectionForTable(StatisticsRepository::TABLE)->executeStatement('DROP TABLE ' . StatisticsRepository::TABLE);
    }

    public function close(): void
    {
        $this->resetConnections();
        if ($this->hadGlobals) {
            $GLOBALS['TYPO3_CONF_VARS'] = $this->originalGlobals;
        } else {
            unset($GLOBALS['TYPO3_CONF_VARS']);
        }
    }
}
