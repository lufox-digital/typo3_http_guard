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
    /** First libcurl release with the multi-address CURLOPT_RESOLVE entry the pin is written in. */
    private const MINIMUM_CURL = 0x073B00;

    /**
     * First libcurl release in which a server reply can no longer cancel the required upgrade of
     * an FTP control connection to TLS (CVE-2021-22946, CVE-2021-22947). A distribution backport
     * of the fix into an older release cannot be detected from here and is therefore not assumed.
     */
    private const MINIMUM_CURL_EXPLICIT_TLS = 0x074F00;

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
     * Names only: values never enter diagnostics.
     *
     * @return list<string>
     */
    public static function processProxyNames(): array
    {
        $names = [];
        foreach (self::environment() as $name => $value) {
            if (in_array(strtolower((string) $name), self::PROXY_VARIABLES, true) && $value !== '') {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * PHP normalizes numeric environment names to integer array keys.
     *
     * @return array<array-key,string>
     */
    private static function environment(): array
    {
        return getenv(null, true);
    }

    /** @param string $scheme Scheme of a file-transfer profile: ftp, ftpes or ftps */
    public static function assertFileTransferSupported(string $scheme): void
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
    }

    public static function assertSocketSupported(bool $tls): void
    {
        if (!function_exists('stream_socket_client') || !function_exists('stream_socket_get_name') || $tls && (!extension_loaded('openssl') || !function_exists('stream_socket_enable_crypto'))) {
            throw new PolicyException('transport_unsupported');
        }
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

    private static function packed(string $address): ?string
    {
        $binary = NativeOperation::attempt(static fn () => inet_pton($address));
        if (!is_string($binary)) {
            return null;
        }

        return strlen($binary) === 16 && substr($binary, 0, 12) === str_repeat("\x00", 10) . "\xff\xff" ? substr($binary, 12) : $binary;
    }
}
