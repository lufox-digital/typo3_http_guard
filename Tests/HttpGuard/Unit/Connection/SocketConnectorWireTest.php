<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection;

use Closure;
use DateTimeImmutable;
use LogicException;
use Netresearch\HttpGuard\GuardedSocket;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\ConnectionHarness;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\FakeFtpProcess;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Wire-level behaviour of the guarded socket connector against loopback listeners. */
final class SocketConnectorWireTest extends TestCase
{
    private ?ConnectionHarness $harness = null;
    private ?FakeFtpProcess $server     = null;

    /** @var list<resource> */
    private array $listeners = [];

    /** @var list<string> */
    private array $certificates = [];

    protected function tearDown(): void
    {
        $this->harness?->restore();
        $this->harness = null;
        $this->server?->stop();
        $this->server = null;
        foreach ($this->listeners as $listener) {
            if (is_resource($listener)) {
                fclose($listener);
            }
        }
        $this->listeners = [];
        foreach ($this->certificates as $directory) {
            ConnectionHarness::removeCertificate($directory);
        }
        $this->certificates = [];
    }

    /** @return array{0:resource,1:int} Listener and its port. The test accepts connections itself. */
    private function listener(string $address = '127.0.0.1'): array
    {
        $listener = @stream_socket_server('tcp://' . $address . ':0', $errorNumber, $errorText);
        if (!is_resource($listener)) {
            self::markTestSkipped($address . ' cannot be bound on this host.');
        }
        $this->listeners[] = $listener;
        $name              = (string) stream_socket_get_name($listener, false);

        return [$listener, (int) substr($name, (int) strrpos($name, ':') + 1)];
    }

    /**
     * @param array<string,array<string,mixed>> $connections
     * @param array<string,mixed>               $extra
     * @param array<string,list<string>>|null   $hosts
     */
    private function harness(array $connections, array $extra = [], ?array $hosts = null): ConnectionHarness
    {
        $this->harness?->restore();

        return $this->harness = new ConnectionHarness(array_replace_recursive(
            [
                'resolver'    => ['staticHosts' => $hosts ?? ['service.fixture.test' => ['127.0.0.1']]],
                'connections' => array_map(static fn (array $profile): array => ConnectionHarness::profile((string) $profile['target'], $profile), $connections),
            ],
            $extra,
        ));
    }

    /** @return array{0:string,1:string|null} Kind and detail of the failure, or ['none', null] */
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

    /** @param resource $listener */
    private static function assertNoConnection($listener): void
    {
        self::assertFalse(@stream_socket_accept($listener, 0.05), 'The listener received a connection.');
    }

    public function testAStreamIsConnectedToTheApprovedAddressAndCarriesTheCallersProtocol(): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(['queue' => ['target' => 'tcp://service.fixture.test:' . $port]]);
        $socket            = $harness->factory->openSocket('queue', 2000);
        self::assertSame(
            ['queue', 'tcp', 'service.fixture.test', $port, '127.0.0.1', true, false],
            [$socket->connectionId, $socket->scheme, $socket->host, $socket->port, $socket->peerAddress, $socket->pinned, $socket->encrypted],
        );
        self::assertSame([], $socket->pinnedHostKeyFingerprints());
        $peer = stream_socket_accept($listener, 2);
        self::assertIsResource($peer);
        fwrite($socket->stream(), "PING\n");
        self::assertSame("PING\n", fgets($peer));
        fwrite($peer, "PONG\n");
        self::assertSame("PONG\n", fgets($socket->stream()));
        self::assertSame([['allow', null]], $harness->outcomes());
        self::assertSame(
            ['enforce', 'queue', 'tcp', $port, 'static', 'loopback', 'service.fixture.test'],
            array_map(static fn (string $key): mixed => $harness->rows[0][$key], ['mode', 'profileId', 'scheme', 'port', 'resolverSource', 'addressClass', 'host']),
        );
        self::assertSame(
            ['connectionId' => 'queue', 'scheme' => 'tcp', 'port' => $port, 'pinned' => true, 'encrypted' => false, 'open' => true],
            $socket->__debugInfo(),
        );

