<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Tests\Fixtures;

/** Stands in for StatisticsStatus where a test of the diagnosis has no database. */
final readonly class KnownStatistics
{
    public function __construct(private bool $enabled = true, private bool $tableAvailable = true) {}

    /** @return array{enabled:bool,tableAvailable:bool} */
    public function report(): array
    {
        return ['enabled' => $this->enabled, 'tableAvailable' => $this->tableAvailable];
    }
}
