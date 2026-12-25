<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use Closure;
use Exception;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\TransferStats;
use LogicException;
use Netresearch\HttpGuard\Cidr;
use Netresearch\HttpGuard\ConnectionPlan;
use Netresearch\HttpGuard\NativeOperation;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\RequestPolicyContext;
use Netresearch\HttpGuard\Target;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use Throwable;

/**
 * A lazy, single-attempt owner. No multi handle is shared with another lease.
 *
 * @internal
 *
 * @phpstan-type NativeOptions array{curl:array<array-key,mixed>, on_headers:(callable(mixed...):mixed)|null, on_stats:(callable(TransferStats):mixed)|null, ...}
 */
final class TransferLease
{
    /** What Guzzle writes when it gives up a request that it would otherwise repeat. */
    private const ATTEMPTS_USED_UP = '/The cURL request was retried 3 times .+? for more information\./';

    private ?CurlMultiHandler $handler = null;
    private ?PromiseInterface $inner   = null;
    private readonly PromiseInterface $outer;
    private ?ConnectionPlan $plan = null;
    private bool $done            = false;
    private int $frames           = 0;
    private bool $driving         = false;
    private int $callbacks        = 0;
    private bool $releasePending  = false;
    private bool $cancelled       = false;
    private bool $startedNetwork  = false;

    /** The value of hrtime() from which on this attempt may start. */
    private readonly float $startsAt;

    /** Shared by the events of this request. It also says who has sent the request, so it is taken when the request starts. */
    private readonly string $correlationId;

    private bool $policyFailureReported    = false;
    private ?SingleUseCurlFactory $factory = null;

    /**
     * @param array<string,mixed> $options
     * @param string|null         $correlationId the identifier that the events of this request share, null for a new one
     */
    public function __construct(
        private readonly TransferDriver $driver,
        private readonly PolicyEngine $engine,
        private readonly RequestPolicyContext $context,
        private ?RequestInterface $request,
        array $options,
        ?string $correlationId = null,
    ) {
        $this->correlationId = $correlationId ?? $engine->newCorrelationId();
        $delay               = $options['delay'] ?? 0;
        $this->startsAt      = hrtime(true) + (is_int($delay) || is_float($delay) ? $delay : 0) * 1e6;
        unset($options['delay']);
        $this->options = self::nativeOptions($options);
        $this->outer   = new Promise(
            fn () => $this->driver->waitFor($this),
            $this->abandon(...),
        );
        $this->driver->register($this);
    }

    public function promise(): PromiseInterface
    {
        return $this->outer;
    }

    public function settled(): bool
    {
        return $this->done;
    }

    /** True while this attempt still has to be driven before its promise can settle. */
    public function pending(): bool
    {
        return !$this->done && !$this->releasePending;
    }

    /** Seconds until the delay that the caller asked for is over; 0 afterwards. */
    public function startsIn(): float
    {
        return max(0.0, ($this->startsAt - hrtime(true)) / 1e9);
    }

    /**
     * True while this attempt cannot be driven from the current call stack: its preparation, its
     * failure handling, its cancellation or one of its own native callbacks is running and has to
     * return first. The promise queue that the native handler runs is not such a frame; the
     * handler supports a tick from there.
     */
    public function busy(): bool
    {
        return $this->frames > 0 && (!$this->driving || $this->callbacks > 0);
    }

    /**
     * Stops this attempt for good, as a cancellation does: nothing more is prepared or sent and
     * its native transfer is cancelled. A frame of this attempt that is still running releases it.
     */
    public function abandon(): void
    {
        $this->cancelled = true;
        // The native layer may invoke a callback of this attempt while it removes the transfer.
        // The cancellation is a frame of its own, so a tick from there cannot release the handle.
        ++$this->frames;
        try {
            $this->inner?->cancel();
        } finally {
            --$this->frames;
        }
        $this->release();
    }

