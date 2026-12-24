<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

/** @internal Sections of the manual that the control center links to. */
enum Manual: string
{
    case Setup             = 'ControlCenter/Index.html#control-center-setup';
    case Scope             = 'ControlCenter/Index.html#control-center-scope';
    case Levels            = 'ControlCenter/Levels.html#control-center-risk';
    case Attribution       = 'ControlCenter/Levels.html#control-center-attribution';
    case Destinations      = 'ControlCenter/Statistics.html#control-center-destinations';
    case Doctor            = 'Operations/Cli.html#operations-cli-doctor';
    case Reasons           = 'Operations/Reasons.html#operations-reasons';
    case ConnectionReasons = 'Connections/Operations.html#connections-operations-reasons';
    case Rollout           = 'AdministratorGuide/Setup.html#operations-rollout';
    case Endpoints         = 'Configuration/Endpoints.html#configuration-endpoints';
    case Connections       = 'Connections/Configuration.html#connections-configuration';
    case Tls               = 'Configuration/Options.html#configuration-redirect-tls';

    private const BASE = 'https://docs.typo3.org/p/netresearch/nr-http-guard/';

    /**
     * The manual exists once for each minor version. Pages move between versions, so a release
     * links to its own manual, and any other version to that of the main branch.
     *
     * @param string $language "de" or "en"
     * @param string $version  version of the installed extension
     */
    public function url(string $language, string $version = ''): string
    {
        $manual = preg_match('/^v?([0-9]+\.[0-9]+)\.[0-9]+$/D', $version, $parts) === 1 ? $parts[1] : 'main';

        return self::BASE . $manual . '/' . ($language === 'de' ? 'de-de' : 'en-us') . '/' . $this->value;
    }
}
