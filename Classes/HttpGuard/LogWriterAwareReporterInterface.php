<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

/**
 * A reporter that knows what its log writer records at this moment. Whoever wraps such a reporter has to pass the list
 * on. Otherwise a log writer that sends each record without waiting gets one more record for each of its own requests.
 *
 * @internal
 */
interface LogWriterAwareReporterInterface extends DecisionReporterInterface
{
    /**
     * The decisions that the logger writes at this moment. A request that starts now is one of the log writer, but the
     * guard may decide about it only when the writer has returned. This list then belongs to its decision.
     *
     * @return array<string,true>
     */
    public function writing(): array;

    /** @param array<string,true>|null $writing the list of writing() at the start of the request, null for the current one */
    public function report(DecisionEvent $event, ?array $writing = null): void;
}
