<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Diagnostics;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\Cidr;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\TargetNormalizer;

/**
 * What an administrator should look at in a valid policy: profiles that have expired or soon will, overdue
 * reviews, and settings that contradict each other. The texts name options, never their values.
 *
 * @internal
 *
 * @phpstan-import-type EndpointConfiguration from GuardConfig
 */
final readonly class PolicyReview
{
    /** So many days before a profile expires, the warning about it starts. */
    public const EXPIRY_NOTICE_DAYS = 30;

    /** @var list<Cidr> */
    private array $denied;

    public function __construct(
        private GuardConfig $config,
        private AddressClassifier $classifier,
        private DateTimeImmutable $now,
    ) {
        $this->denied = $this->networks($config->data['deniedCidrs']);
    }

    /** @return array{overdueEndpointReviews: list<string>, tlsVerificationPolicyNotRequired: bool, expiredEndpoints: list<string>, expiringEndpoints: list<string>, ineffectiveEndpoints: list<string>} */
    public function warnings(): array
    {
        $overdue = $expired = $expiring = $ineffective = [];
        $notice  = $this->now->modify('+' . self::EXPIRY_NOTICE_DAYS . ' days');
        foreach ($this->config->data['endpoints'] as $id => $endpoint) {
            $review = $endpoint['reviewAfter'] === null ? null : new DateTimeImmutable($endpoint['reviewAfter'] . ' +1 day', new DateTimeZone('UTC'));
            $end    = $endpoint['expiresAt'] === null ? null : new DateTimeImmutable($endpoint['expiresAt']);
            if ($review instanceof DateTimeImmutable && $review <= $this->now) {
                $overdue[] = $id;
            }
            if ($end instanceof DateTimeImmutable && $end <= $this->now) {
                $expired[] = $id;
            } elseif ($end instanceof DateTimeImmutable && $end <= $notice) {
                $expiring[] = $id;
            }
            $reason = $this->withoutEffect('endpoints.' . $id, $endpoint);
            if ($reason !== null) {
                $ineffective[] = $reason;
            }
            if ($review instanceof DateTimeImmutable && $end instanceof DateTimeImmutable && $review >= $end) {
                $ineffective[] = 'endpoints.' . $id . '.reviewAfter is too late: the profile expires before the warning about the review';
            }
        }

        return [
            'overdueEndpointReviews'           => $overdue,
            'tlsVerificationPolicyNotRequired' => $this->config->data['tls']['requireVerification'] === false,
            'expiredEndpoints'                 => $expired,
            'expiringEndpoints'                => $expiring,
            'ineffectiveEndpoints'             => $ineffective,
        ];
    }

    /**
     * Why no request of a profile can pass, as far as the policy alone shows it: a name that only DNS resolves may
     * have any address.
     *
     * @param EndpointConfiguration $endpoint
     */
    private function withoutEffect(string $path, array $endpoint): ?string
    {
        $allowed = $this->networks($endpoint['allowedCidrs']);
        if (array_filter($allowed, fn (Cidr $network): bool => !$this->isRefused($network)) === []) {
            return $path . '.allowedCidrs contains only networks that deniedCidrs or HTTP Guard itself refuses';
        }
        $target    = (new TargetNormalizer())->normalize(new Request('GET', $endpoint['origin']));
        $addresses = $target->literalIp !== null ? [$target->literalIp] : $this->config->data['resolver']['staticHosts'][$target->host] ?? [];
        // One address that does not pass refuses the request, whatever the others are.
        foreach ($addresses as $address) {
            $network = Cidr::parse($address . (str_contains($address, ':') ? '/128' : '/32'));
            if ($this->isRefused($network)) {
                return $path . '.origin leads to an address that deniedCidrs or HTTP Guard itself refuses';
            }
            if (array_filter($allowed, static fn (Cidr $other): bool => $other->containsNetwork($network)) === []) {
                return $path . '.allowedCidrs does not contain ' . ($target->literalIp !== null ? 'the address in origin' : 'every address that resolver.staticHosts names for the host in origin');
            }
        }

        return null;
    }

    /** Whether a profile can reach no address of a network, although it names the network. */
    private function isRefused(Cidr $network): bool
    {
        foreach ($this->denied as $denied) {
            if ($denied->containsNetwork($network)) {
                return true;
            }
        }
        // The own rules refuse single addresses inside of permitted networks, such as metadata services, and whole
        // networks: only then both ends of the network are refused.
        $last = $network->network | ~Cidr::networkBits(str_repeat(chr(255), strlen($network->network)), $network->prefix);

        return $this->classifier->classify((string) inet_ntop($network->network))->hardDenied
            && $this->classifier->classify((string) inet_ntop($last))->hardDenied;
    }

    /**
     * @param list<string> $networks
     *
     * @return list<Cidr>
     */
    private function networks(array $networks): array
    {
        return array_map(static fn (string $network): Cidr => Cidr::parse($network), $networks);
    }
}
