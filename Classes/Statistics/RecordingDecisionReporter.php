<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\LogWriterAwareReporterInterface;

/**
 * Passes every decision event to the decision log unchanged and counts it for the statistics.
 * The log applies sampling and rate limits; the statistics see every event.
 */
final readonly class RecordingDecisionReporter implements LogWriterAwareReporterInterface
{
    public function __construct(private DecisionReporterInterface $inner, private DecisionRecorder $recorder) {}

    public function writing(): array
    {
        return $this->inner instanceof LogWriterAwareReporterInterface ? $this->inner->writing() : [];
    }

    public function report(DecisionEvent $event, ?array $writing = null): void
    {
        try {
            if ($this->inner instanceof LogWriterAwareReporterInterface) {
                $this->inner->report($event, $writing);
            } else {
                $this->inner->report($event);
            }
        } finally {
            $this->recorder->record($event);
        }
    }
}
