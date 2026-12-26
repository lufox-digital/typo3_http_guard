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
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use LogicException;
use Netresearch\HttpGuard\{AddressClassifier, DecisionEvent, DecisionReporterInterface, PolicyEngine, PolicyException, PolicyRegistry, TargetNormalizer, TransferCredentials};
use Netresearch\HttpGuard\Client\{GuardedClientFactory, GuardedConnectionFactory};
use Netresearch\NrHttpGuard\Backend\Controller\ControlCenterController;
use Netresearch\NrHttpGuard\Client\{ConnectionClientFactory, EndpointClientFactory, PublicFetchClient};
use Netresearch\NrHttpGuard\Command\StatisticsPruneCommand;
use Netresearch\NrHttpGuard\Configuration\{ConfigurationLoader, GlobalHttpDefaults};
use Netresearch\NrHttpGuard\Diagnostics\{DiagnosticsService, LegacyConfigurationInventory};
use Netresearch\NrHttpGuard\EventListener\RegisterGuardListener;
use Netresearch\NrHttpGuard\Http\{ActivePolicy, ContainerClientFactory, CoreStackProvider, MiddlewareRegistry, RawRequestFactoryRegistration, RegistrationMessage, RequestFactoryCompatibility};
use Netresearch\NrHttpGuard\Service\LibraryServiceFactory;
use Netresearch\NrHttpGuard\Statistics\{DecisionRecorder, FlushStatisticsListener, RecordingDecisionReporter, StatisticsRepository};
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Core\Event\BootCompletedEvent;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** The ways in which the TYPO3 Core and extensions get the request factory and handle its failures. */
final class CoreCallsTest extends TestCase
{
    private ?AdapterRuntimeFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->restore();
        GeneralUtility::purgeInstances();
        GeneralUtility::flushInternalRuntimeCaches();
    }

    public function testARefusedUrlIsAnUnreachableOneForTheCore(): void
    {
        $this->start();
        self::assertFalse(GeneralUtility::getUrl('https://erp.test/'));
        self::assertFalse(GeneralUtility::getUrl('https://user:secret@api.example/'));
    }

    public function testAFactoryMadeWithTheArgumentOfTheCoreIsGuarded(): void
    {
        $fixture = $this->start();
        $factory = GeneralUtility::makeInstance(RequestFactory::class, new GuzzleClientFactory());
        self::assertInstanceOf(RequestFactoryCompatibility::replacementClass(), $factory);
        self::assertNotSame($fixture->guarded, $factory);
        self::assertSame('address_forbidden', $this->refusal($factory, 'https://erp.test/'));
        self::assertSame('invalid_target', $this->refusal($factory, 'https://api.example/a\b'));
        // The service of the container is as it was.
        self::assertSame($fixture->guarded, GeneralUtility::makeInstance(RequestFactory::class));
        self::assertSame('address_forbidden', $this->refusal($fixture->guarded, 'https://erp.test/'));
    }

    public function testAFactoryMadeWithTheArgumentOfTheCoreNeedsTheServiceOfTheGuard(): void
    {
        $this->start();
        $this->provide(new RequestFactory(new GuzzleClientFactory()));
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('configuration_invalid. The service ' . RequestFactory::class . ' is of the type ' . RequestFactory::class . '. It has to be of the type ' . RequestFactoryCompatibility::replacementClass() . ': ');
        GeneralUtility::makeInstance(RequestFactory::class, new GuzzleClientFactory());
    }

    /** A guard that is only partly there protects nothing. */
    #[DataProvider('partsOfTheGuard')]
    public function testAFactoryThatMissesOnePartOfTheGuardTakesAllOfThemFromTheService(int $missing): void
    {
        $fixture             = $this->start();
        $class               = RequestFactoryCompatibility::replacementClass();
        $clients             = new GuzzleClientFactory();
        $arguments           = [$clients, $fixture->loader, self::registration($fixture), $fixture->engine, $fixture->policy, new RequestFactory($clients)];
        $arguments[$missing] = null;
        self::assertSame('address_forbidden', $this->refusal(new $class(...$arguments), 'https://erp.test/'));
    }

    /** @return iterable<string,array{int}> */
    public static function partsOfTheGuard(): iterable
    {
        foreach (['configuration', 'registration', 'policy engine', 'policy registry', 'factory of the Core'] as $position => $part) {
            yield $part => [$position + 1];
        }
    }

    public function testOnlyTheFactoryOfTheCoreMaySendForTheGuard(): void
    {
        $fixture = $this->start();
        $this->expectExceptionObject(new PolicyException('configuration_invalid'));
        $fixture->requestFactory(new GuzzleClientFactory(), $fixture->guarded);
    }

    /** The class of the Core may use its client factory in a method that the guard does not replace. */
    public function testTheGuardedFactoryIsACompleteFactoryOfTheCore(): void
    {
        $this->start();
        $clients = new GuzzleClientFactory();
        $factory = GeneralUtility::makeInstance(RequestFactory::class, $clients);
        self::assertSame($clients, (new ReflectionProperty(RequestFactory::class, 'guzzleFactory'))->getValue($factory));
    }

    /** @param list<string> $events */
    #[DataProvider('modes')]
    public function testAClientFactoryOfAnotherClassIsUsedOnlyWhereNothingIsEnforced(string $mode, array $events, int $sent): void
    {
        $fixture  = $this->start(['mode' => $mode]);
        $handler  = new MockHandler([new Response(204)]);
        $reported = [];
        $this->provide($this->guarded($fixture, new GuzzleClientFactory(), $reported));
        $factory = GeneralUtility::makeInstance(RequestFactory::class, $this->clientFactory($handler));
        if ($sent === 0) {
            self::assertSame('configuration_invalid', $this->refusal($factory, 'https://api.example/'));
        } else {
            self::assertSame(204, $factory->request('https://api.example/')->getStatusCode());
        }
        self::assertCount(1 - $sent, $handler);
        self::assertSame($events, $reported);
    }

    /** @return iterable<string,array{string,list<string>,int}> */
    public static function modes(): iterable
    {
        yield 'enforce' => ['enforce', ['deny:configuration_invalid'], 0];
        yield 'observe' => ['observe', ['would_deny:configuration_invalid'], 1];
        yield 'disabled' => ['disabled', [], 1];
    }

    public function testTheRefusalNamesTheClientFactoryOfAnotherClass(): void
    {
        $this->start();
        $clients = $this->clientFactory(new MockHandler());
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('configuration_invalid. This request factory was created with a client factory of the type ' . $clients::class . '. ');
        GeneralUtility::makeInstance(RequestFactory::class, $clients)->request('https://api.example/');
    }

    /**
     * The handlers of the guard are in place here, but this client factory leaves them out.
     *
     * @param list<string> $events
     */
    #[DataProvider('modes')]
    public function testSuchAClientFactoryIsReportedAlsoWhenTheEntryOfTheGuardIsMissing(string $mode, array $events, int $sent): void
    {
        $fixture  = $this->start(['mode' => $mode]);
        $handler  = new MockHandler([new Response(204)]);
        $reported = [];
        $this->provide($this->guarded($fixture, new GuzzleClientFactory(), $reported));
        $factory = GeneralUtility::makeInstance(RequestFactory::class, $this->clientFactory($handler));
        unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][RequestFactory::class]);
        if ($sent === 0) {
            self::assertSame('configuration_invalid', $this->refusal($factory, 'https://api.example/'));
        } else {
            self::assertSame(204, $factory->request('https://api.example/')->getStatusCode());
        }
        self::assertCount(1 - $sent, $handler);
        self::assertSame($events, $reported);
    }

    /** TYPO3 loads extensions that do not depend on each other in the order of their keys, and it keeps the class that it found first for a name. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAFactoryFromBeforeTheStartOfTheGuardLeavesNoLaterOneUnguarded(): void
    {
        $this->start();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'] = [];
        self::assertSame(RequestFactory::class, GeneralUtility::makeInstance(RequestFactory::class, new GuzzleClientFactory())::class);
        define('TYPO3', true);
        require dirname(__DIR__, 2) . '/ext_localconf.php';
        $handler = new MockHandler([new Response(204)]);
        self::assertSame('configuration_invalid', $this->refusal(GeneralUtility::makeInstance(RequestFactory::class, $this->clientFactory($handler)), 'https://api.example/'));
        self::assertCount(1, $handler);
    }

    /** The manual names this limit: "new" always creates the class of the Core, which only the registered handlers guard. */
    public function testAFactoryFromNewIsGuardedOnlyByTheHandlers(): void
    {
        $this->start();
        $factory = new RequestFactory(new GuzzleClientFactory());
        self::assertSame('address_forbidden', $this->refusal($factory, 'https://erp.test/'));
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = ['network' => static fn (callable $next): callable => static fn (): PromiseInterface => Create::promiseFor(new Response(204))];
        self::assertSame(204, $factory->request('https://erp.test/')->getStatusCode());
        self::assertSame('configuration_invalid', $this->refusal(GeneralUtility::makeInstance(RequestFactory::class, new GuzzleClientFactory()), 'https://erp.test/'));
    }

    /**
     * Without Composer, TYPO3 keeps the service container of the former release after an update until somebody flushes the
     * caches. These are the arguments that the containers of these releases pass. If a service does not accept them, every
     * page that needs it answers with status 500.
     */
    #[DataProvider('formerReleases')]
    public function testTheContainerOfAFormerReleaseStillCreatesTheServices(string $release): void
    {
        $fixture  = $this->fixture = new AdapterRuntimeFixture(['endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]], register: false);
        $clients  = new GuzzleClientFactory();
        $raw      = self::registration($fixture);
        $registry = new MiddlewareRegistry($fixture->factory, $fixture->config, new GlobalHttpDefaults(), $raw);
        $class    = RequestFactoryCompatibility::replacementClass();
        $factory  = new $class($clients, $fixture->loader, $raw, $fixture->engine, $fixture->policy, new RequestFactory($clients));
        $this->provide($factory);
        (new RegisterGuardListener(static fn (): MiddlewareRegistry => $registry, $fixture->boot))(new BootCompletedEvent(false));
        $bound     = $fixture->library->contextFactory($fixture->engine, $fixture->config, $fixture->policy, new CoreStackProvider($clients, $registry));
        $closures  = [static fn (): PolicyEngine => $fixture->engine, static fn (): PolicyRegistry => $fixture->policy];
        $arguments = $release === '0.1.5' ? [$bound] : [static fn (): GuardedClientFactory => $bound, $fixture->boot];
        $calls     = [
            [static fn (): mixed => $factory->request('https://erp.test/'), 'address_forbidden'],
            [static fn (): mixed => $factory->request('https://erp.test/synthetic\\raw'), 'invalid_target'],
            [static fn (): mixed => GeneralUtility::makeInstance(RequestFactory::class, new GuzzleClientFactory())->request('https://erp.test/'), 'address_forbidden'],
            [static fn (): mixed => (new EndpointClientFactory(...$arguments))->forEndpoint('erp')->sendRequest(new Request('DELETE', 'https://erp.test/')), 'endpoint_mismatch'],
            [static fn (): mixed => (new PublicFetchClient(...$arguments))->fetch(new Uri('https://erp.test/')), 'address_forbidden'],
        ];
        if ($release === '0.2.0') {
            $container   = new ContainerClientFactory($fixture->boot, $fixture->library, $fixture->clock, ...$closures);
            $connections = new ConnectionClientFactory(new GuardedConnectionFactory($fixture->engine, $fixture->config, $fixture->policy));
            $calls[]     = [static fn (): mixed => $container->create($clients)->sendRequest(new Request('GET', 'https://erp.test/')), 'address_forbidden'];
            $calls[]     = [static fn (): mixed => $connections->fileTransfer('missing', new TransferCredentials('guard', 'synthetic')), 'grant_invalid'];
        }
        // Such a container has fixed the policy, too: a later change has no effect.
        $settings                                               = $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'];
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = ['mode' => 'disabled'];
        foreach ($calls as [$call, $reason]) {
            try {
                $call();
                self::fail('The policy refuses this request.');
            } catch (PolicyException $refused) {
                self::assertSame($reason, $refused->reasonCode());
            }
        }
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = $settings;
        $diagnostics                                            = [$fixture->loader, $fixture->boot, new LegacyConfigurationInventory(), static fn (): MiddlewareRegistry => $registry, ...$closures, $fixture->clock];
        $doctor                                                 = (new DiagnosticsService(...$diagnostics, ...($release === '0.1.5' ? [] : [$clients])))->doctor();
        self::assertSame([3, false, 'configuration_invalid'], [$doctor->exitCode, $doctor->payload['protected'], $doctor->payload['reasonCode']]);
        self::assertSame(RegistrationMessage::OUTDATED_CONTAINER, $doctor->payload['message']);
        self::assertSame(['enabled' => false, 'tableAvailable' => false], $doctor->payload['statistics']);
    }

    /** @return iterable<string,array{string}> */
    public static function formerReleases(): iterable
    {
        yield 'release 0.1.5' => ['0.1.5'];
        yield 'release 0.2.0' => ['0.2.0'];
    }

    /**
     * A process can build the new service container while it still holds the classes of the former release: OPcache keeps
     * them for a while, and the Extension Manager of TYPO3 13 does it for an extension that needs a newer HTTP Guard. An
     * argument or a factory method that these classes do not have makes TYPO3 fail there each time. The list names what the
     * classes of release 0.2.0 have.
     */
    public function testTheContainerNeedsNothingThatTheClassesOfRelease020Lack(): void
    {
        $former = [
            ConfigurationLoader::class . '::load'                  => [],
            LibraryServiceFactory::class . '::reporter'            => ['$config', '$clock'],
            LibraryServiceFactory::class . '::resolver'            => ['$config', '$clock'],
            LibraryServiceFactory::class . '::registry'            => ['$config', '$clock'],
            LibraryServiceFactory::class . '::engine'              => ['$resolver', '$registry', '$clock', '$reporter'],
            LibraryServiceFactory::class . '::globalFactory'       => ['$engine', '$config', '$registry'],
            LibraryServiceFactory::class . '::contextFactory'      => ['$engine', '$config', '$registry', '$provider'],
            MiddlewareRegistry::class . '::__construct'            => ['$globalFactory', '$config', '$defaults', '$rawFactory'],
            ContainerClientFactory::class . '::__construct'        => ['$boot', '$services', '$clock', '$policyEngine', '$policyRegistry'],
            RawRequestFactoryRegistration::class . '::__construct' => ['$factory', '$psrFactory'],
            RegisterGuardListener::class . '::__construct'         => ['$registry', '$boot'],
            DiagnosticsService::class . '::__construct'            => ['$loader', '$boot', '$legacy', '$registry', '$engine', '$policyRegistry', '$clock', '$clientFactory'],
            EndpointClientFactory::class . '::__construct'         => ['$factory', '$boot'],
            PublicFetchClient::class . '::__construct'             => ['$factory', '$boot'],
            ConnectionClientFactory::class . '::__construct'       => ['$factory'],
        ];
        // The process loads these classes from the new files: release 0.2.0 does not have them.
        $added = array_map(
            static fn (string $class): string => $class . '::__construct',
            [ActivePolicy::class, RecordingDecisionReporter::class, DecisionRecorder::class],
        );
        $found = [];
        foreach (Yaml::parseFile(dirname(__DIR__, 2) . '/Configuration/Services.yaml', Yaml::PARSE_CUSTOM_TAGS)['services'] as $id => $definition) {
            if (!isset($definition['factory']) && !isset($definition['arguments'])) {
                continue;
            }
            [$class, $method] = $definition['factory'] ?? [$definition['class'] ?? $id, '__construct'];
            $call             = ltrim($class, '@') . '::' . $method;
            $found[]          = $call;
            if (!in_array($call, $added, true)) {
                self::assertArrayHasKey($call, $former, $id);
                self::assertSame([], array_diff(array_keys($definition['arguments'] ?? []), $former[$call]), $id);
            }
        }
        self::assertEqualsCanonicalizing([...array_keys($former), ...$added], $found);
    }

    /**
     * Somebody copies an earlier version over this one, and the files that only this one has stay. TYPO3 then still registers
     * the command, the listener and the module among them, without the arguments in Services.yaml. If it cannot create one of
     * them, it builds no service container, and every page answers with status 500.
     */
    public function testAnEarlierVersionCanLiveWithTheFilesOfTheControlCenter(): void
    {
        $classes = [StatisticsPruneCommand::class, FlushStatisticsListener::class, ControlCenterController::class];
        for ($i = 0; isset($classes[$i]); ++$i) {
            foreach ((new ReflectionClass($classes[$i]))->getConstructor()?->getParameters() ?? [] as $parameter) {
                if ($parameter->isOptional() || $parameter->getAttributes(AutowireServiceClosure::class) !== []) {
                    continue;
                }
                $type = $parameter->getType();
                self::assertInstanceOf(ReflectionNamedType::class, $type);
                self::assertTrue(!$type->isBuiltin() && $type->getName() !== Closure::class, $classes[$i] . ' $' . $parameter->getName());
                // The Services.yaml of the earlier version has the arguments of the diagnosis.
                if (str_starts_with($type->getName(), 'Netresearch\NrHttpGuard\\') && $type->getName() !== DiagnosticsService::class && !in_array($type->getName(), $classes, true)) {
                    $classes[] = $type->getName();
                }
            }
        }
        self::assertContains(StatisticsRepository::class, $classes);
        self::assertContains(DecisionRecorder::class, $classes);
    }

    public function testTheClientFactoryClassOfTheContainerIsNoForeignOne(): void
    {
        $fixture  = $this->start();
        $handler  = new MockHandler([new Response(204)]);
        $clients  = $this->clientFactory($handler);
        $reported = [];
        $this->provide($this->guarded($fixture, $clients, $reported));
        self::assertSame(204, GeneralUtility::makeInstance(RequestFactory::class, $clients)->request('https://api.example/')->getStatusCode());
        self::assertCount(0, $handler);
        self::assertSame([], $reported);
    }

    #[DataProvider('fragments')]
    public function testAnAnchorIsNoPartOfTheTarget(string $url, string $sent): void
    {
        /** @var ArrayObject<int,UriInterface> $seen */
        $seen = new ArrayObject();
        // The handler of an extension that answers by itself stands for the network.
        $network = static fn (callable $next): callable => static function (RequestInterface $request) use ($seen): PromiseInterface {
            $seen->append($request->getUri());

            return Create::promiseFor(new Response(204));
        };
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            $this->fixture?->restore();
            $fixture = $this->start(['mode' => $mode], ['handler' => ['network' => $network]]);
            self::assertSame(204, $fixture->guarded->request($url)->getStatusCode(), $mode);
        }
        self::assertSame([$sent, $sent, $sent], array_map(static fn (UriInterface $uri): string => (string) $uri->withFragment(''), $seen->getArrayCopy()));
        self::assertSame('', $seen[0]->getFragment());
        self::assertSame($seen[2]->getFragment(), $seen[1]->getFragment(), 'Observe mode sends what the caller asked for');
    }

    /** @return iterable<string,array{string,string}> */
    public static function fragments(): iterable
    {
        yield 'anchor' => ['https://api.example/page?a=1#prices', 'https://api.example/page?a=1'];
        yield 'empty anchor' => ['https://api.example/page#', 'https://api.example/page'];
        yield 'directly after the host' => ['https://api.example#top', 'https://api.example'];
        yield 'what only an anchor may hold' => ["https://api.example/#:~:text=\u{fc}ber uns\\", 'https://api.example/'];
        yield 'another host behind the anchor' => ['https://api.example#@erp.test/', 'https://api.example'];
        yield 'second number sign' => ['https://api.example/a#b#c', 'https://api.example/a'];
    }

    #[DataProvider('refusedBeforeTheAnchor')]
    public function testAnAnchorHidesNothingThatStandsBeforeIt(string $url, string $reason): void
    {
        self::assertSame($reason, $this->refusal($this->start()->guarded, $url));
    }

    /** @return iterable<string,array{string,string}> */
    public static function refusedBeforeTheAnchor(): iterable
    {
        yield 'forbidden address' => ['https://erp.test/#prices', 'address_forbidden'];
        yield 'backslash' => ['https://api.example\#@erp.test/', 'invalid_target'];
        yield 'credentials' => ['https://user:secret@api.example/#prices', 'invalid_target'];
        yield 'space' => ['https://api.example/a b#prices', 'invalid_target'];
        yield 'no host' => ['https://#api.example/', 'invalid_target'];
        yield 'only an anchor' => ['#https://api.example/', 'invalid_target'];
        yield 'scheme' => ['ftp://api.example/#prices', 'scheme_forbidden'];
    }

    /**
     * @param array<string,mixed> $extension
     * @param array<string,mixed> $http
     */
    private function start(array $extension = [], array $http = []): AdapterRuntimeFixture
    {
        $this->fixture = new AdapterRuntimeFixture($extension, $http);
        $this->provide($this->fixture->guarded);

        return $this->fixture;
    }

    private function provide(RequestFactory $service): void
    {
        GeneralUtility::flushInternalRuntimeCaches();
        GeneralUtility::setContainer(new class ($service) implements ContainerInterface {
            public function __construct(private readonly RequestFactory $service) {}

            public function has(string $id): bool
            {
                return $id === RequestFactory::class;
            }

            public function get(string $id): RequestFactory
            {
                return $this->has($id) ? $this->service : throw new LogicException('Only the request factory is asked for');
            }
        });
    }

    /** @param list<string> $reported */
    private function guarded(AdapterRuntimeFixture $fixture, GuzzleClientFactory $clients, array &$reported): RequestFactory
    {
        $reporter = new class ($reported) implements DecisionReporterInterface {
            /** @param list<string> $reported */
            public function __construct(private array &$reported) {}

            public function report(DecisionEvent $event): void
            {
                $this->reported[] = $event->decision . ':' . $event->reasonCode;
            }
        };
        $resolver = $this->createStub(\Netresearch\HttpGuard\ResolverInterface::class);
        $engine   = new PolicyEngine(new TargetNormalizer(), new AddressClassifier(), $resolver, $fixture->policy, $fixture->clock, $reporter);

        return $fixture->requestFactory($clients, registration: self::registration($fixture, $fixture->activePolicy(static fn (): PolicyEngine => $engine)));
    }

    /** Without a policy, it is the one that the container of a former release creates. */
    private static function registration(AdapterRuntimeFixture $fixture, ?ActivePolicy $policy = null): RawRequestFactoryRegistration
    {
        $service = static fn (): RequestFactory => $fixture->guarded;

        return new RawRequestFactoryRegistration($service, $service, $policy);
    }

    private function clientFactory(MockHandler $handler): GuzzleClientFactory
    {
        $factory = $this->createStub(GuzzleClientFactory::class);
        $factory->method('getClient')->willReturn(new Client(['handler' => HandlerStack::create($handler)]));

        return $factory;
    }

    private function refusal(RequestFactory $factory, string $url): ?string
    {
        try {
            $factory->request($url);
        } catch (PolicyException $refused) {
            return $refused->reasonCode();
        }

        return null;
    }
}
