<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/**
 * Says what to check first, derived only from recorded policy decisions.
 *
 * Every violated rule and every hint has a fixed level. It is higher when a request was sent
 * although it violated the rule (observe mode) than when all of them were blocked. A subject
 * has the level of its most serious factor: factors are not added up, because one request can
 * be behind several of them. The level does not prove a vulnerability, and a low one does not
 * prove safety.
 */
final class RiskAssessor
{
    public const LEVEL_NONE     = 'none';
    public const LEVEL_LOW      = 'low';
    public const LEVEL_MEDIUM   = 'medium';
    public const LEVEL_HIGH     = 'high';
    public const LEVEL_CRITICAL = 'critical';

    /** Requests that the policy allows and that are worth a look nevertheless. */
    public const HINT_CLEARTEXT    = 'cleartext';
    public const HINT_DESTINATIONS = 'many_destinations';
    public const HINT_REVIEW       = 'review_overdue';
    public const HINT_PORT         = 'unusual_port';

    /** Distinct destinations from which an extension counts as contacting many of them. */
    public const MANY_DESTINATIONS = 20;

    /**
     * Level per factor: when every such request was blocked, and when at least one was sent.
     * Of two factors with the same level the one that stands first here is the more serious one.
     */
    public const LEVELS = [
        Reason::ADDRESS_METADATA => ['blocked' => self::LEVEL_HIGH, 'sent' => self::LEVEL_CRITICAL],
        Reason::ADDRESS_MIXED    => ['blocked' => self::LEVEL_HIGH, 'sent' => self::LEVEL_CRITICAL],
        Reason::ADDRESS_LOCAL    => ['blocked' => self::LEVEL_MEDIUM, 'sent' => self::LEVEL_HIGH],
        Reason::ADDRESS_INTERNAL => ['blocked' => self::LEVEL_MEDIUM, 'sent' => self::LEVEL_HIGH],
        'redirect_forbidden'     => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        'endpoint_mismatch'      => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        Reason::ADDRESS_OTHER    => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        'grant_invalid'          => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        'authority_mismatch'     => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        'invalid_target'         => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        'scheme_forbidden'       => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        'option_forbidden'       => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        'proxy_unsupported'      => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        'transport_unsupported'  => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        'resolution_unverified'  => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        'resolution_limit'       => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        'configuration_invalid'  => ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM],
        self::HINT_CLEARTEXT     => ['blocked' => self::LEVEL_NONE, 'sent' => self::LEVEL_MEDIUM],
        self::HINT_REVIEW        => ['blocked' => self::LEVEL_NONE, 'sent' => self::LEVEL_LOW],
        self::HINT_DESTINATIONS  => ['blocked' => self::LEVEL_NONE, 'sent' => self::LEVEL_LOW],
        self::HINT_PORT          => ['blocked' => self::LEVEL_NONE, 'sent' => self::LEVEL_LOW],
    ];

    /** What applies to a reason code that this version does not know. */
    private const UNKNOWN = ['blocked' => self::LEVEL_LOW, 'sent' => self::LEVEL_MEDIUM];

    /**
     * @param list<string> $overdueProfiles identifiers of endpoint profiles whose review date has passed
     */
    public function assess(UsageFacts $facts, array $overdueProfiles = []): RiskAssessment
    {
        $factors = [];
        foreach ($facts->reasons as $reason => $counts) {
            $factors[] = $this->factor((string) $reason, $counts['blocked'], $counts['sent'], array_map(strval(...), array_keys($counts['classes'])));
        }
        if ($facts->cleartextSent > 0) {
            $factors[] = $this->factor(self::HINT_CLEARTEXT, 0, $facts->cleartextSent);
        }
        $profiles = array_values(array_filter($overdueProfiles, static fn (string $profile): bool => ($facts->profiles[$profile] ?? 0) > 0));
        if ($profiles !== []) {
            $factors[] = $this->factor(self::HINT_REVIEW, 0, array_sum(array_map(static fn (string $profile): int => $facts->profiles[$profile], $profiles)), $profiles);
        }
        if (count($facts->destinations) >= self::MANY_DESTINATIONS) {
            $factors[] = $this->factor(self::HINT_DESTINATIONS, 0, count($facts->destinations));
        }
        if ($facts->unusualPortSent > 0) {
            $factors[] = $this->factor(self::HINT_PORT, 0, $facts->unusualPortSent);
        }
        $order = array_flip(array_keys(self::LEVELS));
        usort(
            $factors,
            static fn (RiskFactor $left, RiskFactor $right): int => [self::rank($right->level), $order[$left->id] ?? count($order), $left->id]
                <=> [self::rank($left->level), $order[$right->id] ?? count($order), $right->id],
        );

        return new RiskAssessment($factors === [] ? self::LEVEL_NONE : $factors[0]->level, $factors);
    }

    /** Level of a factor: the higher one applies when at least one such request was sent. */
    public static function level(string $factor, bool $sent): string
    {
        return (self::LEVELS[$factor] ?? self::UNKNOWN)[$sent ? 'sent' : 'blocked'];
    }

    public static function rank(string $level): int
    {
        return match ($level) {
            self::LEVEL_CRITICAL => 4,
            self::LEVEL_HIGH     => 3,
            self::LEVEL_MEDIUM   => 2,
            self::LEVEL_LOW      => 1,
            default              => 0,
        };
    }

    /** @param list<string> $details */
    private function factor(string $id, int $blocked, int $sent, array $details = []): RiskFactor
    {
        sort($details, SORT_STRING);

        return new RiskFactor($id, self::level($id, $sent > 0), $blocked, $sent, $details);
    }
}
