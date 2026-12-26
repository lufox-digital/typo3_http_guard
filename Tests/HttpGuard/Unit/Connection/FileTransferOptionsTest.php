<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection;

use Netresearch\HttpGuard\ConnectionProfile;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\RemotePath;
use Netresearch\HttpGuard\TransferCredentials;
use Netresearch\HttpGuard\Transport\ConnectionRuntime;
use Netresearch\HttpGuard\Transport\FileTransferOptions;
use Netresearch\HttpGuard\Transport\RuntimeCapabilityProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The complete libcurl option set of every operation, written out a second time on purpose: an
 * option that is added, dropped or changed in the builder must be changed here as well.
 */
final class FileTransferOptionsTest extends TestCase
{
    /** Options that are identical for every scheme and every operation. */
    private const INVARIANT = [
        CURLOPT_REDIR_PROTOCOLS         => 0,
        CURLOPT_FOLLOWLOCATION          => false,
        CURLOPT_MAXREDIRS               => 0,
        CURLOPT_PATH_AS_IS              => true,
        CURLOPT_PROXY                   => '',
        CURLOPT_NOPROXY                 => '*',
        CURLOPT_FRESH_CONNECT           => true,
        CURLOPT_FORBID_REUSE            => true,
        CURLOPT_DNS_CACHE_TIMEOUT       => 0,
        CURLOPT_DNS_USE_GLOBAL_CACHE    => false,
        CURLOPT_NETRC                   => CURL_NETRC_IGNORED,
        CURLOPT_USERNAME                => 'transfer',
        CURLOPT_PASSWORD                => 'fixture pass 9',
        CURLOPT_NOSIGNAL                => true,
        CURLOPT_NOPROGRESS              => true,
        CURLOPT_HEADER                  => false,
        CURLOPT_CONNECTTIMEOUT_MS       => 2500,
        CURLOPT_TIMEOUT_MS              => 60000,
        CURLOPT_FTP_RESPONSE_TIMEOUT    => 3,
        CURLOPT_FTPPORT                 => null,
        CURLOPT_FTP_USE_EPRT            => false,
        CURLOPT_FTP_USE_EPSV            => true,
        CURLOPT_FTP_SKIP_PASV_IP        => true,
        CURLOPT_FTP_FILEMETHOD          => CURLFTPMETHOD_MULTICWD,
        CURLOPT_FTP_CREATE_MISSING_DIRS => 0,
        CURLOPT_TRANSFERTEXT            => false,
        CURLOPT_WILDCARDMATCH           => false,
    ];

    /** Options every TLS-protected scheme adds. */
    private const TLS = [
        CURLOPT_USE_SSL        => CURLUSESSL_ALL,
        CURLOPT_FTPSSLAUTH     => CURLFTPAUTH_TLS,
        CURLOPT_FTP_SSL_CCC    => CURLFTPSSL_CCC_NONE,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_SSLVERSION     => CURL_SSLVERSION_TLSv1_2,
    ];

    private static function profile(string $scheme, string $host, int $port, ?string $caFile = null): ConnectionProfile
    {
        return new ConnectionProfile('erp-files', $scheme, $host, $port, ['10.23.5.0/24', 'fd00::/64'], false, [], $caFile, 'ERP export', 'Integration team', null, null);
    }

    private static function credentials(): TransferCredentials
    {
        return new TransferCredentials('transfer', 'fixture pass 9');
    }

    /**
     * @param array<int,mixed> $expected
     * @param array<int,mixed> $actual
     */
    private static function assertOptions(array $expected, array $actual): void
    {
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
    }

    /**
     * The value an operation has with the libcurl of this PHP; the test of the limit below fixes it for each version.
     *
     * @return array<int,int>
     */
    private static function tlsVersions(string $operation): array
    {
        return [CURLOPT_SSLVERSION => ConnectionRuntime::failsOverTls13($operation) ? CURL_SSLVERSION_TLSv1_2 | CURL_SSLVERSION_MAX_TLSv1_2 : CURL_SSLVERSION_TLSv1_2];
    }

