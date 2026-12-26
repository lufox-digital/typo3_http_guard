<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

/** @internal */
final readonly class PolicyDecision
{
    public function __construct(
        public string $mode,
        public string $decision,
        public ?string $reasonCode,
        public ?string $profileId,
        public string $policyRevision,
    ) {}

    /**
     * The decision that a refusal is in a mode. A target or a transport that cannot be verified says nothing about
     * the policy, in no mode.
     *
     * @return 'deny'|'would_deny'|'unverifiable'
     */
    public static function refusal(string $mode, string $reasonCode): string
    {
        if (in_array($reasonCode, ['resolution_unverified', 'transport_unsupported'], true)) {
            return 'unverifiable';
        }

        return $mode === 'observe' ? 'would_deny' : 'deny';
    }
}
