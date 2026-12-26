<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Configuration\GlobalHttpDefaults;
use Netresearch\NrHttpGuard\Http\MiddlewareRegistry;
use Netresearch\NrHttpGuard\Http\RawRequestFactoryRegistration;
use Netresearch\NrHttpGuard\Http\RegistrationMessage;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use TYPO3\CMS\Core\Http\RequestFactory;

final class MiddlewareRegistryContractTest extends TestCase
{
    private ?AdapterRuntimeFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->restore();
    }

    public function testRegistrationKeepsForeignMiddlewareOrderAndBindingIdentity(): void
    {
        $first         = static fn (callable $next): callable => $next;
        $second        = static fn (callable $next): callable => $next;
        $this->fixture = new AdapterRuntimeFixture([], ['handler' => ['foreign-first' => $first, 4 => $second]]);
        $pair          = $this->fixture->middleware->binding();
        $registry      = $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'];
        self::assertSame(
            [MiddlewareRegistry::BOUNDARY, 'foreign-first', 4, MiddlewareRegistry::TERMINAL],
            array_keys($registry),
        );
        self::assertSame($pair->boundary, $registry[MiddlewareRegistry::BOUNDARY]);
        self::assertSame($pair->terminal, $registry[MiddlewareRegistry::TERMINAL]);
        self::assertSame($first, $registry['foreign-first']);
        self::assertSame($second, $registry[4]);
        self::assertSame($pair, $this->fixture->middleware->binding());
        $this->expectException(PolicyException::class);
        $this->fixture->middleware->register();
    }

    #[DataProvider('invalidInitialHandlers')]
    public function testMalformedForeignHandlersFailBeforeChangingGlobalDefaults(string $kind, string $explanation): void
    {
        $this->fixture = new AdapterRuntimeFixture(register: false);
        $pair          = $this->fixture->factory->middlewarePair();
        $invalid       = match ($kind) {
            'nonarray'          => false,
            'noncallable'       => ['foreign' => new stdClass()],
            'reserved-boundary' => [MiddlewareRegistry::BOUNDARY => null],
            'reserved-terminal' => [MiddlewareRegistry::TERMINAL => null],
            'foreign-boundary'  => ['foreign' => $pair->boundary],
            'foreign-terminal'  => ['foreign' => $pair->terminal],
        };
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = $invalid;
        $before                                        = $GLOBALS['TYPO3_CONF_VARS'];
        try {
            $this->fixture->middleware->register();
            self::fail('Invalid registration accepted');
        } catch (PolicyException $failure) {
            self::assertSame('configuration_invalid', $failure->reasonCode());
            self::assertSame($explanation, $failure->explanation);
        }
        self::assertSame($before, $GLOBALS['TYPO3_CONF_VARS']);
    }

    /** @return iterable<string,array{string,string}> */
    public static function invalidInitialHandlers(): iterable
    {
        $handlers = "\$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']";
        yield 'nonarray' => ['nonarray', $handlers . ' must be an array of callables.'];
        yield 'noncallable' => ['noncallable', $handlers . "['foreign'] is not callable."];
        yield 'reserved-boundary' => ['reserved-boundary', $handlers . "['nr/http-guard-boundary'] is not callable."];
        yield 'reserved-terminal' => ['reserved-terminal', $handlers . "['nr/http-guard-terminal'] is not callable."];
        yield 'foreign-boundary' => ['foreign-boundary', $handlers . "['foreign'] is a handler of HTTP Guard under a foreign key."];
        yield 'foreign-terminal' => ['foreign-terminal', $handlers . "['foreign'] is a handler of HTTP Guard under a foreign key."];
    }

    #[DataProvider('refusedHandlers')]
    public function testARefusedHandlerIsNamedByItsKeyAndNeverByItsValue(array $handlers, string $explanation): void
    {
        $this->fixture                                 = new AdapterRuntimeFixture(register: false);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = $handlers;
        try {
            $this->fixture->middleware->register();
            self::fail('Invalid registration accepted');
        } catch (PolicyException $failure) {
            self::assertSame($explanation, $failure->explanation);
        }
    }

    /** @return iterable<string,array{array<array-key,mixed>,string}> */
    public static function refusedHandlers(): iterable
    {
        $handlers = "\$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']";
        $valid    = static fn (callable $next): callable => $next;
        yield 'name with a vendor' => [['vendor/first' => $valid, 'vendor/second.v2' => 'private-value'], $handlers . "['vendor/second.v2'] is not callable."];
        yield 'name of a class' => [['Vendor\Shop\RetryHandler' => 'private-value'], $handlers . "['Vendor\\Shop\\RetryHandler'] is not callable."];
        yield 'appended without a name' => [[$valid, 'private-value'], $handlers . '[1] is not callable.'];
        yield 'text that is no name' => [['vendor/first' => $valid, 'https://user:private-value@example.com' => null], 'Entry 2 of ' . $handlers . ' is not callable.'];
        yield 'longest name' => [[str_repeat('n', 100) => null], $handlers . "['" . str_repeat('n', 100) . "'] is not callable."];
        yield 'longer than a name' => [[str_repeat('n', 101) => null], 'Entry 1 of ' . $handlers . ' is not callable.'];
        yield 'name with a line break' => [["name\n" => null], 'Entry 1 of ' . $handlers . ' is not callable.'];
        yield 'foreign handler under the first key of the guard' => [[MiddlewareRegistry::BOUNDARY => $valid], $handlers . "['nr/http-guard-boundary'] is a foreign handler under a key of HTTP Guard."];
        yield 'foreign handler under the last key of the guard' => [[MiddlewareRegistry::TERMINAL => $valid], $handlers . "['nr/http-guard-terminal'] is a foreign handler under a key of HTTP Guard."];
    }

    #[DataProvider('registryDrifts')]
    public function testEachProtectedBindingInvariantRejectsLaterRegistryDrift(string $kind, string $explanation): void
    {
        $foreign       = static fn (callable $next): callable => $next;
        $this->fixture = new AdapterRuntimeFixture([], ['handler' => ['foreign' => $foreign]]);
        $pair          = $this->fixture->middleware->binding();
        $registry      = $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'];
        $other         = $this->fixture->factory->middlewarePair();
        switch ($kind) {
            case 'boundary-reordered':
                $registry = [
                    'foreign'                    => $foreign,
                    MiddlewareRegistry::BOUNDARY => $pair->boundary,
                    MiddlewareRegistry::TERMINAL => $pair->terminal,
                ];
                break;
            case 'terminal-reordered':
                $registry = [
                    MiddlewareRegistry::BOUNDARY => $pair->boundary,
                    MiddlewareRegistry::TERMINAL => $pair->terminal,
                    'foreign'                    => $foreign,
                ];
                break;
            case 'boundary-replaced':
                $registry[MiddlewareRegistry::BOUNDARY] = $other->boundary;
                break;
            case 'terminal-replaced':
                $registry[MiddlewareRegistry::TERMINAL] = $other->terminal;
                break;
            case 'duplicate-boundary':
                $registry['foreign'] = $other->boundary;
                break;
            case 'duplicate-terminal':
                $registry['foreign'] = $other->terminal;
                break;
            case 'noncallable':
                $registry['foreign'] = false;
                break;
            case 'empty':
                $registry = [];
                break;
            case 'scalar':
                $registry = false;
                break;
        }
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = $registry;
        try {
            $this->fixture->middleware->binding();
            self::fail('Changed registration accepted');
        } catch (PolicyException $failure) {
            self::assertSame('configuration_invalid', $failure->reasonCode());
            self::assertSame($explanation, $failure->explanation);
        }
    }

    /** @return iterable<string,array{string,string}> */
    public static function registryDrifts(): iterable
    {
        $handlers = "\$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']";
        $late     = ' Other handlers have to be set before TYPO3 has booted, for example in ext_localconf.php.';
        yield 'boundary-reordered' => ['boundary-reordered', $handlers . "['foreign'] comes before the first handler of HTTP Guard." . $late];
        yield 'terminal-reordered' => ['terminal-reordered', $handlers . "['foreign'] comes after the last handler of HTTP Guard." . $late];
        yield 'boundary-replaced' => ['boundary-replaced', $handlers . ' contains handlers of HTTP Guard from another registration.'];
        yield 'terminal-replaced' => ['terminal-replaced', $handlers . ' contains handlers of HTTP Guard from another registration.'];
        yield 'duplicate-boundary' => ['duplicate-boundary', $handlers . "['foreign'] is a handler of HTTP Guard under a foreign key."];
        yield 'duplicate-terminal' => ['duplicate-terminal', $handlers . "['foreign'] is a handler of HTTP Guard under a foreign key."];
        yield 'noncallable' => ['noncallable', $handlers . "['foreign'] is not callable."];
        yield 'empty' => ['empty', $handlers . ' does not contain the handlers of HTTP Guard. TYPO3 has not completed booting, or something replaced the array afterwards.'];
        yield 'scalar' => ['scalar', $handlers . ' must be an array of callables.'];
    }

    public function testRawFactoryMappingMustRemainValidOnEveryBindingLookup(): void
    {
        $this->fixture                                                                    = new AdapterRuntimeFixture();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][RequestFactory::class]['className'] = RequestFactory::class;
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('configuration_invalid');
        $this->fixture->middleware->binding();
    }

    public function testInvalidRawMappingCannotPartiallyInstallMiddleware(): void
    {
        $this->fixture = new AdapterRuntimeFixture(register: false);
        unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][RequestFactory::class]);
        $before = $GLOBALS['TYPO3_CONF_VARS'];
        try {
            $this->fixture->middleware->register();
            self::fail('Invalid raw binding accepted');
        } catch (PolicyException $failure) {
            self::assertSame('configuration_invalid', $failure->reasonCode());
        }
        self::assertSame($before, $GLOBALS['TYPO3_CONF_VARS']);
    }

    /** An extension used the guard in its ext_localconf.php, and a later one sets the policy. */
    #[DataProvider('laterPolicies')]
    public function testAPolicyThatChangesAfterItsFirstUseIsNotIgnored(mixed $policy, string $explanation): void
    {
        $fixture                                                = $this->fixture = new AdapterRuntimeFixture(register: false);
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = $policy;
        $before                                                 = $GLOBALS['TYPO3_CONF_VARS'];
        // The service container of a former release does not pass what has loaded the policy.
        foreach ([$fixture->middleware, new MiddlewareRegistry($fixture->factory, $fixture->config, new GlobalHttpDefaults(), $fixture->registration)] as $middleware) {
            try {
                $middleware->bootCompleted();
                self::fail('The guard follows a policy that is not the deployed one');
            } catch (PolicyException $failure) {
                self::assertSame('configuration_invalid', $failure->reasonCode());
                self::assertStringStartsWith($explanation, $failure->explanation);
            }
        }
        self::assertSame($before, $GLOBALS['TYPO3_CONF_VARS']);
    }

    /** @return iterable<string,array{mixed,string}> */
    public static function laterPolicies(): iterable
    {
        yield 'other mode' => [['mode' => 'observe'], RegistrationMessage::EARLY_POLICY];
        yield 'further address' => [['deniedCidrs' => ['8.8.4.4/32']], RegistrationMessage::EARLY_POLICY];
        yield 'invalid policy' => [['mode' => 'open'], 'The policy of HTTP Guard is invalid: mode must be '];
        yield 'no policy' => [null, RegistrationMessage::EARLY_POLICY];
    }

    public function testAPolicyThatIsSetAgainWithTheSameMeaningIsAccepted(): void
    {
        $this->fixture = new AdapterRuntimeFixture(register: false);
        self::assertTrue($this->fixture->loader->isCurrent());
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] += ['mode' => $this->fixture->config->mode];
        self::assertTrue($this->fixture->loader->isCurrent());
        $this->fixture->middleware->bootCompleted();
        $this->fixture->middleware->assertValid();
    }

    #[DataProvider('guardSides')]
    public function testBothRegisteredMiddlewareCallbacksRevalidateBeforeAnOfflineLeaf(string $side): void
    {
        // Disabled-mode leaf is explicitly offline, even when the assertion is removed by a mutant.
        $this->fixture = new AdapterRuntimeFixture(['mode' => 'disabled']);
        $pair          = $this->fixture->middleware->binding();
        unset($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'][MiddlewareRegistry::TERMINAL]);
        $calls = 0;
        $next  = static function () use (&$calls) {
            ++$calls;

            return Create::promiseFor(new Response(204));
        };
        $middleware = $side === 'boundary' ? $pair->boundary : $pair->terminal;
        try {
            $middleware($next)(new Request('GET', 'https://8.8.8.8/'), [])->wait();
            self::fail('Registry assertion omitted');
        } catch (PolicyException $failure) {
            self::assertSame('configuration_invalid', $failure->reasonCode());
        }
        self::assertSame(0, $calls);
    }

    /** @return iterable<string,array{string}> */
    public static function guardSides(): iterable
    {
        yield 'boundary' => ['boundary'];
        yield 'terminal' => ['terminal'];
    }

    #[DataProvider('reservedCallableNames')]
    public function testReservedCallableNamesFailBeforeDefaultsAreChanged(string $name): void
    {
        $this->fixture                                 = new AdapterRuntimeFixture(register: false);
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = [$name => static fn (callable $next): callable => $next];
        $before                                        = $GLOBALS['TYPO3_CONF_VARS'];
        try {
            $this->fixture->middleware->register();
            self::fail('A reserved name cannot be repurposed even when callable');
        } catch (PolicyException $failure) {
            self::assertSame('configuration_invalid', $failure->reasonCode());
        }
        self::assertSame($before, $GLOBALS['TYPO3_CONF_VARS']);
    }

    /** @return iterable<string,array{string}> */
    public static function reservedCallableNames(): iterable
    {
        yield 'boundary name' => [MiddlewareRegistry::BOUNDARY];
        yield 'terminal name' => [MiddlewareRegistry::TERMINAL];
    }

    public function testRegistrationRevalidatesCoreBindingAfterFactoryResolution(): void
    {
        $fixture = $this->fixture = new AdapterRuntimeFixture(register: false);
        $lookup  = static function () use ($fixture): RequestFactory {
            $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][RequestFactory::class]['className'] = RequestFactory::class;

            return $fixture->guarded;
        };
        $registration = new RawRequestFactoryRegistration($lookup, static fn (): RequestFactory => $fixture->guarded);
        $middleware   = $fixture->anotherRegistry(registration: $registration);
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('configuration_invalid');
        $middleware->register();
    }
}
