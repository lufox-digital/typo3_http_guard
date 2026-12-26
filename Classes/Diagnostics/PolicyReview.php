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

    /** @return array{overdueEndpointReviews: list<string>, overdueConnectionReviews: list<string>, tlsVerificationPolicyNotRequired: bool, expiredEndpoints: list<string>, expiredConnections: list<string>, expiringEndpoints: list<string>, expiringConnections: list<string>, ineffectiveEndpoints: list<string>, ineffectiveConnections: list<string>} */
    public function warnings(): array
    {
        $endpoints   = $this->config->data['endpoints'];
        $connections = $this->config->connections;
        $origins     = array_map($this->hostOf(...), $endpoints);
        $targets     = array_map(static fn (array $connection): string => $connection['host'], $connections);

        [$overdueEndpoints, $expiredEndpoints, $expiringEndpoints, $ineffectiveEndpoints]         = $this->review('endpoints', $endpoints, 'origin', $origins);
        [$overdueConnections, $expiredConnections, $expiringConnections, $ineffectiveConnections] = $this->review('connections', $connections, 'target', $targets);

        return [
            'overdueEndpointReviews'           => $overdueEndpoints,
            'overdueConnectionReviews'         => $overdueConnections,
            'tlsVerificationPolicyNotRequired' => $this->config->data['tls']['requireVerification'] === false,
            'expiredEndpoints'                 => $expiredEndpoints,
            'expiredConnections'               => $expiredConnections,
            'expiringEndpoints'                => $expiringEndpoints,
            'expiringConnections'              => $expiringConnections,
            'ineffectiveEndpoints'             => $ineffectiveEndpoints,
            'ineffectiveConnections'           => $ineffectiveConnections,
        ];
    }

    /**
     * The profiles of one kind: those with an overdue review, the expired ones, the ones that soon will be, and the
     * settings without effect.
     *
     * @param array<string,array{allowedCidrs: list<string>, reviewAfter: ?string, expiresAt: ?string, ...}> $profiles
     * @param string                                                                                         $option   the option that names the host
     * @param array<string,string>                                                                           $hosts    the host of each profile, a name or an address
     *
     * @return array{list<string>, list<string>, list<string>, list<string>}
     */
    private function review(string $section, array $profiles, string $option, array $hosts): array
    {
        $overdue = $expired = $expiring = $ineffective = [];
        $notice  = $this->now->modify('+' . self::EXPIRY_NOTICE_DAYS . ' days');
        foreach ($profiles as $id => $profile) {
            $review = $profile['reviewAfter'] === null ? null : new DateTimeImmutable($profile['reviewAfter'] . ' +1 day', new DateTimeZone('UTC'));
            $end    = $profile['expiresAt'] === null ? null : new DateTimeImmutable($profile['expiresAt']);
            if ($review instanceof DateTimeImmutable && $review <= $this->now) {
                $overdue[] = $id;
            }
            if ($end instanceof DateTimeImmutable && $end <= $this->now) {
                $expired[] = $id;
            } elseif ($end instanceof DateTimeImmutable && $end <= $notice) {
                $expiring[] = $id;
            }
            $path   = $section . '.' . $id;
            $reason = $this->withoutEffect($path, $profile['allowedCidrs'], $option, $hosts[$id]);
            if ($reason !== null) {
                $ineffective[] = $reason;
            }
            if ($review instanceof DateTimeImmutable && $end instanceof DateTimeImmutable && $review >= $end) {
                $ineffective[] = $path . '.reviewAfter is too late: the profile expires before the warning about the review';
            }
        }

        return [$overdue, $expired, $expiring, $ineffective];
    }

    /** @param array{origin: string, ...} $endpoint */
    private function hostOf(array $endpoint): string
    {
        $target = (new TargetNormalizer())->normalize(new Request('GET', $endpoint['origin']));

        return $target->literalIp ?? $target->host;
    }

    /**
     * Why no request or connection of a profile can pass, as far as the policy alone shows it: a name that only DNS
     * resolves may have any address.
     *
     * @param list<string> $allowedCidrs
     */
    private function withoutEffect(string $path, array $allowedCidrs, string $option, string $host): ?string
    {
        $allowed = $this->networks($allowedCidrs);
        if (array_filter($allowed, fn (Cidr $network): bool => !$this->isRefused($network)) === []) {
            return $path . '.allowedCidrs contains only networks that deniedCidrs or HTTP Guard itself refuses';
        }
        $literal   = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $addresses = $literal ? [$host] : $this->config->data['resolver']['staticHosts'][$host] ?? [];
        // One address that does not pass refuses the target, whatever the others are.
        foreach ($addresses as $address) {
            $network = Cidr::parse($address . (str_contains($address, ':') ? '/128' : '/32'));
            if ($this->isRefused($network)) {
                return $path . '.' . $option . ' leads to an address that deniedCidrs or HTTP Guard itself refuses';
            }
            if (array_filter($allowed, static fn (Cidr $other): bool => $other->containsNetwork($network)) === []) {
                return $path . '.allowedCidrs does not contain ' . ($literal ? 'the address in ' . $option : 'every address that resolver.staticHosts names for the host in ' . $option);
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
