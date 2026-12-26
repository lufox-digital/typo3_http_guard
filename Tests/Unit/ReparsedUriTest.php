<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use Closure;
use Composer\InstalledVersions;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Http\ContainerClientFactory;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\UriInterface;
use Throwable;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

/**
 * The URIs of another PSR-7 library can hold a host that is not a valid one. Guzzle 8.0.0 to 8.5.4 parses
 * such a URI a second time and then sends to another host or port than the application has read from it
 * (GHSA-2g6w-c7gx-fxj8). The guard judges the request that Guzzle has built, so it judges the server that
 * is contacted. Two sockets on the loopback interface record who connects; they never answer.
 */
final class ReparsedUriTest extends TestCase
{
    private const TIMEOUT = 0.3;

    /** @var array<int, resource> listening sockets by port */
    private array $sockets = [];

    private ?AdapterRuntimeFixture $fixture = null;

    /** @var list<DecisionEvent> */
    private array $events = [];

    protected function setUp(): void
    {
        for ($i = 0; $i < 2; ++$i) {
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($socket);
            $this->sockets[(int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1)] = $socket;
        }
    }

    protected function tearDown(): void
    {
        array_map(fclose(...), $this->sockets);
        $this->fixture?->restore();
    }

    /** Without this, the tests of the guard would not show that they meet the situation at all. */
    #[DataProvider('strings')]
    public function testGuzzleWithoutTheGuardContactsTheServerThatTheApplicationHasNotRead(string $uri, array $options): void
    {
        $port = $this->port();
        $uri  = sprintf($uri, $port);
        $read = (new Psr17Factory())->createUri($uri);
        self::assertNotSame('127.0.0.1', $read->getHost());
        self::assertNotSame($port, $read->getPort());
        $client   = new Client($options + ['uri_factory' => new Psr17Factory(), 'timeout' => self::TIMEOUT, 'proxy' => '']);
        $contacts = $this->contacts(static fn () => $client->request('GET', $uri));
        self::assertSame(self::parsesTwice() ? [$port] : [], $contacts);
    }

    public static function strings(): iterable
    {
        yield 'a second port' => ['//127.0.0.1:%d:80/x', []];
        yield 'delimiters after the conversion of the host' => ["http://127.0.0.1\u{FF1A}%d\u{FF0F}.trusted.example/x", ['idn_conversion' => true]];
    }

    public function testGuzzleWithoutTheGuardContactsTheOtherPortOfABaseUriObject(): void
    {
        $port     = $this->port();
        $client   = new Client(['base_uri' => (new Psr17Factory())->createUri('//127.0.0.1:' . $port . ':80/'), 'timeout' => self::TIMEOUT, 'proxy' => '']);
        $contacts = $this->contacts(static fn () => $client->request('GET', 'x'));
        self::assertSame(self::parsesTwice() ? [$port] : [], $contacts);
    }

    /** The guard sends an allowed request, so an empty list of contacts below is a refusal. */
    public function testTheSocketsRecordAnAllowedRequest(): void
    {
        $port = $this->port();
        $this->guard('enforce', $port);
        $client = $this->fixture->factory->createTransport(['timeout' => self::TIMEOUT], 'erp')->client;
        self::assertSame([$port], $this->contacts(static fn () => $client->request('GET', 'http://erp.test:' . $port . '/x')));
        self::assertSame([['allow', null, 'erp.test', $port]], $this->decisions());
    }

    /**
     * @param Closure(self, string, array<string, mixed>): mixed $send
     * @param array<string, mixed>                               $options
     */
    #[DataProvider('requests')]
    public function testEnforceModeContactsNobody(Closure $send, string $uri, array $options, bool $parsed): void
    {
        $this->guard('enforce', array_keys($this->sockets)[1]);
        $contacts = $this->contacts(fn () => $send($this, sprintf($uri, $this->port()), $options), $error);
        self::assertSame([], $contacts);
        self::assertTrue($error instanceof PolicyException || $error instanceof InvalidArgumentException, get_debug_type($error));
        self::assertNotContains('allow', array_column($this->decisions(), 0));
    }

    /**
     * @param Closure(self, string, array<string, mixed>): mixed $send
     * @param array<string, mixed>                               $options
     */
    #[DataProvider('requests')]
    public function testObserveModeReportsTheServerThatIsContacted(Closure $send, string $uri, array $options, bool $parsed): void
    {
        $this->guard('observe', array_keys($this->sockets)[1]);
        $port      = $this->port();
        $contacts  = $this->contacts(fn () => $send($this, sprintf($uri, $port), $options));
        $decisions = $this->decisions();
        self::assertSame($parsed && self::parsesTwice() ? [$port] : [], $contacts);
        self::assertNotContains('allow', array_column($decisions, 0));
        // An option that the guard does not know has an event of its own, which names the same server.
        $judged = array_filter($decisions, static fn (array $decision): bool => $decision[2] !== null);
        self::assertSame(
            array_map(static fn (int $contact): string => '127.0.0.1:' . $contact, $contacts),
            array_values(array_unique(array_map(static fn (array $decision): string => $decision[2] . ':' . $decision[3], $judged))),
        );
    }

