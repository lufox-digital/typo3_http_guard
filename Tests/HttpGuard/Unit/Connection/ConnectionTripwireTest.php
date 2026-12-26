<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection;

use Closure;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\ConnectionHarness;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\FakeFtpProcess;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use Netresearch\HttpGuard\TransferCredentials;
use Netresearch\HttpGuard\Transport\NativeProbe;
use Netresearch\HttpGuard\Transport\RuntimeCapabilityProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Branches no loopback server can reach on its own: a peer that is not the approved address, and
 * a runtime without a required capability. Each test runs in its own process, because it replaces
 * native functions inside the transport namespace.
 */
final class ConnectionTripwireTest extends TestCase
{
    private ?ConnectionHarness $harness = null;
    private ?FakeFtpProcess $server     = null;

    /** @var resource|null */
    private $listener;

    protected function tearDown(): void
    {
        $this->harness?->restore();
        $this->server?->stop();
        if (is_resource($this->listener)) {
            fclose($this->listener);
        }
    }

    /** @return array{0:string,1:string|null} */
    private static function outcome(Closure $operation): array
    {
        try {
            $operation();
        } catch (PolicyException $error) {
            return ['policy', $error->reasonCode()];
        } catch (OutboundConnectionException $error) {
            return ['connection', $error->category()];
        }

        return ['none', null];
    }

