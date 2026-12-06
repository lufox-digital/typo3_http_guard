<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures;

use RuntimeException;

/**
 * A stream of the caller whose reads and writes throw. The error of a write quotes the bytes it
 * was given, as an error of a real stream wrapper may do.
 */
final class FailingStream
{
    private const SCHEME = 'nr-http-guard-failing';

    /** @var resource|null */
    public $context;

    /** @return resource */
    public static function open()
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        $stream = fopen(self::SCHEME . '://stream', 'r+b');
        if (!is_resource($stream)) {
            throw new RuntimeException('Cannot open the failing stream');
        }

        return $stream;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        throw new RuntimeException('The sink refused: ' . $data);
    }

    public function stream_read(int $count): string|false
    {
        throw new RuntimeException('The source failed');
    }

    public function stream_eof(): bool
    {
        return false;
    }
}
