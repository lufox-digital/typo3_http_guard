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
 * they take, and which parts of the FFI API request code may use on a scope
 * that preloaded code handed out. It is not part of the extension and must
 * not be deployed.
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
    if ($report['preloaded']['available'] === true) {
        $outcome = static function (callable $operation): string {
            try {
                $operation();

                return 'allowed';
            } catch (Throwable $failure) {
                return $failure::class . ': ' . $failure->getMessage();
            }
        };
        $scope                 = PreloadedBinding::scope();
        $buffer                = PreloadedBinding::buffer();
        $report['requestCode'] = [
            'call a C function'           => $outcome(static fn (): int => $scope->hg_noop(7)),
            'read and write given C data' => $outcome(static function () use ($buffer): string {
                $buffer[0] = 'a';

                return $buffer[0];
            }),
            '$ffi->new()'   => $outcome(static fn (): mixed => $scope->new('size_t')),
            '$ffi->type()'  => $outcome(static fn (): mixed => $scope->type('size_t')),
            '$ffi->cast()'  => $outcome(static fn (): mixed => $scope->cast('int32_t', 1)),
            'FFI::addr()'   => $outcome(static fn (): mixed => FFI::addr($buffer)),
            'FFI::string()' => $outcome(static fn (): string => FFI::string($buffer, 4)),
            'FFI::sizeof()' => $outcome(static fn (): int => FFI::sizeof($buffer)),
        ];
    }
}
header('Content-Type: application/json');
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
