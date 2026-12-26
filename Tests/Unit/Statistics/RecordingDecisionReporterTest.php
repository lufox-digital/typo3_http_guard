<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use GuzzleHttp\Psr7\Request;
use LogicException;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\DnsAnswer;
use Netresearch\HttpGuard\DnsQueryInterface;
use Netresearch\HttpGuard\NullDecisionReporter;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\StaticThenDnsResolver;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticsService;
use Netresearch\NrHttpGuard\Diagnostics\LegacyConfigurationInventory;
use Netresearch\NrHttpGuard\Http\MiddlewareRegistry;
use Netresearch\NrHttpGuard\Statistics\CallerResolver;
use Netresearch\NrHttpGuard\Statistics\RecordingDecisionReporter;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use Netresearch\NrHttpGuard\Tests\Fixtures\KnownStatistics;
use Netresearch\NrHttpGuard\Tests\Fixtures\PackageStubs;
use Netresearch\NrHttpGuard\Tests\Fixtures\RecorderHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

final class RecordingDecisionReporterTest extends TestCase
{
    use PackageStubs;

    private ?AdapterRuntimeFixture $fixture = null;
    private ?RecorderHarness $harness       = null;

    protected function tearDown(): void
    {
        $this->harness?->close();
        $this->fixture?->restore();
        $this->harness = null;
        $this->fixture = null;
    }

    public function testTheDecisionLogReceivesTheUnchangedEventAndTheStatisticsCountIt(): void
    {
        $harness = $this->harness();
        $inner   = new class implements DecisionReporterInterface {
            /** @var list<DecisionEvent> */
            public array $events = [];

            public function report(DecisionEvent $event): void
            {
                $this->events[] = $event;
            }
        };
        $event = RecorderHarness::event();
        (new RecordingDecisionReporter($inner, $harness->recorder))->report($event);
        self::assertSame([$event], $inner->events);
        self::assertSame(1, $harness->recorder->metrics()['buffered']);
        self::assertSame([], (new RecordingDecisionReporter($inner, $harness->recorder))->writing());
    }

    /**
     * A log writer sends each record with a guarded request and does not wait. The guard decides about that request when
     * the writer has returned, so only the list from its start tells that the decision belongs to the writer.
     */
    public function testTheDecisionLogLearnsWhichRequestsAreThoseOfALogWriter(): void
    {
        $harness = $this->harness();
        $fixture = $this->fixture;
        self::assertInstanceOf(AdapterRuntimeFixture::class, $fixture);
        $writing  = [];
        $reporter = new RecordingDecisionReporter(
            new \Netresearch\HttpGuard\DecisionReporter(
                $fixture->config,
                $fixture->clock,
                static function () use (&$reporter, &$writing): void {
                    $writing[] = $reporter->writing();
                },
            ),
            $harness->recorder,
        );
        $server = RecorderHarness::event('deny', 'logs.example', 'address_forbidden');
        $reporter->report(RecorderHarness::event('deny', 'erp.test', 'address_forbidden'));
        self::assertSame([1], array_map(count(...), $writing));
        // The request of the writer for the first record is a decision as well, but its own record gets none.
        $reporter->report($server, $writing[0]);
        self::assertSame([1, 2], array_map(count(...), $writing));
        $reporter->report($server, $writing[1]);
        self::assertCount(2, $writing);
        self::assertSame([], $reporter->writing());
        $harness->shutdown();
        self::assertSame([1, 2], array_map(static fn (array $row): int => (int) $row['hits'], $harness->rows()));
    }

    public function testAFailingDecisionLogStillRaisesItsErrorAfterTheDecisionWasCounted(): void
    {
        $harness  = $this->harness();
        $reporter = new RecordingDecisionReporter(
            new class implements DecisionReporterInterface {
                public function report(DecisionEvent $event): void
                {
                    throw new RuntimeException('log failed');
                }
            },
            $harness->recorder,
        );
        try {
            $reporter->report(RecorderHarness::event());
            self::fail('The decorator must not swallow what the decision log raises');
        } catch (RuntimeException $error) {
            self::assertSame('log failed', $error->getMessage());
        }
        self::assertSame(1, $harness->recorder->metrics()['buffered']);
    }

