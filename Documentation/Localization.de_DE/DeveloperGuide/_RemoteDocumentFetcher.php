<?php

declare(strict_types=1);

namespace Vendor\SitePackage\Service;

use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Netresearch\HttpGuard\PublicFetchClientInterface;
use Netresearch\HttpGuard\TargetNormalizer;
use RuntimeException;

final readonly class RemoteDocumentFetcher
{
    private const MAX_BYTES = 2_097_152;

    public function __construct(private PublicFetchClientInterface $publicFetch) {}

    /** Ruft ein öffentliches Dokument von einer URL ab, die eine Redakteurin oder ein Import geliefert hat. */
    public function fetch(string $untrustedUrl): string
    {
        try {
            // Zuerst den unveränderten String prüfen: Ein PSR-7-URI-Objekt kann ein
            // leeres Fragment bereits verworfen oder die Eingabe neu kodiert haben.
            (new TargetNormalizer())->assertRawUri($untrustedUrl);
            $response = $this->publicFetch->fetch(new Uri($untrustedUrl));
        } catch (OutboundPolicyExceptionInterface $exception) {
            // Zum Beispiel invalid_target, address_forbidden oder redirect_forbidden.
            throw new InvalidArgumentException('This URL cannot be fetched: ' . $exception->reasonCode(), 1765000011, $exception);
        }

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Unexpected status ' . $response->getStatusCode(), 1765000012);
        }
        // HTTP Guard begrenzt die Größe der Antwort nicht. Die Übertragung ist hier
        // abgeschlossen; diese Prüfung deshalb mit einem endlichen HTTP-Timeout kombinieren.
        $size = $response->getBody()->getSize();
        if ($size === null || $size > self::MAX_BYTES) {
            throw new RuntimeException('The document is too large.', 1765000013);
        }

        return (string) $response->getBody();
    }
}
