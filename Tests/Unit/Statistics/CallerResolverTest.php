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
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use TYPO3\CMS\Core\Package\PackageManager;

final class CallerResolverTest extends TestCase
{
    use PackageStubs;

    private const ROOT  = '/var/www/site';
    private const GUARD = self::ROOT . '/vendor/netresearch/nr-http-guard';

    /**
     * @param list<array{file?:string,class?:string,function?:string}> $frames
     */
    #[DataProvider('stacks')]
    public function testAttributesTheDecisionToThePackageThatStartedTheRequest(array $frames, ?string $expected): void
    {
        self::assertSame($expected, $this->resolver()->attribute($frames));
    }

    /** @return iterable<string,array{list<array{file?:string,class?:string,function?:string}>,?string}> */
    public static function stacks(): iterable
    {
        $guard = static fn (string $class, string $function, string $file): array => [
            'file'     => self::GUARD . '/Classes/' . $file,
            'class'    => $class,
            'function' => $function,
        ];
        $vendor = self::ROOT . '/vendor';
        // Innermost frames of every recorded decision: recorder, reporter, engine, lease.
        $inner = [
            $guard('Netresearch\NrHttpGuard\Statistics\CallerResolver', 'attribute', 'Statistics/CallerResolver.php'),
            $guard('Netresearch\NrHttpGuard\Statistics\CallerResolver', 'resolve', 'Statistics/DecisionRecorder.php'),
            $guard('Netresearch\NrHttpGuard\Statistics\DecisionRecorder', 'record', 'Statistics/RecordingDecisionReporter.php'),
            $guard('Netresearch\NrHttpGuard\Statistics\RecordingDecisionReporter', 'report', 'HttpGuard/PolicyEngine.php'),
            $guard('Netresearch\HttpGuard\PolicyEngine', 'reportDiagnostic', 'HttpGuard/PolicyEngine.php'),
            $guard('Netresearch\HttpGuard\PolicyEngine', 'plan', 'HttpGuard/Transport/TransferLease.php'),
            $guard('Netresearch\HttpGuard\Transport\TransferLease', 'tick', 'HttpGuard/Transport/TransferDriver.php'),
            ['file' => $vendor . '/guzzlehttp/promises/src/Promise.php', 'class' => 'Netresearch\HttpGuard\Transport\TransferDriver', 'function' => 'waitFor'],
            ['file' => $vendor . '/guzzlehttp/promises/src/Promise.php', 'class' => 'GuzzleHttp\Promise\Promise', 'function' => 'invokeWaitFn'],
            ['file' => $vendor . '/guzzlehttp/promises/src/Promise.php', 'class' => 'GuzzleHttp\Promise\Promise', 'function' => 'waitIfPending'],
            ['file' => $vendor . '/guzzlehttp/guzzle/src/Client.php', 'class' => 'GuzzleHttp\Promise\Promise', 'function' => 'wait'],
        ];
        $core = [
            ['file' => $vendor . '/typo3/cms-core/Classes/Http/RequestFactory.php', 'class' => 'GuzzleHttp\Client', 'function' => 'request'],
        ];
        $dispatch = [
            ['file' => $vendor . '/typo3/cms-core/Classes/Http/MiddlewareDispatcher.php', 'class' => 'TYPO3\CMS\Frontend\Http\RequestHandler', 'function' => 'handle'],
            ['file' => self::ROOT . '/public/index.php', 'class' => 'TYPO3\CMS\Core\Http\Application', 'function' => 'run'],
        ];

        yield 'extension calls the Core RequestFactory' => [
            [
                ...$inner,
                ...$core,
                ['file' => $vendor . '/georgringer/news/Classes/Service/Importer.php', 'class' => 'TYPO3\CMS\Core\Http\RequestFactory', 'function' => 'request'],
                ['file' => $vendor . '/typo3/cms-extbase/Classes/Mvc/Controller/ActionController.php', 'class' => 'GeorgRinger\News\Controller\ImportController', 'function' => 'runAction'],
                ...$dispatch,
            ],
            'news',
        ];

        yield 'extension calls a Guzzle client directly' => [
            [
                ...$inner,
                ['file' => $vendor . '/acme/shop/Classes/Api/Gateway.php', 'class' => 'GuzzleHttp\Client', 'function' => 'request'],
                ...$dispatch,
            ],
            'shop',
        ];

        // Symfony writes the class of a lazy service into the compiled container.
        $client = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('not called');
            }
        };
        // It has no namespace, and the name of an anonymous class begins with that of its interface.
        class_alias($client::class, 'ClientInterfaceProxy3670582');
        foreach (['client of Guzzle, up to PHP 8.3' => 'GuzzleHttp\Client', 'bound client' => 'Netresearch\NrHttpGuard\Client\EndpointClient'] as $name => $target) {
            yield 'a lazy service is plumbing, its user is attributed, also inside a request of other code: ' . $name => [
                [
                    ...$inner,
                    ['file' => self::ROOT . '/var/cache/code/di/DependencyInjectionContainer_d350faa497379ac1.php', 'class' => $target, 'function' => 'sendRequest'],
                    ['file' => $vendor . '/acme/shop/Classes/Api/Gateway.php', 'class' => 'ClientInterfaceProxy3670582', 'function' => 'sendRequest'],
                    ['file' => $vendor . '/georgringer/news/Classes/Service/Importer.php', 'class' => 'TYPO3\CMS\Core\Http\RequestFactory', 'function' => 'request'],
                    ...$dispatch,
                ],
                'shop',
            ];
        }

        yield 'GeneralUtility::getUrl is plumbing, its caller is attributed' => [
            [
                ...$inner,
                ...$core,
                ['file' => $vendor . '/typo3/cms-core/Classes/Utility/GeneralUtility.php', 'class' => 'TYPO3\CMS\Core\Http\RequestFactory', 'function' => 'request'],
                ['file' => $vendor . '/acme/shop/Classes/Feed/Reader.php', 'class' => 'TYPO3\CMS\Core\Utility\GeneralUtility', 'function' => 'getUrl'],
                ...$dispatch,
            ],
            'shop',
        ];

        yield 'Core code that sends a request is attributed to its system extension' => [
            [
                ...$inner,
                ...$core,
                ['file' => $vendor . '/typo3/cms-core/Classes/Resource/OnlineMedia/Helpers/AbstractOEmbedHelper.php', 'class' => 'TYPO3\CMS\Core\Http\RequestFactory', 'function' => 'request'],
                ...$dispatch,
            ],
            'core',
        ];

        yield 'a third-party Guzzle middleware in the handler stack is not the caller' => [
            [
                ...array_slice($inner, 0, 7),
                ['file' => $vendor . '/acme/http-logger/src/LogMiddleware.php', 'class' => 'Netresearch\HttpGuard\Transport\TerminalGuardMiddleware', 'function' => 'Netresearch\HttpGuard\Transport\{closure}'],
                ['file' => $vendor . '/guzzlehttp/guzzle/src/PrepareBodyMiddleware.php', 'class' => 'Acme\HttpLogger\LogMiddleware', 'function' => '{closure}'],
                ['file' => $vendor . '/guzzlehttp/guzzle/src/Client.php', 'class' => 'GuzzleHttp\HandlerStack', 'function' => '__invoke'],
                ['file' => $vendor . '/acme/shop/Classes/Api/Gateway.php', 'class' => 'GuzzleHttp\Client', 'function' => 'requestAsync'],
                ...$dispatch,
            ],
            'shop',
        ];

        yield 'a plain library is attributed to the TYPO3 package that uses it' => [
            [
                ...$inner,
                ['file' => $vendor . '/aws/aws-sdk-php/src/Handler/GuzzleV6/GuzzleHandler.php', 'class' => 'GuzzleHttp\Client', 'function' => 'send'],
                ['file' => $vendor . '/aws/aws-sdk-php/src/AwsClient.php', 'class' => 'Aws\Handler\GuzzleV6\GuzzleHandler', 'function' => '__invoke'],
                ['file' => $vendor . '/acme/shop/Classes/Storage/Bucket.php', 'class' => 'Aws\AwsClient', 'function' => '__call'],
                ...$dispatch,
            ],
            'shop',
        ];

        yield 'a plain library used by project code is attributed to the project' => [
            [
                ...$inner,
                ['file' => $vendor . '/aws/aws-sdk-php/src/AwsClient.php', 'class' => 'GuzzleHttp\Client', 'function' => 'send'],
                ['file' => self::ROOT . '/src/Command/SyncCommand.php', 'class' => 'Aws\AwsClient', 'function' => '__call'],
                ['file' => $vendor . '/typo3/cms-core/Classes/Console/CommandApplication.php', 'class' => 'App\Command\SyncCommand', 'function' => 'run'],
            ],
            CallerResolver::PROJECT,
        ];

        yield 'a plain library without any package or project frame keeps its composer name' => [
            [
                ...$inner,
                ['file' => $vendor . '/aws/aws-sdk-php/src/AwsClient.php', 'class' => 'GuzzleHttp\Client', 'function' => 'send'],
            ],
            'aws/aws-sdk-php',
        ];

        yield 'the guarded clients of this extension are plumbing, their caller is attributed' => [
            [
                ...$inner,
                $guard('GuzzleHttp\Client', 'send', 'HttpGuard/Client/Psr18Client.php'),
                $guard('Netresearch\HttpGuard\Client\Psr18Client', 'sendRequest', 'Client/PublicFetchClient.php'),
                ['file' => $vendor . '/acme/shop/Classes/Feed/Reader.php', 'class' => 'Netresearch\NrHttpGuard\Client\PublicFetchClient', 'function' => 'sendRequest'],
                ...$dispatch,
            ],
            'shop',
        ];

        yield 'a waiting package is attributed when the decision is taken during its wait' => [
            [
                ...array_slice($inner, 0, 10),
                ['file' => $vendor . '/acme/queue/Classes/Worker.php', 'class' => 'GuzzleHttp\Promise\Promise', 'function' => 'wait'],
                ...$dispatch,
            ],
            'queue',
        ];

        yield 'without an entry frame the first frame outside the plumbing is used' => [
            [
                ...array_slice($inner, 0, 7),
                ['file' => $vendor . '/acme/http-logger/src/LogMiddleware.php', 'class' => 'Netresearch\HttpGuard\Transport\TerminalGuardMiddleware', 'function' => '{closure}'],
            ],
            'acme/http-logger',
        ];

        yield 'only plumbing frames' => [$inner, CallerResolver::UNKNOWN];

        yield 'no frames at all' => [[], CallerResolver::UNKNOWN];

        yield 'policy-check diagnostics are not requests' => [
            [
                ...array_slice($inner, 0, 5),
                $guard('Netresearch\HttpGuard\PolicyEngine', 'evaluate', 'Diagnostics/DiagnosticsService.php'),
                $guard(DiagnosticsService::class, 'policyCheck', 'Command/PolicyCheckCommand.php'),
                ['file' => $vendor . '/symfony/console/Command/Command.php', 'class' => 'Netresearch\NrHttpGuard\Command\PolicyCheckCommand', 'function' => 'execute'],
            ],
            null,
        ];

        yield 'policy-check diagnostics behind a library frame are not requests either' => [
            [
                ...$inner,
                ['file' => $vendor . '/aws/aws-sdk-php/src/AwsClient.php', 'class' => 'GuzzleHttp\Client', 'function' => 'send'],
                $guard(DiagnosticsService::class, 'policyCheck', 'Command/PolicyCheckCommand.php'),
            ],
            null,
        ];

        yield 'malformed frames are ignored' => [
            [
                ['file' => 17, 'class' => ['x'], 'function' => null],
                ...$inner,
                ['file' => $vendor . '/acme/shop/Classes/Api/Gateway.php', 'class' => 'GuzzleHttp\Client', 'function' => 'request'],
            ],
            'shop',
        ];
    }

    public function testPrefersTheLongestPackagePathAndResolvesSymlinkedPackages(): void
    {
        $base = sys_get_temp_dir() . '/nr-http-guard-caller-' . bin2hex(random_bytes(6));
        mkdir($base . '/packages/site_package/Classes', 0o700, true);
        mkdir($base . '/vendor/acme', 0o700, true);
        symlink($base . '/packages/site_package', $base . '/vendor/acme/site-package');
        try {
            $resolver = new CallerResolver(
                $this->packageManager(
                    [
                        'outer'        => ['path' => $base],
                        'site_package' => ['path' => $base . '/vendor/acme/site-package'],
                    ],
                ),
                self::GUARD . '/Classes',
            );
            $frame = static fn (string $file): array => [['file' => $file, 'class' => 'GuzzleHttp\Client', 'function' => 'request']];
            // PHP reports the resolved path of an included file, not the symlink it was loaded through.
            self::assertSame('site_package', $resolver->attribute($frame((string) realpath($base . '/packages/site_package') . '/Classes/Api.php')));
            self::assertSame('site_package', $resolver->attribute($frame($base . '/vendor/acme/site-package/Classes/Api.php')));
            self::assertSame('outer', $resolver->attribute($frame($base . '/Classes/Other.php')));
        } finally {
            // Remove exactly the symlink this test created in its own random temporary directory; no input names the path.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            unlink($base . '/vendor/acme/site-package');
            rmdir($base . '/vendor/acme');
            rmdir($base . '/vendor');
            rmdir($base . '/packages/site_package/Classes');
            rmdir($base . '/packages/site_package');
            rmdir($base . '/packages');
            rmdir($base);
        }
    }

    public function testResolvesTheRealCallStackAndSurvivesAFailingPackageManager(): void
    {
        $root     = dirname(__DIR__, 3);
        $resolver = new CallerResolver($this->packageManager(['nr_http_guard' => ['path' => $root]]));
        // This test file is outside Classes/, so it is the first frame that calls into the guard.
        self::assertSame('nr_http_guard', $resolver->resolve());

        $failing = $this->createStub(PackageManager::class);
        $failing->method('getActivePackages')->willThrowException(new RuntimeException('package states unavailable'));
        self::assertSame(CallerResolver::PROJECT, (new CallerResolver($failing))->resolve());
    }

    public function testInvalidPackageKeysAndLibraryNamesNeverBecomeLabels(): void
    {
        $resolver = new CallerResolver(
            $this->packageManager(['bad key<script>' => ['path' => self::ROOT . '/vendor/acme/bad']]),
            self::GUARD . '/Classes',
        );
        $frame = static fn (string $file): array => [['file' => $file, 'class' => 'GuzzleHttp\Client', 'function' => 'request']];
        self::assertSame('acme/bad', $resolver->attribute($frame(self::ROOT . '/vendor/acme/bad/Classes/Api.php')));
        self::assertSame(CallerResolver::PROJECT, $resolver->attribute($frame(self::ROOT . '/vendor/<script>/x y/Api.php')));
    }

    private function resolver(): CallerResolver
    {
        $vendor = self::ROOT . '/vendor';

        return new CallerResolver(
            $this->packageManager(
                [
                    'core'          => ['path' => $vendor . '/typo3/cms-core', 'framework' => true],
                    'extbase'       => ['path' => $vendor . '/typo3/cms-extbase', 'framework' => true],
                    'news'          => ['path' => $vendor . '/georgringer/news'],
                    'shop'          => ['path' => $vendor . '/acme/shop'],
                    'queue'         => ['path' => $vendor . '/acme/queue'],
                    'nr_http_guard' => ['path' => self::GUARD],
                ],
            ),
            self::GUARD . '/Classes',
        );
    }
}
