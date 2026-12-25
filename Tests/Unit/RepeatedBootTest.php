<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Configuration\GlobalHttpDefaults;
use Netresearch\NrHttpGuard\EventListener\RegisterGuardListener;
use Netresearch\NrHttpGuard\Http\MiddlewareRegistry;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Core\Event\BootCompletedEvent;
use TYPO3\CMS\Core\Http\RequestFactory;
use WeakReference;

/**
 * TYPO3 completes booting more than once in one process: "typo3 setup" does so twice with the same
 * container, the scheduler task "language:update" with a second one. Each time ext_localconf.php of
 * every extension runs again.
 */
final class RepeatedBootTest extends TestCase
{
    private ?AdapterRuntimeFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->restore();
    }

    public function testASecondBootKeepsTheRegisteredGuard(): void
    {
        $fixture = $this->boot();
        $this->bootCompleted($fixture);
        $registered = $GLOBALS['TYPO3_CONF_VARS'];
        $pair       = $fixture->middleware->binding();

        $this->bootCompleted($fixture);
        $this->bootCompleted($fixture);

        self::assertSame($registered, $GLOBALS['TYPO3_CONF_VARS']);
        self::assertSame($pair, $fixture->middleware->binding());
        self::assertSame('address_forbidden', $this->refusal($fixture));
    }

    public function testHandlersThatExtensionsRegisterAgainStayBetweenTheGuardLayers(): void
    {
        $fixture                                         = $this->boot();
        $named                                           = static fn (callable $next): callable => $next;
        $appended                                        = static fn (callable $next): callable => $next;
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']   = ['named' => $named];
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'][] = $appended;
        $this->bootCompleted($fixture);
        $pair = $fixture->middleware->binding();

        // ext_localconf.php runs again: the named handler replaces itself, the other one is appended.
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['named'] = $named;
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'][]        = $appended;
        $this->bootCompleted($fixture);

        self::assertSame(
            [MiddlewareRegistry::BOUNDARY => $pair->boundary, 'named' => $named, 0 => $appended, 1 => $appended, MiddlewareRegistry::TERMINAL => $pair->terminal],
            $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'],
        );
        self::assertSame($pair, $fixture->middleware->binding());
        self::assertSame('address_forbidden', $this->refusal($fixture));
    }

    public function testASecondBootAppliesTheRedirectDefaultAgain(): void
    {
        $fixture = $this->boot(['redirects' => ['max' => 2]]);
        $this->bootCompleted($fixture);
        self::assertSame(['max' => 2, 'strict' => false], $GLOBALS['TYPO3_CONF_VARS']['HTTP']['allow_redirects']);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['allow_redirects'] = true;
        $this->bootCompleted($fixture);
        self::assertSame(['max' => 2, 'strict' => false], $GLOBALS['TYPO3_CONF_VARS']['HTTP']['allow_redirects']);
    }

    #[DataProvider('changesBetweenBoots')]
    public function testASecondBootRefusesAnythingButItsOwnRegistrationAndPolicy(string $change): void
    {
        $fixture = $this->boot();
        $this->bootCompleted($fixture);
        $other    = $fixture->factory->middlewarePair();
        $callable = static fn (callable $next): callable => $next;
        $handlers = &$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'];
        $settings = &$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'];
        match ($change) {
            'no boundary'           => $handlers                                                            = array_diff_key($handlers, [MiddlewareRegistry::BOUNDARY => true]),
            'no terminal'           => $handlers                                                            = array_diff_key($handlers, [MiddlewareRegistry::TERMINAL => true]),
            'no handlers'           => $handlers                                                            = [],
            'not an array'          => $handlers                                                            = false,
            'other boundary'        => $handlers[MiddlewareRegistry::BOUNDARY]                              = $other->boundary,
            'other terminal'        => $handlers[MiddlewareRegistry::TERMINAL]                              = $other->terminal,
            'callable as terminal'  => $handlers[MiddlewareRegistry::TERMINAL]                              = $callable,
            'additional boundary'   => $handlers['more']                                                    = $other->boundary,
            'own terminal repeated' => $handlers['more']                                                    = $handlers[MiddlewareRegistry::TERMINAL],
            'handler not callable'  => $handlers['more']                                                    = 'no-such-function',
            'other mode'            => $settings['mode']                                                    = 'disabled',
            'other valid policy'    => $settings['resolver']['staticHosts']['more.example']                 = ['8.8.4.4'],
            'invalid policy'        => $settings['unknownKey']                                              = true,
            'policy not an array'   => $settings                                                            = 'disabled',
            'other request factory' => $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][RequestFactory::class] = ['className' => RequestFactory::class],
        };
        unset($handlers, $settings);
        // A refusal comes before any change: this value would be replaced by the redirect default.
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['allow_redirects'] = true;
        $before                                                = $GLOBALS['TYPO3_CONF_VARS'];
        try {
            $this->bootCompleted($fixture);
            self::fail('A changed registration or policy was accepted');
        } catch (PolicyException $failure) {
            self::assertSame('configuration_invalid', $failure->reasonCode());
            self::assertStringContainsString(
                match ($change) {
                    'other mode', 'other valid policy' => 'The policy of HTTP Guard changed while TYPO3 booted again in the same process.',
                    'invalid policy'                   => 'The policy of HTTP Guard is invalid: unknownKey is not an option',
                    'policy not an array'              => 'The policy of HTTP Guard is invalid: policy must be an array.',
                    'other request factory'            => "\$GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects']",
                    default                            => "\$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']",
                },
                $failure->explanation,
            );
        }
        self::assertSame($before, $GLOBALS['TYPO3_CONF_VARS']);
    }

    /** @return iterable<string,array{string}> */
    public static function changesBetweenBoots(): iterable
    {
        foreach (['no boundary', 'no terminal', 'no handlers', 'not an array', 'other boundary', 'other terminal', 'callable as terminal', 'additional boundary', 'own terminal repeated', 'handler not callable', 'other mode', 'other valid policy', 'invalid policy', 'policy not an array', 'other request factory'] as $change) {
            yield $change => [$change];
        }
    }

    public function testASecondContainerOfTheProcessUsesTheRegisteredGuard(): void
    {
        $fixture = $this->boot();
        $this->bootCompleted($fixture);
        $registered = $GLOBALS['TYPO3_CONF_VARS'];
        $pair       = $fixture->middleware->binding();
        $second     = $this->registryOfAnotherContainer($fixture);
        $third      = $this->registryOfAnotherContainer($fixture);
        // The second container boots, ends and leaves the process to the first one. Then a third one boots.
        foreach ([$second, $third, $second] as $registry) {
            $this->listener($fixture, $registry)(new BootCompletedEvent(false));
            self::assertSame($registered, $GLOBALS['TYPO3_CONF_VARS']);
            self::assertSame($pair, $registry->binding());
            self::assertSame($pair, $fixture->middleware->binding());
            self::assertSame('address_forbidden', $this->refusal($fixture));
        }
    }

    public function testASecondContainerPlacesTheHandlersThatExtensionsRegisterAgain(): void
    {
        $fixture = $this->boot();
        $this->bootCompleted($fixture);
        $pair                                            = $fixture->middleware->binding();
        $appended                                        = static fn (callable $next): callable => $next;
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'][] = $appended;
        $this->listener($fixture, $this->registryOfAnotherContainer($fixture))(new BootCompletedEvent(false));
        self::assertSame(
            [MiddlewareRegistry::BOUNDARY => $pair->boundary, 0 => $appended, MiddlewareRegistry::TERMINAL => $pair->terminal],
            $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'],
        );
        self::assertSame($pair, $fixture->middleware->binding());
    }

    #[DataProvider('foreignRegistrations')]
    public function testASecondContainerRefusesARegistrationThatIsNotOfThisProcessAndPolicy(string $kind): void
    {
        $fixture = $this->boot();
        $this->bootCompleted($fixture);
        $handlers = &$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'];
        $settings = &$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'];
        $foreign  = $fixture->factory->middlewarePair();
        match ($kind) {
            'handlers that nobody registered' => $handlers                               = [MiddlewareRegistry::BOUNDARY => $foreign->boundary, MiddlewareRegistry::TERMINAL => $foreign->terminal],
            'foreign terminal'                => $handlers[MiddlewareRegistry::TERMINAL] = $foreign->terminal,
            'only the terminal'               => $handlers                               = [MiddlewareRegistry::TERMINAL => $handlers[MiddlewareRegistry::TERMINAL]],
            'callable as boundary'            => $handlers[MiddlewareRegistry::BOUNDARY] = static fn (callable $next): callable => $next,
            'other policy'                    => $settings['mode']                       = 'disabled',
        };
        unset($handlers, $settings);
        $before = $GLOBALS['TYPO3_CONF_VARS'];
        $second = new MiddlewareRegistry($fixture->factory, (new ConfigurationLoader())->load(), new GlobalHttpDefaults(), $fixture->registration);
        try {
            $this->listener($fixture, $second)(new BootCompletedEvent(false));
            self::fail('A foreign registration was accepted');
        } catch (PolicyException $failure) {
            self::assertSame('configuration_invalid', $failure->reasonCode());
        }
        self::assertSame($before, $GLOBALS['TYPO3_CONF_VARS']);
        $this->expectExceptionMessage('configuration_invalid');
        $second->binding();
    }

    /** @return iterable<string,array{string}> */
    public static function foreignRegistrations(): iterable
    {
        foreach (['handlers that nobody registered', 'foreign terminal', 'only the terminal', 'callable as boundary', 'other policy'] as $kind) {
            yield $kind => [$kind];
        }
    }

    /** A process that builds many containers, such as a run of functional tests, must not keep them all. */
    public function testARegistrationEndsWithItsHandlers(): void
    {
        $fixture = $this->boot();
        $this->bootCompleted($fixture);
        $this->listener($fixture, $this->registryOfAnotherContainer($fixture))(new BootCompletedEvent(false));
        $boundary = WeakReference::create($fixture->middleware->binding()->boundary);
        $registry = WeakReference::create($fixture->middleware);
        self::assertNotNull($boundary->get());
        $fixture->restore();
        $this->fixture = $fixture = null;
        gc_collect_cycles();
        self::assertNull($boundary->get());
        self::assertNull($registry->get());
    }

    /** @param array<string,mixed> $extension */
    private function boot(array $extension = []): AdapterRuntimeFixture
    {
        return $this->fixture = new AdapterRuntimeFixture($extension, register: false);
    }

    private function registryOfAnotherContainer(AdapterRuntimeFixture $fixture): MiddlewareRegistry
    {
        return new MiddlewareRegistry($fixture->factory, $fixture->config, new GlobalHttpDefaults(), $fixture->registration);
    }

    private function bootCompleted(AdapterRuntimeFixture $fixture): void
    {
        $this->listener($fixture, $fixture->middleware)(new BootCompletedEvent(false));
    }

    private function listener(AdapterRuntimeFixture $fixture, MiddlewareRegistry $registry): RegisterGuardListener
    {
        return new RegisterGuardListener(static fn (): MiddlewareRegistry => $registry, $fixture->boot);
    }

    private function refusal(AdapterRuntimeFixture $fixture): ?string
    {
        try {
            $fixture->guarded->request('https://erp.test/');
        } catch (PolicyException $refused) {
            return $refused->reasonCode();
        }

        return null;
    }
}
