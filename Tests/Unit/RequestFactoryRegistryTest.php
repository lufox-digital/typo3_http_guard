<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use Closure;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Configuration\GlobalHttpDefaults;
use Netresearch\NrHttpGuard\Http\MiddlewareRegistry;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * The handlers of the guard live in a global array that any extension can replace. The request
 * factory must not send without them. A handler that answers by itself stands for the network.
 */
final class RequestFactoryRegistryTest extends TestCase
{
    private const FORBIDDEN = 'http://127.0.0.1:7001/';

    private ?AdapterRuntimeFixture $fixture = null;

    private int $sent = 0;

    /** @var list<array{string, string|null, string}> the decision, its reason and the server */
    private array $events = [];

    protected function tearDown(): void
    {
        $this->fixture?->restore();
    }

    #[DataProvider('brokenRegistries')]
    public function testARequestIsRefusedWhenTheHandlersOfTheGuardAreNotInPlace(string $change): void
    {
        $fixture                                       = $this->fixture = new AdapterRuntimeFixture(reporter: $this->reporter());
        $handlers                                      = $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'];
        [$boundary, $terminal]                         = [MiddlewareRegistry::BOUNDARY, MiddlewareRegistry::TERMINAL];
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = match ($change) {
            'array replaced'             => ['mine' => $this->network()],
            'no handlers'                => [],
            'not an array'               => null,
            'only the boundary'          => [$boundary => $handlers[$boundary], 'mine' => $this->network()],
            'only the terminal'          => ['mine' => $this->network(), $terminal => $handlers[$terminal]],
            'before the boundary'        => ['mine' => $this->network()] + $handlers,
            'after the terminal'         => $handlers + ['mine' => $this->network()],
            'keys without guard'         => [$boundary => $this->network(), $terminal => $this->network()],
            'boundary key without guard' => [$boundary => $this->network()] + $handlers,
            'terminal key without guard' => [$boundary => $handlers[$boundary], $terminal => $this->network()],
            'layers exchanged'           => [$boundary => $handlers[$terminal], 'mine' => $this->network(), $terminal => $handlers[$boundary]],
            'terminal twice'             => [$boundary => $handlers[$boundary], 'more' => $handlers[$terminal], 'mine' => $this->network(), $terminal => $handlers[$terminal]],
            'not callable'               => [$boundary => $handlers[$boundary], 'more' => 'no-such-function', $terminal => $handlers[$terminal]],
        };
        self::assertSame('configuration_invalid', $this->refusal($fixture));
        self::assertSame(0, $this->sent);
        self::assertSame([['deny', 'configuration_invalid', 'http://127.0.0.1:7001']], $this->events);
        // The factory notices it by itself, without the help of a remaining handler.
        $this->expectException(PolicyException::class);
        MiddlewareRegistry::guardLayers();
    }

    public static function brokenRegistries(): iterable
    {
        foreach (['array replaced', 'no handlers', 'not an array', 'only the boundary', 'only the terminal', 'before the boundary', 'after the terminal', 'keys without guard', 'boundary key without guard', 'terminal key without guard', 'layers exchanged', 'terminal twice', 'not callable'] as $change) {
            yield $change => [$change];
        }
    }

    public function testARequestBeforeTheRegistrationIsRefused(): void
    {
        $fixture = $this->fixture = new AdapterRuntimeFixture(http: ['handler' => ['mine' => $this->network()]], register: false);
        self::assertSame('configuration_invalid', $this->refusal($fixture));
        self::assertSame(0, $this->sent);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = [];
        $fixture->middleware->register();
        self::assertSame('address_forbidden', $this->refusal($fixture));
    }

    /**
     * Enforce mode refuses a request that no handler of the guard judges, so observe mode has to report it.
     *
     * @param list<array{string,string,string}> $events
     */
    #[DataProvider('unprotectedModes')]
    public function testAModeWithoutProtectionSendsARequestThatNothingJudges(string $mode, array $events): void
    {
        $fixture = $this->fixture = new AdapterRuntimeFixture(['mode' => $mode], reporter: $this->reporter());
        $stack   = new HandlerStack($this->network()(static fn (): null => null));
        foreach (['another list' => ['mine' => $this->network()], 'a stack instead of a list' => $stack] as $change => $handlers) {
            $this->events = [];
            $this->sent   = 0;

            $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = $handlers;
            self::assertSame(204, $fixture->guarded->request(self::FORBIDDEN)->getStatusCode(), $change);
            self::assertSame(1, $this->sent, $change);
            self::assertSame($events, $this->events, $change);
        }
    }

    /** @return iterable<string,array{string,list<array{string,string,string}>}> */
    public static function unprotectedModes(): iterable
    {
        yield 'observe' => ['observe', [['would_deny', 'configuration_invalid', 'http://127.0.0.1:7001']]];
        yield 'disabled' => ['disabled', []];
    }

