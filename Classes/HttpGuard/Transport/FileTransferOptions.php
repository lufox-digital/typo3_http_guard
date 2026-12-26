<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use Netresearch\HttpGuard\ConnectionProfile;
use Netresearch\HttpGuard\NativeOperation;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\RemotePath;
use Netresearch\HttpGuard\TransferCredentials;
use SensitiveParameter;

/**
 * Builds the complete libcurl option set of one FTP or FTPS operation.
 *
 * No option comes from the caller. Every option that selects the protocol, the destination, the
 * data connection, a redirect, a proxy or the certificate check is written out, defaults included,
 * so that a changed libcurl default cannot change it. The trust store is the exception: a caFile
 * of the profile replaces the CA bundle file of the libcurl build, and the CA directory of that
 * build stays in use beside it, because PHP offers no way to switch it off.
 *
 * @internal
 */
final class FileTransferOptions
{
    public const OPERATIONS = ['download', 'upload', 'list', 'delete'];

    /**
     * @param 'download'|'upload'|'list'|'delete' $operation
     * @param list<string>|null                   $approved  Approved addresses to pin, or null when the mode does not pin
     * @param int|null                            $size      Upload size in bytes, or the download and listing limit
     *
     * @return array<int,mixed>
     */
    public static function build(
        string $operation,
        ConnectionProfile $profile,
        ?array $approved,
        #[SensitiveParameter] RemotePath $path,
        #[SensitiveParameter] TransferCredentials $credentials,
        int $connectTimeoutMs,
        int $timeoutMs,
        ?int $size,
    ): array {
        if (!in_array($profile->scheme, ConnectionProfile::FILE_TRANSFER_SCHEMES, true)) {
            throw new PolicyException('endpoint_mismatch');
        }
        if (!in_array($operation, self::OPERATIONS, true) || $connectTimeoutMs < 1 || $connectTimeoutMs > 600000 || $timeoutMs < 1 || $timeoutMs > 86400000 || $size !== null && $size < 0) {
            throw new PolicyException('option_forbidden');
        }
        $implicit = $profile->scheme === 'ftps';
        $base     = ($implicit ? 'ftps' : 'ftp') . '://' . $profile->uriHost() . ':' . $profile->port . '/';
        // No DNS cache: neither the handle's own nor the process-wide one, which PHP 8.2 and 8.3
        // without thread safety enable for every handle. libcurl 7.60.x keeps an entry cached there
        // and drops the pin; from 7.62.0 that option does nothing.
        $options = [
            // A second slash makes the path absolute: libcurl changes to "/" before the first segment.
            CURLOPT_URL => match ($operation) {
                'delete' => $base,
                'list'   => $base . rtrim($path->encoded(), '/') . '/',
                default  => $base . $path->encoded(),
            },
            CURLOPT_PROTOCOLS            => $implicit ? CURLPROTO_FTPS : CURLPROTO_FTP,
            CURLOPT_REDIR_PROTOCOLS      => 0,
            CURLOPT_FOLLOWLOCATION       => false,
            CURLOPT_MAXREDIRS            => 0,
            CURLOPT_PATH_AS_IS           => true,
            CURLOPT_PROXY                => '',
            CURLOPT_NOPROXY              => '*',
            CURLOPT_FRESH_CONNECT        => true,
            CURLOPT_FORBID_REUSE         => true,
            CURLOPT_DNS_CACHE_TIMEOUT    => 0,
            CURLOPT_DNS_USE_GLOBAL_CACHE => false,
            CURLOPT_NETRC                => CURL_NETRC_IGNORED,
            CURLOPT_USERNAME             => $credentials->username(),
            CURLOPT_PASSWORD             => $credentials->password(),
            CURLOPT_NOSIGNAL             => true,
            CURLOPT_NOPROGRESS           => true,
            CURLOPT_HEADER               => false,
            CURLOPT_CONNECTTIMEOUT_MS    => $connectTimeoutMs,
            CURLOPT_TIMEOUT_MS           => $timeoutMs,
            CURLOPT_FTP_RESPONSE_TIMEOUT => intdiv($connectTimeoutMs + 999, 1000),
            // Passive mode only. The address in a PASV reply is ignored: the data connection goes
            // to the address of the control connection. EPSV carries no address at all.
            CURLOPT_FTPPORT                 => null,
            CURLOPT_FTP_USE_EPRT            => false,
            CURLOPT_FTP_USE_EPSV            => true,
            CURLOPT_FTP_SKIP_PASV_IP        => true,
            CURLOPT_FTP_FILEMETHOD          => CURLFTPMETHOD_MULTICWD,
            CURLOPT_FTP_CREATE_MISSING_DIRS => 0,
            CURLOPT_TRANSFERTEXT            => false,
            // With a size from the server libcurl stops there, and depending on its version calls that a
            // success although the server sends more. The client compares the size instead. Before
            // 7.87.0 this option does not cover the size in the opening reply: libcurl stops there.
            CURLOPT_IGNORE_CONTENT_LENGTH => $operation === 'download',
            CURLOPT_WILDCARDMATCH         => false,
            CURLOPT_UPLOAD                => $operation === 'upload',
            CURLOPT_NOBODY                => $operation === 'delete',
            CURLOPT_DIRLISTONLY           => $operation === 'list',
            CURLOPT_USE_SSL               => $profile->scheme === 'ftp' ? 0 : CURLUSESSL_ALL,
        ];
        if ($profile->scheme !== 'ftp') {
            $options[CURLOPT_FTPSSLAUTH]     = CURLFTPAUTH_TLS;
            $options[CURLOPT_FTP_SSL_CCC]    = CURLFTPSSL_CCC_NONE;
            $options[CURLOPT_SSL_VERIFYPEER] = true;
            $options[CURLOPT_SSL_VERIFYHOST] = 2;
            $options[CURLOPT_SSLVERSION]     = CURL_SSLVERSION_TLSv1_2;
            if ($operation === 'upload' && ConnectionRuntime::losesUploadsOverTls13()) {
                $options[CURLOPT_SSLVERSION] |= CURL_SSLVERSION_MAX_TLSv1_2;
            }
            if ($profile->caFile !== null) {
                $options[CURLOPT_CAINFO] = $profile->caFile;
            }
        }
        if ($approved !== null) {
            ConnectionRuntime::assertPinSupported($approved);
            if ($profile->literalIp() === null) {
                $options[CURLOPT_RESOLVE] = [self::pin($profile, $approved)];
            }
        }
        if ($operation === 'upload') {
            if ($size === null) {
                throw new PolicyException('option_forbidden');
            }
            // Both sizes are a C long, which has 32 bits on 64-bit Windows. Without the upload size
            // libcurl sends until the producer is exhausted, and the client counts the bytes.
            if ($size <= 0x7FFFFFFF) {
                $options[CURLOPT_INFILESIZE] = $size;
            }
        }
        if ($operation === 'download' && $size !== null && $size <= 0x7FFFFFFF) {
            $options[CURLOPT_MAXFILESIZE] = $size;
        }
        if ($operation === 'download') {
            // Sent in binary mode, right before the transfer. The asterisk: a server may not know the command.
            $options[CURLOPT_PREQUOTE] = ['*SIZE ' . $path->literal()];
        }
        if ($operation === 'delete') {
            $options[CURLOPT_QUOTE] = ['DELE ' . $path->literal()];
        }

        return $options;
    }

    /** @param list<string> $approved */
    private static function pin(ConnectionProfile $profile, array $approved): string
    {
        if ($approved === []) {
            throw new PolicyException('resolution_unverified');
        }
        $addresses = [];
        foreach ($approved as $ip) {
            if (NativeOperation::attempt(static fn () => inet_pton($ip)) === false) {
                throw new PolicyException('resolution_unverified');
            }
            $addresses[] = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        }

        return $profile->host . ':' . $profile->port . ':' . implode(',', $addresses);
    }
}