    /**
     * An operation over TLS stays below TLS 1.3 only with a libcurl with which it would fail there.
     *
     * @param list<string> $limited
     */
    #[DataProvider('limitedTlsVersions')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnlyAnOperationThatWouldFailOverTls13IsLimitedToTls12(string $scheme, int $libcurl, array $limited): void
    {
        require_once dirname(__DIR__) . '/Transport/Fixtures/RuntimeCapabilities.php';
        RuntimeCapabilityProbe::$overrides = ['curl_version' => ['version_number' => $libcurl, 'features' => CURL_VERSION_SSL, 'ssl_version' => 'OpenSSL/3.0.13']];
        $other                             = $scheme === 'ftp' ? null : CURL_SSLVERSION_TLSv1_2;
        $expected                          = [];
        $versions                          = [];
        foreach (['download', 'list', 'delete', 'upload'] as $operation) {
            $path                 = $operation === 'list' ? RemotePath::directory('/export') : RemotePath::file('/export/report.csv');
            $versions[$operation] = FileTransferOptions::build($operation, self::profile($scheme, 'files.erp.test', 21), ['10.23.5.12'], $path, self::credentials(), 2500, 60000, 10)[CURLOPT_SSLVERSION] ?? null;
            $expected[$operation] = in_array($operation, $limited, true) ? CURL_SSLVERSION_TLSv1_2 | CURL_SSLVERSION_MAX_TLSv1_2 : $other;
        }
        self::assertSame($expected, $versions);
    }

    public static function limitedTlsVersions(): iterable
    {
        foreach (['ftps', 'ftpes'] as $scheme) {
            yield $scheme . ' with libcurl 8.8.0' => [$scheme, 0x080800, ['upload']];
            yield $scheme . ' with libcurl 8.9.0' => [$scheme, 0x080900, []];
        }
        yield 'ftps with libcurl 7.61.1' => ['ftps', 0x073D01, ['download', 'list', 'upload']];
        yield 'ftps with libcurl 7.63.0' => ['ftps', 0x073F00, ['upload']];
        yield 'ftp with libcurl 7.61.1' => ['ftp', 0x073D01, []];
    }

    public function testACleartextDownloadIsPinnedToEveryApprovedAddress(): void
    {
        $options = FileTransferOptions::build(
            'download',
            self::profile('ftp', 'files.erp.test', 21),
            ['10.23.5.12', 'fd00::12'],
            RemotePath::file('/export/report.csv'),
            self::credentials(),
            2500,
            60000,
            1024,
        );
        self::assertOptions(
            self::INVARIANT + [
                CURLOPT_URL                   => 'ftp://files.erp.test:21//export/report.csv',
                CURLOPT_PROTOCOLS             => CURLPROTO_FTP,
                CURLOPT_USE_SSL               => 0,
                CURLOPT_UPLOAD                => false,
                CURLOPT_IGNORE_CONTENT_LENGTH => true,
                CURLOPT_NOBODY                => false,
                CURLOPT_DIRLISTONLY           => false,
                CURLOPT_RESOLVE               => ['files.erp.test:21:10.23.5.12,[fd00::12]'],
                CURLOPT_MAXFILESIZE           => 1024,
                CURLOPT_PREQUOTE              => ['*SIZE /export/report.csv'],
            ],
            $options,
        );
    }

