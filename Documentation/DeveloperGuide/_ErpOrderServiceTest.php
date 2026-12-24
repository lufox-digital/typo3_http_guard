<?php

declare(strict_types=1);

namespace Vendor\SitePackage\Tests\Unit\Service;

use GuzzleHttp\Psr7\Response;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Vendor\SitePackage\Service\ErpOrderService;

final class ErpOrderServiceTest extends TestCase
{
    #[Test]
    public function sendsTheOrderToTheConfiguredOrigin(): void
    {
        $client = new class implements ClientInterface {
            public ?RequestInterface $request = null;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->request = $request;

                return new Response(201, ['Content-Type' => 'application/json'], '{"id":42}');
            }
        };

        $result = (new ErpOrderService($client, new NullLogger()))->sendOrder(['sku' => 'A-1']);

        self::assertSame('{"id":42}', $result);
        self::assertSame('POST', $client->request?->getMethod());
        self::assertSame('https://erp.internal.example:8443/orders', (string) $client->request?->getUri());
    }

    #[Test]
    public function reportsAPolicyDenialWithoutFallback(): void
    {
        $denial = new class ('Outbound HTTP policy: endpoint_mismatch') extends RuntimeException implements OutboundPolicyExceptionInterface {
            public function reasonCode(): string
            {
                return 'endpoint_mismatch';
            }
        };
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willThrowException($denial);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(1765000001);

        (new ErpOrderService($client, new NullLogger()))->sendOrder(['sku' => 'A-1']);
    }
}
