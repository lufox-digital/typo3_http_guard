<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use GuzzleHttp\Handler\CurlMultiHandler;
use Netresearch\HttpGuard\Client\GuardedClientBinding;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\{LifecyclePolicy, OfflineCurlMultiHandler};
use Netresearch\HttpGuard\Transport\{OptionSanitizer, RequestEnvironmentProbe};
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;

/**
 * PHP-FPM puts a FastCGI parameter of the web server into $_SERVER and lists it among the variables of
 * the request, but not in the environment of the PHP process. Guzzle reads HTTPS_PROXY and NO_PROXY
 * from $_SERVER, and only for a client whose configuration has no proxy key. TYPO3 passes its setting
 * HTTP.proxy, null by default, to every client it creates, so for TYPO3's clients the parameters have
 * no effect. Each test runs in a process of its own, with the offline leaf in place of the native one.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FastCgiProxyParameterContractTest extends TestCase
{
    /** @var array<array-key,string> */
    private array $savedProxies = [];

    /** @var array{array<array-key,mixed>,array<array-key,mixed>} */
    private array $savedGlobals = [[], []];

    protected function setUp(): void
    {
        foreach (getenv(null, true) as $name => $value) {
            if (in_array(strtolower((string) $name), ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'], true)) {
                $this->savedProxies[$name] = $value;
                putenv((string) $name);
            }
        }
        // PHP copies the environment of the process into $_SERVER and, depending on variables_order, into
        // $_ENV, where Guzzle looks as well.
        $this->savedGlobals = [$_SERVER, $_ENV];
        foreach (array_keys($_SERVER + $_ENV) as $name) {
            if (in_array(strtolower((string) $name), ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'], true)) {
                unset($_SERVER[$name], $_ENV[$name]);
            }
        }
        require_once __DIR__ . '/Fixtures/TransferLifecycleHarness.php';
        require_once __DIR__ . '/Fixtures/RequestEnvironment.php';
        self::assertTrue(class_alias(OfflineCurlMultiHandler::class, CurlMultiHandler::class));
    }

    protected function tearDown(): void
    {
        [$_SERVER, $_ENV] = $this->savedGlobals;
        foreach ($this->savedProxies as $name => $value) {
            putenv($name . '=' . $value);
        }
    }

    #[DataProvider('parameters')]
    public function testAClientWithoutAProxySettingTurnsTheParameterIntoAProxyOptionThatIsRefused(
        string $name,
        string $value,
        array $derived,
    ): void {
        [$policy, $binding] = $this->client($name, $value, []);
        self::assertSame($derived, $binding->client->getConfig('proxy'));
        $error = null;
        try {
            $binding->client->request('GET', 'https://public.example/path');
        } catch (PolicyException $caught) {
            $error = $caught;
        }
        self::assertInstanceOf(PolicyException::class, $error);
        self::assertSame('proxy_unsupported', $error->reasonCode());
        self::assertSame(['deny:proxy_unsupported'], $this->events($policy));
        self::assertSame(0, $binding->driver->counters()['created']);
        self::assertSame([[]], array_column(OfflineCurlMultiHandler::$instances, 'leaf'));
    }

    #[DataProvider('parameters')]
    public function testAClientWithTheProxySettingOfTypo3IgnoresTheParameterAndSendsWithoutAProxy(
        string $name,
        string $value,
    ): void {
        [$policy, $binding] = $this->client($name, $value, ['proxy' => null]);
        self::assertNull($binding->client->getConfig('proxy'));
        $response = $binding->client->request('GET', 'https://public.example/path');
        self::assertSame('offline lifecycle response', (string) $response->getBody());
        self::assertSame(['allow'], $this->events($policy));
        self::assertCount(2, OfflineCurlMultiHandler::$instances);
        $leaf = OfflineCurlMultiHandler::$instances[1]->leaf;
        self::assertArrayHasKey('proxy', $leaf);
        self::assertSame('', $leaf['proxy']);
        self::assertSame(
            ['created' => 1, 'released' => 1, 'active' => 0, 'peak' => 1, 'nativeConstructed' => 1],
            $binding->driver->counters(),
        );
    }

    /** @return iterable<string,array{string,string,array<string,mixed>}> */
    public static function parameters(): iterable
    {
        yield 'HTTPS_PROXY' => ['HTTPS_PROXY', 'http://proxy.invalid:3128', ['https' => 'http://proxy.invalid:3128']];
        yield 'NO_PROXY' => ['NO_PROXY', 'public.example, other.example', ['no' => ['public.example', 'other.example']]];
    }

    /**
     * @param array<string,mixed> $configuration
     *
     * @return array{LifecyclePolicy, GuardedClientBinding}
     */
    private function client(string $name, string $value, array $configuration): array
    {
        // What PHP-FPM does with a FastCGI parameter, before the client is created.
        $_SERVER[$name]                            = $value;
        RequestEnvironmentProbe::$requestVariables = [$name => $value];
        self::assertFalse(\getenv($name, true));
        self::assertSame([], OptionSanitizer::processProxyNames());
        $policy = new LifecyclePolicy();

        return [$policy, (new GuardedClientFactory($policy->engine, $policy->config, $policy->registry))->createTransport($configuration)];
    }

    /** @return list<string> */
    private function events(LifecyclePolicy $policy): array
    {
        return array_map(
            static fn (DecisionEvent $event): string => $event->decision . ($event->reasonCode !== null ? ':' . $event->reasonCode : ''),
            $policy->reporter->events,
        );
    }
}
