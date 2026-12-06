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
 * ADR-0020 research: the bytes that cross the wire in each payload workload,
 * as they are and compressed with gzip (zlib level 6), and the CPU time of
 * decompressing them. The summary sets the transformation times beside the
 * time of the transfer. Nothing is sent over a network here: the transfer
 * time in the summary is computed from these sizes for an assumed bandwidth.
 *
 * The document that crosses the wire is the response for the readers (JSON,
 * extension index, XLIFF, CSV, HTML) and the request body for the writers
 * (JSON, NDJSON, XML, form bodies). The sizes are the defaults of
 * compare-payload.php.
 *
 * Usage: php measure-wire-sizes.php [--report=PATH] [--rounds=N]
 */

$root = dirname(__DIR__, 4);
require_once $root . '/Tests/bootstrap.php';
require_once dirname(__DIR__) . '/support.php';
require_once __DIR__ . '/payload-support.php';
require_once __DIR__ . '/workloads.php';
require_once __DIR__ . '/baselines.php';

$options = options($argv, [
    'report' => dirname(__DIR__) . '/measurements/payload-wire.json',
    'rounds' => '5',
]);
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This research script runs on the command line only.\n");
    exit(2);
}
$rounds = max(1, (int) $options['rounds']);

/**
 * The multipart body of the form workload: the 14 fields and a file of the
 * given size named label.pdf, as compare-payload.php builds it.
 */
function multipartDocument(int $size): string
{
    $directory = sys_get_temp_dir() . '/hgp-wire-' . getmypid();
    if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
        throw new RuntimeException('Cannot create the directory ' . $directory . '.');
    }
    $file = $directory . '/label.pdf';
    try {
        file_put_contents($file, attachment($size));

        return multipartByHand(formFields(0), $file, MULTIPART_BOUNDARY);
    } finally {
        if (is_file($file)) {
            unlink($file);
        }
        rmdir($directory);
    }
}

/** @var array<string, array{0: list<string>, 1: list<int>, 2: callable(int): string}> $documents */
$documents = [
    'json'       => [['json.decode', 'json.encode', 'json.one-value'], [15, 1500, 15000], static fn (int $size): string => productList($size)],
    'problem'    => [['json.decode', 'json.encode', 'json.one-value'], [0], static fn (int $size): string => problemDocument()],
    'project'    => [['json.project'], [5000, 50000], static fn (int $size): string => productList($size)],
    'ter'        => [['ter.rows', 'ter.core-rows', 'ter.import'], [3200, 32000], static fn (int $size): string => terIndex($size)],
    'xliff'      => [['xliff.rows'], [10000, 419428], static fn (int $size): string => xliff($size)],
    'csv'        => [['csv.rows', 'csv.import'], [10000, 200000], static fn (int $size): string => csvTable($size)],
    'ndjson'     => [['csv.ndjson', 'csv.file-to-ndjson'], [10000, 200000], static fn (int $size): string => csvToNdjson(csvTable($size))],
    'xml'        => [['rows.xml'], [10000, 100000], static fn (int $size): string => rowsToXmlWithXmlWriter(tableRows($size))],
    'urlencoded' => [['form.urlencoded'], [0, 1000], static fn (int $size): string => http_build_query(formFields($size), '', '&')],
    'multipart'  => [['form.multipart'], [1048576, 10485760], static fn (int $size): string => multipartDocument($size)],
    'html'       => [['html.extract'], [100000, 1000000], static fn (int $size): string => htmlPage($size)],
];

$entries = [];
foreach ($documents as $kind => [$workloads, $sizes, $generate]) {
    foreach ($sizes as $size) {
        $document   = $generate($size);
        $compressed = gzencode($document, 6);
        if ($compressed === false) {
            throw new RuntimeException('gzencode() failed.');
        }
        $timing = measureInterleaved([
            'gzdecode' => static function (int $iterations) use ($compressed): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    gzdecode($compressed);
                }
            },
        ], $rounds)['gzdecode'];
        $entry = [
            'document'      => $kind,
            'workloads'     => $workloads,
            'size'          => $size,
            'bytes'         => strlen($document),
            'gzipBytes'     => strlen($compressed),
            'gunzip_cpu_ns' => $timing['cpu_median_ns'],
            'gunzip_ns'     => $timing['median_ns'],
        ];
        $entries[] = $entry;
        printf(
            "%-11s %8s: %13s bytes, gzip %12s bytes (%5.1f %%), gunzip %s CPU\n",
            $kind,
            number_format($size),
            number_format($entry['bytes']),
            number_format($entry['gzipBytes']),
            100 * $entry['gzipBytes'] / max(1, $entry['bytes']),
            formatDuration((float) $entry['gunzip_cpu_ns']),
        );
        unset($document, $compressed);
    }
}

writeReport((string) $options['report'], [
    'environment' => environment($root) + ['zlib' => ZLIB_VERSION, 'gzipLevel' => 6, 'loadAverageEnd' => sys_getloadavg()],
    'documents'   => $entries,
]);
