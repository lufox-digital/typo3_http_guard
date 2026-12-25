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
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use LogicException;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\RequestPolicyContext;
use Netresearch\HttpGuard\TargetNormalizer;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class BoundaryMiddleware
{
    /** @var Closure(): void|null */
    private ?Closure $registryAssertion = null;

    public function __construct(
        private readonly PolicyEngine $engine,
        private readonly GuardConfig $config,
        private readonly PolicyRegistry $policyRegistry,
        private readonly RequestPolicyContext $context,
        private readonly InvocationRegistry $invocations,
        private readonly bool $publicFetch = false,
    ) {}

    /** @param Closure(): void|null $assertion */
    public function setRegistryAssertion(?Closure $assertion): void
    {
        $this->registryAssertion = $assertion;
    }

    /**
     * @param callable(RequestInterface,array<array-key,mixed>):PromiseInterface $next
     *
     * @return callable(RequestInterface,array<array-key,mixed>):PromiseInterface
     */
    public function __invoke(callable $next): callable
    {
        return function (RequestInterface $request, array $options) use ($next): PromiseInterface {
            $writing = $this->engine->writing();
            try {
                ($this->registryAssertion ?? static function (): void {})();
                if ($this->config->mode !== 'enforce') {
                    return $this->forward($next, $request, $options);
                }
                foreach (['nr_http_guard_context', 'nr_http_guard_envelope', 'nr_http_guard_invocation', 'nr_http_guard_grant'] as $key) {
                    if (array_key_exists($key, $options)) {
                        throw new PolicyException('grant_invalid');
                    }
                }
                $target = (new TargetNormalizer())->normalize($request);
                $this->policyRegistry->validateContext($this->context);
                $sanitizer = new OptionSanitizer(
                    $this->config->data['redirects']['max'],
                    $this->config->data['tls']['requireVerification'],
                );
                $sanitizer->assertRedirects($options['allow_redirects'] ?? false);
                $handler = $options['handler'] ?? null;
                if ($handler !== null && !$handler instanceof HandlerStack) {
                    throw new PolicyException('option_forbidden');
                }
                [$envelope, $token]                  = $this->invocations->open($this->context, $target->origin, $target->scheme, $handler, $this->publicFetch);
                $options['nr_http_guard_context']    = $this->context;
                $options['nr_http_guard_envelope']   = $envelope;
                $options['nr_http_guard_invocation'] = $token;
                try {
                    $inner = $next($target->canonicalRequest, $options);
                } catch (Throwable $error) {
                    $this->invocations->close($envelope);
                    throw $error;
                }
                $finish = fn (
                    mixed $response,
                ): ResponseInterface => $this->validateResponse($response, $target->canonicalRequest, $options, $envelope, $writing);
                $outer = null;
                $outer = new Promise(
                    function () use ($inner, $finish, $envelope, &$outer): void {
                        try {
                            $response = $inner->wait();
                            if ($this->published($outer)->getState() === PromiseInterface::PENDING) {
                                $this->published($outer)->resolve($finish($response));
                            }
                        } catch (Throwable $error) {
                            if ($this->published($outer)->getState() === PromiseInterface::PENDING) {
                                $this->published($outer)->reject($error);
                            }
                        } finally {
                            $this->invocations->close($envelope);
                        }
                    },
                    function () use ($inner, $envelope): void {
                        $this->invocations->close($envelope);
                        $inner->cancel();
                    },
                );
                $inner->then(
                    function (mixed $response) use ($finish, $envelope, &$outer): void {
                        try {
                            if ($this->published($outer)->getState() === PromiseInterface::PENDING) {
                                $this->published($outer)->resolve($finish($response));
                            }
                        } catch (Throwable $error) {
                            if ($this->published($outer)->getState() === PromiseInterface::PENDING) {
                                $this->published($outer)->reject($error);
                            }
                        } finally {
                            $this->invocations->close($envelope);
                        }
                    },
                    function ($reason) use ($envelope, &$outer): void {
                        $this->invocations->close($envelope);
                        if ($this->published($outer)->getState() === PromiseInterface::PENDING) {
                            $this->published($outer)->reject($reason);
                        }
                    },
                );

                return $outer;
            } catch (PolicyException $error) {
                $this->engine->reportDiagnostic($this->context, 'deny', $error->reasonCode());

                return Create::rejectionFor($error);
            }
        };
    }

    /**
     * Sends a request on unchanged. Observe mode also judges the redirect that its response asks for.
     *
     * @param callable(RequestInterface,array<array-key,mixed>):PromiseInterface $next
     * @param array<array-key,mixed>                                             $options
     */
    private function forward(callable $next, RequestInterface $request, array $options): PromiseInterface
    {
        if ($this->config->mode === 'disabled') {
            return $next($request, $options);
        }
        $observation                      = new ObservedRequest();
        $options[ObservedRequest::OPTION] = $observation;
        $observed                         = $next($request, $options);
        $this->observeRedirect($observed, $request, $options, $observation);

        return $observed;
    }

    /**
     * @param array<array-key,mixed> $options
     * @param array<string,true>     $writing
     */
    private function validateResponse(
        mixed $response,
        RequestInterface $request,
        array $options,
        RequestEnvelope $envelope,
        array $writing,
    ): ResponseInterface {
        try {
            if (!$response instanceof ResponseInterface) {
                throw new PolicyException('transport_unsupported');
            }
            if ($this->isFollowed($response, $options)) {
                $this->assertRedirectTarget($response, $request, $envelope->scheme, $envelope->origin, $envelope->publicFetch);
            }

            return $response;
        } catch (PolicyException $error) {
            $this->engine->reportDiagnostic($this->context, 'deny', $error->reasonCode(), writing: $writing);
            throw $error;
        }
    }

    /**
     * Reports a redirect response that enforce mode would refuse. Observation never changes the
     * outcome: the caller keeps the promise of the handler below, and the judgement runs on a
     * branch of that promise before the redirect middleware follows the response. When the
     * judgement fails for a reason other than a refusal, the failure rejects only the promise that
     * then() returns, which nobody waits for: every supported release of guzzlehttp/promises catches
     * each Throwable of a callback and rejects that promise with it. The request that follows is
     * evaluated on its own when it reaches the terminal.
     *
     * Enforce mode never receives the response of a request that the policy refuses. The terminal has
     * reported such a request and recorded the refusal, so its response is not judged. Nor is a response
     * that is followed only because observe mode keeps following where enforce mode installs a redirect
     * setting that follows nothing.
     *
     * @param array<array-key,mixed> $options
     */
    private function observeRedirect(PromiseInterface $observed, RequestInterface $request, array $options, ObservedRequest $observation): void
    {
        if (!$this->followsRedirects($options['allow_redirects'] ?? false)) {
            // Nothing above waits on a branch of this promise either. A synchronous request returns a settled one,
            // and its callback would stay in Guzzle's queue with the request and the response: sendRequest() never
            // runs that queue.
            return;
        }
        $writing = $this->engine->writing();
        $observed->then(
            function (mixed $response) use ($request, $options, $observation, $writing): void {
                try {
                    if ($observation->refused || !$response instanceof ResponseInterface || !$this->isFollowed($response, $options)) {
                        return;
                    }
                    if (ObservedRequest::unfollowedInEnforceMode($options['allow_redirects'])) {
                        return;
                    }
                    // The terminal has already reported a request that the normalizer refuses.
                    $target = (new TargetNormalizer())->normalize($request);
                } catch (Throwable) {
                    return;
                }
                try {
                    $this->assertRedirectTarget($response, $target->canonicalRequest, $target->scheme, $target->origin, $this->publicFetch);
                } catch (PolicyException $error) {
                    $this->engine->reportDiagnostic($this->context, 'would_deny', $error->reasonCode(), writing: $writing);
                }
            },
        );
    }

    /**
     * Whether the redirect middleware above will follow this response.
     *
     * @param array<array-key,mixed> $options
     */
    private function isFollowed(ResponseInterface $response, array $options): bool
    {
        return $this->followsRedirects($options['allow_redirects'] ?? false) && $response->hasHeader('Location') && $this->followsRedirectStatus($response->getStatusCode());
    }

    /** Judges where a response that will be followed leads, seen from the request that received it. */
    private function assertRedirectTarget(
        ResponseInterface $response,
        RequestInterface $request,
        string $scheme,
        string $origin,
        bool $publicFetch,
    ): void {
        $profile = $this->policyRegistry->validateContext($this->context);
        if ($profile instanceof \Netresearch\HttpGuard\EndpointProfile && $profile->redirects === 'none') {
            throw new PolicyException('redirect_forbidden');
        }
        $locations = $response->getHeader('Location');
        if (count($locations) !== 1 || strpbrk($locations[0], "\r\n\\") !== false || str_contains($locations[0], '#')) {
            throw new PolicyException('redirect_forbidden');
        }
        try {
            $uri    = UriResolver::resolve($request->getUri(), new Uri($locations[0]));
            $target = (new TargetNormalizer())->normalize($request->withUri($uri));
        } catch (Throwable) {
            throw new PolicyException('redirect_forbidden');
        }
        if ($scheme === 'https' && $target->scheme !== 'https' || !$publicFetch && $target->origin !== $origin) {
            throw new PolicyException('redirect_forbidden');
        }
    }

    /**
     * Mirrors the two settings with which the redirect middleware passes every response on
     * unfollowed: an empty one, and a maximum that is empty for it. Of the maxima the option
     * check accepts these are zero and null: null stays in place when Guzzle merges its
     * defaults. Observe mode also sends requests with other empty values, such as "0", which
     * Guzzle 7 accepts. A setting without a maximum gets Guzzle's default of five.
     */
    private function followsRedirects(mixed $setting): bool
    {
        if (!(bool) $setting) {
            return false;
        }

        return !is_array($setting) || !array_key_exists('max', $setting) || (bool) $setting['max'];
    }

    /**
     * Mirrors the redirect trigger of the installed Guzzle major, so every response the
     * redirect middleware will follow is judged here first. Guzzle 8 follows only the five
     * redirect status codes. Guzzle 7 follows each 3xx response that carries Location,
     * including 300, 304, 305 and unassigned codes; that wider rule is the default.
     */
    private function followsRedirectStatus(int $status): bool
    {
        return RuntimeSupport::major() === 8 ? in_array($status, [301, 302, 303, 307, 308], true) : str_starts_with((string) $status, '3');
    }

    private function published(?Promise $promise): Promise
    {
        if (!$promise instanceof Promise) {
            throw new LogicException('Promise not published');
        }

        return $promise;
    }
}
