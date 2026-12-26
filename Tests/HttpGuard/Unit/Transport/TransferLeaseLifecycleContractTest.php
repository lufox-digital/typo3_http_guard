<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use LogicException;
use Netresearch\HttpGuard\{DecisionEvent, PolicyException};
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\{LifecyclePolicy, OfflineCurlMultiHandler};
use Netresearch\HttpGuard\Transport\{RuntimeCapabilityProbe, RuntimeSupport, SingleUseCurlFactory, TransferDriver, TransferLease};
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;
use ReflectionFunction;
use RuntimeException;
use WeakReference;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TransferLeaseLifecycleContractTest extends TestCase
{
    private array $proxies = [];

    protected function setUp(): void
    {
        // Each test runs in its own process. A lifecycle regression that spins the offline driver
        // must fail here within a bounded CPU budget instead of hanging the suite.
        set_time_limit(5);
        require_once __DIR__ . '/Fixtures/TransferLifecycleHarness.php';
        self::assertFalse(class_exists(CurlMultiHandler::class, false), 'Only the unloaded native leaf may be doubled');
        self::assertTrue(class_alias(OfflineCurlMultiHandler::class, CurlMultiHandler::class));
        RuntimeSupport::assertSupported();
        foreach (['http_proxy', 'https_proxy', 'all_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'] as $name) {
            $this->proxies[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        Utils::queue()->run();
        foreach ($this->proxies as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    private function lease(
        LifecyclePolicy $policy,
        array $options = [],
        string $uri = 'https://PUBLIC.EXAMPLE.:443/path',
    ): array {
        $driver  = new TransferDriver();
        $context = $policy->registry->newContext(isset($policy->config->data['endpoints']['fixture']) ? 'fixture' : null);

        return [new TransferLease($driver, $policy->engine, $context, new Request('GET', $uri), $options), $driver];
    }

    private function assertReleased(TransferLease $lease, TransferDriver $driver, int $native = 1): void
    {
        self::assertTrue($lease->settled());
        self::assertSame(
            ['created' => 1, 'released' => 1, 'active' => 0, 'peak' => 1, 'nativeConstructed' => $native],
            $driver->counters(),
        );
        $lease->tick();
        $driver->tick();
        $driver->waitFor($lease);
        self::assertSame(1, $driver->counters()['released']);
        foreach (OfflineCurlMultiHandler::$instances as $handler) {
            self::assertSame(RuntimeSupport::major() === 8 ? 1 : 0, $handler->closes);
            self::assertSame(RuntimeSupport::major() === 8 ? 0 : 1, $handler->destructors);
            self::assertNotContains(
                true,
                array_merge($handler->closeInsideTick, $handler->destructorInsideTick),
                'Cleanup must wait until the native callback frame exits',
            );
            self::assertNotContains(true, $handler->cleanupInsideCancel, 'Cleanup must wait until the native cancellation returns');
        }
    }

    private function rejectReason(TransferLease $lease): mixed
    {
        $reason = null;
        $lease
            ->promise()
            ->then(
                null,
                static function (mixed $error) use (&$reason): void {
                    $reason = $error;
                },
            );
        Utils::queue()->run();
        self::assertSame(PromiseInterface::REJECTED, $lease->promise()->getState());

        return $reason;
    }

    #[DataProvider('dnsPins')]
    public function testFirstAttemptReceivesCanonicalRequestAndExactSingleUseOptions(
        string $uri,
        array $addresses,
        ?string $pin,
    ): void {
        $policy                      = new LifecyclePolicy();
        $policy->resolver->addresses = $addresses;
        $headers                     = [];
        $stats                       = [];
        [$lease, $driver]            = $this->lease(
            $policy,
            [
                'curl' => [
                    CURLOPT_CONNECTTIMEOUT_MS => 123,
                    CURLOPT_FRESH_CONNECT     => false,
                    CURLOPT_FORBID_REUSE      => false,
                    CURLOPT_DNS_CACHE_TIMEOUT => 99,
                ],
                'proxy'      => 'ignored input',
                'on_headers' => static function (...$args) use (&$headers): void {
                    $headers = $args;
                },
                'on_stats' => static function (TransferStats $value) use (&$stats): void {
                    $stats[] = $value;
                },
            ],
            $uri,
        );
        OfflineCurlMultiHandler::$primaryIp = $addresses[0];
        self::assertSame([], OfflineCurlMultiHandler::$instances);
        $response = $this->complete($lease, $driver);
        $handler  = OfflineCurlMultiHandler::$instances[0];
        self::assertSame($handler->response, $response);
        self::assertSame(1, $handler->ticks);
        self::assertSame('none', $handler->constructorOptions['transport_sharing']);
        self::assertSame(0.001, $handler->constructorOptions['select_timeout']);
        self::assertInstanceOf(SingleUseCurlFactory::class, $handler->constructorOptions['handle_factory']);
        self::assertTrue($handler->leaf['curl'][CURLOPT_FRESH_CONNECT]);
        self::assertTrue($handler->leaf['curl'][CURLOPT_FORBID_REUSE]);
        self::assertSame(0, $handler->leaf['curl'][CURLOPT_DNS_CACHE_TIMEOUT]);
        self::assertSame(123, $handler->leaf['curl'][CURLOPT_CONNECTTIMEOUT_MS]);
        self::assertSame('', $handler->leaf['proxy']);
        self::assertSame(2, $handler->leaf['_curl_retries'], 'Guzzle would ask for a second native handle');
        if ($pin === null) {
            self::assertArrayNotHasKey(CURLOPT_RESOLVE, $handler->leaf['curl']);
            self::assertSame([], $policy->resolver->calls);
        } else {
            self::assertSame([$pin], $handler->leaf['curl'][CURLOPT_RESOLVE]);
            self::assertSame(['public.example'], $policy->resolver->calls);
        }
        self::assertSame(
            $uri === 'https://PUBLIC.EXAMPLE.:443/path' ? 'https://public.example/path' : $uri,
            (string) $handler->request->getUri(),
        );
        self::assertSame([$response, 'native-header-context'], $headers);
        self::assertSame([$handler->stats], $stats);
        self::assertSame(0.25, $stats[0]->getTransferTime());
        self::assertSame(0, $handler->cancellations);
        $this->assertReleased($lease, $driver);
    }

    /**
     * libcurl drops a pin that holds no address of the family it is told to use and asks the system resolver.
     * The guard therefore applies the family to the approved addresses and keeps the option to itself.
     */
    #[DataProvider('forcedFamilies')]
    public function testAForcedAddressFamilyNarrowsThePinAndDoesNotReachTheNativeHandler(string $family, string $pin, string $primary, string $other): void
    {
        $policy                             = new LifecyclePolicy();
        $policy->resolver->addresses        = ['8.8.8.8', '2606:4700:4700::1111', '1.1.1.1'];
        [$lease, $driver]                   = $this->lease($policy, ['force_ip_resolve' => $family]);
        OfflineCurlMultiHandler::$primaryIp = $primary;
        $this->complete($lease, $driver);
        $leaf = OfflineCurlMultiHandler::$instances[0]->leaf;
        self::assertSame([$pin], $leaf['curl'][CURLOPT_RESOLVE]);
        self::assertArrayNotHasKey('force_ip_resolve', $leaf);
        self::assertArrayNotHasKey(CURLOPT_IPRESOLVE, $leaf['curl']);
        $this->assertReleased($lease, $driver);

        OfflineCurlMultiHandler::$instances = [];
        [$lease, $driver]                   = $this->lease($policy, ['force_ip_resolve' => $family]);
        OfflineCurlMultiHandler::$primaryIp = $other;
        $driver->tick();
        $reason = $this->rejectReason($lease);
        self::assertInstanceOf(PolicyException::class, $reason, 'A connection to the other family is not one of the checked addresses');
        self::assertSame('transport_unsupported', $reason->reasonCode());
    }

    public static function forcedFamilies(): iterable
    {
        yield 'IPv4' => ['v4', 'public.example:443:8.8.8.8,1.1.1.1', '1.1.1.1', '2606:4700:4700::1111'];
        yield 'IPv6' => ['v6', 'public.example:443:[2606:4700:4700::1111]', '2606:4700:4700::1111', '8.8.8.8'];
    }

    #[DataProvider('missingFamilies')]
    public function testAForcedFamilyWithoutAnApprovedAddressIsRefusedBeforeANativeHandlerExists(string $family, string $address): void
    {
        $policy                      = new LifecyclePolicy();
        $policy->resolver->addresses = [$address];
        [$lease, $driver]            = $this->lease($policy, ['force_ip_resolve' => $family]);
        $driver->tick();
        $reason = $this->rejectReason($lease);
        self::assertInstanceOf(PolicyException::class, $reason);
        self::assertSame('resolution_unverified', $reason->reasonCode());
        self::assertSame([], OfflineCurlMultiHandler::$instances);
        self::assertSame(['deny'], array_column($policy->reporter->events, 'decision'));
        $this->assertReleased($lease, $driver, 0);
    }

    public static function missingFamilies(): iterable
    {
        yield 'IPv4 with an IPv6 answer' => ['v4', '2606:4700:4700::1111'];
        yield 'IPv6 with an IPv4 answer' => ['v6', '8.8.8.8'];
    }

    /**
     * A libcurl without IPv6 support skips the IPv6 addresses of a pin. When no other is left, a release before
     * 7.78.0 drops the pin and asks the system resolver.
     *
     * @param list<string>         $addresses
     * @param array<string,string> $options
     */
    #[DataProvider('targetsForALibcurlWithoutIpv6')]
    public function testALibcurlWithoutIpv6NeedsAnApprovedIpv4Address(string $host, array $addresses, array $options, bool $sent): void
    {
        require_once __DIR__ . '/Fixtures/RuntimeCapabilities.php';
        RuntimeCapabilityProbe::$overrides  = ['curl_version' => ['version_number' => 0x074D00, 'features' => CURL_VERSION_SSL]];
        OfflineCurlMultiHandler::$primaryIp = '8.8.8.8';
        $policy                             = new LifecyclePolicy();
        $policy->resolver->addresses        = $addresses;
        [$lease, $driver]                   = $this->lease($policy, $options, 'https://' . $host . '/path');
        if ($sent) {
            self::assertInstanceOf(Response::class, $this->complete($lease, $driver));
            $this->assertReleased($lease, $driver);

            return;
        }
        $driver->tick();
        $reason = $this->rejectReason($lease);
        self::assertInstanceOf(PolicyException::class, $reason);
        self::assertSame('transport_unsupported', $reason->reasonCode());
        self::assertSame([], OfflineCurlMultiHandler::$instances);
        self::assertSame(['allow', 'deny'], array_column($policy->reporter->events, 'decision'));
        self::assertSame([null, 'transport_unsupported'], array_column($policy->reporter->events, 'reasonCode'));
        $this->assertReleased($lease, $driver, 0);
    }

    public static function targetsForALibcurlWithoutIpv6(): iterable
    {
        yield 'only IPv6 addresses' => ['public.example', ['2606:4700:4700::1111', '2606:4700:4700::1001'], [], false];
        yield 'IPv6 chosen by the request' => ['public.example', ['8.8.8.8', '2606:4700:4700::1111'], ['force_ip_resolve' => 'v6'], false];
        yield 'IPv6 literal' => ['[2606:4700:4700::1111]', [], [], false];
        yield 'both families' => ['public.example', ['2606:4700:4700::1111', '8.8.8.8'], [], true];
        yield 'only IPv4 addresses' => ['public.example', ['8.8.8.8'], [], true];
    }

    public static function dnsPins(): iterable
    {
        yield 'v4 and canonical authority' => ['https://PUBLIC.EXAMPLE.:443/path', ['8.8.8.8'], 'public.example:443:8.8.8.8'];
        yield 'v6 pin brackets' => ['https://public.example/path', ['2606:4700:4700::1111'], 'public.example:443:[2606:4700:4700::1111]'];
        yield 'multiple addresses preserve order' => [
            'https://public.example/path',
            ['8.8.8.8', '2606:4700:4700::1111', '1.1.1.1'],
            'public.example:443:8.8.8.8,[2606:4700:4700::1111],1.1.1.1',
        ];
        yield 'custom port' => ['https://public.example:8443/path', ['8.8.8.8'], 'public.example:8443:8.8.8.8'];
        yield 'literal v4 avoids DNS pin' => ['https://8.8.8.8/path', ['8.8.8.8'], null];
        yield 'literal v6 avoids DNS pin' => ['https://[2606:4700:4700::1111]/path', ['2606:4700:4700::1111'], null];
    }

    #[DataProvider('primaryAddresses')]
    public function testStatsValidateConnectedAddressBeforeForwardingCallerCallback(
        array $allowed,
        mixed $primary,
        bool $hasResponse,
        bool $accepted,
    ): void {
        if (!$hasResponse) {
            OfflineCurlMultiHandler::$reject = true;
            OfflineCurlMultiHandler::$reason = new RuntimeException('ordinary no-response transfer failure');
        }
        $policy                                     = new LifecyclePolicy();
        $policy->resolver->addresses                = $allowed;
        $calls                                      = 0;
        OfflineCurlMultiHandler::$primaryIp         = $primary;
        OfflineCurlMultiHandler::$statsHaveResponse = $hasResponse;
        [$lease, $driver]                           = $this->lease(
            $policy,
            [
                'on_stats' => static function (TransferStats $stats) use (&$calls): void {
                    ++$calls;
                },
            ],
        );
        $driver->tick();
        if ($accepted) {
            if ($hasResponse) {
                self::assertInstanceOf(Response::class, $lease->promise()->wait());
            } else {
                self::assertSame(OfflineCurlMultiHandler::$reason, $this->rejectReason($lease));
            }
            self::assertSame(1, $calls);
            self::assertSame([null], array_column($policy->reporter->events, 'reasonCode'));
        } else {
            $error = $this->rejectReason($lease);
            self::assertInstanceOf(PolicyException::class, $error);
            self::assertSame('transport_unsupported', $error->reasonCode());
            self::assertSame(0, $calls);
            // The native handler rejects the transfer with the failure of the check, which the guard raised.
            self::assertSame(['allow', 'deny'], array_column($policy->reporter->events, 'decision'));
            self::assertSame([null, 'transport_unsupported'], array_column($policy->reporter->events, 'reasonCode'));
        }
        self::assertSame(0, OfflineCurlMultiHandler::$instances[0]->cancellations);
        $this->assertReleased($lease, $driver);
    }

    public static function primaryAddresses(): iterable
    {
        yield 'exact v4' => [['8.8.8.8'], '8.8.8.8', true, true];
        yield 'second allowed address' => [['1.1.1.1', '8.8.8.8'], '8.8.8.8', true, true];
        yield 'mapped v4 connected address' => [['8.8.8.8'], '::ffff:8.8.8.8', true, true];
        yield 'canonicalized mapped grant' => [['::ffff:8.8.8.8'], '8.8.8.8', true, true];
        yield 'expanded v6' => [['2606:4700:4700::1111'], '2606:4700:4700:0000:0000:0000:0000:1111', true, true];
        yield 'different v4' => [['8.8.8.8'], '1.1.1.1', true, false];
        yield 'same suffix different v6' => [['2606:4700:4700::1111'], '2606:4700:4701::1111', true, false];
        yield 'invalid address text' => [['8.8.8.8'], 'invalid', true, false];
        yield 'absent address on response' => [['8.8.8.8'], null, true, false];
        yield 'numeric address on response' => [['8.8.8.8'], 42, true, false];
        yield 'empty address on response' => [['8.8.8.8'], '', true, false];
        yield 'no response stats permit missing primary' => [['8.8.8.8'], null, false, true];
        yield 'no response stats permit empty primary' => [['8.8.8.8'], '', false, true];
        yield 'no response from an approved address' => [['8.8.8.8'], '8.8.8.8', false, true];
        yield 'no response from another address' => [['8.8.8.8'], '1.1.1.1', false, false];
    }

    public function testPendingAttemptIsConstructedOnceAcrossTicksAndCancellationReachesInnerOnce(): void
    {
        OfflineCurlMultiHandler::$autoResolve = false;
        [$lease, $driver]                     = $this->lease(new LifecyclePolicy());
        $driver->tick();
        $driver->tick();
        self::assertFalse($lease->settled());
        self::assertSame(PromiseInterface::PENDING, $lease->promise()->getState());
        self::assertCount(1, OfflineCurlMultiHandler::$instances);
        $handler = OfflineCurlMultiHandler::$instances[0];
        self::assertSame(2, $handler->ticks);
        $lease->promise()->cancel();
        $lease->promise()->cancel();
        self::assertSame(1, $handler->cancellations);
        self::assertSame(PromiseInterface::REJECTED, $handler->inner->getState());
        $this->assertReleased($lease, $driver);
    }

    public function testCancellationDuringBodyPreparationNeverStartsNativeTick(): void
    {
        [$lease, $driver]                      = $this->lease(new LifecyclePolicy());
        OfflineCurlMultiHandler::$duringInvoke = static function () use ($lease): void {
            $lease->promise()->cancel();
            self::assertFalse($lease->settled(), 'Native frame still owns cleanup');
        };
        $driver->tick();
        $handler = OfflineCurlMultiHandler::$instances[0];
        self::assertSame(0, $handler->ticks);
        self::assertSame(1, $handler->cancellations);
        self::assertSame(PromiseInterface::REJECTED, $lease->promise()->getState());
        $this->assertReleased($lease, $driver);
    }

    public function testCancellationDuringBodyPreparationQueuesNoCallbackThatHoldsTheTransfer(): void
    {
        [$lease, $driver]                      = $this->lease(new LifecyclePolicy());
        OfflineCurlMultiHandler::$duringInvoke = static function () use ($lease): void {
            $lease->promise()->cancel();
        };
        // The driver would run the queue after its tick.
        $lease->prepare();
        self::assertTrue(Utils::queue()->isEmpty());
        $this->assertReleased($lease, $driver);
    }

    public function testACancelledAttemptReportsNoRefusalWhenItsGrantExpiresAfterwards(): void
    {
        $policy                                = new LifecyclePolicy(null, true);
        [$lease, $driver]                      = $this->lease($policy);
        $checks                                = 0;
        OfflineCurlMultiHandler::$duringInvoke = static function () use ($policy, $lease, &$checks): void {
            $lease->promise()->cancel();
            $policy->clock->duringNow = static function () use ($policy, &$checks): void {
                if (++$checks === 2) {
                    $policy->clock->seconds = 1;
                }
            };
        };
        $driver->tick();
        self::assertSame(1, $checks, 'Nothing is checked for an attempt that ends');
        self::assertSame(['allow'], array_column($policy->reporter->events, 'decision'));
        $this->assertReleased($lease, $driver);
    }

    /** The next tick releases the attempt and sends nothing. */
    public function testACancellationThatFailsInTheNativeLayerIsCompletedWithTheNextTick(): void
    {
        $failure                               = new RuntimeException('native cancellation failure');
        OfflineCurlMultiHandler::$autoResolve  = false;
        OfflineCurlMultiHandler::$duringInvoke = static function (OfflineCurlMultiHandler $handler) use ($failure): void {
            $handler->inner = new class ($failure) extends Promise {
                public function __construct(private readonly RuntimeException $failure)
                {
                    parent::__construct();
                }

                public function cancel(): void
                {
                    throw $this->failure;
                }
            };
        };
        [$lease, $driver] = $this->lease(new LifecyclePolicy());
        $driver->tick();
        $lease->promise()->cancel();
        self::assertSame($failure, $this->rejectReason($lease));
        self::assertFalse($lease->busy(), 'The failed cancellation is no longer running');
        self::assertFalse($lease->settled());
        $driver->tick();
        self::assertSame(1, OfflineCurlMultiHandler::$instances[0]->ticks, 'A cancelled attempt is not driven on');
        $this->assertReleased($lease, $driver);
    }

    public function testACleanupThatEndsTheAttemptOnceMoreRunsOnce(): void
    {
        [$lease, $driver]                       = $this->lease(new LifecyclePolicy());
        $cleanups                               = 0;
        OfflineCurlMultiHandler::$duringCleanup = static function () use ($lease, &$cleanups): void {
            if (++$cleanups === 1) {
                $lease->abandon();
            }
        };
        $this->complete($lease, $driver);
        self::assertSame(1, $cleanups);
        OfflineCurlMultiHandler::$duringCleanup = null;
        $this->assertReleased($lease, $driver);
    }

    public function testCancellationInsideNativeCallbackDefersCleanupUntilTickReturns(): void
    {
        $seen             = [];
        [$lease, $driver] = $this->lease(
            new LifecyclePolicy(),
            [
                'on_headers' => static function () use (&$lease, &$seen): void {
                    $lease->promise()->cancel();
                    // Asserted below: once the promise is cancelled, a failure here no longer reaches the caller.
                    $handler = OfflineCurlMultiHandler::$instances[0];
                    $seen    = ['settled' => $lease->settled(), 'cleanups' => $handler->closes + $handler->destructors];
                },
            ],
        );
        $driver->tick();
        self::assertSame(['settled' => false, 'cleanups' => 0], $seen, 'The native frame still owns the handler');
        self::assertSame(1, OfflineCurlMultiHandler::$instances[0]->cancellations);
        $this->assertReleased($lease, $driver);
    }

    public function testDriverTickFromAnOwnCallbackDuringTheNativeCancellationLeavesCleanupToTheCancellation(): void
    {
        OfflineCurlMultiHandler::$autoResolve          = false;
        OfflineCurlMultiHandler::$emitProgressOnCancel = true;
        $seen                                          = [];
        [$lease, $driver]                              = $this->lease(
            new LifecyclePolicy(),
            [
                'progress' => static function () use (&$seen, &$lease, &$driver): void {
                    // The native layer reports progress while it removes the cancelled transfer. A
                    // callback that sends another guarded request from there ticks the shared driver.
                    $driver->tick();
                    $handler = OfflineCurlMultiHandler::$instances[0];
                    // Asserted below: a failure inside a cancellation only rejects the cancelled promise.
                    $seen[] = [
                        'busy'     => $lease->busy(),
                        'settled'  => $lease->settled(),
                        'cleanups' => $handler->closes + $handler->destructors,
                        'active'   => $driver->counters()['active'],
                    ];
                },
            ],
        );
        $driver->tick();
        self::assertSame([], $seen, 'The pending transfer of this double reports no progress on its own');
        $lease->promise()->cancel();
        self::assertSame([['busy' => true, 'settled' => false, 'cleanups' => 0, 'active' => 1]], $seen);
        $handler = OfflineCurlMultiHandler::$instances[0];
        self::assertSame(1, $handler->ticks);
        self::assertSame(1, $handler->cancellations);
        self::assertFalse($lease->busy());
        self::assertSame(PromiseInterface::REJECTED, $lease->promise()->getState());
        $this->assertReleased($lease, $driver);
    }

    #[DataProvider('preparationCallbacks')]
    public function testReentrantDriverTickDuringPreparationCannotStartASecondNativeAttempt(string $stage): void
    {
        $policy           = new LifecyclePolicy();
        [$lease, $driver] = $this->lease($policy);
        $nested           = 0;
        $seen             = [];
        $callback         = static function () use (&$nested, &$seen, $driver, $lease): void {
            if ($nested++ === 0) {
                // A resolver, reporter, log writer or body stream that sends its own guarded request ticks the shared driver.
                $driver->tick();
                // Asserted below: the policy engine contains a failure that a reporter raises.
                $seen = ['settled' => $lease->settled(), 'busy' => $lease->busy()];
            }
        };
        if ($stage === 'resolver') {
            $policy->resolver->duringResolve = $callback;
        } elseif ($stage === 'reporter') {
            $policy->reporter->duringReport = $callback;
        } else {
            OfflineCurlMultiHandler::$duringInvoke = $callback;
        }
        $response = $this->complete($lease, $driver);
        self::assertSame(1, $nested);
        self::assertSame(['settled' => false, 'busy' => true], $seen, 'The outer preparation frame still owns the attempt');
        self::assertSame(['public.example'], $policy->resolver->calls);
        self::assertSame(['allow'], array_column($policy->reporter->events, 'decision'));
        self::assertCount(1, OfflineCurlMultiHandler::$instances);
        $handler = OfflineCurlMultiHandler::$instances[0];
        self::assertSame($handler->response, $response);
        self::assertSame(1, $handler->ticks);
        $this->assertReleased($lease, $driver);
    }

    public static function preparationCallbacks(): iterable
    {
        foreach (['resolver', 'reporter', 'body preparation'] as $stage) {
            yield $stage => [$stage];
        }
    }

    #[DataProvider('completionCallbackRuns')]
    public function testDriverTickFromThePromiseQueueOfTheNativeTickDrivesTheAttemptAndDefersCleanup(bool $drain): void
    {
        OfflineCurlMultiHandler::$drainAfterCompletion = $drain;
        [$lease, $driver]                              = $this->lease(new LifecyclePolicy());
        $nested                                        = 0;
        $seen                                          = [];
        OfflineCurlMultiHandler::$duringTick           = static function (OfflineCurlMultiHandler $handler) use (&$nested, &$seen, $driver, $lease): void {
            if ($nested++ === 0) {
                // A promise callback that sends another guarded request ticks the shared driver.
                self::assertFalse($lease->busy(), 'The native handler supports a tick from its promise queue');
                $driver->tick();
                // Asserted below: once the nested tick has fulfilled the promise, a failure here no longer reaches the caller.
                $seen[] = [
                    'ticks'    => $handler->ticks,
                    'state'    => $lease->promise()->getState(),
                    'pending'  => $lease->pending(),
                    'settled'  => $lease->settled(),
                    'cleanups' => $handler->closes + $handler->destructors,
                ];
                $driver->tick();
                $seen[] = ['ticks' => $handler->ticks];
            }
        };
        $response = $this->complete($lease, $driver);
        $handler  = OfflineCurlMultiHandler::$instances[0];
        self::assertSame(
            [
                ['ticks' => 2, 'state' => PromiseInterface::FULFILLED, 'pending' => false, 'settled' => false, 'cleanups' => 0],
                ['ticks' => 2],
            ],
            $seen,
            'The nested tick drives the attempt once and leaves its handler to the outer native frame',
        );
        self::assertSame(2, $nested);
        self::assertSame($handler->response, $response);
        self::assertSame(2, $handler->ticks);
        self::assertFalse($lease->busy());
        $this->assertReleased($lease, $driver);
    }

    public static function completionCallbackRuns(): iterable
    {
        yield 'completion callbacks run after the native tick' => [false];
        // Guzzle 7.16.3 and 8.6.2 run the completion callbacks that a native tick surfaces inside that tick,
        // so the nested frame that completes the attempt returns while the outer native frame still runs.
        yield 'native tick runs its completion callbacks' => [true];
    }

    #[DataProvider('ownNativeCallbacks')]
    public function testDriverTickFromAnOwnNativeCallbackCannotReenterTheNativeTick(string $callback): void
    {
        $nested           = 0;
        [$lease, $driver] = $this->lease(
            new LifecyclePolicy(),
            [
                $callback => static function () use (&$nested, &$lease, &$driver): void {
                    // A native callback that sends another guarded request ticks the shared driver.
                    if ($nested++ === 0) {
                        $driver->tick();
                    }
                    self::assertSame(1, OfflineCurlMultiHandler::$instances[0]->ticks, 'The callback has to return first');
                    self::assertTrue($lease->pending());
                    self::assertTrue($lease->busy());
                },
            ],
        );
        $response = $this->complete($lease, $driver);
        $handler  = OfflineCurlMultiHandler::$instances[0];
        self::assertSame(1, $nested);
        self::assertSame($handler->response, $response);
        self::assertSame(1, $handler->ticks);
        self::assertFalse($lease->busy());
        $this->assertReleased($lease, $driver);
    }

    public static function ownNativeCallbacks(): iterable
    {
        foreach (['on_headers', 'progress', 'on_trailers', 'on_stats'] as $callback) {
            yield $callback => [$callback];
        }
    }

    #[DataProvider('callbackOutcomes')]
    public function testAttemptCanBeDrivenAgainOnceItsNativeCallbackHasReturned(bool $throws): void
    {
        [$lease, $driver] = $this->lease(
            new LifecyclePolicy(),
            [
                'progress' => static function (int $total) use ($throws): void {
                    if ($throws && $total === 1) {
                        throw new RuntimeException('offline progress failure');
                    }
                },
            ],
        );
        $nested                              = 0;
        $seen                                = [];
        OfflineCurlMultiHandler::$duringTick = static function (OfflineCurlMultiHandler $handler) use (&$nested, &$seen, $driver, $lease): void {
            if ($nested++ === 0) {
                try {
                    // An earlier native callback of this attempt has run and returned.
                    $handler->leaf['progress'](1, 0, 0, 0);
                } catch (RuntimeException) {
                }
                self::assertFalse($lease->busy(), 'Only a running callback blocks the attempt');
                $driver->tick();
                // Asserted below: once the nested tick has fulfilled the promise, a failure here no longer reaches the caller.
                $seen = ['ticks' => $handler->ticks, 'state' => $lease->promise()->getState()];
            }
        };
        $response = $this->complete($lease, $driver);
        self::assertSame(['ticks' => 2, 'state' => PromiseInterface::FULFILLED], $seen, 'The nested tick drove the attempt');
        self::assertSame(OfflineCurlMultiHandler::$instances[0]->response, $response);
        self::assertSame(2, OfflineCurlMultiHandler::$instances[0]->ticks);
        $this->assertReleased($lease, $driver);
    }

    public static function callbackOutcomes(): iterable
    {
        yield 'callback returned' => [false];
        yield 'callback failed' => [true];
    }

    public function testDriverTickWhileANativeFailureIsReportedCannotReenterTheNativeTick(): void
    {
        // The guard refuses a second native handle, and the refusal leaves the tick.
        OfflineCurlMultiHandler::$duringTick = static function (OfflineCurlMultiHandler $handler): void {
            $factory = $handler->constructorOptions['handle_factory'];
            $factory->release($factory->create($handler->request, []));
            $factory->create($handler->request, []);
        };
        $policy                         = new LifecyclePolicy();
        [$lease, $driver]               = $this->lease($policy);
        $nested                         = 0;
        $seen                           = [];
        $policy->reporter->duringReport = static function (DecisionEvent $event) use (&$nested, &$seen, $driver, $lease): void {
            if ($event->decision === 'deny') {
                // A reporter that sends its own guarded request ticks the shared driver.
                if ($nested++ === 0) {
                    $driver->tick();
                }
                // Asserted below: the policy engine contains a failure that a reporter raises.
                $seen[] = ['ticks' => OfflineCurlMultiHandler::$instances[0]->ticks, 'busy' => $lease->busy()];
            }
        };
        $driver->tick();
        self::assertSame(1, $nested);
        self::assertSame([['ticks' => 1, 'busy' => true]], $seen);
        self::assertInstanceOf(PolicyException::class, $this->rejectReason($lease));
        self::assertSame(1, OfflineCurlMultiHandler::$instances[0]->ticks);
        $this->assertReleased($lease, $driver);
    }

    public function testAwaitFromAnOwnNativeCallbackFailsInsteadOfSpinning(): void
    {
        [$lease, $driver] = $this->lease(
            new LifecyclePolicy(),
            [
                'on_headers' => static function () use (&$lease): void {
                    $lease->promise()->wait();
                },
            ],
        );
        $driver->tick();
        $error = $this->rejectReason($lease);
        self::assertInstanceOf(LogicException::class, $error);
        self::assertSame('A transfer cannot be awaited while it is being prepared or one of its callbacks is running', $error->getMessage());
        self::assertSame(1, OfflineCurlMultiHandler::$instances[0]->ticks);
        self::assertSame(1, OfflineCurlMultiHandler::$instances[0]->cancellations);
        $this->assertReleased($lease, $driver);
    }

    public function testAwaitFromTheResolverStopsTheAttemptBeforeItIsSent(): void
    {
        $policy                          = new LifecyclePolicy();
        [$lease, $driver]                = $this->lease($policy);
        $caught                          = null;
        $policy->resolver->duringResolve = static function () use ($lease, &$caught): void {
            try {
                $lease->promise()->wait();
            } catch (LogicException $error) {
                // A callback that recovers from the failed wait must not keep the rejected attempt alive.
                $caught = $error;
            }
        };
        $driver->tick();
        self::assertInstanceOf(LogicException::class, $caught);
        self::assertSame($caught, $this->rejectReason($lease));
        self::assertSame(['public.example'], $policy->resolver->calls);
        self::assertSame([], OfflineCurlMultiHandler::$instances, 'A rejected attempt must not be sent');
        self::assertSame(['allow'], array_column($policy->reporter->events, 'decision'), 'A failed wait is not a policy decision');
        $this->assertReleased($lease, $driver, 0);
    }

    #[DataProvider('ownNativeCallbacks')]
    public function testAwaitFromAnOwnNativeCallbackStopsTheAttemptEvenWhenTheCallbackRecovers(string $callback): void
    {
        $caught           = null;
        [$lease, $driver] = $this->lease(
            new LifecyclePolicy(),
            [
                $callback => static function () use (&$lease, &$caught): void {
                    try {
                        $lease->promise()->wait();
                    } catch (LogicException $error) {
                        $caught = $error;
                    }
                },
            ],
        );
        $driver->tick();
        self::assertInstanceOf(LogicException::class, $caught);
        self::assertSame($caught, $this->rejectReason($lease));
        $handler = OfflineCurlMultiHandler::$instances[0];
        self::assertSame(1, $handler->ticks);
        self::assertSame(1, $handler->cancellations, 'The native transfer of a rejected attempt is cancelled');
        $this->assertReleased($lease, $driver);
    }

    public function testAwaitFromThePromiseQueueOfTheNativeTickOfTheAwaitedAttemptCompletesIt(): void
    {
        $policy           = new LifecyclePolicy();
        [$first, $driver] = $this->lease($policy);
        $second           = new TransferLease($driver, $policy->engine, $policy->registry->newContext(), new Request('GET', 'https://public.example/second'), []);
        $insideSecond     = null;
        $combined         = $first->promise()->then(
            static function () use ($second, &$insideSecond): mixed {
                // The handler of the second attempt runs the promise queue, so this callback of the
                // first attempt runs inside the native tick of the attempt it waits for.
                $insideSecond = OfflineCurlMultiHandler::$instances[1]->insideTick;

                return $second->promise()->wait();
            },
        );
        $response = $combined->wait();
        self::assertTrue($insideSecond);
        self::assertCount(2, OfflineCurlMultiHandler::$instances);
        [$firstHandler, $secondHandler] = OfflineCurlMultiHandler::$instances;
        self::assertSame($secondHandler->response, $response);
        self::assertSame(1, $firstHandler->ticks);
        self::assertSame(2, $secondHandler->ticks, 'The wait drove the attempt from its promise queue');
        self::assertSame(0, $secondHandler->cancellations);
        self::assertSame(
            ['created' => 2, 'released' => 2, 'active' => 0, 'peak' => 2, 'nativeConstructed' => 2],
            $driver->counters(),
        );
        foreach (OfflineCurlMultiHandler::$instances as $handler) {
            self::assertNotContains(true, array_merge($handler->closeInsideTick, $handler->destructorInsideTick));
        }
    }

    public function testNestedAwaitFromThePromiseQueueKeepsDrivingTheAttemptWhoseNativeTickRunsIt(): void
    {
        $policy                              = new LifecyclePolicy();
        [$first, $driver]                    = $this->lease($policy);
        $second                              = new TransferLease($driver, $policy->engine, $policy->registry->newContext(), new Request('GET', 'https://public.example/second'), []);
        $hold                                = true;
        OfflineCurlMultiHandler::$duringTick = static function (OfflineCurlMultiHandler $handler) use (&$hold): void {
            // The second attempt stays pending until the test lets it complete.
            OfflineCurlMultiHandler::$autoResolve = !$hold || $handler->request?->getUri()->getPath() !== '/second';
        };
        $nested   = [];
        $callback = $first->promise()->then(
            static function () use (&$nested, $driver, $policy, $second): void {
                // This callback runs inside the native tick of the second attempt and sends
                // synchronous requests of its own. The second attempt must not stand still for them.
                $secondHandler = OfflineCurlMultiHandler::$instances[1];
                self::assertTrue($secondHandler->insideTick);
                self::assertSame(1, $secondHandler->ticks);
                foreach ([2, 3] as $ticks) {
                    $lease    = new TransferLease($driver, $policy->engine, $policy->registry->newContext(), new Request('GET', 'https://public.example/nested'), []);
                    $nested[] = $lease;
                    $lease->promise()->wait();
                    self::assertSame($ticks, $secondHandler->ticks, 'The pending attempt is driven while each nested request is awaited');
                    self::assertTrue($second->pending());
                    self::assertFalse($second->busy(), 'A nested tick hands the attempt back to the native tick that runs this callback');
                }
            },
        );
        $driver->tick();
        // A failed assertion inside a promise callback only rejects the derived promise.
        $callback->wait();
        self::assertCount(2, $nested);
        self::assertTrue($nested[0]->settled());
        self::assertTrue($nested[1]->settled());
        self::assertSame(PromiseInterface::PENDING, $second->promise()->getState());
        $hold = false;
        self::assertSame(OfflineCurlMultiHandler::$instances[1]->response, $second->promise()->wait());
        self::assertSame(
            ['created' => 4, 'released' => 4, 'active' => 0, 'peak' => 2, 'nativeConstructed' => 4],
            $driver->counters(),
        );
    }

    public function testOnlyASoleAwaitedAttemptWaitsForSocketActivity(): void
    {
        [$lease, $driver] = $this->lease(new LifecyclePolicy());
        $response         = $lease->promise()->wait();
        $handler          = OfflineCurlMultiHandler::$instances[0];
        self::assertSame($handler->response, $response);
        self::assertSame(0.01, $handler->constructorOptions['select_timeout']);
        $this->assertReleased($lease, $driver);
    }

    public function testAwaitedAttemptKeepsTheShortPollWhileAnotherAttemptIsPending(): void
    {
        $policy           = new LifecyclePolicy();
        [$first, $driver] = $this->lease($policy);
        $second           = new TransferLease($driver, $policy->engine, $policy->registry->newContext(), new Request('GET', 'https://public.example/second'), []);
        $first->promise()->wait();
        self::assertCount(2, OfflineCurlMultiHandler::$instances);
        foreach (OfflineCurlMultiHandler::$instances as $handler) {
            self::assertSame(0.001, $handler->constructorOptions['select_timeout']);
        }
        self::assertTrue($first->settled());
        self::assertTrue($second->settled());
        self::assertSame(0, $driver->counters()['active']);
    }

    public function testARetryFromACompletionCallbackInsideTheNativeTickWaitsForSocketActivity(): void
    {
        OfflineCurlMultiHandler::$drainAfterCompletion = true;
        $policy                                        = new LifecyclePolicy();
        [$first, $driver]                              = $this->lease($policy);
        $retry                                         = null;
        $combined                                      = $first->promise()->then(
            static function () use (&$retry, $driver, $policy, $first): mixed {
                // The native handler runs this completion callback inside the tick of the first
                // attempt. That attempt is settled for its caller but still registered.
                self::assertFalse($first->settled());
                self::assertFalse($first->pending());
                self::assertSame(1, $driver->counters()['active']);
                $retry = new TransferLease($driver, $policy->engine, $policy->registry->newContext(), new Request('GET', 'https://public.example/retry'), []);

                return $retry->promise()->wait();
            },
        );
        $driver->tick();
        self::assertInstanceOf(TransferLease::class, $retry);
        self::assertCount(2, OfflineCurlMultiHandler::$instances);
        [$firstHandler, $retryHandler] = OfflineCurlMultiHandler::$instances;
        self::assertSame(0.001, $firstHandler->constructorOptions['select_timeout'], 'A manually ticked attempt polls');
        self::assertSame(0.01, $retryHandler->constructorOptions['select_timeout'], 'No other caller still waits for a result');
        self::assertSame($retryHandler->response, $combined->wait());
        self::assertSame(
            ['created' => 2, 'released' => 2, 'active' => 0, 'peak' => 2, 'nativeConstructed' => 2],
            $driver->counters(),
        );
    }

    public function testNestedAwaitDuringResolutionReturnsTheWaitToTheOuterAttempt(): void
    {
        $policy                          = new LifecyclePolicy();
        [$outer, $driver]                = $this->lease($policy);
        $nested                          = null;
        $policy->resolver->duringResolve = static function () use (&$nested, $driver, $policy): void {
            if ($nested instanceof TransferLease) {
                return;
            }
            $nested = new TransferLease($driver, $policy->engine, $policy->registry->newContext(), new Request('GET', 'https://public.example/nested'), []);
            $nested->promise()->wait();
        };
        $outer->promise()->wait();
        self::assertInstanceOf(TransferLease::class, $nested);
        self::assertCount(2, OfflineCurlMultiHandler::$instances);
        [$nestedHandler, $outerHandler] = OfflineCurlMultiHandler::$instances;
        self::assertSame('/nested', $nestedHandler->request?->getUri()->getPath());
        self::assertSame('/path', $outerHandler->request?->getUri()->getPath());
        self::assertSame(0.001, $nestedHandler->constructorOptions['select_timeout'], 'The outer attempt is still pending');
        self::assertSame(0.01, $outerHandler->constructorOptions['select_timeout'], 'The wait returned to the outer attempt');
        self::assertSame(['public.example', 'public.example'], $policy->resolver->calls);
        self::assertSame(
            ['created' => 2, 'released' => 2, 'active' => 0, 'peak' => 2, 'nativeConstructed' => 2],
            $driver->counters(),
        );
    }

    public function testFailedNestedAwaitReturnsTheWaitToTheOuterAttempt(): void
    {
        $policy           = new LifecyclePolicy();
        [$first, $driver] = $this->lease(
            $policy,
            [
                'on_headers' => static function () use (&$first): void {
                    // The first attempt awaits itself from its own native callback while the outer one is awaited.
                    $first->promise()->wait();
                },
            ],
        );
        // The delay lets the outer attempt be prepared after the first one has failed, on a busy machine as well.
        $outer    = new TransferLease($driver, $policy->engine, $policy->registry->newContext(), new Request('GET', 'https://public.example/outer'), ['delay' => 100]);
        $response = $outer->promise()->wait();
        self::assertCount(2, OfflineCurlMultiHandler::$instances);
        [$firstHandler, $outerHandler] = OfflineCurlMultiHandler::$instances;
        self::assertSame($outerHandler->response, $response);
        $error = $this->rejectReason($first);
        self::assertInstanceOf(LogicException::class, $error);
        self::assertSame('A transfer cannot be awaited while it is being prepared or one of its callbacks is running', $error->getMessage());
        self::assertSame('/path', $firstHandler->request?->getUri()->getPath());
        self::assertSame('/outer', $outerHandler->request?->getUri()->getPath());
        self::assertSame(0.001, $firstHandler->constructorOptions['select_timeout'], 'Only the outer attempt is awaited');
        self::assertSame(0.01, $outerHandler->constructorOptions['select_timeout'], 'The failed wait returned to the outer attempt');
        self::assertSame(
            ['created' => 2, 'released' => 2, 'active' => 0, 'peak' => 2, 'nativeConstructed' => 2],
            $driver->counters(),
        );
    }

    public function testAPromiseCallbackThatAwaitsATransferDuringItsPreparationFailsAndStopsIt(): void
    {
        $policy           = new LifecyclePolicy();
        [$first, $driver] = $this->lease($policy);
        $first->promise()->wait();
        $second                         = new TransferLease($driver, $policy->engine, $policy->registry->newContext(), new Request('GET', 'https://public.example/second'), []);
        $caught                         = null;
        $nested                         = 0;
        $policy->reporter->duringReport = static function () use (&$nested, &$caught, $first, $second, $driver): void {
            if ($nested++ !== 0) {
                return;
            }
            // A promise callback of the finished transfer waits for the second one, and the decision
            // reporter of the second transfer drives the shared driver for its own guarded request.
            $first->promise()->then(static function () use ($second, &$caught): void {
                try {
                    $second->promise()->wait();
                } catch (LogicException $error) {
                    $caught = $error;
                }
            });
            $driver->tick();
        };
        $driver->tick();
        self::assertInstanceOf(LogicException::class, $caught);
        self::assertSame('A transfer cannot be awaited while it is being prepared or one of its callbacks is running', $caught->getMessage());
        self::assertSame($caught, $this->rejectReason($second));
        self::assertCount(1, OfflineCurlMultiHandler::$instances, 'A transfer that fails in its preparation is never sent');
        self::assertSame(['allow', 'allow'], array_column($policy->reporter->events, 'decision'));
        $counters = $driver->counters();
        self::assertSame([2, 2, 0, 1], [$counters['created'], $counters['released'], $counters['active'], $counters['nativeConstructed']]);
    }

    public function testAFailureThatLeavesThePromiseQueueDuringAWaitStopsTheAwaitedTransfer(): void
    {
        OfflineCurlMultiHandler::$autoResolve = false;
        [$lease, $driver]                     = $this->lease(new LifecyclePolicy());
        $failure                              = new LogicException('The promise is already rejected.');
        $queued                               = 0;
        OfflineCurlMultiHandler::$duringTick  = static function () use (&$queued, $failure): void {
            // Stands for guzzlehttp/promises before 2.6.2 and 3.1.2: the failure of a promise callback
            // that settles its own promise leaves the queue when the driver runs it after the native tick.
            if ($queued++ === 0) {
                Utils::queue()->add(static function () use ($failure): void {
                    throw $failure;
                });
            }
        };
        try {
            $lease->promise()->wait();
            self::fail('The wait has to end with the failure that left the queue');
        } catch (LogicException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(0, $driver->counters()['active'], 'The awaited attempt must not stay registered');
        $handler = OfflineCurlMultiHandler::$instances[0];
        self::assertSame(1, $handler->ticks);
        self::assertSame(1, $handler->cancellations, 'The native transfer of the failed wait is cancelled');
        self::assertSame($failure, $this->rejectReason($lease));
        $this->assertReleased($lease, $driver);
    }

    public function testAFailureThatLeavesThePromiseQueueLeavesOtherTransfersRegistered(): void
    {
        OfflineCurlMultiHandler::$autoResolve = false;
        $policy                               = new LifecyclePolicy();
        [$awaited, $driver]                   = $this->lease($policy);
        $other                                = new TransferLease($driver, $policy->engine, $policy->registry->newContext(), new Request('GET', 'https://public.example/other'), []);
        $failure                              = new LogicException('The promise is already rejected.');
        $queued                               = 0;
        OfflineCurlMultiHandler::$duringTick  = static function () use (&$queued, $failure): void {
            if ($queued++ === 1) {
                Utils::queue()->add(static function () use ($failure): void {
                    throw $failure;
                });
            }
        };
        try {
            $awaited->promise()->wait();
            self::fail('The wait has to end with the failure that left the queue');
        } catch (LogicException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(['created' => 2, 'released' => 1, 'active' => 1], array_intersect_key($driver->counters(), ['created' => 0, 'released' => 0, 'active' => 0]));
        self::assertSame(PromiseInterface::PENDING, $other->promise()->getState());
        self::assertSame([1, 0], array_map(static fn (OfflineCurlMultiHandler $handler): int => $handler->cancellations, OfflineCurlMultiHandler::$instances));
        $other->promise()->cancel();
        self::assertSame(0, $driver->counters()['active']);
    }

    public function testCancellationDuringTheLastPolicyCheckNeverStartsTheNativeTick(): void
    {
        $policy                                = new LifecyclePolicy(null, true);
        [$lease, $driver]                      = $this->lease($policy);
        $checks                                = 0;
        OfflineCurlMultiHandler::$duringInvoke = static function () use ($policy, $lease, &$checks): void {
            // Once the native request exists, the expiring endpoint is checked at the end of the
            // preparation and a last time directly before the first native tick.
            $policy->clock->duringNow = static function () use ($lease, &$checks): void {
                if (++$checks === 2) {
                    $lease->promise()->cancel();
                }
            };
        };
        $driver->tick();
        self::assertSame(2, $checks);
        self::assertCount(1, OfflineCurlMultiHandler::$instances);
        $handler = OfflineCurlMultiHandler::$instances[0];
        self::assertSame(0, $handler->ticks, 'A cancelled attempt must not reach the native tick');
        self::assertSame(1, $handler->cancellations);
        self::assertSame(PromiseInterface::REJECTED, $lease->promise()->getState());
        self::assertCount(1, $policy->reporter->events, 'Cancellation is not a policy decision');
        $this->assertReleased($lease, $driver);
    }

    #[DataProvider('preparationChanges')]
    public function testCallerPreparationCannotIntroduceProxyOrExpireEndpointBeforeFirstTick(
        string $change,
        string $reason,
    ): void {
        $policy                                = new LifecyclePolicy(null, true);
        [$lease, $driver]                      = $this->lease($policy);
        OfflineCurlMultiHandler::$duringInvoke = static function () use ($policy, $change): void {
            if ($change === 'expire') {
                $policy->clock->seconds = 1;
            } else {
                putenv('https_proxy=http://synthetic.invalid:9');
            }
        };
        $driver->tick();
        $error = $this->rejectReason($lease);
        self::assertInstanceOf(PolicyException::class, $error);
        self::assertSame($reason, $error->reasonCode());
        $handler = OfflineCurlMultiHandler::$instances[0];
        self::assertSame(0, $handler->ticks);
        self::assertSame(1, $handler->cancellations);
        self::assertSame(['allow', 'deny'], array_column($policy->reporter->events, 'decision'));
        $this->assertReleased($lease, $driver);
    }

    public static function preparationChanges(): iterable
    {
        yield 'grant expiry' => ['expire', 'grant_invalid'];
        yield 'introduced process proxy' => ['proxy', 'proxy_unsupported'];
    }

    public function testReentrantAllowReporterCancellationDoesNotConstructNativeHandler(): void
    {
        $policy                         = new LifecyclePolicy();
        [$lease, $driver]               = $this->lease($policy);
        $policy->reporter->duringReport = static function (DecisionEvent $event) use ($lease): void {
            if ($event->decision === 'allow') {
                $lease->promise()->cancel();
            }
        };
        $driver->tick();
        self::assertSame([], OfflineCurlMultiHandler::$instances);
        self::assertSame(PromiseInterface::REJECTED, $lease->promise()->getState());
        $this->assertReleased($lease, $driver, 0);
    }

    public function testPolicyDenialIsReportedOnceBeforeNativeConstruction(): void
    {
        $policy                      = new LifecyclePolicy();
        $policy->resolver->addresses = ['10.1.2.3'];
        [$lease, $driver]            = $this->lease($policy);
        $driver->tick();
        $error = $this->rejectReason($lease);
        self::assertInstanceOf(PolicyException::class, $error);
        self::assertSame('address_forbidden', $error->reasonCode());
        self::assertSame(['deny'], array_column($policy->reporter->events, 'decision'));
        self::assertSame([], OfflineCurlMultiHandler::$instances);
        $this->assertReleased($lease, $driver, 0);
    }

    #[DataProvider('nativeFailures')]
    public function testNativeAndUserCallbackFailuresKeepExactReasonAndReleaseOnce(
        string $stage,
        bool $policyError,
        bool $progressLeavesTick = false,
    ): void {
        $policy  = new LifecyclePolicy();
        $error   = $policyError ? new PolicyException('option_forbidden') : new RuntimeException('ordinary offline callback failure');
        $options = [];
        if ($stage === 'constructor') {
            OfflineCurlMultiHandler::$constructorError = $error;
        } elseif ($stage === 'tick') {
            OfflineCurlMultiHandler::$tickError = $error;
        } elseif ($stage === 'inner') {
            OfflineCurlMultiHandler::$reject = true;
            OfflineCurlMultiHandler::$reason = $error;
        } else {
            $options[$stage] = static function () use ($error): never {
                throw $error;
            };
        }
        OfflineCurlMultiHandler::$progressLeavesTick = $progressLeavesTick;
        [$lease, $driver]                            = $this->lease($policy, $options);
        $driver->tick();
        $reason = $this->rejectReason($lease);
        // The native handler wraps a failure of on_headers, on_trailers and, on Guzzle 8, progress. On Guzzle 7
        // before 7.17.5 a failure of progress leaves its tick. The guard keeps the reason that settles the native
        // transfer.
        $wrapped = in_array($stage, ['on_headers', 'on_trailers'], true) || $stage === 'progress' && RuntimeSupport::major() === 8;
        if ($wrapped) {
            self::assertSame(OfflineCurlMultiHandler::$instances[0]->callbackFailure, $reason);
            self::assertSame($error, $reason->getPrevious());
        } else {
            self::assertSame($error, $reason);
        }
        // Before the attempt starts, a policy failure refuses its request. Afterwards the attempt reports only
        // the refusals that the guard raises itself, and none of these failures is one.
        self::assertSame(
            $policyError && $stage === 'constructor' ? [null, 'option_forbidden'] : [null],
            array_column($policy->reporter->events, 'reasonCode'),
        );
        if ($stage !== 'constructor') {
            // Only a failure that leaves the tick leaves a native transfer behind that has to be cancelled.
            $leftTick = $stage === 'tick' || $progressLeavesTick;
            self::assertSame($leftTick ? 1 : 0, OfflineCurlMultiHandler::$instances[0]->cancellations);
        }
        $this->assertReleased($lease, $driver, $stage === 'constructor' ? 0 : 1);
    }

    /** Guzzle writes of three attempts, blames the body and advises to use the debug option. The lease has sent the request once. */
    #[DataProvider('failuresOfTheOnlyAttempt')]
    public function testTheTextOfAFailureNamesItsCause(int $errno, ?string $cause): void
    {
        $native      = new CurlFactory(0);
        $easy        = $native->create(new Request('POST', 'http://public.example/orders', [], 'order'), ['proxy' => '', '_curl_retries' => 2]);
        $easy->errno = $errno;
        $failure     = null;
        CurlFactory::finish(static fn (): never => self::fail('Guzzle repeats the request'), $easy, $native)
            ->then(null, static function (mixed $error) use (&$failure): void {
                $failure = $error;
            });
        Utils::queue()->run();
        self::assertInstanceOf(RequestException::class, $failure);
        $text = $failure->getMessage();
        self::assertSame($cause !== null, str_contains($text, 'was retried 3 times'), $text);
        OfflineCurlMultiHandler::$reject = true;
        OfflineCurlMultiHandler::$reason = $failure;
        [$lease, $driver]                = $this->lease(new LifecyclePolicy());
        $driver->tick();
        self::assertSame($failure, $this->rejectReason($lease));
        self::assertSame(
            $cause === null ? $text : 'cURL error ' . $errno . ': ' . $cause . ' (see https://curl.se/libcurl/c/libcurl-errors.html) for http://public.example/orders',
            $failure->getMessage(),
        );
        $this->assertReleased($lease, $driver);
    }

    public static function failuresOfTheOnlyAttempt(): iterable
    {
        yield 'the server broke off its answer' => [0, 'The connection closed before a complete response header block was received'];
        yield 'the body was asked for again' => [65, 'cURL had to send the body of the request once more and was unable to rewind it'];
        yield 'any other failure' => [CURLE_WRITE_ERROR, null];
    }

    public static function nativeFailures(): iterable
    {
        foreach (['constructor', 'tick', 'inner', 'on_headers', 'progress', 'on_trailers', 'on_stats'] as $stage) {
            yield $stage . ' ordinary' => [$stage, false];
            yield $stage . ' policy' => [$stage, true];
        }
        if (RuntimeSupport::major() !== 8) {
            yield 'progress before Guzzle 7.17.5 ordinary' => ['progress', false, true];
            yield 'progress before Guzzle 7.17.5 policy' => ['progress', true, true];
        }
    }

    public function testAFailedReportOfARefusalInsideTheNativeHandlerStillSettlesAndReleasesTheTransfer(): void
    {
        $policy                             = new LifecyclePolicy();
        OfflineCurlMultiHandler::$primaryIp = '1.1.1.1';
        $reports                            = 0;
        [$lease, $driver]                   = $this->lease(
            $policy,
            [
                'on_headers' => static function () use ($policy, &$reports): void {
                    // The report of the refused address reads the clock. The promise library drops a failure of the
                    // callback that handles the native rejection, so it must not stop the transfer from settling.
                    $policy->clock->duringNow = static function () use (&$reports): never {
                        ++$reports;

                        throw new RuntimeException('clock failure while the refusal is reported');
                    };
                },
            ],
        );
        $driver->tick();
        $reason = $this->rejectReason($lease);
        self::assertInstanceOf(PolicyException::class, $reason);
        self::assertSame('transport_unsupported', $reason->reasonCode());
        self::assertSame(1, $reports, 'The report of the refusal has to fail');
        self::assertSame(['allow'], array_column($policy->reporter->events, 'decision'));
        $this->assertReleased($lease, $driver);
    }

    /** A failure whose trace holds the native options must not keep the finished transfer alive. */
    public function testTheAddressCheckHandedToTheNativeHandlerDoesNotHoldTheTransfer(): void
    {
        [, $driver] = $this->lease(new LifecyclePolicy());
        $driver->tick();
        self::assertNull((new ReflectionFunction(OfflineCurlMultiHandler::$instances[0]->leaf['on_stats']))->getClosureThis());
    }

    /** Guzzle repeats some transfers with a second native handle. The guard refuses it and reports that refusal. */
    public function testTheRefusalOfASecondNativeHandleIsReported(): void
    {
        OfflineCurlMultiHandler::$duringTick = static function (OfflineCurlMultiHandler $handler): void {
            $factory = $handler->constructorOptions['handle_factory'];
            $factory->release($factory->create($handler->request, []));
            try {
                $factory->create($handler->request, []);
                self::fail('A second native handle was admitted');
            } catch (PolicyException $error) {
                $handler->inner->reject($error);
            }
        };
        $policy           = new LifecyclePolicy();
        [$lease, $driver] = $this->lease($policy);
        $driver->tick();
        self::assertInstanceOf(PolicyException::class, $this->rejectReason($lease));
        self::assertSame([['allow', null], ['deny', 'transport_unsupported']], array_map(static fn (DecisionEvent $event): array => [$event->decision, $event->reasonCode], $policy->reporter->events));
        $this->assertReleased($lease, $driver);
    }

    /** The native handler can both settle the transfer with a refusal and let it leave the tick. */
    public function testARefusalThatSettlesTheTransferAndLeavesTheTickIsReportedOnce(): void
    {
        OfflineCurlMultiHandler::$duringTick = static function (OfflineCurlMultiHandler $handler): never {
            $refusal = $handler->constructorOptions['handle_factory']->refuse();
            $handler->inner->reject($refusal);
            Utils::queue()->run();

            throw $refusal;
        };
        $policy           = new LifecyclePolicy();
        [$lease, $driver] = $this->lease($policy);
        $driver->tick();
        self::assertInstanceOf(PolicyException::class, $this->rejectReason($lease));
        self::assertSame(['allow', 'deny'], array_column($policy->reporter->events, 'decision'));
        $this->assertReleased($lease, $driver);
    }

    /** A handle that waits for another request would keep the connection of this one open. */
    public function testAReleasedNativeHandleIsNotKept(): void
    {
        $handle                              = null;
        OfflineCurlMultiHandler::$duringTick = static function (OfflineCurlMultiHandler $handler) use (&$handle): void {
            $factory = $handler->constructorOptions['handle_factory'];
            $easy    = $factory->create($handler->request, []);
            $handle  = WeakReference::create($easy->handle);
            $factory->release($easy);
        };
        [$lease, $driver] = $this->lease(new LifecyclePolicy());
        $this->complete($lease, $driver);
        self::assertInstanceOf(WeakReference::class, $handle);
        self::assertNull($handle->get());
        $this->assertReleased($lease, $driver);
    }

    /**
     * A caller callback that sends a nested request and lets its refusal propagate ends the outer transfer with
     * it. The outer request was allowed and sent, so the transfer adds no event, whether the refusal settles the
     * native transfer (on_stats, and progress from Guzzle 7.17.5 on) or leaves the tick (progress before it). On
     * Guzzle 8 the native handler wraps a failure of progress.
     */
    #[DataProvider('rethrowingCallbacks')]
    public function testARefusalThrownByACallerCallbackAddsNoEventOfTheTransfer(string $callback, bool $progressLeavesTick = false): void
    {
        OfflineCurlMultiHandler::$progressLeavesTick = $progressLeavesTick;
        $policy                                      = new LifecyclePolicy();
        $nested                                      = null;
        [$lease, $driver]                            = $this->lease(
            $policy,
            [
                $callback => static function () use ($policy, &$nested): void {
                    try {
                        $policy->engine->plan(new Request('GET', 'https://10.1.2.3/nested'), $policy->registry->newContext());
                    } catch (PolicyException $error) {
                        $nested = $error;

                        throw $error;
                    }
                },
            ],
        );
        $driver->tick();
        $reason = $this->rejectReason($lease);
        self::assertInstanceOf(PolicyException::class, $nested);
        self::assertSame($nested, $reason instanceof PolicyException ? $reason : $reason->getPrevious());
        self::assertSame(
            [['allow', null, 'public.example'], ['deny', 'address_forbidden', '10.1.2.3']],
            array_map(static fn (DecisionEvent $event): array => [$event->decision, $event->reasonCode, $event->host], $policy->reporter->events),
        );
        $this->assertReleased($lease, $driver);
    }

    public static function rethrowingCallbacks(): iterable
    {
        yield 'on_stats' => ['on_stats'];
        yield 'progress' => ['progress'];
        if (RuntimeSupport::major() !== 8) {
            yield 'progress before Guzzle 7.17.5' => ['progress', true];
        }
    }

    /**
     * The refusal settles the attempt before it is reported. A failure of the report, here of the clock,
     * neither leaves the refused attempt pending nor ends the wait for another transfer.
     */
    public function testAFailedReportOfARefusalThatLeavesTheTickStillSettlesItAndSparesOtherWaits(): void
    {
        $policy                         = new LifecyclePolicy();
        [$refused, $driver]             = $this->lease($policy);
        $policy->reporter->duringReport = static function (DecisionEvent $event) use ($policy): void {
            if ($event->decision !== 'allow' || count($policy->reporter->events) !== 2) {
                return;
            }
            // Both attempts are allowed; a process proxy then refuses the first one before it is sent.
            putenv('https_proxy=http://synthetic.invalid:9');
            $policy->clock->duringNow = static function () use ($policy): never {
                putenv('https_proxy');
                $policy->clock->duringNow = null;

                throw new RuntimeException('clock failure while the refusal is reported');
            };
        };
        $awaited = new TransferLease($driver, $policy->engine, $policy->registry->newContext(), new Request('GET', 'https://public.example/other'), []);
        $driver->waitFor($awaited);
        self::assertSame(PromiseInterface::FULFILLED, $awaited->promise()->getState());
        self::assertTrue($refused->settled());
        $reason = $this->rejectReason($refused);
        self::assertInstanceOf(PolicyException::class, $reason);
        self::assertSame('proxy_unsupported', $reason->reasonCode());
        self::assertNull($policy->clock->duringNow, 'The report of the refusal has to fail');
        self::assertSame(['allow', 'allow'], array_column($policy->reporter->events, 'decision'));
        self::assertSame(['created' => 2, 'released' => 2, 'active' => 0, 'peak' => 2, 'nativeConstructed' => 2], $driver->counters());
    }

    #[DataProvider('outerSettlements')]
    public function testExternallySettledOuterPromiseDoesNotChangeOnLaterInnerCompletion(
        bool $outerReject,
        bool $innerReject,
    ): void {
        OfflineCurlMultiHandler::$autoResolve = false;
        [$lease, $driver]                     = $this->lease(new LifecyclePolicy());
        $driver->tick();
        $handler  = OfflineCurlMultiHandler::$instances[0];
        $external = $outerReject ? new RuntimeException('outer reason') : new Response(202);
        if ($outerReject) {
            $lease->promise()->reject($external);
        } else {
            $lease->promise()->resolve($external);
        }
        if ($innerReject) {
            $handler->inner->reject(new RuntimeException('later inner reason'));
        } else {
            $handler->inner->resolve(new Response(204));
        }
        Utils::queue()->run();
        if ($outerReject) {
            self::assertSame($external, $this->rejectReason($lease));
        } else {
            self::assertSame($external, $lease->promise()->wait());
        }
        $this->assertReleased($lease, $driver);
    }

    public static function outerSettlements(): iterable
    {
        foreach ([false, true] as $outer) {
            foreach ([false, true] as $inner) {
                yield (int) $outer . '-' . (int) $inner => [$outer, $inner];
            }
        }
    }

    public function testProcessProxyIntroducedAfterFirstTickCannotReconfigureStartedAttempt(): void
    {
        $policy                               = new LifecyclePolicy();
        OfflineCurlMultiHandler::$autoResolve = false;
        [$lease, $driver]                     = $this->lease($policy);
        $driver->tick();
        self::assertFalse($lease->settled());
        $handler = OfflineCurlMultiHandler::$instances[0];
        self::assertSame(1, $handler->ticks);
        putenv('https_proxy=http://synthetic.invalid:9');
        OfflineCurlMultiHandler::$autoResolve = true;
        $driver->tick();
        self::assertSame(PromiseInterface::FULFILLED, $lease->promise()->getState());
        self::assertSame($handler->response, $lease->promise()->wait());
        self::assertSame('', $handler->leaf['proxy']);
        self::assertSame(2, $handler->ticks);
        self::assertCount(1, OfflineCurlMultiHandler::$instances);
        $this->assertReleased($lease, $driver);
    }

    public function testMissingRequestReleasesWithoutNativeConstructionOrUnresolvedPromise(): void
    {
        $policy = new LifecyclePolicy();
        $driver = new TransferDriver();
        $lease  = new TransferLease($driver, $policy->engine, $policy->registry->newContext(), null, []);
        $driver->tick();
        $error = $this->rejectReason($lease);
        self::assertInstanceOf(PolicyException::class, $error);
        self::assertSame('transport_unsupported', $error->reasonCode());
        self::assertSame([], OfflineCurlMultiHandler::$instances);
        $this->assertReleased($lease, $driver, 0);
        self::assertNull($lease->promise()->wait(false));
        self::assertSame([], $policy->resolver->calls);
        self::assertSame(['transport_unsupported'], array_column($policy->reporter->events, 'reasonCode'));
    }

    public function testOrdinaryLeafOptionsSurviveNativeOptionNormalization(): void
    {
        [$lease, $driver] = $this->lease(
            new LifecyclePolicy(),
            [
                'timeout'         => 1.25,
                'connect_timeout' => 0.75,
                'headers'         => ['X-Offline-Contract' => 'ordinary'],
                'on_headers'      => null,
                'on_stats'        => null,
                'curl'            => null,
            ],
        );
        $driver->tick();
        self::assertSame(PromiseInterface::FULFILLED, $lease->promise()->getState());
        $leaf = OfflineCurlMultiHandler::$instances[0]->leaf;
        self::assertSame(1.25, $leaf['timeout']);
        self::assertSame(0.75, $leaf['connect_timeout']);
        self::assertSame(['X-Offline-Contract' => 'ordinary'], $leaf['headers']);
        $this->assertReleased($lease, $driver);
    }

    private function complete(TransferLease $lease, TransferDriver $driver): mixed
    {
        $driver->tick();
        self::assertSame(
            PromiseInterface::FULFILLED,
            $lease->promise()->getState(),
            'One tick must publish the completed response',
        );

        return $lease->promise()->wait();
    }

    public function testCompletedLeaseTicksAreQuiescentForPolicyAndNativeCallbacks(): void
    {
        $policy           = new LifecyclePolicy();
        [$lease, $driver] = $this->lease($policy);
        $response         = $this->complete($lease, $driver);
        $events           = $policy->reporter->events;
        $calls            = $policy->resolver->calls;
        $handler          = OfflineCurlMultiHandler::$instances[0];
        $ticks            = $handler->ticks;
        $lease->tick();
        $driver->tick();
        $driver->waitFor($lease);
        self::assertSame($events, $policy->reporter->events);
        self::assertSame($calls, $policy->resolver->calls);
        self::assertSame($ticks, $handler->ticks);
        self::assertSame($response, $lease->promise()->wait());
        $this->assertReleased($lease, $driver);
    }

    public function testAllowReporterExpiryPreventsEvenNativeHandlerConstruction(): void
    {
        $policy                         = new LifecyclePolicy(null, true);
        [$lease, $driver]               = $this->lease($policy);
        $policy->reporter->duringReport = static function (DecisionEvent $event) use ($policy): void {
            if ($event->decision === 'allow') {
                $policy->clock->seconds = 1;
            }
        };
        $driver->tick();
        $error = $this->rejectReason($lease);
        self::assertInstanceOf(PolicyException::class, $error);
        self::assertSame('grant_invalid', $error->reasonCode());
        self::assertSame([], OfflineCurlMultiHandler::$instances);
        self::assertSame(['allow', 'deny'], array_column($policy->reporter->events, 'decision'));
        $this->assertReleased($lease, $driver, 0);
    }

    public function testExpiryWhileCompletionIsQueuedStillPreventsTheFirstNativeTick(): void
    {
        $policy                                = new LifecyclePolicy(null, true);
        [$lease, $driver]                      = $this->lease($policy);
        OfflineCurlMultiHandler::$duringInvoke = static function (OfflineCurlMultiHandler $handler): void {
            $handler->inner->resolve($handler->response);
        };
        $originalQueue = Utils::queue();
        $scheduler     = new class ($originalQueue, $policy->clock) implements \GuzzleHttp\Promise\TaskQueueInterface {
            public int $queued = 0;

            public function __construct(
                private \GuzzleHttp\Promise\TaskQueueInterface $delegate,
                private Fixtures\LifecycleClock $clock,
            ) {}

            public function isEmpty(): bool
            {
                return $this->delegate->isEmpty();
            }

            public function add(callable $task): void
            {
                ++$this->queued;
                $this->clock->seconds = 1;
                $this->delegate->add($task);
            }

            public function run(): void
            {
                $this->delegate->run();
            }
        };
        Utils::queue($scheduler);
        try {
            $driver->tick();
            $error = $this->rejectReason($lease);
            self::assertGreaterThan(0, $scheduler->queued);
            self::assertInstanceOf(PolicyException::class, $error);
            self::assertSame('grant_invalid', $error->reasonCode());
            self::assertSame(0, OfflineCurlMultiHandler::$instances[0]->ticks);
            self::assertSame(['allow', 'deny'], array_column($policy->reporter->events, 'decision'));
            $this->assertReleased($lease, $driver);
        } finally {
            $scheduler->run();
            Utils::queue($originalQueue);
        }
    }
}
