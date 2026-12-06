<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

use TYPO3\TestingFramework\Core\Testbase;

/*
 * Bootstrap of the backend module tests: a TYPO3 test instance on SQLite, built by the TYPO3
 * testing framework below the build directory. Nothing outside ".Build" is written.
 */
(static function (): void {
    require dirname(__DIR__, 2) . '/bootstrap.php';
    $root = getenv('TYPO3_PATH_ROOT');
    if (!is_string($root) || $root === '' || !is_file(rtrim($root, '/') . '/index.php')) {
        // The extension has no web directory of its own. The framework only asks for an entry script.
        $root = dirname(__DIR__, 3) . '/.Build/backend-tests';
        if (!is_dir($root) && !mkdir($root, 0o775, true) && !is_dir($root)) {
            throw new RuntimeException('The directory for the test instance cannot be created.');
        }
        if (!is_file($root . '/index.php')) {
            file_put_contents($root . '/index.php', "<?php\n");
        }
        putenv('TYPO3_PATH_ROOT=' . $root);
    }
    if (getenv('typo3DatabaseDriver') === false) {
        putenv('typo3DatabaseDriver=pdo_sqlite');
    }
    $testbase = new Testbase();
    $testbase->defineOriginalRootPath();
    $testbase->createDirectory(ORIGINAL_ROOT . 'typo3temp/var/tests');
    $testbase->createDirectory(ORIGINAL_ROOT . 'typo3temp/var/transient');
})();
