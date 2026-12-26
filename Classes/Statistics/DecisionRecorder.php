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
use Throwable;
use TYPO3\CMS\Core\Log\LogManagerInterface;

/**
 * Counts policy decisions in memory and stores the counters once, when the process ends.
 * The shutdown hook is registered when the recorder is created. A decision that a later
 * shutdown function or a destructor takes is therefore stored at once, and so are decisions
 * that the final write itself causes, up to FINAL_ROUNDS writes.
 *
 * Recording observes decisions that have already been taken. It never throws, never sends
 * HTTP and pauses for RETRY_SECONDS after a storage failure. Decisions it could not count are
 * reported to the log: the first loss at once, later ones when the process ends. Only the
 * decisions taken during a pause are in no entry: the log says that recording is paused, not
 * how many decisions it missed.
 *
 * A worker that waits for messages takes no decision that could store its counters. It calls
 * flushDue() between two messages, see FlushStatisticsListener.
 *
 * @internal
 */
final class DecisionRecorder
{
    /**
     * Counters kept with their destination before further ones are folded: this many for
     * allowed decisions and as many again for all other decisions. Allowed requests can
     * therefore not use up the room of the decisions that failed the policy, and counters
     * without a destination use up none of it.
     */
    public const MAX_KEYS = 200;

    /** A process that runs longer than this stores its counters on the next decision or call of flushDue(). */
    public const MAX_AGE_SECONDS = 300;

    /** Seconds after a storage failure until a process that still runs records again. */
    public const RETRY_SECONDS = 900;

    /**
     * Expired hours a process removes at most when it stores the first counter of an hour.
     * The command "http-guard:statistics-prune" removes all of them.
     */
    public const PRUNE_HOURS = 6;

    /**
     * Writes at the end of the process: the first one, and further ones for decisions that a
     * write caused, for example through a guarded request of a log writer. What is still held
     * after the last one is lost.
     */
    public const FINAL_ROUNDS = 3;

    private const NOTHING_HELD = ['allowed' => 0, 'other' => 0];

    /** @var array<string,StatisticsEntry> */
    private array $buffer = [];

    /** @var array{allowed:int,other:int} counters in the buffer: of allowed decisions and of all others */
    private array $held = self::NOTHING_HELD;

    /** @var array{allowed:int,other:int} the counters among them that have a destination */
    private array $specific    = self::NOTHING_HELD;
    private bool $ending       = false;
    private bool $flushing     = false;
    private bool $paused       = false;
    private int $pausedAt      = 0;
    private bool $lossReported = false;
    private bool $accounting   = false;
    private int $dropped       = 0;

    /** Lost decisions that a log entry states already. */
    private int $reported = 0;
    private int $failures = 0;
    private ?int $oldest  = null;

    /** The process that the buffer and the numbers above belong to. */
    private int|false $process;

    /** @var Closure():int */
    private readonly Closure $now;

    /**
     * @param (Closure(callable():void):void)|null $scheduler registers the hook for the end of the process; defaults to a shutdown function
     * @param (Closure():int)|null                 $now       wall clock in seconds; defaults to time()
     */
    public function __construct(
        private readonly StatisticsConfiguration $configuration,
        private readonly ConfigurationLoader $loader,
        private readonly CallerResolverInterface $callers,
        private readonly DestinationIdentifier $destinations,
        private readonly StatisticsRepository $repository,
        private readonly LogManagerInterface $logs,
        ?Closure $scheduler = null,
        ?Closure $now = null,
    ) {
        $this->now     = $now ?? time(...);
        $this->process = getmypid();
        $scheduler ??= static function (callable $hook): void {
            register_shutdown_function($hook);
        };
        // Registered now and not with the first decision: a shutdown function that a destructor
        // registers after PHP ran its shutdown functions never runs.
        $scheduler(function (): void {
            // From here on the process is ending: nothing will flush a later decision.
            $this->ending = true;
            if (preg_match('/^(Allowed memory size|Out of memory)/', error_get_last()['message'] ?? '') === 1) {
                // What is left does not suffice for a write or a log entry, and a second memory error
                // would keep PHP from running the shutdown functions of the application.
                $this->paused = true;
                $this->clear();

                return;
            }
            $this->flush();
            $this->account();
        });
    }

    public function record(DecisionEvent $event): void
    {
        if ($this->paused && ($this->ending || ($this->now)() - $this->pausedAt < self::RETRY_SECONDS)) {
            return;
        }
        $this->paused = false;
        try {
            $this->own();
            $settings = $this->configuration->settings();
            if (!$settings->enabled) {
                return;
            }
            $caller = $this->callers->resolve();
            if ($caller === null) {
                return;
            }
            $this->add($this->entry($event, $caller, $settings->recordDestinations));
            if ($this->ending) {
                $this->flush();
            } else {
                $this->flushDue();
            }
        } catch (Throwable) {
            ++$this->dropped;
        }
    }

    /** Stores the counters once the oldest of them has waited long enough. For the loop of a long-running process. */
    public function flushDue(): void
    {
        $oldest = $this->oldest;
        if ($oldest !== null && ($this->now)() - $oldest >= self::MAX_AGE_SECONDS) {
            $this->flush();
        }
    }

