<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

use FFI;
use GuzzleHttp\Psr7\MultipartStream;
use RuntimeException;
use Throwable;

use function Netresearch\NrHttpGuard\Research\RustFfi\environment;
use function Netresearch\NrHttpGuard\Research\RustFfi\formatDuration;
use function Netresearch\NrHttpGuard\Research\RustFfi\options;
use function Netresearch\NrHttpGuard\Research\RustFfi\writeReport;

/*
 * ADR-0020 research: payload work around outbound HTTP, PHP against a
 * native library behind FFI.
 *
 * For every workload the script first runs each implementation once and
 * compares its result with the native path; then it times all of them round
 * by round. After the workloads it runs small inputs on which the
 * implementations can disagree and lists every difference.
 *
 * Usage: php compare-payload.php [--library=PATH] [--report=PATH] [--series=NAME]
 *            [--only=json,project,ter,xliff,csv,rowsxml,form,html,call,edge] [--quick]
 *            [--skip-timings] [--keep-memory] [--rounds=N] [--wait-seconds=N] [--csv-pcre] [size options]
 *
 * --csv-pcre adds the CSV reader with one preg_match_all() (baselines.php)
 * to the CSV workloads. It was added after the series of 2026-12-06, which
 * ran without it; the series csv-pcre-1 to csv-pcre-3 ran with it.
 *
 * With `-d extension=…` for the PHP extension variant or simdjson, the
 * functions they provide are measured as well.
 */

$root = dirname(__DIR__, 4);
require_once $root . '/Tests/bootstrap.php';
require_once dirname(__DIR__) . '/support.php';
require_once __DIR__ . '/payload-support.php';
require_once __DIR__ . '/workloads.php';
require_once __DIR__ . '/baselines.php';
require_once __DIR__ . '/ter-core.php';
require_once __DIR__ . '/edge-cases.php';
require_once __DIR__ . '/PayloadNative.php';

$options = options($argv, [
    'library'         => __DIR__ . '/target/release/libhttp_guard_payload.so',
    'report'          => $root . '/.Build/reports/payload-research.json',
    'series'          => 'adhoc',
    'only'            => 'json,project,ter,xliff,csv,rowsxml,form,html,call,edge',
    'rounds'          => '7',
    'wait-seconds'    => '120',
    'json-objects'    => '15,1500,15000',
    'project-objects' => '5000,50000',
    'ter-versions'    => '3200,32000',
    'xliff-units'     => '10000,419428',
    'csv-rows'        => '10000,200000',
    'xml-rows'        => '10000,100000',
    'form-items'      => '0,1000',
    'multipart-bytes' => '1048576,10485760',
    'html-bytes'      => '100000,1000000',
    'call-bytes'      => '0,1024,1048576',
    'work-dir'        => sys_get_temp_dir(),
    'quick'           => false,
    'skip-timings'    => false,
    'keep-memory'     => false,
    'csv-pcre'        => false,
]);
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This research script runs on the command line only.\n");
    exit(2);
}
$library = (string) $options['library'];
$header  = __DIR__ . '/http_guard_payload.h';
if (!extension_loaded('ffi') || !is_file($library)) {
    fwrite(STDERR, "FFI is not loaded or the native library is missing: {$library}\nBuild it first: cargo build --release --locked\n");
    exit(2);
}
if ($options['quick'] === true) {
    $options = ['json-objects' => '15,150', 'project-objects' => '500', 'ter-versions' => '300', 'xliff-units' => '1000', 'csv-rows' => '1000', 'xml-rows' => '1000', 'form-items' => '0,100', 'multipart-bytes' => '65536', 'html-bytes' => '100000', 'call-bytes' => '0,1024'] + $options;
}
$only        = explode(',', (string) $options['only']);
$timed       = $options['skip-timings'] === false;
$rounds      = max(1, (int) $options['rounds']);
$plain       = JSON_PLAIN;
$hasExtRows  = function_exists('hgp_ext_xml_rows');
$hasSimdjson = function_exists('simdjson_decode');
$csvPcre     = $options['csv-pcre'] === true;

