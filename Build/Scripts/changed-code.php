<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

/*
 * Reads file names, each followed by a NUL byte, and prints those whose code differs from the given commit. Comments,
 * layout, the namespace and the imports do not count: they change no mutant, so the mutation measurement of such a class
 * would only repeat itself.
 *
 * Usage: git diff --name-only -z <commit> HEAD -- Classes | php Build/Scripts/changed-code.php <commit>
 */
$code = static function (string $source): array {
    $code   = [];
    $head   = true;
    $import = false;
    foreach (PhpToken::tokenize($source) as $token) {
        if ($token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
            continue;
        }
        // Inside of a class "use" adds a trait or hands variables to a closure, and that is code.
        $head   = $head && !$token->is([T_CLASS, T_ENUM, T_INTERFACE, T_TRAIT]);
        $import = $head && ($import || $token->is([T_NAMESPACE, T_USE]));
        if (!$import) {
            $code[] = [$token->id, $token->text];
        }
        $import = $import && $token->text !== ';';
    }

    return $code;
};
foreach (array_filter(explode("\0", (string) stream_get_contents(STDIN))) as $file) {
    // The commit and the name are one quoted argument. A new or renamed file gives no output and counts as changed.
    // nosemgrep: php.lang.security.exec-use.exec-use
    $earlier = shell_exec('git show ' . escapeshellarg($argv[1] . ':' . $file) . ' 2>/dev/null');
    if (!is_string($earlier) || $code($earlier) !== $code((string) file_get_contents($file))) {
        echo $file, "\0";
    }
}
