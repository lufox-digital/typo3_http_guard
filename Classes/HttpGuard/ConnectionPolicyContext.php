<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

/**
 * Policy context of one bound non-HTTP connection.
 *
 * It is a type of its own: an HTTP request context cannot be passed where a connection context is
 * expected, and the registry never validates one kind as the other.
 *
 * @internal
 */
final readonly class ConnectionPolicyContext
{
    public function __construct(
        public string $mode,
        public string $policyRevision,
        public ClientScope $clientScope,
        public EndpointGrant $connectionGrant,
    ) {}
}
