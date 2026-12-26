<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Backend\Fixtures;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;

/** A handler that answers every request with a redirect to another host, so that a test needs no network. */
final class RedirectingServer
{
    public static function handler(callable $next): callable
    {
        return static function () use ($next): PromiseInterface {
            unset($next);

            return Create::promiseFor(new Response(302, ['Location' => 'https://cdn.example/feed']));
        };
    }
}
