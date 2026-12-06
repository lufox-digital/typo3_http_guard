<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi;

use FFI;
use FFI\CData;
use RuntimeException;

/*
 * ADR-0020 research: opcache preload script that binds the prototype under an
 * FFI scope. While `ffi.enable` keeps its default `preload`, a web request
 * can use FFI only through code that was preloaded itself, such as the class
 * below. Used by web-sapi-probe.php only; the extension never preloads
 * native code.
 *
 * The scope can be bound in two ways:
 *
 * - By this script with FFI::load(). That needs the scope and the library as
 *   `#define` lines in the header, so a header with the absolute library
 *   path is written to a temporary file that PHP removes again when it is
 *   closed. PHP refuses FFI::load() when `opcache.preload_user` names another
 *   user than the one PHP was started as, because the script then runs in a
 *   child process.
 * - By PHP at start-up with the `ffi.preload` directive and a header that
 *   carries the same two `#define` lines (see README.md). This script then
 *   only declares the class. This way also works with another preload user.
 */

/**
 * Preloaded code may use the FFI API; a request script may only call the C
 * functions of an object it was given and read or write C data it was given.
 * These two methods are all that request code needs to use the library; see
 * the section `requestCodeWithHelper` of web-sapi-probe.php. Every script of
 * the server that can reach this class gets the same access.
 */
final class PreloadedBinding
{
    public static function scope(): FFI
    {
        return FFI::scope('nr_http_guard_research');
    }

    /**
     * C data of a type declared in the scope, which request code cannot
     * create itself.
     */
    public static function data(string $type): CData
    {
        $data = self::scope()->new($type);
        if (!$data instanceof CData) {
            throw new RuntimeException('Cannot allocate C data.');
        }

        return $data;
    }
}

if ((string) ini_get('ffi.preload') !== '') {
    // PHP bound the scope at start-up.
    return;
}
$library = getenv('HTTP_GUARD_NATIVE_LIBRARY') ?: __DIR__ . '/target/release/libhttp_guard_native.so';
if (!is_file($library) || preg_match('/["\\\\\r\n]/', $library) === 1) {
    throw new RuntimeException('Native library not found or its path cannot be written into a header.');
}
$declarations = file_get_contents(__DIR__ . '/http_guard_native.h');
if ($declarations === false) {
    throw new RuntimeException('Cannot read the C declarations.');
}
$header = tmpfile();
if ($header === false) {
    throw new RuntimeException('Cannot create the scoped header.');
}
try {
    $path = stream_get_meta_data($header)['uri'] ?? null;
    if (!is_string($path) || fwrite($header, "#define FFI_SCOPE \"nr_http_guard_research\"\n#define FFI_LIB \"{$library}\"\n" . $declarations) === false || !fflush($header)) {
        throw new RuntimeException('Cannot write the scoped header.');
    }
    if (FFI::load($path) === null) {
        throw new RuntimeException('FFI::load() failed.');
    }
} finally {
    fclose($header);
}