    private function listen(): int
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorText);
        self::assertIsResource($listener);
        $this->listener = $listener;
        $name           = (string) stream_socket_get_name($listener, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /** @param array<string,mixed> $extra */
    private function harness(string $target, array $extra = []): ConnectionHarness
    {
        $this->harness?->restore();

        return $this->harness = new ConnectionHarness(array_replace_recursive(
            [
                'resolver'    => ['staticHosts' => ['service.fixture.test' => ['127.0.0.1']]],
                'connections' => ['fixture' => ConnectionHarness::profile($target)],
            ],
            $extra,
        ));
    }

    #[DataProvider('foreignTransferPeers')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testATransferWhosePeerIsNotAnApprovedAddressIsRefusedAfterwards(string $reported, bool $refused): void
    {
        require_once __DIR__ . '/Fixtures/NativeProbe.php';
        $this->server              = new FakeFtpProcess(['files' => ['/export/report.csv' => 'contents', '/export/old.csv' => 'old']]);
        $harness                   = $this->harness('ftp://service.fixture.test:' . $this->server->port);
        $client                    = $harness->factory->fileTransfer('fixture', new TransferCredentials('transfer', 'fixture pass 9'), 3000, 15000);
        NativeProbe::$transferPeer = $reported;
        $body                      = null;
        $outcome                   = self::outcome(static function () use ($client, &$body): void {
            $body = $client->download('/export/report.csv', 1024);
        });
        self::assertSame($refused ? ['policy', 'transport_unsupported'] : ['none', null], $outcome);
        // The refusal comes after the transfer: it withholds the result and reports the breach.
        $expected = $refused ? null : 'contents';
        self::assertSame($expected, $body);
        self::assertSame($refused ? [['allow', null], ['deny', 'transport_unsupported']] : [['allow', null]], $harness->outcomes());
        self::assertCount(1, array_unique($harness->operations()));

        // In a mode that does not pin there is no approved address to compare with.
        $observing = $this->harness('ftp://127.0.0.1:' . $this->server->port, ['mode' => 'observe']);
        self::assertSame('contents', $observing->factory->fileTransfer('fixture', new TransferCredentials('transfer', 'fixture pass 9'), 3000, 15000)->download('/export/report.csv', 1024));
    }

    /** A deletion opens no data connection, so only the check after the operation needs the peer. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testADeletionWithoutAKnownPeerIsRefusedAfterwards(): void
    {
        require_once __DIR__ . '/Fixtures/NativeProbe.php';
        $this->server              = new FakeFtpProcess(['files' => ['/export/old.csv' => 'old']]);
        $harness                   = $this->harness('ftp://service.fixture.test:' . $this->server->port);
        $client                    = $harness->factory->fileTransfer('fixture', new TransferCredentials('transfer', 'fixture pass 9'), 3000, 15000);
        NativeProbe::$transferPeer = '';
        self::assertSame(['policy', 'transport_unsupported'], self::outcome(static fn () => $client->delete('/export/old.csv')));
        self::assertSame([['allow', null], ['deny', 'transport_unsupported']], $harness->outcomes());
        self::assertCount(1, array_unique($harness->operations()));
    }

    public static function foreignTransferPeers(): iterable
    {
        yield 'another address' => ['10.99.0.1', true];
        yield 'another loopback address' => ['127.0.0.2', true];
        yield 'a peer that is not an address' => ['service.fixture.test', true];
        yield 'no peer at all' => ['', true];
        yield 'the approved address' => ['127.0.0.1', false];
        yield 'the IPv4-mapped form of the approved address' => ['::ffff:127.0.0.1', false];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAFailedTransferWithoutAPeerStaysAConnectionFailure(): void
    {
        require_once __DIR__ . '/Fixtures/NativeProbe.php';
        $port = $this->listen();
        fclose($this->listener);
        $harness                   = $this->harness('ftp://service.fixture.test:' . $port);
        $client                    = $harness->factory->fileTransfer('fixture', new TransferCredentials('transfer', 'fixture pass 9'), 3000, 15000);
        NativeProbe::$transferPeer = '';
        self::assertSame(['connection', 'connect_failed'], self::outcome(static fn () => $client->download('/export/report.csv', 1024)));
        self::assertSame([['allow', null]], $harness->outcomes());
    }

    #[DataProvider('foreignSocketPeers')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASocketWhosePeerIsNotTheDialledAddressIsClosedAndRefused(string $reported, bool $refused): void
    {
        require_once __DIR__ . '/Fixtures/NativeProbe.php';
        $port                    = $this->listen();
        $harness                 = $this->harness('tcp://service.fixture.test:' . $port);
        NativeProbe::$socketPeer = str_replace('PORT', (string) $port, $reported);
        $socket                  = null;
        $outcome                 = self::outcome(static function () use ($harness, &$socket): void {
            $socket = $harness->factory->openSocket('fixture', 2000);
        });
        self::assertSame($refused ? ['policy', 'transport_unsupported'] : ['none', null], $outcome);
        self::assertSame($refused ? [['allow', null], ['deny', 'transport_unsupported']] : [['allow', null]], $harness->outcomes());
        self::assertCount(1, array_unique($harness->operations()));
        $peer = stream_socket_accept($this->listener, 2);
        self::assertIsResource($peer);
        if ($refused) {
            // The connector closed the stream before it refused.
            self::assertNull($socket);
            self::assertSame('', (string) fread($peer, 1));
            self::assertTrue(feof($peer));
        }
    }

    #[DataProvider('foreignSocketPeers')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheKeyExchangeOfAnSshProfileRunsOnlyOnTheDialledAddress(string $reported, bool $refused): void
    {
        require_once __DIR__ . '/Fixtures/NativeProbe.php';
        $port                    = $this->listen();
        $harness                 = $this->harness('ssh://service.fixture.test:' . $port, ['connections' => ['fixture' => ['hostPublicKeys' => [HostKeys::ed25519('a')]]]]);
        NativeProbe::$socketPeer = str_replace('PORT', (string) $port, $reported);
        $exchanges               = 0;
        $outcome                 = self::outcome(static function () use ($harness, &$exchanges): void {
            $harness->factory->openSshSocket('fixture', static function () use (&$exchanges): string {
                ++$exchanges;

                return HostKeys::ed25519('a');
            }, 2000);
        });
        // A stream to a peer that was not approved is closed before the SSH library sees it.
        self::assertSame($refused ? [['policy', 'transport_unsupported'], 0] : [['none', null], 1], [$outcome, $exchanges]);
        self::assertSame($refused ? [['allow', null], ['deny', 'transport_unsupported']] : [['allow', null]], $harness->outcomes());
        self::assertCount(1, array_unique($harness->operations()));
    }

    public static function foreignSocketPeers(): iterable
    {
        yield 'another address' => ['10.99.0.1:PORT', true];
        yield 'another loopback address' => ['127.0.0.2:PORT', true];
        yield 'another port' => ['127.0.0.1:1', true];
        yield 'a name instead of an address' => ['service.fixture.test:PORT', true];
        yield 'no port' => ['127.0.0.1', true];
        yield 'empty' => ['', true];
        yield 'the dialled address' => ['127.0.0.1:PORT', false];
        yield 'the IPv4-mapped form of the dialled address' => ['[::ffff:127.0.0.1]:PORT', false];
    }

    /** @param array<string,mixed> $overrides */
    #[DataProvider('missingCapabilities')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAMissingCapabilityRefusesTheClientInEveryMode(string $mode, string $client, array $overrides, ?string $scheme = null): void
    {
        require_once dirname(__DIR__) . '/Transport/Fixtures/RuntimeCapabilities.php';
        $port = $this->listen();
        $scheme ??= ['socket' => 'tcp', 'sshSocket' => 'ssh', 'transfer' => 'ftp'][$client];
        $harness = $this->harness(
            $scheme . '://127.0.0.1:' . $port,
            ['mode' => $mode, 'connections' => ['fixture' => $client === 'sshSocket' ? ['hostPublicKeys' => [HostKeys::ed25519('a')]] : []]],
        );
        $transfer    = $client === 'transfer' ? $harness->factory->fileTransfer('fixture', new TransferCredentials('transfer', 'fixture pass 9'), 2000, 5000) : null;
        $exchanges   = 0;
        $keyExchange = static function () use (&$exchanges): string {
            ++$exchanges;

            return HostKeys::ed25519('a');
        };
        RuntimeCapabilityProbe::$overrides = $overrides;
        $operations                        = match ($client) {
            'socket'    => [static fn () => $harness->factory->openSocket('fixture', 2000)],
            'sshSocket' => [static fn () => $harness->factory->openSshSocket('fixture', $keyExchange, 2000)],
            default     => [
                static fn () => $transfer?->download('/export/report.csv', 10),
                static fn () => $transfer?->upload('/export/new.csv', 'x'),
                static fn () => $transfer?->listDirectory('/export'),
                static fn () => $transfer?->delete('/export/old.csv'),
            ],
        };
        foreach ($operations as $operation) {
            self::assertSame(['policy', 'transport_unsupported'], self::outcome($operation));
        }
        self::assertSame(0, $exchanges);
        self::assertFalse(@stream_socket_accept($this->listener, 0.05), 'The listener received a connection.');
        self::assertSame($mode === 'disabled' ? [] : array_fill(0, count($operations), ['deny', 'transport_unsupported']), $harness->outcomes());
    }

    public static function missingCapabilities(): iterable
    {
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            yield $mode . ': file transfer without the curl extension' => [$mode, 'transfer', ['extension:curl' => false]];
            yield $mode . ': file transfer on a libcurl below the file-transfer floor' => [$mode, 'transfer', ['curl_version' => ['version_number' => 0x073BFF, 'protocols' => ['ftp', 'ftps'], 'features' => CURL_VERSION_SSL]]];
            yield $mode . ': file transfer on a libcurl without FTP' => [$mode, 'transfer', ['curl_version' => ['version_number' => 0x080500, 'protocols' => ['http', 'https'], 'features' => CURL_VERSION_SSL]]];
            yield $mode . ': file transfer without the passive-address option' => [$mode, 'transfer', ['defined:CURLOPT_FTP_SKIP_PASV_IP' => false]];
            yield $mode . ': socket without stream_socket_client' => [$mode, 'socket', ['function:stream_socket_client' => false]];
            yield $mode . ': SSH socket without stream_socket_client' => [$mode, 'sshSocket', ['function:stream_socket_client' => false]];
            // The scheme and the kind of target reach the capability check through the client.
            yield $mode . ': explicit FTPS below its libcurl floor' => [$mode, 'transfer', ['curl_version' => ['version_number' => 0x074E00, 'protocols' => ['ftp', 'ftps'], 'features' => CURL_VERSION_SSL, 'ssl_version' => 'OpenSSL/3.0.13']], 'ftpes'];
            yield $mode . ': FTPS on a libcurl without TLS' => [$mode, 'transfer', ['curl_version' => ['version_number' => 0x080500, 'protocols' => ['ftp', 'ftps'], 'features' => 0, 'ssl_version' => '']], 'ftps'];
            yield $mode . ': FTPS to an IP literal on libcurl 8.5.0 with mbedTLS' => [$mode, 'transfer', ['curl_version' => ['version_number' => 0x080500, 'protocols' => ['ftp', 'ftps'], 'features' => CURL_VERSION_SSL, 'ssl_version' => 'mbedTLS/3.5.1']], 'ftps'];
            yield $mode . ': tls socket without OpenSSL' => [$mode, 'socket', ['extension:openssl' => false], 'tls'];
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnIpv6PinIsRefusedOnALibcurlWithoutIpv6(): void
    {
        require_once dirname(__DIR__) . '/Transport/Fixtures/RuntimeCapabilities.php';
        $port    = $this->listen();
        $harness = $this->harness('ftp://service.fixture.test:' . $port, [
            'resolver'    => ['staticHosts' => ['service.fixture.test' => ['127.0.0.1', '::1']]],
            'connections' => ['fixture' => ['allowedCidrs' => ['127.0.0.1/32', '::1/128']]],
        ]);
        $transfer                          = $harness->factory->fileTransfer('fixture', new TransferCredentials('transfer', 'fixture pass 9'), 300, 1000);
        RuntimeCapabilityProbe::$overrides = ['curl_version' => ['version_number' => 0x073C00, 'protocols' => ['ftp'], 'features' => CURL_VERSION_SSL]];
        // The approval comes first; the pin that names the IPv6 address is refused before a handle exists.
        self::assertSame(['policy', 'transport_unsupported'], self::outcome(static fn () => $transfer->download('/export/report.csv', 10)));
        self::assertFalse(@stream_socket_accept($this->listener, 0.05), 'The listener received a connection.');
        self::assertSame([['allow', null], ['deny', 'transport_unsupported']], $harness->outcomes());
        self::assertCount(1, array_unique($harness->operations()));
        // The same profile with the IPv6 feature reaches the network, where the listener never greets.
        RuntimeCapabilityProbe::$overrides = ['curl_version' => ['version_number' => 0x073C00, 'protocols' => ['ftp'], 'features' => CURL_VERSION_SSL | CURL_VERSION_IPV6]];
        self::assertSame(['connection', 'timeout'], self::outcome(static fn () => $transfer->download('/export/report.csv', 10)));
        self::assertIsResource(stream_socket_accept($this->listener, 0.05));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testATlsSocketOffersTlsOnePointTwoAndOnePointThreeOnly(): void
    {
        require_once __DIR__ . '/Fixtures/NativeProbe.php';
        $certificate  = ConnectionHarness::certificate('service.fixture.test');
        $this->server = new FakeFtpProcess(['tls' => 'implicit', 'certificate' => $certificate['server']]);
        try {
            $harness = $this->harness('tls://service.fixture.test:' . $this->server->port, ['connections' => ['fixture' => ['caFile' => $certificate['authority']]]]);
            $socket  = $harness->factory->openSocket('fixture', 3000);
            self::assertSame("220 loopback fixture\r\n", fgets($socket->stream()));
            $socket->close();
        } finally {
            ConnectionHarness::removeCertificate($certificate['directory']);
        }
        // Whatever the OpenSSL configuration of the system allows, the client does not offer less.
        self::assertSame([STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT], NativeProbe::$cryptoMethods);
    }
}