    public function testAnExplicitTlsUploadRequiresTlsForControlAndDataAndVerifiesTheConfiguredName(): void
    {
        $options = FileTransferOptions::build(
            'upload',
            self::profile('ftpes', 'files.erp.test', 21, '/etc/ssl/erp/authority.pem'),
            ['10.23.5.12'],
            RemotePath::file('/export/annual report.csv'),
            self::credentials(),
            2500,
            60000,
            70000,
        );
        self::assertOptions(
            self::INVARIANT + self::tlsVersions('upload') + self::TLS + [
                CURLOPT_URL                   => 'ftp://files.erp.test:21//export/annual%20report.csv',
                CURLOPT_PROTOCOLS             => CURLPROTO_FTP,
                CURLOPT_UPLOAD                => true,
                CURLOPT_IGNORE_CONTENT_LENGTH => false,
                CURLOPT_NOBODY                => false,
                CURLOPT_DIRLISTONLY           => false,
                CURLOPT_CAINFO                => '/etc/ssl/erp/authority.pem',
                CURLOPT_RESOLVE               => ['files.erp.test:21:10.23.5.12'],
                CURLOPT_INFILESIZE            => 70000,
            ],
            $options,
        );
    }

    public function testAnImplicitTlsListingUsesTheFtpsProtocolOnly(): void
    {
        $options = FileTransferOptions::build(
            'list',
            self::profile('ftps', 'files.erp.test', 990),
            ['10.23.5.12'],
            RemotePath::directory('/export/'),
            self::credentials(),
            2500,
            60000,
            4096,
        );
        self::assertOptions(
            self::INVARIANT + self::tlsVersions('list') + self::TLS + [
                CURLOPT_URL                   => 'ftps://files.erp.test:990//export/',
                CURLOPT_PROTOCOLS             => CURLPROTO_FTPS,
                CURLOPT_UPLOAD                => false,
                CURLOPT_IGNORE_CONTENT_LENGTH => false,
                CURLOPT_NOBODY                => false,
                CURLOPT_DIRLISTONLY           => true,
                CURLOPT_RESOLVE               => ['files.erp.test:990:10.23.5.12'],
            ],
            $options,
        );
        $root = FileTransferOptions::build('list', self::profile('ftps', 'files.erp.test', 990), ['10.23.5.12'], RemotePath::directory('/'), self::credentials(), 2500, 60000, 4096);
        self::assertSame('ftps://files.erp.test:990//', $root[CURLOPT_URL]);
    }

    public function testADeletionSendsOneCommandWithTheLiteralPathAndTransfersNothing(): void
    {
        $options = FileTransferOptions::build(
            'delete',
            self::profile('ftp', 'files.erp.test', 21),
            ['10.23.5.12'],
            RemotePath::file('/export/old 100%.csv'),
            self::credentials(),
            2500,
            60000,
            null,
        );
        self::assertOptions(
            self::INVARIANT + [
                CURLOPT_URL                   => 'ftp://files.erp.test:21/',
                CURLOPT_PROTOCOLS             => CURLPROTO_FTP,
                CURLOPT_USE_SSL               => 0,
                CURLOPT_UPLOAD                => false,
                CURLOPT_IGNORE_CONTENT_LENGTH => false,
                CURLOPT_NOBODY                => true,
                CURLOPT_DIRLISTONLY           => false,
                CURLOPT_RESOLVE               => ['files.erp.test:21:10.23.5.12'],
                CURLOPT_QUOTE                 => ['DELE /export/old 100%.csv'],
            ],
            $options,
        );
    }

    #[DataProvider('unpinnedTargets')]
    public function testALiteralTargetAndAModeWithoutAPlanCarryNoResolveEntry(string $host, ?array $approved, string $url): void
    {
        $options = FileTransferOptions::build('download', self::profile('ftp', $host, 2121), $approved, RemotePath::file('/a'), self::credentials(), 2500, 60000, null);
        self::assertArrayNotHasKey(CURLOPT_RESOLVE, $options);
        self::assertArrayNotHasKey(CURLOPT_MAXFILESIZE, $options);
        self::assertSame($url, $options[CURLOPT_URL]);
        // The proxy ban and the passive-mode protections do not depend on a plan.
        self::assertSame(['', '*', true, null, false], [$options[CURLOPT_PROXY], $options[CURLOPT_NOPROXY], $options[CURLOPT_FTP_SKIP_PASV_IP], $options[CURLOPT_FTPPORT], $options[CURLOPT_FTP_USE_EPRT]]);
    }

