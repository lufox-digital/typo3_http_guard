<?php

declare(strict_types=1);

namespace Vendor\SitePackage\Service;

use GuzzleHttp\Exception\GuzzleException;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use RuntimeException;
use TYPO3\CMS\Core\Http\RequestFactory;

final readonly class PublicApiClient
{
    public function __construct(private RequestFactory $requestFactory) {}

    public function fetchStatus(): string
    {
        try {
            // Ein gewöhnlicher RequestFactory-Aufruf: automatisch geschützt, nur öffentliche Ziele.
            $response = $this->requestFactory->request(
                'https://api.example.org/v1/status',
                'GET',
                ['timeout' => 10, 'connect_timeout' => 3, 'http_errors' => false],
            );
        } catch (OutboundPolicyExceptionInterface $exception) {
            // Die Ablehnung durch die Policy zuerst fangen: Sie ist keine GuzzleException.
            throw new RuntimeException('Request denied: ' . $exception->reasonCode(), 1765000021, $exception);
        } catch (GuzzleException $exception) {
            // DNS-, Verbindungs-, TLS- oder Zeitüberschreitungsfehler.
            throw new RuntimeException('The status API could not be reached.', 1765000022, $exception);
        }

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Unexpected status ' . $response->getStatusCode(), 1765000023);
        }

        return (string) $response->getBody();
    }
}