$quiet       = $timed ? waitForQuietMachine(3.0, 5, max(1, (int) $options['wait-seconds'])) : ['attempts' => 0, 'load' => null, 'quiet' => true];
$environment = environment($root) + [
    'library'           => ['bytes' => filesize($library), 'sha256' => hash_file('sha256', $library)],
    'headerSha256'      => hash_file('sha256', $header),
    'payloadSeed'       => PAYLOAD_SEED,
    'series'            => (string) $options['series'],
    'libxml'            => LIBXML_DOTTED_VERSION,
    'gcEnabled'         => gc_enabled(),
    'memoryLimit'       => ini_get('memory_limit'),
    'payloadExtension'  => $hasExtRows,
    'simdjson'          => $hasSimdjson ? (string) phpversion('simdjson') : null,
    'quietBeforeSeries' => $quiet,
    'memorySettled'     => $options['keep-memory'] === false,
    'mallocTrim'        => settleMemory($options['keep-memory'] === false),
];
printf(
    "PHP %s (%s), opcache %s, JIT %s, libxml2 %s, series %s\n%s, load average %s%s\n\n",
    $environment['php'],
    $environment['sapi'],
    $environment['opcacheEnabled'] ? 'on' : 'off',
    $environment['jit'] ? 'on' : 'off',
    LIBXML_DOTTED_VERSION,
    (string) $options['series'],
    (string) ($environment['cpu'] ?? 'unknown CPU'),
    is_array($environment['loadAverage']) ? sprintf('%.2f', $environment['loadAverage'][0]) : 'unknown',
    $quiet['quiet'] ? '' : ' (above 3 after five waits; measured anyway)',
);

/*
 * The cost of FFI::cdef() is measured before the adapter exists: every
 * iteration parses the declarations, loads the library and unloads it
 * again, as a web request without preloading would.
 */
$cdef = null;
if ($timed && in_array('call', $only, true)) {
    $declarations = (string) file_get_contents($header);
    $cdef         = measureInterleaved([
        'ffi: FFI::cdef() and ABI check' => static function (int $iterations) use ($declarations, $library): void {
            for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                FFI::cdef($declarations, $library)->hgp_abi_version();
            }
        },
    ], $rounds);
}
$native = PayloadNative::load($library, $header);

/** @var list<array<string, mixed>> $workloads */
$workloads = [];
$failures  = 0;

/**
 * Runs one workload: every implementation once for the comparison, then all
 * of them round by round.
 *
 * Each implementation is `[path, callable(): mixed, compare]`: `compare` is
 * true when the result must equal that of the first implementation, false
 * when it has another shape on purpose, or a callable that is applied to
 * both results before the comparison (documents that hold the same rows
 * without being the same bytes). `sameBytes` is recorded for two strings.
 *
 * @param array<string, array{0: string, 1: callable(): mixed, 2: bool|callable(mixed): mixed}> $implementations
 * @param array<string, callable(int): void>                                                    $loops           own loops for calls too short for a closure per iteration
 */
