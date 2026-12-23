<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use RuntimeException;

/**
 * A bound connection was permitted but did not succeed, or the remote side failed a check.
 *
 * This is not a policy decision. The message holds a stable category only: no native error text,
 * no server reply, no path and no credential ever enters it.
 */
final class OutboundConnectionException extends RuntimeException
{
    public const CATEGORIES = [
        'connect_failed',
        'timeout',
        'tls_failed',
        'authentication_failed',
        'host_key_rejected',
        'remote_not_found',
        'remote_denied',
        'size_limit_exceeded',
        'transfer_failed',
    ];

    private readonly string $category;

    /** @param int $nativeCode libcurl error number of the failed transfer, or 0 */
    public function __construct(string $category, private readonly int $nativeCode = 0)
    {
        $this->category = in_array($category, self::CATEGORIES, true) ? $category : 'transfer_failed';
        parent::__construct('Outbound connection failed: ' . $this->category);
    }

    /**
     * The failure of a libcurl FTP or FTPS transfer, categorized by its libcurl error number.
     *
     * @internal
     */
    public static function forTransferError(int $nativeCode): self
    {
        return new self(
            match ($nativeCode) {
                5, 6, 7                                                        => 'connect_failed',
                28                                                             => 'timeout',
                35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91, 98 => 'tls_failed',
                67, 94                                                         => 'authentication_failed',
                19, 78                                                         => 'remote_not_found',
                9, 21, 25, 70, 73                                              => 'remote_denied',
                63                                                             => 'size_limit_exceeded',
                default                                                        => 'transfer_failed',
            },
            $nativeCode,
        );
    }

    public function category(): string
    {
        return $this->category;
    }

    public function nativeCode(): int
    {
        return $this->nativeCode;
    }
}
