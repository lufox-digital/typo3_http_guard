<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Client;

use GuzzleHttp\HandlerStack;
use Netresearch\HttpGuard\Transport\BoundaryMiddleware;
use Netresearch\HttpGuard\Transport\TerminalGuardMiddleware;

/** @internal */
final class DefaultStackProvider implements ClientStackProviderInterface
{
    public function create(BoundaryMiddleware $boundary, TerminalGuardMiddleware $terminal): ClientStackConfiguration
    {
        $stack = HandlerStack::create();
        $stack->push($boundary, BoundaryMiddleware::NAME);
        $stack->push($terminal, TerminalGuardMiddleware::NAME);

        return new ClientStackConfiguration($stack);
    }
}
