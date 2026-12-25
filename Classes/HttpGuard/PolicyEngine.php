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

final class PolicyEngine
{
    /** The number of requests whose origin in the reporter is remembered. Older ones have long been judged. */
    private const NESTED_REQUESTS = 1000;

    /**
     * @var WeakMap<ConnectionPlan,RequestPolicyContext>
     */
    private WeakMap $plans;

    /**
     * @var WeakMap<PinnedConnectionPlan,ConnectionPolicyContext>
     */
    private WeakMap $connectionPlans;

    private bool $reporting = false;

    /** @var array<string,true> Identifiers of the latest requests that started while the reporter handled an event */
    private array $nestedRequests = [];

    /** @var list<DecisionEvent> Events of other requests that wait until the reporter has returned */
    private array $waitingEvents = [];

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
     * @param 'v4'|'v6'|null $addressFamily the family that the request option "force_ip_resolve" chooses
     * @param string|null    $correlationId the identifier that the events of this request share, null for a new one
     */
    public function plan(
        \Psr\Http\Message\RequestInterface $request,
        RequestPolicyContext $context,
        ?string $addressFamily = null,
        ?string $correlationId = null,
    ): ConnectionPlan {
        $target   = null;
        $metadata = ['source' => 'none', 'class' => 'unknown'];
        try {
            $plan = $this->buildPlan($request, $context, $target, $metadata, $addressFamily);
            $this->reportDiagnostic($context, 'allow', null, $target, $metadata['source'], $metadata['class'], $correlationId);

            return $plan;
        } catch (PolicyException $e) {
            $this->reportDiagnostic(
                $context,
                'deny',
                $e->reasonCode(),
                $target,
                $metadata['source'],
                $metadata['class'],
                $correlationId,
            );
            throw $e;
        }
    }

