<?php

declare(strict_types=1);

namespace Vendor\SitePackage\Service;

use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

final readonly class ErpOrderService
{
    public function __construct(
        // Bound to the endpoint profile "erp-orders" in Configuration/Services.yaml.
        private ClientInterface $erpClient,
        private LoggerInterface $logger,
    ) {}

    /** @param array<string, mixed> $order */
    public function sendOrder(array $order): string
    {
        $request = new Request(
            'POST',
            'https://erp.internal.example:8443/orders',
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            json_encode($order, JSON_THROW_ON_ERROR),
        );

        try {
            $response = $this->erpClient->sendRequest($request);
        } catch (OutboundPolicyExceptionInterface $exception) {
            // The policy denied the request. This includes a host name that the
            // guard could not resolve ("resolution_unverified").
            // Log the stable reason code; never retry through another client.
            $this->logger->error('ERP request denied by outbound policy', ['reasonCode' => $exception->reasonCode()]);
            throw new RuntimeException('The ERP request was not permitted.', 1765000001, $exception);
        } catch (ClientExceptionInterface $exception) {
            // Connection, TLS or timeout error after the policy allowed the attempt.
            throw new RuntimeException('The ERP system could not be reached.', 1765000002, $exception);
        }

        // PSR-18 returns 4xx and 5xx responses instead of throwing.
        if ($response->getStatusCode() !== 201) {
            throw new RuntimeException('Unexpected ERP status ' . $response->getStatusCode(), 1765000003);
        }

        return (string) $response->getBody();
    }
}
