<?php

/**
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: Lufox Digital GmbH
 */
$EM_CONF[$_EXTKEY] = [
    'title' => 'HTTP Guard',
    'description' => 'SSRF protection for outbound HTTP requests of TYPO3: denies private, loopback and cloud metadata addresses - by Lufox',
    'category' => 'services',
    'state' => 'alpha',
    'version' => '0.1.5',
    'autoload' => [
        'psr-4' => [
            'Lufox\LfHttpGuard\\' => 'Classes/',
            'Lufox\HttpGuard\\' => 'Classes/HttpGuard/',
        ],
    ],
    'constraints' => [
        'depends' => ['typo3' => '13.4.12-14.3.99', 'php' => '8.2.0-8.99.99'],
        'conflicts' => ['nr_http_guard' => ''],
        'suggests' => [
            'backend' => '',
        ],
    ],
    'author' => 'Lufox Digital GmbH',
    'author_email' => 'typo3@lufox.de',
    'author_company' => 'Lufox Digital GmbH',
];
