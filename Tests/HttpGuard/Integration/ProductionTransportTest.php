<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Integration;

use Closure;
use Composer\InstalledVersions;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\{ConnectException, GuzzleException, TooManyRedirectsException};
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use LogicException;
use Netresearch\HttpGuard\{AddressClassifier, ClockInterface, DecisionEvent, DecisionReporterInterface, GuardConfig, NullDecisionReporter, OutboundPolicyExceptionInterface, PolicyEngine, PolicyException, PolicyRegistry, PublicFetchLimitException, PublicFetchLimits, Resolution, ResolverInterface, TargetNormalizer};
use Netresearch\HttpGuard\Client\{ClientStackConfiguration, ClientStackProviderInterface, GuardedClientFactory, Psr18Client};
use Netresearch\HttpGuard\Transport\{BoundaryMiddleware, TerminalGuardMiddleware};
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\{RequestInterface, ResponseInterface, StreamInterface};
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;

final class TransportClock implements ClockInterface
{
    public float $elapsed = 0;

    public function now(): DateTimeImmutable
    {
        return (new DateTimeImmutable('2026-10-08T00:00:00Z'))->modify('+' . (int) $this->elapsed . ' seconds');
    }

    public function monotonic(): float
    {
        return $this->elapsed;
    }
}
final class TransportResolver implements ResolverInterface
{
    public int $calls      = 0;
    public ?Closure $after = null;
    public array $answers  = [];

    public function resolve(string $host): Resolution
    {
        ++$this->calls;
        $answers   = $this->answers[$host] ?? [['203.0.115.100']];
        $addresses = $answers[min($this->calls - 1, count($answers) - 1)];
        ($this->after ?? static function (): void {})();

        return new Resolution($addresses, 'synthetic', 0, (string) $this->calls);
    }
}
final class TransportStackProvider implements ClientStackProviderInterface
{
    public function __construct(
        private array $middlewares = [],
        private array $defaults = [],
        private ?Closure $leaf = null,
    ) {}

    public function create(BoundaryMiddleware $boundary, TerminalGuardMiddleware $terminal): ClientStackConfiguration
    {
        $stack = HandlerStack::create($this->leaf);
        $stack->push($boundary, 'nr/http-guard-boundary');
        foreach ($this->middlewares as $i => $middleware) {
            $stack->push($middleware, 'fixture_' . $i);
        }
        $stack->push($terminal, 'nr/http-guard-terminal');

        return new ClientStackConfiguration($stack, $this->defaults);
    }
}
final class PreparationStream implements StreamInterface
{
    use StreamDecoratorTrait;

    public function __construct(StreamInterface $stream, private readonly Closure $duringRead)
    {
        $this->stream = $stream;
    }

    public function getContents(): string
    {
        ($this->duringRead)();

        return $this->stream->getContents();
    }
    private StreamInterface $stream;

    public function read(int $length): string
    {
        ($this->duringRead)();

        return $this->stream->read($length);
    }
}

final class ProductionTransportTest extends TestCase
{
    private array $proxyEnvironment = [];

