<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Http;

/** @internal */
final class GuardedRequestFactory13 extends \TYPO3\CMS\Core\Http\RequestFactory
{
    use RawRequestGuardTrait;
}
