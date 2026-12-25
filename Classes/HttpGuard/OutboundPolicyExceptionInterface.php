<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use Psr\Http\Client\ClientExceptionInterface;

/**
 * HTTP Guard has refused a request, in most cases before anything was sent. A request may have reached a server when
 * its answer was a redirect that the policy does not permit, when it broke off its answer and Guzzle wanted to send the
 * request again, or when the last check found another address behind the connection than the approved ones. So do not
 * send a request again that must not arrive twice.
 *
 * @api
 */
interface OutboundPolicyExceptionInterface extends ClientExceptionInterface
{
    /** @return string one of the values in PolicyException::REASONS */
    public function reasonCode(): string;
}
