<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use LogicException;
use Throwable;
use WeakMap;

/** @internal */
final class TransferDriver implements TransferDriverInterface
{
    private const POLL_SELECT_SECONDS    = 0.001;
    private const AWAITED_SELECT_SECONDS = 0.01;

    /** @var array<int,TransferLease> */
    private array $leases           = [];
    private int $created            = 0;
    private int $released           = 0;
    private int $peak               = 0;
    private ?TransferLease $awaited = null;

    /** @var WeakMap<self,true> */
    private readonly WeakMap $clients;

    public function __construct()
    {
        $this->clients = new WeakMap();
    }

    /**
     * A driver for one of the clients that share the handlers of the guard, as all clients of TYPO3 do.
     *
     * As with Guzzle's own handler, a client that waits then drives its own transfers only. A request whose promise was
     * dropped, for example by an exception, is not sent because other code waits for a request of its own. The handler
     * stack of the client holds this driver, and the driver holds the transfers, so they are gone when the client is.
     */
    public function forClient(): self
    {
        $client                 = new self();
        $this->clients[$client] = true;

        return $client;
    }

    public function register(TransferLease $lease): void
    {
        $this->leases[spl_object_id($lease)] = $lease;
        ++$this->created;
        $this->peak = max($this->peak, count($this->leases));
    }

    public function release(TransferLease $lease): void
    {
        if (isset($this->leases[spl_object_id($lease)])) {
            unset($this->leases[spl_object_id($lease)]);
            ++$this->released;
        }
    }

    public function tick(): void
    {
        $leases = $this->registered();
        // A lookup blocks the process, while the timeouts of running transfers go on. So the names of all waiting
        // transfers are resolved before the first of them starts.
        foreach ($leases as $lease) {
            $lease->prepare();
        }
        foreach ($leases as $lease) {
            $lease->tick();
        }
        Utils::queue()->run();
    }

    /** @return list<TransferLease> the registrations at this moment, with those of the clients */
    private function registered(): array
    {
        $leases = array_values($this->leases);
        foreach ($this->clients as $client => $ignored) {
            array_push($leases, ...$client->registered());
        }

        return $leases;
    }

    public function waitFor(TransferLease $lease): void
    {
        $outer         = $this->awaited;
        $this->awaited = $lease;
        try {
            while ($lease->pending()) {
                if ($lease->busy()) {
                    // The running preparation or native callback has to return before the attempt
                    // can progress. The failure rejects its promise, so nothing may continue behind it.
                    $lease->abandon();
                    throw new LogicException('A transfer cannot be awaited while it is being prepared or one of its callbacks is running');
                }
                try {
                    $this->tick();
                } catch (Throwable $error) {
                    // A failure that leaves the promise queue ends this wait, and the promise library
                    // rejects the awaited attempt with it. Nothing may continue behind that rejection.
                    $lease->abandon();
                    throw $error;
                }
                $this->rest($lease);
            }
        } finally {
            $this->awaited = $outer;
        }
        Utils::queue()->run();
    }

    /** Sleeps, a second at most, while the awaited transfer and all others that can be driven wait for their delay. */
    private function rest(TransferLease $awaited): void
    {
        $seconds = $awaited->pending() ? min(1.0, $awaited->startsIn()) : 0.0;
        foreach ($this->leases as $lease) {
            if ($lease->pending() && !$lease->busy()) {
                $seconds = min($seconds, $lease->startsIn());
            }
        }
        if ($seconds > 0) {
            usleep((int) ceil($seconds * 1e6));
        }
    }

    /**
     * Seconds the native select of an attempt that is being prepared may block while it is idle.
     *
     * Each attempt owns its multi handle, so one select cannot watch the sockets of another attempt.
     * Only an attempt that its caller awaits synchronously while no other attempt is pending waits for
     * socket activity; the caller cannot do anything else until it settles. Every other attempt keeps
     * the short poll. The value is fixed when the handle is built: an attempt that a callback starts
     * later, while the awaited one already waits, is ticked up to that wait later in each round.
     */
    public function selectTimeout(TransferLease $lease): float
    {
        if ($this->awaited !== $lease) {
            return self::POLL_SELECT_SECONDS;
        }
        foreach ($this->leases as $other) {
            if ($other !== $lease && $other->promise()->getState() === PromiseInterface::PENDING) {
                return self::POLL_SELECT_SECONDS;
            }
        }

        return self::AWAITED_SELECT_SECONDS;
    }

    /**
     * The counters of this driver and of the clients that still exist. The peak is the highest one of a single client.
     *
     * @return array{created:int,released:int,active:int,peak:int,nativeConstructed:int}
     */
    public function counters(): array
    {
        $counters = [
            'created'           => $this->created,
            'released'          => $this->released,
            'active'            => count($this->leases),
            'peak'              => $this->peak,
            'nativeConstructed' => $this->nativeConstructed,
        ];
        foreach ($this->clients as $client => $ignored) {
            $of       = $client->counters();
            $counters = [
                'created'           => $counters['created'] + $of['created'],
                'released'          => $counters['released'] + $of['released'],
                'active'            => $counters['active'] + $of['active'],
                'peak'              => max($counters['peak'], $of['peak']),
                'nativeConstructed' => $counters['nativeConstructed'] + $of['nativeConstructed'],
            ];
        }

        return $counters;
    }
    private int $nativeConstructed = 0;

    public function nativeConstructed(): void
    {
        ++$this->nativeConstructed;
    }
}
