<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use ArrayObject;
use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use LogicException;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\SystemClock;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticsService;
use Netresearch\NrHttpGuard\EventListener\RegisterGuardListener;
use Netresearch\NrHttpGuard\Http\ContainerClientFactory;
use Netresearch\NrHttpGuard\Http\RegistrationMessage;
use Netresearch\NrHttpGuard\Service\LibraryServiceFactory;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use Netresearch\NrHttpGuard\Tests\Fixtures\ClientLogWriter;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LogLevel;
use RuntimeException;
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
use TYPO3\CMS\Core\Log\LogRecord;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\ServiceProvider;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Vendor\SitePackage\Log\LogServerWriter;

/**
 * TYPO3 keeps one HTTP client in the container, and the client keeps the handlers that are registered
 * when it is created. A handler of another extension that answers by itself stands for the network.
 */
final class ContainerClientTest extends TestCase
{
    private const ALLOWED = 'https://api.example/';

    private const FORBIDDEN = 'http://127.0.0.1:7001/';

    private const MANUAL = __DIR__ . '/../../Documentation';

    private static int $containers = 0;

    private ?AdapterRuntimeFixture $fixture = null;

    private int $sent = 0;

    /** Whether a request passes the handler that stands for the network */
    private bool $online = false;

    private int $tokens = 0;

    private static int $configured = 0;

    /** what the configurator of the project adds to the client */
    private static ?Closure $added = null;