    /**
     * Checks the target and builds the native transfer, once. This happens after the delay, so that the policy judges the
     * attempt when it is sent and not when it was planned. Nothing is sent before the next tick.
     */
    public function prepare(): void
    {
        if (!$this->inner instanceof PromiseInterface && $this->startsIn() <= 0) {
            $this->run($this->build(...));
        }
    }

    public function tick(): void
    {
        if ($this->inner instanceof PromiseInterface) {
            $this->run($this->advance(...));
        }
    }

    /**
     * Runs one step of this attempt. A failure settles and releases it.
     *
     * @param Closure():void $step
     */
    private function run(Closure $step): void
    {
        // A callback that sends its own guarded request ticks the shared driver. Such a nested
        // tick must not repeat the preparation and cannot drive the attempt from inside one of
        // its own native callbacks. From the promise queue of the native tick it drives on.
        if (!$this->pending() || $this->busy()) {
            return;
        }
        ++$this->frames;
        try {
            $step();
        } catch (Throwable $error) {
            $this->inner?->cancel();
            $this->fail($error);
        } finally {
            --$this->frames;
            if ($this->frames === 0 && $this->releasePending) {
                $this->releaseNow();
            }
        }
    }

    private function advance(): void
    {
        // A cancellation that failed in the native layer left the attempt open.
        if ($this->stopCancelled()) {
            return;
        }
        if (!$this->startedNetwork) {
            if (!$this->plan instanceof ConnectionPlan) {
                throw new PolicyException('transport_unsupported');
            }
            $this->engine->assertCurrent($this->plan, $this->context);

            if ($this->stopCancelled()) {
                return;
            }

            if (OptionSanitizer::processProxyNames() !== []) {
                throw new PolicyException('proxy_unsupported');
            }
            $this->startedNetwork = true;
        }
        $outer         = $this->driving;
        $this->driving = true;
        try {
            $this->handler?->tick();
        } finally {
            $this->driving = $outer;
        }
    }

    /** The body of a Public Fetch, which knows the limits of the fetch. */
    private function limited(): ?LimitedBody
    {
        $sink = $this->options['sink'] ?? null;

        return $sink instanceof LimitedBody ? $sink : null;
    }

    /**
     * Marks the frames of a caller callback that the native handler invokes for this attempt.
     *
     * @param callable(mixed...):mixed $callback
     *
     * @return Closure(mixed...):mixed
     */
    private function ownCallback(callable $callback): Closure
    {
        return function (mixed ...$arguments) use ($callback): mixed {
            ++$this->callbacks;
            try {
                return $callback(...$arguments);
            } finally {
                --$this->callbacks;
            }
        };
    }