$run = static function (string $name, int $size, string $unit, int $inputBytes, array $implementations, array $loops = []) use (&$workloads, &$failures, $timed, $rounds): void {
    printf("%s, %s %s, input %s bytes\n", $name, number_format($size), $unit, number_format($inputBytes));
    $variants  = [];
    $reference = null;
    $first     = true;
    foreach ($implementations as $label => [$path, $implementation, $compare]) {
        $entry = ['path' => $path, 'equal' => null];
        try {
            $result = $implementation();
            if (is_string($result)) {
                $entry['outputBytes'] = strlen($result);
            }
            if ($first) {
                $reference      = $result;
                $entry['equal'] = true;
            } elseif ($compare !== false) {
                if (is_string($reference) && is_string($result)) {
                    $entry['sameBytes'] = $reference === $result;
                }
                $difference     = is_callable($compare) ? firstDifference($compare($reference), $compare($result)) : firstDifference($reference, $result);
                $entry['equal'] = $difference === null;
                if ($difference !== null) {
                    $entry['difference'] = $difference;
                    printf("  DIFFERENT  %s: %s\n", $label, $difference);
                }
            }
            unset($result);
        } catch (Throwable $failure) {
            $entry['equal'] = false;
            $entry['error'] = $failure::class . ': ' . shorten($failure->getMessage(), 200);
            printf("  FAILED     %s: %s\n", $label, $entry['error']);
            unset($implementations[$label]);
        }
        if ($first && $entry['equal'] !== true) {
            ++$failures;
        }
        $first            = false;
        $variants[$label] = $entry;
    }
    unset($reference);
    $load = ['start' => sys_getloadavg()];
    if ($timed) {
        $measured = [];
        foreach ($implementations as $label => [, $implementation]) {
            $measured[$label] = $loops[$label] ?? static function (int $iterations) use ($implementation): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    $implementation();
                }
            };
        }
        $effectiveRounds = $inputBytes > 10_000_000 ? min($rounds, 3) : $rounds;
        foreach (measureInterleaved($measured, $effectiveRounds) as $label => $timing) {
            $variants[$label] += $timing;
            printf(
                "  %-62s cpu %10s (min %s, max %s)  elapsed %s%s\n",
                $label,
                formatDuration($timing['cpu_median_ns']),
                formatDuration($timing['cpu_min_ns']),
                formatDuration($timing['cpu_max_ns']),
                formatDuration($timing['median_ns']),
                $variants[$label]['equal'] === false ? '  [result differs]' : '',
            );
        }
    }
    $load['end'] = sys_getloadavg();
    $workloads[] = ['name' => $name, 'size' => $size, 'unit' => $unit, 'inputBytes' => $inputBytes, 'load' => $load, 'variants' => $variants];
    echo "\n";
};

/*
 * JSON decode and encode: both are C code in PHP already, and FFI cannot
 * return a PHP array. The only native alternative is another extension.
 */
if (in_array('json', $only, true)) {
    $documents = ['problem document' => problemDocument()];
    foreach (sizeList((string) $options['json-objects']) as $objects) {
        $documents[$objects . ' objects'] = productList($objects);
    }
    foreach ($documents as $label => $json) {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $objects = (int) $label;
        $decode  = [
            'php: json_decode() to arrays'  => ['php', static fn (): mixed => json_decode($json, true, 512, JSON_THROW_ON_ERROR), true],
            'php: json_decode() to objects' => ['php', static fn (): mixed => json_decode($json, false, 512, JSON_THROW_ON_ERROR), false],
        ];
        $loops = [
            'php: json_decode() to arrays' => static function (int $iterations) use ($json): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                }
            },
            'php: json_decode() to objects' => static function (int $iterations) use ($json): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    json_decode($json, false, 512, JSON_THROW_ON_ERROR);
                }
            },
            'ffi: echo, no parsing (pass in, copy out)' => static function (int $iterations) use ($native, $json): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    $native->echo($json);
                }
            },
        ];
        $decode['ffi: echo, no parsing (pass in, copy out)'] = ['ffi', static fn (): string => $native->echo($json), false];
        if ($hasSimdjson) {
            $decode['extension: simdjson_decode() to arrays'] = ['extension', static fn (): mixed => simdjson_decode($json, true, 512), true];
            $loops['extension: simdjson_decode() to arrays']  = static function (int $iterations) use ($json): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    simdjson_decode($json, true, 512);
                }
            };
        }
        $run('json.decode', $objects, $objects === 0 ? 'problem document' : 'objects', strlen($json), $decode, $loops);
        $run('json.encode', $objects, $objects === 0 ? 'problem document' : 'objects', strlen($json), [
            'php: json_encode()' => ['php', static fn (): string => json_encode($decoded, $plain), true],
        ], [
            'php: json_encode()' => static function (int $iterations) use ($decoded, $plain): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    json_encode($decoded, $plain);
                }
            },
        ]);
        // One value of a document: decode everything, or let a parser skip the rest.
        $key = $objects === 0 ? ['status'] : ['meta', 'total'];
        $one = [
            'php: json_decode() and array access' => ['php', static function () use ($json, $key): mixed {
                $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                foreach ($key as $part) {
                    $value = $value[$part];
                }

                return $value;
            }, true],
        ];
        if ($hasSimdjson) {
            $pointer                                = implode('/', $key);
            $one['extension: simdjson_key_value()'] = ['extension', static fn (): mixed => simdjson_key_value($json, $pointer, true), true];
        }
        $run('json.one-value', $objects, $objects === 0 ? 'problem document' : 'objects', strlen($json), $one);
        unset($decoded);
    }
    unset($documents);
}

