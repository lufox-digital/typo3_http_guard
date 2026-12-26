<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

// Infection ends only the process that it started. With some of its changes a child process of a test never ends, and
// each of those would take a whole CPU core for the rest of the run. Child processes inherit this limit in seconds. It is
// longer than the time that Infection gives a change, so it decides nothing about the result.
if (getenv('INFECTION') === '1' && getenv('TEST_TOKEN') !== false && function_exists('posix_setrlimit')) {
    posix_setrlimit(POSIX_RLIMIT_CPU, 30, 30);
}
$autoload = getenv('HTTP_GUARD_TEST_AUTOLOAD') ?: dirname(__DIR__) . '/.Build/vendor/autoload.php';
require $autoload;
spl_autoload_register(
    static function (string $class): void {
        $roots = [
            'Netresearch\NrHttpGuard\Tests\\' => __DIR__ . '/',
            'Netresearch\HttpGuard\Tests\\'   => __DIR__ . '/HttpGuard/',
            'Netresearch\NrHttpGuard\\'       => dirname(__DIR__) . '/Classes/',
            'Netresearch\HttpGuard\\'         => dirname(__DIR__) . '/Classes/HttpGuard/',
        ];
        foreach ($roots as $prefix => $root) {
            if (str_starts_with($class, $prefix)) {
                $path = $root . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($path)) {
                    require $path;
                }

                return;
            }
        }
    },
    prepend: true,
);
