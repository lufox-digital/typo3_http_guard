<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

/**
 * One SSH server public key in the OpenSSH wire encoding (RFC 4253 section 6.6, RFC 5656, RFC 8709).
 *
 * The key type is always read from the binary blob. A textual algorithm label next to the blob is
 * presentation only, because SSH libraries print the signature algorithm there for RSA keys.
 *
 * @internal
 */
final readonly class SshHostKey
{
    /** Bytes of one coordinate of the uncompressed curve point, by key type. */
    private const ECDSA_COORDINATE_BYTES = ['ecdsa-sha2-nistp256' => 32, 'ecdsa-sha2-nistp384' => 48, 'ecdsa-sha2-nistp521' => 66];

    /**
     * @param string $type      Key type stored inside the blob
     * @param string $blob      Binary public key blob
     * @param string $canonical "<key type> <base64 blob>"
     */
    private function __construct(public string $type, public string $blob, public string $canonical) {}

    /** Accepts "<label> <base64>" with one optional trailing comment, or the bare base64 blob. */
    public static function parse(string $value): ?self
    {
        // One to three tokens of printable ASCII with single spaces between them.
        if (strlen($value) > 8192 || preg_match('/^[\x21-\x7e]+(?: [\x21-\x7e]+){0,2}$/D', $value) !== 1) {
            return null;
        }
        $tokens  = explode(' ', $value);
        $encoded = $tokens[1] ?? $tokens[0];
        // Strict decoding still skips white space and missing padding, so the round trip is the
        // check: only the canonical encoding of the blob passes.
        $blob = base64_decode($encoded, true);
        if ($blob === false || base64_encode($blob) !== $encoded) {
            return null;
        }
        $type = self::typeOf($blob);

        return $type === null ? null : new self($type, $blob, $type . ' ' . $encoded);
    }

    /**
     * The key a server presented, provided it is one of the pinned keys; otherwise null.
     *
     * @param mixed        $presented What an SSH library reported: only a string can be a key
     * @param list<string> $pinned    Pinned "<key type> <base64>" keys of a profile
     */
    public static function pinned(mixed $presented, array $pinned): ?self
    {
        $key = is_string($presented) ? self::parse($presented) : null;
        if (!$key instanceof self) {
            return null;
        }
        $matched = false;
        foreach ($pinned as $candidate) {
            $other = self::parse($candidate);
            // No early exit: the comparison time does not depend on the position of the match.
            $matched = $other instanceof self && $other->equals($key) || $matched;
        }

        return $matched ? $key : null;
    }

    /** OpenSSH presentation of the SHA-256 fingerprint. It is not a secret. */
    public function fingerprint(): string
    {
        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $this->blob, true)), '=');
    }

    public function equals(self $other): bool
    {
        return hash_equals($this->blob, $other->blob);
    }

    /** The key type of a blob that is exactly one well-formed key of a supported type. */
    private static function typeOf(string $blob): ?string
    {
        $fields = self::fields($blob);
        if ($fields === null) {
            return null;
        }
        $type = $fields[0];
        if ($type === 'ssh-ed25519') {
            return count($fields) === 2 && strlen($fields[1]) === 32 ? $type : null;
        }
        if ($type === 'ssh-rsa') {
            if (count($fields) !== 3 || !self::positive($fields[1]) || !self::positive($fields[2])) {
                return null;
            }
            $magnitude = ltrim($fields[2], "\x00");
            $bits      = strlen($magnitude) * 8 - 8 + strlen(decbin(ord($magnitude[0])));

            return $bits >= 2048 && $bits <= 16384 ? $type : null;
        }
        $bytes = self::ECDSA_COORDINATE_BYTES[$type] ?? null;
        if ($bytes === null || count($fields) !== 3) {
            return null;
        }

        // The curve name repeats the suffix of the type; the point is uncompressed.
        return 'ecdsa-sha2-' . $fields[1] === $type && strlen($fields[2]) === 1 + 2 * $bytes && $fields[2][0] === "\x04" ? $type : null;
    }

    /** Positive mpint: not empty, not negative, and a leading zero byte only in front of a set high bit. */
    private static function positive(string $number): bool
    {
        if ($number === '' || (ord($number[0]) & 0x80) !== 0) {
            return false;
        }

        return $number[0] !== "\x00" || strlen($number) > 1 && (ord($number[1]) & 0x80) !== 0;
    }

    /**
     * The length-prefixed fields of a blob that consists of nothing else.
     *
     * @return non-empty-list<string>|null
     */
    private static function fields(string $blob): ?array
    {
        $fields = [];
        $offset = 0;
        do {
            $header = substr($blob, $offset, 4);
            $length = strlen($header) === 4 ? unpack('N', $header) : null;
            $length = is_array($length) ? $length[1] : null;
            if (!is_int($length) || $length > strlen($blob) - $offset - 4) {
                return null;
            }
            $fields[] = substr($blob, $offset + 4, $length);
            $offset += 4 + $length;
        } while ($offset < strlen($blob));

        return $fields;
    }
}