    private function build(): void
    {
        RuntimeSupport::assertSupported();
        $request = $this->request;
        if (!$request instanceof RequestInterface) {
            throw new PolicyException('transport_unsupported');
        }
        $plan          = $this->planRequest($request);
        $this->plan    = $plan;
        $this->options = self::nativeOptions($this->limited()?->shorten($this->options) ?? $this->options);
        $this->engine->assertCurrent($plan, $this->context);
        if ($this->stopCancelled()) {
            return;
        }
        self::assertReachable($plan->addresses);
        $this->request = $plan->target->canonicalRequest;
        $factory       = new SingleUseCurlFactory(new CurlFactory(0), $this->limited());
        $this->factory = $factory;
        $handler       = new CurlMultiHandler(
            [
                'handle_factory'    => $factory,
                'transport_sharing' => 'none',
                'select_timeout'    => $this->driver->selectTimeout($this),
            ],
        );
        $this->handler = $handler;
        $this->driver->nativeConstructed();
        $leaf                           = $this->options;
        $raw                            = $leaf['curl'];
        $raw[CURLOPT_FRESH_CONNECT]     = true;
        $raw[CURLOPT_FORBID_REUSE]      = true;
        $raw[CURLOPT_DNS_CACHE_TIMEOUT] = 0;
        if ($plan->target->literalIp === null) {
            $raw[CURLOPT_RESOLVE] = [self::pin($plan)];
        }
        $leaf['curl']  = $raw;
        $leaf['proxy'] = '';
        // Guzzle repeats some failed requests itself, for example when a server broke off its answer, and counts in this
        // option. A lease has one native attempt, so Guzzle has to report the failure instead of asking for another one.
        $leaf['_curl_retries'] = 2;
        // The plan holds only addresses of the chosen family. libcurl must not choose once more: it drops a
        // pin without an address of its family and asks the system resolver.
        unset($leaf['force_ip_resolve']);
        foreach (['on_headers', 'on_stats', 'on_trailers', 'progress'] as $name) {
            if (is_callable($leaf[$name] ?? null)) {
                $leaf[$name] = $this->ownCallback($leaf[$name]);
            }
        }
        $userStats        = $leaf['on_stats'];
        $allowed          = $plan->addresses;
        $leaf['on_stats'] = static function (TransferStats $stats) use ($userStats, $allowed, $factory): void {
            $primary = $stats->getHandlerStat('primary_ip');
            // Without a response the address is checked when libcurl names one. After a failed TLS handshake it may not.
            $connected = $stats->hasResponse() || !in_array($primary, [null, ''], true);
            if ($connected && (!is_string($primary) || !self::sameAddressIn($primary, $allowed))) {
                throw $factory->refuse();
            }
            if ($userStats !== null) {
                $userStats($stats);
            }
        };
        $inner       = $handler($plan->target->canonicalRequest, $leaf);
        $this->inner = $inner;
        // Body preparation may invoke caller callbacks and expire or cancel the grant.
        $this->engine->assertCurrent($plan, $this->context);
        if ($this->stopCancelled()) {
            $inner->cancel();

            return;
        }
        $inner->then(
            function (ResponseInterface $response): void {
                if ($this->outer->getState() === PromiseInterface::PENDING) {
                    $this->outer->resolve($response);
                }
                $this->release();
            },
            // The native handler settles the transfer with the failure of its completion, such as the check of the
            // connected address or a refused second native handle.
            $this->fail(...),
        );
    }

    /** The one way in which an attempt fails. The report comes last: whatever it does, the attempt is settled and released. */
    private function fail(mixed $reason): void
    {
        // The release drops the plan.
        $target = $this->plan?->target;
        if ($this->outer->getState() === PromiseInterface::PENDING) {
            $this->outer->reject(self::withItsCause($reason));
        }
        $this->release();
        if ($reason instanceof PolicyException) {
            $this->reportPolicyFailure($reason, $target);
        }
    }

    /**
     * The lease makes Guzzle give up after the only attempt. Guzzle then writes that it has sent the request three times,
     * that most likely its body is the cause, and that the debug option shows more. The text has to say what happened.
     */
    private static function withItsCause(mixed $reason): mixed
    {
        if ($reason instanceof RequestException && preg_match(self::ATTEMPTS_USED_UP, $reason->getMessage()) === 1) {
            // Error 65: the server asked for the body once more, for example with a new nonce for a digest login.
            $cause = str_starts_with($reason->getMessage(), 'cURL error 65:')
                ? 'cURL had to send the body of the request once more and was unable to rewind it'
                : 'The connection closed before a complete response header block was received';
            $text = new ReflectionProperty(Exception::class, 'message');
            $text->setValue($reason, preg_replace(self::ATTEMPTS_USED_UP, $cause, $reason->getMessage()));
        }

        return $reason;
    }

    private function release(): void
    {
        if ($this->done) {
            return;
        }
        if ($this->frames > 0) {
            $this->releasePending = true;

            return;
        }
        $this->releaseNow();
    }

    private function releaseNow(): void
    {
        $this->done = true;
        if ($this->handler instanceof CurlMultiHandler) {
            $method = RuntimeSupport::major() === 8 ? 'close' : '__destruct';

            self::nativeCleanupCallback($this->handler, $method)();
        }
        $this->handler = null;
        $this->inner   = null;
        $this->plan    = null;
        $this->request = null;
        $this->options = self::nativeOptions([]);
        $this->driver->release($this);
    }

