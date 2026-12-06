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
        // In Configuration/Services.yaml an das Endpunktprofil "erp-orders" gebunden.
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
            // Die Policy hat die Anfrage abgelehnt, bevor eine Verbindung geöffnet wurde.
            // Den stabilen Ursachencode protokollieren; nie über einen anderen Client wiederholen.
            $this->logger->error('ERP request denied by outbound policy', ['reasonCode' => $exception->reasonCode()]);
            throw new RuntimeException('The ERP request was not permitted.', 1765000001, $exception);
        } catch (ClientExceptionInterface $exception) {
            // DNS-, Verbindungs-, TLS- oder Zeitüberschreitungsfehler, nachdem die Policy den Versuch erlaubt hat.
            throw new RuntimeException('The ERP system could not be reached.', 1765000002, $exception);
        }

        // PSR-18 gibt 4xx- und 5xx-Antworten zurück, statt eine Exception zu werfen.
        if ($response->getStatusCode() !== 201) {
            throw new RuntimeException('Unexpected ERP status ' . $response->getStatusCode(), 1765000003);
        }

        return (string) $response->getBody();
    }
}
