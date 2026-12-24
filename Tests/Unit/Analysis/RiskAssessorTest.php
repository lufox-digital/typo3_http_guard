<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\NrHttpGuard\Analysis\Reason;
use Netresearch\NrHttpGuard\Analysis\RiskAssessment;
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
     * @param list<StatisticsEntry>                     $entries
     * @param list<string>                              $overdue
     * @param array<string,array{0:string,1:int,2:int}> $factors id => level, blocked, sent
     */
    #[DataProvider('subjects')]
    public function testLevelAndFactorsFollowTheDocumentedTable(array $entries, array $overdue, string $level, array $factors): void
    {
        $assessment = (new RiskAssessor())->assess(UsageFacts::fromEntries($entries), $overdue);
        $actual     = [];
        foreach ($assessment->factors as $factor) {
            $actual[$factor->id] = [$factor->level, $factor->blocked, $factor->sent];
        }
        self::assertSame($factors, $actual);
        self::assertSame($level, $assessment->level);
        self::assertSame($assessment->factors[0] ?? null, $assessment->main());
        self::assertSame(RiskAssessor::rank($level), $assessment->rank());
    }

    /** @return iterable<string,array{list<StatisticsEntry>,list<string>,string,array<string,array{0:string,1:int,2:int}>}> */
    public static function subjects(): iterable
    {
        yield 'no decisions at all' => [[], [], 'none', []];

        yield 'allowed HTTPS requests on the default port, with and without a profile' => [
            [Entries::entry(['hits' => 500]), Entries::entry(['profileId' => 'erp'])], [], 'none', [],
        ];

        yield 'requests without TLS' => [
            [Entries::entry(['scheme' => 'http', 'port' => 80, 'hits' => 3])], [], 'medium', ['cleartext' => ['medium', 0, 3]],
        ];

        yield 'another port' => [
            [Entries::entry(['port' => 8443, 'hits' => 2])], [], 'low', ['unusual_port' => ['low', 0, 2]],
        ];

        yield 'blocked internal address' => [
            [Entries::violation('address_forbidden', true, 'private_ipv4', 4)], [], 'medium', ['address_forbidden.internal' => ['medium', 4, 0]],
        ];

        yield 'internal address that was sent in observe mode' => [
            [Entries::violation('address_forbidden', false, 'private_ipv4', 4)], [], 'high', ['address_forbidden.internal' => ['high', 0, 4]],
        ];

        yield 'one request that was sent outweighs many blocked ones' => [
            [Entries::violation('address_forbidden', true, 'loopback', 900), Entries::violation('address_forbidden', false, 'unspecified_or_this_network', 1)],
            [], 'high', ['address_forbidden.local' => ['high', 900, 1]],
        ];

        yield 'blocked metadata address' => [
            [Entries::violation('address_forbidden', true, 'metadata_hard_deny')], [], 'high', ['address_forbidden.metadata' => ['high', 1, 0]],
        ];

        yield 'metadata address that was sent' => [
            [Entries::violation('address_forbidden', false, 'platform_hard_deny')], [], 'critical', ['address_forbidden.metadata' => ['critical', 0, 1]],
        ];

        yield 'answer with several address classes ranks like a metadata address' => [
            [Entries::violation('address_forbidden', false, 'mixed')], [], 'critical', ['address_forbidden.mixed' => ['critical', 0, 1]],
        ];

        yield 'factors are not added up and stand in the order of their level' => [
            [
                Entries::violation('option_forbidden', true, 'unknown', 9),
                Entries::violation('redirect_forbidden', true, 'unknown', 8),
                Entries::violation('invalid_target', true, 'unknown', 7),
                Entries::violation('address_forbidden', true, 'link_local', 6),
                Entries::violation('address_forbidden', true, 'documentation', 5),
            ],
            [], 'medium',
            [
                'address_forbidden.internal' => ['medium', 6, 0],
                'redirect_forbidden'         => ['low', 8, 0],
                'address_forbidden.other'    => ['low', 5, 0],
                'invalid_target'             => ['low', 7, 0],
                'option_forbidden'           => ['low', 9, 0],
            ],
        ];

        yield 'request that could not be checked and has no target' => [
            [Entries::entry(['decision' => 'unverifiable', 'guardMode' => 'observe', 'reasonCode' => 'transport_unsupported', 'scheme' => '', 'port' => 0, 'host' => '', 'hostMode' => StatisticsEntry::HOST_NONE])],
            [], 'medium', ['transport_unsupported' => ['medium', 0, 1]],
        ];

        yield 'requests through a profile whose review is overdue' => [
            [Entries::entry(['profileId' => 'erp', 'hits' => 7]), Entries::entry(['profileId' => 'crm', 'hits' => 2]), Entries::entry(['profileId' => 'dam', 'hits' => 4])],
            ['erp', 'unused', 'dam'], 'low', ['review_overdue' => ['low', 0, 11]],
        ];

        yield 'hints stand behind violations of the same level, unknown codes at the end' => [
            [
                Entries::entry(['scheme' => 'http', 'port' => 8080]),
                Entries::violation('new_code_b', false),
                Entries::violation('new_code_a', false),
                Entries::violation('configuration_invalid', false),
            ],
            [], 'medium',
            [
                'configuration_invalid' => ['medium', 0, 1],
                'cleartext'             => ['medium', 0, 1],
                'new_code_a'            => ['medium', 0, 1],
                'new_code_b'            => ['medium', 0, 1],
                'unusual_port'          => ['low', 0, 1],
            ],
        ];
    }

    public function testManyDifferentDestinationsAreAHintFromTheThreshold(): void
    {
        $entries = [];
        for ($index = 0; $index < RiskAssessor::MANY_DESTINATIONS - 1; ++$index) {
            $entries[] = Entries::entry(['host' => 'host-' . $index . '.example']);
        }
        $assessor = new RiskAssessor();
        self::assertEquals(new RiskAssessment('none', []), $assessor->assess(UsageFacts::fromEntries($entries)));
        $entries[] = Entries::entry(['host' => 'one-more.example']);
        self::assertEquals(
            new RiskAssessment('low', [new RiskFactor('many_destinations', 'low', 0, RiskAssessor::MANY_DESTINATIONS)]),
            $assessor->assess(UsageFacts::fromEntries($entries)),
        );
    }

    public function testFactorsNameTheAddressClassesAndProfilesBehindThem(): void
    {
        $assessment = (new RiskAssessor())->assess(
            UsageFacts::fromEntries(
                [
                    Entries::violation('address_forbidden', true, 'shared_cgnat'),
                    Entries::violation('address_forbidden', true, 'private_ipv4'),
                    Entries::violation('scheme_forbidden', true, 'loopback'),
                    Entries::entry(['profileId' => 'erp']),
                    Entries::entry(['profileId' => 'crm']),
                ],
            ),
            ['erp', 'crm'],
        );
        $details = [];
        foreach ($assessment->factors as $factor) {
            $details[$factor->id] = $factor->details;
        }
        self::assertSame(['address_forbidden.internal' => ['private_ipv4', 'shared_cgnat'], 'scheme_forbidden' => [], 'review_overdue' => ['crm', 'erp']], $details);
    }

    public function testEveryReasonHasALevelThatRisesOnceARequestWasSent(): void
    {
        self::assertSame(Reason::ALL, array_slice(array_keys(RiskAssessor::LEVELS), 0, count(Reason::ALL)));
        foreach (RiskAssessor::LEVELS as $id => $level) {
            self::assertGreaterThan(RiskAssessor::rank($level['blocked']), RiskAssessor::rank($level['sent']), $id);
            self::assertSame($level['blocked'], RiskAssessor::level($id, false));
            self::assertSame($level['sent'], RiskAssessor::level($id, true));
        }
        self::assertSame(['low', 'medium'], [RiskAssessor::level('new_code', false), RiskAssessor::level('new_code', true)]);
        self::assertSame([0, 1, 2, 3, 4, 0], array_map(RiskAssessor::rank(...), ['none', 'low', 'medium', 'high', 'critical', 'anything else']));
        self::assertNull((new RiskAssessment('none', []))->main());
    }
}
