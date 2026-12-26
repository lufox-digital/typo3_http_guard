<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\HttpGuard\Client;

use Lufox\HttpGuard\RequestPolicyContext;
use Lufox\HttpGuard\Transport\BoundaryMiddleware;
use Lufox\HttpGuard\Transport\TerminalGuardMiddleware;
use Lufox\HttpGuard\Transport\TransferDriverInterface;

/** @internal */
final readonly class MiddlewarePair
{
    public function __construct(
        public BoundaryMiddleware $boundary,
        public TerminalGuardMiddleware $terminal,
        public TransferDriverInterface $driver,
        public RequestPolicyContext $context,
    ) {}
}
