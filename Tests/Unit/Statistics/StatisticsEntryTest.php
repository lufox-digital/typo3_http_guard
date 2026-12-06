<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use PHPUnit\Framework\TestCase;

final class StatisticsEntryTest extends TestCase
{
    public function testKeyDependsOnEveryDimensionButNotOnCountersOrBucket(): void
    {
        $base = $this->entry();
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $base->key());
        self::assertSame($base->key(), $this->entry(['bucket' => 7200, 'hits' => 9, 'firstSeen' => 1, 'lastSeen' => 2])->key());
        $changes = [
            'caller'       => 'other',
            'host'         => 'b.example',
            'hostMode'     => StatisticsEntry::HOST_HMAC,
            'scheme'       => 'http',
            'port'         => 8443,
            'guardMode'    => 'observe',
            'decision'     => 'deny',
            'reasonCode'   => 'address_forbidden',
            'profileId'    => 'erp',
            'addressClass' => 'private_ipv4',
        ];
        $keys = [$base->key() => true];
        foreach ($changes as $field => $value) {
            $keys[$this->entry([$field => $value])->key()] = true;
        }
        self::assertCount(count($changes) + 1, $keys);
        // Field boundaries are part of the key: moving characters between fields changes it.
        self::assertNotSame($this->entry(['caller' => 'ab', 'host' => 'c'])->key(), $this->entry(['caller' => 'a', 'host' => 'bc'])->key());
    }

    public function testFoldingDropsOnlyDestinationAndPort(): void
    {
        $entry  = $this->entry(['decision' => 'deny', 'reasonCode' => 'address_forbidden', 'profileId' => 'erp', 'addressClass' => 'loopback', 'hits' => 4]);
        $folded = $entry->folded();
        self::assertSame('', $folded->host);
        self::assertSame(StatisticsEntry::HOST_FOLDED, $folded->hostMode);
        self::assertSame(0, $folded->port);
        self::assertSame(
            [$entry->bucket, $entry->caller, $entry->scheme, $entry->guardMode, $entry->decision, $entry->reasonCode, $entry->profileId, $entry->addressClass, 4, $entry->firstSeen, $entry->lastSeen],
            [$folded->bucket, $folded->caller, $folded->scheme, $folded->guardMode, $folded->decision, $folded->reasonCode, $folded->profileId, $folded->addressClass, $folded->hits, $folded->firstSeen, $folded->lastSeen],
        );
        self::assertSame($folded->key(), $this->entry(['host' => 'other.example', 'port' => 81, 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'profileId' => 'erp', 'addressClass' => 'loopback'])->folded()->key());
    }

    public function testMergingAddsHitsAndWidensTheSeenRange(): void
    {
        $merged = $this->entry(['hits' => 2, 'firstSeen' => 3700, 'lastSeen' => 3800])->merged($this->entry(['hits' => 5, 'firstSeen' => 3650, 'lastSeen' => 3750]));
        self::assertSame([7, 3650, 3800], [$merged->hits, $merged->firstSeen, $merged->lastSeen]);
    }

    public function testOnlyEnforcedDenialsCountAsNotSent(): void
    {
        $expected = ['allow' => [true, false], 'deny' => [false, true], 'would_deny' => [true, true], 'unverifiable' => [true, true]];
        foreach ($expected as $decision => [$sent, $violation]) {
            $entry = $this->entry(['decision' => $decision]);
            self::assertSame($sent, $entry->sent(), $decision);
            self::assertSame($violation, $entry->violation(), $decision);
        }
    }

    /** @param array<string,int|string> $overrides */
    private function entry(array $overrides = []): StatisticsEntry
    {
        $values = $overrides + [
            'bucket'       => 3600,
            'caller'       => 'news',
            'host'         => 'a.example',
            'hostMode'     => StatisticsEntry::HOST_PLAIN,
            'scheme'       => 'https',
            'port'         => 443,
            'guardMode'    => 'enforce',
            'decision'     => 'allow',
            'reasonCode'   => '',
            'profileId'    => '',
            'addressClass' => 'ordinary_global_unicast',
            'hits'         => 1,
            'firstSeen'    => 3610,
            'lastSeen'     => 3620,
        ];

        return new StatisticsEntry(...$values);
    }
}