    public static function unpinnedTargets(): iterable
    {
        yield 'IPv4 literal with a plan' => ['10.23.5.12', ['10.23.5.12'], 'ftp://10.23.5.12:2121//a'];
        yield 'IPv6 literal with a plan' => ['fd00::12', ['fd00::12'], 'ftp://[fd00::12]:2121//a'];
        yield 'host name without a plan' => ['files.erp.test', null, 'ftp://files.erp.test:2121//a'];
        yield 'IPv4 literal without a plan' => ['10.23.5.12', null, 'ftp://10.23.5.12:2121//a'];
    }

    public function testTheSizeLimitIsHandedToLibcurlOnlyWhereItsOptionCanHoldIt(): void
    {
        $build = static fn (?int $size): array => FileTransferOptions::build('download', self::profile('ftp', 'files.erp.test', 21), ['10.23.5.12'], RemotePath::file('/a'), self::credentials(), 2500, 60000, $size);
        self::assertSame(0, $build(0)[CURLOPT_MAXFILESIZE]);
        self::assertSame(0x7FFFFFFF, $build(0x7FFFFFFF)[CURLOPT_MAXFILESIZE]);
        self::assertArrayNotHasKey(CURLOPT_MAXFILESIZE, $build(0x80000000));
        self::assertArrayNotHasKey(CURLOPT_MAXFILESIZE, $build(null));
        // A listing has no size the server could announce: only the receiving side counts.
        $list = FileTransferOptions::build('list', self::profile('ftp', 'files.erp.test', 21), ['10.23.5.12'], RemotePath::directory('/'), self::credentials(), 2500, 60000, 10);
        self::assertArrayNotHasKey(CURLOPT_MAXFILESIZE, $list);
        // The upload size is a C long as well, 32 bits wide on 64-bit Windows. Without it libcurl
        // sends until the producer is exhausted; the client still counts the bytes it sent.
        $upload = static fn (int $size): array => FileTransferOptions::build('upload', self::profile('ftp', 'files.erp.test', 21), ['10.23.5.12'], RemotePath::file('/a'), self::credentials(), 2500, 60000, $size);
        self::assertSame(0, $upload(0)[CURLOPT_INFILESIZE]);
        self::assertSame(0x7FFFFFFF, $upload(0x7FFFFFFF)[CURLOPT_INFILESIZE]);
        self::assertArrayNotHasKey(CURLOPT_INFILESIZE, $upload(0x80000000));
        self::assertArrayNotHasKey(CURLOPT_INFILESIZE, $upload(0x100000000));
        self::assertTrue($upload(0x80000000)[CURLOPT_UPLOAD]);
    }

    public function testCallerValuesReachOnlyTheirOwnOption(): void
    {
        $credentials = new TransferCredentials('user@erp:name', 'p@ss:w/rd?#');
        $options     = FileTransferOptions::build('download', self::profile('ftpes', 'files.erp.test', 21), ['10.23.5.12'], RemotePath::file('/export/a@b:c?d#e;type=a'), $credentials, 2500, 60000, 10);
        self::assertSame('ftp://files.erp.test:21//export/a%40b%3Ac%3Fd%23e%3Btype%3Da', $options[CURLOPT_URL]);
        self::assertSame('user@erp:name', $options[CURLOPT_USERNAME]);
        self::assertSame('p@ss:w/rd?#', $options[CURLOPT_PASSWORD]);
        foreach ($options as $option => $value) {
            if ($option !== CURLOPT_USERNAME && $option !== CURLOPT_PASSWORD) {
                self::assertStringNotContainsString('p@ss', json_encode($value, JSON_THROW_ON_ERROR));
                self::assertStringNotContainsString('user@erp', json_encode($value, JSON_THROW_ON_ERROR));
            }
        }
        self::assertArrayNotHasKey(CURLOPT_USERPWD, $options);
        self::assertArrayNotHasKey(CURLOPT_CAINFO, $options);
    }

