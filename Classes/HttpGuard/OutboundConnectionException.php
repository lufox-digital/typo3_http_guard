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
 *
 * @api
 */
final class OutboundConnectionException extends RuntimeException
{
    public const CONNECT_FAILED        = 'connect_failed';
    public const TIMEOUT               = 'timeout';
    public const TLS_FAILED            = 'tls_failed';
    public const AUTHENTICATION_FAILED = 'authentication_failed';
    public const HOST_KEY_REJECTED     = 'host_key_rejected';
    public const REMOTE_NOT_FOUND      = 'remote_not_found';
    public const REMOTE_DENIED         = 'remote_denied';
    public const SIZE_LIMIT_EXCEEDED   = 'size_limit_exceeded';
    public const TRANSFER_FAILED       = 'transfer_failed';

    /** Every category. A new version can add one, but gives none of them another meaning. */
    public const CATEGORIES = [
        self::CONNECT_FAILED,
        self::TIMEOUT,
        self::TLS_FAILED,
        self::AUTHENTICATION_FAILED,
        self::HOST_KEY_REJECTED,
        self::REMOTE_NOT_FOUND,
        self::REMOTE_DENIED,
        self::SIZE_LIMIT_EXCEEDED,
        self::TRANSFER_FAILED,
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
