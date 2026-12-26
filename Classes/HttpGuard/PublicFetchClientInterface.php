<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Retrieves a public document from a URL that somebody else supplied, without any credentials.
 *
 * @api
 */
interface PublicFetchClientInterface
{
    /**
     * Follows redirects, also to another host, as long as each of them leads to a public address. An error status such
     * as 404 is a response, not an exception. A host name without an address is a refusal of the policy in enforce mode
     * (PolicyException::RESOLUTION_UNVERIFIED) and a server that cannot be reached in the other modes.
     *
     * @param UriInterface $uri    check the string with TargetNormalizer::assertRawUri() before this object is created from it
     * @param string       $method GET or HEAD
     *
     * @throws OutboundPolicyExceptionInterface when the policy refuses the URL, one of its addresses, a redirect or the method
     * @throws PublicFetchLimitException        when the answer is larger or takes longer than $limits allows, or is compressed more than once
     * @throws ClientExceptionInterface         when the server cannot be reached, breaks off its answer or redirects too often, or when the answer cannot be stored
     */
    public function fetch(
        UriInterface $uri,
        string $method = 'GET',
        PublicFetchLimits $limits = new PublicFetchLimits(),
    ): ResponseInterface;
}