    public function testTheConnectTimeoutBoundsEveryServerReplyInWholeSeconds(): void
    {
        $build = static fn (int $connect): array => FileTransferOptions::build('download', self::profile('ftp', 'files.erp.test', 21), null, RemotePath::file('/a'), self::credentials(), $connect, 60000, null);
        self::assertSame([1, 1, 2, 600], [$build(1)[CURLOPT_FTP_RESPONSE_TIMEOUT], $build(1000)[CURLOPT_FTP_RESPONSE_TIMEOUT], $build(1001)[CURLOPT_FTP_RESPONSE_TIMEOUT], $build(600000)[CURLOPT_FTP_RESPONSE_TIMEOUT]]);
    }

    public function testTheTimeoutRangesIncludeTheirBounds(): void
    {
        $build = static fn (int $connect, int $total): array => FileTransferOptions::build('download', self::profile('ftp', 'files.erp.test', 21), null, RemotePath::file('/a'), self::credentials(), $connect, $total, 0);
        self::assertSame([1, 1], [$build(1, 1)[CURLOPT_CONNECTTIMEOUT_MS], $build(1, 1)[CURLOPT_TIMEOUT_MS]]);
        self::assertSame([600000, 86400000], [$build(600000, 86400000)[CURLOPT_CONNECTTIMEOUT_MS], $build(600000, 86400000)[CURLOPT_TIMEOUT_MS]]);
    }

    /** @param list<string>|null $approved */
    #[DataProvider('refusals')]
    public function testAnInputTheBuilderCannotExpressSafelyIsRefused(string $operation, string $scheme, ?array $approved, int $connect, int $total, ?int $size, string $reason): void
    {
        try {
            FileTransferOptions::build($operation, self::profile($scheme, 'files.erp.test', 21), $approved, RemotePath::file('/a'), self::credentials(), $connect, $total, $size);
            self::fail('The option set was built');
        } catch (PolicyException $error) {
            self::assertSame($reason, $error->reasonCode());
        }
    }

    public static function refusals(): iterable
    {
        yield 'unknown operation' => ['rename', 'ftp', ['10.23.5.12'], 2500, 60000, null, 'option_forbidden'];
        yield 'operation in another case' => ['Download', 'ftp', ['10.23.5.12'], 2500, 60000, null, 'option_forbidden'];
        yield 'no connect timeout' => ['download', 'ftp', ['10.23.5.12'], 0, 60000, null, 'option_forbidden'];
        yield 'connect timeout above ten minutes' => ['download', 'ftp', ['10.23.5.12'], 600001, 60000, null, 'option_forbidden'];
        yield 'no total timeout' => ['download', 'ftp', ['10.23.5.12'], 2500, 0, null, 'option_forbidden'];
        yield 'total timeout above one day' => ['download', 'ftp', ['10.23.5.12'], 2500, 86400001, null, 'option_forbidden'];
        yield 'negative size' => ['download', 'ftp', ['10.23.5.12'], 2500, 60000, -1, 'option_forbidden'];
        yield 'upload without a size' => ['upload', 'ftp', ['10.23.5.12'], 2500, 60000, null, 'option_forbidden'];
        yield 'plan without an address' => ['download', 'ftp', [], 2500, 60000, null, 'resolution_unverified'];
        yield 'plan with a host name' => ['download', 'ftp', ['files.erp.test'], 2500, 60000, null, 'resolution_unverified'];
        yield 'plan with a second pin entry' => ['download', 'ftp', ['10.23.5.12,10.23.6.12'], 2500, 60000, null, 'resolution_unverified'];
        foreach (['sftp', 'ssh', 'tcp', 'tls', 'https', 'http', 'file', 'scp', 'gopher', 'FTP'] as $scheme) {
            yield 'profile of scheme ' . $scheme => ['download', $scheme, ['10.23.5.12'], 2500, 60000, null, 'endpoint_mismatch'];
        }
    }
}
