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
     * @param float $seconds        the longest time for the whole fetch with its redirects and name lookups
     * @param float $connectSeconds the longest time to establish one connection
     *
     * @throws InvalidArgumentException for less than one byte or one millisecond
     */
    public function __construct(
        public int $maxBytes = 10_485_760,
        public float $seconds = 30.0,
        public float $connectSeconds = 10.0,
    ) {
        // Guzzle takes a time below one millisecond for 0, which means no limit.
        if ($maxBytes < 1 || !is_finite($seconds) || $seconds < 0.001 || !is_finite($connectSeconds) || $connectSeconds < 0.001) {
            throw new InvalidArgumentException('The limits of a Public Fetch must be finite: at least 1 byte and 0.001 seconds');
        }
    }
}