    public function testSamplingAndRateLimitsOfTheDecisionLogDoNotLimitTheStatistics(): void
    {
        $harness = $this->harness(['logging' => ['denyRateLimitPerMinute' => 1]]);
        $fixture = $this->fixture;
        self::assertInstanceOf(AdapterRuntimeFixture::class, $fixture);
        $logged   = 0;
        $reporter = new RecordingDecisionReporter(
            new \Netresearch\HttpGuard\DecisionReporter(
                $fixture->config,
                $fixture->clock,
                static function () use (&$logged): void {
                    ++$logged;
                },
            ),
            $harness->recorder,
        );
        for ($index = 0; $index < 5; ++$index) {
            $reporter->report(RecorderHarness::event());
            $reporter->report(RecorderHarness::event('deny', 'erp.test', 'address_forbidden'));
        }
        $harness->shutdown();
        self::assertSame(1, $logged, 'allowed decisions are not sampled by default and denials are rate limited');
        self::assertSame([5, 5], array_map(static fn (array $row): int => (int) $row['hits'], $harness->rows()));
    }

    /**
     * @param array{decision:string,reason:?string,host:string,scheme:string,port:int,class:string,profile:string} $expected
     */
    #[DataProvider('evaluations')]
    public function testRealPolicyDecisionsAreRecordedWithTheirDimensions(string $mode, string $url, ?string $endpoint, array $expected): void
    {
        $harness = $this->harness(['mode' => $mode, 'endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]]);
        $fixture = $this->fixture;
        self::assertInstanceOf(AdapterRuntimeFixture::class, $fixture);
        $recording = $this->engine($fixture, new RecordingDecisionReporter(new NullDecisionReporter(), $harness->recorder));
        $reference = $this->engine($fixture, new NullDecisionReporter());
        $request   = new Request('GET', $url);
        $decision  = $recording->evaluate($request, $fixture->policy->newContext($endpoint));
        self::assertEquals($reference->evaluate($request, $fixture->policy->newContext($endpoint)), $decision, 'recording does not change the decision');
        self::assertSame([$expected['decision'], $expected['reason']], [$decision->decision, $decision->reasonCode]);

        $harness->shutdown();
        $rows = $harness->rows();
        self::assertCount(1, $rows);
        self::assertSame(
            [
                'caller'        => 'nr_http_guard',
                'host'          => $expected['host'],
                'host_mode'     => 'plain',
                'scheme'        => $expected['scheme'],
                'port'          => $expected['port'],
                'guard_mode'    => $mode,
                'decision'      => $expected['decision'],
                'reason_code'   => (string) $expected['reason'],
                'profile_id'    => $expected['profile'],
                'address_class' => $expected['class'],
                'hits'          => 1,
            ],
            [
                'caller'        => $rows[0]['caller'],
                'host'          => $rows[0]['host'],
                'host_mode'     => $rows[0]['host_mode'],
                'scheme'        => $rows[0]['scheme'],
                'port'          => (int) $rows[0]['port'],
                'guard_mode'    => $rows[0]['guard_mode'],
                'decision'      => $rows[0]['decision'],
                'reason_code'   => $rows[0]['reason_code'],
                'profile_id'    => $rows[0]['profile_id'],
                'address_class' => $rows[0]['address_class'],
                'hits'          => (int) $rows[0]['hits'],
            ],
        );
    }

    /** @return iterable<string,array{string,string,?string,array{decision:string,reason:?string,host:string,scheme:string,port:int,class:string,profile:string}}> */
    public static function evaluations(): iterable
    {
        yield 'allowed public destination' => [
            'enforce', 'https://API.example/path?token=secret', null,
            ['decision' => 'allow', 'reason' => null, 'host' => 'api.example', 'scheme' => 'https', 'port' => 443, 'class' => 'ordinary_global_unicast', 'profile' => ''],
        ];
        yield 'cleartext request on an unusual port' => [
            'enforce', 'http://api.example:8080/', null,
            ['decision' => 'allow', 'reason' => null, 'host' => 'api.example', 'scheme' => 'http', 'port' => 8080, 'class' => 'ordinary_global_unicast', 'profile' => ''],
        ];
        yield 'blocked private destination' => [
            'enforce', 'https://erp.test/', null,
            ['decision' => 'deny', 'reason' => 'address_forbidden', 'host' => 'erp.test', 'scheme' => 'https', 'port' => 443, 'class' => 'private_ipv4', 'profile' => ''],
        ];
        yield 'observed private destination is not blocked' => [
            'observe', 'https://erp.test/', null,
            ['decision' => 'would_deny', 'reason' => 'address_forbidden', 'host' => 'erp.test', 'scheme' => 'https', 'port' => 443, 'class' => 'private_ipv4', 'profile' => ''],
        ];
        yield 'bound profile' => [
            'enforce', 'https://erp.test/orders', 'erp',
            ['decision' => 'allow', 'reason' => null, 'host' => 'erp.test', 'scheme' => 'https', 'port' => 443, 'class' => 'private_ipv4', 'profile' => 'erp'],
        ];
        yield 'bound profile used for another origin' => [
            'enforce', 'https://api.example/', 'erp',
            ['decision' => 'deny', 'reason' => 'endpoint_mismatch', 'host' => 'api.example', 'scheme' => 'https', 'port' => 443, 'class' => 'unknown', 'profile' => 'erp'],
        ];
        yield 'cloud metadata address' => [
            'enforce', 'http://169.254.169.254/latest/meta-data/', null,
            ['decision' => 'deny', 'reason' => 'address_forbidden', 'host' => '169.254.169.254', 'scheme' => 'http', 'port' => 80, 'class' => 'metadata_hard_deny', 'profile' => ''],
        ];
    }

    public function testAStorageFailureNeverChangesOrBreaksADecision(): void
    {
        $harness = $this->harness();
        $fixture = $this->fixture;
        self::assertInstanceOf(AdapterRuntimeFixture::class, $fixture);
        $recording = $this->engine($fixture, new RecordingDecisionReporter(new NullDecisionReporter(), $harness->recorder));
        $reference = $this->engine($fixture, new NullDecisionReporter());
        $harness->database->dropTable();
        foreach (['https://api.example/', 'https://erp.test/', 'ftp://api.example/'] as $url) {
            $request = new Request('GET', $url);
            self::assertEquals(
                $reference->evaluate($request, $fixture->policy->newContext(null)),
                $recording->evaluate($request, $fixture->policy->newContext(null)),
            );
            $harness->recorder->flush();
        }
        self::assertTrue($harness->recorder->metrics()['paused']);
        $plan = $recording->plan(new Request('GET', 'https://api.example/'), $fixture->policy->newContext(null));
        self::assertSame(['8.8.8.8'], $plan->addresses);
        $this->expectException(PolicyException::class);
        $recording->plan(new Request('GET', 'https://erp.test/'), $fixture->policy->newContext(null));
    }

    public function testPolicyCheckDiagnosticsAreNotCountedAsRequests(): void
    {
        $harness = $this->harness();
        $fixture = $this->fixture;
        self::assertInstanceOf(AdapterRuntimeFixture::class, $fixture);
        $engine      = $this->engine($fixture, new RecordingDecisionReporter(new NullDecisionReporter(), $harness->recorder));
        $diagnostics = $this->diagnostics($fixture, $engine);
        self::assertSame('allow', $diagnostics->policyCheck('https://api.example/')->payload['decision'] ?? null);
        self::assertSame('deny', $diagnostics->policyCheck('https://erp.test/')->payload['decision'] ?? null);
        self::assertSame(0, $harness->recorder->metrics()['buffered']);
        self::assertSame(0, $harness->database->queryBuilders);

        // The same engine still records a real evaluation.
        $engine->evaluate(new Request('GET', 'https://api.example/'), $fixture->policy->newContext(null));
        self::assertSame(1, $harness->recorder->metrics()['buffered']);
    }

    public function testConnectionsAreCountedWithTheirProfileAndChecksOfThemAreNot(): void
    {
        $connection = ['purpose' => 'Synthetic fixture', 'owner' => 'Test maintainers'];
        $harness    = $this->harness([
            'resolver'    => ['staticHosts' => ['files.test' => ['10.23.5.13'], 'queue.test' => ['10.23.6.14']]],
            'connections' => [
                'files' => ['target' => 'tls://files.test:990', 'allowedCidrs' => ['10.23.5.13/32']] + $connection,
                'queue' => ['target' => 'tcp://queue.test:5672', 'allowedCidrs' => ['10.23.5.14/32']] + $connection,
            ],
        ]);
        $fixture = $this->fixture;
        self::assertInstanceOf(AdapterRuntimeFixture::class, $fixture);
        $engine      = $this->engine($fixture, new RecordingDecisionReporter(new NullDecisionReporter(), $harness->recorder));
        $diagnostics = $this->diagnostics($fixture, $engine);
        self::assertSame('allow', $diagnostics->connectionCheck('files')->payload['decision'] ?? null);
        self::assertSame('endpoint_mismatch', $diagnostics->connectionCheck('queue')->payload['reasonCode'] ?? null);
        self::assertSame(0, $harness->recorder->metrics()['buffered']);

        self::assertSame(['10.23.5.13'], $engine->planConnection($fixture->policy->newConnectionContext('files'))->addresses);
        self::assertSame('endpoint_mismatch', $engine->evaluateConnection($fixture->policy->newConnectionContext('queue'))->reasonCode);
        $harness->shutdown();
        self::assertEqualsCanonicalizing(
            [
                ['allow', '', 'files', 'tls', 'files.test', 990, 'private_ipv4'],
                ['deny', 'endpoint_mismatch', 'queue', 'tcp', 'queue.test', 5672, 'private_ipv4'],
            ],
            array_map(
                static fn (array $row): array => [$row['decision'], $row['reason_code'], $row['profile_id'], $row['scheme'], $row['host'], (int) $row['port'], $row['address_class']],
                $harness->rows(),
            ),
        );
    }

    public function testDisabledStatisticsLeaveTheDecisionLogUntouched(): void
    {
        $harness = $this->harness([], new StatisticsSettings(enabled: false));
        $fixture = $this->fixture;
        self::assertInstanceOf(AdapterRuntimeFixture::class, $fixture);
        $logged   = [];
        $reporter = new RecordingDecisionReporter(
            new \Netresearch\HttpGuard\DecisionReporter(
                \Netresearch\HttpGuard\GuardConfig::fromArray(['logging' => ['allowedSampleRate' => 1, 'hostMode' => 'plain']]),
                $fixture->clock,
                static function (array $row) use (&$logged): void {
                    $logged[] = $row['host'] ?? null;
                },
            ),
            $harness->recorder,
        );
        $reporter->report(RecorderHarness::event());
        $harness->shutdown();
        self::assertSame(['api.example'], $logged);
        self::assertSame([], $harness->rows());
    }

    /** @param array<string,mixed> $extension */
    private function harness(array $extension = [], ?StatisticsSettings $settings = null): RecorderHarness
    {
        $this->harness?->close();
        $this->fixture?->restore();
        $this->fixture = new AdapterRuntimeFixture(array_replace_recursive(['logging' => ['hostMode' => 'plain']], $extension), [], false);

        return $this->harness = new RecorderHarness(
            new CallerResolver($this->packageManager(['nr_http_guard' => ['path' => dirname(__DIR__, 3)]])),
            $settings,
            $this->fixture->loader,
        );
    }

    private function diagnostics(AdapterRuntimeFixture $fixture, PolicyEngine $engine): DiagnosticsService
    {
        return new DiagnosticsService(
            $fixture->loader,
            $fixture->boot,
            new LegacyConfigurationInventory(),
            static fn (): MiddlewareRegistry => $fixture->middleware,
            static fn (): PolicyEngine => $engine,
            static fn (): PolicyRegistry => $fixture->policy,
            $fixture->clock,
            new GuzzleClientFactory(),
            static fn (): KnownStatistics => new KnownStatistics(),
            AdapterRuntimeFixture::currentContainer(),
        );
    }

    private function engine(AdapterRuntimeFixture $fixture, DecisionReporterInterface $reporter): PolicyEngine
    {
        return $fixture->library->engine(
            new StaticThenDnsResolver(
                $fixture->config,
                new class implements DnsQueryInterface {
                    public function query(string $absoluteFqdn, int $qtype): DnsAnswer
                    {
                        throw new LogicException('Offline tests must not perform DNS I/O');
                    }
                },
                $fixture->clock,
            ),
            $fixture->policy,
            $fixture->clock,
            $reporter,
        );
    }
}
