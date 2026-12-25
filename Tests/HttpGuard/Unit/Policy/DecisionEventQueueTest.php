<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use Closure;
use Fiber;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionEventQueue;
use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\PolicyException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SensitiveParameter;

/** Whose request it is: one of the application, one of the reporter, or nobody can tell. */
final class DecisionEventQueueTest extends TestCase
{
    private const APPLICATION = 'application';

    private const REPORTER = 'reporter';

    private const EITHER = 'either';

    private DecisionEventQueue $queue;

    private ?Closure $duringReport = null;

    /** @var list<string> */
    private array $received = [];

    protected function setUp(): void
    {
        $this->queue = new DecisionEventQueue(new class (function (DecisionEvent $event): void {
            $this->received[] = '> ' . $event->reasonCode;
            if ($this->duringReport instanceof Closure) {
                ($this->duringReport)($event);
            }
            $this->received[] = '< ' . $event->reasonCode;
        }) implements DecisionReporterInterface {
            public function __construct(private readonly Closure $receive) {}

            public function report(DecisionEvent $event): void
            {
                ($this->receive)($event);
            }
        });
    }

    /** A process may keep thousands of requests open. The origin must not depend on how many followed. */
    public function testTheOriginStaysWithEveryRequest(): void
    {
        $before             = $this->queue->newCorrelationId();
        $started            = [];
        $this->duringReport = function () use (&$started): void {
            for ($i = 0; $i < 1500; ++$i) {
                $started[] = $this->queue->newCorrelationId();
            }
        };
        $this->report('first');
        self::assertCount(1500, array_unique($started));
        self::assertSame([self::REPORTER], array_values(array_unique(array_map($this->origin(...), $started))));
        self::assertSame([self::APPLICATION, self::APPLICATION], [$this->origin($before), $this->origin($this->queue->newCorrelationId())]);
    }

    #[TestWith([''])]
    #[TestWith(['abcd'])]
    #[TestWith(['0123456789abcdef0123456789abcdef'])]
    public function testAnIdentifierFromElsewhereBelongsToTheApplication(string $identifier): void
    {
        self::assertSame(self::APPLICATION, $this->origin($identifier));
    }

    /** Whoever waits for a promise also runs the callbacks of all other promises. */
    #[DataProvider('outcomes')]
    public function testARequestFromAPromiseCallbackFollowsTheOutcomeThatTheCallbackReceived(Closure $outcome, ?string $of, string $duringTheReport, string $afterwards): void
    {
        $started  = [];
        $callback = function () use (&$started): void {
            $started[] = $this->origin($this->queue->newCorrelationId());
        };
        [$known, $received] = $outcome();
        $application        = $this->queue->newCorrelationId();
        $this->duringReport = function () use ($known, $received, $of, $application, $callback): void {
            $reporter = $this->queue->newCorrelationId();
            $this->queue->ended($known, match ($of) {
                self::APPLICATION => $application,
                self::REPORTER    => $reporter,
                default           => null,
            });
            Create::promiseFor($received)->then($callback, $callback)->wait(false);
        };
        $this->report('first');
        // An asynchronous request of the reporter ends when the reporter has long returned.
        Create::promiseFor($received)->then($callback, $callback)->wait(false);
        self::assertSame([$duringTheReport, $afterwards], $started);
    }

    /** @return iterable<string,array{Closure(): array{mixed,mixed},string|null,string,string}> */
    public static function outcomes(): iterable
    {
        $response = static function (): array {
            $response = new Response();

            return [$response, $response];
        };
        $failure = static function (): array {
            $failure = new PolicyException('address_forbidden');

            return [$failure, Create::rejectionFor($failure)];
        };
        // The middleware http_errors of Guzzle passes on an exception that nobody has seen before.
        $status = static function (): array {
            $response = new Response(503);

            return [$response, Create::rejectionFor(RequestException::create(new Request('GET', 'https://public.example/'), $response))];
        };
        foreach (['a response' => $response, 'a failure' => $failure, 'an exception that holds the response' => $status] as $name => $outcome) {
            yield $name . ' of the application' => [$outcome, self::APPLICATION, self::APPLICATION, self::APPLICATION];
            yield $name . ' of the reporter' => [$outcome, self::REPORTER, self::REPORTER, self::REPORTER];
            yield $name . ' that nobody noted' => [$outcome, null, self::EITHER, self::APPLICATION];
        }
        yield 'no object' => [static fn (): array => ['text', 'text'], self::REPORTER, self::EITHER, self::APPLICATION];
    }

