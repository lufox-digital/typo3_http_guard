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
use GuzzleHttp\Psr7\Uri;
use LogicException;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\EventListener\RegisterGuardListener;
use Netresearch\NrHttpGuard\Http\ContainerClientFactory;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use Netresearch\NrHttpGuard\Tests\Fixtures\ClientLogWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LogLevel;
use stdClass;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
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

    /** Whether a request passes the handler that stands for the network */
    private bool $online = false;

    private int $tokens = 0;

    private static int $configured = 0;

    protected function setUp(): void
    {
        ClientLogWriter::$created = 0;
        ClientLogWriter::$reasons = [];
        ClientLogWriter::$sends   = false;
        self::$configured         = 0;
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

    /**
     * The factory of the Core creates each of these clients, whatever class the project names.
     *
     * @param Closure(ContainerBuilder): mixed $project the services of a project
     */
    #[DataProvider('clientsOfAProject')]
    public function testAClientThatAProjectDefinesWithTheFactoryOfTheCoreIsGuarded(string $service, Closure $project): void
    {
        $container = $this->container('enforce', project: $project);
        $early     = $container->get($service);
        $early     = $early instanceof stdClass ? $early->client : $early;
        self::assertInstanceOf(ClientInterface::class, $early);
        self::assertSame('configuration_invalid', $this->refusal($early));
        $this->boot($container);
        self::assertSame('address_forbidden', $this->refusal($early));
    }

    public static function clientsOfAProject(): iterable
    {
        $client = static fn (?string $class, array $arguments = []): Closure => static fn (ContainerBuilder $services): mixed => $services->register('own', $class)
            ->setFactory([new Reference(GuzzleClientFactory::class), 'getClient'])->setArguments($arguments)->setPublic(true);
        yield 'with the class' => ['own', $client(Client::class)];
        yield 'with the class and a context' => ['own', $client(Client::class, ['own'])];
        yield 'with a leading backslash' => ['own', $client('\\' . Client::class)];
        yield 'with the interface of Guzzle' => ['own', $client(GuzzleClientInterface::class)];
        yield 'with the interface of PSR-18' => ['own', $client(ClientInterface::class)];
        yield 'instead of the interface, without a class' => [
            ClientInterface::class,
            static function (ContainerBuilder $services): void {
                $services->removeAlias(ClientInterface::class);
                $services->register(ClientInterface::class)->setFactory([new Reference(GuzzleClientFactory::class), 'getClient'])->setPublic(true);
            },
        ];
        yield 'inside the definition of another service' => [
            'service',
            static fn (ContainerBuilder $services): mixed => $services->register('service', stdClass::class)
                ->setProperty('client', (new Definition(Client::class))->setFactory([new Reference(GuzzleClientFactory::class), 'getClient']))->setPublic(true),
        ];
        yield 'with a factory inside the definition' => [
            'own',
            static fn (ContainerBuilder $services): mixed => $services->register('own', Client::class)
                ->setFactory([new Definition(GuzzleClientFactory::class), 'getClient'])->setPublic(true),
        ];
    }

    public function testTheConfiguratorOfAProjectGetsAGuardedClient(): void
    {
        $container = $this->container('enforce', project: static fn (ContainerBuilder $services): mixed => $services->getDefinition(Client::class)->setConfigurator([self::class, 'configure']));
        $client    = $container->get(ClientInterface::class);
        self::assertSame(1, self::$configured);
        self::assertSame('configuration_invalid', $this->refusal($client));
        $this->boot($container);
        self::assertSame('address_forbidden', $this->refusal($client));
    }

    /**
     * As a handler that adds an access token and fetches it itself. TYPO3 creates the handler in an
     * ext_localconf.php, with the client of that time, which does not have the handler.
     */
    #[TestWith(['enforce'])]
    #[TestWith(['observe'])]
    #[TestWith(['disabled'])]
    public function testAHandlerMaySendItsOwnRequestWithTheClient(string $mode): void
    {
        $container = $this->container($mode, ['network' => $this->network()]);
        $client    = $container->get(ClientInterface::class);
        $token     = fn (callable $next): Closure => function (RequestInterface $request, array $options) use ($next, $client): PromiseInterface {
            if (++$this->tokens > 5) {
                throw new LogicException('The handler calls itself.');
            }
            $client->sendRequest(new Request('POST', self::ALLOWED . 'token'));

            return $next($request, $options);
        };
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = ['token' => $token, 'network' => $this->network()];
        $this->boot($container);
        self::assertSame(204, $container->get(RequestFactory::class)->request(self::ALLOWED)->getStatusCode());
        self::assertSame([1, 2], [$this->tokens, $this->sent]);
    }

    /** The first layer of the guard comes before the handlers of the project and the second one after them. */
    #[DataProvider('moments')]
    public function testAHandlerOfAProjectCannotChangeTheServer(bool $early): void
    {
        $rewrite   = static fn (callable $next): Closure => static fn (RequestInterface $request, array $options): PromiseInterface => $next($request->withUri(new Uri('https://erp.test/')), $options);
        $container = $this->container('enforce', ['rewrite' => $rewrite]);
        $client    = $early ? $container->get(ClientInterface::class) : null;
        $this->boot($container);
        self::assertSame('authority_mismatch', $this->refusal($client ?? $container->get(ClientInterface::class), self::ALLOWED));
    }

    public static function moments(): iterable
    {
        yield 'before the registration' => [true];
        yield 'after the registration' => [false];
    }

    /** The registration adapts the redirect setting of TYPO3 to the policy. */
    #[DataProvider('moments')]
    public function testTheClientHasTheRedirectSettingOfThePolicy(bool $early): void
    {
        $container                                             = $this->container('enforce', ['network' => $this->network()]);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['allow_redirects'] = ['max' => 5, 'strict' => false];
        $this->configurePolicy(['mode' => 'enforce', 'redirects' => ['max' => 2]]);
        $client = $early ? $container->get(ClientInterface::class) : null;
        $this->boot($container);
        $client ??= $container->get(GuzzleClientInterface::class);
        self::assertInstanceOf(GuzzleClientInterface::class, $client);
        self::assertSame(204, $client->request('GET', self::ALLOWED)->getStatusCode());
        $this->expectExceptionObject(new PolicyException('redirect_forbidden'));
        $client->request('GET', self::ALLOWED, ['allow_redirects' => ['max' => 3]]);
    }

    /**
     * TYPO3 may load an ext_localconf.php that sets the policy, or the log writers, after the one that sends the request.
     *
     * @param class-string $service
     */
    #[DataProvider('earlyRequests')]
    public function testAnEarlyRequestFixesNeitherThePolicyNorTheLogWriters(string $service, string $mode, bool $guardLoaded): void
    {
        $container = $this->container($mode, ['network' => $this->network()]);
        $objects   = $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'];
        if (!$guardLoaded) {
            $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'] = [];
        }
        $refused = $mode === 'enforce' ? 'configuration_invalid' : null;
        self::assertSame($refused, $this->refusal($container->get($service)));
        self::assertSame($refused === null ? [] : [$refused], ClientLogWriter::$reasons);

        $this->configurePolicy(['deniedCidrs' => ['8.8.4.4/32']]);
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects']             = $objects;
        $GLOBALS['TYPO3_CONF_VARS']['LOG']['writerConfiguration'] = [];
        $this->boot($container);
        $this->online = true;
        self::assertSame((new ConfigurationLoader())->load()->revision, $container->get(PolicyRegistry::class)->newContext()->policyRevision);
        self::assertSame('address_forbidden', $this->refusal($container->get($service)));
        self::assertSame($refused === null ? [] : [$refused], ClientLogWriter::$reasons);
    }

    public static function earlyRequests(): iterable
    {
        foreach ([ClientInterface::class => 'client', RequestFactory::class => 'request factory'] as $service => $name) {
            foreach (['enforce', 'observe', 'disabled'] as $mode) {
                yield $name . ', ' . $mode . ', before ext_localconf.php of the guard' => [$service, $mode, false];
                yield $name . ', ' . $mode . ', after it' => [$service, $mode, true];
            }
        }
    }

    #[DataProvider('unprotectedModes')]
    public function testAnEarlyRequestLeavesNoUnguardedClient(string $mode): void
    {
        $container = $this->container($mode);
        $client    = $container->get(GuzzleClientInterface::class);
        self::assertInstanceOf(Client::class, $client);
        $client->getConfig('handler')->setHandler(static fn (): PromiseInterface => Create::promiseFor(new Response(204)));
        self::assertNull($this->refusal($client));
        $this->configurePolicy(['mode' => 'enforce']);
        $this->boot($container);
        self::assertSame('address_forbidden', $this->refusal($client));
    }

    public function testTheRateLimitOfTheLogAppliesToEarlyRequests(): void
    {
        $client = $this->container('enforce')->get(ClientInterface::class);
        $this->configurePolicy(['logging' => ['denyRateLimitPerMinute' => 2]]);
        for ($request = 0; $request < 3; ++$request) {
            self::assertSame('configuration_invalid', $this->refusal($client));
        }
        self::assertSame(['configuration_invalid', 'configuration_invalid'], ClientLogWriter::$reasons);
    }

    public function testARequestBeforeTheRegistrationIsRefusedAndLogged(): void
    {
        $container = $this->container('enforce', ['network' => $this->network()]);
        $client    = $container->get(ClientInterface::class);
        self::assertSame('configuration_invalid', $this->refusal($client));
        self::assertSame(0, $this->sent);
        self::assertSame(['configuration_invalid'], ClientLogWriter::$reasons);
        self::assertInstanceOf(Client::class, $client);
        self::assertSame(PromiseInterface::REJECTED, $client->sendAsync(new Request('GET', self::ALLOWED))->getState());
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
        self::assertSame(['configuration_invalid'], ClientLogWriter::$reasons);
        // The policy stands for the rest of the process now, so its reporter counts the refusal.
        self::assertSame([1], array_column($container->get('nr_http_guard.decision_log')->metrics(), 'count'));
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

    /** Its log server is one that the policy refuses, so each entry causes a further refusal. */
    public function testALogWriterThatSendsEachEntryIsNotCalledWithoutEnd(): void
    {
        $container = $this->container('enforce');
        $this->boot($container);
        ClientLogWriter::$sends = true;
        self::assertSame('address_forbidden', $this->refusal($container->get(ClientInterface::class)));
        self::assertSame(['address_forbidden', 'address_forbidden'], ClientLogWriter::$reasons);
        // The refusal of the log server is logged once a minute.
        self::assertSame('address_forbidden', $this->refusal($container->get(ClientInterface::class)));
        self::assertCount(3, ClientLogWriter::$reasons);
    }

    /** @param Closure(ContainerBuilder): mixed $project the services of a project */
    #[DataProvider('definitions')]
    public function testTheGuardCreatesOnlyTheClientsOfTheCore(string $service, Closure $project, bool $created): void
    {
        $client  = $this->services('enforce', project: $project)->findDefinition($service);
        $client  = $client->getProperties()['inner'] ?? $client;
        $factory = $client->getFactory();
        $factory = is_array($factory) ? $factory[0] : null;
        self::assertSame($created, $factory instanceof Definition && $factory->getClass() === ContainerClientFactory::class);
    }

    public static function definitions(): iterable
    {
        yield 'the client of the Core' => [ClientInterface::class, static fn (ContainerBuilder $services): null => null, true];
        yield 'the client of the Core behind a decorator' => [
            ClientInterface::class,
            static fn (ContainerBuilder $services): mixed => $services->register('decorator', stdClass::class)->setDecoratedService(Client::class)->setProperty('inner', new Reference('decorator.inner')),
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

    /** Symfony removes a service that nobody uses only after this pass. */
    public function testAnUnusedClientOfAMissingFactoryDoesNotStopTheContainer(): void
    {
        $services = $this->services('enforce', project: static fn (ContainerBuilder $services): mixed => $services->register('unused', Client::class)->setFactory([new Reference('missing'), 'getClient']));
        self::assertFalse($services->has('unused'));
    }

    public static function client(): Client
    {
        return new Client();
    }

    public static function configure(ClientInterface $client): void
    {
        self::assertInstanceOf(Client::class, $client);
        ++self::$configured;
    }

    /**
     * @param array<string, callable>                 $handlers the handlers of other extensions
     * @param (Closure(ContainerBuilder): mixed)|null $project  the services of a project
     */
    private function container(string $mode, array $handlers = [], ?Closure $project = null): ContainerInterface
    {
        $class = 'ContainerWithClient' . ++self::$containers;
        // TYPO3 changes and runs the exported code in the same way.
        $code = preg_replace('/new ([^\(\s]+)\(/', '\\' . GeneralUtility::class . '::makeInstanceForDi(\\1::class, ', (new PhpDumper($this->services($mode, $handlers, $project)))->dump(['class' => $class]));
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
        $services->getDefinition(PolicyRegistry::class)->setPublic(true);
        $services->getDefinition('nr_http_guard.decision_log')->setPublic(true);
        if ($project instanceof Closure) {
            $project($services);
        }
        $services->compile();

        return $services;
    }

    /** @param array<string, mixed> $policy */
    private function configurePolicy(array $policy): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = $policy;
    }

    private function boot(ContainerInterface $container): void
    {
        $container->get(RegisterGuardListener::class)(new BootCompletedEvent(false));
    }

    /** @return callable(callable): callable */
    private function network(): callable
    {
        return fn (callable $next): callable => function (RequestInterface $request, array $options) use ($next): PromiseInterface {
            ++$this->sent;

            return $this->online ? $next($request, $options) : Create::promiseFor(new Response(204));
        };
    }

    private function refusal(ClientInterface|RequestFactory $client, string $uri = self::FORBIDDEN): ?string
    {
        try {
            $client instanceof RequestFactory ? $client->request($uri) : $client->sendRequest(new Request('GET', $uri));
        } catch (PolicyException $error) {
            return $error->reasonCode();
        }

        return null;
    }
}
