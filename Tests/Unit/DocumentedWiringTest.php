<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Tests\Fixtures\ExtensionContainer;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\Yaml\Yaml;
use Vendor\SitePackage\Service\ErpOrderService;

/** The bound client as the developer guide shows it, in a site package with the class and the service file of the manual. */
final class DocumentedWiringTest extends TestCase
{
    private const MANUAL = __DIR__ . '/../../Documentation';

    /** The files of the site package and where the manual keeps them. */
    private const FILES = [
        'Classes/Service/ErpOrderService.php' => '/DeveloperGuide/_ErpOrderService.php',
        'Configuration/Services.yaml'         => '/DeveloperGuide/_Services.yaml',
    ];

    private const PROFILE = [
        'origin'       => 'https://erp.internal.example:8443',
        'allowedCidrs' => ['10.23.4.12/32'],
        'methods'      => ['POST'],
        'purpose'      => 'Order reconciliation with the internal ERP',
        'owner'        => 'ERP team',
    ];

    private static string $package;

    private ?ExtensionContainer $container = null;

    public static function setUpBeforeClass(): void
    {
        self::$package = sys_get_temp_dir() . '/nr-http-guard-' . bin2hex(random_bytes(8));
        foreach (self::FILES as $file => $source) {
            self::assertTrue(mkdir(dirname(self::$package . '/' . $file), 0o700, true));
            self::assertTrue(copy(self::MANUAL . $source, self::$package . '/' . $file));
        }
        require self::$package . '/Classes/Service/ErpOrderService.php';
    }

    public static function tearDownAfterClass(): void
    {
        foreach (array_keys(self::FILES) as $file) {
            // Delete exactly the copies that this test made below its own temporary directory; no part of the path is input.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            unlink(self::$package . '/' . $file);
        }
        foreach (['/Classes/Service', '/Classes', '/Configuration', ''] as $directory) {
            rmdir(self::$package . $directory);
        }
    }

    protected function tearDown(): void
    {
        $this->container?->restore();
    }

    public function testTheDocumentedServiceSends(): void
    {
        $service = $this->service(['mode' => 'disabled', 'endpoints' => ['erp-orders' => self::PROFILE]]);
        self::assertSame('{"id":42}', $service->sendOrder(['sku' => 'A-1']));
    }

    /**
     * TYPO3 creates a service for each page that needs it: only the request may fail, where the service can catch it.
     *
     * @param array<string,mixed> $policy
     */
    #[DataProvider('refusals')]
    public function testAPageStaysAliveWithoutTheProfileOrAValidPolicy(array $policy, string $reason, string $message): void
    {
        $service = $this->service($policy, 'http-guard:doctor');
        $refusal = null;
        try {
            $service->sendOrder(['sku' => 'A-1']);
        } catch (RuntimeException $exception) {
            self::assertSame('The ERP request was not permitted.', $exception->getMessage());
            $refusal = $exception->getPrevious();
        }
        self::assertInstanceOf(PolicyException::class, $refusal);
        self::assertSame($reason, $refusal->reasonCode());
        self::assertStringContainsString($message, $refusal->getMessage());
    }

    /** @return iterable<string,array{array<string,mixed>,string,string}> */
    public static function refusals(): iterable
    {
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            yield 'missing profile in mode ' . $mode => [['mode' => $mode], 'grant_invalid', 'The policy has no endpoint profile erp-orders.'];
        }
        yield 'expired profile' => [['endpoints' => ['erp-orders' => ['expiresAt' => '2026-12-24T12:00:00Z'] + self::PROFILE]], 'grant_invalid', 'The endpoint profile erp-orders has expired.'];
        yield 'invalid policy' => [['mode' => 'on'], 'configuration_invalid', 'mode must be enforce, observe or disabled'];
    }

    /** The German guide prints the files with translated comments. */
    public function testTheGermanGuideShowsTheSameCode(): void
    {
        $page = (string) file_get_contents(self::MANUAL . '/Localization.de_DE/DeveloperGuide/Index.rst');
        foreach (self::FILES as $file => $source) {
            self::assertSame(1, preg_match('/^    :caption: ' . preg_quote($file, '/') . '.*\n\n((?:(?: {4}.*)?\n)+)/m', $page, $block), $file);
            $code = array_map(static fn (string $text): mixed => str_ends_with($file, '.php') ? self::tokens($text) : Yaml::parse($text), [
                (string) file_get_contents(self::MANUAL . $source),
                (string) preg_replace('/^ {4}/m', '', $block[1]),
            ]);
            self::assertSame($code[0], $code[1], $file);
        }
    }

    /** @return list<string> */
    private static function tokens(string $code): array
    {
        return array_column(array_values(array_filter(PhpToken::tokenize($code), static fn (PhpToken $token): bool => !$token->isIgnorable())), 'text');
    }

    /** @param array<string,mixed> $policy */
    private function service(array $policy, string $command = 'scheduler:run'): ErpOrderService
    {
        $answer          = static fn (callable $next): callable => static fn (): FulfilledPromise => new FulfilledPromise(new Response(201, [], '{"id":42}'));
        $this->container = (new ExtensionContainer(
            ['EXTCONF' => ['nr_http_guard' => $policy], 'HTTP' => ['handler' => ['project/answer' => $answer]]],
            static function (ContainerBuilder $container): void {
                $container->register(LoggerInterface::class, NullLogger::class);
                (new YamlFileLoader($container, new FileLocator(self::$package . '/Configuration')))->load('Services.yaml');
                $container->getDefinition(ErpOrderService::class)->setPublic(true);
            },
        ))->boot($command);
        $service = $this->container->services->get(ErpOrderService::class);
        self::assertInstanceOf(ErpOrderService::class, $service);

        return $service;
    }
}
