<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

defined('TYPO3') or exit;

// Extensions build API clients here. TYPO3 has no database connection at this point.
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['early_request']['factory'] = GeneralUtility::makeInstance(RequestFactory::class)::class;
try {
    GeneralUtility::makeInstance(RequestFactory::class)->request('http://127.0.0.1:9/early');
} catch (OutboundPolicyExceptionInterface $exception) {
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['early_request']['reason'] = $exception->reasonCode();
}