/*
 * Projection: three of thirty members of every object of a list response.
 */
if (in_array('project', $only, true)) {
    $fields = ['id', 'title', 'price'];
    foreach (sizeList((string) $options['project-objects']) as $objects) {
        $json = productList($objects);
        $run('json.project', $objects, 'objects', strlen($json), [
            'ffi: json_project + json_decode()'                  => ['ffi', static fn (): mixed => json_decode($native->jsonProject($json, $fields, 'data'), true, 8, JSON_THROW_ON_ERROR), true],
            'ffi: json_project, JSON text only'                  => ['ffi', static fn (): string => $native->jsonProject($json, $fields, 'data'), false],
            'php: json_decode() + array_map()'                   => ['php', static fn (): array => projectWithArrayMap($json, 'data'), true],
            'php: json_decode() + array_intersect_key()'         => ['php', static fn (): array => projectWithIntersect($json, 'data', $fields), true],
            'php: json_decode() + array_column() (column lists)' => ['php', static fn (): array => projectWithArrayColumn($json, 'data', $fields), static function (array $columns): array {
                if (array_is_list($columns)) {
                    return $columns;
                }
                $rows = [];
                foreach ($columns['id'] as $index => $id) {
                    $rows[] = ['id' => $id, 'title' => $columns['title'][$index], 'price' => $columns['price'][$index]];
                }

                return $rows;
            }],
        ]);
        unset($json);
    }
}

/*
 * The extension index: rows of strings, and the rows TYPO3 Core inserts.
 */
if (in_array('ter', $only, true)) {
    $inherit = 'extension@extensionkey,extension/downloadcounter';
    foreach (sizeList((string) $options['ter-versions']) as $versions) {
        $xml  = terIndex($versions);
        $rows = [
            'ffi: xml_rows + json_decode()'            => ['ffi', static fn (): array => $native->xmlRows($xml, 'version', $inherit), true],
            'ffi: xml_rows, JSON text only'            => ['ffi', static fn (): string => $native->xmlRowsJson($xml, 'version', $inherit), false],
            'php: ext/xml SAX handlers'                => ['php', static fn (): array => terRowsWithSax($xml), true],
            'php: XMLReader'                           => ['php', static fn (): array => terRowsWithXmlReader($xml), true],
            'php: XMLReader + SimpleXML per record'    => ['php', static fn (): array => terRowsWithXmlReaderAndSimpleXml($xml), true],
            'php: SimpleXML, whole document'           => ['php', static fn (): array => terRowsWithSimpleXml($xml), true],
            'php: SimpleXML JSON idiom + loop to rows' => ['php', static fn (): array => terRowsWithIdiom($xml), true],
            'php: SimpleXML JSON idiom (nested array)' => ['php', static fn (): array => xmlToArrayIdiom($xml), false],
        ];
        if ($hasExtRows) {
            $rows['extension: rows as PHP arrays'] = ['extension', static fn (): array => hgp_ext_xml_rows($xml, 'version', $inherit), true];
        }
        $run('ter.rows', $versions, 'versions', strlen($xml), $rows);
        $core = [
            'ffi: xml_rows + json_decode() + Core conversions' => ['ffi', static function () use ($native, $xml, $inherit): array {
                $rows = [];
                foreach ($native->xmlRows($xml, 'version', $inherit) as $fields) {
                    $row = CoreIndexReader::rowFromStrings($fields);
                    if ($row !== null) {
                        $rows[] = $row;
                    }
                }

                return $rows;
            }, true],
            'php: port of Core\'s ExtensionXmlParser (SAX)' => ['php', static fn (): array => (new CoreIndexReader())->rows($xml), true],
        ];
        if ($hasExtRows) {
            $core['extension: rows as PHP arrays + Core conversions'] = ['extension', static function () use ($xml, $inherit): array {
                $rows = [];
                foreach (hgp_ext_xml_rows($xml, 'version', $inherit) as $fields) {
                    $row = CoreIndexReader::rowFromStrings($fields);
                    if ($row !== null) {
                        $rows[] = $row;
                    }
                }

                return $rows;
            }, true];
        }
        $run('ter.core-rows', $versions, 'versions', strlen($xml), $core);
        unset($xml);
    }
}

