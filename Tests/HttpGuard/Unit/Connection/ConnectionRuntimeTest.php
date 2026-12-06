<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection;

use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Transport\ConnectionRuntime;
use Netresearch\HttpGuard\Transport\RuntimeCapabilityProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Unit-level capability boundaries of the non-HTTP transports. No libcurl build is exercised here. */
final class ConnectionRuntimeTest extends TestCase
{
    private const SSL = CURL_VERSION_SSL;

    /** @param array<string,mixed> $overrides */
    #[DataProvider('fileTransferCapabilities')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAFileTransferNeedsEveryCapabilityItsProtectionsAreWrittenIn(array $overrides, string $scheme, bool $supported): void
    {
        require_once dirname(__DIR__) . '/Transport/Fixtures/RuntimeCapabilities.php';
        RuntimeCapabilityProbe::$overrides = $overrides;
        $reason                            = null;
        try {
            ConnectionRuntime::assertFileTransferSupported($scheme);
        } catch (PolicyException $error) {
            $reason = $error->reasonCode();
        }
        self::assertSame($supported ? null : 'transport_unsupported', $reason);
    }

    public static function fileTransferCapabilities(): iterable
    {
        $curl = static fn (int $version, array $protocols = ['ftp', 'ftps', 'http'], int $features = self::SSL): array => [
            'curl_version' => ['version_number' => $version, 'protocols' => $protocols, 'features' => $features],
        ];
        foreach (['ftp', 'ftpes', 'ftps'] as $scheme) {
            yield $scheme . ' on the installed runtime' => [[], $scheme, true];
            yield $scheme . ' without the curl extension' => [['extension:curl' => false], $scheme, false];
            yield $scheme . ' without curl_exec' => [['function:curl_exec' => false], $scheme, false];
            yield $scheme . ' without curl_setopt_array' => [['function:curl_setopt_array' => false], $scheme, false];
            yield $scheme . ' without libcurl metadata' => [['curl_version' => false], $scheme, false];
            yield $scheme . ' with empty libcurl metadata' => [['curl_version' => []], $scheme, false];
            yield $scheme . ' with a version that is not a number' => [['curl_version' => ['version_number' => '8.5.0', 'protocols' => ['ftp', 'ftps'], 'features' => self::SSL]], $scheme, false];
            yield $scheme . ' below the pin floor' => [$curl(0x073AFF), $scheme, false];
            yield $scheme . ' without a protocol list' => [['curl_version' => ['version_number' => 0x080500, 'features' => self::SSL]], $scheme, false];
            yield $scheme . ' on a libcurl built without FTP' => [$curl(0x080500, ['http', 'https', 'ftps']), $scheme, false];
        }
        foreach ([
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
        ] as $constant) {
            yield 'missing ' . $constant => [['defined:' . $constant => false], 'ftp', false];
        }

        // Cleartext FTP needs the pin floor and the protocol, nothing of TLS.
        yield 'ftp exactly at the pin floor' => [$curl(0x073B00, ['ftp'], 0), 'ftp', true];
        // Implicit TLS is negotiated before the first FTP byte: the pin floor is enough.
        yield 'ftps exactly at the pin floor' => [$curl(0x073B00), 'ftps', true];
        yield 'ftps on a libcurl built without FTPS' => [$curl(0x080500, ['ftp', 'http']), 'ftps', false];
        yield 'ftps on a libcurl built without TLS' => [$curl(0x080500, ['ftp', 'ftps'], 0), 'ftps', false];
        yield 'ftps without a feature mask' => [['curl_version' => ['version_number' => 0x080500, 'protocols' => ['ftp', 'ftps']]], 'ftps', false];
        // Explicit TLS needs the release in which a server reply cannot cancel the upgrade.
        yield 'ftpes exactly at the pin floor' => [$curl(0x073B00), 'ftpes', false];
        yield 'ftpes immediately below the upgrade floor' => [$curl(0x074EFF), 'ftpes', false];
        yield 'ftpes on 7.78.0' => [$curl(0x074E00), 'ftpes', false];
        yield 'ftpes exactly at the upgrade floor' => [$curl(0x074F00), 'ftpes', true];
        yield 'ftpes on a libcurl built without FTPS' => [$curl(0x080500, ['ftp', 'http']), 'ftpes', false];
        yield 'ftpes on a libcurl built without TLS' => [$curl(0x080500, ['ftp', 'ftps'], 0), 'ftpes', false];
        // A scheme of another client is never a file-transfer capability.
        foreach (['sftp', 'scp', 'ssh', 'tcp', 'tls', 'http', 'https', 'FTP', ''] as $scheme) {
            yield 'scheme ' . json_encode($scheme) => [[], $scheme, false];
        }
    }

