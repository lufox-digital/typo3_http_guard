<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use WeakMap;

final class PolicyRegistry
{
    /**
     * @var WeakMap<RequestPolicyContext,array{scope:ClientScope,grant:?EndpointGrant,profile:?EndpointProfile}>
     */
    private WeakMap $contexts;

    public function __construct(private readonly GuardConfig $config, private readonly ClockInterface $clock)
    {
        $this->contexts    = new WeakMap();
        $this->scopeIssuer = Closure::bind(static fn (): ClientScope => new ClientScope(), null, ClientScope::class);
        $this->grantIssuer = Closure::bind(static fn (): EndpointGrant => new EndpointGrant(), null, EndpointGrant::class);
    }

    public function configuration(): GuardConfig
    {
        return $this->config;
    }

    public function newContext(?string $endpointId = null): RequestPolicyContext
    {
        $profile = null;
        if ($endpointId !== null) {
            $entry = $this->config->data['endpoints'][$endpointId] ?? null;
            if ($entry === null) {
                $name = preg_match(GuardConfig::PROFILE_ID, $endpointId) === 1 ? $endpointId : 'with the requested ID';
                throw new PolicyException('grant_invalid', 'The policy has no endpoint profile ' . $name . '.');
            }
            $profile = new EndpointProfile(
                $endpointId,
                $entry['origin'],
                $entry['allowedCidrs'],
                $entry['methods'],
                $entry['redirects'],
                $entry['allowLoopback'],
                $entry['purpose'],
                $entry['owner'],
                $entry['reviewAfter'] === null ? null : new DateTimeImmutable($entry['reviewAfter'], new DateTimeZone('UTC')),
                $entry['expiresAt'] === null ? null : new DateTimeImmutable($entry['expiresAt']),
            );
        }
        $scope                    = ($this->scopeIssuer)();
        $grant                    = $profile instanceof EndpointProfile ? ($this->grantIssuer)() : null;
        $context                  = new RequestPolicyContext($this->config->mode, $this->config->revision, $scope, $grant);
        $this->contexts[$context] = ['scope' => $scope, 'grant' => $grant, 'profile' => $profile];

        return $context;
    }

    public function validateContext(RequestPolicyContext $context): ?EndpointProfile
    {
        if (!$this->issued($context)) {
            throw new PolicyException('grant_invalid');
        }
        $profile = $this->contexts[$context]['profile'];
        if ($profile !== null && $profile->expiresAt !== null && $this->clock->now() >= $profile->expiresAt) {
            throw new PolicyException('grant_invalid', 'The endpoint profile ' . $profile->id . ' has expired.');
        }

        return $profile;
    }

    /**
     * The profile of a context from this registry, also when it has expired. It tells whose request a report is
     * about and permits nothing.
     */
    public function issuedProfile(RequestPolicyContext $context): ?EndpointProfile
    {
        return $this->issued($context) ? $this->contexts[$context]['profile'] : null;
    }

    private function issued(RequestPolicyContext $context): bool
    {
        return isset($this->contexts[$context])
            && $context->policyRevision === $this->config->revision
            && $context->mode === $this->config->mode
            && $this->contexts[$context]['scope'] === $context->clientScope
            && $this->contexts[$context]['grant'] === $context->endpointGrant;
    }
    /**
     * @var Closure():ClientScope
     */
    private readonly Closure $scopeIssuer;
    /**
     * @var Closure():EndpointGrant
     */
    private readonly Closure $grantIssuer;
}
