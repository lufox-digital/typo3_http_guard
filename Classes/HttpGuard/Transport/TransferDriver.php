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
        // A by-value foreach walks the registrations as they were when the tick began.
        foreach ($this->leases as $lease) {
            $lease->tick();
        }
        Utils::queue()->run();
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
            }
        } finally {
            $this->awaited = $outer;
        }
        Utils::queue()->run();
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

    /** @return array{created:int,released:int,active:int,peak:int,nativeConstructed:int} */
    public function counters(): array
    {
        return [
            'created'           => $this->created,
            'released'          => $this->released,
            'active'            => count($this->leases),
            'peak'              => $this->peak,
            'nativeConstructed' => $this->nativeConstructed,
        ];
    }
    private int $nativeConstructed = 0;

    public function nativeConstructed(): void
    {
        ++$this->nativeConstructed;
    }
}
