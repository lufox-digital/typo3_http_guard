<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

use FFI;
use RuntimeException;

use function Netresearch\NrHttpGuard\Research\RustFfi\cpuTimeNs;
use function Netresearch\NrHttpGuard\Research\RustFfi\environment;
use function Netresearch\NrHttpGuard\Research\RustFfi\options;
use function Netresearch\NrHttpGuard\Research\RustFfi\writeReport;

/*
 * ADR-0020 research: what loading the payload library through FFI costs
 * once per process. compare-payload.php times FFI::cdef() and the ABI check
 * in a loop inside a process that has loaded the library already; that is a
 * further load. This script starts new PHP processes, and each times its
 * first FFI::cdef() with the ABI check, then 200 further ones one by one,
 * as the first prototype's ffi-first-load.php does for its library. It was
 * added after the series of 2026-12-06.
 *
 * Usage: php measure-first-load.php [--library=PATH] [--processes=N] [--report=PATH]
 */

$root = dirname(__DIR__, 4);
require_once $root . '/Tests/bootstrap.php';
require_once dirname(__DIR__) . '/support.php';

$options = options($argv, [
    'library'   => __DIR__ . '/target/release/libhttp_guard_payload.so',
    'processes' => '15',
    'report'    => $root . '/.Build/reports/payload-first-load.json',
    'child'     => false,
]);
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This research script runs on the command line only.\n");
    exit(2);
}
$library = (string) $options['library'];
$header  = __DIR__ . '/http_guard_payload.h';

if ($options['child'] === true) {
    $declarations = (string) file_get_contents($header);
    $startedCpu   = cpuTimeNs();
    $startedWall  = hrtime(true);
    FFI::cdef($declarations, $library)->hgp_abi_version();
    $firstWall   = hrtime(true) - $startedWall;
    $firstCpu    = cpuTimeNs() - $startedCpu;
    $cpuSamples  = [];
    $wallSamples = [];
    for ($call = 0; $call < 200; ++$call) {
        $startedCpu  = cpuTimeNs();
        $startedWall = hrtime(true);
        FFI::cdef($declarations, $library)->hgp_abi_version();
        $wallSamples[] = hrtime(true) - $startedWall;
        $cpuSamples[]  = cpuTimeNs() - $startedCpu;
    }
    sort($cpuSamples, SORT_NUMERIC);
    sort($wallSamples, SORT_NUMERIC);
    echo json_encode(['firstCpuNs' => $firstCpu, 'firstWallNs' => $firstWall, 'repeatedCpuNs' => $cpuSamples[100], 'repeatedWallNs' => $wallSamples[100]], JSON_THROW_ON_ERROR), "\n";
    exit(0);
}

$processes = [];
for ($process = 0; $process < max(1, (int) $options['processes']); ++$process) {
    $output = [];
    $status = 0;
    // Runs this PHP binary on this script with the library path of the command line, each argument escaped.
    // nosemgrep: php.lang.security.exec-use.exec-use
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child --library=' . escapeshellarg($library), $output, $status);
    $result = json_decode(implode('', $output), true);
    if ($status !== 0 || !is_array($result)) {
        throw new RuntimeException('A child process failed with status ' . $status . ': ' . implode("\n", $output));
    }
    $processes[] = $result;
    printf("process %2d: first load %4d µs CPU, %4d µs wall; further loads %4d µs CPU, %4d µs wall (medians)\n", $process + 1, intdiv((int) $result['firstCpuNs'], 1000), intdiv((int) $result['firstWallNs'], 1000), intdiv((int) $result['repeatedCpuNs'], 1000), intdiv((int) $result['repeatedWallNs'], 1000));
}
$column = static function (string $key) use ($processes): array {
    $values = array_map(static fn (array $process): int => (int) $process[$key], $processes);
    sort($values, SORT_NUMERIC);

    return ['median_ns' => $values[intdiv(count($values), 2)], 'min_ns' => $values[0], 'max_ns' => $values[count($values) - 1]];
};
$summary = ['firstCpu' => $column('firstCpuNs'), 'firstWall' => $column('firstWallNs'), 'repeatedCpu' => $column('repeatedCpuNs'), 'repeatedWall' => $column('repeatedWallNs')];
printf("first load: median %d µs CPU; further loads: median %d µs CPU\n", intdiv($summary['firstCpu']['median_ns'], 1000), intdiv($summary['repeatedCpu']['median_ns'], 1000));
writeReport((string) $options['report'], [
    'environment' => environment($root) + ['library' => ['bytes' => filesize($library), 'sha256' => hash_file('sha256', $library)], 'loadAverageEnd' => sys_getloadavg()],
    'processes'   => $processes,
    'summary'     => $summary,
]);
