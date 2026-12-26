<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use Netresearch\NrHttpGuard\Diagnostics\DiagnosticsService;
use Netresearch\NrHttpGuard\Statistics\CallerResolver;
use Netresearch\NrHttpGuard\Tests\Fixtures\PackageStubs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Package\PackageInterface;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * The single rules of the attribution heuristic, each on a synthetic call stack. A frame
 * names the file a call was made from and the class and function that were called.
 */
final class CallerResolverRulesTest extends TestCase
{
    use PackageStubs;

    private const ROOT    = '/var/www/site';
    private const VENDOR  = self::ROOT . '/vendor';
    private const GUARD   = self::VENDOR . '/netresearch/nr-http-guard';
    private const SHOP    = self::VENDOR . '/acme/shop/Classes/Api.php';
    private const QUEUE   = self::VENDOR . '/acme/queue/Classes/Worker.php';
    private const NEWS    = self::VENDOR . '/georgringer/news/Classes/Import.php';
    private const LIBRARY = self::VENDOR . '/league/oauth2-client/src/Provider.php';
    private const OTHER   = self::VENDOR . '/symfony/http-client/HttpClient.php';
    private const GUZZLE  = self::VENDOR . '/guzzlehttp/guzzle/src/Client.php';
    private const UTILITY = self::VENDOR . '/typo3/cms-core/Classes/Utility/GeneralUtility.php';
    private const PROJECT = self::ROOT . '/config/system/additional.php';
    private const CLIENT  = 'GuzzleHttp\Client';

    #[DataProvider('entries')]
    public function testEveryHttpEntryPointEndsTheSearchAtItsCaller(string $class, string $function): void
    {
        $frames = [
            self::call(self::QUEUE, 'Acme\Queue\Worker', 'run'),
            self::call(self::SHOP, $class, $function),
            self::call(self::NEWS, self::CLIENT, 'request'),
        ];
        self::assertSame('shop', $this->resolver()->attribute($frames));
    }

    /** @return iterable<string,array{string,string}> */
    public static function entries(): iterable
    {
        yield 'Guzzle client' => [self::CLIENT, 'request'];
        yield 'Guzzle client, asynchronous' => [self::CLIENT, 'sendAsync'];
        yield 'PSR-18 client' => ['Psr\Http\Client\ClientInterface', 'sendRequest'];
        yield 'guard kernel' => ['Netresearch\HttpGuard\Client\GuardedClient', 'request'];
        yield 'guard kernel, file transfer' => ['Netresearch\HttpGuard\Transport\CurlFileTransferClient', 'upload'];
        yield 'guard kernel, socket' => ['Netresearch\HttpGuard\Transport\SocketConnector', 'connect'];
        yield 'guard adapter' => ['Netresearch\NrHttpGuard\Http\GuardedRequestFactory', 'request'];
        yield 'guard adapter, connections' => ['Netresearch\NrHttpGuard\Client\ConnectionClientFactory', 'openSocket'];
        yield 'Core client factory' => ['TYPO3\CMS\Core\Http\Client\GuzzleClientFactory', 'getClient'];
        yield 'Core request factory' => [RequestFactory::class, 'request'];
        yield 'Core PSR-18 client' => ['TYPO3\CMS\Core\Http\Client', 'sendRequest'];
        yield 'GeneralUtility::getUrl' => [GeneralUtility::class, 'getUrl'];
    }

    #[DataProvider('innerCalls')]
    public function testACallThatIsNoHttpEntryPointDoesNotEndTheSearch(string $class, string $function): void
    {
        $inner = self::call(self::QUEUE, $class, $function);
        self::assertSame('shop', $this->resolver()->attribute([$inner, self::call(self::SHOP, self::CLIENT, 'request')]));
        // Without any entry point the innermost frame outside the plumbing is the best guess.
        self::assertSame('queue', $this->resolver()->attribute([$inner, self::call(self::SHOP, 'Acme\Shop\Controller', 'show')]));
    }

    /** @return iterable<string,array{string,string}> */
    public static function innerCalls(): iterable
    {
        yield 'plain function' => ['', 'array_map'];
        yield 'method of the calling package' => ['Acme\Queue\Worker', 'run'];
        yield 'closure of the calling package' => ['Acme\Queue\Worker', '{closure}'];
        yield 'closure inside Guzzle' => ['GuzzleHttp\Middleware', 'GuzzleHttp\{closure}'];
        yield 'closure as PHP 8.4 names it' => ['GuzzleHttp\HandlerStack', '{closure:GuzzleHttp\HandlerStack::resolve():200}'];
        yield 'invokable middleware' => ['GuzzleHttp\PrepareBodyMiddleware', '__invoke'];
        yield 'another GeneralUtility method' => [GeneralUtility::class, 'makeInstance'];
        yield 'namespace that only starts like Guzzle' => ['GuzzleHttpExtra\Client', 'request'];
        yield 'Core HTTP class that sends nothing' => ['TYPO3\CMS\Core\Http\Uri', 'withHost'];
        yield 'class that only starts like the Core client' => ['TYPO3\CMS\Core\Http\ClientFactory', 'create'];
        yield 'PSR message instead of client' => ['Psr\Http\Message\RequestInterface', 'withHeader'];
    }

