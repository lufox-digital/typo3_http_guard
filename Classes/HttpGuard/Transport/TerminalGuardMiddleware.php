<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use Closure;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\RequestPolicyContext;
use Netresearch\HttpGuard\Target;
use Netresearch\HttpGuard\TargetNormalizer;
use Psr\Http\Message\RequestInterface;

/** @internal */
final class TerminalGuardMiddleware
{
    /** The name of this handler in a stack. It is always the last one, directly above the transport. */
    public const NAME = 'nr/http-guard-terminal';

    /** @var Closure(): void|null */
    private ?Closure $registryAssertion = null;

    public function __construct(
        private readonly PolicyEngine $engine,
        private readonly GuardConfig $config,
        private readonly RequestPolicyContext $context,
        private readonly InvocationRegistry $invocations,
        private readonly GuardedTransferFactory $transfers,
    ) {}

    /** @param Closure(): void|null $assertion */
    public function setRegistryAssertion(?Closure $assertion): void
    {
        $this->registryAssertion = $assertion;
    }

    /**
     * @param callable(RequestInterface, array<array-key, mixed>): PromiseInterface $next
     *
     * @return callable(RequestInterface, array<array-key, mixed>): PromiseInterface
     */
    public function __invoke(callable $next): callable
    {
        // Guzzle calls this once for the handler stack of each client.
        $transfers = $this->transfers->forClient();

        return function (RequestInterface $request, array $options) use ($next, $transfers): PromiseInterface {
            try {
                ($this->registryAssertion ?? static function (): void {})();
                $limited = ($options['sink'] ?? null) instanceof LimitedBody ? $options['sink'] : null;
                // The caller of Public Fetch sets these limits, not the policy. So they apply in every mode.
                $options = $limited?->next($options) ?? $options;
                if ($this->config->mode === 'disabled') {
                    return $this->sendWithGuzzle($next, $request, $options, $limited);
                }
                $sanitizer = new OptionSanitizer(
                    $this->config->data['redirects']['max'],
                    $this->config->data['tls']['requireVerification'],
                );
                if ($this->config->mode === 'observe') {
                    $observation = $options[ObservedRequest::OPTION] ?? null;
                    unset($options[ObservedRequest::OPTION]);
                    $this->observe($request, $options, $observation instanceof ObservedRequest ? $observation : null, $sanitizer);

                    return $this->sendWithGuzzle($next, $request, $options, $limited);
                }
                $refused = $this->invocations->refusal($options['nr_http_guard_envelope'] ?? null);
                if ($refused instanceof PolicyException) {
                    // A handler of the project repeats what the guard has refused and reported. That changes nothing.
                    return Create::rejectionFor($refused);
                }
                $envelope = $this->invocations->assert(
                    $options['nr_http_guard_envelope'] ?? null,
                    $options['nr_http_guard_invocation'] ?? null,
                    $options['nr_http_guard_context'] ?? null,
                    $this->context,
                );
                if (array_key_exists('nr_http_guard_grant', $options)) {
                    throw new PolicyException('grant_invalid');
                }
                $target = $this->unchanged($request, $envelope->origin, $envelope->publicFetch);
                $leaf   = $sanitizer->sanitize($target->canonicalRequest, array_diff_key($options, RequestEnvelope::RESERVED_OPTIONS), $envelope->expectedHandler);
                RuntimeSupport::assertSupported();

                return $transfers
                    ->send($target->canonicalRequest, $leaf, $envelope->correlationId)
                    ->then(
                        null,
                        function ($reason) use ($envelope): PromiseInterface {
                            if ($reason instanceof PolicyException) {
                                $this->invocations->refuse($envelope, $reason);
                            }

                            return Create::rejectionFor($reason);
                        },
                    );
            } catch (PolicyException $error) {
                $correlationId = null;
                if (($envelope ?? null) instanceof RequestEnvelope) {
                    $this->invocations->refuse($envelope, $error);
                    $correlationId = $envelope->correlationId;
                }
                $this->engine->reportDiagnostic($this->context, 'deny', $error->reasonCode(), (new TargetNormalizer())->named($request), correlationId: $correlationId);

                return Create::rejectionFor($error);
            }
        };
    }

