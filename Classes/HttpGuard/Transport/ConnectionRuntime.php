<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use Netresearch\HttpGuard\NativeOperation;
use Netresearch\HttpGuard\PolicyException;

/** Capability and environment checks of the non-HTTP transports. Every doubt is a refusal. */
final class ConnectionRuntime
{
    /**
     * Oldest libcurl release a file transfer runs on. 7.59.0 brought the CURLOPT_RESOLVE entry
     * with several addresses the pin is written in. In that release a server reply can still
     * overflow a heap buffer while an FTP connection is closed (CVE-2018-1000300), so the floor is
     * 7.60.0, which fixed it.
     */
    private const MINIMUM_CURL = 0x073C00;

    /**
     * First libcurl release in which a server reply can no longer cancel the required upgrade of
     * an FTP control connection to TLS (CVE-2021-22946, CVE-2021-22947). A distribution backport
     * of the fix into an older release cannot be detected from here and is therefore not assumed.
     */
    private const MINIMUM_CURL_EXPLICIT_TLS = 0x074F00;

    /**
     * libcurl 8.5.0 and 8.6.0 built with mbedTLS skip the certificate check for a host that is
     * given as an IP address (CVE-2024-2466). First affected release and first fixed release.
     */
    private const MBEDTLS_UNCHECKED_LITERAL = [0x080500, 0x080700];

    /**
     * First libcurl release that ends an upload over TLS 1.3 in order. An older one closes the data
     * connection right after the last byte. The session tickets, which a TLS 1.3 server sends after
     * the handshake, then meet a closed connection, and the reset that answers them discards what
     * is still on its way. TLS 1.2 delivers its ticket within the handshake.
     */
    private const COMPLETES_TLS_1_3_UPLOADS = 0x080900;

    /**
     * First libcurl release that resumes a session over TLS 1.3. By default, servers such as vsftpd
     * and ProFTPD accept a data connection only when it resumes the session of the control
     * connection. They refuse every download and listing of an older release over TLS 1.3.
     */
    private const RESUMES_TLS_1_3_SESSIONS = 0x073F00;

    /** Two milliseconds: PHP truncates a connect timeout to whole milliseconds, see spent(). */
    private const TIMER_SLACK_NS = 2000000;

    /** DER content of the object identifier 2.5.29.17, subjectAltName. */
    private const SUBJECT_ALT_NAME = "\x55\x1D\x11";

    private const PROXY_VARIABLES = ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy', 'ftp_proxy', 'ftps_proxy'];

    private const TRANSFER_CONSTANTS = [
        'CURLOPT_RESOLVE',
        'CURLOPT_PROTOCOLS',
        'CURLOPT_REDIR_PROTOCOLS',
        'CURLOPT_PATH_AS_IS',
        'CURLOPT_NOPROXY',
        'CURLOPT_USERNAME',
        'CURLOPT_PASSWORD',
        'CURLOPT_FTP_SKIP_PASV_IP',
        'CURLOPT_FTP_USE_EPRT',
        'CURLOPT_FTP_USE_EPSV',
        'CURLOPT_FTP_FILEMETHOD',
        'CURLOPT_FTP_CREATE_MISSING_DIRS',
        'CURLOPT_FTP_RESPONSE_TIMEOUT',
        'CURLOPT_FTPSSLAUTH',
        'CURLOPT_FTP_SSL_CCC',
        'CURLOPT_USE_SSL',
        'CURLOPT_WILDCARDMATCH',
        'CURLOPT_DIRLISTONLY',
        'CURLOPT_MAXFILESIZE',
        'CURLOPT_IGNORE_CONTENT_LENGTH',
        'CURLOPT_PREQUOTE',
        'CURLINFO_PRIMARY_IP',
        'CURLPROTO_FTP',
        'CURLPROTO_FTPS',
        'CURLUSESSL_ALL',
        'CURLFTPAUTH_TLS',
        'CURLFTPSSL_CCC_NONE',
        'CURLFTPMETHOD_MULTICWD',
        'CURL_NETRC_IGNORED',
        'CURL_SSLVERSION_TLSv1_2',
        'CURL_SSLVERSION_MAX_TLSv1_2',
        'CURL_VERSION_SSL',
    ];

