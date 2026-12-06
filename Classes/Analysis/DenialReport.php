<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** All decisions of a period that failed the policy with one reason code. */
final readonly class DenialReport
{
    /**
     * @param string            $factor         risk factor the reason contributes to, or an empty string
     * @param array<string,int> $addressClasses address class => decisions
     * @param array<string,int> $callers        caller label => decisions
     */
    public function __construct(
        public string $reason,
        public string $factor,
        public int $blocked,
        public int $notBlocked,
        public array $addressClasses,
        public array $callers,
        public int $destinations,
        public int $lastSeen,
    ) {}

    public function total(): int
    {
        return $this->blocked + $this->notBlocked;
    }
}