/*
 * XLIFF 1.2: identifier, source and target of every trans-unit.
 */
if (in_array('xliff', $only, true)) {
    foreach (sizeList((string) $options['xliff-units']) as $units) {
        $xml  = xliff($units);
        $rows = [
            'ffi: xml_rows + json_decode()'            => ['ffi', static fn (): array => $native->xmlRows($xml, 'trans-unit'), true],
            'ffi: xml_rows, JSON text only'            => ['ffi', static fn (): string => $native->xmlRowsJson($xml, 'trans-unit'), false],
            'php: ext/xml SAX handlers'                => ['php', static fn (): array => xliffRowsWithSax($xml), true],
            'php: XMLReader'                           => ['php', static fn (): array => xliffRowsWithXmlReader($xml), true],
            'php: SimpleXML, whole document'           => ['php', static fn (): array => xliffRowsWithSimpleXml($xml), true],
            'php: SimpleXML JSON idiom + loop to rows' => ['php', static fn (): array => xliffRowsWithIdiom($xml), true],
        ];
        if ($hasExtRows) {
            $rows['extension: rows as PHP arrays'] = ['extension', static fn (): array => hgp_ext_xml_rows($xml, 'trans-unit', ''), true];
        }
        $run('xliff.rows', $units, 'trans-units', strlen($xml), $rows);
        unset($xml);
    }
}

/*
 * CSV: to PHP rows, to NDJSON in memory, and from file to file.
 */
