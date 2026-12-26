<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionReporterInterface;

/**
 * Passes every decision event to the decision log unchanged and counts it for the statistics.
 * The log applies sampling and rate limits; the statistics see every event.
 *
 * @internal
 */
final readonly class RecordingDecisionReporter implements DecisionReporterInterface
{
    public function __construct(private DecisionReporterInterface $inner, private DecisionRecorder $recorder) {}

    public function report(DecisionEvent $event): void
    {
        try {
            $this->inner->report($event);
        } finally {
            $this->recorder->record($event);
        }
    }
}
