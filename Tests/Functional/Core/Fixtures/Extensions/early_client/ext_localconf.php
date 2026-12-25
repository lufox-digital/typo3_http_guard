<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Psr\Http\Client\ClientInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

defined('TYPO3') or exit;

// Extensions build API clients here. HTTP Guard registers its handlers later, when TYPO3 has started.
(static function (): void {
    $client = GeneralUtility::makeInstance(ClientInterface::class);
    try {
        $client->sendRequest(new Request('GET', 'http://127.0.0.1:9/'));
        $reason = 'sent';
    } catch (OutboundPolicyExceptionInterface $exception) {
        $reason = $exception->reasonCode();
    } catch (Throwable $exception) {
        $reason = $exception::class;
    }
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['early_client'] = ['client' => $client, 'reason' => $reason];
})();
