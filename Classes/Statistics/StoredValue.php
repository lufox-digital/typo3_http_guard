<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

/**
 * Reads column values as the database drivers return them. Text columns arrive as strings.
 * Integer columns and aggregates arrive as integers or, depending on the driver, as decimal
 * strings such as "12" or "12.0". Anything else counts as empty or zero.
 *
 * @internal
 */
final class StoredValue
{
    public static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    public static function number(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/^[0-9]{1,18}(?:\.0+)?$/D', $value) === 1 ? (int) $value : 0;
    }
}
