<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

/*
 * Reads file names, each followed by a NUL byte, and prints those whose code differs from the given commit. Comments,
 * layout and the former names of the namespaces do not count: they change no mutant, so the mutation measurement of such
 * a class would only repeat itself. Classes that the configuration of the measurement leaves out are not printed either.
 *
 * Usage: git diff --name-only -z <commit> HEAD -- Classes | php Build/Scripts/changed-code.php <commit>
 */
$code = static function (string $source): array {
    $code = [];
    foreach (PhpToken::tokenize($source) as $token) {
        if (!$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
            $code[] = [$token->id, $token->text];
        }
    }

    return $code;
};
$configuration = json_decode((string) file_get_contents('infection.native.json5'), true, flags: JSON_THROW_ON_ERROR);
$excluded      = array_map(static fn (string $name): string => 'Classes/' . $name, $configuration['source']['excludes'] ?? []);
foreach (array_diff(array_filter(explode("\0", (string) stream_get_contents(STDIN))), $excluded) as $file) {
    // The commit and the name are one quoted argument. A new or renamed file gives no output and counts as changed.
    // nosemgrep: php.lang.security.exec-use.exec-use
    $earlier = shell_exec('git show ' . escapeshellarg($argv[1] . ':' . $file) . ' 2>/dev/null');
    if (is_string($earlier)) {
        $earlier = strtr($earlier, ['Netresearch\NrHttpGuard' => 'Lufox\LfHttpGuard', 'Netresearch\HttpGuard' => 'Lufox\HttpGuard']);
    }
    if (!is_string($earlier) || $code($earlier) !== $code((string) file_get_contents($file))) {
        echo $file, "\0";
    }
}
