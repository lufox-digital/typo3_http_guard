<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\NrHttpGuard\Analysis\UsageFacts;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use PHPUnit\Framework\TestCase;

final class UsageFactsTest extends TestCase
{
    public function testDecisionsAreCountedByOutcome(): void
    {
        $facts = UsageFacts::fromEntries(
            [
                Entries::entry(['hits' => 10, 'firstSeen' => 500, 'lastSeen' => 900]),
                Entries::violation('address_forbidden', true, 'private_ipv4', 3),
                Entries::violation('address_forbidden', false, 'private_ipv4', 2),
                Entries::entry(['decision' => 'unverifiable', 'guardMode' => 'observe', 'reasonCode' => 'resolution_unverified', 'hits' => 1, 'firstSeen' => 100, 'lastSeen' => 3000]),
            ],
        );
        self::assertSame(
            [16, 10, 3, 2, 1, 3, 13, 100, 3000],
            [$facts->total, $facts->allowed, $facts->blocked, $facts->wouldDeny, $facts->unverifiable, $facts->notBlocked(), $facts->sent(), $facts->firstSeen, $facts->lastSeen],
        );
        self::assertSame(
            ['address_forbidden' => ['blocked' => 3, 'notBlocked' => 2], 'resolution_unverified' => ['blocked' => 0, 'notBlocked' => 1]],
            $facts->reasons,
        );
        self::assertSame(
            [UsageFacts::ADDRESS_INTERNAL => ['blocked' => 3, 'notBlocked' => 2, 'classes' => ['private_ipv4' => 5]]],
            $facts->addresses,
        );
    }

    public function testCleartextUnreviewedAndUnusualPortsCountOnlyRequestsThatWereSent(): void
    {
        $facts = UsageFacts::fromEntries(
            [
                Entries::entry(['scheme' => 'http', 'port' => 8080, 'hits' => 2]),
                Entries::entry(['scheme' => 'http', 'port' => 80, 'hits' => 3, 'profileId' => 'erp']),
                Entries::entry(['scheme' => 'http', 'port' => 8080, 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'hits' => 50]),
                Entries::entry(['scheme' => 'http', 'port' => 8080, 'decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'address_forbidden', 'hits' => 4]),
                // No target: neither a destination nor reviewable.
                Entries::entry(['scheme' => '', 'port' => 0, 'host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'decision' => 'unverifiable', 'guardMode' => 'observe', 'reasonCode' => 'option_forbidden', 'hits' => 7]),
            ],
        );
        self::assertSame([9, 6, 6], [$facts->cleartextSent, $facts->unboundSent, $facts->unusualPortSent]);
        self::assertSame(['http' => 59], $facts->schemes);
        self::assertSame([8080 => 56, 80 => 3], $facts->ports);
        self::assertSame(['erp' => 3], $facts->profiles);
    }

    public function testDestinationsAreCountedPerIdentifierAndFoldedOrMissingOnesAreNotDestinations(): void
    {
        $facts = UsageFacts::fromEntries(
            [
                Entries::entry(['host' => 'a.example', 'hits' => 2]),
                Entries::entry(['host' => 'a.example', 'port' => 8443]),
                Entries::entry(['host' => str_repeat('ab', 32), 'hostMode' => StatisticsEntry::HOST_HMAC]),
                Entries::entry(['host' => '', 'hostMode' => StatisticsEntry::HOST_FOLDED, 'port' => 0, 'hits' => 9]),
                Entries::entry(['host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'caller' => 'shop']),
            ],
        );
        self::assertSame(['plain:a.example' => 3, 'hmac:' . str_repeat('ab', 32) => 1], $facts->destinations);
        self::assertSame(9, $facts->folded);
        self::assertSame(['news' => 13, 'shop' => 1], $facts->callers);
    }

    public function testAddressCategories(): void
    {
        $expected = [
            'metadata_hard_deny'      => UsageFacts::ADDRESS_METADATA,
            'platform_hard_deny'      => UsageFacts::ADDRESS_METADATA,
            'loopback'                => UsageFacts::ADDRESS_INTERNAL,
            'link_local'              => UsageFacts::ADDRESS_INTERNAL,
            'private_ipv4'            => UsageFacts::ADDRESS_INTERNAL,
            'unique_local_ipv6'       => UsageFacts::ADDRESS_INTERNAL,
            'shared_cgnat'            => UsageFacts::ADDRESS_INTERNAL,
            'mixed'                   => UsageFacts::ADDRESS_INTERNAL,
            'ordinary_global_unicast' => UsageFacts::ADDRESS_FORBIDDEN,
            'documentation'           => UsageFacts::ADDRESS_FORBIDDEN,
            'multicast'               => UsageFacts::ADDRESS_FORBIDDEN,
            'unknown'                 => UsageFacts::ADDRESS_FORBIDDEN,
            ''                        => UsageFacts::ADDRESS_FORBIDDEN,
        ];
        foreach ($expected as $class => $category) {
            self::assertSame($category, UsageFacts::addressCategory($class), $class);
        }
        // Address classes only qualify a denial because of the address itself.
        $facts = UsageFacts::fromEntries([Entries::violation('endpoint_mismatch', true, 'private_ipv4'), Entries::violation('address_forbidden', true, '')]);
        self::assertSame([UsageFacts::ADDRESS_FORBIDDEN => ['blocked' => 1, 'notBlocked' => 0, 'classes' => ['unknown' => 1]]], $facts->addresses);
    }
}
