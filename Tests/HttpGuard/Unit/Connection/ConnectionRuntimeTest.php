<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection;

use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\ConnectionHarness;
use Netresearch\HttpGuard\Transport\ConnectionRuntime;
use Netresearch\HttpGuard\Transport\NativeProbe;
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
            ConnectionRuntime::assertFileTransferSupported($scheme, false);
        } catch (PolicyException $error) {
            $reason = $error->reasonCode();
        }
        self::assertSame($supported ? null : 'transport_unsupported', $reason);
    }

    /** @param array<string,mixed> $overrides */
    #[DataProvider('certificateChecks')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testATlsTransferToAnAddressNeedsABackendThatChecksItsCertificate(array $overrides, string $scheme, bool $literalTarget, bool $supported): void
    {
        require_once dirname(__DIR__) . '/Transport/Fixtures/RuntimeCapabilities.php';
        RuntimeCapabilityProbe::$overrides = $overrides;
        $reason                            = null;
        try {
            ConnectionRuntime::assertFileTransferSupported($scheme, $literalTarget);
        } catch (PolicyException $error) {
            $reason = $error->reasonCode();
        }
        self::assertSame($supported ? null : 'transport_unsupported', $reason);
    }

    /**
     * @param array<string,mixed> $overrides
     * @param list<string>        $avoiding
     */
    #[DataProvider('operationsWithoutTls13')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnOperationAvoidsTls13WhereItWouldFailWithThisLibcurl(array $overrides, array $avoiding): void
    {
        require_once dirname(__DIR__) . '/Transport/Fixtures/RuntimeCapabilities.php';
        RuntimeCapabilityProbe::$overrides = $overrides;
        self::assertSame($avoiding, array_values(array_filter(['download', 'list', 'upload', 'delete'], ConnectionRuntime::failsOverTls13(...))));
    }

    public static function operationsWithoutTls13(): iterable
    {
        $curl = static fn (int $version, array $backend = ['ssl_version' => 'OpenSSL/3.0.13']): array => ['curl_version' => ['version_number' => $version] + $backend];
        yield 'file-transfer floor' => [$curl(0x073C00), ['download', 'list', 'upload']];
        yield '7.61.1 of RHEL 8' => [$curl(0x073D01, ['ssl_version' => 'OpenSSL/1.1.1k']), ['download', 'list', 'upload']];
        yield 'last patch before 7.63.0' => [$curl(0x073EFF), ['download', 'list', 'upload']];
        yield '7.63.0' => [$curl(0x073F00), ['upload']];
        yield '8.5.0' => [$curl(0x080500), ['upload']];
        yield 'last patch before 8.9.0' => [$curl(0x0808FF), ['upload']];
        yield '8.9.0' => [$curl(0x080900), []];
        yield '8.18.0' => [$curl(0x081200), []];
        yield '7.61.1, TLS library not named' => [$curl(0x073D01, []), ['download', 'list', 'upload']];
        yield '8.5.0, TLS library not named' => [$curl(0x080500, []), ['upload']];
        // libcurl cannot limit the TLS version of wolfSSL. The option would end every operation.
        yield '7.61.1 with wolfSSL' => [$curl(0x073D01, ['ssl_version' => 'wolfSSL/3.15.3']), []];
        yield '8.5.0 with wolfSSL' => [$curl(0x080500, ['ssl_version' => 'wolfSSL/5.6.4']), []];
        yield '8.5.0 with wolfSSL in another spelling' => [$curl(0x080500, ['ssl_version' => 'WolfSSL/5.6.4']), []];
        yield 'no libcurl metadata' => [['curl_version' => false], []];
    }

    public static function certificateChecks(): iterable
    {
        $curl = static fn (int $version, mixed $backend): array => [
            'curl_version' => ['version_number' => $version, 'protocols' => ['ftp', 'ftps'], 'features' => self::SSL] + ($backend === null ? [] : ['ssl_version' => $backend]),
        ];
        foreach (['ftps', 'ftpes'] as $scheme) {
            yield $scheme . ' to an address, OpenSSL 8.18.0' => [$curl(0x081200, 'OpenSSL/3.5.5'), $scheme, true, true];
            // libcurl 8.5.0 and 8.6.0 with mbedTLS do not check the certificate of an address.
            yield $scheme . ' to an address, mbedTLS 8.5.0' => [$curl(0x080500, 'mbedTLS/3.5.1'), $scheme, true, false];
            yield $scheme . ' to an address, mbedTLS 8.6.0' => [$curl(0x080600, 'mbedTLS/3.5.2'), $scheme, true, false];
            yield $scheme . ' to an address, mbedTLS last patch before 8.7.0' => [$curl(0x0806FF, 'mbedTLS/3.5.2'), $scheme, true, false];
            yield $scheme . ' to an address, mbedTLS in another spelling' => [$curl(0x080500, 'MBEDTLS/3.5.1'), $scheme, true, false];
            yield $scheme . ' to an address, mbedTLS among several backends' => [$curl(0x080500, '(OpenSSL/3.0.13) mbedTLS/3.5.1'), $scheme, true, false];
            yield $scheme . ' to an address, backend not named' => [$curl(0x080500, null), $scheme, true, false];
            yield $scheme . ' to an address, backend not a string' => [$curl(0x080500, false), $scheme, true, false];
            yield $scheme . ' to an address, mbedTLS 8.4.0' => [$curl(0x080400, 'mbedTLS/3.5.0'), $scheme, true, true];
            yield $scheme . ' to an address, mbedTLS 8.7.0' => [$curl(0x080700, 'mbedTLS/3.6.0'), $scheme, true, true];
            yield $scheme . ' to an address, OpenSSL 8.5.0' => [$curl(0x080500, 'OpenSSL/3.0.13'), $scheme, true, true];
            yield $scheme . ' to an address, GnuTLS 8.6.0' => [$curl(0x080600, 'GnuTLS/3.8.3'), $scheme, true, true];
            yield $scheme . ' to a host name, mbedTLS 8.5.0' => [$curl(0x080500, 'mbedTLS/3.5.1'), $scheme, false, true];
            yield $scheme . ' to a host name, backend not named' => [$curl(0x080500, null), $scheme, false, true];
        }
        // Cleartext FTP has no certificate to check.
        yield 'ftp to an address, mbedTLS 8.5.0' => [$curl(0x080500, 'mbedTLS/3.5.1'), 'ftp', true, true];
        yield 'ftp to an address, backend not named' => [$curl(0x080500, null), 'ftp', true, true];
    }

    public static function fileTransferCapabilities(): iterable
    {
        $curl = static fn (int $version, array $protocols = ['ftp', 'ftps', 'http'], int $features = self::SSL): array => [
            'curl_version' => ['version_number' => $version, 'protocols' => $protocols, 'features' => $features],
        ];
        foreach (['ftp', 'ftpes', 'ftps'] as $scheme) {
            yield $scheme . ' on libcurl 8.18.0' => [$curl(0x081200), $scheme, true];
            yield $scheme . ' without the curl extension' => [['extension:curl' => false], $scheme, false];
            yield $scheme . ' without curl_exec' => [['function:curl_exec' => false], $scheme, false];
            yield $scheme . ' without curl_setopt_array' => [['function:curl_setopt_array' => false], $scheme, false];
            yield $scheme . ' without libcurl metadata' => [['curl_version' => false], $scheme, false];
            yield $scheme . ' with empty libcurl metadata' => [['curl_version' => []], $scheme, false];
            yield $scheme . ' with a version that is not a number' => [['curl_version' => ['version_number' => '8.5.0', 'protocols' => ['ftp', 'ftps'], 'features' => self::SSL]], $scheme, false];
            yield $scheme . ' below the pin floor' => [$curl(0x073AFF), $scheme, false];
            // 7.59.0 has the pin, and a server reply can still overflow a buffer when the connection closes.
            yield $scheme . ' on 7.59.0' => [$curl(0x073B00), $scheme, false];
            yield $scheme . ' immediately below the file-transfer floor' => [$curl(0x073BFF), $scheme, false];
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
        ] as $constant) {
            yield 'missing ' . $constant => [['defined:' . $constant => false], 'ftp', false];
        }

        // Cleartext FTP needs the floor and the protocol, nothing of TLS.
        yield 'ftp exactly at the file-transfer floor' => [$curl(0x073C00, ['ftp'], 0), 'ftp', true];
        // Implicit TLS is negotiated before the first FTP byte: the same floor is enough.
        yield 'ftps exactly at the file-transfer floor' => [$curl(0x073C00), 'ftps', true];
        yield 'ftps on a libcurl built without FTPS' => [$curl(0x080500, ['ftp', 'http']), 'ftps', false];
        yield 'ftps on a libcurl built without TLS' => [$curl(0x080500, ['ftp', 'ftps'], 0), 'ftps', false];
        yield 'ftps without a feature mask' => [['curl_version' => ['version_number' => 0x080500, 'protocols' => ['ftp', 'ftps']]], 'ftps', false];
        // Explicit TLS needs the release in which a server reply cannot cancel the upgrade.
        yield 'ftpes exactly at the file-transfer floor' => [$curl(0x073C00), 'ftpes', false];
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
        // PHP hands a numeric variable name over as an integer key.
        putenv('3128=http://proxy.invalid:3128');
        $names = ConnectionRuntime::processProxyNames();
        sort($names);
        self::assertSame(['ALL_PROXY', 'FTP_PROXY', 'No_Proxy', 'ftps_proxy'], $names);
        self::assertStringNotContainsString('fixture-secret', json_encode($names, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('proxy.invalid', json_encode($names, JSON_THROW_ON_ERROR));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAVariableOfTheRequestIsNotAProxyVariableOfTheProcess(): void
    {
        require_once __DIR__ . '/Fixtures/NativeProbe.php';
        foreach (getenv() as $name => $value) {
            if (is_string($name) && str_contains(strtolower($name), 'proxy')) {
                putenv($name);
            }
        }
        // Under FastCGI the request header "Proxy" is listed as HTTP_PROXY without being in the
        // environment of the process. A client must not be able to switch the connections off.
        NativeProbe::$requestVariables = ['HTTP_PROXY' => 'http://client.invalid:8080', 'ALL_PROXY' => 'socks5://client.invalid:1080'];
        self::assertSame([], ConnectionRuntime::processProxyNames());
        putenv('ALL_PROXY=socks5://proxy.invalid:1080');
        self::assertSame(['ALL_PROXY'], ConnectionRuntime::processProxyNames());
        putenv('ALL_PROXY');
        // Every value except the empty one counts, also one PHP would read as false.
        putenv('ftp_proxy=0');
        self::assertSame(['ftp_proxy'], ConnectionRuntime::processProxyNames());
        // A list copied before a later putenv() does not name a variable that libcurl would read.
        NativeProbe::$unlistedNames = ['ftp_proxy', 'NO_PROXY', 'Https_Proxy'];
        putenv('NO_PROXY=localhost');
        putenv('Https_Proxy=http://proxy.invalid:3128');
        self::assertSame(['NO_PROXY', 'ftp_proxy'], ConnectionRuntime::processProxyNames());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheRequestListAnswersLikePhpForEveryPrefixOfHttpProxy(): void
    {
        require_once __DIR__ . '/Fixtures/NativeProbe.php';
        foreach (getenv() as $name => $value) {
            if (is_string($name) && str_contains(strtolower($name), 'proxy')) {
                putenv($name);
            }
        }
        // PHP-FPM answers a lookup that is not local from the request first, except for a name that is a
        // prefix of HTTP_PROXY in any letter case; such a name is looked up in the process only.
        NativeProbe::$requestVariables = [
            'HTTP_PROXY'  => 'http://header.invalid:1',
            'http_proxy'  => 'http://lower.invalid:1',
            'Http'        => 'prefix',
            'HTTP_PROXYS' => 'longer',
            'ALL_PROXY'   => 'socks5://param.invalid:1',
        ];
        self::assertFalse(\Netresearch\HttpGuard\Transport\getenv('HTTP_PROXY'));
        self::assertFalse(\Netresearch\HttpGuard\Transport\getenv('http_proxy'));
        self::assertFalse(\Netresearch\HttpGuard\Transport\getenv('Http'));
        self::assertSame('longer', \Netresearch\HttpGuard\Transport\getenv('HTTP_PROXYS'));
        self::assertSame('socks5://param.invalid:1', \Netresearch\HttpGuard\Transport\getenv('ALL_PROXY'));
        foreach (array_keys(NativeProbe::$requestVariables) as $name) {
            self::assertFalse(\Netresearch\HttpGuard\Transport\getenv($name, true));
        }
        // The list names the request entries, and one of them replaces a process variable of its name.
        putenv('ALL_PROXY=socks5://process.invalid:1');
        self::assertSame('socks5://param.invalid:1', \Netresearch\HttpGuard\Transport\getenv()['ALL_PROXY']);
        self::assertSame(['ALL_PROXY'], ConnectionRuntime::processProxyNames());
        putenv('ALL_PROXY');
        putenv('http_proxy=http://process.invalid:1');
        self::assertSame('http://process.invalid:1', \Netresearch\HttpGuard\Transport\getenv('http_proxy'));
        self::assertSame(['http_proxy'], ConnectionRuntime::processProxyNames());
        putenv('http_proxy');
    }

    /**
     * @param list<string>        $addresses
     * @param array<string,mixed> $overrides
     */
    #[DataProvider('pins')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnIpv6PinNeedsALibcurlThatCanUseIt(array $addresses, array $overrides, bool $supported): void
    {
        require_once dirname(__DIR__) . '/Transport/Fixtures/RuntimeCapabilities.php';
        RuntimeCapabilityProbe::$overrides = $overrides;
        $reason                            = null;
        try {
            ConnectionRuntime::assertPinSupported($addresses);
        } catch (PolicyException $error) {
            $reason = $error->reasonCode();
        }
        self::assertSame($supported ? null : 'transport_unsupported', $reason);
    }

    public static function pins(): iterable
    {
        $curl = static fn (int $features): array => ['curl_version' => ['version_number' => 0x080500, 'protocols' => ['ftp', 'ftps'], 'features' => $features]];
        yield 'IPv4 without IPv6 support' => [['10.23.5.12', '10.23.5.13'], $curl(self::SSL), true];
        yield 'IPv4 without libcurl metadata' => [['10.23.5.12'], ['curl_version' => false], true];
        yield 'IPv6 with IPv6 support' => [['fd00::12'], $curl(self::SSL | CURL_VERSION_IPV6), true];
        yield 'IPv6 on the installed runtime' => [['fd00::12'], [], (curl_version()['features'] & CURL_VERSION_IPV6) !== 0];
        // libcurl before 7.78.0 skips a pin it cannot use and resolves the name itself.
        yield 'IPv6 without IPv6 support' => [['fd00::12'], $curl(self::SSL), false];
        yield 'IPv4 and IPv6 without IPv6 support' => [['10.23.5.12', 'fd00::12'], $curl(self::SSL), false];
        yield 'IPv4-mapped IPv6 without IPv6 support' => [['::ffff:10.23.5.12'], $curl(self::SSL), false];
        yield 'IPv6 without a feature mask' => [['fd00::12'], ['curl_version' => ['version_number' => 0x080500, 'protocols' => ['ftp']]], false];
        yield 'IPv6 with a feature mask that is not a number' => [['fd00::12'], ['curl_version' => ['version_number' => 0x080500, 'features' => 'ipv6']], false];
        yield 'IPv6 without libcurl metadata' => [['fd00::12'], ['curl_version' => false], false];
    }

    public function testASocketAddressBracketsAnIpv6LiteralOnly(): void
    {
        self::assertSame('tcp://10.23.5.12:21', ConnectionRuntime::socketAddress('10.23.5.12', 21));
        self::assertSame('tcp://[fd00::12]:990', ConnectionRuntime::socketAddress('fd00::12', 990));
        self::assertSame('tcp://[::ffff:10.23.5.12]:65535', ConnectionRuntime::socketAddress('::ffff:10.23.5.12', 65535));
        self::assertSame('tcp://files.erp.test:22', ConnectionRuntime::socketAddress('files.erp.test', 22));
    }

    /** @param array{string,int}|null $expected */
    #[DataProvider('socketNames')]
    public function testASocketNameIsSplitIntoAddressAndPortOrRefused(string $name, ?array $expected): void
    {
        self::assertSame($expected, ConnectionRuntime::socketName($name));
    }

    public static function socketNames(): iterable
    {
        yield 'IPv4' => ['10.23.5.12:21', ['10.23.5.12', 21]];
        yield 'bracketed IPv6' => ['[fd00::12]:990', ['fd00::12', 990]];
        yield 'unbracketed IPv6' => ['fd00::12:990', ['fd00::12', 990]];
        yield 'IPv4-mapped IPv6' => ['[::FFFF:10.23.5.12]:65535', ['::FFFF:10.23.5.12', 65535]];
        yield 'port with leading zeros' => ['10.23.5.12:00021', ['10.23.5.12', 21]];
        yield 'host name' => ['files.erp.test:21', null];
        yield 'no port' => ['10.23.5.12', null];
        yield 'empty port' => ['10.23.5.12:', null];
        yield 'six port digits' => ['10.23.5.12:100000', null];
        yield 'leading text' => ['peer 10.23.5.12:21', null];
        yield 'leading line' => ["files.erp.test\n10.23.5.12:21", null];
        yield 'trailing text' => ['10.23.5.12:21 peer', null];
        yield 'trailing line break' => ["10.23.5.12:21\n", null];
        yield 'unix socket path' => ['/run/service.sock', null];
        yield 'empty' => ['', null];
    }

    public function testATimeBudgetIsCountedInWholeNanoseconds(): void
    {
        self::assertSame(1001000, ConnectionRuntime::deadline(1000, 1));
        self::assertSame(600000000007, ConnectionRuntime::deadline(7, 600000));
        self::assertSame(1.5, ConnectionRuntime::secondsLeft(3500000000, 2000000000));
        self::assertSame(1.0E-9, ConnectionRuntime::secondsLeft(2000000001, 2000000000));
        // A reached deadline leaves nothing: no connection attempt starts with a zero timeout.
        self::assertNull(ConnectionRuntime::secondsLeft(2000000000, 2000000000));
        self::assertNull(ConnectionRuntime::secondsLeft(2000000000, 2000000001));
    }

    /** hrtime() returns its nanoseconds as a float on 32-bit PHP. */
    public function testATimeBudgetTakesTheFloatNanosecondsOf32BitPhp(): void
    {
        self::assertSame(1299307563267905.0, ConnectionRuntime::deadline(1299307553267905.0, 10));
        self::assertSame(1.5, ConnectionRuntime::secondsLeft(3500000000.0, 2000000000.0));
        self::assertNull(ConnectionRuntime::secondsLeft(2000000000.0, 2000000000.0));
        self::assertTrue(ConnectionRuntime::spent(5000000000.0, 4998000000.0));
        self::assertFalse(ConnectionRuntime::spent(5000000000.0, 4997999999.0));
    }

    public function testAnAttemptWithinTwoMillisecondsOfItsDeadlineUsedUpItsBudget(): void
    {
        // PHP cuts a connect timeout to whole milliseconds, so an attempt that waited its full share can end early.
        self::assertTrue(ConnectionRuntime::spent(5000000000, 4998000000));
        self::assertFalse(ConnectionRuntime::spent(5000000000, 4997999999));
        self::assertTrue(ConnectionRuntime::spent(5000000000, 5000000000));
        self::assertTrue(ConnectionRuntime::spent(5000000000, 5000000001));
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

    #[DataProvider('alternativeNames')]
    public function testOnlyAnIpAddressEntryCertifiesAnAddress(string $certificate, string $address, bool $expected): void
    {
        self::assertSame($expected, ConnectionRuntime::certifiesAddress($certificate, $address));
    }

    /** Certificates built in DER; only their structure matters, not a signature. */
    public static function alternativeNames(): iterable
    {
        $ipv4 = self::ipEntry('10.23.5.12');
        yield 'IPv4 entry' => [self::certificateWith([$ipv4]), '10.23.5.12', true];
        yield 'IPv4 entry after other entries' => [self::certificateWith([self::der(0x82, 'files.erp.test'), self::der(0x81, 'ops@erp.test'), self::ipEntry('10.23.5.13'), $ipv4]), '10.23.5.12', true];
        yield 'IPv6 entry' => [self::certificateWith([self::ipEntry('fd00::12')]), 'fd00::12', true];
        yield 'IPv6 loopback entry' => [self::certificateWith([self::ipEntry('::1')]), '::1', true];
        yield 'other IPv4 entry' => [self::certificateWith([self::ipEntry('10.23.5.13')]), '10.23.5.12', false];
        yield 'DNS name that spells the address' => [self::certificateWith([self::der(0x82, '10.23.5.12')]), '10.23.5.12', false];
        // openssl_x509_parse() prints this as "DNS:x, IP Address:10.23.5.12".
        yield 'DNS name that prints like an IP address entry' => [self::certificateWith([self::der(0x82, 'x, IP Address:10.23.5.12')]), '10.23.5.12', false];
        yield 'URI with the address' => [self::certificateWith([self::der(0x86, 'https://10.23.5.12/')]), '10.23.5.12', false];
        yield 'IPv4-mapped entry for an IPv4 address' => [self::certificateWith([self::ipEntry('::ffff:10.23.5.12')]), '10.23.5.12', false];
        yield 'IPv4 entry for an IPv4-mapped address' => [self::certificateWith([$ipv4]), '::ffff:10.23.5.12', true];
        yield 'other IPv4 entry for an IPv4-mapped address' => [self::certificateWith([self::ipEntry('10.23.5.13')]), '::ffff:10.23.5.12', false];
        yield 'IP address entry of five bytes' => [self::certificateWith([self::der(0x87, (string) inet_pton('10.23.5.12') . "\x00")]), '10.23.5.12', false];
        yield 'constructed entry with the tag number of an IP address' => [self::certificateWith([self::der(0xA7, (string) inet_pton('10.23.5.12'))]), '10.23.5.12', false];
        yield 'no entries' => [self::certificateWith([]), '10.23.5.12', false];
        yield 'target that is not an address' => [self::certificateWith([$ipv4]), 'files.erp.test', false];
        yield 'entry in another extension' => [self::certificateWith([$ipv4], "\x55\x1D\x12"), '10.23.5.12', false];
        yield 'critical extension' => [self::certificateWith([$ipv4], critical: true), '10.23.5.12', true];
        yield 'second extension' => [self::der(0x30, self::der(0x30, self::der(0xA0, self::der(0x02, "\x02")) . self::der(0xA3, self::der(0x30, self::extension([self::der(0x82, 'a.test')], "\x55\x1D\x0E") . self::extension([$ipv4]))))), '10.23.5.12', true];
        yield 'entry outside the extensions field' => [self::der(0x30, self::der(0x30, self::der(0xA2, self::der(0x30, self::extension([$ipv4]))))), '10.23.5.12', false];
        yield 'empty string' => ['', '10.23.5.12', false];
        $valid = self::certificateWith([$ipv4]);
        yield 'trailing byte' => [$valid . "\x00", '10.23.5.12', false];
        yield 'truncated' => [substr($valid, 0, -1), '10.23.5.12', false];
        yield 'outer element that is not a sequence' => ["\x31" . substr($valid, 1), '10.23.5.12', false];
        yield 'to-be-signed part that is not a sequence' => [self::der(0x30, self::der(0x31, self::der(0xA3, self::der(0x30, self::extension([$ipv4]))))), '10.23.5.12', false];
        yield 'extensions that are not a sequence' => [self::der(0x30, self::der(0x30, self::der(0xA3, self::der(0x31, self::extension([$ipv4]))))), '10.23.5.12', false];
        yield 'extensions field with a byte after the sequence' => [self::der(0x30, self::der(0x30, self::der(0xA3, self::der(0x30, self::extension([$ipv4])) . "\x00"))), '10.23.5.12', false];
        yield 'names that are not a sequence' => [self::der(0x30, self::der(0x30, self::der(0xA3, self::der(0x30, self::der(0x30, self::der(0x06, "\x55\x1D\x11") . self::der(0x04, self::der(0x31, $ipv4))))))), '10.23.5.12', false];
        yield 'names with a byte after the sequence' => [self::der(0x30, self::der(0x30, self::der(0xA3, self::der(0x30, self::der(0x30, self::der(0x06, "\x55\x1D\x11") . self::der(0x04, self::der(0x30, $ipv4) . "\x00")))))), '10.23.5.12', false];
        yield 'value that is not an octet string' => [self::der(0x30, self::der(0x30, self::der(0xA3, self::der(0x30, self::der(0x30, self::der(0x06, "\x55\x1D\x11") . self::der(0x03, self::der(0x30, $ipv4))))))), '10.23.5.12', false];
        yield 'extension that is not a sequence' => [self::der(0x30, self::der(0x30, self::der(0xA3, self::der(0x30, self::der(0x31, self::der(0x06, "\x55\x1D\x11") . self::der(0x04, self::der(0x30, $ipv4))))))), '10.23.5.12', false];
        yield 'identifier that is not an object identifier' => [self::der(0x30, self::der(0x30, self::der(0xA3, self::der(0x30, self::der(0x30, self::der(0x04, "\x55\x1D\x11") . self::der(0x04, self::der(0x30, $ipv4))))))), '10.23.5.12', false];
        yield 'element longer than its parent' => [self::der(0x30, self::der(0x30, "\xA3\x7F" . self::der(0x30, self::extension([$ipv4])))), '10.23.5.12', false];
        yield 'indefinite length' => ["\x30\x80" . substr($valid, 2) . "\x00\x00", '10.23.5.12', false];
        yield 'multi-byte tag' => [self::der(0x30, self::der(0x30, "\xBF\x03" . substr(self::der(0xA3, self::der(0x30, self::extension([$ipv4]))), 1))), '10.23.5.12', false];
        yield 'length of five bytes' => ["\x30\x85\x00" . pack('N', strlen($valid) - 2) . substr($valid, 2), '10.23.5.12', false];
    }

    public function testLongFormLengthsAreRead(): void
    {
        $names = [self::der(0x82, str_repeat('a', 300)), self::ipEntry('10.23.5.12')];
        $der   = self::certificateWith($names);
        self::assertSame("\x30\x82", substr($der, 0, 2));
        self::assertSame([(string) inet_pton('10.23.5.12')], ConnectionRuntime::certifiedAddresses($der));
        self::assertSame([], ConnectionRuntime::certifiedAddresses("\x30\x82\x01"));
        self::assertSame([], ConnectionRuntime::certifiedAddresses("\x30"));
    }

    public function testAllIpAddressEntriesAreReturnedInOrder(): void
    {
        $der = self::certificateWith([self::ipEntry('10.23.5.13'), self::der(0x82, 'a.test'), self::ipEntry('fd00::12')]);
        self::assertSame([(string) inet_pton('10.23.5.13'), (string) inet_pton('fd00::12')], ConnectionRuntime::certifiedAddresses($der));
    }

    public function testACertificateThatOpenSslSignedIsRead(): void
    {
        $certificate = ConnectionHarness::certificate('service.fixture.test', '', "@names\n[names]\nDNS.1 = x, IP Address:10.23.5.12\nIP.1 = 10.23.5.13\nIP.2 = fd00::12");
        try {
            $pem = (string) file_get_contents($certificate['authority']);
            $der = (string) base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem), true);
            self::assertSame([(string) inet_pton('10.23.5.13'), (string) inet_pton('fd00::12')], ConnectionRuntime::certifiedAddresses($der));
            self::assertFalse(ConnectionRuntime::certifiesAddress($der, '10.23.5.12'));
            self::assertTrue(ConnectionRuntime::certifiesAddress($der, '10.23.5.13'));
        } finally {
            ConnectionHarness::removeCertificate($certificate['directory']);
        }
    }

    /** @param list<string> $names */
    #[DataProvider('certifiedNames')]
    public function testOnlyADnsEntryCertifiesAName(array $names, string $host, bool $expected): void
    {
        self::assertSame($expected, ConnectionRuntime::certifiesName(self::certificateWith($names), $host));
    }

    public static function certifiedNames(): iterable
    {
        $host = 'files.erp.test';
        yield 'exact name' => [[self::der(0x82, $host)], $host, true];
        yield 'letter case' => [[self::der(0x82, 'Files.ERP.test')], $host, true];
        yield 'later entry' => [[self::der(0x82, 'a.test'), self::ipEntry('10.23.5.12'), self::der(0x82, $host)], $host, true];
        yield 'wildcard for the first label' => [[self::der(0x82, '*.erp.test')], $host, true];
        yield 'wildcard for two labels' => [[self::der(0x82, '*.test')], $host, false];
        yield 'wildcard below a top-level name' => [[self::der(0x82, '*.test')], 'erp.test', false];
        yield 'wildcard for the parent name' => [[self::der(0x82, '*.erp.test')], 'erp.test', false];
        yield 'wildcard inside a label' => [[self::der(0x82, 'f*.erp.test')], $host, false];
        yield 'wildcard in the second label' => [[self::der(0x82, 'files.*.test')], $host, false];
        yield 'bare wildcard' => [[self::der(0x82, '*')], $host, false];
        yield 'suffix without a label boundary' => [[self::der(0x82, '*.rp.test')], $host, false];
        yield 'name with a NUL byte' => [[self::der(0x82, $host . "\x00.attacker.test")], $host, false];
        yield 'name that prints like two entries' => [[self::der(0x82, 'x, DNS:' . $host)], $host, false];
        yield 'name in a URI' => [[self::der(0x86, $host)], $host, false];
        yield 'empty name' => [[self::der(0x82, '')], $host, false];
        yield 'no entries' => [[], $host, false];
    }

    /** @param list<string> $names */
    private static function certificateWith(array $names, string $identifier = "\x55\x1D\x11", bool $critical = false): string
    {
        $toBeSigned = self::der(0xA0, self::der(0x02, "\x02")) . self::der(0x02, "\x01") . self::der(0x30, self::der(0x06, "\x2A\x86\x48\xCE\x3D\x04\x03\x02"))
            . self::der(0xA3, self::der(0x30, self::extension($names, $identifier, $critical)));

        return self::der(0x30, self::der(0x30, $toBeSigned) . self::der(0x30, self::der(0x06, "\x2A\x86\x48\xCE\x3D\x04\x03\x02")) . self::der(0x03, "\x00"));
    }

    /** @param list<string> $names */
    private static function extension(array $names, string $identifier = "\x55\x1D\x11", bool $critical = false): string
    {
        return self::der(0x30, self::der(0x06, $identifier) . ($critical ? self::der(0x01, "\xFF") : '') . self::der(0x04, self::der(0x30, implode('', $names))));
    }

    private static function ipEntry(string $address): string
    {
        return self::der(0x87, (string) inet_pton($address));
    }

    private static function der(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $content;
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }
}
