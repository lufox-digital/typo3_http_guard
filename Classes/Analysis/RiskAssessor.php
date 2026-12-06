<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/**
 * Explainable risk indicator for a subject, derived only from recorded policy decisions.
 *
 * Every factor that applies contributes its points once, however many decisions back it; the
 * decisions are reported next to the factor as evidence. A factor weighs more when requests
 * were sent although they failed the policy (observe mode) than when they were blocked.
 * The score is the sum, capped at 100. It ranks what to look at first; it does not prove a
 * vulnerability and a low score does not prove safety.
 */
final class RiskAssessor
{
    public const LEVEL_LOW      = 'low';
    public const LEVEL_MEDIUM   = 'medium';
    public const LEVEL_HIGH     = 'high';
    public const LEVEL_CRITICAL = 'critical';

    public const THRESHOLD_MEDIUM   = 20;
    public const THRESHOLD_HIGH     = 50;
    public const THRESHOLD_CRITICAL = 80;

    /** Distinct destinations from which an extension counts as contacting many hosts. */
    public const MANY_DESTINATIONS = 20;

    /** Points per factor: when every such decision was blocked, and when at least one request was sent. */
    public const WEIGHTS = [
        'metadata_target'        => ['blocked' => 50, 'sent' => 80],
        'mixed_addresses'        => ['blocked' => 50, 'sent' => 80],
        'internal_target'        => ['blocked' => 30, 'sent' => 55],
        'forbidden_address'      => ['blocked' => 15, 'sent' => 30],
        'policy_violation'       => ['blocked' => 15, 'sent' => 30],
        'malformed_target'       => ['blocked' => 15, 'sent' => 25],
        'unsafe_options'         => ['blocked' => 10, 'sent' => 20],
        'unverified_resolution'  => ['blocked' => 10, 'sent' => 20],
        'guard_misconfiguration' => ['blocked' => 10, 'sent' => 20],
        'cleartext'              => ['blocked' => 0, 'sent' => 20],
        'unreviewed_destination' => ['blocked' => 0, 'sent' => 10],
        'many_destinations'      => ['blocked' => 0, 'sent' => 10],
        'review_overdue'         => ['blocked' => 0, 'sent' => 10],
        'unusual_port'           => ['blocked' => 0, 'sent' => 5],
    ];

    /** Reason codes behind the factors that are not derived from the address class. */
    public const REASON_FACTORS = [
        'endpoint_mismatch'     => 'policy_violation',
        'grant_invalid'         => 'policy_violation',
        'redirect_forbidden'    => 'policy_violation',
        'authority_mismatch'    => 'policy_violation',
        'invalid_target'        => 'malformed_target',
        'scheme_forbidden'      => 'malformed_target',
        'option_forbidden'      => 'unsafe_options',
        'proxy_unsupported'     => 'unsafe_options',
        'transport_unsupported' => 'unsafe_options',
        'resolution_unverified' => 'unverified_resolution',
        'resolution_limit'      => 'unverified_resolution',
        'configuration_invalid' => 'guard_misconfiguration',
    ];

    private const ADDRESS_FACTORS = [
        UsageFacts::ADDRESS_METADATA  => 'metadata_target',
        UsageFacts::ADDRESS_MIXED     => 'mixed_addresses',
        UsageFacts::ADDRESS_INTERNAL  => 'internal_target',
        UsageFacts::ADDRESS_FORBIDDEN => 'forbidden_address',
    ];

    /**
     * @param list<string> $overdueProfiles identifiers of endpoint profiles whose review date has passed
     */
    public function assess(UsageFacts $facts, array $overdueProfiles = []): RiskAssessment
    {
        /** @var array<string,array{blocked:int,notBlocked:int,details:array<string,true>}> $evidence */
        $evidence = [];
        $collect  = static function (string $factor, int $blocked, int $notBlocked, string ...$details) use (&$evidence): void {
            $evidence[$factor] ??= ['blocked' => 0, 'notBlocked' => 0, 'details' => []];
            $evidence[$factor]['blocked'] += $blocked;
            $evidence[$factor]['notBlocked'] += $notBlocked;
            foreach ($details as $detail) {
                $evidence[$factor]['details'][$detail] = true;
            }
        };
        foreach ($facts->addresses as $category => $counts) {
            $collect(self::ADDRESS_FACTORS[$category] ?? 'forbidden_address', $counts['blocked'], $counts['notBlocked'], ...array_map(strval(...), array_keys($counts['classes'])));
        }
        foreach ($facts->reasons as $reason => $counts) {
            if (isset(self::REASON_FACTORS[$reason])) {
                $collect(self::REASON_FACTORS[$reason], $counts['blocked'], $counts['notBlocked'], $reason);
            }
        }
        if ($facts->cleartextSent > 0) {
            $collect('cleartext', 0, $facts->cleartextSent);
        }
        if ($facts->unboundSent > 0) {
            $collect('unreviewed_destination', 0, $facts->unboundSent);
        }
        if (count($facts->destinations) >= self::MANY_DESTINATIONS) {
            $collect('many_destinations', 0, count($facts->destinations));
        }
        if ($facts->unusualPortSent > 0) {
            $collect('unusual_port', 0, $facts->unusualPortSent);
        }
        foreach ($overdueProfiles as $profile) {
            if (($facts->profiles[$profile] ?? 0) > 0) {
                $collect('review_overdue', 0, $facts->profiles[$profile], $profile);
            }
        }
        $factors = [];
        $score   = 0;
        foreach ($evidence as $id => $item) {
            if ($item['blocked'] + $item['notBlocked'] <= 0) {
                continue;
            }
            $points = self::weight($id, $item['notBlocked'] > 0);
            if ($points <= 0) {
                continue;
            }
            $details = array_map(strval(...), array_keys($item['details']));
            sort($details, SORT_STRING);
            $factors[] = new RiskFactor($id, $points, $item['blocked'], $item['notBlocked'], $details);
            $score += $points;
        }
        usort(
            $factors,
            static fn (RiskFactor $left, RiskFactor $right): int => [$right->points, $left->id] <=> [$left->points, $right->id],
        );
        $score = min(100, $score);

        return new RiskAssessment($score, self::level($score), $factors);
    }

    /** Points of a factor: the higher value applies when at least one such request was sent. */
    public static function weight(string $factor, bool $sent): int
    {
        return self::WEIGHTS[$factor][$sent ? 'sent' : 'blocked'] ?? 0;
    }

    public static function level(int $score): string
    {
        return match (true) {
            $score >= self::THRESHOLD_CRITICAL => self::LEVEL_CRITICAL,
            $score >= self::THRESHOLD_HIGH     => self::LEVEL_HIGH,
            $score >= self::THRESHOLD_MEDIUM   => self::LEVEL_MEDIUM,
            default                            => self::LEVEL_LOW,
        };
    }

    public static function rank(string $level): int
    {
        return match ($level) {
            self::LEVEL_CRITICAL => 3,
            self::LEVEL_HIGH     => 2,
            self::LEVEL_MEDIUM   => 1,
            default              => 0,
        };
    }
}
