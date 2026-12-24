<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Client\Fixtures;

use Stringable;

/** Middleware as a framework puts it into a stack on its own. */
final class OuterMiddleware implements Stringable
{
    public function __invoke(callable $next): callable
    {
        return $next;
    }

    public function __toString(): string
    {
        return self::class;
    }
}
