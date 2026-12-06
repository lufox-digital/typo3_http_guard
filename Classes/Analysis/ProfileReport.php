<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** A configured endpoint profile with its review state and the decisions observed for it. */
final readonly class ProfileReport
{
    public const STATUS_REVIEW_OVERDUE = 'review_overdue';
    public const STATUS_EXPIRED        = 'expired';
    public const STATUS_EXPIRES_SOON   = 'expires_soon';
    public const STATUS_UNUSED         = 'unused';
    public const STATUS_NOT_CONFIGURED = 'not_configured';
    public const STATUS_OK             = 'ok';

    /** Days before expiry from which a profile is reported as expiring soon. */
    public const EXPIRY_WARNING_DAYS = 30;

    /**
     * @param list<string> $methods
     * @param list<string> $statuses STATUS_* values, most urgent first
     */
    public function __construct(
        public string $id,
        public bool $configured,
        public string $origin,
        public string $owner,
        public string $purpose,
        public array $methods,
        public string $redirects,
        public string $reviewAfter,
        public string $expiresAt,
        public array $statuses,
        public UsageFacts $facts,
    ) {}

    public function urgent(): bool
    {
        return array_intersect($this->statuses, [self::STATUS_REVIEW_OVERDUE, self::STATUS_EXPIRED, self::STATUS_NOT_CONFIGURED]) !== [];
    }
}
