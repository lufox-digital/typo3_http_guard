<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\EventListener;

use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use TYPO3\CMS\Core\Cache\Event\CacheFlushEvent;
use TYPO3\CMS\Core\Information\Typo3Version;

/**
 * "cache:flush" starts although HTTP Guard could not register. It flushes the caches, but must not end as if
 * all was well: a deployment would go on with a site that answers every request with an error.
 *
 * @internal
 */
final readonly class CacheFlushListener
{
    /** @param string $errors where TYPO3 13 needs help: there the command ends with an exit code only */
    public function __construct(private DiagnosticBootState $boot, private string $errors = 'php://stderr') {}

    public function __invoke(CacheFlushEvent $event): void
    {
        if ($this->boot->failureReason === null) {
            return;
        }
        $cause   = $this->boot->failureExplanation === '' ? $this->boot->failureReason : $this->boot->failureExplanation;
        $message = 'The caches are flushed. HTTP Guard keeps TYPO3 from starting until this is corrected: ' . $cause;
        $event->addError($message);
        if ((new Typo3Version())->getMajorVersion() === 13) {
            file_put_contents($this->errors, $message . PHP_EOL);
        }
    }
}
