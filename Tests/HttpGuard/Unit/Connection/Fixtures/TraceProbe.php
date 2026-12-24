<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures;

use RuntimeException;
use Throwable;

/**
 * Renders what an error handler or a logger prints of an error: its text and the calls of the code
 * under test with their arguments.
 */
final class TraceProbe
{
    /**
     * Turns the collection of call arguments on and returns the previous setting.
     *
     * A production php.ini turns it off. A trace then holds no argument at all, and a test that
     * looks for a secret in it passes whatever the code does. The control call proves that an
     * unmarked argument is collected.
     */
    public static function collectArguments(): string
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            (static fn (string $visible) => throw new RuntimeException('control'))('trace-control-value');
        } catch (RuntimeException $control) {
            if ($previous !== false && ($control->getTrace()[0]['args'] ?? null) === ['trace-control-value']) {
                return $previous;
            }
        }
        throw new RuntimeException('Call arguments are not collected: a trace test would prove nothing');
    }

    public static function restore(string $setting): void
    {
        ini_set('zend.exception_ignore_args', $setting);
    }

    /** The error and every error before it: class, message and the frames with their arguments. */
    public static function rendered(Throwable $error): string
    {
        $text = '';
        for ($current = $error; $current instanceof Throwable; $current = $current->getPrevious()) {
            $frames = self::frames($current);
            ob_start();
            var_dump($frames);
            $text .= $current::class . ': ' . $current->getMessage() . "\n" . ob_get_clean() . "\n" . print_r($frames, true) . "\n"
                . json_encode($frames, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        }

        return $text;
    }

    /**
     * The calls into the code under test and the native calls it makes. A call into a test, a
     * fixture or the test runner carries the arguments of the test itself and is left out.
     *
     * @return list<array<string,mixed>>
     */
    private static function frames(Throwable $error): array
    {
        return array_values(array_filter($error->getTrace(), static function (array $frame): bool {
            $class = $frame['class'] ?? '';
            if ($class !== '') {
                return !str_starts_with($class, 'PHPUnit\\') && !str_contains($class, '\\Tests\\');
            }
            $file = $frame['file'] ?? '';

            return !str_contains($file, '/Tests/') && !str_contains($file, '/vendor/');
        }));
    }
}
