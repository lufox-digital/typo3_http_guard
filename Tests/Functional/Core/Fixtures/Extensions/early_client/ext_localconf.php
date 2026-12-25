<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Psr\Http\Client\ClientInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

defined('TYPO3') or exit;

// Extensions build API clients here. HTTP Guard registers its handlers later, when TYPO3 has started.
(static function (): void {
    $reason = static function (callable $request): string {
        try {
            $request();

            return 'sent';
        } catch (OutboundPolicyExceptionInterface $exception) {
            return $exception->reasonCode();
        } catch (Throwable $exception) {
            return $exception::class;
        }
    };
    $client = GeneralUtility::makeInstance(ClientInterface::class);
    $target = 'http://127.0.0.1:9/';

    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['early_client'] = [
        'factory' => $reason(static fn () => GeneralUtility::makeInstance(RequestFactory::class)->request($target)),
        'reason'  => $reason(static fn () => $client->sendRequest(new Request('GET', $target))),
        'client'  => $client,
    ];
})();
