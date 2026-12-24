<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use Psr\Log\AbstractLogger;
use Stringable;

/** Keeps the records of a test. */
final class MemoryLogger extends AbstractLogger
{
    /** @var list<array{mixed,string,array<array-key,mixed>}> level, message and context */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
    }
}
