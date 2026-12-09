<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

use PDO;
use RuntimeException;

use function Netresearch\NrHttpGuard\Research\RustFfi\environment;
use function Netresearch\NrHttpGuard\Research\RustFfi\formatDuration;
use function Netresearch\NrHttpGuard\Research\RustFfi\options;
use function Netresearch\NrHttpGuard\Research\RustFfi\writeReport;

/*
 * ADR-0020 research: which part of an import is parsing, and which part is
 * the database?
 *
 * Two imports are run completely in PHP and with the parsing moved behind
 * FFI (and, when loaded, into the PHP extension variant): the extension
 * index as TYPO3 Core imports it, and a CSV file into a table of ten
 * columns. The database is SQLite through pdo_sqlite, in memory and as a
 * file; no MySQL or MariaDB server exists on this machine. Rows are written
 * with multi-row INSERT statements of 50 rows, the chunk size of Core's
 * importer, either inside one transaction or with one implicit transaction
 * per statement, which is what Core's importer does.
 *
 * Every import is timed as a whole; the time inside PDO calls is summed
 * separately. What is left is parsing, row building and parameter lists:
 * the only part that native parsing can shorten.
 *
 * Usage: php measure-db-share.php [--library=PATH] [--report=PATH] [--series=NAME]
 *            [--rounds=N] [--wait-seconds=N] [--ter-versions=A,B] [--csv-rows=A,B]
 *            [--work-dir=PATH] [--csv-pcre]
 *
 * --csv-pcre adds a fourth path to the CSV import: the reader with one
 * preg_match_all() (baselines.php), added after the series of 2026-12-06.
 * Use --ter-versions=none to run the CSV import alone.
 */

$root = dirname(__DIR__, 4);
require_once $root . '/Tests/bootstrap.php';
require_once dirname(__DIR__) . '/support.php';
require_once __DIR__ . '/payload-support.php';
require_once __DIR__ . '/workloads.php';
require_once __DIR__ . '/baselines.php';
require_once __DIR__ . '/ter-core.php';
require_once __DIR__ . '/PayloadNative.php';

const EXTENSION_TABLE = 'tx_extensionmanager_domain_model_extension';
const PRODUCT_TABLE   = 'tx_research_product';
const PRODUCT_COLUMNS = ['id', 'sku', 'name', 'description', 'price', 'stock', 'category', 'updated', 'email', 'comment'];
/** TYPO3 reports 999 bind parameters for SQLite; Core marks current versions in chunks of that minus ten. */
const MARK_CHUNK = 989;

/**
 * Collects rows and writes them with one multi-row INSERT per chunk. A
 * statement is prepared for every chunk, as Doctrine DBAL's
 * executeStatement() does for the chunks of a bulk insert. Without a
 * database the rows are only counted.
 */
final class ChunkWriter
{
    public int $databaseNs = 0;

    public int $databaseCpuNs = 0;

    public int $rows = 0;

    /** @var list<int|string|null> */
    private array $parameters = [];

    private int $pending = 0;

    private readonly string $head;

    private readonly string $tuple;

    /**
     * @param list<string> $columns
     */
    public function __construct(private readonly ?PDO $database, string $table, array $columns, private readonly int $rowsPerChunk)
    {
        $this->head  = 'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES ';
        $this->tuple = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
    }

    /**
     * @param list<int|string|null> $row
     */
    public function add(array $row): void
    {
        if ($this->database === null) {
            ++$this->rows;

            return;
        }
        array_push($this->parameters, ...$row);
        if (++$this->pending === $this->rowsPerChunk) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->database === null || $this->pending === 0) {
            return;
        }
        $cpu       = cpuTimeNs();
        $started   = hrtime(true);
        $statement = $this->database->prepare($this->head . implode(', ', array_fill(0, $this->pending, $this->tuple)));
        $statement->execute($this->parameters);
        $this->databaseNs += hrtime(true) - $started;
        $this->databaseCpuNs += cpuTimeNs() - $cpu;
        $this->rows += $this->pending;
        $this->parameters = [];
        $this->pending    = 0;
    }
}

