<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\NrHttpGuard\Analysis\Period;
use PHPUnit\Framework\TestCase;

final class PeriodTest extends TestCase
{
    public function testAPeriodCoversWholeHourBucketsEndingWithTheCurrentHour(): void
    {
        $hour = 1_791_547_200;
        foreach ([[Period::Day, 24], [Period::Week, 168], [Period::Month, 720]] as [$period, $hours]) {
            self::assertSame($hours, $period->hours());
            foreach ([$hour, $hour + 1, $hour + 3599] as $now) {
                self::assertSame($hour - ($hours - 1) * 3600, $period->start($now), $period->value);
            }
            self::assertSame($hour - ($hours - 2) * 3600, $period->start($hour + 3600), $period->value);
        }
    }

    public function testInputIsMatchedExactly(): void
    {
        self::assertSame(Period::Day, Period::fromInput('24h'));
        self::assertSame(Period::Week, Period::fromInput('7d'));
        self::assertSame(Period::Month, Period::fromInput('30d'));
        foreach ([null, '', '7D', ' 7d', '30d ', 7, ['7d'], '24h; x'] as $input) {
            self::assertSame(Period::Day, Period::fromInput($input));
        }
    }
}