    /**
     * The entry of the guard in SYS.Objects and its handlers can disappear together.
     *
     * @param list<array{string,string}> $events
     */
    #[DataProvider('unprotectedModes')]
    public function testAModeWithoutProtectionReportsTheMissingEntryWhenNoHandlerIsLeft(string $mode, array $events): void
    {
        $fixture = $this->fixture = new AdapterRuntimeFixture(['mode' => $mode], reporter: $this->reporter());
        unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][RequestFactory::class]);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = ['mine' => $this->network()];
        self::assertSame(204, $fixture->guarded->request(self::FORBIDDEN)->getStatusCode());
        self::assertSame(1, $this->sent);
        self::assertSame($events, $this->events);
    }

    /** The handlers refuse the request themselves, and their entry in the log is enough. */
    public function testTheHandlersOfTheGuardReportTheMissingEntryThemselves(): void
    {
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            $fixture      = $this->fixture = new AdapterRuntimeFixture(['mode' => $mode], ['handler' => ['mine' => $this->network()]], reporter: $this->reporter());
            $this->events = [];
            unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][RequestFactory::class]);
            self::assertSame('configuration_invalid', $this->refusal($fixture), $mode);
            self::assertSame(0, $this->sent, $mode);
            self::assertSame([['deny', 'configuration_invalid', 'http://127.0.0.1:7001']], $this->events, $mode);
            $fixture->restore();
        }
    }

    /** The guard checks the places of its two handlers, not the time at which another one was added. */
    public function testAHandlerThatAnExtensionPlacesBetweenThoseOfTheGuardAfterBootingRuns(): void
    {
        $fixture                                       = $this->fixture = new AdapterRuntimeFixture(reporter: $this->reporter());
        $handlers                                      = $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'];
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = array_slice($handlers, 0, 1) + ['mine' => $this->network()] + $handlers;
        self::assertSame([MiddlewareRegistry::BOUNDARY, 'mine', MiddlewareRegistry::TERMINAL], array_keys($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']));
        self::assertSame(204, $fixture->guarded->request('https://api.example/')->getStatusCode());
        self::assertSame(1, $this->sent);
    }

    /** A handler of the guard that is still in the list refuses the request in every mode, and its entry in the log is enough. */
    public function testAHandlerOfTheGuardThatIsLeftReportsTheRequestItself(): void
    {
        $passing = static fn (callable $next): callable => $next;
        foreach (['observe', 'disabled'] as $mode) {
            foreach (['only the boundary', 'only the terminal', 'before the boundary', 'after the terminal'] as $change) {
                $fixture      = $this->fixture = new AdapterRuntimeFixture(['mode' => $mode], reporter: $this->reporter());
                $this->events = [];
                $handlers     = $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'];

                $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = match ($change) {
                    'only the boundary'   => array_slice($handlers, 0, 1),
                    'only the terminal'   => array_slice($handlers, 1, 1),
                    'before the boundary' => ['mine' => $passing] + $handlers,
                    'after the terminal'  => $handlers + ['mine' => $passing],
                };
                self::assertSame('configuration_invalid', $this->refusal($fixture), $mode . ', ' . $change);
                self::assertSame([['deny', 'configuration_invalid', 'http://127.0.0.1:7001']], $this->events, $mode . ', ' . $change);
                $fixture->restore();
            }
        }
    }

    /** The services of the guard would keep the log writers of this moment, before every extension could set its own. */
    public function testAReportWhileTypo3IsBootingDoesNotUseTheServicesOfTheGuard(): void
    {
        $fixture = $this->fixture = new AdapterRuntimeFixture(['mode' => 'observe'], ['handler' => ['mine' => $this->network()]], register: false, reporter: $this->reporter());
        self::assertSame(204, $fixture->guarded->request(self::FORBIDDEN)->getStatusCode());
        self::assertSame(1, $this->sent);
        self::assertSame([], $this->events);
    }

    public function testARequestThroughAnIntactRegistryReachesTheHandlersOfExtensions(): void
    {
        $fixture = $this->fixture = new AdapterRuntimeFixture(http: ['handler' => ['mine' => $this->network()]]);
        self::assertSame(204, $fixture->guarded->request('https://api.example/')->getStatusCode());
        self::assertSame(1, $this->sent);
    }

    public function testTheHandlersOfTheContainerThatBootedStillGuardARequestFromAnotherOne(): void
    {
        // Core activates an extension with a second container. Its factory finds the handlers of
        // the first one, which stay responsible.
        $fixture = $this->fixture = new AdapterRuntimeFixture(register: false);
        $booted  = new MiddlewareRegistry($fixture->factory, $fixture->loader, new GlobalHttpDefaults(), $fixture->registration);
        $booted->register();
        self::assertSame('address_forbidden', $this->refusal($fixture));
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = ['mine' => $this->network()];
        self::assertSame('configuration_invalid', $this->refusal($fixture));
        self::assertSame(0, $this->sent);
    }

    private function reporter(): DecisionReporterInterface
    {
        return new class (function (DecisionEvent $event): void {
            $this->events[] = [$event->decision, $event->reasonCode, $event->scheme . '://' . $event->host . ':' . $event->port];
        }) implements DecisionReporterInterface {
            /** @param Closure(DecisionEvent): void $record */
            public function __construct(private readonly Closure $record) {}

            public function report(DecisionEvent $event): void
            {
                ($this->record)($event);
            }
        };
    }

    private function network(): callable
    {
        return fn (callable $next): callable => function (): PromiseInterface {
            ++$this->sent;

            return Create::promiseFor(new Response(204));
        };
    }

    private function refusal(AdapterRuntimeFixture $fixture): ?string
    {
        try {
            $fixture->guarded->request(self::FORBIDDEN);
        } catch (PolicyException $error) {
            return $error->reasonCode();
        }

        return null;
    }
}
