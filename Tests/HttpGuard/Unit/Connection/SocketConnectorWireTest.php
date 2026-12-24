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
use Netresearch\HttpGuard\ConnectionClientFactoryInterface;
use Netresearch\HttpGuard\GuardedSocket;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\ConnectionHarness;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\FakeFtpProcess;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\TraceProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;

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
        return $this->listenerAt($address, 0);
    }

    /** @return array{0:resource,1:int} Listener on the given port, 0 for any, and its port */
    private function listenerAt(string $address, int $port): array
    {
        $listener = @stream_socket_server('tcp://' . $address . ':' . $port, $errorNumber, $errorText);
        if (!is_resource($listener)) {
            self::markTestSkipped($address . ':' . $port . ' cannot be bound on this host.');
        }
        $this->listeners[] = $listener;
        $name              = (string) stream_socket_get_name($listener, false);

        return [$listener, (int) substr($name, (int) strrpos($name, ':') + 1)];
    }

    /**
     * A listener whose accept queue is full. Linux drops every further connection attempt without an
     * answer, as a filtered port or a host that is down behind a router does.
     *
     * @return int Its port
     */
    private function blackHole(string $address, int $port = 0): int
    {
        $listener = @stream_socket_server('tcp://' . $address . ':' . $port, $errorNumber, $errorText, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 0]]));
        if (!is_resource($listener)) {
            self::markTestSkipped($address . ':' . $port . ' cannot be bound on this host.');
        }
        $this->listeners[] = $listener;
        $name              = (string) stream_socket_get_name($listener, false);
        $port              = (int) substr($name, (int) strrpos($name, ':') + 1);
        $queued            = @stream_socket_client('tcp://' . $address . ':' . $port, $errorNumber, $errorText, 1);
        self::assertIsResource($queued);
        $this->listeners[] = $queued;
        $probe             = @stream_socket_client('tcp://' . $address . ':' . $port, $errorNumber, $errorText, 0.2);
        if (is_resource($probe)) {
            fclose($probe);
            self::markTestSkipped('This host answers connection attempts to a full accept queue.');
        }

        return $port;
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
        self::assertNull($socket->hostKeyFingerprint);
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

    public function testAnAddressThatDoesNotAnswerLeavesTimeForTheNextApprovedAddress(): void
    {
        $port       = $this->blackHole('127.0.0.1');
        [$listener] = $this->listenerAt('127.0.0.2', $port);
        $harness    = $this->harness(
            ['queue' => ['target' => 'tcp://service.fixture.test:' . $port, 'allowedCidrs' => ['127.0.0.1/32', '127.0.0.2/32']]],
            [],
            ['service.fixture.test' => ['127.0.0.1', '127.0.0.2']],
        );
        $started = hrtime(true);
        $socket  = $harness->factory->openSocket('queue', 2000);
        // The first of two addresses had half of the budget, the second one connected at once.
        self::assertLessThan(1.8, (hrtime(true) - $started) / 1e9);
        self::assertSame(['127.0.0.2', true], [$socket->peerAddress, $socket->pinned]);
        self::assertIsResource(stream_socket_accept($listener, 2));
        self::assertSame([['allow', null]], $harness->outcomes());
    }

    public function testTheLastApprovedAddressHasTheRestOfTheBudget(): void
    {
        // The first address refuses at once; the second one gets all of the time that is left.
        $port     = $this->blackHole('127.0.0.2');
        [$closed] = $this->listenerAt('127.0.0.1', $port);
        fclose($closed);
        $harness = $this->harness(
            ['queue' => ['target' => 'tcp://service.fixture.test:' . $port, 'allowedCidrs' => ['127.0.0.1/32', '127.0.0.2/32']]],
            [],
            ['service.fixture.test' => ['127.0.0.1', '127.0.0.2']],
        );
        $started = hrtime(true);
        self::assertSame(['connection', 'timeout'], self::outcome(static fn () => $harness->factory->openSocket('queue', 900)));
        self::assertGreaterThan(0.85, (hrtime(true) - $started) / 1e9);
        self::assertSame([['allow', null]], $harness->outcomes());
    }

    public function testAProfileThatExpiresAfterThePlanIsRefusedBeforeTheDial(): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(['queue' => ['target' => 'tcp://service.fixture.test:' . $port, 'expiresAt' => '2026-10-09T12:00:10Z']]);
        // The profile expires between the approval of the plan and the network call.
        $harness->onRow = static function (array $row) use ($harness): void {
            if ($row['decision'] === 'allow') {
                $harness->now = new DateTimeImmutable('2026-10-09T12:00:10Z');
            }
        };
        self::assertSame(['policy', 'grant_invalid'], self::outcome(static fn () => $harness->factory->openSocket('queue', 2000)));
        self::assertNoConnection($listener);
        self::assertSame([['allow', null], ['deny', 'grant_invalid']], $harness->outcomes());
        self::assertSame([0, 0], $harness->operations());
    }

    /**
     * Plays the SSH library: accepts the connection on the server side, exchanges a banner and
     * returns the given value as the key the server presented.
     *
     * @param resource      $listener
     * @param resource|null $peer     Receives the server side of the connection
     * @param resource|null $seen     Receives the stream the key exchange was given
     */
    private static function keyExchange($listener, mixed $presented, &$peer = null, &$seen = null): Closure
    {
        return static function ($stream) use ($listener, $presented, &$peer, &$seen): mixed {
            $seen = $stream;
            $peer = stream_socket_accept($listener, 2);
            self::assertIsResource($peer);
            fwrite($peer, "SSH-2.0-fixture\r\n");
            self::assertSame("SSH-2.0-fixture\r\n", fgets($stream));

            return $presented;
        };
    }

    private static function fingerprint(string $key): string
    {
        $parts = explode(' ', $key);

        return 'SHA256:' . rtrim(base64_encode(hash('sha256', (string) base64_decode($parts[1] ?? $parts[0], true), true)), '=');
    }

    #[DataProvider('pinnedKeys')]
    public function testAnSshSocketIsHandedOutAfterTheServerKeyMatchedAPinnedKey(string $scheme, string $presented, string $pinned): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness([
            'shell' => ['target' => $scheme . '://service.fixture.test:' . $port, 'hostPublicKeys' => [HostKeys::ed25519('a'), HostKeys::rsa(3072, 'r')]],
        ]);
        $socket = $harness->factory->openSshSocket('shell', self::keyExchange($listener, $presented, $peer, $seen), 2000);
        self::assertSame(
            ['shell', $scheme, 'service.fixture.test', $port, '127.0.0.1', true, false, self::fingerprint($pinned)],
            [$socket->connectionId, $socket->scheme, $socket->host, $socket->port, $socket->peerAddress, $socket->pinned, $socket->encrypted, $socket->hostKeyFingerprint],
        );
        // The stream of the key exchange is the stream of the socket, and it is still open.
        self::assertSame($seen, $socket->stream());
        self::assertIsResource($peer);
        fwrite($socket->stream(), "next packet\n");
        self::assertSame("next packet\n", fgets($peer));
        self::assertSame([['allow', null]], $harness->outcomes());
        self::assertSame(
            ['connectionId' => 'shell', 'scheme' => $scheme, 'port' => $port, 'pinned' => true, 'encrypted' => false, 'open' => true],
            $socket->__debugInfo(),
        );
        fclose($peer);
    }

    public static function pinnedKeys(): iterable
    {
        foreach (['ssh', 'sftp'] as $scheme) {
            yield $scheme . ', first pinned key' => [$scheme, HostKeys::ed25519('a'), HostKeys::ed25519('a')];
            yield $scheme . ', second pinned key' => [$scheme, HostKeys::rsa(3072, 'r'), HostKeys::rsa(3072, 'r')];
            // An SSH library names the signature algorithm in front of an RSA key.
            yield $scheme . ', signature algorithm as label' => [$scheme, HostKeys::rsa(3072, 'r', 'rsa-sha2-512'), HostKeys::rsa(3072, 'r')];
            yield $scheme . ', label and comment' => [$scheme, HostKeys::rsa(3072, 'r', 'rsa-sha2-256') . ' comment', HostKeys::rsa(3072, 'r')];
            yield $scheme . ', bare blob' => [$scheme, explode(' ', HostKeys::ed25519('a'))[1], HostKeys::ed25519('a')];
        }
    }

    #[DataProvider('unpinnedKeys')]
    public function testAnSshServerWithAKeyThatIsNotPinnedIsClosedAndReported(string $mode, mixed $presented): void
    {
        // The modes that do not pin dial the configured name, so it is one the operating system knows.
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(
            ['shell' => ['target' => 'sftp://localhost:' . $port, 'hostPublicKeys' => [HostKeys::ed25519('a'), HostKeys::rsa(3072, 'r')]]],
            ['mode' => $mode],
            ['localhost' => ['127.0.0.1']],
        );
        try {
            $socket = $harness->factory->openSshSocket('shell', self::keyExchange($listener, $presented, $peer, $seen), 2000);
            self::fail('A server without a pinned key was accepted: ' . $socket->scheme);
        } catch (OutboundConnectionException $error) {
            self::assertSame('host_key_rejected', $error->category());
            self::assertSame('Outbound connection failed: host_key_rejected', $error->getMessage());
        }
        // The stream is closed before the caller regains control: nothing more reaches that server.
        self::assertFalse(is_resource($seen));
        self::assertIsResource($peer);
        self::assertSame('', (string) fread($peer, 1));
        self::assertTrue(feof($peer));
        fclose($peer);
        // The pinned keys are part of the profile: their refusal is a decision of the guard.
        self::assertSame($mode === 'disabled' ? [] : [['allow', null], ['deny', 'endpoint_mismatch']], $harness->outcomes());
        if ($mode !== 'disabled') {
            self::assertSame(['shell', 'sftp', $port], [$harness->rows[1]['profileId'], $harness->rows[1]['scheme'], $harness->rows[1]['port']]);
        }
    }

    public static function unpinnedKeys(): iterable
    {
        $values = [
            'another ed25519 key'           => HostKeys::ed25519('b'),
            'another rsa key'               => HostKeys::rsa(3072, 's'),
            'a key type that is not pinned' => HostKeys::ecdsa(),
            'empty string'                  => '',
            'label without a key'           => 'ssh-ed25519',
            'truncated key'                 => 'ssh-ed25519 AAAA',
            'fingerprint in place of a key' => self::fingerprint(HostKeys::ed25519('a')),
            'pinned key with a line break'  => HostKeys::ed25519('a') . "\n",
            'false'                         => false,
            'null'                          => null,
            'true'                          => true,
            'number'                        => 0,
            'list of keys'                  => [HostKeys::ed25519('a')],
        ];
        foreach ($values as $name => $value) {
            yield 'enforce, ' . $name => ['enforce', $value];
        }
        yield 'observe, another ed25519 key' => ['observe', HostKeys::ed25519('b')];
        yield 'observe, false' => ['observe', false];
        yield 'disabled, another ed25519 key' => ['disabled', HostKeys::ed25519('b')];
        yield 'disabled, false' => ['disabled', false];
    }

    public function testAKeyExchangeThatFailsClosesTheStreamAndKeepsItsError(): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(['shell' => ['target' => 'ssh://service.fixture.test:' . $port, 'hostPublicKeys' => [HostKeys::ed25519('a')]]]);
        $failure           = new RuntimeException('The library could not finish the key exchange');
        $seen              = null;
        try {
            $harness->factory->openSshSocket('shell', static function ($stream) use (&$seen, $failure): string {
                $seen = $stream;
                throw $failure;
            }, 2000);
            self::fail('A failed key exchange produced a socket');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertFalse(is_resource($seen));
        $peer = stream_socket_accept($listener, 2);
        self::assertIsResource($peer);
        self::assertSame('', (string) fread($peer, 1));
        self::assertTrue(feof($peer));
        fclose($peer);
        // The destination was permitted; the failure of the library is no decision of the guard.
        self::assertSame([['allow', null]], $harness->outcomes());
    }

    #[DataProvider('referenceExchanges')]
    public function testAKeyExchangeThatTakesTheStreamByReferenceCannotSwapTheHandle(string $presented, bool $throws, ?string $category): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(['shell' => ['target' => 'ssh://service.fixture.test:' . $port, 'hostPublicKeys' => [HostKeys::ed25519('a')]]]);
        $kept              = null;
        $failure           = new RuntimeException('The library could not finish the key exchange');
        // A library that takes the stream by reference, keeps it and clears the caller's variable.
        $keyExchange = static function (&$stream) use (&$kept, $presented, $throws, $failure): string {
            $kept   = $stream;
            $stream = null;
            if ($throws) {
                throw $failure;
            }

            return $presented;
        };
        $socket = null;
        try {
            $socket  = $harness->factory->openSshSocket('shell', $keyExchange, 2000);
            $outcome = ['none', null];
        } catch (OutboundConnectionException $error) {
            $outcome = ['connection', $error->category()];
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
            $outcome = ['library', null];
        }
        self::assertSame($category === null ? ($throws ? ['library', null] : ['none', null]) : ['connection', $category], $outcome);
        $peer = stream_socket_accept($listener, 2);
        self::assertIsResource($peer);
        if ($socket instanceof GuardedSocket) {
            // The socket guards the stream the connector dialled, the one the library holds as well.
            self::assertSame($kept, $socket->stream());
            fwrite($peer, "SSH-2.0-fixture\r\n");
            self::assertSame("SSH-2.0-fixture\r\n", fgets($socket->stream()));
        } else {
            // The connection the library kept is closed as well: nothing more reaches that server.
            self::assertFalse(is_resource($kept));
            self::assertSame('', (string) fread($peer, 1));
            self::assertTrue(feof($peer));
        }
        fclose($peer);
    }

    public static function referenceExchanges(): iterable
    {
        yield 'key that is not pinned' => [HostKeys::ed25519('b'), false, 'host_key_rejected'];
        yield 'failing key exchange' => [HostKeys::ed25519('a'), true, null];
        yield 'pinned key' => [HostKeys::ed25519('a'), false, null];
    }

    public function testAKeyExchangeThatGivesTheConnectionUpProducesNoSocket(): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(['shell' => ['target' => 'ssh://service.fixture.test:' . $port, 'hostPublicKeys' => [HostKeys::ed25519('a')]]]);
        $closing           = static fn (string $reported): Closure => static function ($stream) use ($reported): string {
            fclose($stream);

            return $reported;
        };
        // The library closed the stream and still reports the pinned key: there is nothing to hand out.
        self::assertSame(['connection', 'connect_failed'], self::outcome(static fn () => $harness->factory->openSshSocket('shell', $closing(HostKeys::ed25519('a')), 2000)));
        self::assertSame([['allow', null]], $harness->outcomes());
        // With a key that is not pinned the refusal of the key is the answer, and it is reported.
        self::assertSame(['connection', 'host_key_rejected'], self::outcome(static fn () => $harness->factory->openSshSocket('shell', $closing(HostKeys::ed25519('b')), 2000)));
        self::assertSame([['allow', null], ['allow', null], ['deny', 'endpoint_mismatch']], $harness->outcomes());
        self::assertSame([0, 1, 1], $harness->operations());
        // A library that closed the stream and then failed keeps its own error.
        $failure = new RuntimeException('The library closed the connection');
        try {
            $harness->factory->openSshSocket('shell', static function ($stream) use ($failure): never {
                fclose($stream);
                throw $failure;
            }, 2000);
            self::fail('A failed key exchange produced a socket');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertCount(4, $harness->rows);
    }

    #[DataProvider('unpinnedModes')]
    public function testTheHostKeyIsComparedInTheModesThatDoNotPin(string $mode): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(
            ['shell' => ['target' => 'ssh://localhost:' . $port, 'hostPublicKeys' => [HostKeys::ed25519('a')]]],
            ['mode' => $mode],
            ['localhost' => ['127.0.0.1']],
        );
        $socket = $harness->factory->openSshSocket('shell', self::keyExchange($listener, HostKeys::ed25519('a'), $peer), 2000);
        // The address was chosen by the operating system, the server key by the profile.
        self::assertSame([false, self::fingerprint(HostKeys::ed25519('a'))], [$socket->pinned, $socket->hostKeyFingerprint]);
        self::assertIsResource($peer);
        fclose($peer);
        self::assertSame($mode === 'disabled' ? [] : [['allow', null]], $harness->outcomes());
    }

    public static function unpinnedModes(): iterable
    {
        yield 'observe' => ['observe'];
        yield 'disabled' => ['disabled'];
    }

    #[DataProvider('modes')]
    public function testAnSshProfileNeedsTheSshEntryPointAndOnlyAnSshProfileIsServedThere(string $mode): void
    {
        [$listener, $port]    = $this->listener();
        $certificate          = ConnectionHarness::certificate('service.fixture.test');
        $this->certificates[] = $certificate['directory'];
        $harness              = $this->harness(
            [
                'shell'   => ['target' => 'ssh://service.fixture.test:' . $port, 'hostPublicKeys' => [HostKeys::ed25519('a')]],
                'archive' => ['target' => 'sftp://service.fixture.test:' . $port, 'hostPublicKeys' => [HostKeys::ed25519('a')]],
                'queue'   => ['target' => 'tcp://service.fixture.test:' . $port],
                'secure'  => ['target' => 'tls://service.fixture.test:' . $port, 'caFile' => $certificate['authority']],
                'files'   => ['target' => 'ftp://service.fixture.test:' . $port],
            ],
            ['mode' => $mode],
        );
        $called      = 0;
        $keyExchange = static function () use (&$called): string {
            ++$called;

            return HostKeys::ed25519('a');
        };
        // Without a key exchange there is no host key to compare: the plain entry point refuses.
        foreach (['shell', 'archive'] as $identifier) {
            self::assertSame(['policy', 'endpoint_mismatch'], self::outcome(static fn () => $harness->factory->openSocket($identifier, 2000)), $identifier);
        }
        // A profile without pinned keys has nothing to compare a key with.
        foreach (['queue', 'secure', 'files'] as $identifier) {
            self::assertSame(['policy', 'endpoint_mismatch'], self::outcome(static fn () => $harness->factory->openSshSocket($identifier, $keyExchange, 2000)), $identifier);
        }
        foreach (['unknown', 'SHELL', ''] as $identifier) {
            self::assertSame(['policy', 'grant_invalid'], self::outcome(static fn () => $harness->factory->openSshSocket($identifier, $keyExchange, 2000)), $identifier);
        }
        self::assertSame(0, $called);
        self::assertNoConnection($listener);
        self::assertSame($mode === 'disabled' ? [] : array_fill(0, 5, ['deny', 'endpoint_mismatch']), $harness->outcomes());
    }

    public function testTheKeyExchangeDoesNotRunForARefusedDestination(): void
    {
        [$listener, $port] = $this->listener();
        $called            = 0;
        $keyExchange       = static function () use (&$called): string {
            ++$called;

            return HostKeys::ed25519('a');
        };
        $harness = $this->harness(['shell' => ['target' => 'ssh://service.fixture.test:' . $port, 'allowedCidrs' => ['127.0.0.2/32'], 'hostPublicKeys' => [HostKeys::ed25519('a')]]]);
        self::assertSame(['policy', 'endpoint_mismatch'], self::outcome(static fn () => $harness->factory->openSshSocket('shell', $keyExchange, 2000)));
        foreach ([0, -1, 600001] as $timeout) {
            self::assertSame(['policy', 'option_forbidden'], self::outcome(static fn () => $harness->factory->openSshSocket('shell', $keyExchange, $timeout)), (string) $timeout);
        }
        self::assertSame(0, $called);
        self::assertNoConnection($listener);

        // Nothing listens on the port of this profile.
        [$closed, $closedPort] = $this->listener();
        fclose($closed);
        $unreachable = $this->harness(['shell' => ['target' => 'ssh://service.fixture.test:' . $closedPort, 'hostPublicKeys' => [HostKeys::ed25519('a')]]]);
        self::assertSame(['connection', 'connect_failed'], self::outcome(static fn () => $unreachable->factory->openSshSocket('shell', $keyExchange, 2000)));
        self::assertSame(0, $called);
    }

    public function testTheKeyExchangeAndWhatItHoldsStayOutOfATrace(): void
    {
        $setting = TraceProbe::collectArguments();
        try {
            [$listener, $port] = $this->listener();
            $harness           = $this->harness(['shell' => ['target' => 'ssh://service.fixture.test:' . $port, 'hostPublicKeys' => [HostKeys::ed25519('a')]]]);
            $held              = 'key-exchange-probe-value';
            $errors            = [];
            foreach ([
                // The library fails inside the key exchange.
                static function () use ($held): string {
                    throw new RuntimeException('failed with ' . strlen($held) . ' bytes held');
                },
                // The server key is not pinned.
                static fn (): string => strlen($held) > 0 ? HostKeys::ed25519('b') : '',
            ] as $keyExchange) {
                try {
                    $harness->factory->openSshSocket('shell', $keyExchange, 2000);
                } catch (RuntimeException|OutboundConnectionException $error) {
                    $errors[] = TraceProbe::rendered($error);
                }
            }
            self::assertCount(2, $errors);
            self::assertFalse(str_contains(implode('', $errors), 'key-exchange-probe-value'), 'A trace shows what the key exchange closure holds');
        } finally {
            TraceProbe::restore($setting);
        }
    }

    public function testTheSshEntryPointHasTheConnectTimeoutOfTheOtherEntryPoints(): void
    {
        [$listener, $port] = $this->listener();
        $harness           = $this->harness(['shell' => ['target' => 'ssh://service.fixture.test:' . $port, 'hostPublicKeys' => [HostKeys::ed25519('a')]]]);
        $socket            = $harness->factory->openSshSocket('shell', self::keyExchange($listener, HostKeys::ed25519('a'), $peer));
        self::assertTrue($socket->pinned);
        self::assertIsResource($peer);
        fclose($peer);
        foreach ([$harness->factory, ConnectionClientFactoryInterface::class] as $declaring) {
            $parameters = (new ReflectionMethod($declaring, 'openSshSocket'))->getParameters();
            self::assertSame(['configuredConnectionId', 'keyExchange', 'connectTimeoutMs'], array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters));
            self::assertSame(10000, $parameters[2]->getDefaultValue());
        }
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

    #[DataProvider('literalCertificates')]
    public function testAnIpLiteralTlsTargetNeedsTheAddressAsAnIpAddressEntry(string $subject, string $alternativeNames, bool $accepted): void
    {
        $certificate          = ConnectionHarness::certificate('127.0.0.1', $subject, $alternativeNames);
        $this->certificates[] = $certificate['directory'];
        $this->server         = new FakeFtpProcess(['tls' => 'implicit', 'certificate' => $certificate['server']]);
        $harness              = $this->harness(['secure' => ['target' => 'tls://127.0.0.1:' . $this->server->port, 'caFile' => $certificate['authority']]]);
        $socket               = null;
        $outcome              = self::outcome(static function () use ($harness, &$socket): void {
            $socket = $harness->factory->openSocket('secure', 3000);
        });
        self::assertSame($accepted ? ['none', null] : ['connection', 'tls_failed'], $outcome);
        if ($socket instanceof GuardedSocket) {
            self::assertSame(['tls', true, true], [$socket->scheme, $socket->pinned, $socket->encrypted]);
            self::assertSame("220 loopback fixture\r\n", fgets($socket->stream()));
            $socket->close();
        }
        self::assertSame([['allow', null]], $harness->outcomes());
        self::assertNotContains('command', $this->server->names());
    }

    public static function literalCertificates(): iterable
    {
        yield 'IP address entry' => ['127.0.0.1', 'IP:127.0.0.1', true];
        yield 'IP address entry next to a DNS name' => ['service.fixture.test', 'DNS:service.fixture.test, IP:127.0.0.1', true];
        // PHP compares the literal as text with DNS names and the common name, wildcards included.
        yield 'DNS name that spells the address' => ['127.0.0.1', 'DNS:127.0.0.1', false];
        yield 'wildcard DNS name over the address' => ['service.fixture.test', 'DNS:*.0.0.1', false];
        yield 'common name next to another IP address' => ['127.0.0.1', 'IP:127.0.0.2', false];
        // OpenSSL prints the alternative names joined by ", " and leaves a comma inside a DNS name as it is,
        // so this DNS name reads like an iPAddress entry in the printed form.
        yield 'DNS name that prints like an IP address entry' => ['127.0.0.1', "@names\n[names]\nDNS.1 = 127.0.0.1\nDNS.2 = x, IP Address:127.0.0.1", false];
        yield 'common name without alternative names' => ['127.0.0.1', '', false];
        yield 'wildcard common name without alternative names' => ['*.0.0.1', '', false];
    }

    /** @param array<string,mixed> $serverOptions */
    /**
     * PHP also accepts the common name, whether or not the certificate has alternative names.
     */
    #[DataProvider('namedCertificates')]
    public function testATlsProfileNeedsItsNameAsADnsEntry(string $subject, string $alternativeNames, bool $accepted): void
    {
        $certificate          = ConnectionHarness::certificate('service.fixture.test', $subject, $alternativeNames);
        $this->certificates[] = $certificate['directory'];
        $this->server         = new FakeFtpProcess(['tls' => 'implicit', 'certificate' => $certificate['server']]);
        $harness              = $this->harness(['secure' => ['target' => 'tls://service.fixture.test:' . $this->server->port, 'caFile' => $certificate['authority']]]);
        if ($accepted) {
            self::assertTrue($harness->factory->openSocket('secure', 3000)->encrypted);

            return;
        }
        try {
            $harness->factory->openSocket('secure', 3000);
            self::fail('A certificate without the name as a DNS entry was accepted');
        } catch (OutboundConnectionException $error) {
            self::assertSame('tls_failed', $error->category());
        }
    }

    public static function namedCertificates(): iterable
    {
        yield 'DNS entry' => ['other.fixture.test', 'DNS:service.fixture.test', true];
        yield 'DNS entry in upper case after others' => ['other.fixture.test', 'IP:127.0.0.1, DNS:other.fixture.test, DNS:SERVICE.fixture.test', true];
        yield 'wildcard DNS entry' => ['other.fixture.test', 'DNS:*.fixture.test', true];
        yield 'common name without alternative names' => ['service.fixture.test', '', false];
        yield 'common name next to an IP address' => ['service.fixture.test', 'IP:127.0.0.1', false];
        yield 'common name next to another DNS name' => ['service.fixture.test', 'DNS:other.fixture.test', false];
        yield 'wildcard common name' => ['*.fixture.test', 'IP:127.0.0.1', false];
    }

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
        self::assertSame([0, 0], $observing->operations());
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
