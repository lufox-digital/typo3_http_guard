<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

$EM_CONF['other_extension'] = [
    'title'       => 'Other extension',
    'description' => 'Test fixture: an extension that replaces a service of TYPO3 and sends a request when TYPO3 has started',
    'category'    => 'misc',
    'state'       => 'stable',
    'version'     => '1.0.0',
    'constraints' => ['depends' => ['nr_http_guard' => ''], 'conflicts' => [], 'suggests' => []],
];
