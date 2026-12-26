<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use Netresearch\NrHttpGuard\Statistics\StoredValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StoredValueTest extends TestCase
{
    #[DataProvider('texts')]
    public function testTextKeepsStringsAndNothingElse(mixed $value, string $expected): void
    {
        self::assertSame($expected, StoredValue::text($value));
    }

    /** @return iterable<string,array{mixed,string}> */
    public static function texts(): iterable
    {
        yield 'string' => ['news', 'news'];
        yield 'empty string' => ['', ''];
        yield 'numeric string stays text' => ['443', '443'];
        yield 'integer' => [443, ''];
        yield 'null' => [null, ''];
        yield 'float' => [1.5, ''];
        yield 'boolean' => [true, ''];
        yield 'array' => [['news'], ''];
    }

    #[DataProvider('numbers')]
    public function testNumberReadsIntegersAsTheDriversReturnThem(mixed $value, int $expected): void
    {
        self::assertSame($expected, StoredValue::number($value));
    }

    /** @return iterable<string,array{mixed,int}> */
    public static function numbers(): iterable
    {
        yield 'integer' => [42, 42];
        yield 'zero' => [0, 0];
        yield 'negative integer' => [-3, -3];
        yield 'decimal string' => ['42', 42];
        yield 'zero string' => ['0', 0];
        yield 'eighteen digits' => ['123456789012345678', 123456789012345678];
        yield 'nineteen digits' => ['1234567890123456789', 0];
        yield 'sum returned as decimal' => ['42.0', 42];
        yield 'sum returned with a longer scale' => ['42.000', 42];
        yield 'fraction' => ['42.5', 0];
        yield 'dot without scale' => ['42.', 0];
        yield 'negative string' => ['-42', 0];
        yield 'leading text' => ['x42', 0];
        yield 'trailing text' => ['42x', 0];
        yield 'trailing line break' => ["42\n", 0];
        yield 'leading space' => [' 42', 0];
        yield 'exponent' => ['4e2', 0];
        yield 'empty string' => ['', 0];
        yield 'null' => [null, 0];
        yield 'float' => [42.0, 0];
        yield 'boolean' => [true, 0];
        yield 'array' => [[42], 0];
    }
}
