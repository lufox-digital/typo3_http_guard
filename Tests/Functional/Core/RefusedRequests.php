<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Core;

use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;

/** A request to this machine: one that the guard lets through by mistake finds a closed port and leaves nothing. */
trait RefusedRequests
{
    private const REFUSED = 'http://127.0.0.1:9/';

    /** The reason code with which the guard refuses what the callback sends, or null for a request that was sent. */
    private static function refusal(callable $request): ?string
    {
        try {
            $request();
        } catch (OutboundPolicyExceptionInterface $exception) {
            return $exception->reasonCode();
        }

        return null;
    }
}
