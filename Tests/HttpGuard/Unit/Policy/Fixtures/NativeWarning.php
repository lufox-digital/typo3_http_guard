<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy\Fixtures;

use LogicException;

/** Lets test code fail like a native function that raises a warning with a certain text. */
final class NativeWarning
{
    /**
     * Hands the warning to the current error handler, as PHP does. A call that fails for a file whose name contains the
     * text does not do that in every version: PHP 8.6 leaves file names out of its warnings.
     */
    public static function raise(string $text): false
    {
        $handler = set_error_handler(null);
        restore_error_handler();
        if ($handler === null) {
            throw new LogicException('No error handler receives the warning');
        }
        $handler(E_WARNING, $text, __FILE__, __LINE__);

        return false;
    }
}
