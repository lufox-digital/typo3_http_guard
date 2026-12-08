<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

use RuntimeException;

use function Netresearch\NrHttpGuard\Research\RustFfi\environment;
use function Netresearch\NrHttpGuard\Research\RustFfi\formatDuration;
use function Netresearch\NrHttpGuard\Research\RustFfi\options;
use function Netresearch\NrHttpGuard\Research\RustFfi\writeReport;

/*
 * ADR-0020 research: peak memory of the payload workloads.
 *
 * Every implementation runs once in a process of its own, so that the peaks
 * do not mix. The child loads the input, resets the peak counters, runs the
 * operation and keeps its result alive, then reports:
 *
 * - the peak resident set size of the process above the level before the
 *   operation (VmHWM from /proc/self/status): PHP's allocator, libxml2, the
 *   native library and the copies between them, all of it;
 * - the peak of PHP's own allocator above the level before the operation
 *   (memory_get_peak_usage()): the only part `memory_limit` sees.
 *
 * Usage: php measure-payload-memory.php [--library=PATH] [--report=PATH] [--series=NAME]
 *            [--extension=PATH] [--simdjson=PATH] [--only=json.decode,…] [size options]
 */

$root = dirname(__DIR__, 4);
require_once $root . '/Tests/bootstrap.php';
require_once dirname(__DIR__) . '/support.php';
require_once __DIR__ . '/payload-support.php';
require_once __DIR__ . '/workloads.php';
require_once __DIR__ . '/baselines.php';
require_once __DIR__ . '/PayloadNative.php';

$options = options($argv, [
    'library'         => __DIR__ . '/target/release/libhttp_guard_payload.so',
    'report'          => $root . '/.Build/reports/payload-memory.json',
    'series'          => 'adhoc',
    'extension'       => '',
    'simdjson'        => '',
    'only'            => 'json.decode,json.project,ter.rows,xliff.rows,csv.rows,csv.file-to-ndjson,rows.xml,html.extract',
    'json-objects'    => '15000',
    'project-objects' => '50000',
    'ter-versions'    => '32000',
    'xliff-units'     => '419428',
    'csv-rows'        => '200000',
    'xml-rows'        => '100000',
    'html-bytes'      => '1000000',
    'work-dir'        => sys_get_temp_dir(),
    'child'           => '',
    'variant'         => '',
    'input'           => '',
    'size'            => '0',
]);
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This research script runs on the command line only.\n");
    exit(2);
}
$library = (string) $options['library'];
if (!extension_loaded('ffi') || !is_file($library)) {
    fwrite(STDERR, "FFI is not loaded or the native library is missing: {$library}\n");
    exit(2);
}

/**
 * The implementations per workload. The argument is the input: a document,
 * a file path (csv.file-to-ndjson) or rows (rows.xml).
 *
 * @return array<string, array<string, callable(mixed): mixed>>
 */
