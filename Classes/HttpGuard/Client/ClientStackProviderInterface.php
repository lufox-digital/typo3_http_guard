<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\HttpGuard\Client;

use Lufox\HttpGuard\Transport\BoundaryMiddleware;
use Lufox\HttpGuard\Transport\TerminalGuardMiddleware;

/** @internal */
interface ClientStackProviderInterface
{
    public function create(BoundaryMiddleware $boundary, TerminalGuardMiddleware $terminal): ClientStackConfiguration;
}
