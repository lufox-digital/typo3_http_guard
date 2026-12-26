<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

/** @internal Names the code that started the request a policy decision belongs to. */
interface CallerResolverInterface
{
    /**
     * A TYPO3 package key, a Composer package name, CallerResolver::PROJECT or
     * CallerResolver::UNKNOWN. Null marks a diagnostic evaluation, which is not a request and
     * must not be counted.
     */
    public function resolve(): ?string;
}
