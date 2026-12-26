<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures;

use Closure;
use DateTimeImmutable;
use GuzzleHttp\Exception\{RequestException, ResponseException};
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Netresearch\HttpGuard\{AddressClassifier, ClockInterface, DecisionEvent, DecisionReporterInterface, GuardConfig, PolicyEngine, PolicyRegistry, Resolution, ResolverInterface, TargetNormalizer};
use Netresearch\HttpGuard\Transport\RuntimeSupport;
use Psr\Http\Message\{RequestInterface, ResponseInterface};
use Throwable;

/**
 * Fixed ABI double for the native leaf only. Promises, graph metadata and policy stay real.
 *
 * Like the native handler, a tick first runs the promise queue, so callbacks of other transfers
 * run inside it. The duringTick hook stands for such queue work. Caller callbacks (on_headers,
 * progress, on_trailers, on_stats) stand for callbacks the native layer invokes. As there, a
 * failure of such a callback settles the transfer: a failure of on_headers or on_trailers, and on
 * Guzzle 8 one of progress, rejects it wrapped in the exception Guzzle uses, and a failure of
 * on_stats rejects it as it is. On Guzzle 7 a failure of progress rejects it as it is from 7.17.5
 * on; before, it leaves the tick, which progressLeavesTick stands for. libcurl reports progress
 * once more while it removes a connected transfer; emitProgressOnCancel stands for that.
 */
final class OfflineCurlMultiHandler
{
    /** @var list<self> */
    public static array $instances             = [];
    public static ?Closure $duringInvoke       = null;
    public static ?Closure $duringTick         = null;
    public static ?Closure $duringCleanup      = null;
    public static ?Throwable $constructorError = null;
    public static ?Throwable $tickError        = null;
    public static bool $autoResolve            = true;
    public static bool $reject                 = false;
    public static mixed $reason                = null;
    public static mixed $primaryIp             = '8.8.8.8';
    public static bool $statsHaveResponse      = true;
    public static bool $emitHeaders            = true;
    public static bool $emitStats              = true;
    public static bool $drainAfterCompletion   = false;
    public static bool $emitProgressOnCancel   = false;
    public static bool $progressLeavesTick     = false;

    public array $leaf                 = [];
    public ?RequestInterface $request  = null;
    public ?Promise $inner             = null;
    public ?TransferStats $stats       = null;
    public ?Throwable $callbackFailure = null;
    public ResponseInterface $response;
    public int $ticks             = 0;
    public int $cancellations     = 0;
    public int $closes            = 0;
    public int $destructors       = 0;
    public bool $insideTick       = false;
    public array $closeInsideTick = [];
    public bool $insideCancel     = false;

    public function __construct(public array $constructorOptions = [])
    {
        if (self::$constructorError instanceof Throwable) {
            throw self::$constructorError;
        }
        $this->response    = new Response(200, [], 'offline lifecycle response');
        self::$instances[] = $this;
    }

    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $this->request = $request;
        $this->leaf    = $options;
        $this->inner   = new Promise(
            null,
            function (): void {
                ++$this->cancellations;
                $this->insideCancel = true;
                try {
                    if (self::$emitProgressOnCancel && isset($this->leaf['progress'])) {
                        $this->leaf['progress'](0, 0, 0, 0);
                    }
                } finally {
                    $this->insideCancel = false;
                }
            },
        );
        if (self::$duringInvoke instanceof Closure) {
            (self::$duringInvoke)($this);
        }

