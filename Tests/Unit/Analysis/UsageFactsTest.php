<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\NrHttpGuard\Analysis\Reason;
use Netresearch\NrHttpGuard\Analysis\UsageFacts;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use PHPUnit\Framework\TestCase;

final class UsageFactsTest extends TestCase
{
    private const UNCHECKED = ['decision' => 'unverifiable', 'guardMode' => 'observe', 'reasonCode' => 'resolution_unverified'];

    public function testDecisionsAreCountedByWhatBecameOfTheRequest(): void
    {
        $facts = UsageFacts::fromEntries(
            [
                Entries::entry(['hits' => 10, 'firstSeen' => 500, 'lastSeen' => 900]),
                Entries::violation('address_forbidden', true, 'private_ipv4', 3),
                Entries::violation('address_forbidden', false, 'private_ipv4', 2),
                Entries::violation('address_forbidden', false, 'shared_cgnat', 4),
                Entries::entry(self::UNCHECKED + ['hits' => 1, 'firstSeen' => 100, 'lastSeen' => 1500]),
                Entries::entry(['hits' => 5, 'firstSeen' => 700, 'lastSeen' => 3000]),
            ],
        );
        self::assertSame(
            [25, 15, 3, 6, 1, 7, 10],
            [$facts->total, $facts->allowed, $facts->blocked, $facts->wouldDeny, $facts->unverifiable, $facts->sentAnyway(), $facts->violations()],
        );
        // The last decision was allowed: the last violation is older.
        self::assertSame([100, 3000, 2000], [$facts->firstSeen, $facts->lastSeen, $facts->lastViolation]);
        self::assertSame(
            [
                Reason::ADDRESS_INTERNAL => ['blocked' => 3, 'sent' => 6, 'classes' => ['private_ipv4' => 5, 'shared_cgnat' => 4]],
                'resolution_unverified'  => ['blocked' => 0, 'sent' => 1, 'classes' => []],
            ],
            $facts->reasons,
        );
    }

    public function testNothingRecordedLeavesEveryFigureAtZero(): void
    {
        $facts = UsageFacts::fromEntries([]);
        self::assertSame([0, 0, 0, 0, 0, 0], [$facts->total, $facts->violations(), $facts->sentAnyway(), $facts->firstSeen, $facts->lastSeen, $facts->lastViolation]);
        self::assertSame([[], [], [], []], [$facts->reasons, $facts->callers, $facts->destinations, $facts->profiles]);
    }

    public function testOnlyViolationsThatNameAReasonAreListedByReason(): void
    {
        $facts = UsageFacts::fromEntries(
            [
                // Allowed decisions are not listed, whatever they carry as a reason code.
                Entries::entry(['reasonCode' => 'endpoint_mismatch', 'hits' => 2]),
                Entries::entry(['decision' => 'deny', 'reasonCode' => '', 'hits' => 3]),
                Entries::violation('scheme_forbidden', true, 'private_ipv4', 4),
                Entries::violation('address_forbidden', true, ''),
            ],
        );
        self::assertSame(
            [
                'scheme_forbidden'    => ['blocked' => 4, 'sent' => 0, 'classes' => []],
                Reason::ADDRESS_OTHER => ['blocked' => 1, 'sent' => 0, 'classes' => ['unknown' => 1]],
            ],
            $facts->reasons,
        );
        self::assertSame([10, 2, 8, 2000], [$facts->total, $facts->allowed, $facts->blocked, $facts->lastViolation]);
    }

    public function testMissingTlsAndOtherPortsCountOnlyRequestsThatWereSent(): void
    {
        $facts = UsageFacts::fromEntries(
            [
                Entries::entry(['scheme' => 'http', 'port' => 8080, 'hits' => 2]),
                Entries::entry(['scheme' => 'http', 'port' => 80, 'hits' => 3]),
                Entries::entry(['scheme' => 'https', 'port' => 9200, 'hits' => 1]),
                Entries::entry(['scheme' => 'http', 'port' => 8080, 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'hits' => 50]),
                Entries::entry(['scheme' => 'http', 'port' => 8080, 'decision' => 'would_deny', 'guardMode' => 'observe', 'reasonCode' => 'address_forbidden', 'hits' => 4]),
                Entries::entry(['host' => '', 'hostMode' => StatisticsEntry::HOST_FOLDED, 'port' => 0, 'hits' => 6]),
            ],
        );
        self::assertSame([9, 7], [$facts->cleartextSent, $facts->unusualPortSent]);
    }

    public function testDecisionsWithoutAnEndpointProfileCountOnlyWithAKnownTarget(): void
    {
        $facts = UsageFacts::fromEntries(
            [
                Entries::entry(['hits' => 2]),
                Entries::violation('address_forbidden', true, 'loopback', 3),
                Entries::entry(['profileId' => 'erp', 'hits' => 8]),
                Entries::entry(['profileId' => 'erp', 'host' => 'b.example', 'hits' => 9]),
                Entries::entry(['profileId' => 'crm']),
                // Refused before the target was read: no profile could have covered it.
                Entries::entry(['scheme' => '', 'port' => 0, 'host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'decision' => 'deny', 'reasonCode' => 'option_forbidden', 'hits' => 7]),
            ],
        );
        self::assertSame(5, $facts->withoutProfile);
        self::assertSame(['erp' => 17, 'crm' => 1], $facts->profiles);
    }

    public function testCallersAndDestinationsAreCountedWithoutDecisionsThatNameNone(): void
    {
        $pseudonym = str_repeat('ab', 32);
        $facts     = UsageFacts::fromEntries(
            [
                Entries::entry(['host' => 'a.example', 'hits' => 2]),
                Entries::entry(['host' => 'a.example', 'hits' => 3]),
                Entries::entry(['host' => 'a.example', 'port' => 8443]),
                Entries::entry(['host' => $pseudonym, 'hostMode' => StatisticsEntry::HOST_HMAC]),
                Entries::entry(['host' => '', 'hostMode' => StatisticsEntry::HOST_FOLDED, 'port' => 0, 'hits' => 9]),
                Entries::entry(['host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'caller' => 'shop']),
                Entries::entry(['host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'caller' => '']),
            ],
        );
        self::assertSame(['plain https 443 a.example' => 5, 'plain https 8443 a.example' => 1, 'hmac https 443 ' . $pseudonym => 1], $facts->destinations);
        self::assertSame(['news' => 16, 'shop' => 1], $facts->callers);
        self::assertSame(18, $facts->total);
    }
}