$variants = static function (?PayloadNative $native): array {
    $inherit = 'extension@extensionkey,extension/downloadcounter';
    $plain   = JSON_PLAIN;
    $table   = [
        'json.decode' => [
            'php: json_decode() to arrays'           => static fn (string $json): mixed => json_decode($json, true, 512, JSON_THROW_ON_ERROR),
            'extension: simdjson_decode() to arrays' => static fn (string $json): mixed => simdjson_decode($json, true),
        ],
        'json.project' => [
            'php: json_decode() + array_map()'  => static fn (string $json): array => projectWithArrayMap($json, 'data'),
            'ffi: json_project + json_decode()' => static fn (string $json): mixed => json_decode($native?->jsonProject($json, ['id', 'title', 'price'], 'data') ?? '', true, 8, JSON_THROW_ON_ERROR),
        ],
        'ter.rows' => [
            'php: ext/xml SAX handlers'                => terRowsWithSax(...),
            'php: XMLReader'                           => terRowsWithXmlReader(...),
            'php: SimpleXML, whole document'           => terRowsWithSimpleXml(...),
            'php: SimpleXML JSON idiom + loop to rows' => terRowsWithIdiom(...),
            'ffi: xml_rows + json_decode()'            => static fn (string $xml): array => $native?->xmlRows($xml, 'version', $inherit) ?? [],
            'ffi: xml_rows, JSON text only'            => static fn (string $xml): string => $native?->xmlRowsJson($xml, 'version', $inherit) ?? '',
            'extension: rows as PHP arrays'            => static fn (string $xml): array => hgp_ext_xml_rows($xml, 'version', $inherit),
        ],
        'xliff.rows' => [
            'php: ext/xml SAX handlers'      => xliffRowsWithSax(...),
            'php: XMLReader'                 => xliffRowsWithXmlReader(...),
            'php: SimpleXML, whole document' => xliffRowsWithSimpleXml(...),
            'ffi: xml_rows + json_decode()'  => static fn (string $xml): array => $native?->xmlRows($xml, 'trans-unit') ?? [],
            'extension: rows as PHP arrays'  => static fn (string $xml): array => hgp_ext_xml_rows($xml, 'trans-unit', ''),
        ],
        'csv.rows' => [
            'php: fgetcsv() on php://memory' => static fn (string $csv): array => csvRowsFromString($csv),
            'ffi: csv_json + json_decode()'  => static fn (string $csv): mixed => json_decode($native?->csvJson($csv) ?? '', true, 8, JSON_THROW_ON_ERROR),
            'extension: rows as PHP arrays'  => static fn (string $csv): array => hgp_ext_csv_rows($csv, ','),
            // Added after the series of 2026-12-06 (report csv-pcre-memory.json).
            'php: one preg_match_all() over the text' => static fn (string $csv): array => csvRowsWithPcre($csv),
        ],
        'csv.file-to-ndjson' => [
            'php: fgetcsv() + fwrite() per record' => static fn (string $path): mixed => csvFileToNdjson($path, $path . '.php.ndjson'),
            'ffi: csv file to NDJSON file'         => static fn (string $path): mixed => $native?->csvFileToNdjson($path, $path . '.native.ndjson'),
        ],
        'rows.xml' => [
            'php: XMLWriter'                          => rowsToXmlWithXmlWriter(...),
            'php: DOMDocument'                        => rowsToXmlWithDom(...),
            'php: concatenation + htmlspecialchars()' => rowsToXmlWithConcatenation(...),
            'ffi: json_encode() + json_to_xml'        => static fn (array $rows): string => $native?->jsonToXml((string) json_encode($rows, $plain), 'rows', 'row') ?? '',
        ],
        'html.extract' => [
            'php: DOMDocument::loadHTML() + XPath' => htmlExtractWithDom(...),
            'ffi: html_extract + json_decode()'    => static fn (string $html): array => $native?->htmlExtract($html) ?? [],
        ],
    ];
    if (!function_exists('simdjson_decode')) {
        unset($table['json.decode']['extension: simdjson_decode() to arrays']);
    }
    if (!function_exists('hgp_ext_xml_rows')) {
        unset($table['ter.rows']['extension: rows as PHP arrays'], $table['xliff.rows']['extension: rows as PHP arrays'], $table['csv.rows']['extension: rows as PHP arrays']);
    }

    return $table;
};

/*
 * The child: one implementation, once.
 */
if ($options['child'] !== '') {
    $workload  = (string) $options['child'];
    $native    = PayloadNative::load($library, __DIR__ . '/http_guard_payload.h');
    $operation = $variants($native)[$workload][(string) $options['variant']] ?? null;
    if ($operation === null) {
        fwrite(STDERR, "Unknown implementation.\n");
        exit(2);
    }
    $input = match ($workload) {
        'csv.file-to-ndjson' => (string) $options['input'],
        'rows.xml'           => tableRows((int) $options['size']),
        default              => (string) file_get_contents((string) $options['input']),
    };
    gc_collect_cycles();
    $reset = resetPeakResidentSize();
    memory_reset_peak_usage();
    $before  = ['rss' => processMemoryKb('VmRSS'), 'php' => memory_get_usage()];
    $started = hrtime(true);
    $result  = $operation($input);
    $elapsed = hrtime(true) - $started;
    $after   = ['hwm' => processMemoryKb('VmHWM'), 'rss' => processMemoryKb('VmRSS'), 'php' => memory_get_usage(), 'phpPeak' => memory_get_peak_usage()];
    echo json_encode([
        'peakResetWorked'      => $reset,
        'residentBeforeKb'     => $before['rss'],
        'residentPeakKb'       => $after['hwm'],
        'residentPeakAboveKb'  => $after['hwm'] === null || $before['rss'] === null ? null : $after['hwm'] - $before['rss'],
        'residentAfterAboveKb' => $after['rss'] === null || $before['rss'] === null ? null : $after['rss'] - $before['rss'],
        'phpPeakAboveBytes'    => $after['phpPeak'] - $before['php'],
        'phpAfterAboveBytes'   => $after['php'] - $before['php'],
        'resultBytes'          => is_string($result) ? strlen($result) : null,
        'resultRows'           => is_array($result) && array_is_list($result) ? count($result) : null,
        'elapsed_ns'           => $elapsed,
    ], JSON_THROW_ON_ERROR), "\n";
    exit(0);
}

/*
 * The parent: inputs to files, then one child per implementation.
 */
