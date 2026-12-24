<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Client;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use Netresearch\HttpGuard\Client\ClientStackConfiguration;
use Netresearch\HttpGuard\Client\ClientStackProviderInterface;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PublicFetchClientInterface;
use Netresearch\HttpGuard\PublicFetchLimitException;
use Netresearch\HttpGuard\PublicFetchLimits;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\LifecyclePolicy;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\OfflineCurlMultiHandler;
use Netresearch\HttpGuard\Transport\BoundaryMiddleware;
use Netresearch\HttpGuard\Transport\LimitedBody;
use Netresearch\HttpGuard\Transport\TerminalGuardMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/** Somebody else chooses the server of a Public Fetch. Its answer must not take any amount of memory, disk or time. */
final class PublicFetchLimitsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Transport/Fixtures/TransferLifecycleHarness.php';
    }

    public function testTheDefaultsLimitEveryFetch(): void
    {
        $limits = new PublicFetchLimits();
        self::assertSame([10_485_760, 30.0, 10.0], [$limits->maxBytes, $limits->seconds, $limits->connectSeconds]);
    }

    /** @param array<string,int|float> $values */
    #[DataProvider('limitsThatLimitNothing')]
    public function testALimitHasToBeAFiniteNumberAboveZero(array $values): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every limit of a Public Fetch must be a finite number above 0');
        new PublicFetchLimits(...$values);
    }

    /** @return iterable<string,array{array<string,int|float>}> */
    public static function limitsThatLimitNothing(): iterable
    {
        yield 'no byte' => [['maxBytes' => 0]];
        foreach (['seconds', 'connectSeconds'] as $name) {
            yield $name . ' zero' => [[$name => 0.0]];
            yield $name . ' negative' => [[$name => -1.0]];
            yield $name . ' infinite' => [[$name => INF]];
            yield $name . ' not a number' => [[$name => NAN]];
        }
    }

    public function testTheSmallestLimitsAreAccepted(): void
    {
        $limits = new PublicFetchLimits(1, 0.001, 0.001);
        self::assertSame(1, $limits->maxBytes);
    }

    /** @param array<string,mixed> $options */
    #[DataProvider('timeLimits')]
    public function testTheShorterTimeOfClientAndLimitsApplies(array $options, float|int|string $timeout, float|int|string $connectTimeout): void
    {
        $prepared = (new LimitedBody(new PublicFetchLimits(seconds: 20.0, connectSeconds: 5.0)))->next($options + ['version' => 1.1]);
        self::assertSame(1.1, $prepared['version']);
        self::assertSame($connectTimeout, $prepared['connect_timeout']);
        if ($timeout === 20.0) {
            self::assertIsFloat($prepared['timeout']);
            self::assertGreaterThan(19.0, $prepared['timeout']);
            self::assertLessThanOrEqual(20.0, $prepared['timeout']);
        } else {
            self::assertSame($timeout, $prepared['timeout']);
        }
    }

    /** @return iterable<string,array{array<string,mixed>,float|int|string,float|int|string}> */
    public static function timeLimits(): iterable
    {
        yield 'nothing set' => [[], 20.0, 5.0];
        yield 'zero means no limit' => [['timeout' => 0, 'connect_timeout' => 0.0], 20.0, 5.0];
        yield 'longer times' => [['timeout' => 60, 'connect_timeout' => 30.0], 20.0, 5.0];
        yield 'shorter times' => [['timeout' => 3, 'connect_timeout' => 1.5], 3, 1.5];
        // The option check refuses these. A limit in their place would hide the mistake.
        yield 'no numbers' => [['timeout' => '3', 'connect_timeout' => -1], '3', 5.0];
    }

    public function testTheTimeToConnectIsNeverLongerThanTheTimeThatIsLeft(): void
    {
        $prepared = (new LimitedBody(new PublicFetchLimits(seconds: 2.0, connectSeconds: 5.0)))->next([]);
        self::assertSame($prepared['timeout'], $prepared['connect_timeout']);
    }

    public function testABodyTakesTheLimitAndNotOneByteMore(): void
    {
        $body = new LimitedBody(new PublicFetchLimits(10));
        self::assertSame(6, $body->write('123456'));
        self::assertSame(4, $body->write('7890'));
        self::assertNull($body->violation());
        self::assertSame(0, $body->write('x'));
        self::assertSame('1234567890', (string) $body);
        self::assertSame('Public Fetch: the answer is larger than 10 bytes', $body->violation()?->getMessage());
        // The answer of the next request starts with an empty body and the whole limit.
        $body->next([]);
        self::assertNull($body->violation());
        self::assertSame('', (string) $body);
        self::assertSame(10, $body->write('abcdefghij'));
        self::assertSame('abcdefghij', (string) $body);
    }

    public function testOnlyAFailureAtTheEndOfTheTimeIsATimeViolation(): void
    {
        $failure = new RuntimeException('fixture');
        $body    = new LimitedBody(new PublicFetchLimits(seconds: 0.25));
        self::assertNull($body->violation($failure));
        // libcurl may stop a little before the clock of PHP reaches the end.
        usleep(215_000);
        self::assertSame($failure, $body->violation($failure)?->getPrevious());
        usleep(40_000);
        self::assertNull($body->violation(), 'An answer that arrived is not late');
        try {
            $body->next([]);
            self::fail('A request was prepared after the time was over');
        } catch (PublicFetchLimitException $late) {
            self::assertSame('Public Fetch: the answer took longer than 0.25 seconds', $late->getMessage());
            self::assertSame($late, $body->violation($late));
        }
    }

    /** @param Closure(RequestInterface,array<string,mixed>):PromiseInterface|MockHandler $leaf */
    private function client(string $mode, Closure|MockHandler $leaf, ?Closure $between = null): PublicFetchClientInterface
    {
        $policy   = new LifecyclePolicy(mode: $mode);
        $provider = new class ($leaf, $between) implements ClientStackProviderInterface {
            public function __construct(private readonly Closure|MockHandler $leaf, private readonly ?Closure $between) {}

            public function create(BoundaryMiddleware $boundary, TerminalGuardMiddleware $terminal): ClientStackConfiguration
            {
                $stack = HandlerStack::create($this->leaf);
                $stack->push($boundary);
                if ($this->between instanceof Closure) {
                    $stack->push($this->between);
                }
                $stack->push($terminal);

                return new ClientStackConfiguration($stack, ['timeout' => 0, 'connect_timeout' => 10]);
            }
        };

        return (new GuardedClientFactory($policy->engine, $policy->config, $policy->registry, $provider))->publicFetch();
    }

    /** @return iterable<string,array{string}> */
    public static function modesWithoutTransportOfTheGuard(): iterable
    {
        yield 'observe' => ['observe'];
        yield 'disabled' => ['disabled'];
    }

    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testARedirectGetsAnEmptyBodyAndTheTimeThatIsLeft(string $mode): void
    {
        $times = [];
        $leaf  = static function (RequestInterface $request, array $options) use (&$times): PromiseInterface {
            $times[] = $options['timeout'];
            $first   = $request->getUri()->getPath() === '/first';
            $options['sink']->write($first ? 'the long text of a redirect' : 'document');
            usleep(20_000);

            return Create::promiseFor(new Response($first ? 302 : 200, $first ? ['Location' => '/second'] : [], $options['sink']));
        };
        $client = $this->client($mode, $leaf);
        self::assertSame('document', (string) $client->fetch(new Uri('https://public.example/first'), limits: new PublicFetchLimits(30, 5.0))->getBody());
        self::assertCount(2, $times);
        self::assertGreaterThan(4.0, $times[0]);
        self::assertLessThan($times[0] - 0.015, $times[1]);
        // The time counts for the whole fetch: the second request does not start any more.
        $times = [];
        $this->assertLimit('Public Fetch: the answer took longer than 0.015 seconds', static fn (): ResponseInterface => $client->fetch(new Uri('https://public.example/first'), limits: new PublicFetchLimits(30, 0.015)));
        self::assertCount(1, $times);
    }

    /** A middleware between the two handlers of the guard may repeat a request. */
    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testARepeatedRequestStartsWithAnEmptyBody(string $mode): void
    {
        $leaf  = new MockHandler([new Response(503, [], 'try again later'), new Response(200, [], 'document')]);
        $retry = Middleware::retry(
            static fn (int $retries, RequestInterface $request, ?ResponseInterface $response): bool => $response?->getStatusCode() === 503,
            static fn (): int => 0,
        );
        self::assertSame('document', (string) $this->client($mode, $leaf, $retry)->fetch(new Uri('https://public.example/'), limits: new PublicFetchLimits(20))->getBody());
    }

    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testAnAnswerAboveTheLimitIsRefusedAlsoWhenTheHandlerReportsNoError(string $mode): void
    {
        // Guzzle's own test handler ignores how much the sink took.
        $client = $this->client($mode, new MockHandler([new Response(200, [], str_repeat('x', 21)), new Response(200, [], str_repeat('x', 20))]));
        $fetch  = static fn (): ResponseInterface => $client->fetch(new Uri('https://public.example/'), limits: new PublicFetchLimits(20));
        $this->assertLimit('Public Fetch: the answer is larger than 20 bytes', $fetch);
        self::assertSame(200, $fetch()->getStatusCode());
    }

    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testAnotherFailureKeepsItsException(string $mode): void
    {
        $refused = null;
        $client  = $this->client($mode, static function (RequestInterface $request) use (&$refused): PromiseInterface {
            return Create::rejectionFor($refused ??= new ConnectException('Connection refused', $request));
        });
        try {
            $client->fetch(new Uri('https://public.example/'));
            self::fail('The failure was lost');
        } catch (ConnectException $error) {
            self::assertSame($refused, $error);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEnforceModeAppliesTheLimitsToTheNativeTransfer(): void
    {
        self::assertTrue(class_alias(OfflineCurlMultiHandler::class, CurlMultiHandler::class));
        $sizes                                 = [8, 9];
        $leaves                                = [];
        OfflineCurlMultiHandler::$duringInvoke = static function (OfflineCurlMultiHandler $handler) use (&$sizes, &$leaves): void {
            $leaves[] = $handler->leaf;
            $size     = (int) array_shift($sizes);
            $taken    = $handler->leaf['sink']->write(str_repeat('x', $size));
            // libcurl ends a transfer whose sink takes less than it was given.
            $taken === $size
                ? $handler->response = new Response(200, [], $handler->leaf['sink'])
                : $handler->inner?->reject(new ConnectException('cURL error 23: Failed writing received data', $handler->request));
        };
        $policy = new LifecyclePolicy();
        $client = (new GuardedClientFactory($policy->engine, $policy->config, $policy->registry))->publicFetch();
        $fetch  = static fn (PublicFetchLimits $limits): ResponseInterface => $client->fetch(new Uri('https://public.example/'), limits: $limits);
        self::assertSame('xxxxxxxx', (string) $fetch(new PublicFetchLimits(8, 4.0, 3.0))->getBody());
        self::assertSame(3.0, $leaves[0]['connect_timeout']);
        self::assertGreaterThan(3.0, $leaves[0]['timeout']);
        self::assertLessThanOrEqual(4.0, $leaves[0]['timeout']);
        $failure = $this->assertLimit('Public Fetch: the answer is larger than 8 bytes', static fn (): ResponseInterface => $fetch(new PublicFetchLimits(8)));
        self::assertInstanceOf(ConnectException::class, $failure->getPrevious());
        // A refusal by the policy stays what it is, whatever the time says.
        $policy->resolver->addresses = ['10.1.2.3'];
        try {
            $fetch(new PublicFetchLimits(8, 0.04));
            self::fail('An internal address was accepted');
        } catch (PolicyException $refusal) {
            self::assertSame('address_forbidden', $refusal->reasonCode());
        }
    }

    /** @param Closure():ResponseInterface $fetch */
    private function assertLimit(string $message, Closure $fetch): PublicFetchLimitException
    {
        try {
            $fetch();
        } catch (PublicFetchLimitException $exceeded) {
            self::assertSame($message, $exceeded->getMessage());

            return $exceeded;
        }
        self::fail('The limit was exceeded without an exception');
    }
}
