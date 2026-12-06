<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

use Netresearch\NrHttpGuard\Research\RustFfi\PreloadedBinding;

/*
 * ADR-0020 research: shows what a web request may do with FFI. Serve this
 * file with PHP's built-in web server (see README.md) and request it; it
 * reports whether FFI::cdef() and FFI::scope() are available and how long
 * they take. It is not part of the extension and must not be deployed.
 */

$library = getenv('HTTP_GUARD_NATIVE_LIBRARY') ?: __DIR__ . '/target/release/libhttp_guard_native.so';
$report  = [
    'php'           => PHP_VERSION,
    'sapi'          => PHP_SAPI,
    'ffi.enable'    => ini_get('ffi.enable'),
    'opcache'       => function_exists('opcache_get_status') && (opcache_get_status(false)['opcache_enabled'] ?? false) === true,
    'preloadScript' => ini_get('opcache.preload') ?: null,
    'ffiExtension'  => extension_loaded('ffi'),
];
$attempt = static function (callable $create): array {
    try {
        $started = hrtime(true);
        $ffi     = $create();
        $first   = hrtime(true) - $started;
        $version = $ffi->hg_abi_version();
        unset($ffi);
        $started = hrtime(true);
        for ($iteration = 0; $iteration < 200; ++$iteration) {
            $create();
        }

        return ['available' => true, 'abiVersion' => $version, 'first_ns' => $first, 'repeated_ns' => (hrtime(true) - $started) / 200];
    } catch (Throwable $failure) {
        return ['available' => false, 'error' => $failure::class . ': ' . $failure->getMessage()];
    }
};
if ($report['ffiExtension']) {
    $declarations         = (string) file_get_contents(__DIR__ . '/http_guard_native.h');
    $report['FFI::cdef']  = $attempt(static fn (): FFI => FFI::cdef($declarations, $library));
    $report['FFI::scope'] = $attempt(static fn (): FFI => FFI::scope('nr_http_guard_research'));
    $report['preloaded']  = class_exists(PreloadedBinding::class, false)
        ? $attempt(static fn (): FFI => PreloadedBinding::scope())
        : ['available' => false, 'error' => 'No preloaded binding; start the server with opcache.preload=preload.php'];
}
header('Content-Type: application/json');
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
