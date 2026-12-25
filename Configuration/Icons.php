<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

use TYPO3\CMS\Core\Imaging\IconProvider\SvgSpriteIconProvider;

/*
 * The sprite takes the text colour of the place it is shown in, also in dark mode. Both files
 * hold the same drawing: "source" serves the places that need the markup inline.
 */
return [
    'module-lf-http-guard' => [
        'provider' => SvgSpriteIconProvider::class,
        'sprite'   => 'EXT:lf_http_guard/Resources/Public/Icons/sprites.svg#module',
        'source'   => 'EXT:lf_http_guard/Resources/Public/Icons/module-http-guard.svg',
    ],
];