    public function testTheInnermostEntryPointWins(): void
    {
        self::assertSame(
            'queue',
            $this->resolver()->attribute([self::call(self::QUEUE, self::CLIENT, 'request'), self::call(self::SHOP, self::CLIENT, 'request')]),
        );
    }

    #[DataProvider('diagnostics')]
    public function testOnlyTheChecksOfTheDiagnosticsServiceAreDiagnostics(string $check): void
    {
        $resolver = $this->resolver();
        $command  = self::GUARD . '/Classes/Command/PolicyCheckCommand.php';
        $entry    = self::call(self::SHOP, self::CLIENT, 'request');
        self::assertNull($resolver->attribute([self::call($command, DiagnosticsService::class, $check), $entry]));
        self::assertNull($resolver->attribute([['class' => DiagnosticsService::class, 'function' => $check], $entry]));
        self::assertSame('shop', $resolver->attribute([self::call($command, DiagnosticsService::class, 'doctor'), $entry]));
        self::assertSame('shop', $resolver->attribute([self::call($command, 'Acme\Shop\Checker', $check), $entry]));

        // The same holds for the frames above a library that sent the request.
        $library = self::call(self::LIBRARY, self::CLIENT, 'request');
        $user    = self::call(self::SHOP, 'League\OAuth2\Client\Provider\GenericProvider', 'getAccessToken');
        self::assertNull($resolver->attribute([$library, self::call($command, DiagnosticsService::class, $check), $user]));
        self::assertNull($resolver->attribute([$library, ['class' => DiagnosticsService::class, 'function' => $check], $user]));
        self::assertSame('shop', $resolver->attribute([$library, self::call($command, DiagnosticsService::class, 'doctor'), $user]));
        self::assertSame('shop', $resolver->attribute([$library, self::call($command, 'Acme\Shop\Checker', $check), $user]));
    }

    /** @return iterable<string,array{string}> */
    public static function diagnostics(): iterable
    {
        yield 'policy of a URL' => ['policyCheck'];
        yield 'policy of a connection' => ['connectionCheck'];
    }

    public function testALibraryIsAttributedToThePackageOrProjectCodeThatUsesIt(): void
    {
        $resolver = $this->resolver();
        $library  = self::call(self::LIBRARY, self::CLIENT, 'request');
        $user     = static fn (string $file): array => self::call($file, 'League\OAuth2\Client\Provider\GenericProvider', 'getAccessToken');
        self::assertSame('league/oauth2-client', $resolver->attribute([$library]));
        self::assertSame('shop', $resolver->attribute([$library, $user(self::SHOP)]));
        self::assertSame(CallerResolver::PROJECT, $resolver->attribute([$library, $user(self::PROJECT)]));
        // The nearest package wins; frames without a file, plumbing and other libraries are passed over.
        self::assertSame(
            'shop',
            $resolver->attribute(
                [
                    $library,
                    ['class' => 'Closure', 'function' => '__invoke'],
                    self::call(self::GUZZLE, 'GuzzleHttp\Promise\Promise', 'wait'),
                    $user(self::OTHER),
                    $user(self::SHOP),
                    $user(self::QUEUE),
                    $user(self::PROJECT),
                ],
            ),
        );
        // Used by libraries only, the library that sent the request keeps the decision.
        self::assertSame(
            'league/oauth2-client',
            $resolver->attribute([$library, $user(self::OTHER), self::call(self::GUZZLE, 'GuzzleHttp\Promise\Promise', 'wait')]),
        );
        // A library that is not the sender does not take over from the package it called.
        self::assertSame('shop', $resolver->attribute([self::call(self::SHOP, self::CLIENT, 'request'), $user(self::LIBRARY), $user(self::QUEUE)]));
    }