    /**
     * Stores and empties the buffer. Safe to call at any time, including during shutdown.
     * Inside a database transaction of the calling code nothing is written: the counters stay
     * in the buffer for a later call, and are lost if the process ends meanwhile.
     */
    public function flush(): void
    {
        $this->own();
        if ($this->flushing || $this->buffer === []) {
            return;
        }
        $this->flushing = true;
        $round          = 0;
        // At the end of the process nothing flushes later: what a write caused is written next.
        while ($this->buffer !== [] && ++$round <= ($this->ending ? self::FINAL_ROUNDS : 1) && !$this->repository->inTransaction()) {
            $this->store();
        }
        if ($this->ending && $this->buffer !== []) {
            // Held in a transaction of the calling code, or caused by the last write: lost.
            $this->dropped += $this->hits($this->buffer);
            $this->clear();
        }
        $this->flushing = false;
        $this->account();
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

    /** Writes the buffer once. Whatever did not reach the table is lost; what was stored before a failure is not. */
    private function store(): void
    {
        $entries = $this->buffer;
        $this->clear();
        $tally = new StoreTally();
        try {
            $settings = $this->configuration->settings();
            $this->repository->add($entries, $settings->maxRowsPerHour, $tally);
        } catch (Throwable $error) {
            $this->paused   = true;
            $this->pausedAt = ($this->now)();
            ++$this->failures;
            // Recording stops here, so the decisions taken during the write are lost as well.
            $lost = $this->hits($entries) - $tally->stored + $this->hits($this->buffer);
            $this->clear();
            $this->dropped += $lost;
            $this->reported += $lost;
            $this->report(
                'HTTP Guard decision statistics could not be stored; recording is paused.',
                ['exception' => $error::class, 'code' => $error->getCode(), 'decisions' => $lost],
            );

            return;
        }
        $this->dropped += $this->hits($entries) - $tally->stored;
        if ($tally->opened) {
            // A new hour began: remove a bounded number of expired hours in passing.
            $this->prune($settings);
        }
    }

    /** Housekeeping: a failure leaves the stored counters and the recording as they are. */
    private function prune(StatisticsSettings $settings): void
    {
        try {
            $this->repository->prune(($this->now)() - $settings->retentionDays * 86400, self::PRUNE_HOURS);
        } catch (Throwable $error) {
            $this->report(
                'HTTP Guard decision statistics: expired hours could not be removed. The counters were stored.',
                ['exception' => $error::class, 'code' => $error->getCode()],
            );
        }
    }

    /**
     * Logs the decisions that were lost and that no log entry states yet: the first time at
     * once, later ones when the process ends. The numbers of all entries add up to the losses,
     * except for decisions that the last entry causes itself: a log writer that sends entries
     * with guarded requests would otherwise cause one entry after the other.
     */
    private function account(): void
    {
        $unreported = $this->dropped - $this->reported;
        if ($this->accounting || $unreported <= 0 || ($this->lossReported && !$this->ending)) {
            return;
        }
        $this->accounting   = true;
        $this->lossReported = true;
        $this->reported     = $this->dropped;
        $this->report(
            'HTTP Guard decision statistics are incomplete: decisions of this process were not counted.',
            ['decisions' => $unreported],
        );
        $this->accounting = false;
    }

    /**
     * A forked process inherits the buffer of its parent. The parent stores and reports what it
     * holds; the child counts only what it decides itself.
     */
    private function own(): void
    {
        $process = getmypid();
        if ($process === $this->process) {
            return;
        }
        $this->process      = $process;
        $this->dropped      = 0;
        $this->reported     = 0;
        $this->lossReported = false;
        $this->clear();
    }

    private function clear(): void
    {
        $this->buffer   = [];
        $this->held     = self::NOTHING_HELD;
        $this->specific = self::NOTHING_HELD;
        $this->oldest   = null;
    }

    /** @param array<StatisticsEntry> $entries */
    private function hits(array $entries): int
    {
        return array_sum(array_map(static fn (StatisticsEntry $entry): int => $entry->hits, $entries));
    }

    private function add(StatisticsEntry $entry): void
    {
        $key = $this->slot($entry);
        if (!isset($this->buffer[$key])) {
            $kind = $entry->violation() ? 'other' : 'allowed';
            if ($entry->specific() && $this->specific[$kind] >= self::MAX_KEYS) {
                $entry = $entry->folded();
                $key   = $this->slot($entry);
            }
            if (!isset($this->buffer[$key])) {
                if ($this->held[$kind] >= 2 * self::MAX_KEYS) {
                    ++$this->dropped;

                    return;
                }
                ++$this->held[$kind];
                if ($entry->specific()) {
                    ++$this->specific[$kind];
                }
            }
        }
        $this->buffer[$key] = isset($this->buffer[$key]) ? $this->buffer[$key]->merged($entry) : $entry;
        $this->oldest ??= ($this->now)();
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
        $policy     = $this->loader->load();
        $profile    = $event->profileId ?? '';
        $connection = $policy->connections[$profile] ?? null;
        if ($connection === null && !isset($policy->data['endpoints'][$profile])) {
            $profile = '';
        }
        [$host, $hostMode] = $recordDestination ? $this->destinations->identify($event->host) : ['', StatisticsEntry::HOST_NONE];

        return new StatisticsEntry(
            StatisticsEntry::hour($time),
            preg_match('~^[A-Za-z0-9_.-]{1,60}(?:/[A-Za-z0-9_.-]{1,60})?$~D', $caller) === 1 ? $caller : CallerResolver::UNKNOWN,
            $host,
            $hostMode,
            // As in the decision log: another scheme is only recorded as the configured one of a connection profile.
            $event->scheme !== null && in_array($event->scheme, ['http', 'https', $connection['scheme'] ?? null], true) ? $event->scheme : '',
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
            // TYPO3 creates the log writers with the logger, so the logger has to wait for the first message: the recorder
            // exists before the guard is registered, and a writer may take an HTTP client when it is created.
            $this->logs->getLogger(self::class)->warning($message, $context);
        } catch (Throwable) {
            // A log writer that fails or cannot be created must not reach the request either.
        }
    }
}
