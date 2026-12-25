<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\HttpGuard\Client;

use Lufox\HttpGuard\RequestPolicyContext;
use Lufox\HttpGuard\Transport\TransferDriverInterface;

/** @internal Credential-free transport and its inseparable progress driver. */
final readonly class GuardedClientBinding
{
    public function __construct(
        public \GuzzleHttp\Client $client,
        public TransferDriverInterface $driver,
        public RequestPolicyContext $context,
    ) {}
}
