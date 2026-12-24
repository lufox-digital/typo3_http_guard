<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Analysis\Reason;
use Netresearch\NrHttpGuard\Tests\Fixtures\AddressClasses;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReasonTest extends TestCase
{
    #[DataProvider('addresses')]
    public function testTheAddressClassTellsForbiddenAddressesApart(string $class, string $reason): void
    {
        $entry = Entries::violation(Reason::CODE_ADDRESS, true, $class);
        self::assertSame($reason, Reason::of($entry));
        self::assertSame('address_forbidden', Reason::code($reason));
    }

    /** @return iterable<string,array{string,string}> */
    public static function addresses(): iterable
    {
        yield 'cloud metadata address' => ['metadata_hard_deny', 'address_forbidden.metadata'];

        yield 'platform address of a cloud provider' => ['platform_hard_deny', 'address_forbidden.metadata'];

        yield 'answer with addresses of several classes' => ['mixed', 'address_forbidden.mixed'];

        yield 'loopback' => ['loopback', 'address_forbidden.local'];

        yield 'unspecified address, which reaches the local host' => ['unspecified_or_this_network', 'address_forbidden.local'];

        yield 'link-local' => ['link_local', 'address_forbidden.internal'];

        yield 'private IPv4' => ['private_ipv4', 'address_forbidden.internal'];

        yield 'unique local IPv6' => ['unique_local_ipv6', 'address_forbidden.internal'];

        yield 'carrier-grade NAT' => ['shared_cgnat', 'address_forbidden.internal'];

        yield 'documentation range' => ['documentation', 'address_forbidden.other'];

        yield 'a class that this version does not know' => ['new_class', 'address_forbidden.other'];
    }

    /** A class that the rules no longer name would lose its level without any other sign. */
    public function testTheAddressClassesAreThoseOfTheGuard(): void
    {
        $told = array_column(array_filter(iterator_to_array(self::addresses()), static fn (array $row): bool => $row[1] !== Reason::ADDRESS_OTHER), 0);
        self::assertCount(9, $told);
        self::assertSame([], array_diff($told, AddressClasses::all()));
        foreach (AddressClasses::all() as $class) {
            self::assertSame(in_array($class, $told, true), Reason::of(Entries::violation(Reason::CODE_ADDRESS, true, $class)) !== Reason::ADDRESS_OTHER, $class);
        }
    }

    public function testEveryOtherReasonIsTheReasonCodeItself(): void
    {
        self::assertSame('', Reason::of(Entries::entry()));
        self::assertSame('', Reason::code(''));
        // The address class of another violation does not make it a forbidden address.
        self::assertSame('redirect_forbidden', Reason::of(Entries::violation('redirect_forbidden', true, 'private_ipv4')));
        self::assertSame('redirect_forbidden', Reason::code('redirect_forbidden'));
        self::assertSame('new_code', Reason::of(Entries::violation('new_code')));
        self::assertSame('address_forbidden_elsewhere', Reason::code('address_forbidden_elsewhere'));
    }

    public function testTheListHoldsEveryReasonCodeOfTheGuard(): void
    {
        $codes = array_values(array_unique(array_map(Reason::code(...), Reason::ALL)));
        self::assertSame([], array_diff(PolicyException::REASONS, $codes));
        self::assertSame([], array_diff($codes, PolicyException::REASONS));
        self::assertSame(array_values(array_unique(Reason::ALL)), Reason::ALL);
    }
}
