<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Core\Fixtures;

use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use TYPO3\CMS\Core\Core\Event\BootCompletedEvent;
use TYPO3\CMS\Core\Http\RequestFactory;

/** A listener that sends a request as soon as TYPO3 has started, such as one that reports to a monitoring service. */
final class RequestAfterTheBoot
{
    /** @var list<string> the reason codes of the refusals */
    public static array $reasons = [];

    public function __construct(private readonly RequestFactory $requests) {}

    public function __invoke(BootCompletedEvent $event): void
    {
        try {
            $this->requests->request('http://127.0.0.1:9/');
        } catch (OutboundPolicyExceptionInterface $exception) {
            self::$reasons[] = $exception->reasonCode();
        }
    }
}
