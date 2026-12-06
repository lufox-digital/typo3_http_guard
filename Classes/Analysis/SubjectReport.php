<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/** Usage and risk indicator of one extension or one destination in a period. */
final readonly class SubjectReport
{
    public const KIND_EXTENSION = 'extension';
    public const KIND_CORE      = 'core';
    public const KIND_LIBRARY   = 'library';
    public const KIND_PROJECT   = 'project';
    public const KIND_UNKNOWN   = 'unknown';
    public const KIND_HOST      = 'plain';
    public const KIND_HMAC      = 'hmac';
    public const KIND_NONE      = 'none';
    public const KIND_FOLDED    = 'folded';

    /**
     * @param string       $key     stable identifier: the caller label or "mode:identifier"
     * @param string       $label   text to show: the label, the host or a shortened identifier
     * @param string       $title   longer description: package title or full identifier
     * @param list<string> $aliases endpoint profiles whose origin host is this destination
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $kind,
        public string $title,
        public UsageFacts $facts,
        public RiskAssessment $assessment,
        public array $aliases = [],
    ) {}
}
