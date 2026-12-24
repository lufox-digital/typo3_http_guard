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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Vendor\SitePackage\Service\ErpClient;

/** The bound client as the manual shows it: the class and the service file are the ones of the manual. */
final class DocumentedWiringTest extends TestCase
{
    private const PROFILE = [
        'origin'       => 'https://erp.internal.example:8443',
        'allowedCidrs' => ['10.23.4.12/32'],
        'methods'      => ['POST'],
        'purpose'      => 'Order reconciliation with the internal ERP',
        'owner'        => 'ERP team',
    ];

    private ?ExtensionContainer $container = null;

    protected function tearDown(): void
    {
        $this->container?->restore();
    }

    public function testTheDocumentedClientSends(): void
    {
        $client = $this->client(['mode' => 'disabled', 'endpoints' => ['erp-orders' => self::PROFILE]]);
        self::assertSame(204, $client->sendOrder(['id' => 1])->getStatusCode());
    }

    /** TYPO3 creates a service for each page that needs it: only the request may fail, where the service can catch it. */
    #[DataProvider('refusals')]
    public function testAPageStaysAliveWithoutTheProfileOrAValidPolicy(array $policy, string $reason, string $message): void
    {
        $client = $this->client($policy, 'http-guard:doctor');
        try {
            $client->sendOrder(['id' => 1]);
            self::fail('The request has to be refused.');
        } catch (PolicyException $exception) {
            self::assertSame($reason, $exception->reasonCode());
            self::assertStringContainsString($message, $exception->getMessage());
        }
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

    public function testBothLanguagesShowTheSameFiles(): void
    {
        foreach (['_ErpClient.php', '_Services.yaml'] as $file) {
            self::assertFileEquals(self::manual() . '/Api/' . $file, self::manual() . '/Localization.de_DE/Api/' . $file);
        }
    }

    /** @param array<string,mixed> $policy */
    private function client(array $policy, string $command = 'scheduler:run'): ErpClient
    {
        require_once self::manual() . '/Api/_ErpClient.php';
        $answer          = static fn (callable $next): callable => static fn (): FulfilledPromise => new FulfilledPromise(new Response(204));
        $this->container = (new ExtensionContainer(
            ['EXTCONF' => ['nr_http_guard' => $policy], 'HTTP' => ['handler' => ['project/answer' => $answer]]],
            static function (ContainerBuilder $container): void {
                (new YamlFileLoader($container, new FileLocator(self::manual() . '/Api')))->load('_Services.yaml');
                $container->getDefinition(ErpClient::class)->setPublic(true);
            },
        ))->boot($command);
        $client = $this->container->services->get(ErpClient::class);
        self::assertInstanceOf(ErpClient::class, $client);

        return $client;
    }

    private static function manual(): string
    {
        return dirname(__DIR__, 2) . '/Documentation';
    }
}
