<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;

/**
 * A request that the policy refuses, or a configuration that the guard cannot use.
 *
 * It is a TransferException of Guzzle, because the TYPO3 Core and extensions catch that one when a
 * server cannot be reached: a refused request then ends in the way they are prepared for. It is no
 * ConnectException, because retry middleware commonly repeats that one.
 *
 * @api
 */
final class PolicyException extends TransferException implements OutboundPolicyExceptionInterface
{
    public const INVALID_TARGET        = 'invalid_target';
    public const SCHEME_FORBIDDEN      = 'scheme_forbidden';
    public const AUTHORITY_MISMATCH    = 'authority_mismatch';
    public const ADDRESS_FORBIDDEN     = 'address_forbidden';
    public const RESOLUTION_UNVERIFIED = 'resolution_unverified';
    public const RESOLUTION_LIMIT      = 'resolution_limit';
    public const ENDPOINT_MISMATCH     = 'endpoint_mismatch';
    public const GRANT_INVALID         = 'grant_invalid';
    public const TRANSPORT_UNSUPPORTED = 'transport_unsupported';
    public const PROXY_UNSUPPORTED     = 'proxy_unsupported';
    public const OPTION_FORBIDDEN      = 'option_forbidden';
    public const REDIRECT_FORBIDDEN    = 'redirect_forbidden';
    public const CONFIGURATION_INVALID = 'configuration_invalid';

    /** Every code. A new version can add one, but gives none of them another meaning. */
    public const REASONS = [
        self::INVALID_TARGET,
        self::SCHEME_FORBIDDEN,
        self::AUTHORITY_MISMATCH,
        self::ADDRESS_FORBIDDEN,
        self::RESOLUTION_UNVERIFIED,
        self::RESOLUTION_LIMIT,
        self::ENDPOINT_MISMATCH,
        self::GRANT_INVALID,
        self::TRANSPORT_UNSUPPORTED,
        self::PROXY_UNSUPPORTED,
        self::OPTION_FORBIDDEN,
        self::REDIRECT_FORBIDDEN,
        self::CONFIGURATION_INVALID,
    ];

    /**
     * @param string $explanation What is wrong and what is expected, in sentences. An exception ends in logs and on
     *                            pages: the text names options, keys and classes, never a configured value or a URL.
     */
    public function __construct(private readonly string $reason, public readonly string $explanation = '')
    {
        if (!in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException('Unknown policy reason');
        }
        parent::__construct('Outbound HTTP policy: ' . $reason . ($explanation === '' ? '' : '. ' . $explanation), ...$this->request('GuzzleHttp\Exception\ResponseException'));
    }

    public function reasonCode(): string
    {
        return $this->reason;
    }

    /**
     * An empty request. The refused one is not handed on: a log of the exception would then hold its address, headers
     * and body.
     *
     * Code that catches every exception of Guzzle commonly calls this method and the next one. In Guzzle 7 the exceptions
     * of a failed connection and of a failed request have both, but TransferException has neither.
     */
    public function getRequest(): RequestInterface
    {
        return new Request('GET', '');
    }

    /** @return array<string,mixed> what libcurl reported: nothing, because it had no part in the refusal */
    public function getHandlerContext(): array
    {
        return [];
    }

    /**
     * What TransferException takes after the message: a request from Guzzle 8 on, which also brought the
     * given class, and nothing before. The version number does not decide, because a refusal also has to
     * say that a version is not supported.
     *
     * @return ($sinceGuzzle8 is class-string ? array{RequestInterface} : array{})
     */
    private function request(string $sinceGuzzle8): array
    {
        return class_exists($sinceGuzzle8) ? [$this->getRequest()] : [];
    }
}
