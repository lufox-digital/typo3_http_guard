<?php

declare(strict_types=1);

namespace Vendor\SitePackage\Tests\Functional;

use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\EndpointClientFactoryInterface;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class OutboundPolicyTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard', 'vendor/site-package'];

    protected array $configurationToUseInTestInstance = [
        'EXTCONF' => [
            'nr_http_guard' => [
                'resolver' => ['staticHosts' => ['erp.internal.example' => ['10.23.4.12']]],
                'endpoints' => [
                    'erp-orders' => [
                        'origin' => 'https://erp.internal.example:8443',
                        'allowedCidrs' => ['10.23.4.12/32'],
                        'methods' => ['GET', 'POST'],
                        'purpose' => 'ERP order reconciliation',
                        'owner' => 'Integration platform team',
                    ],
                ],
            ],
        ],
    ];

    #[Test]
    public function ordinaryRequestsCannotReachTheInternalEndpoint(): void
    {
        try {
            $this->get(RequestFactory::class)->request('https://erp.internal.example:8443/orders');
            self::fail('The request must be denied before a connection is opened.');
        } catch (OutboundPolicyExceptionInterface $exception) {
            self::assertSame('address_forbidden', $exception->reasonCode());
        }
    }

    #[Test]
    public function theContainerProvidesABoundClient(): void
    {
        $client = $this->get(EndpointClientFactoryInterface::class)->forEndpoint('erp-orders');

        self::assertInstanceOf(ClientInterface::class, $client);
    }

    #[Test]
    public function anUnknownProfileIsRejected(): void
    {
        try {
            $this->get(EndpointClientFactoryInterface::class)->forEndpoint('does-not-exist');
            self::fail('An unknown profile ID must be rejected.');
        } catch (OutboundPolicyExceptionInterface $exception) {
            self::assertSame('grant_invalid', $exception->reasonCode());
        }
    }

    #[Test]
    public function theServiceConfigurationUsesTheProfile(): void
    {
        // The profile does not list DELETE, so the bound client denies the request.
        // A misspelled profile ID in Services.yaml ends with grant_invalid instead.
        try {
            $this->get('vendor.site_package.erp_client')
                ->sendRequest(new Request('DELETE', 'https://erp.internal.example:8443/orders'));
            self::fail('The bound client must deny the method.');
        } catch (OutboundPolicyExceptionInterface $exception) {
            self::assertSame('endpoint_mismatch', $exception->reasonCode());
        }
    }
}