    /** @param array<string,mixed> $overrides */
    #[DataProvider('socketCapabilities')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASocketNeedsTheStreamFunctionsAndTlsNeedsOpenSsl(array $overrides, bool $tls, bool $supported): void
    {
        require_once dirname(__DIR__) . '/Transport/Fixtures/RuntimeCapabilities.php';
        RuntimeCapabilityProbe::$overrides = $overrides;
        $reason                            = null;
        try {
            ConnectionRuntime::assertSocketSupported($tls);
        } catch (PolicyException $error) {
            $reason = $error->reasonCode();
        }
        self::assertSame($supported ? null : 'transport_unsupported', $reason);
    }

    public static function socketCapabilities(): iterable
    {
        foreach ([false, true] as $tls) {
            $name = $tls ? 'tls' : 'tcp';
            yield $name . ' on the installed runtime' => [[], $tls, true];
            yield $name . ' without stream_socket_client' => [['function:stream_socket_client' => false], $tls, false];
            yield $name . ' without stream_socket_get_name' => [['function:stream_socket_get_name' => false], $tls, false];
            yield $name . ' without the OpenSSL extension' => [['extension:openssl' => false], $tls, !$tls];
            yield $name . ' without stream_socket_enable_crypto' => [['function:stream_socket_enable_crypto' => false], $tls, !$tls];
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEveryProxyVariableOfTheProcessIsNamedAndNoValueIsReturned(): void
    {
        foreach (getenv(null, true) as $name => $value) {
            if (is_string($name) && str_contains(strtolower($name), 'proxy')) {
                putenv($name);
            }
        }
        self::assertSame([], ConnectionRuntime::processProxyNames());
        putenv('FTP_PROXY=http://proxy.invalid:3128');
        putenv('ftps_proxy=http://user:fixture-secret@proxy.invalid:3128');
        putenv('ALL_PROXY=socks5://proxy.invalid:1080');
        putenv('No_Proxy=localhost');
        putenv('HTTPS_PROXY=');
        putenv('RSYNC_PROXY=proxy.invalid:3128');
        $names = ConnectionRuntime::processProxyNames();
        sort($names);
        self::assertSame(['ALL_PROXY', 'FTP_PROXY', 'No_Proxy', 'ftps_proxy'], $names);
        self::assertStringNotContainsString('fixture-secret', json_encode($names, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('proxy.invalid', json_encode($names, JSON_THROW_ON_ERROR));
    }

    /** @param list<string> $approved */
    #[DataProvider('peers')]
    public function testAPeerIsApprovedOnlyAsTheSameAddress(string $peer, array $approved, bool $expected): void
    {
        self::assertSame($expected, ConnectionRuntime::addressIn($peer, $approved));
    }

    public static function peers(): iterable
    {
        yield 'same IPv4 address' => ['10.23.5.12', ['10.23.5.13', '10.23.5.12'], true];
        yield 'other IPv4 address' => ['10.23.5.14', ['10.23.5.13', '10.23.5.12'], false];
        yield 'IPv4-mapped form of an approved address' => ['::ffff:10.23.5.12', ['10.23.5.12'], true];
        yield 'approved IPv4-mapped form' => ['10.23.5.12', ['::ffff:10.23.5.12'], true];
        yield 'IPv6 in another notation' => ['fd00:0:0:0:0:0:0:12', ['fd00::12'], true];
        yield 'other IPv6 address' => ['fd00::13', ['fd00::12'], false];
        yield 'IPv4-compatible form is not the IPv4 address' => ['::10.23.5.12', ['10.23.5.12'], false];
        yield 'host name' => ['files.erp.test', ['files.erp.test'], false];
        yield 'address with a port' => ['10.23.5.12:21', ['10.23.5.12'], false];
        yield 'address with a zone' => ['fe80::1%eth0', ['fe80::1'], false];
        yield 'empty peer' => ['', ['10.23.5.12'], false];
        yield 'empty approval' => ['10.23.5.12', [], false];
        yield 'approval that is not an address' => ['10.23.5.12', ['10.23.5.0/24'], false];
    }
}
