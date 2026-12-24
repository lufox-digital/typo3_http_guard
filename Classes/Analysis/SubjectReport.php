<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** @internal What the counters of a period say about one extension or one destination. */
final readonly class SubjectReport
{
    public const KIND_EXTENSION = 'extension';
    public const KIND_CORE      = 'core';
    public const KIND_LIBRARY   = 'library';
    public const KIND_PROJECT   = 'project';
    public const KIND_UNKNOWN   = 'unknown';

    /**
     * @param string           $key         stable identifier: the caller label or Destination::key()
     * @param string           $kind        KIND_* value, for a destination a StatisticsEntry::HOST_* value
     * @param string           $title       title of the package, empty for a destination
     * @param Destination|null $destination the destination, null for an extension
     * @param list<string>     $profiles    profiles with this destination as their address
     */
    public function __construct(
        public string $key,
        public string $kind,
        public string $title,
        public UsageFacts $facts,
        public RiskAssessment $assessment,
        public ?Destination $destination = null,
        public array $profiles = [],
    ) {}
}
