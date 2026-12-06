<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection;

use Netresearch\HttpGuard\SshHostKey;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SshHostKeyTest extends TestCase
{
    /** Published Ed25519 host key of github.com and the fingerprint GitHub documents for it. */
    private const PUBLISHED_KEY         = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';
    private const PUBLISHED_FINGERPRINT = 'SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU';

    public function testFingerprintUsesTheOpenSshPresentation(): void
    {
        $key = SshHostKey::parse(self::PUBLISHED_KEY);
        self::assertInstanceOf(SshHostKey::class, $key);
        self::assertSame('ssh-ed25519', $key->type);
        self::assertSame(self::PUBLISHED_KEY, $key->canonical);
        self::assertSame(self::PUBLISHED_FINGERPRINT, $key->fingerprint());
    }

    #[DataProvider('acceptedKeys')]
    public function testSupportedKeyTypesAreAccepted(string $value, string $type): void
    {
        $key = SshHostKey::parse($value);
        self::assertInstanceOf(SshHostKey::class, $key);
        self::assertSame($type, $key->type);
        self::assertSame($value, $key->canonical);
    }

    public static function acceptedKeys(): iterable
    {
        yield 'ed25519' => [HostKeys::ed25519(), 'ssh-ed25519'];
        yield 'rsa 2048' => [HostKeys::rsa(2048), 'ssh-rsa'];
        yield 'rsa 16384' => [HostKeys::rsa(16384), 'ssh-rsa'];
        foreach (['nistp256', 'nistp384', 'nistp521'] as $curve) {
            yield $curve => [HostKeys::ecdsa($curve), 'ecdsa-sha2-' . $curve];
        }
        // The size of an RSA key is the bit length of its modulus, not the byte length of the field.
        yield 'rsa 2049 bits' => [self::rsa("\x01\x00\x01", "\x01" . str_repeat('r', 256)), 'ssh-rsa'];
        yield 'rsa 16383 bits' => [self::rsa("\x01\x00\x01", "\x7f" . str_repeat('r', 2047)), 'ssh-rsa'];
        yield 'rsa exponent 3' => [self::rsa("\x03", "\x00\x80" . str_repeat('r', 383)), 'ssh-rsa'];
        yield 'rsa exponent with a set high bit' => [self::rsa("\x00\x80", "\x00\x80" . str_repeat('r', 383)), 'ssh-rsa'];
    }

    private static function rsa(string $exponent, string $modulus): string
    {
        return 'ssh-rsa ' . base64_encode(HostKeys::field('ssh-rsa') . HostKeys::field($exponent) . HostKeys::field($modulus));
    }

    public function testTheLengthLimitCountsTheWholeValue(): void
    {
        $key     = HostKeys::ed25519();
        $longest = $key . ' ' . str_repeat('c', 8192 - strlen($key) - 1);
        self::assertSame(8192, strlen($longest));
        self::assertSame($key, SshHostKey::parse($longest)?->canonical);
        self::assertNull(SshHostKey::parse($longest . 'c'));
    }

    public function testTheTypeComesFromTheBlobAndNotFromTheLabel(): void
    {
        $blob = base64_encode(HostKeys::rsaBlob());
        foreach (['rsa-sha2-512 ' . $blob, 'rsa-sha2-256 ' . $blob . ' comment@host', $blob] as $presented) {
            $key = SshHostKey::parse($presented);
            self::assertInstanceOf(SshHostKey::class, $key);
            self::assertSame('ssh-rsa', $key->type);
            self::assertSame('ssh-rsa ' . $blob, $key->canonical);
        }
        $pinned = SshHostKey::parse(HostKeys::rsa());
        self::assertInstanceOf(SshHostKey::class, $pinned);
        self::assertTrue($pinned->equals(SshHostKey::parse('rsa-sha2-512 ' . $blob)));
        self::assertFalse($pinned->equals(SshHostKey::parse(HostKeys::rsa(3072, 'x'))));
    }

    #[DataProvider('rejectedKeys')]
    public function testMalformedOrUnsupportedKeysAreRejected(string $value): void
    {
        self::assertNull(SshHostKey::parse($value));
    }

    public static function rejectedKeys(): iterable
    {
        $ed25519 = HostKeys::field('ssh-ed25519');
        yield 'empty' => [''];
        yield 'only a label' => ['ssh-ed25519'];
        yield 'not base64' => ['ssh-ed25519 !!!!'];
        yield 'non-canonical base64' => ['ssh-ed25519 ' . rtrim(base64_encode($ed25519 . HostKeys::field(str_repeat('a', 32))), '=') . '='];
        yield 'double space' => [str_replace(' ', '  ', HostKeys::ed25519())];
        yield 'leading space' => [' ' . HostKeys::ed25519()];
        yield 'four tokens' => [HostKeys::ed25519() . ' two comments'];
        yield 'control character' => [HostKeys::ed25519() . "\n"];
        yield 'oversized' => ['ssh-ed25519 ' . str_repeat('A', 8192)];
        yield 'short ed25519 key' => ['ssh-ed25519 ' . base64_encode($ed25519 . HostKeys::field(str_repeat('a', 31)))];
        yield 'trailing bytes' => ['ssh-ed25519 ' . base64_encode($ed25519 . HostKeys::field(str_repeat('a', 32)) . 'x')];
        yield 'truncated length field' => ['ssh-ed25519 ' . base64_encode($ed25519 . "\x00\x00")];
        yield 'length beyond the blob' => ['ssh-ed25519 ' . base64_encode($ed25519 . pack('N', 64) . str_repeat('a', 32))];
        yield 'dsa' => ['ssh-dss ' . base64_encode(HostKeys::field('ssh-dss') . HostKeys::field('p') . HostKeys::field('q') . HostKeys::field('g') . HostKeys::field('y'))];
        yield 'rsa 1024' => [HostKeys::rsa(1024)];
        yield 'rsa above the limit' => [HostKeys::rsa(16392)];
        yield 'rsa negative modulus' => ['ssh-rsa ' . base64_encode(HostKeys::field('ssh-rsa') . HostKeys::field("\x01\x00\x01") . HostKeys::field("\x80" . str_repeat('r', 383)))];
        yield 'rsa padded modulus' => ['ssh-rsa ' . base64_encode(HostKeys::field('ssh-rsa') . HostKeys::field("\x01\x00\x01") . HostKeys::field("\x00\x00\x80" . str_repeat('r', 383)))];
        yield 'rsa empty exponent' => ['ssh-rsa ' . base64_encode(HostKeys::field('ssh-rsa') . HostKeys::field('') . HostKeys::field("\x00\x80" . str_repeat('r', 383)))];
        yield 'ecdsa curve mismatch' => ['ecdsa-sha2-nistp256 ' . base64_encode(HostKeys::field('ecdsa-sha2-nistp256') . HostKeys::field('nistp384') . HostKeys::field("\x04" . str_repeat('e', 64)))];
        yield 'ecdsa compressed point' => ['ecdsa-sha2-nistp256 ' . base64_encode(HostKeys::field('ecdsa-sha2-nistp256') . HostKeys::field('nistp256') . HostKeys::field("\x02" . str_repeat('e', 64)))];
        yield 'ecdsa wrong point size' => ['ecdsa-sha2-nistp256 ' . base64_encode(HostKeys::field('ecdsa-sha2-nistp256') . HostKeys::field('nistp256') . HostKeys::field("\x04" . str_repeat('e', 96)))];
        yield 'control character in the comment' => [HostKeys::ed25519() . " com\x7fment"];
        yield 'line break after the comment' => [HostKeys::ed25519() . " comment\n"];
        yield 'tab instead of a space' => [str_replace(' ', "\t", HostKeys::ed25519())];
        yield 'label that is not ASCII' => ["ssh-ed25519\xc3\xa4 " . explode(' ', HostKeys::ed25519())[1]];
        yield 'trailing space' => [HostKeys::ed25519() . ' '];
        yield 'type field only' => ['ssh-ed25519 ' . base64_encode($ed25519)];
        yield 'empty type field' => [base64_encode(HostKeys::field('') . HostKeys::field(str_repeat('a', 32)))];
        yield 'ed25519 with a third field' => ['ssh-ed25519 ' . base64_encode($ed25519 . HostKeys::field(str_repeat('a', 32)) . HostKeys::field(''))];
        yield 'length one byte beyond the blob' => ['ssh-ed25519 ' . base64_encode($ed25519 . pack('N', 33) . str_repeat('a', 32))];
        yield 'rsa 2047 bits' => [self::rsa("\x01\x00\x01", "\x7f" . str_repeat('r', 255))];
        yield 'rsa 16385 bits' => [self::rsa("\x01\x00\x01", "\x01" . str_repeat('r', 2048))];
        yield 'rsa zero exponent' => [self::rsa("\x00", "\x00\x80" . str_repeat('r', 383))];
        yield 'rsa padded exponent' => [self::rsa("\x00\x01", "\x00\x80" . str_repeat('r', 383))];
        yield 'rsa negative exponent' => [self::rsa("\x80", "\x00\x80" . str_repeat('r', 383))];
        yield 'rsa modulus padded once' => [self::rsa("\x01\x00\x01", "\x00\x7f" . str_repeat('r', 383))];
        yield 'rsa zero modulus' => [self::rsa("\x01\x00\x01", "\x00")];
        yield 'rsa without a modulus' => ['ssh-rsa ' . base64_encode(HostKeys::field('ssh-rsa') . HostKeys::field("\x01\x00\x01"))];
        yield 'rsa with a fourth field' => ['ssh-rsa ' . base64_encode(HostKeys::rsaBlob() . HostKeys::field(''))];
        yield 'ecdsa without a point' => ['ecdsa-sha2-nistp256 ' . base64_encode(HostKeys::field('ecdsa-sha2-nistp256') . HostKeys::field('nistp256'))];
        yield 'ecdsa with a fourth field' => ['ecdsa-sha2-nistp256 ' . base64_encode(HostKeys::field('ecdsa-sha2-nistp256') . HostKeys::field('nistp256') . HostKeys::field("\x04" . str_repeat('e', 64)) . HostKeys::field(''))];
        yield 'ecdsa on an unsupported curve' => ['ecdsa-sha2-nistp224 ' . base64_encode(HostKeys::field('ecdsa-sha2-nistp224') . HostKeys::field('nistp224') . HostKeys::field("\x04"))];
        yield 'ecdsa type with a suffix' => ['ecdsa-sha2-nistp256x ' . base64_encode(HostKeys::field('ecdsa-sha2-nistp256x') . HostKeys::field('nistp256x') . HostKeys::field("\x04" . str_repeat('e', 64)))];
        yield 'security key type' => ['sk-ssh-ed25519@openssh.com ' . base64_encode(HostKeys::field('sk-ssh-ed25519@openssh.com') . HostKeys::field(str_repeat('a', 32)) . HostKeys::field('ssh:'))];
    }
}