    /**
     * @param 'v4'|'v6'|null $addressFamily the family that the request option "force_ip_resolve" chooses
     * @param string|null    $correlationId the identifier that the events of this request share, null for a new one
     */
    public function evaluate(
        \Psr\Http\Message\RequestInterface $request,
        RequestPolicyContext $context,
        ?string $addressFamily = null,
        ?string $correlationId = null,
    ): PolicyDecision {
        $target   = null;
        $metadata = ['source' => 'none', 'class' => 'unknown'];
        try {
            $plan = $this->buildPlan($request, $context, $target, $metadata, $addressFamily);
            $this->reportDiagnostic($context, 'allow', null, $target, $metadata['source'], $metadata['class'], $correlationId);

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
                $correlationId,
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

    /**
     * Resolves the bound destination, classifies every address and returns the addresses a
     * transport may connect to. The caller supplies no target: the profile is the target.
     *
     * @param string|null $correlationId the identifier that the events of this operation share, null for a new one
     */
    public function planConnection(ConnectionPolicyContext $context, ?string $correlationId = null): PinnedConnectionPlan
    {
        $metadata = ['source' => 'none', 'class' => 'unknown'];
        try {
            $plan = $this->buildConnectionPlan($context, $metadata);
            $this->reportConnectionDiagnostic($context, 'allow', null, $metadata['source'], $metadata['class'], $correlationId);

            return $plan;
        } catch (PolicyException $e) {
            $this->reportConnectionDiagnostic($context, 'deny', $e->reasonCode(), $metadata['source'], $metadata['class'], $correlationId);
            throw $e;
        }
    }

    /**
     * @param list<string> $approved      Receives the addresses a plan would pin when the decision is allow
     * @param string|null  $correlationId the identifier that the events of this operation share, null for a new one
     *
     * @param-out list<string> $approved
     */
    public function evaluateConnection(ConnectionPolicyContext $context, array &$approved = [], ?string $correlationId = null): PolicyDecision
    {
        $metadata = ['source' => 'none', 'class' => 'unknown'];
        $profile  = $this->registry->issuedConnectionProfile($context)?->id;
        $approved = [];
        try {
            $approved = $this->buildConnectionPlan($context, $metadata)->addresses;
            $this->reportConnectionDiagnostic($context, 'allow', null, $metadata['source'], $metadata['class'], $correlationId);

            return new PolicyDecision($context->mode, 'allow', null, $profile, $context->policyRevision);
        } catch (PolicyException $e) {
            $decision = $context->mode === 'observe' ? 'would_deny' : 'deny';
            if (in_array($e->reasonCode(), ['resolution_unverified', 'transport_unsupported'], true)) {
                $decision = 'unverifiable';
            }
            $this->reportConnectionDiagnostic($context, $decision, $e->reasonCode(), $metadata['source'], $metadata['class'], $correlationId);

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

    /** @param string|null $correlationId the identifier that the events of one operation share, null for a new one */
    public function reportConnectionDiagnostic(
        ConnectionPolicyContext $context,
        string $decision,
        ?string $reasonCode = null,
        string $resolverSource = 'none',
        string $addressClass = 'unknown',
        ?string $correlationId = null,
    ): void {
        $profile = $this->registry->issuedConnectionProfile($context);
        $correlationId ??= $this->newCorrelationId();
        $this->report(new DecisionEvent(
            DecisionEvent::VERSION,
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
            $correlationId,
            $profile?->host,
            isset($this->nestedRequests[$correlationId]),
        ));
    }

    /** @param string|null $correlationId the identifier that the events of one request share, null for a new one */
    public function reportDiagnostic(
        RequestPolicyContext $context,
        string $decision,
        ?string $reasonCode = null,
        ?Target $target = null,
        string $resolverSource = 'none',
        string $addressClass = 'unknown',
        ?string $correlationId = null,
    ): void {
        $correlationId ??= $this->newCorrelationId();
        $this->report(new DecisionEvent(
            DecisionEvent::VERSION,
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
            $correlationId,
            $target?->host,
            isset($this->nestedRequests[$correlationId]),
        ));
    }

    /** An identifier for the events of one request or operation, taken when it starts. */
    public function newCorrelationId(): string
    {
        $correlationId = DecisionEvent::newCorrelationId();
        if ($this->reporting) {
            // An asynchronous request is judged only after the reporter has returned.
            $this->nestedRequests[$correlationId] = true;
            if (count($this->nestedRequests) > self::NESTED_REQUESTS) {
                unset($this->nestedRequests[array_key_first($this->nestedRequests)]);
            }
        }

        return $correlationId;
    }

    /**
     * The reporter can send a request of its own while it handles an event, for example with a log writer that sends
     * its records to a central log system. Waiting for this request also drives the other requests of the same client.
     * Their events follow when the reporter has returned, so that no log writer runs a second time inside itself.
     */
    private function report(DecisionEvent $event): void
    {
        if ($this->reporting) {
            if ($event->nested) {
                $this->pass($event);
            } else {
                $this->waitingEvents[] = $event;
            }

            return;
        }
        $this->reporting = true;
        do {
            $this->pass($event);
            $event = array_shift($this->waitingEvents);
        } while ($event instanceof DecisionEvent);
        $this->reporting = false;
    }

    private function pass(DecisionEvent $event): void
    {
        try {
            $this->reporter->report($event);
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
        array &$metadata,
    ): array {
        if (!array_is_list($addresses) || $addresses === []) {
            throw new PolicyException('resolution_unverified');
        }
        if (count($addresses) > $this->registry->configuration()->data['resolver']['maxAddresses']) {
            throw new PolicyException('resolution_limit');
        }
        // All addresses are classified before the first one is judged, and a forbidden address outweighs one that the
        // profile does not name. The reported class and reason then do not depend on the order of the answer.
        [$classified, $classes] = [[], []];
        foreach ($addresses as $address) {
            if (!is_string($address)) {
                throw new PolicyException('resolution_unverified');
            }
            try {
                [$classified[], $classes] = $this->classifyForMetadata($address, $classes, $metadata);
            } catch (PolicyException) {
                throw new PolicyException('resolution_unverified');
            }
        }
        foreach ($classified as $classification) {
            if ($this->isForbidden($classification, $profile)) {
                throw new PolicyException('address_forbidden');
            }
        }
        foreach ($classified as $classification) {
            if ($profile !== null && !$this->isWithin($profile->allowedCidrs, $classification)) {
                throw new PolicyException('endpoint_mismatch');
            }
        }

        return array_values(array_unique(array_map(static fn (AddressClassification $classification): string => $classification->canonicalIp, $classified)));
    }

    private function isForbidden(AddressClassification $classification, EndpointProfile|ConnectionProfile|null $profile): bool
    {
        if ($classification->hardDenied || $this->isWithin($this->registry->configuration()->data['deniedCidrs'], $classification)) {
            return true;
        }
        if ($profile === null) {
            return !$classification->public;
        }

        return !$classification->public && !$classification->endpointExceptable
            || $classification->addressClass === 'loopback' && !$profile->allowLoopback;
    }

    /** @param list<string> $cidrs */
    private function isWithin(array $cidrs, AddressClassification $classification): bool
    {
        foreach ($cidrs as $cidr) {
            if ($this->classifier->contains($cidr, $classification->canonicalIp)) {
                return true;
            }
        }

        return false;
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
