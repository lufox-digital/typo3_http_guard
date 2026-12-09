<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi;

/*
 * ADR-0020 research: a child process of measure-like-for-like.php. It times
 * the first NativeKernel::loadAndRelease() of a process that has not loaded
 * the library before: read and parse the declarations, load the library,
 * check the ABI version, allocate the buffers of an adapter and release all
 * of it. A web request without preloading pays that. Then it times 200
 * further calls one by one; compare-native.php times these as `cdef+abi`.
 * It writes the CPU time of the process (getrusage) and the wall time of the
 * first call and the medians of the further calls as JSON, in nanoseconds.
 *
 * Usage: php ffi-first-load.php [--library=PATH]
 */

require_once dirname(__DIR__, 3) . '/Tests/bootstrap.php';
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/NativeKernel.php';

$options = options($argv, ['library' => __DIR__ . '/target/release/libhttp_guard_native.so']);
$library = (string) $options['library'];
$header  = __DIR__ . '/http_guard_native.h';

$startedCpu  = cpuTimeNs();
$startedWall = hrtime(true);
NativeKernel::loadAndRelease($library, $header);
$firstWall = hrtime(true) - $startedWall;
$firstCpu  = cpuTimeNs() - $startedCpu;

$cpuSamples  = [];
$wallSamples = [];
for ($call = 0; $call < 200; ++$call) {
    $startedCpu  = cpuTimeNs();
    $startedWall = hrtime(true);
    NativeKernel::loadAndRelease($library, $header);
    $wallSamples[] = hrtime(true) - $startedWall;
    $cpuSamples[]  = cpuTimeNs() - $startedCpu;
}
sort($cpuSamples, SORT_NUMERIC);
sort($wallSamples, SORT_NUMERIC);

echo json_encode([
    'firstCpuNs'     => $firstCpu,
    'firstWallNs'    => $firstWall,
    'repeatedCpuNs'  => $cpuSamples[100],
    'repeatedWallNs' => $wallSamples[100],
], JSON_THROW_ON_ERROR), "\n";