    protected function setUp(): void
    {
        ClientLogWriter::$created = 0;
        ClientLogWriter::$reasons = [];
        ClientLogWriter::$ports   = [];
        ClientLogWriter::$sends   = false;
        ClientLogWriter::$waits   = true;
        ClientLogWriter::$open    = [];
        self::$configured         = 0;
        self::$added              = null;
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

    /** The guard has to put its layers into the handler stack of the client. */
    #[DataProvider('clientsWithoutAStack')]
    public function testAClientThatCannotTakeTheLayersOfTheGuardIsRefused(bool $guzzle): void
    {
        $client  = $guzzle ? new Client(['handler' => static fn (): never => throw new LogicException('No request is sent')]) : $this->createStub(GuzzleClientInterface::class);
        $clients = $this->createStub(GuzzleClientFactory::class);
        $clients->method('getClient')->willReturn($client);
        $unused  = static fn (): never => throw new LogicException('Nothing is reported');
        $factory = new ContainerClientFactory(new DiagnosticBootState(), new LibraryServiceFactory(new LogManager()), new SystemClock(), $unused, $unused);
        $this->expectExceptionObject(new PolicyException('configuration_invalid'));
        $factory->create($clients);
    }

    public static function clientsWithoutAStack(): iterable
    {
        yield 'the client of Guzzle with a handler that is no stack' => [true];
        yield 'another client' => [false];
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

    /** The manual names this way for a handler that a project adds to its client. */
    #[DataProvider('modes')]
    public function testAHandlerThatAProjectAddsBeforeTheLastLayerOfTheGuardRunsAndIsJudged(string $mode): void
    {
        self::$added = static fn (callable $next): Closure => static fn (RequestInterface $request, array $options): PromiseInterface => $request->getUri()->getPath() === '/moved'
            ? $next($request->withUri(new Uri('https://erp.test/')), $options)
            : Create::promiseFor(new Response(204, ['X-Handler' => 'project']));
        $container = $this->container($mode, project: static fn (ContainerBuilder $services): mixed => $services->getDefinition(Client::class)->setConfigurator([self::class, 'configure']));
        $client    = $container->get(ClientInterface::class);
        $this->boot($container);
        self::assertSame('project', $client->sendRequest(new Request('GET', self::ALLOWED))->getHeaderLine('X-Handler'));
        $client->getConfig('handler')->setHandler($this->network()(static fn (): null => null));
        self::assertSame($mode === 'enforce' ? 'authority_mismatch' : null, $this->refusal($client, self::ALLOWED . 'moved'));
        self::assertSame($mode === 'disabled' ? [] : ['authority_mismatch'], ClientLogWriter::$reasons);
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

    /** The option means the same to the caller, whatever the setting of TYPO3 was when the client was created. */
    #[DataProvider('modes')]
    public function testACallWithoutRedirectsFollowsNoneWhenTheSettingChanges(string $mode): void
    {
        $moved = fn (callable $next): Closure => function () use ($next): PromiseInterface {
            unset($next);
            ++$this->sent;

            return Create::promiseFor(new Response(302, ['Location' => '/next']));
        };
        $container                                             = $this->container($mode, ['moved' => $moved]);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['allow_redirects'] = false;
        $client                                                = $container->get(GuzzleClientInterface::class);
        self::assertInstanceOf(Client::class, $client);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['allow_redirects'] = ['max' => 5, 'strict' => false];
        $this->boot($container);
        self::assertSame(302, $client->sendRequest(new Request('GET', self::ALLOWED))->getStatusCode());
        self::assertSame(302, $client->request('GET', self::ALLOWED, ['allow_redirects' => false])->getStatusCode());
        self::assertSame(2, $this->sent);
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
        $reasons = $mode === 'disabled' ? [] : ['configuration_invalid'];
        self::assertSame($mode === 'enforce' ? 'configuration_invalid' : null, $this->refusal($container->get($service)));
        self::assertSame($reasons, ClientLogWriter::$reasons);
        self::assertSame($mode === 'disabled' ? [] : [7001], ClientLogWriter::$ports);

        $this->configurePolicy(['deniedCidrs' => ['8.8.4.4/32']]);
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects']             = $objects;
        $GLOBALS['TYPO3_CONF_VARS']['LOG']['writerConfiguration'] = [];
        $this->boot($container);
        $this->online = true;
        self::assertSame((new ConfigurationLoader())->load()->revision, $container->get(PolicyRegistry::class)->newContext()->policyRevision);
        self::assertSame('address_forbidden', $this->refusal($container->get($service)));
        self::assertSame($reasons, ClientLogWriter::$reasons);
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

    public static function modes(): iterable
    {
        yield 'enforce' => ['enforce'];
        yield 'observe' => ['observe'];
        yield 'disabled' => ['disabled'];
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

    /**
     * The registered policy stands until the process ends, for the request factory and for the client.
     *
     * @param mixed $settings what an extension writes into the policy after booting
     */
    #[DataProvider('laterPolicies')]
    public function testAPolicyThatChangesAfterTheRegistrationHasNoEffect(mixed $settings): void
    {
        foreach (['enforce' => 'deny', 'observe' => 'would_deny'] as $mode => $decision) {
            $this->sent = 0;
            $container  = $this->container($mode);
            $client     = $container->get(ClientInterface::class);
            $this->boot($container);
            $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = $settings;
            $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']          = ['network' => $this->network()];
            $client->getConfig('handler')->setHandler($this->network()(static fn (): null => null));
            $senders = [
                'request factory' => static fn (): mixed => $container->get(RequestFactory::class)->request(self::FORBIDDEN),
                'client'          => static fn (): mixed => $client->sendRequest(new Request('GET', self::FORBIDDEN)),
            ];
            foreach ($senders as $sender => $send) {
                try {
                    $send();
                    $reason = null;
                } catch (PolicyException $error) {
                    $reason = $error->reasonCode();
                }
                self::assertSame($mode === 'enforce' ? 'configuration_invalid' : null, $reason, $mode . ', ' . $sender);
            }
            self::assertSame($mode === 'enforce' ? 0 : 2, $this->sent, $mode);
            $metrics = $container->get('nr_http_guard.decision_log')->metrics();
            self::assertSame([[$mode, $decision, 'configuration_invalid', 2]], array_map(static fn (array $metric): array => [$metric['labels']['mode'], $metric['labels']['decision'], $metric['labels']['reasonCode'], $metric['count']], $metrics));
            $this->fixture?->restore();
        }
    }

    public static function laterPolicies(): iterable
    {
        yield 'disabled' => [['mode' => 'disabled']];
        yield 'observe' => [['mode' => 'observe']];
        yield 'enforce' => [['mode' => 'enforce']];
        yield 'an invalid one' => ['no array'];
    }

    /**
     * Enforce mode refuses each of these requests. Whoever prepares it with observe mode finds them in the log.
     *
     * @param Closure(array<string, callable>, callable): mixed $change what an extension does with the handlers after booting
     */
    #[DataProvider('changedHandlers')]
    public function testObserveModeReportsARequestWithoutTheHandlersOfTheGuard(Closure $change): void
    {
        foreach (['observe' => ['configuration_invalid', 'configuration_invalid'], 'disabled' => []] as $mode => $reasons) {
            ClientLogWriter::$reasons = [];
            $this->sent               = 0;
            $container                = $this->container($mode, ['network' => $this->network()]);
            $client                   = $container->get(ClientInterface::class);
            $this->boot($container);
            self::assertNull($this->refusal($client, self::ALLOWED));
            self::assertSame([], ClientLogWriter::$reasons);
            $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = $change($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'], $this->network());
            self::assertNull($this->refusal($client));
            self::assertNull($this->refusal($client, self::ALLOWED));
            self::assertSame(3, $this->sent);
            self::assertSame($reasons, ClientLogWriter::$reasons);
            $decisions = array_column($container->get('nr_http_guard.decision_log')->metrics(), 'labels');
            self::assertSame($mode === 'observe' ? ['would_deny'] : [], array_column($decisions, 'decision'));
            $this->fixture?->restore();
        }
    }

    public static function changedHandlers(): iterable
    {
        yield 'a handler behind those of the guard' => [static fn (array $handlers, callable $own): array => $handlers + ['own' => $own]];
        yield 'a handler before those of the guard' => [static fn (array $handlers, callable $own): array => ['own' => $own] + $handlers];
        yield 'another list' => [static fn (array $handlers, callable $own): array => ['own' => $own]];
        yield 'no list' => [static fn (): null => null];
    }

    /** A handler of the guard that is still in the list refuses what the request factory sends, in every mode. */
    #[DataProvider('laterHandlers')]
    public function testAHandlerThatComesAfterBootingChangesWhatIsSent(Closure $change, bool $factorySends): void
    {
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            $container = $this->container($mode, ['network' => $this->network()]);
            $this->boot($container);
            $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = $change($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'], static fn (callable $next): callable => $next);
            $sends                                         = $mode !== 'enforce';
            self::assertSame($sends ? null : 'configuration_invalid', $this->refusal($container->get(ClientInterface::class)), $mode);
            self::assertSame($sends && $factorySends ? null : 'configuration_invalid', $this->refusal($container->get(RequestFactory::class)), $mode);
            $this->fixture?->restore();
        }
    }

    public static function laterHandlers(): iterable
    {
        yield 'behind those of the guard' => [static fn (array $handlers, callable $own): array => $handlers + ['own' => $own], false];
        yield 'before those of the guard' => [static fn (array $handlers, callable $own): array => ['own' => $own] + $handlers, false];
        yield 'instead of those of the guard' => [static fn (array $handlers, callable $own): array => ['own' => $own, 'network' => $handlers['network']], true];
    }

    /** TYPO3 sets up an activated extension with a second container, which never completes booting. */
    #[DataProvider('modes')]
    public function testASecondContainerTreatsARequestWithoutTheHandlersLikeTheFirstOne(string $mode): void
    {
        $first = $this->container($mode);
        $this->boot($first);
        $second = new ($first::class)();
        GeneralUtility::setContainer($second);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = ['network' => $this->network()];
        foreach ([ClientInterface::class, RequestFactory::class] as $service) {
            self::assertSame($mode === 'enforce' ? 'configuration_invalid' : null, $this->refusal($second->get($service)), $service);
        }
        self::assertSame($mode === 'enforce' ? 0 : 2, $this->sent);
        self::assertSame($mode === 'disabled' ? [] : ['configuration_invalid', 'configuration_invalid'], ClientLogWriter::$reasons);
    }

    /** The guard trusts the class that a project puts in place of the client factory, so the diagnosis has to look at its clients. */
    #[DataProvider('clientFactories')]
    public function testTheDoctorLooksAtTheClientsOfTheClientFactory(string $method, ?string $message): void
    {
        foreach (['enforce' => 0, 'observe' => 2, 'disabled' => 2] as $mode => $exitCode) {
            $container = $this->container($mode, project: static fn (ContainerBuilder $services): mixed => $services->getDefinition(GuzzleClientFactory::class)->setFactory([self::class, $method]));
            $this->boot($container);
            $result = $container->get(DiagnosticsService::class)->doctor();
            self::assertSame($message === null ? $exitCode : 3, $result->exitCode, $mode);
            self::assertSame($exitCode === 0 && $message === null, $result->payload['protected'], $mode);
            self::assertSame($message === null ? null : 'configuration_invalid', $result->payload['reasonCode'], $mode);
            self::assertSame($message === null, !isset($result->payload['message']), $mode);
            if ($message !== null) {
                self::assertStringEndsWith($message, $result->payload['message']);
            }
            $this->fixture?->restore();
        }
    }

    public static function clientFactories(): iterable
    {
        $unguarded = '. Its clients do not contain the handlers of HTTP Guard, so nothing judges their requests: the project or another extension defines or decorates this service.';
        yield 'with the handlers of TYPO3' => ['usualClientFactory', null];
        yield 'without the handlers of TYPO3' => ['ownClientFactory', $unguarded];
        yield 'without the first handler of the guard' => ['clientFactoryWithoutTheFirstLayer', $unguarded];
        yield 'without the last handler of the guard' => ['clientFactoryWithoutTheLastLayer', $unguarded];
        yield 'without a stack of handlers' => ['plainClientFactory', $unguarded];
        yield 'without a client' => ['failingClientFactory', 'TYPO3 cannot create an HTTP client, so every request fails in every mode.'];
    }

    /** Guzzle creates no client with such a setting, so every request fails, also in the modes in which the guard stops none. */
    #[DataProvider('modes')]
    public function testTheDoctorNamesASettingWithWhichGuzzleCreatesNoClient(string $mode): void
    {
        $container = $this->container($mode);
        $this->boot($container);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['base_uri'] = 'http://:80';
        $result                                         = $container->get(DiagnosticsService::class)->doctor();
        self::assertSame([3, false, $mode === 'enforce' ? 'option_forbidden' : 'configuration_invalid'], [$result->exitCode, $result->payload['protected'], $result->payload['reasonCode']]);
        self::assertSame(['HTTP.base_uri must be a URL'], $result->payload['warnings']['refusedHttpSettings']);
        self::assertStringContainsString(': HTTP.base_uri must be a URL. They are in ', $result->payload['message']);
    }

    /**
     * Without Composer, a process of PHP-FPM can build the service container after an update from the former Services.php that
     * OPcache still holds. The client of such a container sends without the guard when it is needed before the registration.
     */
    public function testTheDoctorReportsAContainerFromTheFilesOfRelease015(): void
    {
        $container = $this->container('enforce', ['network' => $this->network()], file: dirname(__DIR__) . '/Fixtures/ServicesOfRelease015.php');
        $early     = $container->get(ClientInterface::class);
        $this->boot($container);
        self::assertSame([null, 1], [$this->refusal($early), $this->sent]);
        $result = $container->get(DiagnosticsService::class)->doctor();
        self::assertSame([false, 'configuration_invalid', 3], [$result->payload['protected'], $result->payload['reasonCode'], $result->exitCode]);
        self::assertSame(RegistrationMessage::OUTDATED_CONTAINER, $result->payload['message']);
    }

    /** The argument is optional. Without its wiring, the command would report on every site that nothing is recorded. */
    public function testTheDoctorReportsTheRecordingOfTheContainer(): void
    {
        $container = $this->container('enforce');
        $container->set(ConnectionPool::class, $this->createStub(ConnectionPool::class));
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['nr_http_guard']['statisticsEnabled'] = '1';
        self::assertTrue($container->get(DiagnosticsService::class)->doctor()->payload['statistics']['enabled']);
    }

    public static function usualClientFactory(): GuzzleClientFactory
    {
        return self::clientFactory((new GuzzleClientFactory())->getClient(...));
    }

    public static function ownClientFactory(): GuzzleClientFactory
    {
        return self::clientFactory(static fn (): Client => new Client());
    }

    public static function clientFactoryWithoutTheFirstLayer(): GuzzleClientFactory
    {
        return self::clientFactoryWithout('nr/http-guard-boundary');
    }

    public static function clientFactoryWithoutTheLastLayer(): GuzzleClientFactory
    {
        return self::clientFactoryWithout('nr/http-guard-terminal');
    }

    private static function clientFactoryWithout(string $handler): GuzzleClientFactory
    {
        return self::clientFactory(static function () use ($handler): GuzzleClientInterface {
            $client = (new GuzzleClientFactory())->getClient();
            self::assertInstanceOf(Client::class, $client);
            $client->getConfig('handler')->remove($handler);

            return $client;
        });
    }

    public static function plainClientFactory(): GuzzleClientFactory
    {
        return self::clientFactory(static fn (): Client => new Client(['handler' => static fn (): PromiseInterface => Create::promiseFor(new Response(204))]));
    }

    public static function failingClientFactory(): GuzzleClientFactory
    {
        return self::clientFactory(static fn (): never => throw new RuntimeException('no client'));
    }

    private static function clientFactory(Closure $client): GuzzleClientFactory
    {
        $factory = self::createStub(GuzzleClientFactory::class);
        $factory->method('getClient')->willReturnCallback($client);

        return $factory;
    }

    /** Retry middleware of a project that repeats every failure of Guzzle also meets a refusal. */
    public function testARepeatedRequestKeepsTheReasonOfItsRefusal(): void
    {
        $attempts = 0;
        $repeat   = Middleware::retry(static function (int $retries, RequestInterface $request, mixed $response, mixed $error) use (&$attempts): bool {
            ++$attempts;

            return $retries < 3 && $error instanceof GuzzleException;
        }, static fn (): int => 0);
        $container = $this->container('enforce', ['repeat' => $repeat]);
        $this->boot($container);
        self::assertSame('address_forbidden', $this->refusal($container->get(ClientInterface::class)));
        self::assertSame(4, $attempts);
        self::assertSame(['address_forbidden'], ClientLogWriter::$reasons);
    }

    /** Enforce mode refuses each of these requests, so observe mode has to say which ones extensions send that early. */
    #[DataProvider('unprotectedModes')]
    public function testAModeWithoutProtectionSendsEarlyRequests(string $mode): void
    {
        $container = $this->container($mode, ['network' => $this->network()]);
        foreach ([ClientInterface::class, RequestFactory::class] as $service) {
            self::assertNull($this->refusal($container->get($service)));
            self::assertNull($this->refusal($container->get($service), self::ALLOWED));
        }
        self::assertSame(4, $this->sent);
        self::assertSame($mode === 'observe' ? array_fill(0, 4, 'configuration_invalid') : [], ClientLogWriter::$reasons);
        self::assertSame($mode === 'observe' ? [7001, 443, 7001, 443] : [], ClientLogWriter::$ports);
    }

    /** Such a request passes both layers of the guard. */
    public function testObserveModeReportsAnEarlyRequestOnce(): void
    {
        $client = $this->container('observe')->get(ClientInterface::class);
        self::assertInstanceOf(Client::class, $client);
        $client->getConfig('handler')->setHandler(new MockHandler([new Response()]));
        self::assertNull($this->refusal($client));
        self::assertSame(['configuration_invalid'], ClientLogWriter::$reasons);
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

    /**
     * The guard decides about the request of such a writer only after the writer has returned. An endless chain of these
     * decisions would use up the entries of a minute, and the refusals of the application would be missing in the log.
     * The refusal of the log server is logged once a minute.
     */
    public function testALogWriterThatDoesNotWaitLeavesTheRefusalsOfTheApplicationInTheLog(): void
    {
        $container = $this->container('enforce');
        $this->boot($container);
        [ClientLogWriter::$sends, ClientLogWriter::$waits] = [true, false];
        for ($request = 0; $request < 5; ++$request) {
            self::assertSame('address_forbidden', $this->refusal($container->get(ClientInterface::class)));
        }
        while (ClientLogWriter::$open !== []) {
            try {
                array_shift(ClientLogWriter::$open)->wait();
                self::fail('The policy refuses the log server.');
            } catch (PolicyException $refusal) {
                self::assertSame('address_forbidden', $refusal->reasonCode());
            }
        }
        self::assertSame([7001 => 5, 7002 => 1], array_count_values(ClientLogWriter::$ports));
    }

    /**
     * An entry can come at any time, for example for a PHP warning in the ext_localconf.php of an extension.
     * TYPO3 passes the exception of a writer on, and while it boots, nobody catches it.
     */
    #[DataProvider('modes')]
    public function testTheLogWriterOfTheManualNeverThrows(string $mode): void
    {
        require_once self::MANUAL . '/Api/_LogServerWriter.php';
        $entry    = new LogRecord('Vendor.SitePackage', LogLevel::WARNING, 'An entry');
        $received = new ArrayObject();
        $limits   = new ArrayObject();
        $server   = static fn (callable $next): Closure => static function (RequestInterface $request, array $options) use ($next, $received, $limits): PromiseInterface {
            unset($next);
            $received->append($request->getMethod() . ' ' . $request->getUri() . ' ' . $request->getBody());
            $limits->append([$options['timeout'], $options['connect_timeout']]);

            return count($received) === 1 ? Create::promiseFor(new Response(204)) : Create::rejectionFor(new ConnectException('The log server does not answer.', $request));
        };
        $writer = new LogServerWriter();
        self::assertSame($writer, $writer->writeLog($entry));
        $container                                             = $this->container($mode, ['server' => $server]);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['timeout']         = 3;
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['connect_timeout'] = 1;
        $this->configurePolicy([
            'mode'      => $mode,
            'endpoints' => ['log-server' => ['origin' => 'https://logs.internal.example', 'allowedCidrs' => ['10.23.8.20/32'], 'methods' => ['POST'], 'purpose' => 'Central log', 'owner' => 'Operations']],
            'resolver'  => ['staticHosts' => ['logs.internal.example' => ['10.23.8.20']]],
        ]);
        self::assertSame($writer, $writer->writeLog($entry));
        self::assertCount(0, $received);
        $this->boot($container);
        self::assertSame($writer, $writer->writeLog($entry));
        self::assertSame(['POST https://logs.internal.example/entries ' . $entry], $received->getArrayCopy());
        self::assertSame($writer, $writer->writeLog($entry));
        self::assertCount(2, $received);
        // The manual says where the time limits come from.
        self::assertSame([[3, 1], [3, 1]], $limits->getArrayCopy());
        self::assertSame([], ClientLogWriter::$reasons);
    }

    /**
     * Without a client there is no request and no decision, so the manual names the command that shows the cause.
     *
     * @param array<string, mixed> $endpoints
     */
    #[DataProvider('profilesOfTheLogServer')]
    public function testTheLogWriterOfTheManualLeavesNoTraceOfAProfileThatIsNotInForce(string $mode, array $endpoints, int $sent, string $reason): void
    {
        require_once self::MANUAL . '/Api/_LogServerWriter.php';
        $container = $this->container($mode, ['network' => $this->network()]);
        $this->configurePolicy(['mode' => $mode, 'endpoints' => $endpoints, 'resolver' => ['staticHosts' => ['logs.internal.example' => ['10.23.8.20']]]]);
        $this->boot($container);
        $writer = new LogServerWriter();
        self::assertSame($writer, $writer->writeLog(new LogRecord('Vendor.SitePackage', LogLevel::WARNING, 'An entry')));
        self::assertSame([$sent, []], [$this->sent, ClientLogWriter::$reasons]);
        // The command checks a GET request, and the profile permits only POST.
        $check = $container->get(DiagnosticsService::class)->policyCheck('https://logs.internal.example/entries', 'log-server');
        self::assertSame([$reason, 2], [$check->payload['reasonCode'], $check->exitCode]);
    }

    public static function profilesOfTheLogServer(): iterable
    {
        $profile = ['origin' => 'https://logs.internal.example', 'allowedCidrs' => ['10.23.8.20/32'], 'methods' => ['POST'], 'purpose' => 'Central log', 'owner' => 'Operations'];
        yield 'in force' => ['enforce', ['log-server' => $profile], 1, 'endpoint_mismatch'];
        yield 'expired' => ['enforce', ['log-server' => $profile + ['expiresAt' => '2026-01-01T00:00:00Z']], 0, 'grant_invalid'];
        yield 'missing' => ['enforce', [], 0, 'grant_invalid'];
        yield 'missing in observe mode' => ['observe', [], 0, 'grant_invalid'];
    }

    /** The German manual prints the class with a translated comment. */
    public function testTheGermanManualShowsTheSameLogWriter(): void
    {
        $page = (string) file_get_contents(self::MANUAL . '/Localization.de_DE/Api/NestedRequests.rst');
        self::assertSame(1, preg_match('/^    :caption: Classes\/Log\/LogServerWriter\.php .*\n\n((?:(?: {4}.*)?\n)+)/m', $page, $block));
        $code = array_map(
            static fn (string $source): array => array_column(array_filter(PhpToken::tokenize($source), static fn (PhpToken $token): bool => !$token->isIgnorable()), 'text'),
            [(string) file_get_contents(self::MANUAL . '/Api/_LogServerWriter.php'), (string) preg_replace('/^ {4}/m', '', $block[1])],
        );
        self::assertSame($code[0], $code[1]);
    }

    /** @param Closure(ContainerBuilder): mixed $project the services of a project */
    #[DataProvider('definitions')]
    public function testTheGuardCreatesOnlyTheClientsOfTheCore(string $service, Closure $project, bool $created): void
    {
        $client  = $this->services('enforce', project: $project)->findDefinition($service);
        $client  = $client->getProperties()['inner'] ?? $client;
        $factory = $client->getFactory();
        $factory = is_array($factory) ? $factory[0] : null;
        self::assertSame($created, $factory instanceof Reference && (string) $factory === 'nr_http_guard.guarded_clients');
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
        if (self::$added instanceof Closure) {
            $client->getConfig('handler')->before('nr/http-guard-terminal', self::$added, 'project');
        }
    }

    /**
     * @param array<string, callable>                 $handlers the handlers of other extensions
     * @param (Closure(ContainerBuilder): mixed)|null $project  the services of a project
     */
    private function container(string $mode, array $handlers = [], ?Closure $project = null, string $file = 'Services.php'): ContainerInterface
    {
        $class = 'ContainerWithClient' . ++self::$containers;
        // TYPO3 changes and runs the exported code in the same way.
        $code = preg_replace('/new ([^\(\s]+)\(/', '\\' . GeneralUtility::class . '::makeInstanceForDi(\\1::class, ', (new PhpDumper($this->services($mode, $handlers, $project, $file)))->dump(['class' => $class]));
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
    private function services(string $mode, array $handlers = [], ?Closure $project = null, string $file = 'Services.php'): ContainerBuilder
    {
        $this->fixture = new AdapterRuntimeFixture(['mode' => $mode], ['handler' => $handlers], register: false);
        // The writer of every logger, so that no service of the guard may create its logger too early.
        $GLOBALS['TYPO3_CONF_VARS']['LOG']['writerConfiguration'] = [LogLevel::WARNING => [ClientLogWriter::class => []]];
        // What the Core provides, as far as HTTP Guard needs it. LoggerInterface is missing on purpose:
        // TYPO3 creates such a logger, and its writers, together with the service that asks for it.
        $services = new ContainerBuilder();
        $services->setAlias(ContainerInterface::class, 'service_container');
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
        (new PhpFileLoader($services, $files))->load($file);
        (new YamlFileLoader($services, $files))->load('Services.yaml');
        $services->getDefinition(RegisterGuardListener::class)->setPublic(true);
        $services->getDefinition(PolicyRegistry::class)->setPublic(true);
        $services->getDefinition('nr_http_guard.decision_log')->setPublic(true);
        $services->getDefinition(DiagnosticsService::class)->setPublic(true);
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
