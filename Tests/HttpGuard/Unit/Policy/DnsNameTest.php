<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use Netresearch\HttpGuard\{DnsName, PolicyException, TargetNormalizer};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DnsNameTest extends TestCase
{
    private const LABEL = 'a23456789-123456789-123456789-123456789-123456789-123456789-123';

    #[DataProvider('names')]
    public function testANameOfARecordIsReturnedInLowerCaseWithoutTheFinalDot(string $name, string $canonical): void
    {
        self::assertSame($canonical, DnsName::canonical($name));
        self::assertSame($canonical, DnsName::canonical($canonical));
    }

    public static function names(): iterable
    {
        foreach (['a', 'edge.example', '127.0.0.1.example', '0x7f.example', 'r1---sn-4g5e6nz7.example', 'xn--mnchen-3ya.example'] as $name) {
            yield $name => [$name, $name];
        }
        foreach (['_edge.provider.example', 'shop_eu.example', 'edge_', '-edge-.example'] as $name) {
            yield $name . ', not permitted in a URL' => [$name, $name];
        }
        yield 'upper case and final dot' => ['_Edge.Provider.EXAMPLE.', '_edge.provider.example'];
        yield 'label of 63 characters' => [self::LABEL . '.example', self::LABEL . '.example'];
        yield 'name of 253 characters' => [self::longName('a'), self::longName('a')];
        yield 'name of 253 characters and final dot' => [self::longName('a') . '.', self::longName('a')];
    }

    #[DataProvider('unusableNames')]
    public function testAnyOtherNameIsRefused(string $name): void
    {
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('resolution_unverified');
        DnsName::canonical($name);
    }

    public static function unusableNames(): iterable
    {
        yield 'root' => ['.'];
        yield 'label of 64 characters' => [self::LABEL . '4.example'];
        yield 'name of 254 characters' => [self::longName('ab')];
        foreach (['', '..', '.edge.example', 'edge..example', 'edge.example..', 'edge .example', "edge.example\n", "\0edge.example", '*.example', 'edge/.example', 'ädge.example', 'edge:80', '::1', '[::1]'] as $name) {
            yield json_encode($name, JSON_THROW_ON_ERROR) => [$name];
        }
        foreach (['127.0.0.1', '127.0.0.1.', '0x7F000001', '2130706433', '0x7f.1', '1.2.3'] as $name) {
            yield 'could be an address: ' . $name => [$name];
        }
    }

    /** The wider rule is only for names inside DNS records and the questions that follow from them. */
    #[DataProvider('namesThatNoUrlMayContain')]
    public function testTheHostOfAUrlKeepsTheStricterRule(string $name): void
    {
        self::assertSame($name, DnsName::canonical($name));
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('invalid_target');
        TargetNormalizer::host($name);
    }

    public static function namesThatNoUrlMayContain(): iterable
    {
        foreach (['_edge.provider.example', 'shop_eu.example', '-edge.example', 'edge-.example'] as $name) {
            yield $name => [$name];
        }
    }

    private static function longName(string $lastLabel): string
    {
        return implode('.', [self::LABEL, self::LABEL, self::LABEL, substr(self::LABEL, 0, 59), $lastLabel]);
    }
}
