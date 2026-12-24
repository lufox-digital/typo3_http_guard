<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use SensitiveParameter;

/**
 * A remote path as a list of literal segments.
 *
 * The path is absolute on the server as the account sees it. This library interprets nothing in
 * it: no percent-encoding and no wildcard. A path that a server could read in a second way is
 * rejected: a dot segment, an empty segment, a segment that starts with "~" (home-directory
 * expansion) or that starts or ends with a space, a backslash, and every control character, which
 * would end a protocol command or start a second one.
 *
 * @internal
 */
final readonly class RemotePath
{
    /** @param list<string> $segments */
    private function __construct(#[SensitiveParameter] public array $segments) {}

    public static function file(#[SensitiveParameter] string $path): self
    {
        // "/" and a trailing slash leave an empty segment, which the split refuses.
        return new self(self::split($path));
    }

    /** "/" alone is the root directory. Behind a directory name one trailing slash is accepted. */
    public static function directory(#[SensitiveParameter] string $path): self
    {
        if ($path === '/') {
            return new self([]);
        }

        return new self(self::split(str_ends_with($path, '/') ? substr($path, 0, -1) : $path));
    }

    /** The path in URI form: every segment percent-encoded on its own. */
    public function encoded(): string
    {
        return '/' . implode('/', array_map(rawurlencode(...), $this->segments));
    }

    /** The literal path as a single command argument. */
    public function literal(): string
    {
        return '/' . implode('/', $this->segments);
    }

    /** @return non-empty-list<string> */
    private static function split(#[SensitiveParameter] string $path): array
    {
        if ($path === '' || strlen($path) > 4096 || $path[0] !== '/' || preg_match('//u', $path) !== 1 || preg_match('/[\x00-\x1f\x7f\\\\]/', $path) === 1) {
            throw new PolicyException('invalid_target');
        }
        $segments = explode('/', substr($path, 1));
        foreach ($segments as $segment) {
            if (in_array($segment, ['', '.', '..'], true) || strlen($segment) > 255 || $segment[0] === ' ' || $segment[0] === '~' || str_ends_with($segment, ' ')) {
                throw new PolicyException('invalid_target');
            }
        }

        return $segments;
    }
}