        $socket->close();
        $socket->close();
        self::assertSame('', (string) fread($peer, 1));
        self::assertTrue(feof($peer));
        self::assertFalse($socket->__debugInfo()['open']);
        try {
            $socket->stream();
            self::fail('A closed socket handed out its stream');
        } catch (LogicException $error) {
            self::assertSame('The guarded socket is closed.', $error->getMessage());
        }
        fclose($peer);
    }

    public function testTheSocketObjectOwnsTheStream(): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(['queue' => ['target' => 'tcp://127.0.0.1:' . $port]]);
        $socket            = $harness->factory->openSocket('queue', 2000);
        $stream            = $socket->stream();
        $peer              = stream_socket_accept($listener, 2);
        self::assertIsResource($peer);
        self::assertSame('literal', $harness->rows[0]['resolverSource']);
        unset($socket);
        // The stream is closed with the object that guards it, not with the last copy of the handle.
        self::assertFalse(is_resource($stream));
        self::assertSame('', (string) fread($peer, 1));
        self::assertTrue(feof($peer));
        fclose($peer);
    }

    public function testTheNextApprovedAddressIsDialledWhenOneRefuses(): void
    {
        [$listener, $port] = $this->listener('127.0.0.2');
        $harness           = $this->harness(
            ['queue' => ['target' => 'tcp://service.fixture.test:' . $port, 'allowedCidrs' => ['127.0.0.1/32', '127.0.0.2/32']]],
            [],
            ['service.fixture.test' => ['127.0.0.1', '127.0.0.2']],
        );
        $socket = $harness->factory->openSocket('queue', 2000);
        self::assertSame(['127.0.0.2', true], [$socket->peerAddress, $socket->pinned]);
        self::assertIsResource(stream_socket_accept($listener, 2));
        self::assertSame([['allow', null]], $harness->outcomes());
    }

    #[DataProvider('shellSchemes')]
    public function testAnSshProfileComparesThePresentedHostKeyWithThePinnedKeys(string $scheme): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness([
            'shell' => ['target' => $scheme . '://service.fixture.test:' . $port, 'hostPublicKeys' => [HostKeys::ed25519('a'), HostKeys::rsa(3072, 'r')]],
        ]);
        $socket = $harness->factory->openSocket('shell', 2000);
        $peer   = stream_socket_accept($listener, 2);
        self::assertIsResource($peer);
        fwrite($peer, "SSH-2.0-fixture\r\n");
        self::assertSame("SSH-2.0-fixture\r\n", fgets($socket->stream()));
        self::assertSame([$scheme, true, false], [$socket->scheme, $socket->pinned, $socket->encrypted]);

        $fingerprint = static fn (string $key): string => 'SHA256:' . rtrim(base64_encode(hash('sha256', (string) base64_decode(explode(' ', $key)[1], true), true)), '=');
        $expected    = [$fingerprint(HostKeys::ed25519('a')), $fingerprint(HostKeys::rsa(3072, 'r'))];
        $actual      = $socket->pinnedHostKeyFingerprints();
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);

        self::assertTrue($socket->matchesHostKey(HostKeys::ed25519('a')));
        self::assertTrue($socket->matchesHostKey(HostKeys::rsa(3072, 'r')));
        // An SSH library names the signature algorithm in front of an RSA key.
        self::assertTrue($socket->matchesHostKey(HostKeys::rsa(3072, 'r', 'rsa-sha2-512')));
        self::assertTrue($socket->matchesHostKey(HostKeys::rsa(3072, 'r', 'rsa-sha2-256') . ' comment'));
        self::assertTrue($socket->matchesHostKey(explode(' ', HostKeys::ed25519('a'))[1]));
        foreach ([HostKeys::ed25519('b'), HostKeys::rsa(3072, 's'), HostKeys::ecdsa(), '', 'ssh-ed25519', 'ssh-ed25519 AAAA', $fingerprint(HostKeys::ed25519('a'))] as $other) {
            self::assertFalse($socket->matchesHostKey($other), $other);
        }

        $socket->assertHostKey(HostKeys::rsa(3072, 'r', 'rsa-sha2-512'));
        self::assertIsResource($socket->stream());
        try {
            $socket->assertHostKey(HostKeys::ed25519('b'));
            self::fail('An unpinned host key was accepted');
        } catch (OutboundConnectionException $error) {
            self::assertSame('host_key_rejected', $error->category());
            self::assertSame('Outbound connection failed: host_key_rejected', $error->getMessage());
        }
        // The rejection closes the stream: nothing can be sent to the unverified server afterwards.
        self::assertFalse($socket->__debugInfo()['open']);
        self::assertSame('', (string) fread($peer, 1));
        self::assertTrue(feof($peer));
        self::assertSame([['allow', null]], $harness->outcomes());
        fclose($peer);
    }

    public static function shellSchemes(): iterable
    {
        yield 'ssh' => ['ssh'];
        yield 'sftp' => ['sftp'];
    }

    public function testATlsProfileIsHandshakenAndVerifiedAgainstTheConfiguredName(): void
    {
        $certificate          = ConnectionHarness::certificate('service.fixture.test');
        $this->certificates[] = $certificate['directory'];
        $this->server         = new FakeFtpProcess(['tls' => 'implicit', 'certificate' => $certificate['server']]);
        $harness              = $this->harness(['secure' => ['target' => 'tls://service.fixture.test:' . $this->server->port, 'caFile' => $certificate['authority']]]);
        $socket               = $harness->factory->openSocket('secure', 3000);
        self::assertSame(['tls', true, true, '127.0.0.1'], [$socket->scheme, $socket->pinned, $socket->encrypted, $socket->peerAddress]);
        self::assertSame("220 loopback fixture\r\n", fgets($socket->stream()));
        fwrite($socket->stream(), "QUIT\r\n");
        self::assertSame("221 bye\r\n", fgets($socket->stream()));
        $socket->close();
        $commands = array_values(array_filter($this->server->events(), static fn (array $event): bool => $event['event'] === 'command'));
        self::assertSame([['event' => 'command', 'line' => 'QUIT', 'encrypted' => true]], $commands);
        self::assertSame([['allow', null]], $harness->outcomes());
        self::assertSame('tls', $harness->rows[0]['scheme']);
    }

    /** @param array<string,mixed> $serverOptions */
    #[DataProvider('untrustedTls')]
    public function testATlsProfileFailsClosed(array $serverOptions, string $certificateName, bool $trustAuthority): void
    {
        $certificate          = ConnectionHarness::certificate($certificateName);
        $this->certificates[] = $certificate['directory'];
        $this->server         = new FakeFtpProcess($serverOptions + ['certificate' => $certificate['server']]);
        $harness              = $this->harness(['secure' => ['target' => 'tls://service.fixture.test:' . $this->server->port] + ($trustAuthority ? ['caFile' => $certificate['authority']] : [])]);
        self::assertSame(['connection', 'tls_failed'], self::outcome(static fn () => $harness->factory->openSocket('secure', 3000)));
        self::assertSame([['allow', null]], $harness->outcomes());
        if ($serverOptions['tls'] !== 'none') {
            // No application byte was exchanged. A cleartext listener records handshake bytes instead.
            self::assertNotContains('command', $this->server->names());
        }
    }

    public static function untrustedTls(): iterable
    {
        yield 'authority not trusted' => [['tls' => 'implicit'], 'service.fixture.test', false];
        yield 'certificate of another name' => [['tls' => 'implicit'], 'other.fixture.test', true];
        yield 'certificate of a parent name' => [['tls' => 'implicit'], 'fixture.test', true];
        yield 'server without TLS' => [['tls' => 'none'], 'service.fixture.test', true];
    }

    public function testASilentTlsServerEndsInATimeout(): void
    {
        // The listener completes the TCP handshake and never answers the TLS handshake.
        [, $port] = $this->listener();
        $harness  = $this->harness(['secure' => ['target' => 'tls://service.fixture.test:' . $port]]);
        $started  = hrtime(true);
        self::assertSame(['connection', 'timeout'], self::outcome(static fn () => $harness->factory->openSocket('secure', 300)));
        self::assertLessThan(3.0, (hrtime(true) - $started) / 1e9);
    }

    public function testAClosedPortIsAConnectFailure(): void
    {
        [$listener, $port] = $this->listener();
        fclose($listener);
        $harness = $this->harness(['queue' => ['target' => 'tcp://service.fixture.test:' . $port]]);
        self::assertSame(['connection', 'connect_failed'], self::outcome(static fn () => $harness->factory->openSocket('queue', 2000)));
        self::assertSame([['allow', null]], $harness->outcomes());
    }

    /**
     * @param array<string,mixed>             $profile
     * @param array<string,mixed>             $extra
     * @param array<string,list<string>>|null $hosts
     */
    #[DataProvider('denials')]
    public function testARefusedDestinationIsNeverDialled(array $profile, array $extra, ?array $hosts, string $reason): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(['queue' => ['target' => 'tcp://service.fixture.test:' . $port] + $profile], $extra, $hosts);
        self::assertSame(['policy', $reason], self::outcome(static fn () => $harness->factory->openSocket('queue', 2000)));
        self::assertNoConnection($listener);
        self::assertSame([['deny', $reason]], $harness->outcomes());
        self::assertSame(['queue', 'tcp'], [$harness->rows[0]['profileId'], $harness->rows[0]['scheme']]);
    }

    public static function denials(): iterable
    {
        yield 'loopback without the switch' => [['allowedCidrs' => ['10.23.5.0/24'], 'allowLoopback' => false], [], null, 'address_forbidden'];
        yield 'address outside the bound network' => [['allowedCidrs' => ['127.0.0.2/32']], [], null, 'endpoint_mismatch'];
        yield 'operator deny' => [[], ['deniedCidrs' => ['127.0.0.1/32']], null, 'address_forbidden'];
        yield 'one of two addresses outside' => [[], [], ['service.fixture.test' => ['127.0.0.1', '10.23.5.12']], 'endpoint_mismatch'];
        yield 'name the resolver does not know' => [[], [], ['other.fixture.test' => ['127.0.0.1']], 'resolution_unverified'];
        yield 'expired profile' => [['expiresAt' => '2026-10-09T12:00:00Z'], [], null, 'grant_invalid'];
    }

    public function testAProcessProxyAndAnInvalidTimeoutStopTheConnectionBeforeTheNetwork(): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(['queue' => ['target' => 'tcp://service.fixture.test:' . $port]]);
        putenv('ALL_PROXY=socks5://127.0.0.1:1');
        self::assertSame(['policy', 'proxy_unsupported'], self::outcome(static fn () => $harness->factory->openSocket('queue', 2000)));
        putenv('ALL_PROXY');
        foreach ([0, -1, 600001] as $timeout) {
            self::assertSame(['policy', 'option_forbidden'], self::outcome(static fn () => $harness->factory->openSocket('queue', $timeout)));
        }
        self::assertNoConnection($listener);
        self::assertSame([['deny', 'proxy_unsupported'], ['deny', 'option_forbidden'], ['deny', 'option_forbidden'], ['deny', 'option_forbidden']], $harness->outcomes());

        // The refusals leave the factory usable.
        self::assertInstanceOf(GuardedSocket::class, $harness->factory->openSocket('queue', 2000));
    }

    #[DataProvider('modes')]
    public function testOnlyASocketProfileYieldsASocketInEveryMode(string $mode): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(
            [
                'files'  => ['target' => 'ftp://127.0.0.1:' . $port],
                'secure' => ['target' => 'ftps://127.0.0.1:' . $port],
                'tunnel' => ['target' => 'ftpes://127.0.0.1:' . $port],
            ],
            [
                'mode'      => $mode,
                'endpoints' => ['erp-api' => ['origin' => 'https://api.fixture.test', 'allowedCidrs' => ['10.23.5.0/24'], 'methods' => ['GET'], 'purpose' => 'ERP API', 'owner' => 'Integration team']],
            ],
        );
        foreach (['unknown', 'erp-api', 'FILES', ''] as $identifier) {
            self::assertSame(['policy', 'grant_invalid'], self::outcome(static fn () => $harness->factory->openSocket($identifier)), $identifier);
        }
        foreach (['files', 'secure', 'tunnel'] as $identifier) {
            self::assertSame(['policy', 'endpoint_mismatch'], self::outcome(static fn () => $harness->factory->openSocket($identifier)), $identifier);
        }
        self::assertNoConnection($listener);
        self::assertSame($mode === 'disabled' ? [] : array_fill(0, 3, ['deny', 'endpoint_mismatch']), $harness->outcomes());
    }

    public static function modes(): iterable
    {
        yield 'enforce' => ['enforce'];
        yield 'observe' => ['observe'];
        yield 'disabled' => ['disabled'];
    }

    public function testEnforcingModeDialsThePinnedAddressAndObservingModeTheConfiguredName(): void
    {
        // The static host table sends "localhost" to 127.0.0.2, where nothing listens. The
        // operating system sends it to the loopback address the listener is bound to.
        [$listener, $port] = $this->listener();
        $connections       = ['queue' => ['target' => 'tcp://localhost:' . $port, 'allowedCidrs' => ['127.0.0.2/32']]];
        $enforcing         = $this->harness($connections, ['mode' => 'enforce'], ['localhost' => ['127.0.0.2']]);
        self::assertSame(['connection', 'connect_failed'], self::outcome(static fn () => $enforcing->factory->openSocket('queue', 2000)));
        self::assertNoConnection($listener);
        self::assertSame([['allow', null]], $enforcing->outcomes());

        $observing = $this->harness($connections, ['mode' => 'observe'], ['localhost' => ['127.0.0.2']]);
        $socket    = $observing->factory->openSocket('queue', 2000);
        self::assertFalse($socket->pinned);
        self::assertIsResource(stream_socket_accept($listener, 2));
        self::assertSame([['allow', null]], $observing->outcomes());
    }

    public function testObservingModeReportsAndConnectsAndDisabledModeReportsNothing(): void
    {
        [$listener, $port] = $this->listener();
        // The literal target is outside its own network: enforcing mode refuses it.
        $connections = ['queue' => ['target' => 'tcp://127.0.0.1:' . $port, 'allowedCidrs' => ['127.0.0.2/32'], 'expiresAt' => '2026-10-09T12:00:10Z']];

        $enforcing = $this->harness($connections);
        self::assertSame(['policy', 'endpoint_mismatch'], self::outcome(static fn () => $enforcing->factory->openSocket('queue', 2000)));
        self::assertNoConnection($listener);

        $observing = $this->harness($connections, ['mode' => 'observe']);
        putenv('all_proxy=socks5://127.0.0.1:1');
        $socket = $observing->factory->openSocket('queue', 2000);
        putenv('all_proxy');
        self::assertSame([false, '127.0.0.1'], [$socket->pinned, $socket->peerAddress]);
        self::assertIsResource(stream_socket_accept($listener, 2));
        self::assertSame([['would_deny', 'endpoint_mismatch'], ['unverifiable', 'proxy_unsupported']], $observing->outcomes());
        $observing->rows = [];
        $observing->now  = new DateTimeImmutable('2026-10-09T12:00:10Z');
        self::assertInstanceOf(GuardedSocket::class, $observing->factory->openSocket('queue', 2000));
        self::assertSame([['would_deny', 'grant_invalid']], $observing->outcomes());
        self::assertIsResource(stream_socket_accept($listener, 2));

        $disabled      = $this->harness($connections, ['mode' => 'disabled']);
        $disabled->now = new DateTimeImmutable('2026-10-10T00:00:00Z');
        putenv('all_proxy=socks5://127.0.0.1:1');
        $socket = $disabled->factory->openSocket('queue', 2000);
        putenv('all_proxy');
        self::assertFalse($socket->pinned);
        self::assertIsResource(stream_socket_accept($listener, 2));
        self::assertSame([], $disabled->rows);
    }
}
