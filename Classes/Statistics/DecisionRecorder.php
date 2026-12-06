<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

use Closure;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Counts policy decisions in memory and stores the counters once, when the process ends.
 *
 * Recording observes decisions that have already been taken. It never throws, never sends
 * HTTP and stops for the rest of the process after the first storage failure.
 */
final class DecisionRecorder
{
    /** Distinct counters kept with their destination before further ones are folded. */
    public const MAX_KEYS = 200;

    /** A process that runs longer than this stores its counters on the next decision. */
    public const MAX_AGE_SECONDS = 300;

    /** One flush in this many also removes counters older than the retention period. */
    public const PRUNE_ODDS = 100;

    /** @var array<string,StatisticsEntry> */
    private array $buffer   = [];
    private bool $scheduled = false;
    private bool $flushing  = false;
    private bool $paused    = false;
    private int $dropped    = 0;
    private int $failures   = 0;
    private ?int $oldest    = null;

    /** @var Closure(callable():void):void */
    private readonly Closure $scheduler;

    /** @var Closure():int */
    private readonly Closure $now;

    /** @var Closure():bool */
    private readonly Closure $pruneNow;

    /**
     * @param (Closure(callable():void):void)|null $scheduler defers the final flush; defaults to a shutdown function
     * @param (Closure():int)|null                 $now       wall clock in seconds; defaults to time()
     * @param (Closure():bool)|null                $pruneNow  decides whether a flush also prunes
     */
    public function __construct(
        private readonly StatisticsConfiguration $configuration,
        private readonly ConfigurationLoader $loader,
        private readonly CallerResolverInterface $callers,
        private readonly DestinationIdentifier $destinations,
        private readonly StatisticsRepository $repository,
        private readonly LoggerInterface $logger,
        ?Closure $scheduler = null,
        ?Closure $now = null,
        ?Closure $pruneNow = null,
    ) {
        $this->scheduler = $scheduler ?? static function (callable $flush): void {
            register_shutdown_function($flush);
        };
        $this->now      = $now ?? time(...);
        $this->pruneNow = $pruneNow ?? static fn (): bool => self::pruneLottery(random_int(...));
    }

    /**
     * One flush in PRUNE_ODDS also prunes: true when the draw between 1 and PRUNE_ODDS is 1.
     *
     * @param Closure(int,int):int $random
     */
    public static function pruneLottery(Closure $random): bool
    {
        return $random(1, self::PRUNE_ODDS) === 1;
    }

    public function record(DecisionEvent $event): void
    {
        if ($this->paused) {
            return;
        }
        try {
            $settings = $this->configuration->settings();
            if (!$settings->enabled) {
                return;
            }
            $caller = $this->callers->resolve();
            if ($caller === null) {
                return;
            }
            $this->add($this->entry($event, $caller, $settings->recordDestinations));
            $oldest = $this->oldest;
            if ($oldest !== null && ($this->now)() - $oldest >= self::MAX_AGE_SECONDS) {
                $this->flush();
            }
        } catch (Throwable) {
            ++$this->dropped;
        }
    }

    /**
     * Stores and empties the buffer. Safe to call at any time, including during shutdown.
     * Inside a database transaction of the calling code nothing is written: the counters stay
     * in the buffer for a later call.
     */
    public function flush(): void
    {
        if ($this->flushing || $this->buffer === [] || $this->repository->inTransaction()) {
            return;
        }
        $this->flushing = true;
        $entries        = $this->buffer;
        $this->buffer   = [];
        $this->oldest   = null;
        try {
            $settings = $this->configuration->settings();
            $this->dropped += $this->repository->add($entries, $settings->maxRowsPerHour);
            if (($this->pruneNow)()) {
                $this->repository->prune(($this->now)() - $settings->retentionDays * 86400);
            }
        } catch (Throwable $error) {
            $this->paused = true;
            ++$this->failures;
            foreach ($entries as $entry) {
                $this->dropped += $entry->hits;
            }
            $this->report($error);
        }
        $this->flushing = false;
    }

    /** @return array{buffered:int,dropped:int,failures:int,paused:bool} */
    public function metrics(): array
    {
        return [
            'buffered' => count($this->buffer),
            'dropped'  => $this->dropped,
            'failures' => $this->failures,
            'paused'   => $this->paused,
        ];
    }

    private function add(StatisticsEntry $entry): void
    {
        $key = $this->slot($entry);
        if (!isset($this->buffer[$key]) && count($this->buffer) >= self::MAX_KEYS) {
            $entry = $entry->folded();
            $key   = $this->slot($entry);
            if (!isset($this->buffer[$key]) && count($this->buffer) >= 2 * self::MAX_KEYS) {
                ++$this->dropped;

                return;
            }
        }
        $this->buffer[$key] = isset($this->buffer[$key]) ? $this->buffer[$key]->merged($entry) : $entry;
        $this->oldest ??= ($this->now)();
        if (!$this->scheduled) {
            $this->scheduled = true;
            ($this->scheduler)($this->flush(...));
        }
    }

    /** A counter is kept per hour: the same decision in another hour is another counter. */
    private function slot(StatisticsEntry $entry): string
    {
        return sprintf('%d:%s', $entry->bucket, $entry->key());
    }

    private function entry(DecisionEvent $event, string $caller, bool $recordDestination): StatisticsEntry
    {
        $time = strtotime($event->time);
        if ($time === false || $time <= 0) {
            $time = ($this->now)();
        }
        $decision = in_array($event->decision, ['allow', 'deny', 'would_deny', 'unverifiable'], true) ? $event->decision : 'unverifiable';
        $reason   = '';
        if ($event->reasonCode !== null) {
            $reason = in_array($event->reasonCode, PolicyException::REASONS, true) ? $event->reasonCode : 'configuration_invalid';
        }
        $profile = '';
        if ($event->profileId !== null && isset($this->loader->load()->data['endpoints'][$event->profileId])) {
            $profile = $event->profileId;
        }
        [$host, $hostMode] = $recordDestination ? $this->destinations->identify($event->host) : ['', StatisticsEntry::HOST_NONE];

        return new StatisticsEntry(
            $time - $time % 3600,
            preg_match('~^[A-Za-z0-9_.-]{1,60}(?:/[A-Za-z0-9_.-]{1,60})?$~D', $caller) === 1 ? $caller : CallerResolver::UNKNOWN,
            $host,
            $hostMode,
            in_array($event->scheme, ['http', 'https'], true) ? $event->scheme : '',
            $event->port !== null && $event->port >= 1 && $event->port <= 65535 ? $event->port : 0,
            in_array($event->mode, ['enforce', 'observe', 'disabled'], true) ? $event->mode : 'enforce',
            $decision,
            $reason,
            $profile,
            $event->addressClass !== null && preg_match('/^[a-zA-Z0-9_+-]{1,64}$/D', $event->addressClass) === 1 ? $event->addressClass : '',
            1,
            $time,
            $time,
        );
    }

    private function report(Throwable $error): void
    {
        try {
            $this->logger->warning(
                'HTTP Guard decision statistics could not be stored; recording is paused for this process.',
                ['exception' => $error::class, 'code' => $error->getCode()],
            );
        } catch (Throwable) {
            // A log writer that fails must not reach the request either.
        }
    }
}
