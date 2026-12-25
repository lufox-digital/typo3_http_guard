<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use LogicException;
use Netresearch\HttpGuard\{AddressClassifier, DecisionEvent, DecisionReporterInterface, PolicyEngine, PolicyException, PolicyRegistry, Resolution, ResolverInterface, SystemClock, TargetNormalizer};
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticBootState;
use Netresearch\NrHttpGuard\Http\{ActivePolicy, RawRequestFactoryRegistration, RequestFactoryCompatibility};
use Netresearch\NrHttpGuard\Service\LibraryServiceFactory;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Log\LogManager;

final class RawRequestFactoryModeTest extends TestCase
{
    public function testRawFailureIsEnforcedDiagnosedOrTransparentAccordingToMode(): void
    {
        $original = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        try {
            foreach (['enforce', 'observe', 'disabled'] as $mode) {
                $history = [];
                $mock    = new MockHandler([new Response(200)]);
                $stack   = HandlerStack::create($mock);
                $stack->push(Middleware::history($history));
                $replacement                = RequestFactoryCompatibility::replacementClass();
                $GLOBALS['TYPO3_CONF_VARS'] = [
                    'SYS'     => ['Objects' => [RequestFactory::class => ['className' => $replacement]]],
                    'HTTP'    => ['verify' => true, 'allowed_hosts' => [], 'handler' => $stack],
                    'EXTCONF' => ['nr_http_guard' => ['mode' => $mode]],
                ];
                $loader   = new ConfigurationLoader();
                $config   = $loader->load();
                $clock    = new SystemClock();
                $registry = new PolicyRegistry($config, $clock);
                $reporter = new class implements DecisionReporterInterface {
                    public array $events = [];

                    public function report(DecisionEvent $event): void
                    {
                        $this->events[] = $event;
                    }
                };
                $resolver = new class implements ResolverInterface {
                    public function resolve(string $canonicalHost): Resolution
                    {
                        throw new LogicException('Raw syntax must be diagnosed without DNS');
                    }
                };
                $engine = new PolicyEngine(
                    new TargetNormalizer(),
                    new AddressClassifier(),
                    $resolver,
                    $registry,
                    $clock,
                    $reporter,
                );
                $guarded = null;
                $lookup  = static function () use (&$guarded) {
                    return $guarded;
                };
                $registration     = new RawRequestFactoryRegistration($lookup, $lookup);
                $guzzle           = new GuzzleClientFactory();
                $core             = new RequestFactory($guzzle);
                $boot             = new DiagnosticBootState();
                $policy           = new ActivePolicy($boot, $loader, new LibraryServiceFactory(new LogManager()), $clock, static fn (): PolicyEngine => $engine, static fn (): PolicyRegistry => $registry);
                $guarded          = new $replacement($guzzle, $policy, $registration, $core);
                $boot->registered = true;
                $raw              = 'http://guard.test:8080/synthetic-raw\secret';
                if ($mode === 'enforce') {
                    try {
                        $guarded->request($raw);
                        self::fail('Forbidden raw target accepted');
                    } catch (PolicyException $error) {
                        self::assertSame('invalid_target', $error->reasonCode());
                    }
                    self::assertCount(0, $history);
                } else {
                    self::assertSame(
                        200,
                        $guarded->request($raw, options: ['legacy_opaque_option' => true])->getStatusCode(),
                    );
                    self::assertCount(1, $history);
                    self::assertSame(
                        'http://guard.test:8080/synthetic-raw%5Csecret',
                        (string) $history[0]['request']->getUri(),
                    );
                    self::assertTrue($history[0]['options']['legacy_opaque_option']);
                }
                if ($mode === 'disabled') {
                    self::assertCount(0, $reporter->events);
                } else {
                    self::assertCount(1, $reporter->events);
                    self::assertSame($mode === 'observe' ? 'would_deny' : 'deny', $reporter->events[0]->decision);
                    self::assertSame('invalid_target', $reporter->events[0]->reasonCode);
                    self::assertNull($reporter->events[0]->host);
                    self::assertStringNotContainsString(
                        'synthetic-raw',
                        json_encode($reporter->events[0], JSON_THROW_ON_ERROR),
                    );
                }
            }
        } finally {
            if ($original === null) {
                unset($GLOBALS['TYPO3_CONF_VARS']);
            } else {
                $GLOBALS['TYPO3_CONF_VARS'] = $original;
            }
        }
    }

