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

/** @internal */
final class PolicyRegistry
{
    /**
     * @var WeakMap<RequestPolicyContext,array{scope:ClientScope,grant:?EndpointGrant,profile:?EndpointProfile}>
     */
    private WeakMap $contexts;

    /**
     * @var WeakMap<ConnectionPolicyContext,array{scope:ClientScope,grant:EndpointGrant,profile:ConnectionProfile}>
     */
    private WeakMap $connectionContexts;

    public function __construct(private readonly GuardConfig $config, private readonly ClockInterface $clock)
    {
        $this->contexts           = new WeakMap();
        $this->connectionContexts = new WeakMap();
        $this->scopeIssuer        = Closure::bind(static fn (): ClientScope => new ClientScope(), null, ClientScope::class);
        $this->grantIssuer        = Closure::bind(static fn (): EndpointGrant => new EndpointGrant(), null, EndpointGrant::class);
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
                throw new PolicyException('grant_invalid', 'The policy has no endpoint profile ' . $this->name($endpointId) . '.');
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
     * Issues the context of one bound non-HTTP connection. Only a configured connection profile
     * yields a context: there is no context for an unbound destination and none for an HTTP endpoint.
     */
    public function newConnectionContext(string $connectionId): ConnectionPolicyContext
    {
        $entry = $this->config->connections[$connectionId] ?? null;
        if ($entry === null) {
            throw new PolicyException('grant_invalid', 'The policy has no connection profile ' . $this->name($connectionId) . '.');
        }
        $profile = new ConnectionProfile(
            $connectionId,
            $entry['scheme'],
            $entry['host'],
            $entry['port'],
            $entry['allowedCidrs'],
            $entry['allowLoopback'],
            $entry['hostPublicKeys'],
            $entry['caFile'],
            $entry['purpose'],
            $entry['owner'],
            $entry['reviewAfter'] === null ? null : new DateTimeImmutable($entry['reviewAfter'], new DateTimeZone('UTC')),
            $entry['expiresAt'] === null ? null : new DateTimeImmutable($entry['expiresAt']),
            $entry['dataPorts'],
        );
        $scope                              = ($this->scopeIssuer)();
        $grant                              = ($this->grantIssuer)();
        $context                            = new ConnectionPolicyContext($this->config->mode, $this->config->revision, $scope, $grant);
        $this->connectionContexts[$context] = ['scope' => $scope, 'grant' => $grant, 'profile' => $profile];

        return $context;
    }

    public function validateConnectionContext(ConnectionPolicyContext $context): ConnectionProfile
    {
        if (!isset($this->connectionContexts[$context]) || $context->policyRevision !== $this->config->revision || $context->mode !== $this->config->mode) {
            throw new PolicyException('grant_invalid');
        }
        $owned = $this->connectionContexts[$context];
        if ($owned['scope'] !== $context->clientScope || $owned['grant'] !== $context->connectionGrant) {
            throw new PolicyException('grant_invalid');
        }
        $profile = $owned['profile'];
        if ($profile->expiresAt !== null && $this->clock->now() >= $profile->expiresAt) {
            throw new PolicyException('grant_invalid', 'The connection profile ' . $profile->id . ' has expired.');
        }

        return $profile;
    }

    /** The profile a context was issued for, without validating the grant. For reporting only. */
    public function issuedConnectionProfile(ConnectionPolicyContext $context): ?ConnectionProfile
    {
        return isset($this->connectionContexts[$context]) ? $this->connectionContexts[$context]['profile'] : null;
    }

    /** A requested ID that does not look like one could hold a value: it is not repeated. */
    private function name(string $profileId): string
    {
        return preg_match(GuardConfig::PROFILE_ID, $profileId) === 1 ? $profileId : 'with the requested ID';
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
