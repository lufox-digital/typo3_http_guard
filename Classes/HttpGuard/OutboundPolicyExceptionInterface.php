<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use Psr\Http\Client\ClientExceptionInterface;

/**
 * HTTP Guard has refused a request. Nothing was sent, or the answer was a redirect that the policy does not permit.
 *
 * @api
 */
interface OutboundPolicyExceptionInterface extends ClientExceptionInterface
{
    /** @return string one of the values in PolicyException::REASONS */
    public function reasonCode(): string;
}