    /** TYPO3 loads ext_localconf.php of an extension that depends on nothing in the order of the extension keys. */
    public function testARequestBeforeTheRegistrationIsRefusedInEnforceModeOnly(): void
    {
        foreach (['enforce' => false, 'observe' => true, 'disabled' => true] as $mode => $sent) {
            $history = [];
            $stack   = HandlerStack::create(new MockHandler([new Response(204)]));
            $stack->push(Middleware::history($history));
            $fixture = new AdapterRuntimeFixture(['mode' => $mode], ['handler' => $stack], register: false);
            try {
                unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][RequestFactory::class]);
                try {
                    $status = $fixture->guarded->request('http://guard.test:8080/early')->getStatusCode();
                } catch (PolicyException $failure) {
                    $status = $failure->reasonCode();
                }
                self::assertSame($sent ? 204 : 'configuration_invalid', $status);
                self::assertCount((int) $sent, $history);
            } finally {
                $fixture->restore();
            }
        }
    }

    /** Once TYPO3 has booted, an entry that disappears is a change like any other. The log holds the refusal once. */
    public function testAfterTheRegistrationAMissingEntryIsRefusedInEveryMode(): void
    {
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            $reporter = new class implements DecisionReporterInterface {
                /** @var list<list<string|int|null>> */
                public array $events = [];

                public function report(DecisionEvent $event): void
                {
                    $this->events[] = [$event->mode, $event->decision, $event->reasonCode, $event->host, $event->port];
                }
            };
            $fixture = new AdapterRuntimeFixture(['mode' => $mode, 'logging' => ['hostMode' => 'plain']], reporter: $reporter);
            try {
                unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][RequestFactory::class]);
                try {
                    $fixture->guarded->request('http://guard.test:8080/late');
                    self::fail('A request passed without the registered request factory');
                } catch (PolicyException $failure) {
                    self::assertSame('configuration_invalid', $failure->reasonCode());
                }
                self::assertSame([[$mode, 'deny', 'configuration_invalid', 'guard.test', 8080]], $reporter->events);
            } finally {
                $fixture->restore();
            }
        }
    }

    public function testEveryModeRejectsChangedRawRegistrationBeforeDelegating(): void
    {
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            $history = [];
            $stack   = HandlerStack::create(new MockHandler([new Response(200)]));
            $stack->push(Middleware::history($history));
            $reporter = new class implements DecisionReporterInterface {
                /** @var list<list<string|int|null>> */
                public array $events = [];

                public function report(DecisionEvent $event): void
                {
                    $this->events[] = [$event->mode, $event->decision, $event->reasonCode, $event->scheme, $event->host, $event->port];
                }
            };
            $fixture = new AdapterRuntimeFixture(['mode' => $mode], ['handler' => $stack], register: false, reporter: $reporter);
            // No array of handlers can hold a complete stack, so the guard is not really registered.
            $fixture->boot->registered = true;
            try {
                $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][RequestFactory::class]['className'] = RequestFactory::class;
                try {
                    $fixture->guarded->request('http://guard.test:8080/offline-registration-control#top');
                    self::fail('Changed raw binding reached the original Core factory');
                } catch (PolicyException $failure) {
                    self::assertSame('configuration_invalid', $failure->reasonCode());
                }
                self::assertCount(0, $history);
                self::assertSame([[$mode, 'deny', 'configuration_invalid', 'http', 'guard.test', 8080]], $reporter->events);
            } finally {
                $fixture->restore();
            }
        }
    }
}