    /** The last value tells whether Guzzle gets a string or a base URI. It does not parse the URI of a request object again. */
    public static function requests(): iterable
    {
        $ways = [
            'request factory of TYPO3'                               => static fn (self $test, string $uri, array $options): mixed => $test->fixture->guarded->request($uri, 'GET', $options),
            'client of the container'                                => static fn (self $test, string $uri, array $options): mixed => $test->containerClient($options)->request('GET', $uri),
            'client of the container, request object'                => static fn (self $test, string $uri, array $options): mixed => $test->containerClient($options)->sendRequest(new Request('GET', self::uri($uri))),
            'client of an endpoint'                                  => static fn (self $test, string $uri, array $options): mixed => $test->fixture->factory->createTransport($options, 'erp')->client->request('GET', $uri),
            'client of an endpoint with a base URI'                  => static fn (self $test, string $uri, array $options): mixed => $test->fixture->factory->createTransport(['base_uri' => self::uri($uri)] + $options, 'erp')->client->request('GET', 'y'),
            'client of an endpoint with a base URI, default factory' => static fn (self $test, string $uri, array $options): mixed => $test->fixture->factory->createTransport(['base_uri' => self::uri($uri)] + array_diff_key($options, ['uri_factory' => 0]), 'erp')->client->request('GET', 'y'),
            'PSR-18 client of an endpoint'                           => static fn (self $test, string $uri, array $options): mixed => $test->fixture->factory->forEndpoint('erp')->sendRequest(new Request('GET', self::uri($uri))),
            'Public Fetch'                                           => static fn (self $test, string $uri, array $options): mixed => $test->fixture->factory->publicFetch()->fetch(self::uri($uri)),
        ];
        foreach ($ways as $way => $send) {
            foreach (self::strings() as $name => [$uri, $options]) {
                yield $way . ', ' . $name => [$send, $uri, $options + ['uri_factory' => new Psr17Factory(), 'timeout' => self::TIMEOUT], !in_array($way, ['client of the container, request object', 'PSR-18 client of an endpoint', 'Public Fetch'], true)];
            }
        }
    }

    /** The endpoint allows the port that Guzzle contacts after the second parse, or the one that it does not. */
    #[DataProvider('ports')]
    public function testAnEndpointAllowsOnlyThePortThatIsContacted(bool $contacted): void
    {
        $port = $this->port();
        $this->guard('enforce', $contacted ? $port : array_keys($this->sockets)[1]);
        $client   = $this->fixture->factory->createTransport(['uri_factory' => new Psr17Factory(), 'timeout' => self::TIMEOUT], 'erp')->client;
        $contacts = $this->contacts(static fn () => $client->request('GET', '//erp.test:' . $port . ':80/x'));
        self::assertSame($contacted && self::parsesTwice() ? [$port] : [], $contacts);
        self::assertSame(self::parsesTwice() ? [[$contacted ? 'allow' : 'deny', $contacted ? null : 'endpoint_mismatch', 'erp.test', $port]] : [], $this->decisions());
    }

    public static function ports(): iterable
    {
        yield 'the contacted port' => [true];
        yield 'the other port' => [false];
    }

    /** @param array<string, mixed> $options */
    private function containerClient(array $options): Client
    {
        $GLOBALS['TYPO3_CONF_VARS']['HTTP'] = array_replace($GLOBALS['TYPO3_CONF_VARS']['HTTP'], $options);
        $services                           = [fn (): PolicyEngine => $this->fixture->engine, fn (): PolicyRegistry => $this->fixture->policy];
        $client                             = (new ContainerClientFactory($this->fixture->boot, $this->fixture->library, $this->fixture->clock, ...$services))->create(new GuzzleClientFactory());
        self::assertInstanceOf(ClientInterface::class, $client);
        self::assertInstanceOf(Client::class, $client);

        return $client;
    }

    private static function uri(string $uri): UriInterface
    {
        return (new Psr17Factory())->createUri($uri);
    }

    private static function parsesTwice(): bool
    {
        $version = ltrim((string) InstalledVersions::getPrettyVersion('guzzlehttp/guzzle'), 'v');

        return version_compare($version, '8.0.0', '>=') && version_compare($version, '8.5.5', '<');
    }

    private function port(): int
    {
        return array_keys($this->sockets)[0];
    }

    private function guard(string $mode, int $port): void
    {
        $events   = &$this->events;
        $reporter = new class (static function (DecisionEvent $event) use (&$events): void {
            $events[] = $event;
        }) implements DecisionReporterInterface {
            public function __construct(private readonly Closure $record) {}

            public function report(DecisionEvent $event): void
            {
                ($this->record)($event);
            }
        };
        $this->fixture = new AdapterRuntimeFixture([
            'mode'      => $mode,
            'resolver'  => ['staticHosts' => ['erp.test' => ['127.0.0.1']]],
            'endpoints' => ['erp' => ['origin' => 'http://erp.test:' . $port, 'allowedCidrs' => ['127.0.0.1/32'], 'allowLoopback' => true] + AdapterRuntimeFixture::endpoint()],
        ], reporter: $reporter);
    }

    /** @return list<array{string, string|null, string|null, int|null}> */
    private function decisions(): array
    {
        return array_map(static fn (DecisionEvent $event): array => [$event->decision, $event->reasonCode, $event->host, $event->port], $this->events);
    }

    /**
     * Sends and returns the port of each connection that arrived meanwhile.
     *
     * @param Closure(): mixed $send
     *
     * @return list<int>
     */
    private function contacts(Closure $send, ?Throwable &$error = null): array
    {
        $error = null;
        try {
            $send();
        } catch (GuzzleException|InvalidArgumentException|PolicyException $error) {
            // A contacted socket does not answer, so the request ends at the time limit.
        }
        $contacts = [];
        foreach ($this->sockets as $port => $socket) {
            while (($connection = @stream_socket_accept($socket, 0)) !== false) {
                $contacts[] = $port;
                fclose($connection);
            }
        }

        return $contacts;
    }
}