if (in_array('csv', $only, true)) {
    $directory = scratchDirectory((string) $options['work-dir'], 'payload');
    foreach (sizeList((string) $options['csv-rows']) as $records) {
        $csv  = csvTable($records);
        $rows = [
            'ffi: csv_json + json_decode()'                     => ['ffi', static fn (): mixed => json_decode($native->csvJson($csv), true, 8, JSON_THROW_ON_ERROR), true],
            'ffi: csv_json, JSON text only'                     => ['ffi', static fn (): string => $native->csvJson($csv), false],
            "php: fgetcsv() on php://memory, escape ''"         => ['php', static fn (): array => csvRowsFromString($csv), true],
            'php: fgetcsv() on php://memory, default escape'    => ['php', static fn (): array => csvRowsFromString($csv, ',', null), true],
            "php: explode() + str_getcsv() per line, escape ''" => ['php', static fn (): array => csvRowsWithStrGetcsv($csv), true],
        ];
        if ($hasExtRows) {
            $rows['extension: rows as PHP arrays'] = ['extension', static fn (): array => hgp_ext_csv_rows($csv, ','), true];
        }
        if ($csvPcre) {
            $rows['php: one preg_match_all() over the text'] = ['php', static fn (): array => csvRowsWithPcre($csv), true];
        }
        $run('csv.rows', $records, 'records', strlen($csv), $rows);
        $ndjson = [
            'ffi: csv_json to NDJSON'                   => ['ffi', static fn (): string => $native->csvJson($csv, ',', PayloadNative::CSV_NDJSON), true],
            'php: fgetcsv() + json_encode() per record' => ['php', static fn (): string => csvToNdjson($csv), true],
        ];
        if ($csvPcre) {
            $ndjson['php: preg_match_all() + json_encode() per record'] = ['php', static fn (): string => csvToNdjsonWithPcre($csv), true];
        }
        $run('csv.ndjson', $records, 'records', strlen($csv), $ndjson);
        $source = $directory . '/input.csv';
        file_put_contents($source, $csv);
        $bytes = strlen($csv);
        unset($csv);
        $files = [
            'ffi: csv file to NDJSON file' => ['ffi', static function () use ($native, $source, $directory): array {
                $native->csvFileToNdjson($source, $directory . '/native.ndjson');

                return ['rows' => $native->rows(), 'sha256' => hash_file('sha256', $directory . '/native.ndjson')];
            }, true],
            'php: fgetcsv() + fwrite() per record' => ['php', static function () use ($source, $directory): array {
                $done = csvFileToNdjson($source, $directory . '/php.ndjson');

                return ['rows' => $done['rows'], 'sha256' => hash_file('sha256', $directory . '/php.ndjson')];
            }, true],
        ];
        $fileLoops = [
            'ffi: csv file to NDJSON file' => static function (int $iterations) use ($native, $source, $directory): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    $native->csvFileToNdjson($source, $directory . '/native.ndjson');
                }
            },
            'php: fgetcsv() + fwrite() per record' => static function (int $iterations) use ($source, $directory): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    csvFileToNdjson($source, $directory . '/php.ndjson');
                }
            },
        ];
        if ($csvPcre) {
            // Not constant memory: the whole file and all its fields are in memory at once.
            $pcreFile = static function () use ($source, $directory): int {
                $ndjson = csvToNdjsonWithPcre((string) file_get_contents($source));
                if (file_put_contents($directory . '/pcre.ndjson', $ndjson) !== strlen($ndjson)) {
                    throw new RuntimeException('Cannot write the target file.');
                }

                return substr_count($ndjson, "\n");
            };
            $files['php: file_get_contents() + preg_match_all(), one write']     = ['php', static fn (): array => ['rows' => $pcreFile(), 'sha256' => hash_file('sha256', $directory . '/pcre.ndjson')], true];
            $fileLoops['php: file_get_contents() + preg_match_all(), one write'] = static function (int $iterations) use ($pcreFile): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    $pcreFile();
                }
            };
        }
        $run('csv.file-to-ndjson', $records, 'records', $bytes, $files, $fileLoops);
    }
    removeScratchDirectory($directory);
}

/*
 * Rows to an XML document. The native path has to encode the rows as JSON
 * first; that is part of its time.
 */
if (in_array('rowsxml', $only, true)) {
    foreach (sizeList((string) $options['xml-rows']) as $records) {
        $rows = tableRows($records);
        $json = json_encode($rows, $plain);
        $run('rows.xml', $records, 'records', strlen($json), [
            'ffi: json_encode() + json_to_xml'            => ['ffi', static fn (): string => $native->jsonToXml(json_encode($rows, $plain), 'rows', 'row'), true],
            'php: XMLWriter'                              => ['php', static fn (): string => rowsToXmlWithXmlWriter($rows), true],
            'php: concatenation + htmlspecialchars()'     => ['php', static fn (): string => rowsToXmlWithConcatenation($rows), xmlDocumentRows(...)],
            'php: DOMDocument'                            => ['php', static fn (): string => rowsToXmlWithDom($rows), xmlDocumentRows(...)],
            'ffi: json_to_xml from JSON text that exists' => ['ffi', static fn (): string => $native->jsonToXml($json, 'rows', 'row'), true],
        ]);
        unset($rows, $json);
    }
}

/*
 * Form bodies of requests: application/x-www-form-urlencoded and
 * multipart/form-data. PHP builds the first with http_build_query(), which
 * is C, and the second by copying the parts; the library has neither, and
 * an FFI path would first have to pass the data in. The FFI rows are that
 * floor: the data passed in and a result of about the same size copied out,
 * with no encoding at all.
 */
