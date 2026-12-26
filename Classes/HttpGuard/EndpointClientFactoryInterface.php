<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use Psr\Http\Client\ClientInterface;

/**
 * Creates clients for systems that have an endpoint profile, also for internal ones.
 *
 * @api
 */
interface EndpointClientFactoryInterface
{
    /**
     * The client sends to the origin of the profile and to nothing else, and it follows no redirect. An error status
     * such as 404 is a response, not an exception.
     *
     * @param string $configuredEndpointId The ID of a profile. It belongs in the code or the service configuration of
     *                                     the project and is never taken from a request.
     *
     * @throws OutboundPolicyExceptionInterface when the policy has no such profile (grant_invalid). In enforce mode also
     *                                          when the profile has expired. ClientInterface::sendRequest() throws it when
     *                                          the profile does not permit a request.
     */
    public function forEndpoint(string $configuredEndpointId): ClientInterface;
}
