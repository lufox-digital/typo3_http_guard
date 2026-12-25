<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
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
        $this->policy = new LifecyclePolicy();
        $this->client = (new GuardedClientFactory($this->policy->engine, $this->policy->config, $this->policy->registry))->createTransport()->client;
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
        self::assertSame(['deny one.internal.example', 'deny two.internal.example', 'deny three.internal.example'], $this->records);
        self::assertSame(
            [
                ['deny', 'one.internal.example', false],
                [$decision, parse_url($logSystem, PHP_URL_HOST), true],
                ['deny', 'two.internal.example', false],
                [$decision, parse_url($logSystem, PHP_URL_HOST), true],
                ['deny', 'three.internal.example', false],
                [$decision, parse_url($logSystem, PHP_URL_HOST), true],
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
        self::assertSame(['allow public.example'], $this->records);
        self::assertSame(
            [['allow', 'public.example', false], [$decision, parse_url($logSystem, PHP_URL_HOST), true]],
            $this->events(),
        );
    }

    /** @return iterable<string,array{string,string}> */
    public static function logSystems(): iterable
    {
        yield 'permitted log system' => [self::LOG_SYSTEM, 'allow'];
        yield 'refused log system' => ['https://logs.internal.example/collect', 'deny'];
    }

    /** @param Closure(): void $send what the log writer does with a record */
    private function log(Closure $send): void
    {
        $reporter = new DecisionReporter(
            GuardConfig::fromArray(['logging' => ['allowedSampleRate' => 1, 'hostMode' => 'plain']]),
            $this->policy->clock,
            function (array $record) use ($send): void {
                $this->records[] = $record['decision'] . ' ' . $record['host'];
                if (count($this->records) > 20) {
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
