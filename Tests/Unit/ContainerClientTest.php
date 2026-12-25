<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\EventListener\RegisterGuardListener;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use Netresearch\NrHttpGuard\Tests\Fixtures\ClientLogWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LogLevel;
use stdClass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use TYPO3\CMS\Core\Core\Event\BootCompletedEvent;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\ServiceProvider;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * TYPO3 keeps one HTTP client in the container, and the client keeps the handlers that are registered
 * when it is created. A handler of another extension that answers by itself stands for the network.
 */
final class ContainerClientTest extends TestCase
{
    private const ALLOWED = 'https://api.example/';

    private const FORBIDDEN = 'http://127.0.0.1:7001/';

    private static int $containers = 0;

    private ?AdapterRuntimeFixture $fixture = null;

    private int $sent = 0;

    protected function setUp(): void
    {
        ClientLogWriter::$created = 0;
        ClientLogWriter::$reasons = [];
    }

    protected function tearDown(): void
    {
        $this->fixture?->restore();
        GeneralUtility::purgeInstances();
    }

    #[DataProvider('interfaces')]
    public function testAClientThatIsNeededBeforeTheRegistrationIsGuarded(string $interface): void
    {
        $container = $this->container('enforce');
        $early     = $container->get($interface);
        self::assertInstanceOf(Client::class, $early);
        $this->boot($container);
        self::assertSame($early, $container->get($interface));
        self::assertSame('address_forbidden', $this->refusal($early));
    }

    public static function interfaces(): iterable
    {
        yield 'PSR-18' => [ClientInterface::class];
        yield 'Guzzle' => [GuzzleClientInterface::class];
    }

    public function testARequestBeforeTheRegistrationIsRefusedAndLogged(): void
    {
        $container = $this->container('enforce', ['network' => $this->network()]);
        $client    = $container->get(ClientInterface::class);
        self::assertSame('configuration_invalid', $this->refusal($client));
        self::assertSame(0, $this->sent);
        self::assertSame(['configuration_invalid'], ClientLogWriter::$reasons);
        // The refusal ends with the registration.
        $this->boot($container);
        self::assertSame(204, $client->sendRequest(new Request('GET', self::ALLOWED))->getStatusCode());
        self::assertSame(1, $this->sent);
    }

    public function testAFirstRequestAfterTheHandlersWereReplacedIsRefused(): void
    {
        $container = $this->container('enforce');
        $this->boot($container);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = ['network' => $this->network()];
        self::assertSame('configuration_invalid', $this->refusal($container->get(ClientInterface::class)));
        self::assertSame(0, $this->sent);
    }

    #[DataProvider('unprotectedModes')]
    public function testAModeWithoutProtectionSendsEarlyRequests(string $mode): void
    {
        $client = $this->container($mode, ['network' => $this->network()])->get(ClientInterface::class);
        self::assertSame(204, $client->sendRequest(new Request('GET', self::FORBIDDEN))->getStatusCode());
        self::assertSame(1, $this->sent);
        self::assertSame([], ClientLogWriter::$reasons);
    }

    public static function unprotectedModes(): iterable
    {
        yield 'observe' => ['observe'];
        yield 'disabled' => ['disabled'];
    }

    public function testALogWriterGetsAGuardedClient(): void
    {
        $container = $this->container('enforce');
        // The registration creates the reporter of the guard. The writer needs the client in its constructor.
        $this->boot($container);
        self::assertSame(0, ClientLogWriter::$created);
        self::assertSame('address_forbidden', $this->refusal($container->get(ClientInterface::class)));
        self::assertSame(1, ClientLogWriter::$created);
        self::assertSame(['address_forbidden'], ClientLogWriter::$reasons);
        self::assertSame('address_forbidden', $this->refusal(ClientLogWriter::$client));
    }

    /** @param Closure(ContainerBuilder): mixed $project the services of a project */
    #[DataProvider('definitions')]
    public function testOnlyAClientThatTheCoreCreatesIsDeferred(string $service, Closure $project, bool $deferred): void
    {
        self::assertSame($deferred, $this->services('enforce', project: $project)->findDefinition($service)->isLazy());
    }