if (in_array('form', $only, true)) {
    foreach (sizeList((string) $options['form-items']) as $items) {
        $fields = formFields($items);
        $run('form.urlencoded', $items, 'line items', strlen(http_build_query($fields, '', '&')), [
            'php: http_build_query()'                => ['php', static fn (): string => http_build_query($fields, '', '&'), true],
            'php: urlencode() per field + implode()' => ['php', static fn (): string => formUrlencodedByHand($fields), true],
            'ffi floor: json_encode() + echo'        => ['ffi', static fn (): string => $native->echo(json_encode($fields, $plain)), false],
        ]);
        unset($fields);
    }
    $directory = scratchDirectory((string) $options['work-dir'], 'form');
    foreach (sizeList((string) $options['multipart-bytes']) as $bytes) {
        $fields     = formFields(0);
        $attachment = attachment($bytes);
        $file       = $directory . '/label.pdf';
        file_put_contents($file, $attachment);
        $run('form.multipart', $bytes, 'bytes attached', $bytes, [
            'php: Guzzle MultipartStream with the file, read to a string' => ['php', static fn (): string => (string) new MultipartStream(multipartElements($fields, $file), MULTIPART_BOUNDARY), true],
            'php: concatenation with file_get_contents()'                 => ['php', static fn (): string => multipartByHand($fields, $file, MULTIPART_BOUNDARY), true],
            'ffi floor: echo of the attachment'                           => ['ffi', static fn (): string => $native->echo($attachment), false],
            'floor: one copy of the attachment in PHP'                    => ['floor', static fn (): string => $attachment . "\r\n", false],
        ]);
        unset($attachment);
        removeScratchFile($file);
    }
    rmdir($directory);
}

/*
 * HTML: title, link targets and visible text length.
 */
if (in_array('html', $only, true)) {
    foreach (sizeList((string) $options['html-bytes']) as $bytes) {
        $html = htmlPage($bytes);
        $run('html.extract', $bytes, 'bytes requested', strlen($html), [
            'ffi: html_extract + json_decode()'       => ['ffi', static fn (): array => $native->htmlExtract($html), true],
            'php: DOMDocument::loadHTML() + XPath'    => ['php', static fn (): array => htmlExtractWithDom($html), true],
            'php: regular expressions + strip_tags()' => ['php', static fn (): array => htmlExtractWithRegex($html), true],
        ]);
        unset($html);
    }
}

/*
 * The boundary itself.
 */
if (in_array('call', $only, true)) {
    $noop = new class {
        public function noop(): void {}
    };
    foreach (sizeList((string) $options['call-bytes']) as $bytes) {
        mt_srand(PAYLOAD_SEED + 7);
        $input = $bytes === 0 ? '' : substr(str_repeat(words(200) . "\n", intdiv($bytes, 1000) + 1), 0, $bytes);
        $run('call', $bytes, 'bytes', $bytes, [
            'ffi: echo (copy in the library, copy to a PHP string)' => ['ffi', static fn (): string => $native->echo($input), true],
            'ffi: echo through a caller buffer (one copy more)'     => ['ffi', static fn (): string => $native->echoThroughBuffer($input), true],
            'ffi: length (pass the string, read nothing)'           => ['ffi', static fn (): int => $native->length($input), false],
            'ffi: checksum (read every byte in place)'              => ['ffi', static fn (): int => $native->checksum($input), false],
            'ffi: noop'                                             => ['ffi', static function () use ($native): null {
                $native->noop();

                return null;
            }, false],
            'php: empty method call' => ['php', static function () use ($noop): null {
                $noop->noop();

                return null;
            }, false],
            'php: empty loop' => ['php', static fn (): null => null, false],
        ], [
            'ffi: echo (copy in the library, copy to a PHP string)' => static function (int $iterations) use ($native, $input): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    $native->echo($input);
                }
            },
            'ffi: echo through a caller buffer (one copy more)' => static function (int $iterations) use ($native, $input): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    $native->echoThroughBuffer($input);
                }
            },
            'ffi: length (pass the string, read nothing)' => static function (int $iterations) use ($native, $input): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    $native->length($input);
                }
            },
            'ffi: checksum (read every byte in place)' => static function (int $iterations) use ($native, $input): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    $native->checksum($input);
                }
            },
            'ffi: noop' => static function (int $iterations) use ($native): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    $native->noop();
                }
            },
            'php: empty method call' => static function (int $iterations) use ($noop): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    $noop->noop();
                }
            },
            'php: empty loop' => static function (int $iterations): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                }
            },
        ]);
    }
}

