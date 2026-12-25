<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use Closure;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\DecisionReporter;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\LifecycleClock;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\LifecycleResolver;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\OfflineCurlMultiHandler;
use Netresearch\HttpGuard\Transport\BoundaryMiddleware;
use Netresearch\HttpGuard\Transport\GuardedTransferFactory;
use Netresearch\HttpGuard\Transport\InvocationRegistry;
use Netresearch\HttpGuard\Transport\RuntimeSupport;
use Netresearch\HttpGuard\Transport\TransferDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** A log writer may send each entry to a log server without waiting for the answer. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LogWriterRequestTest extends TestCase
{
    /** @var list<array<string,mixed>> */
    private array $entries = [];

    protected function setUp(): void
    {
        // An endless chain of entries must fail here and not stop the suite.
        set_time_limit(5);
        require_once __DIR__ . '/Fixtures/TransferLifecycleHarness.php';
        self::assertTrue(class_alias(OfflineCurlMultiHandler::class, CurlMultiHandler::class));
        RuntimeSupport::assertSupported();
    }

    /** With every permission in the log, each entry causes a request and each request an entry. */
    public function testAPermittedLogServerEndsTheChain(): void
    {
        $driver   = new TransferDriver();
        $open     = [];
        $transfer = null;
        $policy   = $this->policy('enforce', static function () use (&$open, &$transfer): void {
            $open[] = $transfer?->send(new Request('POST', 'https://logs.example/'), []);
        });
        $transfer = new GuardedTransferFactory($policy[0], $policy[1]->newContext(), $driver);
        foreach (['one.example', 'two.example'] as $host) {
            self::assertSame(200, $transfer->send(new Request('GET', 'https://' . $host . '/'), [])->wait()->getStatusCode());
        }
        while ($open !== []) {
            self::assertLessThan(20, count($this->entries));
            self::assertSame(200, array_shift($open)?->wait()->getStatusCode());
        }
        // For each request of the application one entry, and one about the request that sends it.
        self::assertSame(['logs.example' => 2, 'one.example' => 1, 'two.example' => 1], $this->hosts());
        self::assertSame(0, $driver->counters()['active']);
    }

    /** The event about a redirect names no server, so the entry that is written may look like the one of another request. */
    #[DataProvider('modes')]
    public function testARefusedRedirectIsLoggedWhileAnotherOneIsWritten(string $mode, string $decision): void
    {
        $answers = [];
        $next    = static function () use (&$answers): PromiseInterface {
            return $answers[] = new Promise();
        };
        $redirect = new Response(302, ['Location' => 'https://elsewhere.example/']);
        $policy   = $this->policy($mode, static function () use (&$answers, $redirect): void {
            // Waiting for the log server also brings the answers of the application's other requests.
            array_shift($answers)?->resolve($redirect);
            Utils::queue()->run();
        });
        $handler = (new BoundaryMiddleware($policy[0], $policy[2], $policy[1], $policy[1]->newContext(), new InvocationRegistry()))($next);
        for ($request = 0; $request < 3; ++$request) {
            $handler(new Request('GET', 'https://one.example/' . $request), ['allow_redirects' => ['max' => 5]]);
        }
        array_shift($answers)->resolve($redirect);
        Utils::queue()->run();
        self::assertSame(array_fill(0, 3, [$decision, 'redirect_forbidden']), array_map(static fn (array $entry): array => [$entry['decision'], $entry['reasonCode']], $this->entries));
    }

    /** @return iterable<string,array{string,string}> */
    public static function modes(): iterable
    {
        yield 'enforce' => ['enforce', 'deny'];
        yield 'observe' => ['observe', 'would_deny'];
    }

    /** @return array{PolicyEngine,PolicyRegistry,GuardConfig} */
    private function policy(string $mode, Closure $write): array
    {
        $config   = GuardConfig::fromArray(['mode' => $mode, 'logging' => ['hostMode' => 'plain', 'allowedSampleRate' => 1]]);
        $clock    = new LifecycleClock();
        $registry = new PolicyRegistry($config, $clock);
        $reporter = new DecisionReporter($config, $clock, function (array $entry) use ($write): void {
            $this->entries[] = $entry;
            $write();
        });

        return [new PolicyEngine(new TargetNormalizer(), new AddressClassifier(), new LifecycleResolver(), $registry, $clock, $reporter), $registry, $config];
    }

    /** @return array<string,int> */
    private function hosts(): array
    {
        $hosts = array_count_values(array_column($this->entries, 'host'));
        ksort($hosts);

        return $hosts;
    }
}
