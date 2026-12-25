<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Client\EndpointClientFactory;
use Netresearch\NrHttpGuard\Client\PublicFetchClient;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use Netresearch\NrHttpGuard\Http\CoreStackProvider;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;

final class AdapterClientContractTest extends TestCase
{
    private ?AdapterRuntimeFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->restore();
    }

    public function testEndpointAdapterProducesPsrClientAndKeepsScopeForOfflineDenials(): void
    {
        $this->fixture = new AdapterRuntimeFixture(['endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]]);
        $client        = (new EndpointClientFactory(fn (): GuardedClientFactory => $this->fixture->factory, $this->fixture->boot))->forEndpoint('erp');
        self::assertInstanceOf(ClientInterface::class, $client);
        try {
            $client->sendRequest(new Request('GET', 'https://127.0.0.1/'));
            self::fail('Configured origin scope must survive adapter delegation');
        } catch (PolicyException $failure) {
            self::assertSame('endpoint_mismatch', $failure->reasonCode());
        }
    }

    public function testUnknownEndpointCannotCreateAuthority(): void
    {
        $this->fixture = new AdapterRuntimeFixture(['endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]]);
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('grant_invalid');
        (new EndpointClientFactory(fn (): GuardedClientFactory => $this->fixture->factory, $this->fixture->boot))->forEndpoint('missing');
    }

    /** A log writer can ask for its client while TYPO3 still loads the files that set the policy or a log writer. */
    #[DataProvider('refusals')]
    public function testACallBeforeTheRegistrationIsRefusedWithoutTheServicesOfTheGuard(?string $failure, string $reason, string $explanation): void
    {
        $boot                     = new DiagnosticBootState();
        $boot->failureReason      = $failure;
        $boot->failureExplanation = $failure === null ? '' : $explanation;
        $services                 = 0;
        $factory                  = static function () use (&$services): GuardedClientFactory {
            ++$services;
            throw new PolicyException('grant_invalid');
        };
        foreach ([
            static fn (): ClientInterface => (new EndpointClientFactory($factory, $boot))->forEndpoint('erp'),
            static fn (): ResponseInterface => (new PublicFetchClient($factory, $boot))->fetch(new Uri('https://api.example/')),
        ] as $call) {
            try {
                $call();
                self::fail('The guard is not registered yet');
            } catch (PolicyException $refusal) {
                self::assertSame([$reason, $explanation], [$refusal->reasonCode(), $refusal->explanation]);
            }
        }
        self::assertSame(0, $services);
    }

    /** @return iterable<string,array{?string,string,string}> */
    public static function refusals(): iterable
    {
        yield 'TYPO3 is still booting' => [
            null,
            'configuration_invalid',
            'HTTP Guard is not registered yet, because TYPO3 has not completed booting.'
                . ' Ask for this client when it has to send, not in an ext_localconf.php or in the constructor of a log writer.',
        ];
        yield 'the registration has failed' => ['proxy_unsupported', 'proxy_unsupported', 'What is wrong.'];
    }

    #[DataProvider('unsupportedMethods')]
    public function testPublicFetchAdapterKeepsRestrictedMethodsBeforeTransport(string $method): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('option_forbidden');
        (new PublicFetchClient(fn (): GuardedClientFactory => $this->fixture->factory, $this->fixture->boot))->fetch(new Uri('https://127.0.0.1/'), $method);
    }

    /** @return iterable<string,array{string}> */
    public static function unsupportedMethods(): iterable
    {
        yield 'POST' => ['POST'];
        yield 'CONNECT' => ['CONNECT'];
        yield 'lowercase is not GET' => ['get'];
    }

    public function testPublicFetchAdapterCachesItsCompositionAndDelegatesGetAndHeadWithoutCredentials(): void
    {
        $this->fixture = new AdapterRuntimeFixture(
            ['mode' => 'disabled'],
            [
                'auth'    => ['private-user', 'private-password'],
                'headers' => ['Authorization' => 'Bearer private-token', 'Cookie' => 'private-cookie'],
                'query'   => ['private-query' => 'value'],
            ],
        );
        $client = (new GuzzleClientFactory())->getClient();
        self::assertInstanceOf(Client::class, $client);
        $stack = $client->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $stack);
        $leaf = new MockHandler([new Response(203), new Response(204)]);
        $stack->setHandler($leaf);
        $core = $this->createMock(GuzzleClientFactory::class);
        $core->expects(self::once())->method('getClient')->willReturn($client);
        $factory = $this->fixture->library->contextFactory(
            $this->fixture->engine,
            $this->fixture->config,
            $this->fixture->policy,
            new CoreStackProvider($core, $this->fixture->middleware),
        );
        $fetch = new PublicFetchClient(static fn (): GuardedClientFactory => $factory, $this->fixture->boot);
        self::assertSame(203, $fetch->fetch(new Uri('https://8.8.8.8/get'))->getStatusCode());
        $request = $leaf->getLastRequest();
        self::assertNotNull($request);
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://8.8.8.8/get', (string) $request->getUri());
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertFalse($request->hasHeader('Cookie'));
        self::assertSame('HTTP-Guard-PublicFetch/0.1', $request->getHeaderLine('User-Agent'));
        self::assertSame(204, $fetch->fetch(new Uri('https://8.8.8.8/head'), 'HEAD')->getStatusCode());
        self::assertSame('HEAD', $leaf->getLastRequest()?->getMethod());
        self::assertSame(0, count($leaf));
    }
}
