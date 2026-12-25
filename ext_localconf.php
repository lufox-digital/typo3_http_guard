<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);
defined('TYPO3') or exit;

use Netresearch\NrHttpGuard\Http\RequestFactoryCompatibility;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

(static function (): void {
    if (!array_key_exists(RequestFactory::class, $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'] ?? [])) {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][RequestFactory::class] = ['className' => RequestFactoryCompatibility::replacementClass()];
    }
    // TYPO3 keeps the class that it found first for a name: an extension that is loaded earlier may already have created a request factory.
    GeneralUtility::flushInternalRuntimeCaches();
})();
