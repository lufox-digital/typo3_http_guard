<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Pool;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionReporter;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\LifecyclePolicy;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\OfflineCurlMultiHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** A log writer can send its records over HTTP, for example to a central log system, with the client of the application. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReporterRequestsTest extends TestCase
{
    private const LOG_SYSTEM = 'https://logs.example/collect';

    private LifecyclePolicy $policy;

    private Client $client;

    /** @var list<string> the records that the log writer has received */
    private array $records = [];

    protected function setUp(): void
    {
        require_once __DIR__ . '/Fixtures/TransferLifecycleHarness.php';
        self::assertTrue(class_alias(OfflineCurlMultiHandler::class, CurlMultiHandler::class));
        $this->use(new LifecyclePolicy());
    }

    private function use(LifecyclePolicy $policy): void
    {
        $this->policy = $policy;
        $this->client = $this->client();
        // Every host below internal.example has an address that the policy refuses.
        $this->policy->resolver->duringResolve = function (): void {
            $host                              = (string) end($this->policy->resolver->calls);
            $this->policy->resolver->addresses = str_ends_with($host, 'internal.example') ? ['10.1.2.3'] : ['8.8.8.8'];
        };
    }

    /** Waiting for the request of the log writer also drives the requests of the application that wait at that moment. */
    #[DataProvider('logSystems')]
    public function testARefusalThatHappensWhileTheLogWriterSendsIsLogged(string $logSystem, string $decision): void
    {
        $this->log(function () use ($logSystem): void {
            $this->client->request('POST', $logSystem);
        });
        $promises = array_map(
            fn (string $host): PromiseInterface => $this->client->requestAsync('GET', 'https://' . $host . '.internal.example/'),
            ['one', 'two', 'three'],
        );
        self::assertSame(['rejected', 'rejected', 'rejected'], array_column(Utils::settle($promises)->wait(), 'state'));
        self::assertSame(['deny one.internal.example', 'deny two.internal.example', 'deny three.internal.example'], $this->recordsOfTheApplication());
        self::assertSame($decision === 'allow' ? [] : ['deny logs.internal.example'], $this->recordsOfTheLogWriter());
        $request = [$decision, parse_url($logSystem, PHP_URL_HOST), true];
        self::assertSame(
            [
                ['deny', 'one.internal.example', false],
                $request,
                // A refused log system gets a record about its own refusal, which causes one more request.
                ...($decision === 'allow' ? [] : [$request]),
                ['deny', 'two.internal.example', false],
                $request,
                ['deny', 'three.internal.example', false],
                $request,
            ],
            $this->events(),
        );
    }

    /** The decision on an asynchronous request falls when some code waits for it, after the log writer has returned. */
    #[DataProvider('logSystems')]
    public function testTheLogWriterIsNotCalledForARequestThatItOnlyStarts(string $logSystem, string $decision): void
    {
        $started = [];
        $this->log(function () use ($logSystem, &$started): void {
            $started[] = $this->client->requestAsync('POST', $logSystem);
        });
        self::assertSame(200, $this->client->request('GET', 'https://public.example/')->getStatusCode());
        self::assertSame([$decision === 'allow' ? 'fulfilled' : 'rejected'], array_column(Utils::settle($started)->wait(), 'state'));
        self::assertSame(['allow public.example'], $this->recordsOfTheApplication());
        self::assertSame($decision === 'allow' ? [] : ['deny logs.internal.example'], $this->recordsOfTheLogWriter());
        // The record about the refusal of its request makes it start a second one, which nobody has waited for yet.
        self::assertCount($decision === 'allow' ? 1 : 2, $started);
        self::assertSame(
            [['allow', 'public.example', false], [$decision, parse_url($logSystem, PHP_URL_HOST), true]],
            $this->events(),
        );
    }

    /** A pool sends the next request from the callback of a finished one, also while the log writer waits. */
    #[DataProvider('pools')]
    public function testNoRefusalInsideAPoolIsMissingInTheLog(int $concurrency, bool $ownClient, string $logSystem, bool $refusedLogSystem): void
    {
        $writer = $ownClient ? $this->client() : $this->client;
        $this->log(static function () use ($writer, $logSystem): void {
            $writer->request('POST', $logSystem);
        });
        $hosts    = array_map(static fn (int $number): string => 'h' . $number . '.internal.example', range(1, 20));
        $requests = (static function () use ($hosts): iterable {
            foreach ($hosts as $host) {
                yield new Request('GET', 'https://' . $host . '/');
            }
        })();
        $refused = 0;
        (new Pool($this->client, $requests, ['concurrency' => $concurrency, 'rejected' => static function () use (&$refused): void {
            ++$refused;
        }]))->promise()->wait();
        self::assertSame(20, $refused);
        $expected = array_map(static fn (string $host): string => 'deny ' . $host, $hosts);
        self::assertEqualsCanonicalizing($expected, $this->recordsOfTheApplication());
        self::assertSame($refusedLogSystem ? ['deny logs.internal.example'] : [], $this->recordsOfTheLogWriter());
    }

    /** @return iterable<string,array{int,bool,string,bool}> */
    public static function pools(): iterable
    {
        foreach ([1, 5, 20] as $concurrency) {
            foreach (['shared client' => false, 'own client' => true] as $client => $ownClient) {
                foreach (self::logSystems() as $name => [$logSystem, $decision]) {
                    yield $concurrency . ' at once, ' . $client . ', ' . $name => [$concurrency, $ownClient, $logSystem, $decision === 'deny'];
                }
            }
        }
    }

    /** The same writer also sends the log entries of other code. The guard knows nothing about them and treats their requests like all others. */
    public function testARequestForALogEntryOfOtherCodeIsAnOrdinaryOne(): void
    {
        $this->log(function (): void {
            $this->client->request('POST', 'https://logs.internal.example/collect');
        });
        foreach (range(1, 5) as $entry) {
            self::assertFalse($this->isSent('https://logs.internal.example/collect'), 'entry ' . $entry);
        }
        // One record for each of the five entries, and once a minute one for a request that the writer sends for such a record.
        self::assertSame(array_fill(0, 6, 'deny logs.internal.example'), $this->records);
        $digits = array_map(static fn (DecisionEvent $event): int => strlen($event->correlationId), $this->policy->reporter->events);
        self::assertSame([24 => 5, 26 => 6], array_count_values($digits));
    }

    /** Without its record nobody would learn why the log system receives nothing. */
    public function testTheRefusalOfTheLogSystemIsLoggedOnceAMinute(): void
    {
        $this->log(function (): void {
            $this->client->request('POST', 'https://logs.internal.example/collect');
        });
        foreach ([0, 59, 60, 119, 120] as $second) {
            $this->policy->clock->seconds = $second;
            self::assertFalse($this->isSent('https://one.internal.example/'));
        }
        self::assertSame(
            ['deny one', 'deny logs', 'deny one', 'deny one', 'deny logs', 'deny one', 'deny one', 'deny logs'],
            array_map(static fn (string $record): string => strstr($record, '.', true) ?: $record, $this->records),
        );
    }

    /** The redirect middleware sends the next request when the first one is answered, whoever waits at that moment. */
    #[DataProvider('modes')]
    public function testTheRequestAfterARedirectBelongsToWhoeverStartedTheFirstOne(string $mode, string $refusal): void
    {
        $this->use(new LifecyclePolicy(mode: $mode, maxRedirects: 3));
        $answer = static fn (RequestInterface $request): ResponseInterface => $request->getUri()->getPath() === '/moved'
            ? new Response(307, ['Location' => (string) $request->getUri()->withPath('/new')])
            : new Response();
        OfflineCurlMultiHandler::$duringInvoke = static function (OfflineCurlMultiHandler $handler) use ($answer): void {
            $handler->response = $answer($handler->request ?? new Request('GET', '/'));
        };
        $stack = $this->client->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $stack);
        // Observe mode leaves the transfer to the handler of the client.
        $stack->setHandler(static fn (RequestInterface $request): PromiseInterface => Create::promiseFor($answer($request)));
        $lookups = [];
        // The second lookup of each of these two hosts gives an address that the policy refuses.
        $this->policy->resolver->duringResolve = function () use (&$lookups): void {
            $host                              = (string) end($this->policy->resolver->calls);
            $lookups[$host]                    = ($lookups[$host] ?? 0) + 1;
            $refused                           = in_array($host, ['public.example', 'logs.example'], true) && $lookups[$host] % 2 === 0 || str_ends_with($host, 'internal.example');
            $this->policy->resolver->addresses = [$refused ? '10.1.2.3' : '8.8.8.8'];
        };
        $redirects = ['allow_redirects' => ['max' => 3]];
        $this->log(function () use ($redirects): void {
            $this->client->request('POST', 'https://logs.example/moved', $redirects);
        }, sampleRate: 0);
        $promises = [
            $this->client->requestAsync('GET', 'https://public.example/moved', $redirects),
            $this->client->requestAsync('GET', 'https://one.internal.example/'),
        ];
        Utils::settle($promises)->wait();
        self::assertEqualsCanonicalizing([$refusal . ' one.internal.example', $refusal . ' public.example'], $this->recordsOfTheApplication());
        self::assertSame([$refusal . ' logs.example'], $this->recordsOfTheLogWriter());
        // Each of the three records takes two requests, and all six are requests of the log writer.
        self::assertSame(
            ['allow' => 3, $refusal => 3],
            array_count_values(array_column(array_filter($this->events(), static fn (array $event): bool => $event[1] === 'logs.example' && $event[2]), 0)),
        );
    }

    /** @return iterable<string,array{string,string}> */
    public static function modes(): iterable
    {
        yield 'enforce' => ['enforce', 'deny'];
        yield 'observe' => ['observe', 'would_deny'];
    }

    /** A log writer may try a second log system when the first one refuses or fails. All its requests are its own. */
    #[DataProvider('failures')]
    public function testAFurtherRequestOfTheLogWriterIsStillItsOwn(string $first, int $status, bool $refused): void
    {
        OfflineCurlMultiHandler::$duringInvoke = static function (OfflineCurlMultiHandler $handler) use ($first, $status): void {
            if ((string) $handler->request?->getUri() === $first) {
                $handler->response = new Response($status);
            }
        };
        $started = [];
        $this->log(function () use ($first, &$started): void {
            $second    = fn (): PromiseInterface => $this->client->requestAsync('POST', 'https://logs2.example/collect');
            $started[] = $this->client->requestAsync('POST', $first)->then($second, $second);
        });
        self::assertTrue($this->isSent('https://public.example/'));
        self::assertCount(1, $started);
        // The record about a refused log system starts a second pair of requests.
        while ($started !== []) {
            array_shift($started)->wait();
        }
        self::assertSame(['allow public.example'], $this->recordsOfTheApplication());
        self::assertSame(
            $refused ? ['logs.internal.example' => 2, 'logs2.example' => 2] : ['logs.example' => 1, 'logs2.example' => 1],
            array_count_values(array_column(array_filter($this->events(), static fn (array $event): bool => $event[2]), 1)),
        );
    }

    /** @return iterable<string,array{string,int,bool}> */
    public static function failures(): iterable
    {
        yield 'an answer' => [self::LOG_SYSTEM, 200, false];
        yield 'an error status' => [self::LOG_SYSTEM, 503, false];
        yield 'a refusal' => ['https://logs.internal.example/collect', 200, true];
    }

    /** The handler of Guzzle returns a promise that is already settled for a request that it sends at once. */
    public function testInObserveModeARequestAfterOneThatFailedAtOnceIsStillItsOwn(): void
    {
        $this->use(new LifecyclePolicy(mode: 'observe'));
        $stack = $this->client->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $stack);
        $stack->setHandler(static fn (RequestInterface $request): PromiseInterface => $request->getUri()->getHost() === 'logs.example'
            ? Create::rejectionFor(new ConnectException('No connection', $request))
            : Create::promiseFor(new Response()));
        $started = [];
        $this->log(function () use (&$started): void {
            $second    = fn (): PromiseInterface => $this->client->requestAsync('POST', 'https://logs2.example/collect');
            $started[] = $this->client->requestAsync('POST', self::LOG_SYSTEM)->then($second, $second);
        });
        self::assertTrue($this->isSent('https://public.example/'));
        self::assertCount(1, $started);
        self::assertInstanceOf(ResponseInterface::class, $started[0]->wait());
        self::assertSame(['allow public.example'], $this->records);
        self::assertSame([['allow', 'public.example', false], ['allow', 'logs.example', true], ['allow', 'logs2.example', true]], $this->events());
    }

    /** Every request of a PSR-18 client has this option, and a log writer may set it. */
    #[DataProvider('outcomes')]
    public function testInObserveModeARequestAfterOneWithoutRedirectsIsStillItsOwn(string $outcome): void
    {
        $this->use(new LifecyclePolicy(mode: 'observe'));
        $stack = $this->client->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $stack);
        $stack->setHandler(static function (RequestInterface $request) use ($outcome): PromiseInterface {
            if ($request->getUri()->getHost() !== 'logs.example' || $outcome === 'an answer at once') {
                return Create::promiseFor(new Response());
            }

            return $promise = new Promise(static function () use (&$promise, $request, $outcome): void {
                $outcome === 'a later answer' ? $promise?->resolve(new Response()) : $promise?->reject(new ConnectException('No connection', $request));
            });
        });
        $started = [];
        $this->log(function () use (&$started): void {
            $second    = fn (): PromiseInterface => $this->client->requestAsync('POST', 'https://logs2.example/collect', ['allow_redirects' => false]);
            $started[] = $this->client->requestAsync('POST', self::LOG_SYSTEM, ['allow_redirects' => false])->then($second, $second);
        });
        self::assertTrue($this->isSent('https://public.example/'));
        self::assertCount(1, $started);
        self::assertInstanceOf(ResponseInterface::class, $started[0]->wait());
        self::assertSame(['allow public.example'], $this->records);
        self::assertSame([['allow', 'public.example', false], ['allow', 'logs.example', true], ['allow', 'logs2.example', true]], $this->events());
    }

    /** @return iterable<string,array{string}> */
    public static function outcomes(): iterable
    {
        yield 'an answer at once' => ['an answer at once'];
        yield 'a later answer' => ['a later answer'];
        yield 'a later failure' => ['a later failure'];
    }

    /** A callback that gets a value made from the answer, such as a token, does not show whose request it sends. */
    public function testARefusedRequestWithATokenOfTheLogWriterTakesNoPlaceOfTheApplication(): void
    {
        $this->log(function (): void {
            $this->client->requestAsync('POST', self::LOG_SYSTEM)
                ->then(static fn (ResponseInterface $response): string => (string) $response->getStatusCode())
                ->then(fn (string $token): PromiseInterface => $this->client->requestAsync('POST', 'https://logs.internal.example/' . $token))
                ->wait();
        });
        $hosts = array_map(static fn (int $number): string => 'h' . $number . '.internal.example', range(1, 5));
        foreach ($hosts as $host) {
            self::assertFalse($this->isSent('https://' . $host . '/'));
        }
        self::assertSame(array_map(static fn (string $host): string => 'deny ' . $host, $hosts), $this->recordsOfTheApplication());
        self::assertSame(['deny logs.internal.example'], $this->recordsOfTheLogWriter());
        $this->policy->clock->seconds += 60;
        self::assertFalse($this->isSent('https://' . $hosts[0] . '/'));
        self::assertCount(2, $this->recordsOfTheLogWriter());
    }

    /** Such a callback of the application can run while the log writer waits. The log then names each server once a minute. */
    public function testARefusedRequestWithATokenOfTheApplicationIsLoggedOnceForEachServer(): void
    {
        $this->log(function (): void {
            $this->client->request('POST', self::LOG_SYSTEM);
        }, sampleRate: 0);
        $token = $this->client->requestAsync('GET', 'https://public.example/')
            ->then(static fn (ResponseInterface $response): string => (string) $response->getStatusCode());
        $requests = [$this->client->requestAsync('GET', 'https://zero.internal.example/')];
        foreach (['one', 'two', 'one'] as $host) {
            $requests[] = $token->then(fn (string $value): PromiseInterface => $this->client->requestAsync('GET', 'https://' . $host . '.internal.example/' . $value));
        }
        self::assertSame(array_fill(0, 4, 'rejected'), array_column(Utils::settle($requests)->wait(), 'state'));
        self::assertSame(['deny zero.internal.example', 'deny one.internal.example', 'deny two.internal.example'], $this->records);
        self::assertCount(4, array_filter($this->events(), static fn (array $event): bool => $event[0] === 'deny'));
    }

    /** The time in the record is that of the decision, not that of the moment when the log writer was free again. */
    public function testARecordThatWaitedForTheLogWriterKeepsItsTime(): void
    {
        $times = [];
        $this->log(function () use (&$times): void {
            $this->client->request('POST', self::LOG_SYSTEM);
            $this->policy->clock->seconds += 30;
        }, $times);
        $promises = array_map(
            fn (string $host): PromiseInterface => $this->client->requestAsync('GET', 'https://' . $host . '.internal.example/'),
            ['one', 'two', 'three'],
        );
        Utils::settle($promises)->wait();
        self::assertSame(['2026-10-10T00:00:00.000+00:00', '2026-10-10T00:00:00.000+00:00', '2026-10-10T00:00:00.000+00:00'], $times);
        self::assertSame(90, $this->policy->clock->seconds);
    }

    /** @return iterable<string,array{string,string}> */
    public static function logSystems(): iterable
    {
        yield 'permitted log system' => [self::LOG_SYSTEM, 'allow'];
        yield 'refused log system' => ['https://logs.internal.example/collect', 'deny'];
    }

    private function client(): Client
    {
        return (new GuardedClientFactory($this->policy->engine, $this->policy->config, $this->policy->registry))->createTransport()->client;
    }

    private function isSent(string $uri): bool
    {
        try {
            return $this->client->request('GET', $uri)->getStatusCode() === 200;
        } catch (GuzzleException) {
            return false;
        }
    }

    /** @return list<string> */
    private function recordsOfTheApplication(): array
    {
        return array_values(array_filter($this->records, static fn (string $record): bool => !str_contains($record, ' logs')));
    }

    /** @return list<string> */
    private function recordsOfTheLogWriter(): array
    {
        return array_values(array_filter($this->records, static fn (string $record): bool => str_contains($record, ' logs')));
    }

    /**
     * @param Closure(): void $send  what the log writer does with a record
     * @param list<string>    $times the time in each record
     */
    private function log(Closure $send, array &$times = [], float $sampleRate = 1): void
    {
        $reporter = new DecisionReporter(
            GuardConfig::fromArray(['logging' => ['allowedSampleRate' => $sampleRate, 'hostMode' => 'plain']]),
            $this->policy->clock,
            function (array $record) use ($send, &$times): void {
                $this->records[] = $record['decision'] . ' ' . $record['host'];
                $times[]         = $record['time'];
                if (count($this->records) > 40) {
                    self::fail('The log writer calls itself');
                }
                try {
                    $send();
                } catch (GuzzleException) {
                    // A log writer that cannot reach its log system gives up.
                }
            },
        );
        $this->policy->reporter->duringReport = $reporter->report(...);
    }

    /** @return list<array{string,string|null,bool}> */
    private function events(): array
    {
        return array_map(static fn (DecisionEvent $event): array => [$event->decision, $event->host, $event->nested], $this->policy->reporter->events);
    }
}
