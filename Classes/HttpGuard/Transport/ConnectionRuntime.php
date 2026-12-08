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

    /** Two milliseconds: PHP truncates a connect timeout to whole milliseconds, see spent(). */
    private const TIMER_SLACK_NS = 2000000;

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
        'CURLINFO_PRIMARY_IP',
        'CURLPROTO_FTP',
        'CURLPROTO_FTPS',
        'CURLUSESSL_ALL',
        'CURLFTPAUTH_TLS',
        'CURLFTPSSL_CCC_NONE',
        'CURLFTPMETHOD_MULTICWD',
        'CURL_NETRC_IGNORED',
        'CURL_SSLVERSION_TLSv1_2',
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
     * A pin that names an IPv6 address needs a libcurl with IPv6 support. A release before 7.78.0
     * without it skips the entry and resolves the host name itself; the address check after the
     * transfer would notice that only when the credentials are sent.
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

    /** The monotonic nanosecond time at which a budget of $milliseconds that starts at $now is spent. */
    public static function deadline(int $now, int $milliseconds): int
    {
        return $now + $milliseconds * 1000000;
    }

    /** Seconds from the monotonic nanosecond time $now until $deadline, or null once it is reached. */
    public static function secondsLeft(int $deadline, int $now): ?float
    {
        return $now < $deadline ? ($deadline - $now) / 1000000000 : null;
    }

    /**
     * Whether an attempt that ended at the monotonic nanosecond time $now used up the budget that ends at $deadline.
     *
     * PHP waits for a connection in whole milliseconds and cuts off the rest of a timeout, so an attempt that used
     * up its time can end up to a millisecond before its deadline; the slack counts such an attempt as timed out.
     */
    public static function spent(int $deadline, int $now): bool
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
     * True when a subjectAltName extension, as openssl_x509_parse() prints it, lists $address as an
     * iPAddress entry. A DNS name that spells the address is no such entry.
     */
    public static function certifiesAddress(string $subjectAltName, string $address): bool
    {
        $binary = NativeOperation::attempt(static fn () => inet_pton($address));
        if (!is_string($binary)) {
            return false;
        }
        foreach (explode(', ', $subjectAltName) as $entry) {
            if (str_starts_with($entry, 'IP Address:') && NativeOperation::attempt(static fn () => inet_pton(substr($entry, 11))) === $binary) {
                return true;
            }
        }

        return false;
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
