<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

use Lufox\LfHttpGuard\Analysis\Period;
use Lufox\LfHttpGuard\Backend\Controller\ControlCenterController;

/*
 * The control center for outbound connections. Administrators only: the views name
 * extensions, destinations and endpoint profiles of the whole installation.
 */
return [
    'system_httpguard' => [
        'parent'         => 'system',
        'position'       => ['after' => '*'],
        'access'         => 'admin',
        'path'           => '/module/system/http-guard',
        'iconIdentifier' => 'module-lf-http-guard',
        'labels'         => 'LLL:EXT:lf_http_guard/Resources/Private/Language/locallang_mod.xlf',
        'routes'         => [
            '_default'     => ['target' => ControlCenterController::class . '::overviewAction'],
            'extensions'   => ['target' => ControlCenterController::class . '::extensionsAction'],
            'destinations' => ['target' => ControlCenterController::class . '::destinationsAction'],
            'violations'   => ['target' => ControlCenterController::class . '::violationsAction'],
            'profiles'     => ['target' => ControlCenterController::class . '::profilesAction'],
            'export'       => ['target' => ControlCenterController::class . '::exportAction', 'methods' => ['GET']],
        ],
        // The backend stores a period from the address with the settings of the user.
        'moduleData' => ['period' => Period::Day->value],
    ],
];