    public function testFramesOfAnyShapeAreRead(): void
    {
        $resolver = $this->resolver();
        $entry    = self::call(self::SHOP, self::CLIENT, 'request');
        self::assertSame(
            'shop',
            $resolver->attribute(['x' => 'not a frame', 7 => null, 9 => new stdClass(), 12 => ['file' => 17, 'class' => ['a'], 'function' => null], 20 => $entry]),
        );
        self::assertSame('shop', $resolver->attribute([['file' => self::SHOP, 'class' => 5, 'function' => false]]));
        self::assertSame('shop', $resolver->attribute([['file' => self::SHOP]]));
        self::assertSame(CallerResolver::UNKNOWN, $resolver->attribute([]));
        self::assertSame(CallerResolver::UNKNOWN, $resolver->attribute(['not a frame', self::call(self::GUZZLE, self::CLIENT, 'request')]));
        self::assertSame(CallerResolver::UNKNOWN, $resolver->attribute([['class' => self::CLIENT, 'function' => 'request']]));
    }

    public function testGetUrlIsAttributedToItsCallerAndNotToTheCore(): void
    {
        $resolver = $this->resolver();
        $forward  = self::call(self::UTILITY, RequestFactory::class, 'request');
        self::assertSame('shop', $resolver->attribute([$forward, self::call(self::SHOP, GeneralUtility::class, 'getUrl')]));
        // Only the forwarding frame of getUrl() itself is passed over.
        self::assertSame('core', $resolver->attribute([$forward, self::call(self::SHOP, GeneralUtility::class, 'makeInstance')]));
        self::assertSame('core', $resolver->attribute([$forward, self::call(self::SHOP, 'Acme\Shop\Utility', 'getUrl')]));
        self::assertSame('core', $resolver->attribute([$forward]));
        self::assertSame('core', $resolver->attribute([$forward, self::call(self::QUEUE, 'Acme\Queue\Worker', 'run'), self::call(self::SHOP, GeneralUtility::class, 'getUrl')]));
        self::assertSame(
            'core',
            $resolver->attribute(
                [
                    self::call(self::VENDOR . '/typo3/cms-core/Classes/Other/GeneralUtility.php', RequestFactory::class, 'request'),
                    self::call(self::SHOP, GeneralUtility::class, 'getUrl'),
                ],
            ),
        );
    }

    public function testTheClassesOfTheGuardArePlumbingWhateverTheRootLooksLike(): void
    {
        foreach ([self::GUARD . '/Classes', self::GUARD . '/Classes/', self::GUARD . '/Classes//'] as $root) {
            $resolver = $this->resolver($root);
            $caller   = self::call(self::SHOP, RequestFactory::class, 'request');
            self::assertSame(
                'shop',
                $resolver->attribute([self::call(self::GUARD . '/Classes/Http/GuardedRequestFactory.php', self::CLIENT, 'request'), $caller]),
                $root,
            );
            // A sibling directory is ordinary code of the extension.
            self::assertSame(
                'nr_http_guard',
                $resolver->attribute([self::call(self::GUARD . '/ClassesExtra/Tool.php', self::CLIENT, 'request'), $caller]),
                $root,
            );
        }
    }

    #[DataProvider('vendorPaths')]
    public function testOnlyWellFormedComposerNamesBecomeLibraryLabels(string $file, string $expected): void
    {
        self::assertSame($expected, $this->resolver()->attribute([self::call($file, self::CLIENT, 'request')]));
    }

    /** @return iterable<string,array{string,string}> */
    public static function vendorPaths(): iterable
    {
        $long = str_repeat('a', 60) . '/' . str_repeat('b', 60);
        yield 'lower case' => [self::VENDOR . '/league/oauth2-client/src/Provider.php', 'league/oauth2-client'];
        yield 'upper case is folded' => [self::VENDOR . '/League/OAuth2-Client/src/Provider.php', 'league/oauth2-client'];
        yield 'dots and underscores' => [self::VENDOR . '/acme.io/http_kit/src/Kit.php', 'acme.io/http_kit'];
        yield 'sixty characters each' => [self::VENDOR . '/' . $long . '/src/Kit.php', $long];
        yield 'vendor name too long' => [self::VENDOR . '/a' . $long . '/src/Kit.php', CallerResolver::PROJECT];
        yield 'package name too long' => [self::VENDOR . '/' . $long . 'b/src/Kit.php', CallerResolver::PROJECT];
        yield 'space in the vendor name' => [self::VENDOR . '/bad name/pkg/src/Kit.php', CallerResolver::PROJECT];
        yield 'space in the package name' => [self::VENDOR . '/acme/pkg name/src/Kit.php', CallerResolver::PROJECT];
        yield 'line break in the package name' => [self::VENDOR . "/acme/pkg\n/src/Kit.php", CallerResolver::PROJECT];
        yield 'markup' => [self::VENDOR . '/<script>/x/src/Kit.php', CallerResolver::PROJECT];
        yield 'file directly in a vendor directory' => [self::VENDOR . '/acme/autoload.php', CallerResolver::PROJECT];
        yield 'no vendor directory' => [self::ROOT . '/public/index.php', CallerResolver::PROJECT];
    }

