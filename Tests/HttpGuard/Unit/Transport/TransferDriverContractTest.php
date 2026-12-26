<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Request;
use LogicException;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\{LifecyclePolicy, OfflineCurlMultiHandler};
use Netresearch\HttpGuard\Transport\{TransferDriver, TransferLease};
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;
use WeakReference;

/** Which transfers a driver moves, in which order and when: several requests, clients and delays at a time. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TransferDriverContractTest extends TestCase
{
    private array $proxies = [];
    private LifecyclePolicy $policy;

    protected function setUp(): void
    {
        // A regression that spins must fail here within a bounded CPU budget instead of hanging the suite.
        set_time_limit(5);
        require_once __DIR__ . '/Fixtures/TransferLifecycleHarness.php';
        self::assertTrue(class_alias(OfflineCurlMultiHandler::class, CurlMultiHandler::class));
        foreach (['http_proxy', 'https_proxy', 'all_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'] as $name) {
            $this->proxies[$name] = getenv($name);
            putenv($name);
        }
        $this->policy = new LifecyclePolicy();
    }

    protected function tearDown(): void
    {
        Utils::queue()->run();
        foreach ($this->proxies as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    /** The timeout of a transfer that runs already goes on while the name of another one is resolved. */
    public function testTheNamesOfAllWaitingTransfersAreResolvedBeforeTheFirstOneStarts(): void
    {
        $resolved                            = [];
        OfflineCurlMultiHandler::$duringTick = function () use (&$resolved): void {
            $resolved[] = count($this->policy->resolver->calls);
        };
        $driver = new TransferDriver();
        $leases = array_map(fn (string $path): TransferLease => $this->lease($driver, $path), ['first', 'second', 'third']);
        $driver->tick();
        self::assertSame([3, 3, 3], $resolved);
        foreach ($leases as $lease) {
            self::assertSame(PromiseInterface::FULFILLED, $lease->promise()->getState());
        }
    }

    public function testAnAwaitedTransferWaitsForTheNamesOfTheOthersToo(): void
    {
        $order                                 = [];
        $this->policy->resolver->duringResolve = static function () use (&$order): void {
            $order[] = 'name';
        };
        OfflineCurlMultiHandler::$duringTick = static function (OfflineCurlMultiHandler $handler) use (&$order): void {
            $order[] = $handler->request?->getUri()->getPath();
        };
        $driver = new TransferDriver();
        $first  = $this->lease($driver, 'first');
        $this->lease($driver, 'second');
        $first->promise()->wait();
        self::assertSame(['name', 'name', '/first', '/second'], $order);
    }

    /** One client that waits does not send what other code has started and dropped. */
    public function testAWaitDrivesOnlyTheTransfersOfItsOwnClient(): void
    {
        $shared = new TransferDriver();
        $one    = $shared->forClient();
        $two    = $shared->forClient();
        $other  = $this->lease($one, 'other');
        $mine   = $this->lease($two, 'mine');
        self::assertSame(200, $mine->promise()->wait()->getStatusCode());
        self::assertSame(['/mine'], $this->sent());
        self::assertSame(['public.example'], $this->policy->resolver->calls);
        self::assertSame(PromiseInterface::PENDING, $other->promise()->getState());
        self::assertSame(['created' => 2, 'released' => 1, 'active' => 1, 'peak' => 1, 'nativeConstructed' => 1], $shared->counters());

        // An explicit tick of the shared driver moves the transfers of every client.
        $shared->tick();
        self::assertSame(['/mine', '/other'], $this->sent());
        self::assertSame(PromiseInterface::FULFILLED, $other->promise()->getState());
        self::assertSame(['created' => 2, 'released' => 2, 'active' => 0, 'peak' => 1, 'nativeConstructed' => 2], $shared->counters());
    }

    public function testTheCountersOfASharedDriverContainItsOwnTransfersAndThoseOfItsClients(): void
    {
        $shared = new TransferDriver();
        $client = $shared->forClient();
        $idle   = $shared->forClient();
        $this->lease($shared, 'own');
        $this->lease($client, 'first');
        $this->lease($client, 'second');
        self::assertSame(['created' => 3, 'released' => 0, 'active' => 3, 'peak' => 2, 'nativeConstructed' => 0], $shared->counters());
        self::assertSame(['created' => 0, 'released' => 0, 'active' => 0, 'peak' => 0, 'nativeConstructed' => 0], $idle->counters());
        $shared->tick();
        self::assertSame(['created' => 3, 'released' => 3, 'active' => 0, 'peak' => 2, 'nativeConstructed' => 3], $shared->counters());
        self::assertSame(['created' => 2, 'released' => 2, 'active' => 0, 'peak' => 2, 'nativeConstructed' => 2], $client->counters());
    }

    public function testTheTransfersOfAClientAreGoneWithIt(): void
    {
        $shared    = new TransferDriver();
        $client    = $shared->forClient();
        $lease     = $this->lease($client, 'dropped');
        $reference = WeakReference::create($lease);
        self::assertSame(1, $shared->counters()['active']);
        unset($client, $lease);
        gc_collect_cycles();
        self::assertNull($reference->get(), 'The request of a dropped client stays in memory');
        self::assertSame(['created' => 0, 'released' => 0, 'active' => 0, 'peak' => 0, 'nativeConstructed' => 0], $shared->counters());
        $shared->tick();
        self::assertSame([], $this->policy->resolver->calls);
    }

    /**
     * TYPO3 builds a client for every use, and all of them share one pair of handlers. The first one starts a request, and
     * an exception in its caller drops the promise. The second one belongs to other code.
     */
    public function testAClientWithTheSamePairOfHandlersDoesNotSendADroppedRequest(): void
    {
        $pair   = (new GuardedClientFactory($this->policy->engine, $this->policy->config, $this->policy->registry))->middlewarePair();
        $client = static function () use ($pair): Client {
            $stack = HandlerStack::create(static fn (): never => throw new LogicException('The guard has a handler of its own'));
            $stack->push($pair->boundary, 'nr/http-guard-boundary');
            $stack->push($pair->terminal, 'nr/http-guard-terminal');

            return new Client(['handler' => $stack, 'base_uri' => 'https://public.example']);
        };
        $client()->requestAsync('POST', '/dropped', ['body' => 'order 4711']);
        self::assertSame(200, $client()->request('GET', '/next')->getStatusCode());
        self::assertSame(['/next'], $this->sent());
        gc_collect_cycles();
        self::assertSame(0, $pair->driver->counters()['active'], 'The dropped request stays in memory');

        // The requests of one client still progress together.
        $both   = $client();
        $first  = $both->requestAsync('GET', '/first');
        $second = $both->requestAsync('GET', '/second');
        self::assertSame(200, $first->wait()->getStatusCode());
        self::assertSame(['/next', '/first', '/second'], $this->sent());
        self::assertSame(200, $second->wait()->getStatusCode());
    }

    /** The policy judges a delayed request when it is sent: here its profile has expired meanwhile. */
    public function testADelayedTransferIsJudgedAfterItsDelay(): void
    {
        $this->policy = new LifecyclePolicy(null, true);
        $driver       = new TransferDriver();
        $sent         = $this->lease($driver, 'sent', ['delay' => 20]);
        $refused      = $this->lease($driver, 'refused', ['delay' => 20.5]);
        $driver->tick();
        self::assertSame([], $this->policy->resolver->calls);
        self::assertSame([], $this->policy->reporter->events);
        self::assertGreaterThan(0.0, $sent->startsIn());
        usleep(25_000);
        self::assertSame(0.0, $sent->startsIn());
        $this->policy->reporter->duringReport = function (): void {
            $this->policy->clock->seconds = 1;
        };
        $driver->tick();
        self::assertSame(['public.example'], $this->policy->resolver->calls);
        foreach ([$sent, $refused] as $lease) {
            $error = null;
            $lease->promise()->then(null, static function (mixed $reason) use (&$error): void {
                $error = $reason;
            });
            Utils::queue()->run();
            self::assertInstanceOf(PolicyException::class, $error);
            self::assertSame('grant_invalid', $error->reasonCode());
        }
        self::assertSame([], OfflineCurlMultiHandler::$instances);
    }

    #[DataProvider('delays')]
    public function testAWaitForADelayedTransferSleepsAndThenSendsIt(int|float $delay): void
    {
        $driver = new TransferDriver();
        $start  = hrtime(true);
        $lease  = $this->lease($driver, 'delayed', ['delay' => $delay, 'timeout' => 1.5]);
        $cpu    = $this->processorTime(static fn (): mixed => $lease->promise()->wait());
        self::assertGreaterThanOrEqual($delay, (hrtime(true) - $start) / 1e6);
        self::assertLessThan(0.1, $cpu, 'The wait polls instead of sleeping');
        self::assertSame(['/delayed'], $this->sent());
        $leaf = OfflineCurlMultiHandler::$instances[0]->leaf;
        self::assertArrayNotHasKey('delay', $leaf, 'Guzzle would wait once more, with addresses that were checked before');
        self::assertSame(1.5, $leaf['timeout']);
    }

    /** @return iterable<string, array{int|float}> */
    public static function delays(): iterable
    {
        yield 'whole milliseconds' => [200];
        yield 'fraction' => [200.5];
        yield 'longer than one sleep' => [1100];
    }

    /** The sleep ends when the next transfer of the client is due, not when the awaited one is. */
    public function testAWaitForADelayedTransferSendsAnEarlierOneInTime(): void
    {
        $driver = new TransferDriver();
        $late   = $this->lease($driver, 'late', ['delay' => 200]);
        $early  = $this->lease($driver, 'early', ['delay' => 20]);
        self::assertSame(200, $late->promise()->wait()->getStatusCode());
        self::assertSame(['/early', '/late'], $this->sent());
        self::assertSame(200, $early->promise()->wait()->getStatusCode());
    }

    public function testADelayHoldsUpNoOtherTransfer(): void
    {
        $driver  = new TransferDriver();
        $delayed = $this->lease($driver, 'delayed', ['delay' => 60_000]);
        $first   = $this->lease($driver, 'first');
        self::assertSame(200, $first->promise()->wait()->getStatusCode());
        self::assertSame(['/first'], $this->sent());
        self::assertSame(PromiseInterface::PENDING, $delayed->promise()->getState());
        $delayed->promise()->cancel();
        self::assertSame(0, $driver->counters()['active']);
    }

    /** A decision reporter or log writer can send a request of its own while another one is prepared. */
    public function testAWaitForADelayedTransferInsideAPreparationSleepsToo(): void
    {
        $driver                                = new TransferDriver();
        $cpu                                   = null;
        $this->policy->resolver->duringResolve = function () use ($driver, &$cpu): void {
            $this->policy->resolver->duringResolve = null;
            $nested                                = $this->lease($driver, 'nested', ['delay' => 200]);
            $cpu                                   = $this->processorTime(static fn (): mixed => $nested->promise()->wait());
        };
        self::assertSame(200, $this->lease($driver, 'outer')->promise()->wait()->getStatusCode());
        self::assertSame(['/nested', '/outer'], $this->sent());
        self::assertLessThan(0.1, $cpu, 'The wait polls instead of sleeping');
    }

    /** @param array<string,mixed> $options */
    private function lease(TransferDriver $driver, string $path, array $options = []): TransferLease
    {
        $context = $this->policy->registry->newContext(isset($this->policy->config->data['endpoints']['fixture']) ? 'fixture' : null);

        return new TransferLease($driver, $this->policy->engine, $context, new Request('GET', 'https://public.example/' . $path), $options);
    }

    /** @return list<string> the paths in the order in which their native transfers were built */
    private function sent(): array
    {
        return array_map(
            static fn (OfflineCurlMultiHandler $handler): string => (string) $handler->request?->getUri()->getPath(),
            OfflineCurlMultiHandler::$instances,
        );
    }

    /** @param Closure(): mixed $step */
    private function processorTime(Closure $step): float
    {
        $used = static function (): float {
            $usage = getrusage();

            return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
        };
        $before = $used();
        $step();

        return $used() - $before;
    }
}
