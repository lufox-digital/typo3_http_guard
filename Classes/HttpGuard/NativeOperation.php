<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use ErrorException;
use Throwable;

/** @internal Converts native warnings/notices into a fixed failure without leaking their text. */
final class NativeOperation
{
    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T|false
     */
    public static function attempt(callable $operation): mixed
    {
        // The marker exception is created only when a native warning occurs: an exception records
        // its call stack, which every successful operation would otherwise pay for.
        $state = new class {
            public ?ErrorException $warning = null;
        };
        /** @var (callable(int, string, string, int): mixed)|null $previous */
        $previous = null;
        $handler  = static function (int $severity, string $message, string $file, int $line) use ($state, &$previous): bool {
            if ($severity === E_WARNING || $severity === E_NOTICE) {
                throw $state->warning ??= new ErrorException('Native operation failed', 0, E_WARNING);
            }

            return $previous === null ? false : $previous($severity, $message, $file, $line) !== false;
        };
        $previous = set_error_handler($handler);
        try {
            return $operation();
        } catch (Throwable $failure) {
            $warning = $state->warning;
            if (!$warning instanceof ErrorException || $failure !== $warning && $failure->getPrevious() !== $warning) {
                throw $failure;
            }

            return false;
        } finally {
            restore_error_handler();
        }
    }
}