    public static function definitions(): iterable
    {
        yield 'the client of the Core' => [ClientInterface::class, static fn (ContainerBuilder $services): null => null, true];
        yield 'the client of the Core behind a decorator' => [
            'decorator.inner',
            static fn (ContainerBuilder $services): mixed => $services->register('decorator', stdClass::class)->setDecoratedService(Client::class)->setProperty('inner', new Reference('decorator.inner')),
            true,
        ];
        yield 'an own client from the factory of the Core' => [
            'own',
            static fn (ContainerBuilder $services): mixed => $services->register('own', Client::class)->setFactory([new Reference(GuzzleClientFactory::class), 'getClient'])->setArguments(['own'])->setPublic(true),
            true,
        ];
        yield 'a client from a factory that decorates the one of the Core' => [
            ClientInterface::class,
            static fn (ContainerBuilder $services): mixed => $services->register('factory', self::class)->setDecoratedService(GuzzleClientFactory::class),
            false,
        ];
        yield 'a client from another factory' => [
            ClientInterface::class,
            static fn (ContainerBuilder $services): mixed => $services->getDefinition(Client::class)->setFactory([self::class, 'client']),
            false,
        ];
        yield 'a client without a factory' => [
            ClientInterface::class,
            static fn (ContainerBuilder $services): mixed => $services->getDefinition(Client::class)->setFactory(null),
            false,
        ];
    }

    public function testADeferredClientKeepsTheConfiguratorOfAProject(): void
    {
        $services = $this->services('enforce', project: static fn (ContainerBuilder $services): mixed => $services->getDefinition(Client::class)->setConfigurator([self::class, 'client']));
        self::assertSame([self::class, 'client'], $services->findDefinition(ClientInterface::class)->getConfigurator());
    }

    public static function client(): Client
    {
        return new Client();
    }

    /** @param array<string, callable> $handlers the handlers of other extensions */
    private function container(string $mode, array $handlers = []): ContainerInterface
    {
        $class = 'ContainerWithClient' . ++self::$containers;
        // TYPO3 changes and runs the exported code in the same way.
        $code = preg_replace('/new ([^\(\s]+)\(/', '\\' . GeneralUtility::class . '::makeInstanceForDi(\\1::class, ', (new PhpDumper($this->services($mode, $handlers)))->dump(['class' => $class]));
        $file = tmpfile();
        fwrite($file, $code);
        require stream_get_meta_data($file)['uri'];
        $container = new $class();
        $container->set(PackageManager::class, $this->createStub(PackageManager::class));
        GeneralUtility::setContainer($container);

        return $container;
    }

    /**
     * @param array<string, callable>                 $handlers the handlers of other extensions
     * @param (Closure(ContainerBuilder): mixed)|null $project  the services of a project
     */
    private function services(string $mode, array $handlers = [], ?Closure $project = null): ContainerBuilder
    {
        $this->fixture = new AdapterRuntimeFixture(['mode' => $mode], ['handler' => $handlers], register: false);
        // The writer of every logger, so that no service of the guard may create its logger too early.
        $GLOBALS['TYPO3_CONF_VARS']['LOG']['writerConfiguration'] = [LogLevel::WARNING => [ClientLogWriter::class => []]];
        // What the Core provides, as far as HTTP Guard needs it. LoggerInterface is missing on purpose:
        // TYPO3 creates such a logger, and its writers, together with the service that asks for it.
        $services = new ContainerBuilder();
        $services->register(LogManager::class);
        foreach ([ConnectionPool::class, PackageManager::class] as $id) {
            $services->register($id)->setSynthetic(true)->setPublic(true);
        }
        $services->register(GuzzleClientFactory::class)->setPublic(true);
        $services->register(RequestFactory::class)->setFactory([ServiceProvider::class, 'getRequestFactory'])->setArguments([new Reference('service_container')])->setPublic(true);
        $services->setAlias(RequestFactoryInterface::class, RequestFactory::class)->setPublic(true);
        $services->register(Client::class)->setFactory([new Reference(GuzzleClientFactory::class), 'getClient']);
        $services->setAlias(ClientInterface::class, Client::class)->setPublic(true);
        $services->setAlias(GuzzleClientInterface::class, Client::class)->setPublic(true);
        $files = new FileLocator(dirname(__DIR__, 2) . '/Configuration');
        (new PhpFileLoader($services, $files))->load('Services.php');
        (new YamlFileLoader($services, $files))->load('Services.yaml');
        $services->getDefinition(RegisterGuardListener::class)->setPublic(true);
        if ($project instanceof Closure) {
            $project($services);
        }
        $services->compile();

        return $services;
    }

    private function boot(ContainerInterface $container): void
    {
        $container->get(RegisterGuardListener::class)(new BootCompletedEvent(false));
    }

    /** @return callable(callable): callable */
    private function network(): callable
    {
        return fn (callable $next): callable => function () use ($next): PromiseInterface {
            unset($next);
            ++$this->sent;

            return Create::promiseFor(new Response(204));
        };
    }

    private function refusal(ClientInterface $client): ?string
    {
        try {
            $client->sendRequest(new Request('GET', self::FORBIDDEN));
        } catch (PolicyException $error) {
            return $error->reasonCode();
        }

        return null;
    }
}
