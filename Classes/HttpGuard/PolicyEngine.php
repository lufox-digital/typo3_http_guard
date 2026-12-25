<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use DateTimeInterface;
use Throwable;
use WeakMap;

final class PolicyEngine implements OutboundPolicyEvaluatorInterface
{
    /**
     * @var WeakMap<ConnectionPlan,RequestPolicyContext>
     */
    private WeakMap $plans;

    /**
     * @var WeakMap<PinnedConnectionPlan,ConnectionPolicyContext>
     */
    private WeakMap $connectionPlans;

    public function __construct(
        private readonly TargetNormalizer $normalizer,
        private readonly AddressClassifier $classifier,
        private readonly ResolverInterface $resolver,
        private readonly PolicyRegistry $registry,
        private readonly ClockInterface $clock,
        private readonly DecisionReporterInterface $reporter,
    ) {
        $this->plans           = new WeakMap();
        $this->connectionPlans = new WeakMap();
    }

    /**
     * What a log writer records at this moment, see LogWriterAwareReporterInterface::writing(). Whoever decides about a request later than
     * it starts takes this list at the start.
     *
     * @return array<string,true>
     */
    public function writing(): array
    {
        return $this->reporter instanceof LogWriterAwareReporterInterface ? $this->reporter->writing() : [];
    }

    /**
     * @param 'v4'|'v6'|null          $addressFamily the family that the request option "force_ip_resolve" chooses
     * @param array<string,true>|null $writing       the list of writing() at the start of the request
     */
    public function plan(
        \Psr\Http\Message\RequestInterface $request,
        RequestPolicyContext $context,
        ?string $addressFamily = null,
        ?array $writing = null,
    ): ConnectionPlan {
        $target   = null;
        $metadata = ['source' => 'none', 'class' => 'unknown'];
        try {
            $plan = $this->buildPlan($request, $context, $target, $metadata, $addressFamily);
            $this->reportDiagnostic($context, 'allow', null, $target, $metadata['source'], $metadata['class'], $writing);

            return $plan;
        } catch (PolicyException $e) {
            $this->reportDiagnostic(
                $context,
                'deny',
                $e->reasonCode(),
                $target,
                $metadata['source'],
                $metadata['class'],
                $writing,
            );
            throw $e;
        }
    }

    /** @param 'v4'|'v6'|null $addressFamily the family that the request option "force_ip_resolve" chooses */
    public function evaluate(
        \Psr\Http\Message\RequestInterface $request,
        RequestPolicyContext $context,
        ?string $addressFamily = null,
    ): PolicyDecision {
        $target   = null;
        $metadata = ['source' => 'none', 'class' => 'unknown'];
        try {
            $plan = $this->buildPlan($request, $context, $target, $metadata, $addressFamily);
            $this->reportDiagnostic($context, 'allow', null, $target, $metadata['source'], $metadata['class']);

            return new PolicyDecision($context->mode, 'allow', null, $plan->profileId, $context->policyRevision);
        } catch (PolicyException $e) {
            $decision = $context->mode === 'observe' ? 'would_deny' : 'deny';
            if (in_array($e->reasonCode(), ['resolution_unverified', 'transport_unsupported'], true)) {
                $decision = 'unverifiable';
            }
            $this->reportDiagnostic(
                $context,
                $decision,
                $e->reasonCode(),
                $target,
                $metadata['source'],
                $metadata['class'],
            );

            return new PolicyDecision(
                $context->mode,
                $decision,
                $e->reasonCode(),
                $this->profileId($context),
                $context->policyRevision,
            );
        }
    }

    public function assertCurrent(ConnectionPlan $plan, RequestPolicyContext $context): void
    {
        if (!isset($this->plans[$plan]) || $this->plans[$plan] !== $context || $plan->policyRevision !== $context->policyRevision) {
            throw new PolicyException('grant_invalid');
        }
        $this->registry->validateContext($context);
    }

    public function hostAllowed(string $host, RequestPolicyContext $context): bool
    {
        try {
            $profile   = $this->registry->validateContext($context);
            $canonical = TargetNormalizer::host($host);
            if ($profile instanceof EndpointProfile) {
                $origin = new \GuzzleHttp\Psr7\Uri($profile->origin);
                if (TargetNormalizer::host($origin->getHost()) !== $canonical) {
                    return false;
                }
            }
            $addresses = str_contains($canonical, ':') || preg_match('/^[0-9.]+$/D', $canonical) === 1 ? [Cidr::address($canonical)] : $this->resolver->resolve($canonical)->addresses;
            $this->validateAddresses($addresses, $profile);
            $this->registry->validateContext($context);

            return true;
        } catch (PolicyException) {
            return false;
        }
    }

