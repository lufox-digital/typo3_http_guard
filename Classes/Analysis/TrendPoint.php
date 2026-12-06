<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** Decisions of one hour or one day of a trend. */
final readonly class TrendPoint
{
    public function __construct(
        public int $start,
        public string $label,
        public int $allowed,
        public int $blocked,
        public int $notBlocked,
    ) {}

    public function total(): int
    {
        return $this->allowed + $this->blocked + $this->notBlocked;
    }
}
