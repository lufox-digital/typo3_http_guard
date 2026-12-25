<?php

declare(strict_types=1);

namespace Vendor\SitePackage\Service;

use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Netresearch\HttpGuard\PublicFetchClientInterface;
use Netresearch\HttpGuard\PublicFetchLimitException;
use Netresearch\HttpGuard\PublicFetchLimits;
use Netresearch\HttpGuard\TargetNormalizer;
use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

final readonly class RemoteDocumentFetcher
{
    public function __construct(private PublicFetchClientInterface $publicFetch) {}

    /** Fetches a public document from a URL that an editor or an import supplied. */
    public function fetch(string $untrustedUrl): string
    {
        try {
            // Check the string before Guzzle parses it: a PSR-7 URI object may
            // already have re-encoded the input. No client sends the fragment.
            $url = TargetNormalizer::withoutFragment($untrustedUrl);
            (new TargetNormalizer())->assertRawUri($url);
            // The transfer stops at 2 MiB after decompression or after 10 seconds.
            $response = $this->publicFetch->fetch(new Uri($url), limits: new PublicFetchLimits(maxBytes: 2_097_152, seconds: 10));
        } catch (OutboundPolicyExceptionInterface $exception) {
            // For example invalid_target, address_forbidden, redirect_forbidden
            // or, for a host name without an address, resolution_unverified.
            throw new InvalidArgumentException('This URL cannot be fetched: ' . $exception->reasonCode(), 1765000011, $exception);
        } catch (PublicFetchLimitException $exception) {
            throw new RuntimeException('The document is too large or takes too long.', 1765000013, $exception);
        } catch (ClientExceptionInterface $exception) {
            // Connection, TLS or timeout error after the policy allowed the attempt.
            throw new RuntimeException('The document could not be retrieved.', 1765000014, $exception);
        }

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Unexpected status ' . $response->getStatusCode(), 1765000012);
        }

        return (string) $response->getBody();
    }
}