        return $this->inner;
    }

    public function tick(): void
    {
        ++$this->ticks;
        $outer            = $this->insideTick;
        $this->insideTick = true;
        try {
            Utils::queue()->run();
            if (self::$duringTick instanceof Closure) {
                (self::$duringTick)($this);
            }
            if (self::$tickError instanceof Throwable) {
                throw self::$tickError;
            }
            if (!self::$autoResolve || $this->inner?->getState() !== PromiseInterface::PENDING) {
                return;
            }
            if (self::$emitHeaders && isset($this->leaf['on_headers'])) {
                $this->callback('on_headers', $this->response, 'native-header-context');
            }
            if ($this->callbackFailure === null && isset($this->leaf['progress'])) {
                $this->callback('progress', 0, 0, 0, 0);
            }
            if ($this->callbackFailure === null && isset($this->leaf['on_trailers'])) {
                $this->callback('on_trailers', [], $this->response, $this->request);
            }
            $this->stats = new TransferStats(
                $this->request,
                self::$statsHaveResponse ? $this->response : null,
                0.25,
                null,
                ['primary_ip' => self::$primaryIp],
            );
            if (self::$emitStats) {
                try {
                    $this->leaf['on_stats']($this->stats);
                } catch (Throwable $error) {
                    $this->callbackFailure = $error;
                }
            }
            if ($this->inner->getState() === PromiseInterface::PENDING) {
                if ($this->callbackFailure instanceof Throwable) {
                    $this->inner->reject($this->callbackFailure);
                } elseif (self::$reject) {
                    $this->inner->reject(self::$reason);
                } else {
                    $this->inner->resolve($this->response);
                }
            }
            if (self::$drainAfterCompletion) {
                // The native handler runs completion callbacks inside the tick that surfaced them.
                Utils::queue()->run();
            }
        } finally {
            $this->insideTick = $outer;
        }
    }

    private function callback(string $name, mixed ...$arguments): void
    {
        try {
            $this->leaf[$name](...$arguments);
        } catch (Throwable $error) {
            $major = RuntimeSupport::major();
            if ($name === 'progress' && $major !== 8) {
                if (self::$progressLeavesTick) {
                    throw $error;
                }
                $this->callbackFailure = $error;

                return;
            }
            $message               = 'An error was encountered during the ' . $name . ' event';
            $this->callbackFailure = match (true) {
                $major !== 8         => new RequestException($message, $this->request, $this->response, $error),
                $name === 'progress' => new RequestException($message, $this->request, 0, $error),
                default              => new ResponseException($message, $this->request, $this->response, $error),
            };
        }
    }

    public function close(): void
    {
        ++$this->closes;
        $this->closeInsideTick[]     = $this->insideTick;
        $this->cleanupInsideCancel[] = $this->insideCancel;
        if (self::$duringCleanup instanceof Closure) {
            (self::$duringCleanup)();
        }
    }

    public function __destruct()
    {
        ++$this->destructors;
        $this->destructorInsideTick[] = $this->insideTick;
        $this->cleanupInsideCancel[]  = $this->insideCancel;
        if (self::$duringCleanup instanceof Closure) {
            (self::$duringCleanup)();
        }
    }
    public array $destructorInsideTick = [];
    public array $cleanupInsideCancel  = [];
}

final class LifecycleClock implements ClockInterface
{
    public int $seconds        = 0;
    public ?Closure $duringNow = null;

    public function now(): DateTimeImmutable
    {
        if ($this->duringNow instanceof Closure) {
            ($this->duringNow)();
        }

        return (new DateTimeImmutable('2026-10-10T00:00:00Z'))->modify('+' . $this->seconds . ' seconds');
    }

    public function monotonic(): float
    {
        return $this->seconds;
    }
}
final class LifecycleResolver implements ResolverInterface
{
    public array $addresses        = ['8.8.8.8'];
    public array $calls            = [];
    public ?Closure $duringResolve = null;

    public function resolve(string $host): Resolution
    {
        $this->calls[] = $host;
        if ($this->duringResolve instanceof Closure) {
            ($this->duringResolve)();
        }

        return new Resolution($this->addresses, 'offline-lifecycle-fixture', 5, 'fixed-lifecycle-generation');
    }
}
final class LifecycleReporter implements DecisionReporterInterface
{
    public array $events          = [];
    public ?Closure $duringReport = null;

    public function report(DecisionEvent $event): void
    {
        $this->events[] = $event;
        if ($this->duringReport instanceof Closure) {
            ($this->duringReport)($event);
        }
    }
}
final readonly class LifecyclePolicy
{
    public LifecycleClock $clock;
    public LifecycleResolver $resolver;
    public LifecycleReporter $reporter;
    public GuardConfig $config;
    public PolicyRegistry $registry;
    public PolicyEngine $engine;

    public function __construct(?string $redirects = null, bool $expiring = false, ?string $mode = null, ?int $maxRedirects = null)
    {
        $this->clock    = new LifecycleClock();
        $this->resolver = new LifecycleResolver();
        $this->reporter = new LifecycleReporter();
        $data           = [];
        if ($mode !== null) {
            $data['mode'] = $mode;
        }
        if ($maxRedirects !== null) {
            $data['redirects'] = ['max' => $maxRedirects];
        }
        if ($redirects !== null || $expiring) {
            $data['endpoints']['fixture'] = [
                'origin'       => 'https://public.example',
                'allowedCidrs' => ['8.8.8.8/32'],
                'methods'      => ['GET'],
                'purpose'      => 'Offline lifecycle contract',
                'owner'        => 'tests',
                'redirects'    => $redirects ?? 'same-origin',
                'expiresAt'    => $expiring ? '2026-10-10T00:00:01Z' : null,
            ];
        }
        $this->config   = GuardConfig::fromArray($data);
        $this->registry = new PolicyRegistry($this->config, $this->clock);
        $this->engine   = new PolicyEngine(
            new TargetNormalizer(),
            new AddressClassifier(),
            $this->resolver,
            $this->registry,
            $this->clock,
            $this->reporter,
        );
    }
}
