<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

$EM_CONF['early_client'] = [
    'title'       => 'Early client',
    'description' => 'Test fixture: an extension that takes the HTTP client of the container and sends a request while TYPO3 starts',
    'category'    => 'misc',
    'state'       => 'stable',
    'version'     => '1.0.0',
    'constraints' => ['depends' => [], 'conflicts' => [], 'suggests' => []],
];
