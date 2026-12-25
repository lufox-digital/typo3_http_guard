<?php

declare(strict_types=1);

namespace Vendor\SitePackage\Service;

use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Netresearch\HttpGuard\PublicFetchClientInterface;
use Netresearch\HttpGuard\TargetNormalizer;
use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

final readonly class RemoteDocumentFetcher
{
    private const MAX_BYTES = 2_097_152;

    public function __construct(private PublicFetchClientInterface $publicFetch) {}

    /** Fetches a public document from a URL that an editor or an import supplied. */
    public function fetch(string $untrustedUrl): string
    {
        try {
            // Check the unchanged string first: a PSR-7 URI object may already
            // have dropped an empty fragment or re-encoded the input.
            (new TargetNormalizer())->assertRawUri($untrustedUrl);
            $response = $this->publicFetch->fetch(new Uri($untrustedUrl));
        } catch (OutboundPolicyExceptionInterface $exception) {
            // For example invalid_target, address_forbidden or redirect_forbidden.
            throw new InvalidArgumentException('This URL cannot be fetched: ' . $exception->reasonCode(), 1765000011, $exception);
        } catch (ClientExceptionInterface $exception) {
            // Connection, TLS or timeout error after the policy allowed the attempt.
            throw new RuntimeException('The document could not be retrieved.', 1765000014, $exception);
        }

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Unexpected status ' . $response->getStatusCode(), 1765000012);
        }
        // HTTP Guard does not limit the response size. The transfer is complete
        // at this point, so combine this check with a finite HTTP timeout.
        $size = $response->getBody()->getSize();
        if ($size === null || $size > self::MAX_BYTES) {
            throw new RuntimeException('The document is too large.', 1765000013);
        }

        return (string) $response->getBody();
    }
}