/**
 * Core's table for the extension index with its five indexes, and the
 * product table of the CSV import, in SQLite's types.
 */
function createSchema(PDO $database): void
{
    $table = EXTENSION_TABLE;
    foreach ([
        "CREATE TABLE {$table} (
            uid INTEGER PRIMARY KEY AUTOINCREMENT, pid INTEGER NOT NULL DEFAULT 0,
            extension_key TEXT NOT NULL DEFAULT '', remote TEXT NOT NULL DEFAULT 'ter', version TEXT NOT NULL DEFAULT '',
            alldownloadcounter INTEGER NOT NULL DEFAULT 0, downloadcounter INTEGER NOT NULL DEFAULT 0,
            title TEXT NOT NULL DEFAULT '', serialized_dependencies TEXT, author_name TEXT NOT NULL DEFAULT '',
            author_email TEXT NOT NULL DEFAULT '', ownerusername TEXT NOT NULL DEFAULT '', md5hash TEXT NOT NULL DEFAULT '',
            artifact_sha256 TEXT NOT NULL DEFAULT '', authorcompany TEXT NOT NULL DEFAULT '',
            integer_version INTEGER NOT NULL DEFAULT 0, lastreviewedversion INTEGER NOT NULL DEFAULT 0,
            documentation_link TEXT, distribution_image TEXT, distribution_welcome_image TEXT, description TEXT,
            state INTEGER NOT NULL DEFAULT 0, category INTEGER NOT NULL DEFAULT 0, last_updated INTEGER NOT NULL DEFAULT 0,
            update_comment TEXT, current_version INTEGER NOT NULL DEFAULT 0, review_state INTEGER NOT NULL DEFAULT 0,
            composer_name TEXT NOT NULL DEFAULT ''
        )",
        "CREATE INDEX index_extrepo ON {$table} (extension_key, remote)",
        "CREATE INDEX index_versionrepo ON {$table} (integer_version, remote, extension_key)",
        "CREATE INDEX index_currentversions ON {$table} (current_version, review_state)",
        "CREATE INDEX composer_name ON {$table} (composer_name)",
        "CREATE UNIQUE INDEX versionextrepo ON {$table} (extension_key, version, remote)",
        'CREATE TABLE ' . PRODUCT_TABLE . " (
            id INTEGER PRIMARY KEY, sku TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '', description TEXT,
            price TEXT NOT NULL DEFAULT '0.00', stock INTEGER NOT NULL DEFAULT 0, category TEXT NOT NULL DEFAULT '',
            updated TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', comment TEXT
        )",
        'CREATE UNIQUE INDEX product_sku ON ' . PRODUCT_TABLE . ' (sku)',
        'CREATE INDEX product_category ON ' . PRODUCT_TABLE . ' (category)',
    ] as $statement) {
        $database->exec($statement);
    }
}

/**
 * What Core does after the import: the row with the highest version of
 * every extension becomes the current one.
 */
function markCurrentVersions(PDO $database): int
{
    $table  = EXTENSION_TABLE;
    $result = $database->query(
        "SELECT a.uid FROM {$table} a LEFT JOIN {$table} b"
        . ' ON a.remote = b.remote AND a.extension_key = b.extension_key AND a.integer_version < b.integer_version'
        . " WHERE a.remote = 'ter' AND b.extension_key IS NULL ORDER BY a.uid",
    );
    $uids = $result === false ? [] : $result->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_chunk($uids, MARK_CHUNK) as $chunk) {
        $database->prepare("UPDATE {$table} SET current_version = 1 WHERE uid IN (" . implode(', ', array_fill(0, count($chunk), '?')) . ')')->execute($chunk);
    }

    return count($uids);
}

/**
 * SHA-256 over all rows of a table in primary key order.
 */
function tableDigest(PDO $database, string $table, string $key): string
{
    $context = hash_init('sha256');
    $result  = $database->query("SELECT * FROM {$table} ORDER BY {$key}");
    if ($result === false) {
        throw new RuntimeException('Cannot read the table.');
    }
    while (($row = $result->fetch(PDO::FETCH_NUM)) !== false) {
        hash_update($context, json_encode($row, JSON_THROW_ON_ERROR) . "\n");
    }

    return hash_final($context);
}

