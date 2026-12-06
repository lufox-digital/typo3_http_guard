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
 */
final readonly class SshHostKey
{
    private const ECDSA_COORDINATE_BYTES = ['nistp256' => 32, 'nistp384' => 48, 'nistp521' => 66];

    /**
     * @param string $type      Key type stored inside the blob
     * @param string $blob      Binary public key blob
     * @param string $canonical "<key type> <base64 blob>"
     */
    private function __construct(public string $type, public string $blob, public string $canonical) {}

    /** Accepts "<label> <base64>" with one optional trailing comment, or the bare base64 blob. */
    public static function parse(string $value): ?self
    {
        if ($value === '' || strlen($value) > 8192 || preg_match('/[^\x20-\x7e]/', $value) === 1) {
            return null;
        }
        $tokens = explode(' ', $value);
        if (count($tokens) > 3 || in_array('', $tokens, true)) {
            return null;
        }
        $encoded = $tokens[1] ?? $tokens[0];
        if (preg_match('~^[A-Za-z0-9+/]+={0,2}$~D', $encoded) !== 1) {
            return null;
        }
        $blob = base64_decode($encoded, true);
        if ($blob === false || base64_encode($blob) !== $encoded) {
            return null;
        }
        $type = self::typeOf($blob);

        return $type === null ? null : new self($type, $blob, $type . ' ' . $encoded);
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

    private static function typeOf(string $blob): ?string
    {
        $offset = 0;
        $type   = self::field($blob, $offset);
        if ($type === null) {
            return null;
        }
        if ($type === 'ssh-ed25519') {
            $key = self::field($blob, $offset);

            return $key !== null && strlen($key) === 32 && $offset === strlen($blob) ? $type : null;
        }
        if ($type === 'ssh-rsa') {
            $exponent = self::field($blob, $offset);
            $modulus  = self::field($blob, $offset);
            if ($exponent === null || $modulus === null || $offset !== strlen($blob) || $exponent === '' || $modulus === '') {
                return null;
            }
            // Positive mpint: at most one leading zero byte, and only in front of a set high bit.
            foreach ([$exponent, $modulus] as $number) {
                if ((ord($number[0]) & 0x80) !== 0 || $number[0] === "\x00" && (strlen($number) === 1 || (ord($number[1]) & 0x80) === 0)) {
                    return null;
                }
            }
            $magnitude = ltrim($modulus, "\x00");
            $bits      = strlen($magnitude) * 8 - (8 - strlen(decbin(ord($magnitude[0]))));

            return $bits >= 2048 && $bits <= 16384 ? $type : null;
        }
        if (preg_match('/^ecdsa-sha2-(nistp256|nistp384|nistp521)$/D', $type, $match) === 1) {
            $curve = self::field($blob, $offset);
            $point = self::field($blob, $offset);
            $bytes = self::ECDSA_COORDINATE_BYTES[$match[1]];

            return $curve === $match[1] && $point !== null && strlen($point) === 1 + 2 * $bytes && $point[0] === "\x04" && $offset === strlen($blob) ? $type : null;
        }

        return null;
    }

    /** @param-out int $offset */
    private static function field(string $blob, int &$offset): ?string
    {
        if (strlen($blob) - $offset < 4) {
            return null;
        }
        $length = unpack('N', substr($blob, $offset, 4));
        if ($length === false || !is_int($length[1]) || $length[1] > strlen($blob) - $offset - 4) {
            return null;
        }
        $value = substr($blob, $offset + 4, $length[1]);
        $offset += 4 + $length[1];

        return $value;
    }
}
