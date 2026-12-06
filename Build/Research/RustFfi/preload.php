<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi;

use FFI;
use RuntimeException;

/*
 * ADR-0020 research: opcache preload script that binds the prototype under an
 * FFI scope. While `ffi.enable` keeps its default `preload`, a web request
 * can use FFI only through code that was preloaded itself, such as the class
 * below. Used by web-sapi-probe.php only; the extension never preloads
 * native code.
 *
 * FFI::load() needs the scope and the library as `#define` lines in the
 * header, so a header with the absolute library path is written to a
 * temporary file that PHP removes again when it is closed.
 */

/**
 * Preloaded code may call the static FFI API; a request script may not.
 */
final class PreloadedBinding
{
    public static function scope(): FFI
    {
        return FFI::scope('nr_http_guard_research');
    }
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
