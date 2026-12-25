<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\HttpGuard;

/** @internal */
interface DecisionReporterInterface
{
    public function report(DecisionEvent $event): void;
}