    protected function setUp(): void
    {
        foreach (getenv(null, true) as $key => $value) {
            if (in_array(strtolower((string) $key), ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'], true)) {
                $this->proxyEnvironment[$key] = $value;
                putenv((string) $key);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (getenv(null, true) as $key => $value) {
            if (in_array(strtolower((string) $key), ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'], true)) {
                putenv((string) $key);
            }
        }
        foreach ($this->proxyEnvironment as $key => $value) {
            putenv($key . '=' . $value);
        }
    }

    private function fixture(
        array $input = [],
        ?TransportResolver $resolver = null,
        ?TransportStackProvider $provider = null,
        ?TransportClock $clock = null,
        ?DecisionReporterInterface $reporter = null,
    ): array {
        $config = GuardConfig::fromArray($input);
        $clock ??= new TransportClock();
        $registry = new PolicyRegistry($config, $clock);
        $resolver ??= new TransportResolver();
        $engine = new PolicyEngine(
            new TargetNormalizer(),
            new AddressClassifier(),
            $resolver,
            $registry,
            $clock,
            $reporter ?? new NullDecisionReporter(),
        );

        return [new GuardedClientFactory($engine, $config, $registry, $provider), $resolver, $clock, $registry];
    }

    private function endpoint(array $extra = []): array
    {
        return array_replace_recursive(
            [
                'endpoints' => [
                    'erp' => [
                        'origin'       => 'http://erp.test:8090',
                        'allowedCidrs' => ['10.23.4.12/32'],
                        'methods'      => ['POST'],
                        'purpose'      => 'Synthetic integration',
                        'owner'        => 'Test maintainers',
                    ],
                ],
            ],
            $extra,
        );
    }

    private function counters(): array
    {
        $all = [];
        foreach ([
            'public-a' => '203.0.115.100',
            'public-b' => '203.0.115.101',
            'private'  => '10.23.4.12',
            'loopback' => '127.0.0.1',
        ] as $label => $ip) {
            $handle = curl_init('http://' . $ip . ':' . ($label === 'loopback' ? '18091' : '8091') . '/stats');
            curl_setopt_array($handle, [CURLOPT_PROXY => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
            $data = curl_exec($handle);
            if (!is_string($data)) {
                throw new RuntimeException('Start tests/Integration/prepare-wire.sh before running the suite');
            }
            $all[$label] = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        }

        return $all;
    }

    private function zeroContact(callable $call, string $reason): void
    {
        $before = $this->counters();
        try {
            $call();
            self::fail('Unprotected target accepted');
        } catch (PolicyException $error) {
            self::assertSame($reason, $error->reasonCode());
        }
        $after = $this->counters();
        $this->assertNoContact($before, $after);
    }

    /**
     * Compare cumulative contact counters; earlier connection cleanup may change lifecycle counters.
     */
    private function assertNoContact(array $before, array $after): void
    {
        foreach ($before as $label => $count) {
            self::assertSame($count['tcp'], $after[$label]['tcp'], $label . ' TCP contact');
            self::assertSame($count['requests'], $after[$label]['requests'], $label . ' HTTP contact');
        }
    }

    public function testCanonicalPinnedTargetCallbacksAndTeardown(): void
    {
        [$factory]   = $this->fixture();
        $binding     = $factory->createTransport();
        $headersArgs = [];
        $stats       = null;
        $response    = $binding->client->request(
            'GET',
            'http://GUARD.test.:8090/echo',
            [
                'timeout'         => 0,
                'connect_timeout' => 0,
                'on_headers'      => static function (...$args) use (&$headersArgs): void {
                    $headersArgs = $args;
                },
                'on_stats' => static function ($value) use (&$stats): void {
                    $stats = $value;
                },
            ],
        );
        $echo = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('public-a', $echo['label']);
        self::assertSame('guard.test:8090', $echo['host']);
        self::assertCount(\GuzzleHttp\ClientInterface::MAJOR_VERSION === 8 ? 2 : 1, $headersArgs);
        self::assertSame('203.0.115.100', $stats->getHandlerStat('primary_ip'));
        self::assertSame(
            ['created' => 1, 'released' => 1, 'active' => 0, 'peak' => 1, 'nativeConstructed' => 1],
            $binding->driver->counters(),
        );
    }

    public function testMixedAnswersDenyWholeAttemptBeforeNativeTransport(): void
    {
        $resolver                        = new TransportResolver();
        $resolver->answers['guard.test'] = [['203.0.115.100', '10.23.4.12']];
        [$factory]                       = $this->fixture([], $resolver);
        $binding                         = $factory->createTransport();
        $this->zeroContact(fn () => $binding->client->request('GET', 'http://guard.test:8090/echo'), 'address_forbidden');
        self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
    }

    public function testExactEndpointWorksWithoutGrantingPublicImporter(): void
    {
        $resolver                      = new TransportResolver();
        $resolver->answers['erp.test'] = [['10.23.4.12']];
        [$factory]                     = $this->fixture($this->endpoint(), $resolver);
        $request                       = new Request('POST', 'http://erp.test:8090/echo', ['X-Synthetic-Secret' => 'test-only'], 'body-secret');
        $this->zeroContact(fn () => (new Psr18Client($factory->createTransport()))->sendRequest($request), 'address_forbidden');
        $response = $factory->forEndpoint('erp')->sendRequest($request);
        $echo     = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('private', $echo['label']);
        self::assertSame(base64_encode('body-secret'), $echo['body']);
        $this->zeroContact(
            fn () => $factory->forEndpoint('erp')->sendRequest(new Request('GET', 'http://erp.test:8090/echo')),
            'endpoint_mismatch',
        );
        $this->zeroContact(
            fn () => $factory->forEndpoint('erp')->sendRequest(new Request('POST', 'http://erp.test:8092/echo')),
            'endpoint_mismatch',
        );
        $this->zeroContact(
            fn () => $factory->forEndpoint('erp')->sendRequest(new Request('POST', 'http://guard.test:8090/echo')),
            'endpoint_mismatch',
        );
    }

    public function testOperatorDenyWinsAndHeadersCannotGrant(): void
    {
        $resolver                      = new TransportResolver();
        $resolver->answers['erp.test'] = [['10.23.4.12']];
        [$factory]                     = $this->fixture($this->endpoint(['deniedCidrs' => ['10.23.4.12/32']]), $resolver);
        $this->zeroContact(
            fn () => $factory->forEndpoint('erp')->sendRequest(new Request('POST', 'http://erp.test:8090/echo')),
            'address_forbidden',
        );
        [$factory] = $this->fixture($this->endpoint(), $resolver);
        $this->zeroContact(
            fn () => (new Psr18Client($factory->createTransport()))
                ->sendRequest(new Request('POST', 'http://erp.test:8090/echo', ['nr_http_guard_grant' => 'erp'])),
            'address_forbidden',
        );
        $this->zeroContact(
            fn () => $factory->createTransport()->client->request(
                'POST',
                'http://erp.test:8090/echo',
                ['nr_http_guard_grant' => 'erp'],
            ),
            'grant_invalid',
        );
    }

    public function testQueueExpiryAndPreStartCancellationHaveNoContact(): void
    {
        $resolver                      = new TransportResolver();
        $resolver->answers['erp.test'] = [['10.23.4.12']];
        [$factory, $resolver, $clock]  = $this->fixture($this->endpoint(['endpoints' => ['erp' => ['expiresAt' => '2026-10-08T00:00:02Z']]]), $resolver);
        $binding                       = $factory->createTransport([], 'erp');
        $pending                       = $binding->client->requestAsync('POST', 'http://erp.test:8090/echo');
        self::assertSame(0, $resolver->calls);
        $clock->elapsed = 2;
        $this->zeroContact(fn () => $pending->wait(), 'grant_invalid');
        self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
        [$factory] = $this->fixture();
        $binding   = $factory->createTransport();
        $before    = $this->counters();
        $pending   = $binding->client->requestAsync('GET', 'http://guard.test:8090/echo');
        $pending->cancel();
        $binding->driver->tick();
        self::assertSame(PromiseInterface::REJECTED, $pending->getState());
        $this->assertNoContact($before, $this->counters());
        self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
        self::assertSame(0, $binding->driver->counters()['active']);
    }

    public function testExpiryDuringDnsAndBodyPreparationPreventsFirstConnection(): void
    {
        foreach (['dns', 'body'] as $stage) {
            $resolver                      = new TransportResolver();
            $resolver->answers['erp.test'] = [['10.23.4.12']];
            [$factory, $resolver, $clock]  = $this->fixture(
                $this->endpoint(['endpoints' => ['erp' => ['expiresAt' => '2026-10-08T00:00:02Z']]]),
                $resolver,
            );
            $binding = $factory->createTransport([], 'erp');
            if ($stage === 'dns') {
                $resolver->after = static function () use ($clock): void {
                    $clock->elapsed = 2;
                };
                $body = 'hello';
            } else {
                $body = new PreparationStream(
                    Utils::streamFor('hello'),
                    static function () use ($clock): void {
                        $clock->elapsed = 2;
                    },
                );
            }
            $this->zeroContact(
                fn () => $binding->client->send(new Request('POST', 'http://erp.test:8090/echo', [], $body)),
                'grant_invalid',
            );
            self::assertSame(0, $binding->driver->counters()['active']);
        }
    }

    public function testRealRetryMiddlewareGetsFreshPlanAndKeepsInvocation(): void
    {
        $resolver                        = new TransportResolver();
        $resolver->answers['guard.test'] = [['203.0.115.199'], ['203.0.115.100']];
        $retry                           = Middleware::retry(
            static fn (
                int $retries,
                $request,
                $response,
                $error,
            ): bool => $retries === 0 && $error !== null && !$error instanceof PolicyException,
            static fn (): int => 0,
        );
        [$factory] = $this->fixture([], $resolver, new TransportStackProvider([$retry]));
        $binding   = $factory->createTransport(['connect_timeout' => 0.05, 'timeout' => 0.2]);
        $response  = $binding->client->request('GET', 'http://guard.test:8090/echo');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $resolver->calls);
        self::assertSame(2, $binding->driver->counters()['nativeConstructed']);
        self::assertSame(0, $binding->driver->counters()['active']);
    }

    /** The middleware asks for the second attempt after one second unless the caller sets another delay. */
    public function testTheRetryMiddlewareOfGuzzleWorksWithItsDefaultDelay(): void
    {
        $retry     = Middleware::retry(static fn (int $retries, mixed $request, mixed $response = null): bool => $retries === 0 && $response?->getStatusCode() === 200);
        [$factory] = $this->fixture([], null, new TransportStackProvider([$retry]));
        $binding   = $factory->createTransport();
        $before    = $this->counters();
        $start     = hrtime(true);
        $response  = $binding->client->request('GET', 'http://guard.test:8090/echo?retry');
        $elapsed   = (hrtime(true) - $start) / 1e9;
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($before['public-a']['requests'] + 2, $this->counters()['public-a']['requests']);
        self::assertGreaterThanOrEqual(1.0, $elapsed);
        self::assertLessThan(1.5, $elapsed, 'The delay counts once');
    }

    public function testRetryAfterGrantExpiryCannotContactAgain(): void
    {
        $clock                         = new TransportClock();
        $resolver                      = new TransportResolver();
        $resolver->answers['erp.test'] = [['203.0.115.199']];
        $retry                         = Middleware::retry(
            static function (int $retries, $request, $response, $error) use ($clock): bool {
                $clock->elapsed = 2;

                return $retries === 0 && $error !== null && !$error instanceof PolicyException;
            },
            static fn (): int => 0,
        );
        $config = $this->endpoint(
            ['endpoints' => ['erp' => ['allowedCidrs' => ['203.0.115.199/32'], 'expiresAt' => '2026-10-08T00:00:02Z']]],
        );
        [$factory] = $this->fixture($config, $resolver, new TransportStackProvider([$retry]), $clock);
        $binding   = $factory->createTransport(['connect_timeout' => 0.05, 'timeout' => 0.2], 'erp');
        $this->zeroContact(fn () => $binding->client->request('POST', 'http://erp.test:8090/echo'), 'grant_invalid');
        self::assertSame(1, $resolver->calls);
        self::assertSame(1, $binding->driver->counters()['nativeConstructed']);
    }

    public function testIntermediateOriginRewriteFailsBeforeWire(): void
    {
        $rewrite = static fn (callable $next) => static fn (
            RequestInterface $request,
            array $options,
        ) => $next($request->withUri($request->getUri()->withHost('other.test')), $options);
        [$factory] = $this->fixture([], null, new TransportStackProvider([$rewrite]));
        $this->zeroContact(
            fn () => $factory->createTransport()->client->request('GET', 'http://guard.test:8090/echo'),
            'authority_mismatch',
        );
    }

    public function testConcurrentEnvelopeOnlySwapAndClosedReplayFail(): void
    {
        $captured = null;
        $replay   = false;
        $tamper   = static function (callable $next) use (&$captured, &$replay): callable {
            return static function (RequestInterface $request, array $options) use ($next, &$captured, &$replay) {
                if ($captured === null) {
                    $captured = $options;
                } elseif ($replay) {
                    foreach (['nr_http_guard_envelope', 'nr_http_guard_invocation', 'nr_http_guard_context'] as $key) {
                        $options[$key] = $captured[$key];
                    }
                } else {
                    $options['nr_http_guard_envelope'] = $captured['nr_http_guard_envelope'];
                }

                return $next($request, $options);
            };
        };
        [$factory] = $this->fixture([], null, new TransportStackProvider([$tamper]));
        $binding   = $factory->createTransport();
        $first     = $binding->client->requestAsync('GET', 'http://guard.test:8090/echo');
        $this->zeroContact(
            fn () => $binding->client->requestAsync('GET', 'http://guard.test:8090/echo')->wait(),
            'grant_invalid',
        );
        $first->cancel();
        $binding->driver->tick();
        $replay = true;
        $this->zeroContact(fn () => $binding->client->request('GET', 'http://guard.test:8090/echo'), 'grant_invalid');
    }

    public function testSameOriginRedirectAndPsr18NoFollow(): void
    {
        [$factory] = $this->fixture();
        $binding   = $factory->createTransport();
        $response  = $binding->client->request('GET', 'http://guard.test:8090/redirect-same');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $binding->driver->counters()['created']);
        $before   = $this->counters();
        $response = (new Psr18Client($factory->createTransport()))->sendRequest(new Request('GET', 'http://guard.test:8090/redirect-same'));
        self::assertSame(302, $response->getStatusCode());
        self::assertSame($before['public-a']['requests'] + 1, $this->counters()['public-a']['requests']);
    }

    public function testAnAnchorIsNeitherRefusedNorSent(): void
    {
        $rewrite = static fn (
            callable $next,
        ) => static fn (RequestInterface $request, array $options) => $next($request, $options)->then(
            static fn (
                ResponseInterface $response,
            ) => $response->hasHeader('Location') ? $response->withHeader('Location', '/echo?after=1#https://erp.test/') : $response,
        );
        [$factory] = $this->fixture([], null, new TransportStackProvider([$rewrite]));
        $before    = $this->counters();
        $binding   = $factory->createTransport();
        foreach (['/echo?plain=1#@erp.test/' => '/echo?plain=1', '/redirect-same' => '/echo?after=1'] as $asked => $served) {
            $response = $binding->client->request('GET', 'http://guard.test:8090' . $asked);
            self::assertSame($served, json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['path']);
        }
        self::assertSame($before['private']['tcp'], $this->counters()['private']['tcp']);
    }

    public function testLateResponseLocationAndSecretCrossOriginCannotFollow(): void
    {
        $rewrite = static fn (
            callable $next,
        ) => static fn (RequestInterface $request, array $options) => $next($request, $options)->then(
            static fn (
                ResponseInterface $response,
            ) => $response->withStatus(302)->withHeader('Location', 'http://erp.test:8090/echo'),
        );
        [$factory] = $this->fixture([], null, new TransportStackProvider([$rewrite]));
        $before    = $this->counters();
        try {
            $factory->createTransport()->client->request(
                'POST',
                'http://guard.test:8090/echo',
                ['body' => 'synthetic-secret', 'headers' => ['X-Secret' => 'synthetic-secret']],
            );
            self::fail('Cross-origin follow accepted');
        } catch (PolicyException $error) {
            self::assertSame('redirect_forbidden', $error->reasonCode());
        }
        $after = $this->counters();
        self::assertSame($before['public-a']['requests'] + 1, $after['public-a']['requests']);
        self::assertSame($before['private']['tcp'], $after['private']['tcp']);
        self::assertSame($before['public-b']['tcp'], $after['public-b']['tcp']);
    }

    public function testPublicFetchScrubsInheritedCredentialsAcrossOrigins(): void
    {
        $resolver                        = new TransportResolver();
        $resolver->answers['guard.test'] = [['203.0.115.100']];
        $resolver->answers['other.test'] = [['203.0.115.101']];
        $provider                        = new TransportStackProvider(
            [],
            [
                'headers' => ['Authorization' => 'synthetic-secret', 'X-Secret' => 'synthetic-secret'],
                'auth'    => ['synthetic-user', 'synthetic-pass'],
                'cert'    => '/nonexistent-secret-client-certificate',
                'ssl_key' => '/nonexistent-secret-client-key',
                'cookies' => new \GuzzleHttp\Cookie\CookieJar(),
            ],
        );
        [$factory] = $this->fixture([], $resolver, $provider);
        $echo      = json_decode(
            (string) $factory->publicFetch()->fetch(new Uri('http://guard.test:8090/redirect-cross'))->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame('public-b', $echo['label']);
        self::assertSame('GET', $echo['method']);
        self::assertSame('', $echo['body']);
        self::assertArrayNotHasKey('Authorization', $echo['headers']);
        self::assertArrayNotHasKey('X-Secret', $echo['headers']);
        self::assertArrayNotHasKey('Cookie', $echo['headers']);
    }

    #[DataProvider('modes')]
    public function testPublicFetchKeepsItsLimits(string $mode): void
    {
        [$factory] = $this->fixture(['mode' => $mode]);
        $client    = $factory->publicFetch();
        /**
         * The address belongs to the private test network.
         *
         * @SuppressWarnings("php:S5332")
         */
        $fetch   = static fn (string $path, PublicFetchLimits $limits): ResponseInterface => $client->fetch(new Uri('http://203.0.115.100:8090' . $path), limits: $limits);
        $refusal = static function (string $path, PublicFetchLimits $limits) use ($fetch): string {
            try {
                return 'answer with ' . $fetch($path, $limits)->getBody()->getSize() . ' bytes';
            } catch (PublicFetchLimitException $exceeded) {
                return $exceeded->getMessage();
            }
        };
        // The answer behind a redirect replaces the longer text of the redirect.
        $echo = json_decode((string) $fetch('/redirect-body', new PublicFetchLimits())->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('/echo', $echo['path']);
        self::assertSame('Public Fetch: the answer is larger than 1000 bytes', $refusal('/redirect-body', new PublicFetchLimits(1000)));
        // About 20 KiB arrive and become 20 MiB.
        self::assertSame('answer with 20971520 bytes', $refusal('/compressed', new PublicFetchLimits(20_971_520)));
        self::assertSame('Public Fetch: the answer is larger than 20971519 bytes', $refusal('/compressed', new PublicFetchLimits(20_971_519)));
        self::assertSame('Public Fetch: the answer is larger than 10485760 bytes', $refusal('/compressed', new PublicFetchLimits()));
        // This answer needs 0.6 seconds.
        self::assertSame('answer with 17 bytes', $refusal('/slow', new PublicFetchLimits()));
        self::assertSame('Public Fetch takes longer than 0.4 seconds', $refusal('/slow', new PublicFetchLimits(seconds: 0.4)));
        $packed = 'Public Fetch: the answer is compressed more than once';
        self::assertSame($packed, $refusal('/nested', new PublicFetchLimits()));
        // The transport of enforce mode reads each header line itself. The other modes have only what Guzzle makes of them:
        // it lost the lines before 7.17.4 and 8.6.4, and refuses such an answer since then.
        try {
            $hidden = $refusal('/hidden-codings', new PublicFetchLimits());
        } catch (GuzzleException) {
            $hidden = 'refused by Guzzle';
        }
        $guzzle = (string) InstalledVersions::getVersion('guzzlehttp/guzzle');
        $loses  = version_compare($guzzle, version_compare($guzzle, '8', '<') ? '7.17.4' : '8.6.4', '<');
        self::assertSame($mode === 'enforce' ? $packed : ($loses ? 'answer with 4 bytes' : 'refused by Guzzle'), $hidden);
        self::assertSame($mode === 'enforce' ? 'answer with 4 bytes' : $packed, $refusal('/forwarded-coding', new PublicFetchLimits()));
        foreach (['/trailers/5', '/names/1900'] as $path) {
            self::assertSame('answer with 4 bytes', $refusal($path, new PublicFetchLimits()), $path);
        }
        // Only the transport of enforce mode counts the header lines. The other modes leave the request to Guzzle and libcurl.
        foreach (['/long-headers', '/trailers/270'] as $path) {
            self::assertSame($mode === 'enforce' ? 'Public Fetch: the headers of the answer are larger than 262144 bytes' : 'answer with 4 bytes', $refusal($path, new PublicFetchLimits()), $path);
        }
        if ($mode === 'enforce') {
            self::assertSame('Public Fetch: the answer has more than 2000 header lines', $refusal('/names/20000', new PublicFetchLimits()));
        }
    }

    /** Guzzle before 7.17.3 and 8.6.3 repeats a request on its own when the server broke off its answer within a header line. */
    #[DataProvider('modes')]
    public function testAnAnswerThatBreaksOffDoesNotRepeatAPublicFetch(string $mode): void
    {
        [$factory] = $this->fixture(['mode' => $mode]);
        $requests  = fn (): int => $this->counters()['public-a']['paths']['/cut'] ?? 0;
        $before    = $requests();
        try {
            $factory->publicFetch()->fetch(new Uri('http://203.0.115.100:8090/cut'));
            self::fail('An answer without its headers was accepted');
        } catch (ClientExceptionInterface $failure) {
            self::assertNotInstanceOf(PublicFetchLimitException::class, $failure);
            self::assertNotInstanceOf(OutboundPolicyExceptionInterface::class, $failure);
        }
        self::assertSame(1, $requests() - $before);
    }

    /** The documented example relies on this: one catch for the policy, one for everything else. */
    public function testFailuresOfAPublicFetchAreClientExceptionsButNoRefusals(): void
    {
        [$factory] = $this->fixture();
        foreach ([
            ':9/'         => ConnectException::class,
            ':8090/loop'  => TooManyRedirectsException::class,
            ':8090/reset' => GuzzleException::class,
            ':8090/cut'   => GuzzleException::class,
        ] as $target => $class) {
            try {
                $factory->publicFetch()->fetch(new Uri('http://203.0.115.100' . $target));
                self::fail($target . ' has to fail');
            } catch (ClientExceptionInterface $failure) {
                self::assertInstanceOf($class, $failure, $target);
                self::assertNotInstanceOf(OutboundPolicyExceptionInterface::class, $failure, $target);
                self::assertNotInstanceOf(PublicFetchLimitException::class, $failure, $target);
            }
        }
    }

    /** @return iterable<string,array{string}> */
    public static function modes(): iterable
    {
        yield 'enforce' => ['enforce'];
        yield 'observe' => ['observe'];
        yield 'disabled' => ['disabled'];
    }

    public function testTlsHostSniCustomCaAndMutualTls(): void
    {
        [$factory] = $this->fixture();
        $binding   = $factory->createTransport();
        $cert      = __DIR__ . '/certificates/';
        $response  = $binding->client->request('GET', 'https://guard.test:8443/echo', ['verify' => $cert . 'ca.crt']);
        $echo      = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('guard.test:8443', $echo['host']);
        $response = $binding->client->request(
            'GET',
            'https://guard.test:8444/echo',
            ['verify' => $cert . 'ca.crt', 'cert' => $cert . 'client.crt', 'ssl_key' => $cert . 'client.key'],
        );
        self::assertSame(200, $response->getStatusCode());
        $stats = $this->counters()['public-a'];
        self::assertContains('guard.test', $stats['sni']);
        self::assertNotEmpty($stats['clients']);
    }

    public function testActiveCancellationAndCallbackErrorReleaseTransport(): void
    {
        [$factory] = $this->fixture();
        $binding   = $factory->createTransport();
        $headers   = false;
        $path      = '/slow/cancellation-' . bin2hex(random_bytes(8));
        $pending   = $binding->client->requestAsync(
            'GET',
            'http://guard.test:8090' . $path,
            [
                'on_headers' => static function () use (&$headers): void {
                    $headers = true;
                },
            ],
        );
        $deadline = hrtime(true) + 2000000000;
        while (!$headers && hrtime(true) < $deadline) {
            $binding->driver->tick();
        }
        self::assertTrue($headers);
        $identity = $this->connectionForPath($path);
        self::assertArrayHasKey($identity, $this->counters()['public-a']['connections']);
        $pending->cancel();
        $binding->driver->tick();
        self::assertSame(0, $binding->driver->counters()['active']);
        $this->assertConnectionClosed($identity, $path);

        $path = '/echo/callback-' . bin2hex(random_bytes(8));
        try {
            $binding->client->request(
                'GET',
                'http://guard.test:8090' . $path,
                [
                    'on_headers' => static function (): void {
                        throw new RuntimeException('synthetic-callback');
                    },
                ],
            );
            self::fail('Callback error ignored');
        } catch (Throwable $error) {
            self::assertStringContainsString(
                'synthetic-callback',
                $error->getMessage() . ($error->getPrevious()?->getMessage() ?? ''),
            );
        }
        self::assertSame(0, $binding->driver->counters()['active']);
        $this->assertConnectionClosed($this->connectionForPath($path), $path);
    }

    /** Guzzle repeats such a request itself, which one decision does not permit. The policy allows the server, so it is no refusal. */
    public function testAnAnswerThatBreaksOffIsAFailureOfTheServer(): void
    {
        $reporter = new class implements DecisionReporterInterface {
            /** @var list<string> */
            public array $decisions = [];

            public function report(DecisionEvent $event): void
            {
                $this->decisions[] = $event->decision;
            }
        };
        [$factory] = $this->fixture(reporter: $reporter);
        $client    = $factory->createTransport()->client;
        $requests  = fn (): int => $this->counters()['public-a']['paths']['/cut'] ?? 0;
        foreach (['GET' => null, 'POST' => 'order'] as $method => $body) {
            $before = $requests();
            try {
                $client->request($method, 'http://guard.test:8090/cut', ['body' => $body]);
                self::fail('An answer without its headers was accepted');
            } catch (GuzzleException $failure) {
                self::assertNotInstanceOf(PolicyException::class, $failure);
                // Guzzle itself writes of three attempts here and blames the body of the request.
                self::assertStringStartsWith('cURL error 0: The connection closed before a complete response header block was received (', $failure->getMessage());
            }
            self::assertSame(1, $requests() - $before, $method);
        }
        self::assertSame(['allow', 'allow'], $reporter->decisions);
    }

    public function testParallelSameAuthorityPlansCannotContaminate(): void
    {
        $resolver                        = new TransportResolver();
        $resolver->answers['guard.test'] = [['203.0.115.100'], ['203.0.115.101'], ['203.0.115.100'], ['203.0.115.101']];
        [$factory]                       = $this->fixture([], $resolver);
        $binding                         = $factory->createTransport();
        $before                          = $this->counters();
        $pending                         = [];
        for ($i = 0; $i < 4; ++$i) {
            $pending[] = $binding->client->requestAsync('GET', 'http://guard.test:8090/slow');
        }
        $deadline = microtime(true) + 4;
        do {
            $binding->driver->tick();
            $waiting = array_filter($pending, static fn ($p) => $p->getState() === PromiseInterface::PENDING);
        } while ($waiting !== [] && microtime(true) < $deadline);
        foreach ($pending as $p) {
            self::assertSame(200, $p->wait()->getStatusCode());
        }
        $after = $this->counters();
        self::assertSame($before['public-a']['requests'] + 2, $after['public-a']['requests']);
        self::assertSame($before['public-b']['requests'] + 2, $after['public-b']['requests']);
        self::assertSame(4, $binding->driver->counters()['nativeConstructed']);
        self::assertSame(4, $binding->driver->counters()['peak']);
        self::assertSame(0, $binding->driver->counters()['active']);
    }

    /** An ordinary client resolves names in the background. Here the lookup of the second request blocks the process. */
    public function testASlowLookupDoesNotUseUpTheTimeoutOfTheRequestBeforeIt(): void
    {
        $resolver                        = new TransportResolver();
        $resolver->answers['other.test'] = [['203.0.115.101']];
        $resolver->after                 = static function () use ($resolver): void {
            if ($resolver->calls === 2) {
                usleep(1_200_000);
            }
        };
        [$factory] = $this->fixture([], $resolver);
        $binding   = $factory->createTransport();
        $first     = $binding->client->requestAsync('GET', 'http://guard.test:8090/slow?first', ['timeout' => 1.0]);
        $second    = $binding->client->requestAsync('GET', 'http://other.test:8090/echo?second');
        self::assertSame('first-middle-last', (string) $first->wait()->getBody());
        self::assertSame(200, $second->wait()->getStatusCode());
        self::assertSame(2, $resolver->calls);
    }

    /**
     * TYPO3 builds a client for every use, and all of them share one pair of handlers. The first client starts a request,
     * and an exception in its caller drops the promise. The second client belongs to other code.
     */
    public function testARequestWhosePromiseWasDroppedIsNotSentByAnotherClientWithTheSameHandlers(): void
    {
        [$factory] = $this->fixture();
        $pair      = $factory->middlewarePair();
        $client    = static function () use ($pair): Client {
            $stack = HandlerStack::create();
            $stack->push($pair->boundary, 'nr/http-guard-boundary');
            $stack->push($pair->terminal, 'nr/http-guard-terminal');

            return new Client(['handler' => $stack]);
        };
        $before = $this->counters();
        $client()->requestAsync('POST', 'http://guard.test:8090/echo?dropped', ['body' => 'synthetic-order']);
        self::assertSame(200, $client()->request('GET', 'http://guard.test:8090/echo?next')->getStatusCode());
        $after = $this->counters();
        self::assertSame($before['public-a']['tcp'] + 1, $after['public-a']['tcp']);
        self::assertSame($before['public-a']['requests'] + 1, $after['public-a']['requests']);
    }

    /** Guzzle 8 logs in with a request of its own and hands the sink of the caller on under an internal name. */
    public function testADigestLoginWritesTheFinalResponseToTheSinkOfTheCaller(): void
    {
        [$factory] = $this->fixture();
        $binding   = $factory->createTransport();
        $sink      = tempnam(sys_get_temp_dir(), 'nr-http-guard-');
        try {
            $response = $binding->client->request('GET', 'http://guard.test:8090/digest', ['auth' => ['synthetic-user', 'synthetic-password', 'digest'], 'sink' => $sink]);
            self::assertSame(200, $response->getStatusCode());
            $answer = json_decode((string) file_get_contents($sink), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('/digest', $answer['path']);
            self::assertStringContainsString('uri="/digest"', $answer['headers']['Authorization']);
        } finally {
            // Delete exactly the file this test created with tempnam; no response controls its path.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            unlink($sink);
        }
    }

    public function testEveryMultiplexValueThatNeedsNoSecondRequestCanBeSent(): void
    {
        [$factory] = $this->fixture();
        $client    = $factory->createTransport()->client;
        foreach (['none', 'eager', 'wait'] as $value) {
            self::assertSame(200, $client->request('GET', 'http://guard.test:8090/echo', ['multiplex' => $value])->getStatusCode(), $value);
        }
    }

    public function testNestedGuardedRequestDuringResolutionSendsEachRequestExactlyOnce(): void
    {
        $resolver                        = new TransportResolver();
        $resolver->answers['other.test'] = [['203.0.115.101']];
        [$factory]                       = $this->fixture([], $resolver);
        $binding                         = $factory->createTransport();
        $nested                          = null;
        $resolver->after                 = static function () use ($binding, $resolver, &$nested): void {
            // Only the resolution of the outer request sends the nested request through the same client.
            $resolver->after = null;
            $nested          = $binding->client->request('GET', 'http://other.test:8090/echo?nested');
        };
        $before   = $this->counters();
        $response = $binding->client->request('POST', 'http://guard.test:8090/slow?outer', ['body' => 'synthetic-order']);
        $after    = $this->counters();
        self::assertSame('first-middle-last', (string) $response->getBody());
        self::assertInstanceOf(ResponseInterface::class, $nested);
        self::assertSame('public-b', json_decode((string) $nested->getBody(), true, 512, JSON_THROW_ON_ERROR)['label']);
        foreach (['public-a', 'public-b'] as $label) {
            self::assertSame($before[$label]['tcp'] + 1, $after[$label]['tcp'], $label . ' TCP connections');
            self::assertSame($before[$label]['requests'] + 1, $after[$label]['requests'], $label . ' HTTP requests');
        }
        self::assertSame(2, $resolver->calls);
        self::assertSame(2, $binding->driver->counters()['nativeConstructed']);
        self::assertSame(0, $binding->driver->counters()['active']);
    }

    public function testPromiseCallbackCanAwaitAnotherPendingTransferOfTheSameClient(): void
    {
        [$factory] = $this->fixture();
        $binding   = $factory->createTransport();
        $before    = $this->counters();
        $first     = $binding->client->requestAsync('GET', 'http://guard.test:8090/echo?first');
        $second    = $binding->client->requestAsync('GET', 'http://guard.test:8090/slow?second');
        // The native handler of one transfer runs the promise callbacks of every transfer.
        $combined = $first->then(static fn (): mixed => $second->wait());
        $response = $combined->wait();
        self::assertInstanceOf(ResponseInterface::class, $response);
        self::assertSame('first-middle-last', (string) $response->getBody());
        $after = $this->counters();
        self::assertSame($before['public-a']['requests'] + 2, $after['public-a']['requests']);
        self::assertSame(2, $binding->driver->counters()['nativeConstructed']);
        self::assertSame(0, $binding->driver->counters()['active']);
    }

    public function testPendingTransferIsDrivenWhileAPromiseCallbackSendsSynchronousRequests(): void
    {
        [$factory] = $this->fixture();
        $binding   = $factory->createTransport();
        $first     = $binding->client->requestAsync('GET', 'http://guard.test:8090/echo?first');
        $second    = $binding->client->requestAsync('GET', 'http://guard.test:8090/slow?second');
        $state     = $first
            ->then(
                static function () use ($binding, $second): string {
                    // Each nested request starts after the pending one and takes as long on the server.
                    $binding->client->request('GET', 'http://guard.test:8090/slow?nested-1');
                    $binding->client->request('GET', 'http://guard.test:8090/slow?nested-2');

                    return $second->getState();
                },
            )
            ->wait();
        self::assertSame(PromiseInterface::FULFILLED, $state, 'The pending transfer completed while the nested requests were awaited');
        self::assertSame('first-middle-last', (string) $second->wait()->getBody());
        self::assertSame(4, $binding->driver->counters()['nativeConstructed']);
        self::assertSame(0, $binding->driver->counters()['active']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAwaitFromAnOwnNativeCallbackFailsAndStopsTheTransfer(): void
    {
        // A regression would spin. The CPU limit then fails this test alone, in a process of its own.
        set_time_limit(5);
        try {
            foreach (['on_headers', 'progress', 'on_stats'] as $callback) {
                [$factory] = $this->fixture();
                $binding   = $factory->createTransport();
                $promise   = null;
                $caught    = null;
                $received  = 0;
                $completed = 0;
                $await     = static function () use (&$promise, &$caught): void {
                    if ($caught !== null) {
                        return;
                    }
                    try {
                        $promise->wait();
                    } catch (LogicException $error) {
                        $caught = $error;
                    }
                };
                // /slow sends its headers and the first 6 of its 17 bytes at once, the rest 0.3 s and 0.6 s later.
                $promise = $binding->client->requestAsync(
                    'GET',
                    'http://guard.test:8090/' . ($callback === 'on_stats' ? 'echo' : 'slow') . '?await-' . $callback,
                    [
                        'on_headers' => static function () use ($callback, $await): void {
                            if ($callback === 'on_headers') {
                                $await();
                            }
                        },
                        'progress' => static function (int $total, int $downloaded) use ($callback, $await, &$received): void {
                            $received = max($received, $downloaded);
                            if ($callback === 'progress' && $downloaded > 0) {
                                $await();
                            }
                        },
                        'on_stats' => static function () use ($callback, $await, &$completed): void {
                            ++$completed;
                            if ($callback === 'on_stats') {
                                $await();
                            }
                        },
                    ],
                );
                $deadline = hrtime(true) + 2000000000;
                while ($caught === null && hrtime(true) < $deadline) {
                    $binding->driver->tick();
                }
                self::assertInstanceOf(LogicException::class, $caught, $callback);
                self::assertSame('A transfer cannot be awaited while it is being prepared or one of its callbacks is running', $caught->getMessage());
                // A transfer that was not stopped runs on to its end within the deadline.
                while ($binding->driver->counters()['active'] > 0 && hrtime(true) < $deadline) {
                    $binding->driver->tick();
                }
                if ($callback !== 'on_stats') {
                    self::assertLessThan(17, $received, $callback . ': the stopped transfer received the rest of its body');
                    self::assertSame(0, $completed, $callback . ': the stopped transfer completed');
                }
                try {
                    $promise->wait();
                    self::fail('A transfer that was awaited from ' . $callback . ' completed');
                } catch (LogicException $error) {
                    self::assertSame($caught, $error, $callback);
                }
                self::assertSame(1, $binding->driver->counters()['nativeConstructed'], $callback);
                self::assertSame(0, $binding->driver->counters()['active'], $callback);
            }
        } finally {
            set_time_limit(0);
        }
    }

    public function testNestedRequestFromACallbackDuringCancellationLeavesTheReleaseToTheCancellation(): void
    {
        [$factory]  = $this->fixture();
        $binding    = $factory->createTransport();
        $headers    = false;
        $cancelling = false;
        $seen       = [];
        $pending    = $binding->client->requestAsync(
            'GET',
            'http://guard.test:8090/slow?cancelled',
            [
                'on_headers' => static function () use (&$headers): void {
                    $headers = true;
                },
                'progress' => static function () use ($binding, &$cancelling, &$seen): void {
                    if (!$cancelling || $seen !== []) {
                        return;
                    }
                    // libcurl reports progress once more while it removes a connected transfer.
                    $seen[] = 'entered';
                    $binding->client->request('GET', 'http://guard.test:8090/echo?nested');
                    $seen[] = $binding->driver->counters()['active'];
                },
            ],
        );
        $deadline = hrtime(true) + 2000000000;
        while (!$headers && hrtime(true) < $deadline) {
            $binding->driver->tick();
        }
        self::assertTrue($headers);
        $cancelling = true;
        $pending->cancel();
        $cancelling = false;
        if ($seen === []) {
            self::markTestSkipped('This libcurl build reported no progress while it removed the transfer');
        }
        self::assertSame(['entered', 1], $seen, 'The cancelled transfer stays registered until its cancellation returns');
        self::assertSame(PromiseInterface::REJECTED, $pending->getState());
        self::assertSame(2, $binding->driver->counters()['nativeConstructed']);
        self::assertSame(0, $binding->driver->counters()['active']);
    }

    public function testPolicyFailureCannotBeRetriedEvenByIndiscriminateMiddleware(): void
    {
        $resolver                        = new TransportResolver();
        $resolver->answers['guard.test'] = [['203.0.115.100', '10.23.4.12'], ['203.0.115.100']];
        $retry                           = Middleware::retry(
            static fn (int $retries, $request, $response, $error): bool => $retries === 0 && $error !== null,
            static fn (): int => 0,
        );
        [$factory] = $this->fixture([], $resolver, new TransportStackProvider([$retry]));
        $binding   = $factory->createTransport();
        $before    = $this->counters();
        try {
            $binding->client->request('GET', 'http://guard.test:8090/echo');
            self::fail('A denied attempt was retried into success');
        } catch (PolicyException) {
        }
        self::assertSame(1, $resolver->calls);
        self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
        $after = $this->counters();
        foreach ($before as $label => $stats) {
            self::assertSame($stats['tcp'], $after[$label]['tcp']);
            self::assertSame($stats['requests'], $after[$label]['requests']);
        }
    }

    public function testApprovedMultiAddressPinAndFailedPinNeverUseSecondResolver(): void
    {
        $resolver                        = new TransportResolver();
        $resolver->answers['guard.test'] = [['203.0.115.1', '203.0.115.100'], ['10.23.4.12']];
        [$factory]                       = $this->fixture([], $resolver);
        $binding                         = $factory->createTransport(['connect_timeout' => 0.3, 'timeout' => 1]);
        $before                          = $this->counters();
        $response                        = $binding->client->request('GET', 'http://guard.test:8090/echo');
        $echo                            = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('public-a', $echo['label']);
        self::assertSame(1, $resolver->calls);
        self::assertSame(1, $binding->driver->counters()['nativeConstructed']);
        $after = $this->counters();
        self::assertSame($before['public-a']['requests'] + 1, $after['public-a']['requests']);
        self::assertSame($before['private']['tcp'], $after['private']['tcp']);
        $resolver                        = new TransportResolver();
        $resolver->answers['guard.test'] = [['203.0.115.1'], ['10.23.4.12']];
        [$factory]                       = $this->fixture([], $resolver);
        $binding                         = $factory->createTransport(['connect_timeout' => 0.1, 'timeout' => 0.2]);
        $before                          = $this->counters();
        try {
            $binding->client->request('GET', 'http://guard.test:8090/echo');
            self::fail('Failed pin fell back');
        } catch (ConnectException) {
        }
        self::assertSame(1, $resolver->calls);
        $this->assertNoContact($before, $this->counters());
        self::assertSame(0, $binding->driver->counters()['active']);
    }

    public function testEveryDeniedAddressCorpusBoundaryHasZeroNativeAndWireContact(): void
    {
        [$factory] = $this->fixture();
        $binding   = $factory->createTransport();
        $before    = $this->counters();
        $corpus    = json_decode(
            file_get_contents(
                dirname(__DIR__, 3) . '/Resources/Private/HttpGuard/data/security-corpus/address-cases.json',
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $tested = 0;
        foreach ($corpus['cases'] as $case) {
            if ($case['expected']['public_decision'] !== 'deny') {
                continue;
            }
            $ip  = $case['input']['address'];
            $uri = 'http://' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':8090/echo';
            try {
                $binding->client->request('GET', $uri);
                self::fail('Denied literal accepted: ' . $case['id']);
            } catch (PolicyException $error) {
                self::assertSame('address_forbidden', $error->reasonCode(), $case['id']);
            }
            ++$tested;
        }
        self::assertGreaterThan(150, $tested);
        self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
        $this->assertNoContact($before, $this->counters());
    }

    public function testRawRoutingSharingProxyAndStreamOptionsFailBeforeContact(): void
    {
        [$factory] = $this->fixture();
        $binding   = $factory->createTransport();
        $raw       = [
            CURLOPT_RESOLVE,
            CURLOPT_CONNECT_TO,
            CURLOPT_URL,
            CURLOPT_SHARE,
            CURLOPT_UNIX_SOCKET_PATH,
            CURLOPT_FOLLOWLOCATION,
            CURLOPT_ALTSVC,
            CURLOPT_ALTSVC_CTRL,
            CURLOPT_HSTS,
            CURLOPT_HSTS_CTRL,
            CURLOPT_HTTP_VERSION,
            CURLOPT_PROXY,
        ];
        foreach ($raw as $option) {
            $this->zeroContact(
                fn () => $binding->client->request('GET', 'http://guard.test:8090/echo', ['curl' => [$option => 'synthetic']]),
                'option_forbidden',
            );
        }
        foreach ([
            ['stream' => true],
            ['stream_context' => []],
            ['transport_sharing' => 'persistent'],
            ['unknown-route' => 'synthetic'],
        ] as $options) {
            $this->zeroContact(
                fn () => $binding->client->request('GET', 'http://guard.test:8090/echo', $options),
                'option_forbidden',
            );
        }
        /**
         * Fixed synthetic proxy addresses must be rejected with zero socket contact.
         *
         * @SuppressWarnings("php:S5332")
         */
        foreach (['http://203.0.115.101:8090', 'https://203.0.115.101:8443', 'socks5://203.0.115.101:8090'] as $proxy) {
            $this->zeroContact(
                fn () => $binding->client->request('GET', 'http://guard.test:8090/echo', ['proxy' => $proxy]),
                'proxy_unsupported',
            );
        }
        foreach (['HTTP_PROXY', 'hTtP_pRoXy', 'https_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'] as $name) {
            putenv($name . '=synthetic');
            try {
                $this->zeroContact(
                    fn () => $binding->client->request('GET', 'http://guard.test:8090/echo', ['proxy' => '']),
                    'proxy_unsupported',
                );
            } finally {
                putenv($name);
            }
        }
        self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
    }

    public function testProxyActivatedDuringPreparationCannotCauseSilentDirectBypass(): void
    {
        $resolver        = new TransportResolver();
        $resolver->after = static function (): void {
            putenv('HTTP_PROXY=http://203.0.115.101:8090');
        };
        [$factory] = $this->fixture([], $resolver);
        $binding   = $factory->createTransport();
        try {
            $this->zeroContact(
                fn () => $binding->client->request('GET', 'http://guard.test:8090/echo'),
                'proxy_unsupported',
            );
        } finally {
            putenv('HTTP_PROXY');
        }
        self::assertSame(0, $binding->driver->counters()['active']);
    }

    public function testParallelScopesAndLongLivedWorkerNeverInheritEndpointGrant(): void
    {
        $resolver                        = new TransportResolver();
        $resolver->answers['guard.test'] = [['203.0.115.100'], ['10.23.4.12'], ['10.23.4.12']];
        $config                          = $this->endpoint(['endpoints' => ['erp' => ['origin' => 'http://guard.test:8090', 'methods' => ['POST']]]]);
        [$factory]                       = $this->fixture($config, $resolver);
        $public                          = $factory->createTransport();
        $internal                        = $factory->createTransport([], 'erp');
        $before                          = $this->counters();
        $a                               = $public->client->requestAsync('GET', 'http://guard.test:8090/echo');
        $b                               = $internal->client->requestAsync('POST', 'http://guard.test:8090/echo');
        $deadline                        = microtime(true) + 2;
        do {
            $public->driver->tick();
            $internal->driver->tick();
        } while (($a->getState() === PromiseInterface::PENDING || $b->getState() === PromiseInterface::PENDING) && microtime(true) < $deadline);
        self::assertSame(
            'public-a',
            json_decode((string) $a->wait()->getBody(), true, 512, JSON_THROW_ON_ERROR)['label'],
        );
        self::assertSame(
            'private',
            json_decode((string) $b->wait()->getBody(), true, 512, JSON_THROW_ON_ERROR)['label'],
        );
        $after = $this->counters();
        self::assertSame($before['public-a']['requests'] + 1, $after['public-a']['requests']);
        self::assertSame($before['private']['requests'] + 1, $after['private']['requests']);
        $this->zeroContact(fn () => $public->client->request('GET', 'http://guard.test:8090/echo'), 'address_forbidden');
        self::assertSame(1, $public->driver->counters()['nativeConstructed']);
        self::assertSame(1, $internal->driver->counters()['nativeConstructed']);
    }

    public function testRedirectMethodsLimitsDowngradeAndNoFollowRemainBound(): void
    {
        $resolver                      = new TransportResolver();
        $resolver->answers['erp.test'] = [['10.23.4.12']];
        $config                        = $this->endpoint(['endpoints' => ['erp' => ['redirects' => 'same-origin']]]);
        [$factory]                     = $this->fixture($config, $resolver);
        $binding                       = $factory->createTransport([], 'erp');
        $before                        = $this->counters();
        try {
            $binding->client->request('POST', 'http://erp.test:8090/redirect-post-get', ['body' => 'synthetic-secret']);
            self::fail('POST-only profile permitted GET redirect');
        } catch (PolicyException $error) {
            self::assertSame('endpoint_mismatch', $error->reasonCode());
        }
        $after = $this->counters();
        self::assertSame($before['private']['requests'] + 1, $after['private']['requests']);
        [$factory] = $this->fixture(['redirects' => ['max' => 2]]);
        $binding   = $factory->createTransport();
        $this->zeroContact(
            fn () => $binding->client->request('GET', 'http://guard.test:8090/loop', ['allow_redirects' => ['max' => 3]]),
            'redirect_forbidden',
        );
        $before = $this->counters();
        try {
            $binding->client->request('GET', 'http://guard.test:8090/loop', ['allow_redirects' => ['max' => 1]]);
            self::fail('Loop accepted');
        } catch (TooManyRedirectsException) {
        }
        $after = $this->counters();
        self::assertSame($before['public-a']['requests'] + 2, $after['public-a']['requests']);
        $cert   = __DIR__ . '/certificates/ca.crt';
        $before = $this->counters();
        try {
            $binding->client->request('GET', 'https://guard.test:8443/redirect-downgrade', ['verify' => $cert]);
            self::fail('Downgrade accepted');
        } catch (PolicyException $error) {
            self::assertSame('redirect_forbidden', $error->reasonCode());
        }
        $after = $this->counters();
        self::assertSame($before['public-a']['requests'] + 1, $after['public-a']['requests']);
        self::assertSame(
            302,
            $binding->client
                ->request('GET', 'http://guard.test:8090/redirect-cross', ['allow_redirects' => false])
                ->getStatusCode(),
        );
    }

    public function testLocationOnAnyRedirectStatusTheInstalledGuzzleFollowsCannotLeaveTheOrigin(): void
    {
        $follows = \GuzzleHttp\ClientInterface::MAJOR_VERSION === 7;
        $cert    = __DIR__ . '/certificates/ca.crt';
        foreach ([300, 304, 305, 306, 399] as $status) {
            foreach (['cross' => 'http://guard.test:8090', 'downgrade' => 'https://guard.test:8443'] as $target => $origin) {
                $resolver                        = new TransportResolver();
                $resolver->answers['other.test'] = [['203.0.115.101']];
                [$factory]                       = $this->fixture([], $resolver);
                $binding                         = $factory->createTransport();
                $before                          = $this->counters();
                $url                             = $origin . '/redirect-status/' . $status . '/' . $target;
                try {
                    $response = $binding->client->request(
                        'POST',
                        $url,
                        ['verify' => $cert, 'headers' => ['X-Api-Key' => 'synthetic-credential'], 'body' => 'synthetic-order'],
                    );
                    self::assertFalse($follows, 'Guzzle 7 follows ' . $status . ' with Location');
                    self::assertSame($status, $response->getStatusCode());
                } catch (PolicyException $error) {
                    self::assertTrue($follows, 'Guzzle 8 returns ' . $status . ' without following it');
                    self::assertSame('redirect_forbidden', $error->reasonCode());
                }
                $after = $this->counters();
                self::assertSame($before['public-a']['requests'] + 1, $after['public-a']['requests'], $url);
                self::assertSame($before['public-b']['requests'], $after['public-b']['requests'], $url);
                self::assertSame(1, $resolver->calls, $url);
            }
            [$factory] = $this->fixture();
            $binding   = $factory->createTransport();
            $before    = $this->counters();
            $response  = $binding->client->request('GET', 'http://guard.test:8090/redirect-status/' . $status . '/same');
            self::assertSame($follows ? 200 : $status, $response->getStatusCode());
            self::assertSame($before['public-a']['requests'] + ($follows ? 2 : 1), $this->counters()['public-a']['requests']);
        }
    }

    public function testCancellationDuringResolverAndBodyReadStopsFirstNativeContact(): void
    {
        foreach (['dns', 'body'] as $stage) {
            $resolver  = new TransportResolver();
            [$factory] = $this->fixture([], $resolver);
            $binding   = $factory->createTransport();
            $pending   = null;
            $cancel    = static function () use (&$pending): void {
                $pending->cancel();
            };
            if ($stage === 'dns') {
                $resolver->after = $cancel;
                $body            = 'synthetic';
            } else {
                $body = new PreparationStream(Utils::streamFor('synthetic'), $cancel);
            }
            $before  = $this->counters();
            $pending = $binding->client->sendAsync(new Request('POST', 'http://guard.test:8090/echo', [], $body));
            $binding->driver->tick();
            self::assertSame(PromiseInterface::REJECTED, $pending->getState());
            self::assertSame(0, $binding->driver->counters()['active']);
            $this->assertNoContact($before, $this->counters());
        }
    }

    public function testObserveAndDisabledDelegateOriginalRequestAndOptions(): void
    {
        foreach (['observe', 'disabled'] as $mode) {
            $calls = [];
            $leaf  = static function (RequestInterface $request, array $options) use (&$calls) {
                $calls[] = [$request, $options];

                return Create::promiseFor(new Response(201));
            };
            $provider  = new TransportStackProvider([], ['verify' => false, 'timeout' => 0, 'idn_conversion' => true], $leaf);
            [$factory] = $this->fixture(['mode' => $mode], null, $provider);
            $binding   = $factory->createTransport();
            /**
             * The recording leaf returns a synthetic response without opening a socket.
             *
             * @SuppressWarnings("php:S5332")
             */
            $request  = new Request('POST', 'http://10.23.4.12:8090/echo', ['X-Test' => 'synthetic'], 'body');
            $response = $binding->client->send(
                $request,
                [
                    'stream'             => true,
                    'delay'              => 7,
                    'curl'               => [CURLOPT_FOLLOWLOCATION => true],
                    'opaque-user-option' => 'kept',
                    'allow_redirects'    => false,
                ],
            );
            self::assertSame(201, $response->getStatusCode());
            self::assertCount(1, $calls);
            self::assertSame($request->getUri()->getHost(), $calls[0][0]->getUri()->getHost());
            self::assertSame('kept', $calls[0][1]['opaque-user-option']);
            self::assertTrue($calls[0][1]['stream']);
            self::assertSame(7, $calls[0][1]['delay']);
            self::assertTrue($calls[0][1]['curl'][CURLOPT_FOLLOWLOCATION]);
            self::assertTrue($calls[0][1]['idn_conversion']);
            self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
        }
    }

    public function testMalformedPlanPinIsRejectedBeforeContact(): void
    {
        [$factory, , , $registry] = $this->fixture();
        $before                   = $this->counters();
        $target                   = (new TargetNormalizer())->normalize(new Request('GET', 'http://guard.test:8090/echo'));
        $context                  = $registry->newContext();
        $plan                     = new \Netresearch\HttpGuard\ConnectionPlan(
            $target,
            'GET',
            ['203.0.115.100,10.23.4.12'],
            null,
            $context->policyRevision,
            'synthetic',
            new DateTimeImmutable('2026-10-08T00:00:00Z'),
        );
        $pin = new ReflectionMethod(\Netresearch\HttpGuard\Transport\TransferLease::class, 'pin');
        try {
            $pin->invoke(null, $plan);
            self::fail('Malformed pin accepted');
        } catch (PolicyException $error) {
            self::assertSame('resolution_unverified', $error->reasonCode());
        }
        $this->assertNoContact($before, $this->counters());
    }

    public function testHostHeaderMismatchAndBothMixedAddressFamiliesHaveZeroContact(): void
    {
        [$factory] = $this->fixture();
        foreach (['other.test:8090', 'guard.test:8092'] as $host) {
            $this->zeroContact(
                fn () => (new Psr18Client($factory->createTransport()))
                    ->sendRequest(new Request('GET', 'http://guard.test:8090/echo', ['Host' => $host])),
                'authority_mismatch',
            );
        }
        foreach ([['203.0.115.100', 'fd42::12'], ['2600:7e00:6775:6172::100', '10.23.4.12']] as $ips) {
            $resolver                        = new TransportResolver();
            $resolver->answers['guard.test'] = [$ips];
            [$factory]                       = $this->fixture([], $resolver);
            $binding                         = $factory->createTransport();
            $this->zeroContact(
                fn () => $binding->client->request(
                    'GET',
                    'http://guard.test:8090/echo',
                    ['force_ip_resolve' => str_contains($ips[0], ':') ? 'v6' : 'v4'],
                ),
                'address_forbidden',
            );
            self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
        }
    }

    /**
     * The system resolver knows this name as the private target. libcurl asks it when a pin holds no address
     * of the family it is told to use, so the guard has to refuse before a native handle exists.
     */
    public function testAForcedFamilyWithoutAnApprovedAddressNeverReachesTheSystemResolver(): void
    {
        self::assertSame(['10.23.4.12'], gethostbynamel('nss-only-guard.test'), 'Execute with Docker --add-host=nss-only-guard.test:10.23.4.12');
        $resolver                                 = new TransportResolver();
        $resolver->answers['nss-only-guard.test'] = [['2600:7e00:6775:6172::100']];
        [$factory]                                = $this->fixture([], $resolver);
        foreach ([[['force_ip_resolve' => 'v4'], []], [[], ['force_ip_resolve' => 'v4']]] as [$defaults, $options]) {
            $binding = $factory->createTransport($defaults);
            $this->zeroContact(
                fn () => $binding->client->request('POST', 'http://nss-only-guard.test:8090/echo', $options + ['body' => 'secret']),
                'resolution_unverified',
            );
            self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
        }
    }

    public function testNativeIpv6MappedAndCompleteDualStackFallbackPins(): void
    {
        foreach ([
            ['2600:7e00:6775:6172::100'],
            ['2600:7e00:6775:6172::1', '2600:7e00:6775:6172::100'],
            ['203.0.115.1', '2600:7e00:6775:6172::100'],
            ['2600:7e00:6775:6172::1', '203.0.115.100'],
        ] as $addresses) {
            $resolver                        = new TransportResolver();
            $resolver->answers['guard.test'] = [$addresses, ['10.23.4.12']];
            [$factory]                       = $this->fixture([], $resolver);
            $binding                         = $factory->createTransport(['connect_timeout' => 0.3, 'timeout' => 1]);
            $before                          = $this->counters();
            $response                        = $binding->client->request('GET', 'http://guard.test:8090/echo');
            $echo                            = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('public-a', $echo['label']);
            self::assertSame('guard.test:8090', $echo['host']);
            self::assertSame(1, $resolver->calls);
            $after = $this->counters();
            self::assertSame($before['public-a']['requests'] + 1, $after['public-a']['requests']);
            self::assertSame($before['private']['tcp'], $after['private']['tcp']);
        }
        [$factory] = $this->fixture();
        $binding   = $factory->createTransport();
        /**
         * Credential-free HTTP on our isolated witness proves IPv4-mapped pinning.
         *
         * @SuppressWarnings("php:S5332")
         */
        $response = $binding->client->request('GET', 'http://[::ffff:203.0.115.100]:8090/echo');
        self::assertSame(
            'public-a',
            json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['label'],
        );
        self::assertSame(0, $binding->driver->counters()['active']);
    }

    public function testBodySecretsCannotFollow307Or308OrSchemeRelativeDifferentOrigin(): void
    {
        foreach ([307, 308] as $code) {
            foreach (['http://erp.test:8090/echo', '//other.test:8090/echo'] as $location) {
                $rewrite = static fn (
                    callable $next,
                ) => static fn (RequestInterface $request, array $options) => $next($request, $options)->then(
                    static fn (
                        ResponseInterface $response,
                    ) => $response->withStatus($code)->withHeader('Location', $location),
                );
                [$factory] = $this->fixture([], null, new TransportStackProvider([$rewrite]));
                $binding   = $factory->createTransport();
                $before    = $this->counters();
                try {
                    $binding->client->request(
                        'POST',
                        'http://guard.test:8090/echo',
                        [
                            'body'    => 'synthetic-body-secret',
                            'headers' => ['X-Custom-Authentication' => 'synthetic-header-secret'],
                        ],
                    );
                    self::fail('Cross-origin preserving redirect followed');
                } catch (PolicyException $error) {
                    self::assertSame('redirect_forbidden', $error->reasonCode());
                }
                $after = $this->counters();
                self::assertSame($before['public-a']['requests'] + 1, $after['public-a']['requests']);
                self::assertSame($before['public-b']['tcp'], $after['public-b']['tcp']);
                self::assertSame($before['private']['tcp'], $after['private']['tcp']);
            }
        }
        [$factory] = $this->fixture();
        $before    = $this->counters();
        try {
            $factory->createTransport()->client->request('GET', 'http://guard.test:8090/redirect-private-ip');
            self::fail('Literal private redirect followed');
        } catch (PolicyException $error) {
            self::assertSame('redirect_forbidden', $error->reasonCode());
        }
        $after = $this->counters();
        self::assertSame($before['public-a']['requests'] + 1, $after['public-a']['requests']);
        self::assertSame($before['private']['tcp'], $after['private']['tcp']);
    }

    public function testSharedNormativePrivateUnboundCase(): void
    {
        $data = json_decode(
            file_get_contents(
                dirname(__DIR__, 3) . '/Resources/Private/HttpGuard/data/security-corpus/endpoint-cases.json',
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $case = null;
        foreach ($data['cases'] as $candidate) {
            if ($candidate['id'] === 'EP-PRIVATE-UNBOUND') {
                $case = $candidate;
                break;
            }
        }
        self::assertNotNull($case);
        $input                    = $case['input'];
        $host                     = (new Uri($input['origin']))->getHost();
        $resolver                 = new TransportResolver();
        $resolver->answers[$host] = [[$input['address']]];
        $config                   = [
            'endpoints' => [
                'corpus-erp' => [
                    'origin'       => $input['origin'],
                    'allowedCidrs' => $input['allowed_cidrs'],
                    'methods'      => [$input['method']],
                    'purpose'      => 'Normative shared corpus',
                    'owner'        => 'Test maintainers',
                ],
            ],
        ];
        [$factory] = $this->fixture($config, $resolver);
        $binding   = $factory->createTransport();
        $this->zeroContact(
            fn () => $binding->client->request($input['method'], $input['origin'] . '/synthetic'),
            $case['expected']['reason'],
        );
        self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
    }

    public function testOutsideCidrAndLiteralLoopbackGrantsAreExact(): void
    {
        $resolver                      = new TransportResolver();
        $resolver->answers['erp.test'] = [['10.23.4.13']];
        [$factory]                     = $this->fixture($this->endpoint(), $resolver);
        $binding                       = $factory->createTransport([], 'erp');
        $this->zeroContact(fn () => $binding->client->request('POST', 'http://erp.test:8090/echo'), 'endpoint_mismatch');
        self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
        foreach (['127.0.0.1', '::1'] as $ip) {
            $origin  = 'http://' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':18090';
            $profile = [
                'origin'        => $origin,
                'allowedCidrs'  => [$ip . (str_contains($ip, ':') ? '/128' : '/32')],
                'allowLoopback' => true,
                'methods'       => ['GET'],
                'purpose'       => 'Synthetic loopback regression',
                'owner'         => 'Test maintainers',
            ];
            [$factory] = $this->fixture(['endpoints' => ['loop' => $profile]]);
            $this->zeroContact(
                fn () => (new Psr18Client($factory->createTransport()))->sendRequest(new Request('GET', $origin . '/echo')),
                'address_forbidden',
            );
            $binding  = $factory->createTransport([], 'loop');
            $before   = $this->counters();
            $response = $binding->client->request('GET', $origin . '/echo');
            self::assertSame(
                'loopback',
                json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['label'],
            );
            $after = $this->counters();
            self::assertSame($before['loopback']['requests'] + 1, $after['loopback']['requests']);
            self::assertSame(0, $binding->driver->counters()['active']);
        }
    }

    public function testExternalProviderCannotPutProjectMiddlewareBeforeBoundary(): void
    {
        [$normal] = $this->fixture();
        $provider = new class implements ClientStackProviderInterface {
            public function create(
                BoundaryMiddleware $boundary,
                TerminalGuardMiddleware $terminal,
            ): ClientStackConfiguration {
                $stack = HandlerStack::create();
                $stack->push(
                    Middleware::mapRequest(
                        static fn (
                            RequestInterface $request,
                        ) => $request->withUri(new Uri('http://other.test:8090/echo')),
                    ),
                    'accidental-prefix-rewrite',
                );
                $stack->push($boundary, 'nr/http-guard-boundary');
                $stack->push($terminal, 'nr/http-guard-terminal');

                return new ClientStackConfiguration($stack);
            }
        };
        $factory = new GuardedClientFactory(
            (new ReflectionProperty($normal, 'engine'))->getValue($normal),
            (new ReflectionProperty($normal, 'config'))->getValue($normal),
            (new ReflectionProperty($normal, 'registry'))->getValue($normal),
            $provider,
        );
        $this->zeroContact(fn () => $factory->createTransport(), 'configuration_invalid');
    }

    /**
     * TYPO3 creates its client with the handlers of the guard, and a project can add one to that client with push().
     * It then stands behind the guard, which sends an enforced transfer itself.
     */
    public function testAHandlerBehindTheGuardRunsOnlyWhereNothingIsEnforced(): void
    {
        foreach (['enforce' => 'nobody', 'observe' => 'project', 'disabled' => 'project'] as $mode => $expected) {
            [$factory] = $this->fixture(['mode' => $mode]);
            $pair      = $factory->middlewarePair();
            $ran       = 'nobody';
            $leaf      = static fn (): PromiseInterface => Create::promiseFor(new Response(204));
            $stack     = HandlerStack::create($leaf);
            $stack->push($pair->boundary, 'nr/http-guard-boundary');
            $stack->push($pair->terminal, 'nr/http-guard-terminal');
            $stack->push(Middleware::tap(static function () use (&$ran): void {
                $ran = 'project';
            }), 'project');
            $response = (new Client(['handler' => $stack]))->request('GET', 'http://guard.test:8090/echo');
            self::assertSame($mode === 'enforce' ? 200 : 204, $response->getStatusCode(), $mode);
            self::assertSame($expected, $ran, $mode);
        }
    }

    public function testLargeResponseUsesCallerSinkWithoutGuardBodyCopy(): void
    {
        [$factory] = $this->fixture();
        $binding   = $factory->createTransport();
        $sink      = tmpfile();
        self::assertIsResource($sink);
        memory_reset_peak_usage();
        $start = memory_get_usage(true);
        try {
            $response = $binding->client->request('GET', 'http://guard.test:8090/large', ['sink' => $sink]);
            self::assertSame(4 * 1024 * 1024, $response->getBody()->getSize());
            self::assertLessThan(4 * 1024 * 1024, memory_get_peak_usage(true) - $start);
            self::assertSame(0, $binding->driver->counters()['active']);
        } finally {
            fclose($sink);
        }
    }

    public function testObserveUnsupportedTransportReportsUnverifiableAndDelegates(): void
    {
        $config   = GuardConfig::fromArray(['mode' => 'observe']);
        $clock    = new TransportClock();
        $registry = new PolicyRegistry($config, $clock);
        $reporter = new class implements DecisionReporterInterface {
            public array $events = [];

            public function report(DecisionEvent $event): void
            {
                $this->events[] = $event;
            }
        };
        $resolver = new TransportResolver();
        $engine   = new PolicyEngine(new TargetNormalizer(), new AddressClassifier(), $resolver, $registry, $clock, $reporter);
        $calls    = 0;
        $provider = new TransportStackProvider(
            [],
            [],
            static function ($request, array $options) use (&$calls) {
                ++$calls;

                return Create::promiseFor(new Response(200));
            },
        );
        $factory  = new GuardedClientFactory($engine, $config, $registry, $provider);
        $binding  = $factory->createTransport();
        $response = $binding->client->request('GET', 'http://guard.test:8090/echo', ['stream' => true]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $calls);
        self::assertSame(0, $binding->driver->counters()['nativeConstructed']);
        $events = array_filter(
            $reporter->events,
            static fn ($event) => $event->decision === 'unverifiable' && $event->reasonCode === 'option_forbidden',
        );
        self::assertCount(1, $events);
    }

    private function connectionForPath(string $path): int
    {
        $stats    = $this->counters()['public-a'];
        $matching = [];
        foreach (array_replace($stats['closed_connections'], $stats['connections']) as $identity => $record) {
            if ($record['path'] === $path) {
                self::assertSame(1, $record['requests'], 'The correlated attempt must use exactly one request');
                self::assertIsInt($identity);
                $matching[] = $identity;
            }
        }
        self::assertCount(1, $matching, 'The synthetic path must identify exactly one TCP connection');

        return $matching[0];
    }

    private function assertConnectionClosed(int $identity, string $path): void
    {
        $deadline = hrtime(true) + 2000000000;
        do {
            $stats = $this->counters()['public-a'];
            if (array_key_exists($identity, $stats['closed_connections'])) {
                break;
            }
            usleep(10000);
        } while (hrtime(true) < $deadline);
        $diagnostic = json_encode(
            ['identity' => $identity, 'active' => $stats['active'], 'connections' => $stats['connections']],
            JSON_THROW_ON_ERROR,
        );
        self::assertArrayNotHasKey($identity, $stats['connections'], $diagnostic);
        self::assertArrayHasKey($identity, $stats['closed_connections'], $diagnostic);
        self::assertSame(['path' => $path, 'requests' => 1], $stats['closed_connections'][$identity]);
    }
}
