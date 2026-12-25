<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Http;

use Lufox\HttpGuard\PolicyEngine;
use Lufox\HttpGuard\PolicyException;
use Lufox\HttpGuard\PolicyRegistry;
use Lufox\LfHttpGuard\Configuration\ConfigurationLoader;

/** @internal Runs when the container creates an HTTP client of the TYPO3 Core, which is with its first request. */
final readonly class ContainerClientCheck
{
    public function __construct(
        private ConfigurationLoader $configuration,
        private PolicyEngine $policyEngine,
        private PolicyRegistry $policyRegistry,
    ) {}

    /** The client keeps the handlers that are registered now. Without those of the guard nothing would judge its requests. */
    public function assertRegistered(): void
    {
        if ($this->configuration->load()->mode !== 'enforce') {
            return;
        }
        try {
            MiddlewareRegistry::guardLayers();
        } catch (PolicyException $error) {
            $this->policyEngine->reportDiagnostic($this->policyRegistry->newContext(), 'deny', $error->reasonCode());
            throw $error;
        }
    }
}
