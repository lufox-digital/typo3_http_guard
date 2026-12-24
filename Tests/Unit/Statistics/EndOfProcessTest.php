<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The other tests replace the scheduler of the recorder. Only a process that ends shows that a web
 * request stores its counters without anyone calling flush().
 */
#[CoversClass(DecisionRecorder::class)]
final class EndOfProcessTest extends TestCase
{
    public function testAProcessStoresItsCountersWhenItEnds(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/Fixtures/record-and-end.php') . ' 2>&1', $output, $status);
        $text = implode("\n", $output);
        self::assertSame(0, $status, $text);
        $rows = json_decode($text, true);
        self::assertIsArray($rows, $text);
        self::assertCount(1, $rows, $text);
        self::assertIsArray($rows[0]);
        self::assertSame(['demo', 'allow', 1], [$rows[0]['caller'], $rows[0]['decision'], (int) $rows[0]['hits']]);
    }

    /** Running out of memory again while storing would keep the shutdown functions after it from running. */
    public function testAProcessThatRanOutOfMemoryStoresNothing(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d log_errors=0 -d memory_limit=32M ' . escapeshellarg(dirname(__DIR__, 2) . '/Fixtures/record-and-end.php') . ' exhaust 2>&1', $output, $status);
        self::assertSame([255, ['[]']], [$status, $output]);
    }
}