    /**
     * Resolves the bound destination, classifies every address and returns the addresses a
     * transport may connect to. The caller supplies no target: the profile is the target.
     */
    public function planConnection(ConnectionPolicyContext $context): PinnedConnectionPlan
    {
        $metadata = ['source' => 'none', 'class' => 'unknown'];
        try {
            $plan = $this->buildConnectionPlan($context, $metadata);
            $this->reportConnectionDiagnostic($context, 'allow', null, $metadata['source'], $metadata['class']);

            return $plan;
        } catch (PolicyException $e) {
            $this->reportConnectionDiagnostic($context, 'deny', $e->reasonCode(), $metadata['source'], $metadata['class']);
            throw $e;
        }
    }

    /**
     * @param list<string> $approved Receives the addresses a plan would pin when the decision is allow
     *
     * @param-out list<string> $approved
     */
    public function evaluateConnection(ConnectionPolicyContext $context, array &$approved = []): PolicyDecision
    {
        $metadata = ['source' => 'none', 'class' => 'unknown'];
        $profile  = $this->registry->issuedConnectionProfile($context)?->id;
        $approved = [];
        try {
            $approved = $this->buildConnectionPlan($context, $metadata)->addresses;
            $this->reportConnectionDiagnostic($context, 'allow', null, $metadata['source'], $metadata['class']);

            return new PolicyDecision($context->mode, 'allow', null, $profile, $context->policyRevision);
        } catch (PolicyException $e) {
            $decision = $context->mode === 'observe' ? 'would_deny' : 'deny';
            if (in_array($e->reasonCode(), ['resolution_unverified', 'transport_unsupported'], true)) {
                $decision = 'unverifiable';
            }
            $this->reportConnectionDiagnostic($context, $decision, $e->reasonCode(), $metadata['source'], $metadata['class']);

            return new PolicyDecision($context->mode, $decision, $e->reasonCode(), $profile, $context->policyRevision);
        }
    }

    public function assertCurrentConnection(PinnedConnectionPlan $plan, ConnectionPolicyContext $context): void
    {
        if (!isset($this->connectionPlans[$plan]) || $this->connectionPlans[$plan] !== $context || $plan->policyRevision !== $context->policyRevision) {
            throw new PolicyException('grant_invalid');
        }
        // The registry refuses a context whose profile has expired since the plan was built.
        $this->registry->validateConnectionContext($context);
    }

    public function reportConnectionDiagnostic(
        ConnectionPolicyContext $context,
        string $decision,
        ?string $reasonCode = null,
        string $resolverSource = 'none',
        string $addressClass = 'unknown',
    ): void {
        $profile = $this->registry->issuedConnectionProfile($context);
        $event   = new DecisionEvent(
            1,
            $this->clock->now()->format(DateTimeInterface::RFC3339_EXTENDED),
            $context->mode,
            $decision,
            $reasonCode,
            $profile?->id,
            $context->policyRevision,
            $addressClass,
            $profile?->scheme,
            $profile?->port,
            $resolverSource,
            bin2hex(random_bytes(12)),
            $profile?->host,
        );
        try {
            $this->reporter->report($event);
        } catch (Throwable) {
            // A reporter of the caller that fails loses this event; the decision stands as it is.
        }
    }

    /** @param array<string,true>|null $writing the list of writing() at the start of the request */
    public function reportDiagnostic(
        RequestPolicyContext $context,
        string $decision,
        ?string $reasonCode = null,
        ?Target $target = null,
        string $resolverSource = 'none',
        string $addressClass = 'unknown',
        ?array $writing = null,
    ): void {
        $event = new DecisionEvent(
            1,
            $this->clock->now()->format(DateTimeInterface::RFC3339_EXTENDED),
            $context->mode,
            $decision,
            $reasonCode,
            $this->profileId($context),
            $context->policyRevision,
            $addressClass,
            $target?->scheme,
            $target?->port,
            $resolverSource,
            bin2hex(random_bytes(12)),
            $target?->host,
        );
        try {
            if ($this->reporter instanceof LogWriterAwareReporterInterface) {
                $this->reporter->report($event, $writing);
            } else {
                $this->reporter->report($event);
            }
        } catch (Throwable) {
            // The report only records the decision. A failing reporter must not change it, nor what the
            // caller of the decision receives: an allowed request proceeds and a refusal keeps its reason.
        }
    }

    /** @param array{source:string,class:string} $metadata
     * @param 'v4'|'v6'|null $addressFamily
     *
     * @param-out Target $target
     */
    private function buildPlan(
        \Psr\Http\Message\RequestInterface $request,
        RequestPolicyContext $context,
        ?Target &$target,
        array &$metadata,
        ?string $addressFamily,
    ): ConnectionPlan {
        $profile = $this->registry->validateContext($context);
        $target  = $this->normalizer->normalize($request);
        $method  = $request->getMethod();
        if (strtoupper($method) === 'CONNECT') {
            throw new PolicyException('invalid_target');
        }
        if ($profile instanceof EndpointProfile && ($profile->origin !== $target->origin || !in_array($method, $profile->methods, true))) {
            throw new PolicyException('endpoint_mismatch');
        }
        $resolution = $target->literalIp !== null ? new Resolution([$target->literalIp], 'literal', null, 'literal') : $this->resolver->resolve($target->host);
        $metadata   = ['source' => $resolution->source, 'class' => 'unknown'];
        $addresses  = $this->ofFamily($this->validateAddresses($resolution->addresses, $profile, $metadata), $addressFamily);
        $this->registry->validateContext($context);
        $plan = new ConnectionPlan(
            $target,
            $method,
            $addresses,
            $profile?->id,
            $context->policyRevision,
            $resolution->generation,
            $this->clock->now(),
        );
        $this->plans[$plan] = $context;

        return $plan;
    }

