<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** A profile of the policy with its review state and its use, or a profile that only the counters name. */
final readonly class ProfileReport
{
    public const STATUS_EXPIRED        = 'expired';
    public const STATUS_EXPIRES_SOON   = 'expires_soon';
    public const STATUS_REVIEW_OVERDUE = 'review_overdue';
    public const STATUS_REVIEW_DUE     = 'review_due';
    public const STATUS_NOT_CONFIGURED = 'not_configured';
    public const STATUS_UNUSED         = 'unused';
    public const STATUS_OK             = 'ok';

    /** Days before the expiry or the review date from which a profile is reported. */
    public const WARNING_DAYS = 30;

    /** How soon a state needs an action, higher is more urgent. */
    private const URGENCY = [
        self::STATUS_EXPIRED        => 5,
        self::STATUS_EXPIRES_SOON   => 4,
        self::STATUS_REVIEW_OVERDUE => 3,
        self::STATUS_NOT_CONFIGURED => 2,
        self::STATUS_REVIEW_DUE     => 1,
    ];

    /**
     * @param bool                   $configured whether the policy still contains the profile; without it only the kind is known
     * @param non-empty-list<string> $statuses   STATUS_* values, most urgent first
     */
    public function __construct(
        public string $id,
        public bool $configured,
        public Profile $profile,
        public array $statuses,
        public UsageFacts $facts,
    ) {}

    public function urgency(): int
    {
        return self::URGENCY[$this->statuses[0]] ?? 0;
    }

    /**
     * After its expiry no decision names an endpoint profile any more: the guard refuses the grant
     * before it evaluates the request. Without a decision from the time before, a zero would say
     * that nobody uses the profile. The decisions about a connection still name the profile that
     * has expired.
     */
    public function countable(): bool
    {
        return $this->profile->kind === Profile::KIND_CONNECTION || $this->facts->total > 0 || !in_array(self::STATUS_EXPIRED, $this->statuses, true);
    }
}