/*
 * Inputs on which the implementations can disagree.
 */
$edgeCases = [];
if (in_array('edge', $only, true)) {
    $previous  = libxml_use_internal_errors(true);
    $edgeCases = [...xmlEdgeCases($native), ...csvEdgeCases($native), ...jsonEdgeCases($native), ...rowsToXmlEdgeCases($native), ...htmlEdgeCases($native)];
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $differing = array_filter($edgeCases, static fn (array $case): bool => $case['differing'] !== []);
    printf("Edge cases: %d, of which %d with a difference to the native path\n", count($edgeCases), count($differing));
    foreach ($differing as $case) {
        printf("  [%s] %s\n", $case['domain'], $case['case']);
        foreach ($case['outcomes'] as $implementation => $outcome) {
            printf("      %-40s %s\n", $implementation . (in_array($implementation, $case['differing'], true) ? ' *' : ''), $outcome);
        }
    }
    echo "\n";
}

$alive = $native->resultsAlive();
if ($alive !== 0) {
    printf("The library still holds %d results: the adapter leaked.\n", $alive);
    ++$failures;
}

/*
 * Derived figures: for every workload the fastest PHP implementation with
 * an equal result, and the native implementations against it, in CPU time.
 */
$summary = [];
foreach ($workloads as $workload) {
    $best = null;
    foreach ($workload['variants'] as $label => $variant) {
        if ($variant['path'] === 'php' && $variant['equal'] === true && isset($variant['cpu_median_ns']) && ($best === null || $variant['cpu_median_ns'] < $workload['variants'][$best]['cpu_median_ns'])) {
            $best = $label;
        }
    }
    if ($best === null) {
        continue;
    }
    $entry = ['workload' => $workload['name'], 'size' => $workload['size'], 'bestPhp' => $best, 'bestPhp_cpu_median_ns' => $workload['variants'][$best]['cpu_median_ns'], 'against' => []];
    foreach ($workload['variants'] as $label => $variant) {
        if ($variant['path'] !== 'php' && isset($variant['cpu_median_ns'])) {
            $entry['against'][$label] = [
                'cpu_median_ns' => $variant['cpu_median_ns'],
                'speedup'       => $workload['variants'][$best]['cpu_median_ns'] / $variant['cpu_median_ns'],
                'equal'         => $variant['equal'],
            ];
        }
    }
    $summary[] = $entry;
}
if ($summary !== []) {
    echo "Fastest PHP implementation with an equal result, and the other paths against it (median CPU time, factor above 1 = faster than PHP):\n";
    foreach ($summary as $entry) {
        printf("  %s (%s): %s, %s\n", $entry['workload'], number_format($entry['size']), $entry['bestPhp'], formatDuration($entry['bestPhp_cpu_median_ns']));
        foreach ($entry['against'] as $label => $against) {
            printf("      %-58s %12s  x %.2f%s\n", $label, formatDuration($against['cpu_median_ns']), $against['speedup'], $against['equal'] === null ? '  (other result shape)' : '');
        }
    }
}

writeReport((string) $options['report'], [
    'environment' => $environment + ['loadAverageEnd' => sys_getloadavg()],
    'options'     => array_diff_key($options, ['library' => true, 'report' => true, 'work-dir' => true]),
    'cdef'        => $cdef,
    'workloads'   => $workloads,
    'summary'     => $summary,
    'edgeCases'   => $edgeCases,
    'failures'    => $failures,
]);
exit($failures === 0 ? 0 : 1);
