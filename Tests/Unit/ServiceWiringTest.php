<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\RejectionException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use Netresearch\NrHttpGuard\Tests\Fixtures\ExtensionContainer;
use Netresearch\NrHttpGuard\Tests\Fixtures\ServiceOfAnotherExtension;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use TYPO3\CMS\Core\Http\RequestFactory;

/** The services as the container of TYPO3 builds them from the service files of this extension. */
final class ServiceWiringTest extends TestCase
{
    private ?ExtensionContainer $container = null;

    protected function tearDown(): void
    {
        $this->container?->restore();
    }

    public function testAnInvalidPolicyRefusesRequestsAndNotTheServicesThatNeedTheGuard(): void
    {
        $this->container = self::container(['mode' => 'invalid']);
        $service         = $this->service();
        $this->container->boot('http-guard:doctor');
        self::assertSame(3, $this->container->diagnostics()->doctor()->exitCode);
        foreach (self::requests($service) as $name => $request) {
            try {
                $request();
                self::fail($name . ' must not send with an invalid policy.');
            } catch (PolicyException $exception) {
                self::assertSame('configuration_invalid', $exception->reasonCode(), $name);
            }
        }
    }

    public function testTheSameServicesSendWithAValidPolicy(): void
    {
        $this->container = self::container(['mode' => 'disabled', 'endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]]);
        $service         = $this->service();
        $this->container->boot('scheduler:run');
        foreach (self::requests($service) as $name => $request) {
            self::assertSame(204, $request()->getStatusCode(), $name);
        }
    }

    /** An administrator can restrict the hosts of the bound clients with a setting of TYPO3. */
    public function testTheHostListOfTheCoreAppliesToTheBoundClientsOfTheContainer(): void
    {
        $this->container = new ExtensionContainer([
            'EXTCONF' => ['nr_http_guard' => ['endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()], 'resolver' => ['staticHosts' => ['erp.test' => ['10.23.5.12']]]]],
            'HTTP'    => ['allowed_hosts' => ['nr_http_guard' => ['other.example']]],
        ], static function (ContainerBuilder $container): void {
            $container->register(ServiceOfAnotherExtension::class)->setAutowired(true)->setPublic(true);
        });
        $service = $this->service();
        $this->container->boot('scheduler:run');
        $this->expectExceptionMessageMatches('/erp\.test/');
        $this->expectException(RejectionException::class);
        $service->endpointClients->forEndpoint('erp')->sendRequest(new Request('GET', 'https://erp.test/'));
    }

    /** An unguarded request factory behind the PSR-17 interface would send requests past the guard. */
    public function testAnUnguardedFactoryBehindThePsr17InterfaceStopsTheRegistration(): void
    {
        $this->container = new ExtensionContainer([], static function (ContainerBuilder $container): void {
            $container->register('project.request_factory', RequestFactory::class)->setAutowired(true);
            $container->setAlias(RequestFactoryInterface::class, 'project.request_factory')->setPublic(true);
        });
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('configuration_invalid');
        $this->container->boot('scheduler:run');
    }

    /** @param array<string,mixed> $policy */
    private static function container(array $policy): ExtensionContainer
    {
        $answer = static fn (callable $next): callable => static fn (): FulfilledPromise => new FulfilledPromise(new Response(204));

        return new ExtensionContainer(
            ['EXTCONF' => ['nr_http_guard' => $policy], 'HTTP' => ['handler' => ['project/answer' => $answer]]],
            static function (ContainerBuilder $container): void {
                $container->register(ServiceOfAnotherExtension::class)->setAutowired(true)->setPublic(true);
            },
        );
    }

    private function service(): ServiceOfAnotherExtension
    {
        $service = $this->container?->services->get(ServiceOfAnotherExtension::class);
        self::assertInstanceOf(ServiceOfAnotherExtension::class, $service);

        return $service;
    }

    /** @return array<string,callable():ResponseInterface> */
    private static function requests(ServiceOfAnotherExtension $service): array
    {
        return [
            'The request factory' => static fn (): ResponseInterface => $service->requestFactory->request('https://8.8.8.8/'),
            'A bound client'      => static fn (): ResponseInterface => $service->endpointClients->forEndpoint('erp')->sendRequest(new Request('GET', 'https://erp.test/')),
            'Public Fetch'        => static fn (): ResponseInterface => $service->publicFetch->fetch(new Uri('https://8.8.8.8/')),
        ];
    }
}
