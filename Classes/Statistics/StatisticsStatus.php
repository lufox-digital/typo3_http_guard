<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

use Throwable;

/**
 * Whether decisions are recorded and whether their table can be used, for http-guard:doctor.
 * The table, or a column of it, is missing until "extension:setup" has run after an
 * installation or an update.
 *
 * @internal
 */
final readonly class StatisticsStatus
{
    public function __construct(private StatisticsConfiguration $configuration, private StatisticsRepository $repository) {}

    /** @return array{enabled:bool,tableAvailable:bool} */
    public function report(): array
    {
        try {
            $available = !$this->repository->isOutdated();
        } catch (Throwable) {
            $available = false;
        }

        return ['enabled' => $this->configuration->settings()->enabled, 'tableAvailable' => $available];
    }
}