    /**
     * The approved addresses of the chosen family. The plan holds no other address, so the transport pins and
     * accepts only these. Without one the request is refused: a pin that lacks the family makes libcurl ask the
     * system resolver, whose answer nobody has checked.
     *
     * @param list<string>   $approved
     * @param 'v4'|'v6'|null $family
     *
     * @return list<string>
     */
    private function ofFamily(array $approved, ?string $family): array
    {
        if ($family === null) {
            return $approved;
        }
        $addresses = array_values(array_filter(
            $approved,
            static fn (string $address): bool => str_contains($address, ':') === ($family === 'v6'),
        ));
        if ($addresses === []) {
            throw new PolicyException('resolution_unverified');
        }

        return $addresses;
    }

    /** @param array{source:string,class:string} $metadata */
    private function buildConnectionPlan(ConnectionPolicyContext $context, array &$metadata): PinnedConnectionPlan
    {
        $profile    = $this->registry->validateConnectionContext($context);
        $literal    = $profile->literalIp();
        $resolution = $literal !== null ? new Resolution([$literal], 'literal', null, 'literal') : $this->resolver->resolve($profile->host);
        $metadata   = ['source' => $resolution->source, 'class' => 'unknown'];
        $addresses  = $this->validateAddresses($resolution->addresses, $profile, $metadata);
        $this->registry->validateConnectionContext($context);
        $plan = new PinnedConnectionPlan(
            $profile,
            $addresses,
            $context->policyRevision,
            $resolution->generation,
            $this->clock->now(),
        );
        $this->connectionPlans[$plan] = $context;

        return $plan;
    }

    /** @param array<array-key,mixed> $addresses
     * @param array{source:string,class:string} $metadata
     *
     * @return non-empty-list<string>
     */
    private function validateAddresses(
        array $addresses,
        EndpointProfile|ConnectionProfile|null $profile,
        array &$metadata = ['source' => 'none', 'class' => 'unknown'],
    ): array {
        if (!array_is_list($addresses) || $addresses === []) {
            throw new PolicyException('resolution_unverified');
        }
        if (count($addresses) > $this->registry->configuration()->data['resolver']['maxAddresses']) {
            throw new PolicyException('resolution_limit');
        }
        [$result, $classes] = [[], []];
        foreach ($addresses as $address) {
            if (!is_string($address)) {
                throw new PolicyException('resolution_unverified');
            }
            try {
                [$classification, $classes] = $this->classifyForMetadata($address, $classes, $metadata);
            } catch (PolicyException) {
                throw new PolicyException('resolution_unverified');
            }
            foreach ($this->registry->configuration()->data['deniedCidrs'] as $deny) {
                if ($this->classifier->contains($deny, $classification->canonicalIp)) {
                    throw new PolicyException('address_forbidden');
                }
            }
            if ($classification->hardDenied) {
                throw new PolicyException('address_forbidden');
            }
            if ($profile === null) {
                if (!$classification->public) {
                    throw new PolicyException('address_forbidden');
                }
            } else {
                if (!$classification->public && !$classification->endpointExceptable) {
                    throw new PolicyException('address_forbidden');
                }
                if ($classification->addressClass === 'loopback' && !$profile->allowLoopback) {
                    throw new PolicyException('address_forbidden');
                }
                $matches = false;
                foreach ($profile->allowedCidrs as $cidr) {
                    if ($this->classifier->contains($cidr, $classification->canonicalIp)) {
                        $matches = true;
                        break;
                    }
                }
                if (!$matches) {
                    throw new PolicyException('endpoint_mismatch');
                }
            }
            $result[] = $classification->canonicalIp;
        }

        return array_values(array_unique($result));
    }

    private function profileId(RequestPolicyContext $context): ?string
    {
        try {
            return $this->registry->validateContext($context)?->id;
        } catch (PolicyException) {
            return null;
        }
    }

    /** @param array<string,true> $classes
     * @param array{source:string,class:string} $metadata
     *
     * @return array{AddressClassification,array<string,true>}
     */
    private function classifyForMetadata(string $address, array $classes, array &$metadata): array
    {
        $classification                         = $this->classifier->classify($address);
        $classes[$classification->addressClass] = true;
        $metadata['class']                      = count($classes) === 1 ? $classification->addressClass : 'mixed';

        return [$classification, $classes];
    }
}
