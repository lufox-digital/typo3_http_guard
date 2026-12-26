<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

/**
 * Names everything in the checkout that does not belong to the TER package.
 *
 * Tailor 1.x inserts the entries into regular expressions, Tailor 2.1 quotes
 * them first. List plain names only: both versions read them alike. Both
 * compare a directory with the start of the path below the checkout and a file
 * with the end of its name, without regard to case. Tailor 1.x needs the escaped
 * slash, and Tailor 2.1 accepts it.
 *
 * Keep the four allow lists aligned with build-extension.py.
 * Tests/Build/test_ter_package.py compares the result for both versions.
 */
$root            = dirname(__DIR__);
$rootDirectories = ['Classes', 'Configuration', 'Documentation', 'Resources'];
$rootFiles       = [
    'composer.json',
    'ext_emconf.php',
    'ext_localconf.php',
    'ext_conf_template.txt',
    'ext_tables.sql',
    'README.md',
    'LICENSE.txt',
    'LICENSE-HttpGuard.txt',
    'LICENSES.md',
];
$corpus      = 'Resources/Private/HttpGuard/data/security-corpus';
$corpusFiles = [
    'README.md',
    'address-rules.json',
    'address-cases.json',
    'endpoint-cases.json',
    'uri-cases.json',
    'scenario-cases.json',
    'sources.json',
];

$excluded = ['directories' => [], 'files' => []];
foreach ([['', $rootDirectories, $rootFiles], [$corpus . '/', [], $corpusFiles]] as [$path, $allowedDirectories, $allowedFiles]) {
    $entries = scandir($root . '/' . $path);
    if ($entries === false) {
        throw new RuntimeException('Cannot read packaging source: ' . $root . '/' . $path);
    }
    foreach (array_diff($entries, ['.', '..']) as $name) {
        if (is_dir($root . '/' . $path . $name)) {
            if (!in_array($name, $allowedDirectories, true)) {
                $excluded['directories'][] = str_replace('/', '\/', $path . $name);
            }
        } elseif (!in_array($name, $allowedFiles, true)) {
            $excluded['files'][] = $name;
        }
    }
}

return $excluded;