    /** @return Closure():void */
    private static function nativeCleanupCallback(CurlMultiHandler $handler, string $method): Closure
    {
        $callback = [$handler, $method];
        if (!is_callable($callback)) {
            throw new LogicException('Unsupported native cleanup');
        }

        return static function () use ($callback): void {
            $callback();
        };
    }

    /**
     * A libcurl without IPv6 support uses only the IPv4 addresses of a pin. When there is none, a release before
     * 7.78.0 drops the pin and asks the system resolver, so the request could go to an address nobody checked.
     *
     * @param list<string> $approved
     */
    private static function assertReachable(array $approved): void
    {
        foreach ($approved as $address) {
            if (!str_contains($address, ':')) {
                return;
            }
        }
        ConnectionRuntime::assertPinSupported($approved);
    }

    private static function pin(ConnectionPlan $plan): string
    {
        if ($plan->addresses === []) {
            throw new PolicyException('resolution_unverified');
        }
        $addresses = [];
        foreach ($plan->addresses as $ip) {
            if (NativeOperation::attempt(static fn () => inet_pton($ip)) === false) {
                throw new PolicyException('resolution_unverified');
            }
            $addresses[] = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        }

        return $plan->target->host . ':' . $plan->target->port . ':' . implode(',', $addresses);
    }

    /** @param list<string> $addresses */
    private static function sameAddressIn(string $ip, array $addresses): bool
    {
        $binary = NativeOperation::attempt(static fn () => inet_pton($ip));
        if ($binary === false) {
            return false;
        }
        $connected = Cidr::unmapped($binary);
        foreach ($addresses as $allowed) {
            $candidate = NativeOperation::attempt(static fn () => inet_pton($allowed));
            if ($candidate !== false && Cidr::unmapped($candidate) === $connected) {
                return true;
            }
        }

        return false;
    }

    /** @phpstan-impure Stops and releases a cancelled transfer. */
    private function stopCancelled(): bool
    {
        if ($this->cancelled) {
            $this->release();

            return true;
        }

        return false;
    }

    private function planRequest(RequestInterface $request): ConnectionPlan
    {
        try {
            return $this->engine->plan($request, $this->context, OptionSanitizer::addressFamily($this->options), $this->correlationId);
        } catch (PolicyException $error) {
            $this->policyFailureReported = true;
            throw $error;
        }
    }

    /**
     * Reports the refusal that ended this attempt, after the attempt is settled. Until the attempt starts, each
     * refusal is one of its own request, and plan() has reported those it raised. Once it runs, code of the
     * caller can throw a refusal as well, such as that of a nested request. The request of this attempt was
     * allowed then, so only a refusal that the guard raises itself is reported.
     * A failure of the report cannot change the settled attempt; it must not leave the tick either, where
     * it would end the wait for another transfer.
     */
    private function reportPolicyFailure(PolicyException $error, ?Target $target): void
    {
        if ($this->policyFailureReported || $this->startedNetwork && $this->factory?->refusedWith($error) !== true) {
            return;
        }
        $this->policyFailureReported = true;
        try {
            $this->engine->reportDiagnostic($this->context, 'deny', $error->reasonCode(), $target, correlationId: $this->correlationId);
        } catch (Throwable) {
            // The refusal already settled the attempt; see above.
        }
    }
    /** @var NativeOptions */
    private array $options;

    /**
     * @param array<array-key,mixed> $options
     *
     * @return NativeOptions
     */
    private static function nativeOptions(array $options): array
    {
        $curl    = $options['curl'] ?? [];
        $headers = $options['on_headers'] ?? null;
        $stats   = $options['on_stats'] ?? null;
        if (!is_array($curl) || $headers !== null && !is_callable($headers) || $stats !== null && !is_callable($stats)) {
            throw new PolicyException('option_forbidden');
        }

        return array_replace($options, ['curl' => $curl, 'on_headers' => $headers, 'on_stats' => $stats]);
    }
}
