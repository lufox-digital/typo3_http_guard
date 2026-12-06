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
 * A decision that is taken after that, in a later shutdown function or a destructor, is
 * stored at once.
 *
 * Recording observes decisions that have already been taken. It never throws, never sends
 * HTTP and stops for the rest of the process after the first storage failure.
 */
final class DecisionRecorder
{
    /**
     * Counters kept with their destination before further ones are folded: this many for
     * allowed decisions and as many again for all other decisions. Allowed requests can
     * therefore not use up the room of the decisions that failed the policy.
     */
    public const MAX_KEYS = 200;

    /** A process that runs longer than this stores its counters on the next decision. */
    public const MAX_AGE_SECONDS = 300;

    /** One flush in this many also removes counters older than the retention period. */
    public const PRUNE_ODDS = 100;

    private const NOTHING_HELD = ['allowed' => 0, 'other' => 0];

    /** @var array<string,StatisticsEntry> */
    private array $buffer = [];

    /** @var array{allowed:int,other:int} counters in the buffer: of allowed decisions and of all others */
    private array $held        = self::NOTHING_HELD;
    private bool $scheduled    = false;
    private bool $ending       = false;
    private bool $flushing     = false;
    private bool $paused       = false;
    private bool $lossReported = false;
    private int $dropped       = 0;
    private int $failures      = 0;
    private ?int $oldest       = null;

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
            if ($this->ending || ($oldest !== null && ($this->now)() - $oldest >= self::MAX_AGE_SECONDS)) {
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
        $this->held     = self::NOTHING_HELD;
        $this->oldest   = null;
        $tally          = new StoreTally();
        $failure        = null;
        try {
            $settings = $this->configuration->settings();
            $this->repository->add($entries, $settings->maxRowsPerHour, $tally);
            if (($this->pruneNow)()) {
                $this->repository->prune(($this->now)() - $settings->retentionDays * 86400);
            }
        } catch (Throwable $error) {
            $failure      = $error;
            $this->paused = true;
            ++$this->failures;
        }
        // Whatever did not reach the table is lost; what was stored before a failure is not.
        $lost = array_sum(array_map(static fn (StatisticsEntry $entry): int => $entry->hits, $entries)) - $tally->stored;
        $this->dropped += $lost;
        if ($failure instanceof Throwable) {
            $this->report(
                'HTTP Guard decision statistics could not be stored; recording is paused for this process.',
                ['exception' => $failure::class, 'code' => $failure->getCode(), 'decisions' => $lost],
            );
        } elseif ($this->dropped > 0 && !$this->lossReported) {
            $this->lossReported = true;
            $this->report(
                'HTTP Guard decision statistics are incomplete: decisions of this process were not counted.',
                ['decisions' => $this->dropped],
            );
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
        if (!isset($this->buffer[$key])) {
            $kind = $entry->violation() ? 'other' : 'allowed';
            if ($entry->specific() && $this->held[$kind] >= self::MAX_KEYS) {
                $entry = $entry->folded();
                $key   = $this->slot($entry);
            }
            if (!isset($this->buffer[$key])) {
                if ($this->held[$kind] >= 2 * self::MAX_KEYS) {
                    ++$this->dropped;

                    return;
                }
                ++$this->held[$kind];
            }
        }
        $this->buffer[$key] = isset($this->buffer[$key]) ? $this->buffer[$key]->merged($entry) : $entry;
        $this->oldest ??= ($this->now)();
        if (!$this->scheduled) {
            $this->scheduled = true;
            ($this->scheduler)(function (): void {
                // From here on the process is ending: nothing will flush a later decision.
                $this->ending = true;
                $this->flush();
            });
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

    /** @param array<string,mixed> $context */
    private function report(string $message, array $context): void
    {
        try {
            $this->logger->warning($message, $context);
        } catch (Throwable) {
            // A log writer that fails must not reach the request either.
        }
    }
}
