<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Netresearch\HttpGuard\FileTransferClientInterface;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use Netresearch\HttpGuard\TransferCredentials;
use Netresearch\NrHttpGuard\EventListener\CacheFlushListener;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use Netresearch\NrHttpGuard\Tests\Fixtures\ExtensionContainer;
use Netresearch\NrHttpGuard\Tests\Fixtures\ServiceOfAnotherExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use TYPO3\CMS\Core\Cache\Event\CacheFlushEvent;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Information\Typo3Version;

/** The few commands that start although HTTP Guard could not register send nothing. */
final class BlockedStartTest extends TestCase
{
    private ?ExtensionContainer $container = null;

    private int $sent = 0;

    protected function tearDown(): void
    {
        $this->container?->restore();
    }

    /** @param array<string,mixed> $settings */
    #[DataProvider('commandsWithAnInvalidConfiguration')]
    public function testEveryRequestIsRefusedAlsoAfterASecondBoot(string $command, array $settings): void
    {
        $container = $this->container($settings);
        foreach (['first boot', 'second boot in the same process'] as $boot) {
            // An extension registers its handler in ext_localconf.php, which TYPO3 runs before each boot.
            $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['project/answer'] = $this->answer();
            $container->boot($command);
            foreach ($this->requests($container) as $sender => $request) {
                try {
                    $request();
                    self::fail($sender . ' sent a request after the ' . $boot . '.');
                } catch (PolicyException $exception) {
                    self::assertSame('configuration_invalid', $exception->reasonCode(), $sender);
                }
            }
        }
        self::assertSame(0, $this->sent);
    }

    /** @param array<string,mixed> $settings */
    #[DataProvider('commandsWithAnInvalidConfiguration')]
    public function testEveryConnectionIsRefusedAlsoIfOnlyTheHandlersForRequestsAreWrong(string $command, array $settings): void
    {
        foreach ($this->connections($this->container($settings)->boot($command)) as $client => $connection) {
            try {
                $connection();
                self::fail($client . ' was available.');
            } catch (PolicyException $exception) {
                self::assertSame('configuration_invalid', $exception->reasonCode(), $client);
                self::assertNotSame('', $exception->explanation, $client);
            }
        }
    }

    public function testTheSameConnectionsAreAttemptedWithAValidConfiguration(): void
    {
        $attempted = 0;
        foreach ($this->connections($this->container(self::valid())->boot('cache:flush')) as $client => $connection) {
            try {
                self::assertInstanceOf(FileTransferClientInterface::class, $connection(), $client);
            } catch (OutboundConnectionException) {
                // Nothing listens on this port of the own machine.
                ++$attempted;
            }
        }
        self::assertSame(2, $attempted);
    }

    /** @param array<string,mixed> $settings */
    #[DataProvider('commandsWithAnInvalidConfiguration')]
    public function testEveryOtherCommandStops(string $command, array $settings): void
    {
        $container = $this->container($settings);
        foreach (['cache:warmup', 'scheduler:run', 'extension:setup'] as $other) {
            try {
                $container->boot($other, $command);
                self::fail($other . ' started without HTTP Guard.');
            } catch (PolicyException $exception) {
                self::assertSame('configuration_invalid', $exception->reasonCode());
            }
        }
    }

    /** @return iterable<string,array{string,array<string,mixed>}> */
    public static function commandsWithAnInvalidConfiguration(): iterable
    {
        foreach (['cache:flush', 'cache:fl', 'http-guard:doctor', 'http-guard:conf'] as $command) {
            yield $command . ' with an invalid policy' => [$command, ['EXTCONF' => ['nr_http_guard' => ['mode' => 'invalid']]]];
            yield $command . ' with an invalid handler' => [$command, self::valid() + ['HTTP' => ['handler' => ['vendor/broken' => 'invalid']]]];
            yield $command . ' with invalid HTTP settings' => [$command, self::valid() + ['HTTP' => ['invalid']]];
        }
    }