$directory = scratchDirectory((string) $options['work-dir'], 'memory');
$sizes     = [
    'json.decode'        => [(int) $options['json-objects'], 'objects', static fn (int $size): string => productList($size)],
    'json.project'       => [(int) $options['project-objects'], 'objects', static fn (int $size): string => productList($size)],
    'ter.rows'           => [(int) $options['ter-versions'], 'versions', static fn (int $size): string => terIndex($size)],
    'xliff.rows'         => [(int) $options['xliff-units'], 'trans-units', static fn (int $size): string => xliff($size)],
    'csv.rows'           => [(int) $options['csv-rows'], 'records', static fn (int $size): string => csvTable($size)],
    'csv.file-to-ndjson' => [(int) $options['csv-rows'], 'records', static fn (int $size): string => csvTable($size)],
    'rows.xml'           => [(int) $options['xml-rows'], 'records', null],
    'html.extract'       => [(int) $options['html-bytes'], 'bytes requested', static fn (int $size): string => htmlPage($size)],
];
$flags = [];
foreach (['extension', 'simdjson'] as $name) {
    if ($options[$name] !== '') {
        $flags[] = '-d';
        $flags[] = 'extension=' . $options[$name];
    }
}
$environment = environment($root) + ['series' => (string) $options['series'], 'libxml' => LIBXML_DOTTED_VERSION, 'memoryLimit' => ini_get('memory_limit')];
$workloads   = [];
$failures    = 0;
// The parent may run without the extensions; the children decide what exists.
// Runs this PHP binary with the extension paths of the command line, each argument escaped.
// nosemgrep: php.lang.security.exec-use.exec-use
$available = (array) json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map(escapeshellarg(...), $flags)) . ' -r ' . escapeshellarg('echo json_encode([function_exists("simdjson_decode"), function_exists("hgp_ext_xml_rows")]);')), true);
foreach (explode(',', (string) $options['only']) as $workload) {
    if (!isset($sizes[$workload])) {
        continue;
    }
    [$size, $unit, $generator] = $sizes[$workload];
    $input                     = $directory . '/' . $workload . '.input';
    $inputBytes                = null;
    if ($generator !== null) {
        file_put_contents($input, $generator($size));
        $inputBytes = (int) filesize($input);
    }
    printf("%s, %s %s%s\n", $workload, number_format($size), $unit, $inputBytes === null ? '' : ', input ' . number_format($inputBytes) . ' bytes');
    $entry = ['name' => $workload, 'size' => $size, 'unit' => $unit, 'inputBytes' => $inputBytes, 'variants' => []];
    foreach (array_keys($variants(null)[$workload] + ($workload === 'json.decode' && ($available[0] ?? false) ? ['extension: simdjson_decode() to arrays' => true] : []) + (in_array($workload, ['ter.rows', 'xliff.rows', 'csv.rows'], true) && ($available[1] ?? false) ? ['extension: rows as PHP arrays' => true] : [])) as $variant) {
        $command = array_merge(['timeout', '900', PHP_BINARY], $flags, [__FILE__, '--library=' . $library, '--child=' . $workload, '--variant=' . $variant, '--input=' . $input, '--size=' . $size]);
        $output  = [];
        $status  = 0;
        // Runs this script again as a child under timeout(1) with the same PHP binary; every argument is escaped.
        // nosemgrep: php.lang.security.exec-use.exec-use
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $output, $status);
        $result = $status === 0 ? json_decode((string) end($output), true) : null;
        if (!is_array($result)) {
            ++$failures;
            $entry['variants'][$variant] = ['error' => shorten(implode(' ', $output), 300), 'status' => $status];
            printf("  %-44s FAILED (status %d): %s\n", $variant, $status, shorten(implode(' ', $output), 200));

            continue;
        }
        $entry['variants'][$variant] = $result;
        printf(
            "  %-44s process peak %9s MB above the start, PHP allocator peak %9s MB, kept %9s MB, one run %s\n",
            $variant,
            $result['residentPeakAboveKb'] === null ? 'n/a' : number_format($result['residentPeakAboveKb'] / 1024, 1),
            number_format($result['phpPeakAboveBytes'] / 1048576, 1),
            number_format($result['phpAfterAboveBytes'] / 1048576, 1),
            formatDuration((float) $result['elapsed_ns']),
        );
    }
    $workloads[] = $entry;
    foreach (glob($directory . '/*') ?: [] as $file) {
        removeScratchFile($file);
    }
    echo "\n";
}
rmdir($directory);
if ($workloads === []) {
    throw new RuntimeException('No workload selected.');
}
writeReport((string) $options['report'], [
    'environment' => $environment + ['loadAverageEnd' => sys_getloadavg()],
    'options'     => array_diff_key($options, ['library' => true, 'report' => true, 'work-dir' => true, 'child' => true, 'variant' => true, 'input' => true, 'size' => true, 'extension' => true, 'simdjson' => true]) + ['extensionLoaded' => (bool) ($available[1] ?? false), 'simdjsonLoaded' => (bool) ($available[0] ?? false)],
    'workloads'   => $workloads,
    'failures'    => $failures,
]);
exit($failures === 0 ? 0 : 1);