/**
 * File system type of the mount that holds `$path`.
 */
function filesystemOf(string $path): ?string
{
    $best  = null;
    $type  = null;
    $real  = realpath($path);
    $lines = @file('/proc/self/mounts', FILE_IGNORE_NEW_LINES);
    if ($real === false || !is_array($lines)) {
        return null;
    }
    foreach ($lines as $line) {
        $fields = explode(' ', $line);
        $mount  = $fields[1] ?? '';
        if ($mount !== '' && str_starts_with($real . '/', rtrim($mount, '/') . '/') && ($best === null || strlen($mount) > strlen($best))) {
            $best = $mount;
            $type = $fields[2] ?? null;
        }
    }

    return $type;
}

/**
 * @param list<int> $values
 *
 * @return array{median_ns: int, min_ns: int, max_ns: int}
 */
function spread(array $values): array
{
    sort($values, SORT_NUMERIC);

    return ['median_ns' => $values[intdiv(count($values), 2)], 'min_ns' => $values[0], 'max_ns' => $values[count($values) - 1]];
}

$options = options($argv, [
    'library'      => __DIR__ . '/target/release/libhttp_guard_payload.so',
    'report'       => $root . '/.Build/reports/payload-db-share.json',
    'series'       => 'adhoc',
    'rounds'       => '5',
    'wait-seconds' => '120',
    'ter-versions' => '3200,32000',
    'csv-rows'     => '10000,200000',
    'work-dir'     => sys_get_temp_dir(),
    'csv-pcre'     => false,
]);
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This research script runs on the command line only.\n");
    exit(2);
}
$library = (string) $options['library'];
if (!extension_loaded('ffi') || !extension_loaded('pdo_sqlite') || !is_file($library)) {
    fwrite(STDERR, "FFI or pdo_sqlite is not loaded, or the native library is missing: {$library}\n");
    exit(2);
}
$native       = PayloadNative::load($library, __DIR__ . '/http_guard_payload.h');
$hasExt       = function_exists('hgp_ext_xml_rows');
$rounds       = max(1, (int) $options['rounds']);
$directory    = scratchDirectory((string) $options['work-dir'], 'db');
$databaseFile = $directory . '/import.sqlite';

$quiet       = waitForQuietMachine(3.0, 5, max(1, (int) $options['wait-seconds']));
$probe       = new PDO('sqlite:' . $databaseFile);
$environment = environment($root) + [
    'series'            => (string) $options['series'],
    'libxml'            => LIBXML_DOTTED_VERSION,
    'payloadExtension'  => $hasExt,
    'quietBeforeSeries' => $quiet,
    'mallocTrim'        => settleMemory(),
    'sqlite'            => [
        'version'     => $probe->query('SELECT sqlite_version()')->fetchColumn(),
        'journalMode' => $probe->query('PRAGMA journal_mode')->fetchColumn(),
        'synchronous' => $probe->query('PRAGMA synchronous')->fetchColumn(),
        'fileSystem'  => filesystemOf($directory),
    ],
];
unset($probe);
printf(
    "PHP %s, opcache %s, JIT %s, SQLite %s (journal %s, synchronous %s, file system %s), series %s, load average %s%s\n\n",
    $environment['php'],
    $environment['opcacheEnabled'] ? 'on' : 'off',
    $environment['jit'] ? 'on' : 'off',
    $environment['sqlite']['version'],
    $environment['sqlite']['journalMode'],
    $environment['sqlite']['synchronous'],
    $environment['sqlite']['fileSystem'] ?? 'unknown',
    (string) $options['series'],
    is_array($environment['loadAverage']) ? sprintf('%.2f', $environment['loadAverage'][0]) : 'unknown',
    $quiet['quiet'] ? '' : ' (above 3 after five waits; measured anyway)',
);

