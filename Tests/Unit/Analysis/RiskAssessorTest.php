<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Analysis\RiskFactor;
use Netresearch\NrHttpGuard\Analysis\UsageFacts;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RiskAssessorTest extends TestCase
{
    /**
     * @param list<StatisticsEntry>                  $entries
     * @param list<string>                           $overdue
     * @param array<string,array{0:int,1:int,2:int}> $factors id => points, blocked, not blocked
     */
    #[DataProvider('subjects')]
    public function testScoreLevelAndFactorsFollowTheDocumentedTable(array $entries, array $overdue, int $score, string $level, array $factors): void
    {
        $assessment = (new RiskAssessor())->assess(UsageFacts::fromEntries($entries), $overdue);
        $actual     = [];
        foreach ($assessment->factors as $factor) {
            $actual[$factor->id] = [$factor->points, $factor->blocked, $factor->notBlocked];
        }
        self::assertSame($factors, $actual);
        self::assertSame($score, $assessment->score);
        self::assertSame($level, $assessment->level);
    }

    /** @return iterable<string,array{list<StatisticsEntry>,list<string>,int,string,array<string,array{0:int,1:int,2:int}>}> */
    public static function subjects(): iterable
    {
        $bound = ['profileId' => 'erp'];

        yield 'no decisions at all' => [[], [], 0, 'low', []];

        yield 'only reviewed HTTPS traffic on the default port' => [
            [Entries::entry($bound + ['hits' => 500])], [], 0, 'low', [],
        ];

        yield 'unreviewed HTTPS destination' => [
            [Entries::entry(['hits' => 12])], [], 10, 'low', ['unreviewed_destination' => [10, 0, 12]],
        ];

        yield 'unreviewed cleartext destination reaches medium' => [
            [Entries::entry(['scheme' => 'http', 'port' => 80, 'hits' => 3])], [], 30, 'medium',
            ['cleartext' => [20, 0, 3], 'unreviewed_destination' => [10, 0, 3]],
        ];

        yield 'unusual port alone stays low' => [
            [Entries::entry($bound + ['port' => 8443, 'hits' => 2])], [], 5, 'low', ['unusual_port' => [5, 0, 2]],
        ];

        yield 'blocked private address' => [
            [Entries::violation('address_forbidden', true, 'private_ipv4', 4)], [], 30, 'medium', ['internal_target' => [30, 4, 0]],
        ];

        yield 'private address that was not blocked in observe mode' => [
            [Entries::violation('address_forbidden', false, 'private_ipv4', 4)], [], 65, 'high',
            ['internal_target' => [55, 0, 4], 'unreviewed_destination' => [10, 0, 4]],
        ];

        yield 'one unblocked decision outweighs many blocked ones of the same factor' => [
            [Entries::violation('address_forbidden', true, 'loopback', 900), Entries::violation('address_forbidden', false, 'link_local', 1)], [], 65, 'high',
            ['internal_target' => [55, 900, 1], 'unreviewed_destination' => [10, 0, 1]],
        ];

        yield 'blocked cloud metadata address is high' => [
            [Entries::violation('address_forbidden', true, 'metadata_hard_deny')], [], 50, 'high', ['metadata_target' => [50, 1, 0]],
        ];

        yield 'cloud metadata address reached in observe mode is critical' => [
            [Entries::violation('address_forbidden', false, 'platform_hard_deny')], [], 90, 'critical',
            ['metadata_target' => [80, 0, 1], 'unreviewed_destination' => [10, 0, 1]],
        ];

        yield 'an answer with several address classes weighs like a metadata address' => [
            [Entries::violation('address_forbidden', true, 'mixed')], [], 50, 'high', ['mixed_addresses' => [50, 1, 0]],
        ];

        yield 'an answer with several address classes that was sent in observe mode' => [
            [Entries::violation('address_forbidden', false, 'mixed')], [], 90, 'critical', ['mixed_addresses' => [80, 0, 1], 'unreviewed_destination' => [10, 0, 1]],
        ];

        yield 'the unspecified address reaches the local host and counts as internal' => [
            [Entries::violation('address_forbidden', true, 'unspecified_or_this_network')], [], 30, 'medium', ['internal_target' => [30, 1, 0]],
        ];

        yield 'operator-denied or special-purpose addresses' => [
            [Entries::violation('address_forbidden', true, 'ordinary_global_unicast', 2), Entries::violation('address_forbidden', true, 'documentation', 3)], [], 15, 'low',
            ['forbidden_address' => [15, 5, 0]],
        ];

        yield 'probing pattern: several blocked factors add up to high' => [
            [
                Entries::violation('address_forbidden', true, 'loopback', 6),
                Entries::violation('invalid_target', true, 'unknown', 9),
                Entries::violation('redirect_forbidden', true, 'unknown', 2),
            ],
            [], 60, 'high',
            ['internal_target' => [30, 6, 0], 'malformed_target' => [15, 9, 0], 'policy_violation' => [15, 2, 0]],
        ];

        yield 'reasons of one factor are counted together' => [
            [Entries::violation('endpoint_mismatch', true, 'unknown', 1), Entries::violation('grant_invalid', true, 'unknown', 2), Entries::violation('authority_mismatch', true, 'unknown', 3)],
            [], 15, 'low', ['policy_violation' => [15, 6, 0]],
        ];

        yield 'client options, resolution and configuration problems' => [
            [
                Entries::violation('option_forbidden', true, 'unknown', 1),
                Entries::violation('proxy_unsupported', true, 'unknown', 1),
                Entries::violation('resolution_unverified', true, 'unknown', 1),
                Entries::violation('configuration_invalid', true, 'unknown', 1),
            ],
            [], 30, 'medium',
            ['guard_misconfiguration' => [10, 1, 0], 'unsafe_options' => [10, 2, 0], 'unverified_resolution' => [10, 1, 0]],
        ];

        yield 'unverifiable observation without target' => [
            [Entries::entry(['decision' => 'unverifiable', 'guardMode' => 'observe', 'reasonCode' => 'transport_unsupported', 'scheme' => '', 'port' => 0, 'host' => '', 'hostMode' => StatisticsEntry::HOST_NONE])],
            [], 20, 'medium', ['unsafe_options' => [20, 0, 1]],
        ];

        yield 'traffic bound to a profile whose review is overdue' => [
            [Entries::entry($bound + ['hits' => 7]), Entries::entry(['profileId' => 'crm', 'hits' => 2])], ['erp', 'unused'], 10, 'low',
            ['review_overdue' => [10, 0, 7]],
        ];

        yield 'the score is capped at one hundred' => [
            [
                Entries::violation('address_forbidden', false, 'metadata_hard_deny'),
                Entries::violation('address_forbidden', false, 'private_ipv4'),
                Entries::violation('invalid_target', false),
                Entries::entry(['scheme' => 'http', 'port' => 8080]),
            ],
            [], 100, 'critical',
            [
                'metadata_target'        => [80, 0, 1],
                'internal_target'        => [55, 0, 1],
                'malformed_target'       => [25, 0, 1],
                'cleartext'              => [20, 0, 1],
                'unreviewed_destination' => [10, 0, 4],
                'unusual_port'           => [5, 0, 1],
            ],
        ];
    }

    public function testManyDistinctDestinationsAreAFactorFromTheThreshold(): void
    {
        $entries = [];
        for ($index = 0; $index < RiskAssessor::MANY_DESTINATIONS - 1; ++$index) {
            $entries[] = Entries::entry(['host' => 'host-' . $index . '.example', 'profileId' => 'erp']);
        }
        $assessor = new RiskAssessor();
        self::assertSame(0, $assessor->assess(UsageFacts::fromEntries($entries))->score);
        $entries[]  = Entries::entry(['host' => 'one-more.example', 'profileId' => 'erp']);
        $assessment = $assessor->assess(UsageFacts::fromEntries($entries));
        self::assertSame(10, $assessment->score);
        self::assertEquals([new RiskFactor('many_destinations', 10, 0, RiskAssessor::MANY_DESTINATIONS)], $assessment->factors);
    }

    public function testFactorsCarryTheReasonCodesAndAddressClassesBehindThem(): void
    {
        $assessment = (new RiskAssessor())->assess(
            UsageFacts::fromEntries(
                [
                    Entries::violation('address_forbidden', true, 'private_ipv4'),
                    Entries::violation('address_forbidden', true, 'loopback'),
                    Entries::violation('scheme_forbidden'),
                    Entries::violation('invalid_target'),
                    Entries::entry(['profileId' => 'erp']),
                ],
            ),
            ['erp'],
        );
        $details = [];
        foreach ($assessment->factors as $factor) {
            $details[$factor->id] = $factor->details;
        }
        self::assertSame(
            ['internal_target' => ['loopback', 'private_ipv4'], 'malformed_target' => ['invalid_target', 'scheme_forbidden'], 'review_overdue' => ['erp']],
            $details,
        );
    }

    public function testAFactorAddsUpTheDecisionsOfAllItsReasonCodes(): void
    {
        $assessment = (new RiskAssessor())->assess(
            UsageFacts::fromEntries(
                [
                    Entries::violation('scheme_forbidden', true, 'unknown', 2),
                    Entries::violation('invalid_target', true, 'unknown', 3),
                    Entries::violation('scheme_forbidden', false, 'unknown', 4),
                    Entries::violation('invalid_target', false, 'unknown', 5),
                ],
            ),
        );
        self::assertEquals(
            [
                new RiskFactor('malformed_target', RiskAssessor::WEIGHTS['malformed_target']['sent'], 5, 9, ['invalid_target', 'scheme_forbidden']),
                // The nine requests that were not blocked went to a destination without an endpoint profile.
                new RiskFactor('unreviewed_destination', RiskAssessor::WEIGHTS['unreviewed_destination']['sent'], 0, 9),
            ],
            $assessment->factors,
        );
    }

    public function testEveryReasonCodeOfTheGuardIsMappedToAFactorWithAWeight(): void
    {
        foreach (PolicyException::REASONS as $reason) {
            if ($reason === 'address_forbidden') {
                continue;
            }
            self::assertArrayHasKey($reason, RiskAssessor::REASON_FACTORS, $reason);
            self::assertArrayHasKey(RiskAssessor::REASON_FACTORS[$reason], RiskAssessor::WEIGHTS, $reason);
        }
        self::assertSame([], array_diff(array_keys(RiskAssessor::REASON_FACTORS), PolicyException::REASONS));
        foreach (RiskAssessor::WEIGHTS as $id => $weight) {
            self::assertGreaterThan(0, $weight['sent'], $id);
            self::assertGreaterThanOrEqual($weight['blocked'], $weight['sent'], $id . ': a request that was sent never weighs less than a blocked one');
        }
    }

    public function testTheWeightOfAFactorIsHigherOnceARequestWasSent(): void
    {
        self::assertSame([15, 30], [RiskAssessor::weight('policy_violation', false), RiskAssessor::weight('policy_violation', true)]);
        self::assertSame([0, 20], [RiskAssessor::weight('cleartext', false), RiskAssessor::weight('cleartext', true)]);
        self::assertSame([0, 0], [RiskAssessor::weight('', false), RiskAssessor::weight('not_a_factor', true)]);
    }

    public function testLevelsAndRanksFollowTheThresholds(): void
    {
        $expected = [0 => 'low', 19 => 'low', 20 => 'medium', 49 => 'medium', 50 => 'high', 79 => 'high', 80 => 'critical', 100 => 'critical'];
        foreach ($expected as $score => $level) {
            self::assertSame($level, RiskAssessor::level($score), (string) $score);
        }
        self::assertSame([0, 1, 2, 3, 0], array_map(RiskAssessor::rank(...), ['low', 'medium', 'high', 'critical', 'anything else']));
    }
}
