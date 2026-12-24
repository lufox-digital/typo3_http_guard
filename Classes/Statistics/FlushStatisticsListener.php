<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;

/**
 * Stores the counters of a Messenger worker between two messages. Such a process may run for
 * days and is often ended by a signal, so the end of the process is not the time to rely on.
 *
 * @internal
 */
#[AsEventListener('nr-http-guard/flush-statistics', event: WorkerRunningEvent::class)]
final readonly class FlushStatisticsListener
{
    public function __construct(private DecisionRecorder $recorder) {}

    public function __invoke(): void
    {
        $this->recorder->flushDue();
    }
}