    /** Guzzle 8 keeps the requests and responses in its parameters out of every stack trace. */
    public function testAnOutcomeInAMarkedParameterIsKnownToo(): void
    {
        $started     = [];
        $response    = new Response();
        $application = $this->queue->newCorrelationId();
        $callback    = function (#[SensitiveParameter] Response $response) use (&$started): void {
            $started[] = $response->getStatusCode() . ' ' . $this->origin($this->queue->newCorrelationId());
        };
        $this->duringReport = function () use ($application, $response, $callback): void {
            $callback($response);
            $this->queue->ended($response, $application);
            $callback($response);
        };
        $this->report('first');
        self::assertSame(['200 ' . self::REPORTER, '200 ' . self::APPLICATION], $started);
    }

    /** Its log writer may run code that has nothing to do with promises and still has methods with these names. */
    public function testOnlyThePromiseLibraryRunsTheCallbacksOfOthers(): void
    {
        $started = [];
        $start   = function () use (&$started): void {
            $started[] = $this->origin($this->queue->newCorrelationId());
        };
        $this->duringReport = static function () use ($start): void {
            $worker = new class ($start) {
                public function __construct(private readonly Closure $start) {}

                public function wait(): void
                {
                    ($this->start)();
                }

                public function run(): void
                {
                    ($this->start)();
                }

                public function pass(): void
                {
                    Utils::queue()->add($this->start);
                    Utils::queue()->run();
                }
            };
            $worker->wait();
            $worker->run();
            $worker->pass();
        };
        $this->report('first');
        self::assertSame([self::REPORTER, self::REPORTER, self::EITHER], $started);
    }

    /** The reporter waits in one fiber while the application goes on in others. */
    public function testWhatHappensWhileTheReporterRestsInAFiberMayBelongToTheApplication(): void
    {
        $started            = [];
        $this->duringReport = function (DecisionEvent $event) use (&$started): void {
            if ($event->reasonCode === 'first') {
                Fiber::suspend();
                $started[] = $this->origin($this->queue->newCorrelationId());
            }
        };
        $reporting = new Fiber(fn () => $this->report('first'));
        $reporting->start();
        $started[] = $this->origin($this->queue->newCorrelationId());
        $this->report('second');
        self::assertSame(['> first'], $this->received);
        $reporting->resume();
        self::assertSame([self::EITHER, self::REPORTER], $started);
        self::assertSame(['> first', '< first', '> second', '< second'], $this->received);
    }

    public function testARequestInAFiberThatTheReporterRunsMayBelongToTheApplication(): void
    {
        $started = [];
        $request = function () use (&$started): void {
            $started[] = $this->origin($this->queue->newCorrelationId());
            Fiber::suspend();
            $started[] = $this->origin($this->queue->newCorrelationId());
        };
        $application = new Fiber($request);
        $application->start();
        $this->duringReport = static function () use ($application): void {
            $application->resume();
        };
        $this->report('first');
        self::assertSame([self::APPLICATION, self::EITHER], $started);
    }

    /** PHP ends a fiber that nobody resumes, and with it the call of the reporter. The next events have to reach it. */
    public function testAReporterThatNeverReturnsDoesNotHoldTheNextEvents(): void
    {
        $this->duringReport = Fiber::suspend(...);
        $fiber              = new Fiber(fn () => $this->report('first'));
        $fiber->start();
        $this->report('second');
        unset($fiber);
        gc_collect_cycles();
        $this->duringReport = null;
        $this->report('third');
        self::assertSame(['> first', '> second', '< second', '> third', '< third'], $this->received);
    }

    /** It loses its own event only, and the origin of later requests is known again. */
    public function testAReporterThatFailsDoesNotHoldTheNextEvents(): void
    {
        $this->duringReport = static fn () => throw new RuntimeException('A reporter that fails');
        $this->report('first');
        $this->duringReport = null;
        $this->report('second');
        self::assertSame(['> first', '> second', '< second'], $this->received);
        self::assertSame(self::APPLICATION, $this->origin($this->queue->newCorrelationId()));
    }

    /** The decisions about a request of either origin differ: a refusal has to be in the log, a permission has not. */
    private function origin(string $identifier): string
    {
        return match ([$this->queue->isNested($identifier, 'allow'), $this->queue->isNested($identifier, 'deny'), $this->queue->isNested($identifier, 'would_deny')]) {
            [false, false, false] => self::APPLICATION,
            [true, true, true]    => self::REPORTER,
            [true, false, false]  => self::EITHER,
            default               => 'inconsistent',
        };
    }

    private function report(string $reason): void
    {
        $this->queue->report(new DecisionEvent(1, '', 'enforce', 'deny', $reason, null, '', null, null, null, null, $this->queue->newCorrelationId()));
    }
}