/**
 * Runs one import: `$feed` parses and hands rows to the writer.
 *
 * @param 'none'|'memory'|'file'|'file-autocommit' $target
 * @param callable(ChunkWriter): void              $feed
 * @param list<string>                             $columns
 *
 * Elapsed time and CPU time are taken for the whole import and for the
 * time inside PDO calls. Elapsed time holds the waits of SQLite for the
 * disk, which CPU time does not.
 *
 * @return array{total: int, database: int, rest: int, insert: int, mark: int, commit: int, cpuTotal: int, cpuDatabase: int, cpuRest: int, rows: int, digest: string|null}
 */
$import = static function (string $target, callable $feed, string $table, array $columns, bool $mark, bool $digest) use ($databaseFile): array {
    $database = null;
    if ($target !== 'none') {
        foreach ([$databaseFile, $databaseFile . '-journal'] as $file) {
            removeScratchFile($file);
        }
        $database = new PDO('sqlite:' . ($target === 'memory' ? ':memory:' : $databaseFile), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        createSchema($database);
    }
    $writer      = new ChunkWriter($database, $table, $columns, CoreIndexReader::ROWS_PER_CHUNK);
    $transaction = $target === 'memory' || $target === 'file';
    $other       = 0;
    $markNs      = 0;
    $commitNs    = 0;
    $otherCpu    = 0;
    $cpuStarted  = cpuTimeNs();
    $started     = hrtime(true);
    if ($database !== null) {
        if ($transaction) {
            $database->beginTransaction();
        }
        // Core removes the rows of the remote before it imports.
        $database->exec("DELETE FROM {$table}" . ($mark ? " WHERE remote = 'ter'" : ''));
        $other    = hrtime(true) - $started;
        $otherCpu = cpuTimeNs() - $cpuStarted;
    }
    $feed($writer);
    $writer->flush();
    if ($database !== null) {
        if ($mark) {
            $markCpu     = cpuTimeNs();
            $markStarted = hrtime(true);
            markCurrentVersions($database);
            $markNs = hrtime(true) - $markStarted;
            $otherCpu += cpuTimeNs() - $markCpu;
        }
        if ($transaction) {
            $commitCpu     = cpuTimeNs();
            $commitStarted = hrtime(true);
            $database->commit();
            $commitNs = hrtime(true) - $commitStarted;
            $otherCpu += cpuTimeNs() - $commitCpu;
        }
    }
    $total     = hrtime(true) - $started;
    $cpuTotal  = cpuTimeNs() - $cpuStarted;
    $inside    = $writer->databaseNs + $other + $markNs + $commitNs;
    $cpuInside = $writer->databaseCpuNs + $otherCpu;
    $summary   = $digest && $database !== null ? tableDigest($database, $table, $mark ? 'uid' : 'id') : null;
    $database  = null;

    return [
        'total'    => $total, 'database' => $inside, 'rest' => $total - $inside, 'insert' => $writer->databaseNs, 'mark' => $markNs, 'commit' => $commitNs,
        'cpuTotal' => $cpuTotal, 'cpuDatabase' => $cpuInside, 'cpuRest' => $cpuTotal - $cpuInside,
        'rows'     => $writer->rows, 'digest' => $summary,
    ];
};

/**
 * Runs every parse path against every target, round by round.
 *
 * @param array<string, callable(ChunkWriter): void> $feeds
 * @param list<string>                               $columns
 *
 * @return array<string, mixed>
 */
$series = static function (string $name, int $size, string $unit, int $inputBytes, array $feeds, string $table, array $columns, bool $mark) use ($import, $rounds): array {
    printf("%s, %s %s, input %s bytes\n", $name, number_format($size), $unit, number_format($inputBytes));
    $effective = $inputBytes > 10_000_000 ? min($rounds, 3) : $rounds;
    $targets   = ['none', 'memory', 'file', 'file-autocommit'];
    $samples   = [];
    $digests   = [];
    $rows      = [];
    $load      = ['start' => sys_getloadavg()];
    foreach ($feeds as $path => $feed) {
        $outcome        = $import('memory', $feed, $table, $columns, $mark, true);
        $digests[$path] = $outcome['digest'];
        $rows[$path]    = $outcome['rows'];
    }
    for ($round = 0; $round < $effective; ++$round) {
        foreach ($targets as $target) {
            foreach ($feeds as $path => $feed) {
                settleMemory();
                $outcome = $import($target, $feed, $table, $columns, $mark, false);
                foreach (['total', 'database', 'rest', 'insert', 'mark', 'commit', 'cpuTotal', 'cpuDatabase', 'cpuRest'] as $part) {
                    $samples[$target][$path][$part][] = $outcome[$part];
                }
            }
        }
    }
    $load['end'] = sys_getloadavg();
    $pipelines   = [];
    foreach ($samples as $target => $paths) {
        foreach ($paths as $path => $parts) {
            $pipelines[$target][$path] = array_map(spread(...), $parts);
            $entry                     = $pipelines[$target][$path];
            printf(
                "  %-16s %-10s elapsed %10s (min %s, max %s)   database %10s   rest %10s (%4.1f %%)   cpu %10s, rest %10s\n",
                $target,
                $path,
                formatDuration($entry['total']['median_ns']),
                formatDuration($entry['total']['min_ns']),
                formatDuration($entry['total']['max_ns']),
                formatDuration($entry['database']['median_ns']),
                formatDuration($entry['rest']['median_ns']),
                100 * $entry['rest']['median_ns'] / $entry['total']['median_ns'],
                formatDuration($entry['cpuTotal']['median_ns']),
                formatDuration($entry['cpuRest']['median_ns']),
            );
        }
    }
    /*
     * Amdahl: p is the part of the PHP import outside PDO calls, s the
     * factor by which the native path shortens that part.
     */
    $derived = [];
    foreach (['memory', 'file', 'file-autocommit'] as $target) {
        $php   = $pipelines[$target]['php'];
        $share = $php['rest']['median_ns'] / $php['total']['median_ns'];
        foreach (array_keys($feeds) as $path) {
            if ($path === 'php') {
                continue;
            }
            $other                   = $pipelines[$target][$path];
            $factor                  = $php['rest']['median_ns'] / $other['rest']['median_ns'];
            $derived[$target][$path] = [
                'shareOutsideDatabase'    => $share,
                'speedupOutside'          => $factor,
                'predictedOverall'        => 1 / ((1 - $share) + $share / $factor),
                'measuredOverall'         => $php['total']['median_ns'] / $other['total']['median_ns'],
                'boundOverall'            => 1 / (1 - $share),
                'cpuShareOutsideDatabase' => $php['cpuRest']['median_ns'] / $php['cpuTotal']['median_ns'],
                'cpuSpeedupOutside'       => $php['cpuRest']['median_ns'] / $other['cpuRest']['median_ns'],
                'cpuMeasuredOverall'      => $php['cpuTotal']['median_ns'] / $other['cpuTotal']['median_ns'],
            ];
            printf(
                "  %-16s %-10s outside the database %4.1f %% of the PHP import; that part x %.2f; whole import x %.2f measured, x %.2f by Amdahl, at most x %.2f\n",
                $target,
                $path,
                100 * $share,
                $factor,
                $derived[$target][$path]['measuredOverall'],
                $derived[$target][$path]['predictedOverall'],
                $derived[$target][$path]['boundOverall'],
            );
        }
    }
    $same = count(array_unique($digests)) === 1;
    printf("  rows written: %s; tables of all parse paths %s\n\n", number_format($rows['php']), $same ? 'identical' : 'DIFFERENT');

    return [
        'name'          => $name, 'size' => $size, 'unit' => $unit, 'inputBytes' => $inputBytes, 'rounds' => $effective, 'rowsWritten' => $rows,
        'tablesEqual'   => $same, 'tableSha256' => $digests, 'load' => $load, 'pipelines' => $pipelines, 'derived' => $derived,
        'rowsPerChunk'  => CoreIndexReader::ROWS_PER_CHUNK,
        'columnsPerRow' => count($columns),
    ];
};

$imports  = [];
$failures = 0;

/*
 * The extension index as Core imports it: 25 columns, five indexes, rows of
 * 50, and afterwards the query that marks the current versions.
 */
$inherit = 'extension@extensionkey,extension/downloadcounter';
foreach (sizeList((string) $options['ter-versions']) as $versions) {
    $xml   = terIndex($versions);
    $feeds = [
        'php' => static function (ChunkWriter $writer) use ($xml): void {
            (new CoreIndexReader())->read($xml, $writer->add(...));
        },
        'ffi' => static function (ChunkWriter $writer) use ($native, $xml, $inherit): void {
            foreach ($native->xmlRows($xml, 'version', $inherit) as $fields) {
                $row = CoreIndexReader::rowFromStrings($fields);
                if ($row !== null) {
                    $writer->add($row);
                }
            }
        },
    ];
    if ($hasExt) {
        $feeds['extension'] = static function (ChunkWriter $writer) use ($xml, $inherit): void {
            foreach (hgp_ext_xml_rows($xml, 'version', $inherit) as $fields) {
                $row = CoreIndexReader::rowFromStrings($fields);
                if ($row !== null) {
                    $writer->add($row);
                }
            }
        };
    }
    $entry = $series('ter.import', $versions, 'versions', strlen($xml), $feeds, EXTENSION_TABLE, CoreIndexReader::COLUMNS, true);
    $failures += $entry['tablesEqual'] ? 0 : 1;
    $imports[] = $entry;
    unset($xml, $feeds);
}

/*
 * A CSV file into a table of ten columns with a primary key, one unique and
 * one plain index. All paths start from the file.
 */
foreach (sizeList((string) $options['csv-rows']) as $records) {
    $source = $directory . '/table.csv';
    file_put_contents($source, csvTable($records));
    $feeds = [
        'php' => static function (ChunkWriter $writer) use ($source): void {
            $stream = fopen($source, 'rb');
            if ($stream === false || fgetcsv($stream, null, ',', '"', '') !== PRODUCT_COLUMNS) {
                throw new RuntimeException('Unexpected CSV header.');
            }
            while (($fields = fgetcsv($stream, null, ',', '"', '')) !== false) {
                if ($fields !== [null]) {
                    $writer->add($fields);
                }
            }
            fclose($stream);
        },
        'ffi' => static function (ChunkWriter $writer) use ($native, $source): void {
            /** @var list<array<string, string>> $rows */
            $rows = json_decode($native->csvJson((string) file_get_contents($source)), true, 8, JSON_THROW_ON_ERROR);
            foreach ($rows as $row) {
                $writer->add(array_values($row));
            }
        },
    ];
    if ($hasExt) {
        $feeds['extension'] = static function (ChunkWriter $writer) use ($source): void {
            foreach (hgp_ext_csv_rows((string) file_get_contents($source), ',') as $row) {
                $writer->add(array_values($row));
            }
        };
    }
    if ($options['csv-pcre'] === true) {
        $feeds['pcre'] = static function (ChunkWriter $writer) use ($source): void {
            [$header, $records] = csvRecordsWithPcre((string) file_get_contents($source));
            if ($header !== PRODUCT_COLUMNS) {
                throw new RuntimeException('Unexpected CSV header.');
            }
            foreach ($records as $record) {
                $writer->add($record);
            }
        };
    }
    clearstatcache();
    $entry = $series('csv.import', $records, 'records', (int) filesize($source), $feeds, PRODUCT_TABLE, PRODUCT_COLUMNS, false);
    $failures += $entry['tablesEqual'] ? 0 : 1;
    $imports[] = $entry;
    removeScratchFile($source);
}

removeScratchDirectory($directory);

writeReport((string) $options['report'], [
    'environment' => $environment + ['loadAverageEnd' => sys_getloadavg()],
    'options'     => array_diff_key($options, ['library' => true, 'report' => true, 'work-dir' => true]),
    'imports'     => $imports,
    'failures'    => $failures,
]);
exit($failures === 0 ? 0 : 1);