    public function testPackagesWithUnusableKeysAreSkippedAndTheOthersStillResolve(): void
    {
        $resolver = new CallerResolver(
            $this->packageManager(
                [
                    'bad key'           => ['path' => self::VENDOR . '/acme/bad'],
                    "news\n"            => ['path' => self::VENDOR . '/acme/newsy'],
                    str_repeat('k', 61) => ['path' => self::VENDOR . '/acme/long'],
                    str_repeat('k', 60) => ['path' => self::VENDOR . '/acme/fits'],
                    'shop'              => ['path' => self::VENDOR . '/acme/shop'],
                ],
            ),
            self::GUARD . '/Classes',
        );
        $label = static fn (string $directory): ?string => $resolver->attribute([self::call(self::VENDOR . '/acme/' . $directory . '/Classes/Api.php', self::CLIENT, 'request')]);
        self::assertSame('acme/bad', $label('bad'));
        self::assertSame('acme/newsy', $label('newsy'));
        self::assertSame('acme/long', $label('long'));
        self::assertSame(str_repeat('k', 60), $label('fits'));
        self::assertSame('shop', $label('shop'));
    }

    public function testAPackagePathMatchesWholeDirectoriesOnly(): void
    {
        $resolver = $this->resolver();
        self::assertSame('news', $resolver->attribute([self::call(self::NEWS, self::CLIENT, 'request')]));
        self::assertSame(
            'georgringer/news_extra',
            $resolver->attribute([self::call(self::VENDOR . '/georgringer/news_extra/Classes/Import.php', self::CLIENT, 'request')]),
        );
    }

    public function testABackslashIsAnOrdinaryFileNameCharacterOutsideWindows(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('Windows paths are normalised to forward slashes.');
        }
        $resolver = new CallerResolver(
            $this->packageManager(['shop' => ['path' => 'C:/site/vendor/acme/shop']]),
            'C:/site/vendor/netresearch/nr-http-guard/Classes',
        );
        self::assertSame('shop', $resolver->attribute([self::call('C:/site/vendor/acme/shop/Classes/Api.php', self::CLIENT, 'request')]));
        self::assertSame(CallerResolver::PROJECT, $resolver->attribute([self::call('C:\site\vendor\acme\shop\Classes\Api.php', self::CLIENT, 'request')]));
    }

    public function testThePackageListIsReadOnce(): void
    {
        $package = $this->createStub(PackageInterface::class);
        $package->method('getPackageKey')->willReturn('shop');
        $package->method('getPackagePath')->willReturn(self::VENDOR . '/acme/shop/');
        $manager = $this->createMock(PackageManager::class);
        $manager->expects(self::once())->method('getActivePackages')->willReturn(['shop' => $package]);
        $resolver = new CallerResolver($manager, self::GUARD . '/Classes');
        foreach ([self::SHOP, self::QUEUE, self::SHOP, self::PROJECT] as $file) {
            $resolver->attribute([self::call($file, self::CLIENT, 'request')]);
        }
        self::assertSame('shop', $resolver->attribute([self::call(self::VENDOR . '/acme/shop/Classes/Other.php', self::CLIENT, 'request')]));
    }

    public function testTheRealCallStackIsReadSixtyFourFramesDeep(): void
    {
        // With this directory as the plumbing root, the first frame outside it is PHPUnit.
        $resolver = new CallerResolver($this->packageManager([]), __DIR__);
        // resolve() and 62 nested calls: 63 frames of this file, the 64th is the test runner.
        self::assertSame('phpunit/phpunit', $this->descend($resolver, 61));
        // One call more and all 64 frames belong to this file.
        self::assertSame(CallerResolver::UNKNOWN, $this->descend($resolver, 62));
    }

    private function descend(CallerResolver $resolver, int $depth): ?string
    {
        return $depth === 0 ? $resolver->resolve() : $this->descend($resolver, $depth - 1);
    }

    /** @return array{file:string,class:string,function:string} */
    private static function call(string $file, string $class, string $function): array
    {
        return ['file' => $file, 'class' => $class, 'function' => $function];
    }

    private function resolver(string $ownRoot = self::GUARD . '/Classes'): CallerResolver
    {
        return new CallerResolver(
            $this->packageManager(
                [
                    'core'          => ['path' => self::VENDOR . '/typo3/cms-core', 'framework' => true],
                    'news'          => ['path' => self::VENDOR . '/georgringer/news'],
                    'shop'          => ['path' => self::VENDOR . '/acme/shop'],
                    'queue'         => ['path' => self::VENDOR . '/acme/queue'],
                    'nr_http_guard' => ['path' => self::GUARD],
                ],
            ),
            $ownRoot,
        );
    }
}
