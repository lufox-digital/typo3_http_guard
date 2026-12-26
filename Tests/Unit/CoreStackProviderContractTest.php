<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\RejectionException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Netresearch\HttpGuard\Client\GuardedClientBinding;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\Client\PublicFetchClient;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Http\CoreStackProvider;
use Netresearch\NrHttpGuard\Http\MiddlewareRegistry;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

final class CoreStackProviderContractTest extends TestCase
{
    private ?AdapterRuntimeFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->restore();
    }

    public function testContextProviderCopiesTheCoreStackAndReplacesOnlyItsOwnGuards(): void
    {
        $foreign       = static fn (callable $next): callable => $next;
        $this->fixture = new AdapterRuntimeFixture(
            ['mode' => 'disabled'],
            ['handler' => ['foreign' => $foreign], 'custom-sdk-field' => ['kept' => true], 'timeout' => 3.5],
        );
        $client = (new GuzzleClientFactory())->getClient('fixture-context');
        self::assertInstanceOf(Client::class, $client);
        $originalStack = $client->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $originalStack);
        $before = $this->entries($originalStack);
        $core   = $this->createMock(GuzzleClientFactory::class);
        $core->expects(self::once())->method('getClient')->with('fixture-context')->willReturn($client);
        $pair     = $this->fixture->factory->middlewarePair();
        $provided = (new CoreStackProvider($core, $this->fixture->middleware, 'fixture-context'))->create(
            $pair->boundary,
            $pair->terminal,
        );
        self::assertNotSame($originalStack, $provided->stack);
        self::assertSame($before, $this->entries($originalStack));
        self::assertSame($provided->stack, $provided->defaultOptions['handler']);
        self::assertSame(['kept' => true], $provided->defaultOptions['custom-sdk-field']);
        self::assertSame(3.5, $provided->defaultOptions['timeout']);
        $guards = [];
        foreach ($this->entries($provided->stack) as $entry) {
            $guards[$entry[1]][] = $entry[0];
        }
        self::assertSame([$pair->boundary], $guards[MiddlewareRegistry::BOUNDARY]);
        self::assertSame([$pair->terminal], $guards[MiddlewareRegistry::TERMINAL]);
        self::assertSame([$foreign], $guards['foreign']);
        $provided->stack->remove($pair->boundary);
        $provided->stack->remove($pair->terminal);
        $names = array_column($this->entries($provided->stack), 1);
        self::assertNotContains(MiddlewareRegistry::BOUNDARY, $names);
        self::assertNotContains(MiddlewareRegistry::TERMINAL, $names);
        self::assertSame($before, $this->entries($originalStack));
    }

    #[DataProvider('invalidClientShapes')]
    public function testProviderRejectsUnsupportedClientShapesBeforeAnyRequest(string $shape): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        $client        = $shape === 'foreign-client' ? $this->createStub(ClientInterface::class) : new Client(['handler' => static fn () => Create::promiseFor(new Response(204))]);
        $core          = $this->createMock(GuzzleClientFactory::class);
        $core->expects(self::once())->method('getClient')->willReturn($client);
        $pair = $this->fixture->factory->middlewarePair();
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('configuration_invalid');
        (new CoreStackProvider($core, $this->fixture->middleware))->create($pair->boundary, $pair->terminal);
    }

    /** @return iterable<string,array{string}> */
    public static function invalidClientShapes(): iterable
    {
        yield 'interface client without concrete native SDK configuration' => ['foreign-client'];
        yield 'SDK client with a callable leaf instead of stack' => ['nonstack-handler'];
    }

    /** A client that exists already sends nothing more once the guard is no longer registered. */
    #[DataProvider('modes')]
    public function testAnExistingClientStopsWhenTheRegistrationIsGone(string $mode): void
    {
        $this->fixture = new AdapterRuntimeFixture(['mode' => $mode]);
        $binding       = $this->clientFactory($this->fixture)->createTransport();
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'][MiddlewareRegistry::TERMINAL]);
        try {
            // Nothing listens there, so that a request that is sent by mistake stays on this machine.
            $binding->client->request('GET', 'http://127.0.0.1:1/');
            self::fail('The client ignores the registration');
        } catch (PolicyException $failure) {
            self::assertSame('configuration_invalid', $failure->reasonCode());
        }
        self::assertSame(0, $binding->driver->counters()['created']);
    }

    /** @return iterable<string,array{string}> */
    public static function modes(): iterable
    {
        yield 'enforce' => ['enforce'];

        yield 'observe' => ['observe'];

        yield 'disabled' => ['disabled'];
    }

    /** The host list that TYPO3 itself offers for a context applies in front of the guard. */
    public function testTheHostListOfTheCoreAppliesToAGuardedClient(): void
    {
        $this->fixture = new AdapterRuntimeFixture([], ['allowed_hosts' => ['nr_http_guard' => ['api.example']]]);
        $binding       = $this->clientFactory($this->fixture)->createTransport();
        $handler       = $binding->client->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $handler);
        self::assertContains('typo3_allowed_hosts', array_column($this->entries($handler), 1));
        try {
            $binding->client->request('GET', 'https://other.example/');
            self::fail('The host is not on the list');
        } catch (RejectionException $failure) {
            self::assertStringContainsString('other.example', $failure->getMessage());
        }
        self::assertSame([0, 0], [$this->fixture->dnsQueries, $binding->driver->counters()['created']]);
    }

    private function clientFactory(AdapterRuntimeFixture $fixture): GuardedClientFactory
    {
        return new GuardedClientFactory(
            $fixture->engine,
            $fixture->config,
            $fixture->policy,
            new CoreStackProvider(new GuzzleClientFactory(), $fixture->middleware),
        );
    }

    /** @return array<array-key,mixed> */
    private function entries(HandlerStack $stack): array
    {
        $entries = (new ReflectionProperty(HandlerStack::class, 'stack'))->getValue($stack);
        self::assertIsArray($entries);

        return $entries;
    }

    public function testActualCoreStackPassesTheKernelTransportPositionContractWithoutSending(): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        $binding       = $this->clientFactory($this->fixture)->createTransport();
        self::assertInstanceOf(Client::class, $binding->client);
        self::assertSame('enforce', $this->fixture->config->mode);
    }

    /**
     * PHP-FPM puts a FastCGI parameter of the web server into $_SERVER, where Guzzle reads HTTPS_PROXY and
     * NO_PROXY for a client whose configuration has no proxy key. TYPO3 passes its HTTP configuration to
     * each client it creates, and the clients of the context factory take that configuration over.
     *
     * @param array<string,mixed> $http
     */
    #[DataProvider('coreProxySettings')]
    public function testCoreBasedClientsDeriveAProxyFromAFastCgiParameterOnlyWithoutTheProxySetting(array $http, mixed $expected): void
    {
        $previous               = $_SERVER['HTTPS_PROXY'] ?? null;
        $_SERVER['HTTPS_PROXY'] = 'http://proxy.invalid:3128';
        try {
            $this->fixture = new AdapterRuntimeFixture(['endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]], $http);
            $factory       = $this->clientFactory($this->fixture);
            $publicFetch   = (new ReflectionProperty(PublicFetchClient::class, 'binding'))->getValue($factory->publicFetch());
            self::assertInstanceOf(GuardedClientBinding::class, $publicFetch);
            $clients = [
                'Core'         => (new GuzzleClientFactory())->getClient('fixture-context'),
                'global'       => $factory->createTransport()->client,
                'endpoint'     => $factory->createTransport([], 'erp')->client,
                'Public Fetch' => $publicFetch->client,
            ];
            foreach ($clients as $kind => $client) {
                self::assertInstanceOf(Client::class, $client);
                self::assertSame($expected, $client->getConfig('proxy'), $kind);
            }
        } finally {
            if ($previous === null) {
                unset($_SERVER['HTTPS_PROXY']);
            } else {
                $_SERVER['HTTPS_PROXY'] = $previous;
            }
        }
    }

    /** @return iterable<string,array{array<string,mixed>,mixed}> */
    public static function coreProxySettings(): iterable
    {
        // DefaultConfiguration.php of TYPO3 13.4 and 14.3 sets HTTP.proxy to null.
        yield 'HTTP.proxy null as in TYPO3' => [['proxy' => null], null];
        yield 'HTTP.proxy removed' => [[], ['https' => 'http://proxy.invalid:3128']];
    }
}