    /**
     * Proxy variables in the environment of the process. Names only: values never enter diagnostics.
     *
     * The list of names PHP returns is not that environment. PHP-FPM 8.2 from 8.2.17, 8.3 from
     * 8.3.4 and every release from 8.4 on add the variables of the current request to it, where
     * the request header "Proxy" appears as HTTP_PROXY, and an entry of the request replaces a
     * process variable of the same name. Earlier releases return a copy of $_SERVER or $_ENV,
     * which misses a later putenv(). The list therefore only proposes spellings, next to the two
     * spellings libcurl reads. What counts is the value in the environment of the process itself.
     *
     * @return list<string>
     */
    public static function processProxyNames(): array
    {
        $candidates = [];
        foreach (self::listedNames() as $name) {
            $candidates[] = (string) $name;
        }
        foreach (self::PROXY_VARIABLES as $name) {
            $candidates[] = $name;
            $candidates[] = strtoupper($name);
        }
        $names = [];
        foreach (array_unique($candidates) as $name) {
            if (in_array(strtolower($name), self::PROXY_VARIABLES, true) && !in_array(getenv($name, true), [false, ''], true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * PHP normalizes numeric environment names to integer array keys.
     *
     * @return list<array-key>
     */
    private static function listedNames(): array
    {
        return array_keys(getenv());
    }

    /**
     * @param string $scheme        Scheme of a file-transfer profile: ftp, ftpes or ftps
     * @param bool   $literalTarget The profile names an IP address, not a host name
     */
    public static function assertFileTransferSupported(string $scheme, bool $literalTarget): void
    {
        if (!in_array($scheme, ['ftp', 'ftpes', 'ftps'], true) || !extension_loaded('curl') || !function_exists('curl_exec') || !function_exists('curl_setopt_array')) {
            throw new PolicyException('transport_unsupported');
        }
        foreach (self::TRANSFER_CONSTANTS as $name) {
            if (!defined($name)) {
                throw new PolicyException('transport_unsupported');
            }
        }
        $curl      = curl_version();
        $protocols = is_array($curl) ? ($curl['protocols'] ?? null) : null;
        if (!is_array($curl) || !is_int($curl['version_number'] ?? null) || $curl['version_number'] < self::MINIMUM_CURL || !is_array($protocols) || !in_array('ftp', $protocols, true)) {
            throw new PolicyException('transport_unsupported');
        }
        if ($scheme !== 'ftp' && (!in_array('ftps', $protocols, true) || !is_int($curl['features'] ?? null) || ($curl['features'] & CURL_VERSION_SSL) === 0)) {
            throw new PolicyException('transport_unsupported');
        }
        if ($scheme === 'ftpes' && $curl['version_number'] < self::MINIMUM_CURL_EXPLICIT_TLS) {
            throw new PolicyException('transport_unsupported');
        }
        $backend = $curl['ssl_version'] ?? null;
        if (
            $scheme !== 'ftp'
            && $literalTarget
            && $curl['version_number'] >= self::MBEDTLS_UNCHECKED_LITERAL[0]
            && $curl['version_number'] < self::MBEDTLS_UNCHECKED_LITERAL[1]
            && (!is_string($backend) || stripos($backend, 'mbedtls') !== false)
        ) {
            throw new PolicyException('transport_unsupported');
        }
    }

    /**
     * Whether an operation over TLS must not negotiate TLS 1.3 with this libcurl. A deletion has no
     * data connection and may. wolfSSL is left out: libcurl offers no highest version for it and
     * would end every operation before the login.
     */
    public static function failsOverTls13(string $operation): bool
    {
        $curl = curl_version();
        if (!is_array($curl)) {
            return false;
        }
        $fails = match ($operation) {
            'upload'           => $curl['version_number'] < self::COMPLETES_TLS_1_3_UPLOADS,
            'download', 'list' => $curl['version_number'] < self::RESUMES_TLS_1_3_SESSIONS,
            default            => false,
        };
        $backend = $curl['ssl_version'] ?? null;

        return $fails && (!is_string($backend) || stripos($backend, 'wolfssl') === false);
    }

    /**
     * A pin that names an IPv6 address needs a libcurl with IPv6 support. A release before 7.78.0
     * without it skips the entry and resolves the host name itself; the address check after the
     * transfer would notice that only when the credentials or the request are sent.
     *
     * @param list<string> $addresses Approved address literals
     */
    public static function assertPinSupported(array $addresses): void
    {
        $curl     = curl_version();
        $features = is_array($curl) ? ($curl['features'] ?? null) : null;
        foreach ($addresses as $address) {
            if (str_contains($address, ':') && (!is_int($features) || ($features & CURL_VERSION_IPV6) === 0)) {
                throw new PolicyException('transport_unsupported');
            }
        }
    }

    public static function assertSocketSupported(bool $tls): void
    {
        if (!function_exists('stream_socket_client') || !function_exists('stream_socket_get_name') || $tls && (!extension_loaded('openssl') || !function_exists('stream_socket_enable_crypto'))) {
            throw new PolicyException('transport_unsupported');
        }
    }

    /**
     * The monotonic nanosecond time at which a budget of $milliseconds that starts at $now is spent.
     *
     * The nanosecond times of this class are what hrtime() returns: a float on 32-bit PHP, otherwise an integer.
     */
    public static function deadline(int|float $now, int $milliseconds): int|float
    {
        return $now + $milliseconds * 1000000;
    }

    /** Seconds from the monotonic nanosecond time $now until $deadline, or null once it is reached. */
    public static function secondsLeft(int|float $deadline, int|float $now): ?float
    {
        return $now < $deadline ? ($deadline - $now) / 1000000000 : null;
    }

    /**
     * Whether an attempt that ended at the monotonic nanosecond time $now used up the budget that ends at $deadline.
     *
     * PHP waits for a connection in whole milliseconds and cuts off the rest of a timeout, so an attempt that used
     * up its time can end up to a millisecond before its deadline; the slack counts such an attempt as timed out.
     */
    public static function spent(int|float $deadline, int|float $now): bool
    {
        return $now + self::TIMER_SLACK_NS >= $deadline;
    }

    /** The address a stream socket dials: an IPv6 literal is bracketed. */
    public static function socketAddress(string $host, int $port): string
    {
        return 'tcp://' . (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port;
    }

    /**
     * Splits the name the operating system reports for a connected socket.
     *
     * @return array{string,int}|null Address literal and port, or null for anything else
     */
    public static function socketName(string $name): ?array
    {
        if (preg_match('/^\[?([0-9A-Fa-f:.]+)\]?:([0-9]{1,5})$/D', $name, $parts) !== 1) {
            return null;
        }

        return [$parts[1], (int) $parts[2]];
    }

    /**
     * True when $address is one of $approved. An IPv4-mapped IPv6 form equals its IPv4 address.
     *
     * @param list<string> $approved
     */
    public static function addressIn(string $address, array $approved): bool
    {
        $binary = self::packed($address);
        if ($binary === null) {
            return false;
        }
        foreach ($approved as $candidate) {
            if (self::packed($candidate) === $binary) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the subjectAltName extension of the DER certificate $certificate lists $address as an iPAddress
     * entry. A DNS name that spells the address is no such entry. The entries are read from the DER, not from the
     * text openssl_x509_parse() prints: that text joins the names with ", " and does not escape a comma inside a
     * DNS name, so a DNS name can read like an iPAddress entry there.
     */
    public static function certifiesAddress(string $certificate, string $address): bool
    {
        $binary = NativeOperation::attempt(static fn () => inet_pton($address));

        // The certificate of an IPv4-mapped target names the IPv4 address.
        return is_string($binary) && array_intersect([$binary, self::packed($address)], self::certifiedAddresses($certificate)) !== [];
    }

    /**
     * True when the subjectAltName extension of the DER certificate $certificate lists the host name as a dNSName
     * entry (RFC 9525, section 6.3). A wildcard stands for exactly the first label of a name with at least three.
     * The common name of the subject certifies nothing.
     */
    public static function certifiesName(string $certificate, string $host): bool
    {
        $host   = strtolower($host);
        $parent = strstr($host, '.');
        foreach (self::alternativeNames($certificate) as [$tag, $value]) {
            if ($tag !== 0x82) {
                continue;
            }
            $name = strtolower($value);
            if ($name === $host || $parent !== false && substr_count($parent, '.') > 1 && $name === '*' . $parent) {
                return true;
            }
        }

        return false;
    }

    /**
     * The iPAddress entries (4 or 16 bytes each) of every subjectAltName extension of a DER certificate.
     *
     * @return list<string>
     */
    public static function certifiedAddresses(string $certificate): array
    {
        $addresses = [];
        foreach (self::alternativeNames($certificate) as [$tag, $value]) {
            if ($tag === 0x87 && in_array(strlen($value), [4, 16], true)) {
                $addresses[] = $value;
            }
        }

        return $addresses;
    }

    /**
     * Tag and contents of the entries of every subjectAltName extension of a DER certificate, or none when the
     * certificate does not have the structure of RFC 5280, section 4.1.
     *
     * @return list<array{int,string}>
     */
    private static function alternativeNames(string $certificate): array
    {
        $outer = self::element($certificate, 0, 0x30);
        if ($outer === null || $outer[1] !== strlen($certificate)) {
            return [];
        }
        $toBeSigned = self::element($certificate, $outer[0], 0x30);
        if ($toBeSigned === null) {
            return [];
        }
        $entries = [];
        foreach (self::children($certificate, $toBeSigned) as [$tag, $start, $end]) {
            if ($tag !== 0xA3) {
                continue;
            }
            $extensions = self::element($certificate, $start, 0x30);
            if ($extensions === null || $extensions[1] !== $end) {
                return [];
            }
            foreach (self::children($certificate, $extensions) as [$extensionTag, $extensionStart, $extensionEnd]) {
                $parts = $extensionTag === 0x30 ? self::children($certificate, [$extensionStart, $extensionEnd]) : [];
                if ($parts === [] || $parts[0][0] !== 0x06 || substr($certificate, $parts[0][1], $parts[0][2] - $parts[0][1]) !== self::SUBJECT_ALT_NAME) {
                    continue;
                }
                $value = $parts[count($parts) - 1];
                $names = $value[0] === 0x04 ? self::element($certificate, $value[1], 0x30) : null;
                if ($names === null || $names[1] !== $value[2]) {
                    return [];
                }
                foreach (self::children($certificate, $names) as [$nameTag, $nameStart, $nameEnd]) {
                    $entries[] = [$nameTag, substr($certificate, $nameStart, $nameEnd - $nameStart)];
                }
            }
        }

        return $entries;
    }

    /**
     * The content span of the DER element at $offset when its tag is $tag.
     *
     * @return array{int,int}|null
     */
    private static function element(string $der, int $offset, int $tag): ?array
    {
        $header = self::header($der, $offset);

        return $header !== null && $header[0] === $tag ? [$header[1], $header[2]] : null;
    }

    /**
     * The elements inside a content span, each as tag, content start and content end; none when they do not fill it.
     *
     * @param array{int,int} $span
     *
     * @return list<array{int,int,int}>
     */
    private static function children(string $der, array $span): array
    {
        [$offset, $end] = $span;
        $children       = [];
        while ($offset < $end) {
            $header = self::header($der, $offset);
            if ($header === null || $header[2] > $end) {
                return [];
            }
            $children[] = $header;
            $offset     = $header[2];
        }

        return $children;
    }

    /**
     * Tag, content start and content end of the DER element at $offset: a one-byte tag and a definite length of at
     * most four bytes, inside the string.
     *
     * @return array{int,int,int}|null
     */
    private static function header(string $der, int $offset): ?array
    {
        $size = strlen($der);
        if ($offset + 2 > $size) {
            return null;
        }
        $tag    = ord($der[$offset]);
        $length = ord($der[$offset + 1]);
        $start  = $offset + 2;
        if (($tag & 0x1F) === 0x1F || $length === 0x80) {
            return null;
        }
        if ($length > 0x80) {
            $bytes = $length - 0x80;
            if ($bytes > 4 || $start + $bytes > $size) {
                return null;
            }
            $length = 0;
            for ($index = 0; $index < $bytes; ++$index) {
                $length = $length << 8 | ord($der[$start + $index]);
            }
            $start += $bytes;
        }

        return $start + $length <= $size ? [$tag, $start, $start + $length] : null;
    }

    private static function packed(string $address): ?string
    {
        $binary = NativeOperation::attempt(static fn () => inet_pton($address));

        if (!is_string($binary)) {
            return null;
        }

        return strlen($binary) === 16 && substr($binary, 0, 12) === str_repeat("\x00", 10) . "\xff\xff" ? substr($binary, 12) : $binary;
    }
}
