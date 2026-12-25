<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Http\CoreStackProvider;
use Netresearch\NrHttpGuard\Http\RawRequestFactoryRegistration;
use Netresearch\NrHttpGuard\Http\RegistrationMessage;
use Netresearch\NrHttpGuard\Http\RequestFactoryCompatibility;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestFactoryInterface;
use stdClass;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;

/** An administrator learns which class of another extension makes the registration invalid. */
final class RegistrationExplanationTest extends TestCase
{
    private const MAPPING = "\$GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][TYPO3\CMS\Core\Http\RequestFactory::class]['className'] is ";

    private ?AdapterRuntimeFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->restore();
    }

    #[DataProvider('foreignMappings')]
    public function testAForeignReplacementOfTheRequestFactoryIsNamed(mixed $objects, string $found): void
    {
        $this->fixture                                = new AdapterRuntimeFixture();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'] = $objects;
        self::assertSame(
            self::MAPPING . $found . '. It has to be ' . RequestFactoryCompatibility::replacementClass()
                . ': another extension or the configuration replaces the request factory too.',
            self::explanation($this->fixture->registration->assertValid(...)),
        );
    }

    /** @return iterable<string,array{mixed,string}> */
    public static function foreignMappings(): iterable
    {
        foreach (['Vendor\Foreign\RequestFactory', '\Vendor\Foreign\RequestFactory2', 'Request_Factory'] as $class) {
            yield $class => [[RequestFactory::class => ['className' => $class]], $class];
        }
        foreach (['', 'https://user:secret@example.com', "Vendor\\Foreign\n", 'Vendor\\\\Foreign', 'Vendor\2', 7, null] as $n => $value) {
            yield 'value that is no class name ' . $n => [[RequestFactory::class => ['className' => $value]], 'no class name'];
        }
        yield 'replacement that is no array' => [[RequestFactory::class => 'Vendor\Foreign\RequestFactory'], 'no class name'];
    }

    /** An extension that sends a request in its ext_localconf.php meets this before HTTP Guard is loaded. */
    #[DataProvider('missingMappings')]
    public function testAMissingReplacementIsNotBlamedOnAnotherExtension(mixed $objects): void
    {
        $this->fixture                                = new AdapterRuntimeFixture();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'] = $objects;
        self::assertSame(
            self::MAPPING . 'not set. TYPO3 has not loaded ext_localconf.php of HTTP Guard yet, or something removed the entry afterwards.',
            self::explanation($this->fixture->registration->assertValid(...)),
        );
    }

    /** @return iterable<string,array{mixed}> */
    public static function missingMappings(): iterable
    {
        yield 'no replacement' => [[]];
        yield 'no replaced class at all' => [null];
        yield 'objects that are no array' => ['Vendor\Foreign\RequestFactory'];
    }

    public function testTheTypeOfAForeignServiceIsNamed(): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        $expected      = RequestFactoryCompatibility::replacementClass();
        $foreign       = $this->createStub(RequestFactoryInterface::class);
        foreach ([[$foreign, $foreign::class], [new class {}, 'class@anonymous'], [null, 'null']] as [$service, $type]) {
            self::assertSame(
                'The service ' . RequestFactory::class . ' is of the type ' . $type . '. It has to be of the type ' . $expected . ': another extension defines or decorates this service.',
                self::explanation((new RawRequestFactoryRegistration(static fn (): mixed => $service, static fn (): mixed => $service))->assertValid(...)),
            );
        }
    }

    public function testTheTypeOfAForeignAliasIsNamed(): void
    {
        $guarded = ($this->fixture = new AdapterRuntimeFixture())->guarded;
        foreach ([new RequestFactory(new GuzzleClientFactory()), $this->createStub(RequestFactory::class), clone $guarded] as $service) {
            self::assertSame(
                'The service ' . RequestFactoryInterface::class . ' is of the type ' . $service::class . ', which can send requests. It has to be the same object as the service '
                    . RequestFactory::class . ': another extension defines, decorates or aliases it.',
                self::explanation((new RawRequestFactoryRegistration(static fn (): RequestFactory => $guarded, static fn (): object => $service))->assertValid(...)),
            );
        }
    }

    public function testAForeignFactoryBelowTheGuardIsNamed(): void
    {
        $this->fixture = $fixture = new AdapterRuntimeFixture();
        $foreign       = $this->createStub(RequestFactory::class);
        $guarded       = $fixture->guarded::class;
        self::assertSame(
            'The service ' . RequestFactory::class . ' was of the type ' . $foreign::class
                . ' before HTTP Guard replaced it. It has to be the class of the TYPO3 Core: another extension defines or decorates this service.',
            self::explanation(static fn (): RequestFactory => new $guarded(new GuzzleClientFactory(), $fixture->loader, $fixture->registration, static fn () => $fixture->engine, static fn () => $fixture->policy, $foreign)),
        );
    }

    public function testAForeignClientFactoryIsNamedWithoutThePathOfItsFile(): void
    {
        foreach (['Vendor\Foreign\ClientFactory' => 'Vendor\Foreign\ClientFactory', GuzzleClientFactory::class . "@anonymous\0/var/www/secret/file.php:7$0" => GuzzleClientFactory::class . '@anonymous'] as $class => $printed) {
            self::assertSame(
                'This request factory was created with a client factory of the type ' . $printed . '. It has to be of the type '
                    . GuzzleClientFactory::class . ' or of the one that the container uses: any other can leave out the handlers of HTTP Guard.',
                RegistrationMessage::clientFactory($class),
            );
        }
    }

    public function testAForeignClientFactoryOfTheCoreIsNamed(): void
    {
        $this->fixture = $fixture = new AdapterRuntimeFixture();
        $pair          = $fixture->factory->middlewarePair();
        $foreign       = $this->createStub(ClientInterface::class);
        foreach ([[$foreign, $foreign::class], [new Client(['handler' => static fn (): stdClass => new stdClass()]), Client::class]] as [$client, $type]) {
            $core = $this->createStub(GuzzleClientFactory::class);
            $core->method('getClient')->willReturn($client);
            self::assertSame(
                'The client factory of the TYPO3 Core returned an object of the type ' . $type
                    . '. It has to be a GuzzleHttp\Client with a handler stack: another extension replaces the factory.',
                self::explanation(static fn (): mixed => (new CoreStackProvider($core, $fixture->middleware))->create($pair->boundary, $pair->terminal)),
            );
        }
    }

    /** Another extension decorates the client factory of the Core and adds a handler, here at the end. */
    public function testTheHandlersOfAClientAreNamedWhenTheirOrderIsWrong(): void
    {
        $this->fixture = $fixture = new AdapterRuntimeFixture();
        $stack         = HandlerStack::create();
        foreach ($GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] as $name => $handler) {
            $stack->push($handler, $name);
        }
        $stack->push(static fn (callable $next): callable => $next, 'vendor/retry');
        $core = $this->createStub(GuzzleClientFactory::class);
        $core->method('getClient')->willReturn(new Client(['handler' => $stack]));
        $clients = new GuardedClientFactory($fixture->engine, $fixture->config, $fixture->policy, new CoreStackProvider($core, $fixture->middleware));
        self::assertStringEndsWith(', nr/http-guard-boundary, nr/http-guard-terminal, vendor/retry.', self::explanation($clients->createTransport(...)));
    }

    public function testSettingsThatAreNoArrayAreNamed(): void
    {
        $this->fixture = $fixture = new AdapterRuntimeFixture();
        $valid         = $GLOBALS['TYPO3_CONF_VARS'];
        foreach ([['HTTP' => 'secret'] + $valid, ['HTTP' => ['secret']] + $valid, array_diff_key($valid, ['HTTP' => true])] as $configuration) {
            $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
            self::assertSame("\$GLOBALS['TYPO3_CONF_VARS']['HTTP'] must be an array with names as keys.", self::explanation($fixture->middleware->assertValid(...)));
        }
    }

    /** @param callable():mixed $refused */
    private static function explanation(callable $refused): string
    {
        try {
            $refused();
        } catch (PolicyException $exception) {
            self::assertSame('configuration_invalid', $exception->reasonCode());
            self::assertSame('Outbound HTTP policy: configuration_invalid. ' . $exception->explanation, $exception->getMessage());

            return $exception->explanation;
        }
        self::fail('The registration of this case has to be invalid.');
    }
}