    public function testTheSameRequestsAreAnsweredWithAValidConfiguration(): void
    {
        $settings  = ['EXTCONF' => ['nr_http_guard' => ['mode' => 'disabled', 'endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]]]];
        $container = $this->container($settings + ['HTTP' => ['handler' => ['project/answer' => $this->answer()]]])->boot('cache:flush');
        $requests  = $this->requests($container);
        foreach ($requests as $sender => $request) {
            self::assertSame(204, $request()->getStatusCode(), $sender);
        }
        self::assertSame(count($requests), $this->sent);
    }

    public function testACacheFlushEndsWithTheReason(): void
    {
        $container = $this->container(['EXTCONF' => ['nr_http_guard' => ['mode' => 'invalid']]])->boot('cache:flush');
        $listener  = $container->services->get(CacheFlushListener::class);
        self::assertInstanceOf(CacheFlushListener::class, $listener);
        $message = 'The caches are flushed. HTTP Guard keeps TYPO3 from starting until this is corrected: The policy of HTTP Guard is invalid: mode must be enforce, observe or disabled. '
            . "The policy is in \$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'], usually in config/system/additional.php.";
        $event = new CacheFlushEvent(['pages']);
        // TYPO3 14 prints the errors of the event, TYPO3 13 does not.
        $this->expectOutputString((new Typo3Version())->getMajorVersion() === 13 ? $message . PHP_EOL : '');
        $listener($event);
        self::assertSame([$message], $event->getErrors());
    }

    public function testACacheFlushWithAValidConfigurationHasNoError(): void
    {
        $container = $this->container([])->boot('cache:flush');
        $listener  = $container->services->get(CacheFlushListener::class);
        self::assertInstanceOf(CacheFlushListener::class, $listener);
        $event = new CacheFlushEvent(['pages']);
        $this->expectOutputString('');
        $listener($event);
        self::assertSame([], $event->getErrors());
    }

    /** @return array<string,mixed> */
    private static function valid(): array
    {
        $connection = ['allowedCidrs' => ['127.0.0.1/32'], 'allowLoopback' => true, 'purpose' => 'Synthetic fixture', 'owner' => 'Test maintainers'];

        return ['EXTCONF' => ['nr_http_guard' => [
            'endpoints'   => ['erp' => AdapterRuntimeFixture::endpoint()],
            'connections' => [
                'files' => ['target' => 'ftps://127.0.0.1:1'] + $connection,
                'queue' => ['target' => 'tcp://127.0.0.1:1'] + $connection,
                'shell' => ['target' => 'ssh://127.0.0.1:1', 'hostPublicKeys' => [HostKeys::ed25519()]] + $connection,
            ],
        ]]];
    }

    /** @param array<string,mixed> $settings */
    private function container(array $settings): ExtensionContainer
    {
        return $this->container = new ExtensionContainer(
            $settings,
            static function (ContainerBuilder $container): void {
                $container->register(ServiceOfAnotherExtension::class)->setAutowired(true)->setPublic(true);
                $container->getDefinition(CacheFlushListener::class)->setPublic(true)->setArgument('$errors', 'php://output');
            },
        );
    }

    /** A handler that answers instead of sending. */
    private function answer(): callable
    {
        return fn (callable $next): callable => function (): FulfilledPromise {
            ++$this->sent;

            return new FulfilledPromise(new Response(204));
        };
    }

    /** @return array<string,callable():object> */
    private function connections(ExtensionContainer $container): array
    {
        $service = $container->services->get(ServiceOfAnotherExtension::class);
        self::assertInstanceOf(ServiceOfAnotherExtension::class, $service);
        $noKeyExchange = static fn (): never => self::fail('There is no server to exchange keys with.');

        return [
            'A client for files' => static fn (): object => $service->connections->fileTransfer('files', new TransferCredentials('transfer', 'fixture pass 9')),
            'A socket'           => static fn (): object => $service->connections->openSocket('queue', 1000),
            'A socket for SSH'   => static fn (): object => $service->connections->openSshSocket('shell', $noKeyExchange, 1000),
        ];
    }

    /** @return array<string,callable():ResponseInterface> every way that this extension and the Core offer */
    private function requests(ExtensionContainer $container): array
    {
        $service = $container->services->get(ServiceOfAnotherExtension::class);
        $core    = $container->services->get(GuzzleClientFactory::class);
        self::assertInstanceOf(ServiceOfAnotherExtension::class, $service);
        self::assertInstanceOf(GuzzleClientFactory::class, $core);

        return [
            'The request factory'                    => static fn (): ResponseInterface => $service->requestFactory->request('https://8.8.8.8/'),
            'The request factory with a context'     => static fn (): ResponseInterface => $service->requestFactory->request('https://8.8.8.8/', 'GET', [], 'webhooks'),
            'A bound client'                         => static fn (): ResponseInterface => $service->endpointClients->forEndpoint('erp')->sendRequest(new Request('GET', 'https://erp.test/')),
            'Public Fetch'                           => static fn (): ResponseInterface => $service->publicFetch->fetch(new Uri('https://8.8.8.8/')),
            'A client of the TYPO3 Core'             => static fn (): ResponseInterface => $core->getClient()->request('GET', 'https://8.8.8.8/'),
            'The client that the container provides' => static function () use ($container): ResponseInterface {
                $client = $container->services->get(ClientInterface::class);
                self::assertInstanceOf(ClientInterface::class, $client);

                return $client->sendRequest(new Request('GET', 'https://8.8.8.8/'));
            },
        ];
    }
}
