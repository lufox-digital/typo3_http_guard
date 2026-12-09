<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures;

/** Builds syntactically valid SSH public key blobs. They belong to no real server. */
final class HostKeys
{
    public static function ed25519(string $fill = 'a'): string
    {
        return 'ssh-ed25519 ' . base64_encode(self::field('ssh-ed25519') . self::field(str_repeat($fill, 32)));
    }

    public static function rsa(int $bits = 3072, string $fill = 'r', string $label = 'ssh-rsa'): string
    {
        return $label . ' ' . base64_encode(self::rsaBlob($bits, $fill));
    }

    public static function rsaBlob(int $bits = 3072, string $fill = 'r'): string
    {
        // The high bit of the first magnitude byte is set, so the mpint needs its leading zero byte.
        return self::field('ssh-rsa') . self::field("\x01\x00\x01") . self::field("\x00\x80" . str_repeat($fill, intdiv($bits, 8) - 1));
    }

    public static function ecdsa(string $curve = 'nistp256', string $fill = 'e'): string
    {
        $bytes = ['nistp256' => 32, 'nistp384' => 48, 'nistp521' => 66][$curve];

        return 'ecdsa-sha2-' . $curve . ' ' . base64_encode(
            self::field('ecdsa-sha2-' . $curve) . self::field($curve) . self::field("\x04" . str_repeat($fill, 2 * $bytes)),
        );
    }

    public static function field(string $value): string
    {
        return pack('N', strlen($value)) . $value;
    }
}