    /**
     * Guzzle can repeat a request on its own, for example when the server broke off its answer, and no handler sees that.
     * Each attempt of a Public Fetch would have the whole time again. Guzzle counts in this option and gives up at once.
     *
     * @param callable(RequestInterface, array<array-key, mixed>): PromiseInterface $next
     * @param array<array-key,mixed>                                                $options
     */
    private function sendWithGuzzle(callable $next, RequestInterface $request, array $options, ?LimitedBody $limited): PromiseInterface
    {
        return $next($request, $limited instanceof LimitedBody ? ['_curl_retries' => 2] + $limited->shorten($options) : $options);
    }

    /**
     * Reports what enforce mode would refuse. A request is judged once, for the first reason that enforce
     * mode finds. Its options are checked in any case, because a reader of the log can solve both at once.
     *
     * @param array<array-key,mixed> $options
     * @param ObservedRequest|null   $observation null when a middleware between the two handlers of the guard
     *                                            has replaced the options, which enforce mode refuses
     */
    private function observe(RequestInterface $request, array $options, ?ObservedRequest $observation, OptionSanitizer $sanitizer): void
    {
        $correlationId = $observation->correlationId ?? $this->engine->newCorrelationId();
        // Without an origin the boundary has already reported the request.
        if (!$observation instanceof ObservedRequest || $observation->origin !== null) {
            try {
                if (!$observation instanceof ObservedRequest || array_intersect_key($options, RequestEnvelope::RESERVED_OPTIONS) !== []) {
                    throw new PolicyException('grant_invalid');
                }
                $this->unchanged($request, (string) $observation->origin, $observation->publicFetch);
                $refused = $this->engine->evaluate($request, $this->context, OptionSanitizer::addressFamily($options), $correlationId)->decision !== 'allow';
            } catch (PolicyException $error) {
                $this->engine->reportDiagnostic($this->context, 'would_deny', $error->reasonCode(), (new TargetNormalizer())->named($request), correlationId: $correlationId);
                $refused = true;
            }
            if ($refused && $observation instanceof ObservedRequest) {
                $observation->refused = true;
            }
        }
        $checked = array_diff_key($options, RequestEnvelope::RESERVED_OPTIONS);
        // Where observe mode keeps a default, enforce mode has a lower maximum. A request beyond that maximum
        // keeps the default here, which reports it. Without redirects enforce mode counts none.
        $redirects = ObservedRequest::redirectsInEnforceMode($options['allow_redirects'] ?? null);
        if ($redirects !== null && ($redirects['max'] === 0 || ($options['__redirect_count'] ?? 0) <= $redirects['max'])) {
            $checked['allow_redirects'] = $redirects;
            if ($redirects['max'] === 0) {
                unset($checked['__redirect_count']);
            }
        }
        $handler = $observation instanceof ObservedRequest ? $observation->handler : $options['handler'] ?? null;
        try {
            RuntimeSupport::assertSupported();
            $sanitizer->sanitize($request, $checked, $handler instanceof HandlerStack ? $handler : null);
        } catch (PolicyException $error) {
            $this->engine->reportDiagnostic($this->context, 'unverifiable', $error->reasonCode(), (new TargetNormalizer())->named($request), correlationId: $correlationId);
        }
    }

    /**
     * A middleware between the two handlers of the guard may not change where a request goes, nor give a
     * Public Fetch request a method, body or header that it must not have.
     */
    private function unchanged(RequestInterface $request, string $origin, bool $publicFetch): Target
    {
        $target = (new TargetNormalizer())->normalize($request);
        if ($target->origin !== $origin) {
            throw new PolicyException('authority_mismatch');
        }
        if ($publicFetch && (!in_array($request->getMethod(), ['GET', 'HEAD'], true) || $request->getBody()->getSize() !== 0 || array_diff(
            array_map(strtolower(...), array_keys($request->getHeaders())),
            ['host', 'accept', 'accept-encoding', 'user-agent'],
        ) !== [])) {
            throw new PolicyException('option_forbidden');
        }

        return $target;
    }
}
