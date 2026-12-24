<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use InvalidArgumentException;

/**
 * How much one Public Fetch may take. The server is chosen by somebody else and may send a small compressed answer
 * that becomes very large, or one that never ends. The defaults suit a page or a document.
 *
 * @api
 */
final readonly class PublicFetchLimits
{
    /**
     * @param int   $maxBytes       the largest body, counted after it was decompressed
     * @param float $seconds        the longest time for the whole fetch with its redirects, without the name lookup
     * @param float $connectSeconds the longest time to establish one connection
     *
     * @throws InvalidArgumentException for a limit that is not positive
     */
    public function __construct(
        public int $maxBytes = 10_485_760,
        public float $seconds = 30.0,
        public float $connectSeconds = 10.0,
    ) {
        if ($maxBytes < 1 || !is_finite($seconds) || $seconds <= 0 || !is_finite($connectSeconds) || $connectSeconds <= 0) {
            throw new InvalidArgumentException('Every limit of a Public Fetch must be a finite number above 0');
        }
    }
}
