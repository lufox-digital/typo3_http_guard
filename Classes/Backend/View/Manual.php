<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

/** Sections of the manual that the control center links to. */
enum Manual: string
{
    case Setup        = 'ControlCenter/Index.html#control-center-setup';
    case Scope        = 'ControlCenter/Index.html#control-center-scope';
    case Levels       = 'ControlCenter/Levels.html#control-center-risk';
    case Attribution  = 'ControlCenter/Levels.html#control-center-attribution';
    case Destinations = 'ControlCenter/Statistics.html#control-center-destinations';
    case Reasons      = 'Operations/Reasons.html#operations-reasons';
    case Rollout      = 'Operations/Index.html#operations-rollout';
    case Endpoints    = 'Configuration/Endpoints.html#configuration-endpoints';
    case Tls          = 'Configuration/Options.html#configuration-redirect-tls';

    private const BASE = 'https://docs.typo3.org/p/netresearch/nr-http-guard/main/';

    /** @param string $language "de" or "en" */
    public function url(string $language): string
    {
        return self::BASE . ($language === 'de' ? 'de-de' : 'en-us') . '/' . $this->value;
    }
}
