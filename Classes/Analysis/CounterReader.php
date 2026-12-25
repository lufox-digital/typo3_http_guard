<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

use Netresearch\HttpGuard\ClockInterface;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;
use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the stored counters for the control center. A query that fails gives an empty result,
 * and storage() then tells that the figures are not available: ask it last.
 *
 * @internal
 *
 * @phpstan-type Storage array{enabled:bool,available:bool,table:bool,rows:int,oldest:?int,newest:?int,retentionDays:int,maxRowsPerHour:int,recordDestinations:bool,destinationSource:string,destinationKey:string,guardMode:string,policyRevision:string}
 */
final class CounterReader
{
    /** Counters read for one analysis; more than this marks the result as truncated. */
    public const LIMIT = 20000;

    /** @var array<int,Counters> first hour => counters */
    private array $counters = [];

    /** @var array<int,array<string,int>>|null */
    private ?array $hours = null;

    /** The first query that failed. What the control center shows is incomplete then. */
    private ?Throwable $failure = null;

    public function __construct(
        private readonly StatisticsRepository $repository,
        private readonly StatisticsConfiguration $configuration,
        private readonly ConfigurationLoader $loader,
        private readonly DestinationIdentifier $destinations,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly int $limit = self::LIMIT,
    ) {}

    /**
     * State of the statistics store. "available" is false when a query failed, here or before,
     * and "table" is false when the reason is a table that is missing or lacks a column.
     * "guardMode" is the configured mode of the guard, empty when the configuration is invalid.
     * Counting the rows reads the whole table. Without $size the table is only probed: "rows"
     * and "newest" are then not determined, which is enough for most views.
     *
     * @return Storage
     */
    public function storage(bool $size): array
    {
        $settings = $this->configuration->settings();
        $summary  = ['rows' => 0, 'oldest' => null, 'newest' => null];
        try {
            $summary = $size ? $this->repository->summary() : ['oldest' => $this->repository->firstHour()] + $summary;
        } catch (Throwable $error) {
            $this->failure ??= $error;
        }
        try {
            $policy   = $this->loader->load();
            $mode     = $policy->mode;
            $revision = $policy->revision;
            // The name of the variable that holds the key, not the key.
            $key = $policy->data['logging']['hostHmacKeyEnv'] ?? '';
        } catch (Throwable) {
            [$mode, $revision, $key] = ['', '', ''];
        }

        return [
            'enabled'            => $settings->enabled,
            'available'          => !$this->failure instanceof Throwable,
            'table'              => !$this->failure instanceof Throwable || !$this->tableIsOutdated($this->failure),
            'rows'               => $summary['rows'],
            'oldest'             => $summary['oldest'],
            'newest'             => $summary['newest'],
            'retentionDays'      => $settings->retentionDays,
            'maxRowsPerHour'     => $settings->maxRowsPerHour,
            'recordDestinations' => $settings->recordDestinations,
            'destinationSource'  => $settings->recordDestinations ? $this->destinations->source() : DestinationIdentifier::SOURCE_NONE,
            'destinationKey'     => $key,
            'guardMode'          => $mode,
            'policyRevision'     => $revision,
        ];
    }

    /**
     * The counters of a period. When there are more than the limit, the period facts and the
     * named profiles still come from every counter. The named profiles are unknown (null) when
     * these cannot be read, or the store not at all, and when recording does not cover the period.
     *
     * @param list<string> $profiles identifiers of the configured profiles
     */
    public function read(Period $period, array $profiles): Counters
    {
        $from = $this->from($period);

        return $this->counters[$from] ??= $this->load($from, $profiles);
    }

    /**
     * Whether the counters can tell that something did not happen since $from: recording is on
     * and the first counter lies in the first tenth of the time since then. Otherwise, for
     * example soon after recording was switched on, a missing counter means nothing.
     */
    private function covers(int $from, ?int $first): bool
    {
        return $this->configuration->settings()->enabled
            && $first !== null
            && ($first - $from) * 10 <= $this->clock->now()->getTimestamp() - $from;
    }

    /** @return array<int,array<string,int>> hour => decision => hits, over the longest period */
    public function hours(): array
    {
        if ($this->hours === null) {
            try {
                $this->hours = $this->repository->decisionsByHour($this->from(Period::Month), $this->until());
            } catch (Throwable $error) {
                $this->failure ??= $error;
                $this->hours = [];
            }
        }

        return $this->hours;
    }

    /**
     * The first hour a period reports. Hours before the retention period are left out even
     * while they are still stored, so that every figure covers the same hours.
     */
    public function from(Period $period): int
    {
        return max($period->start($this->clock->now()->getTimestamp()), $this->retainedFrom());
    }

    /** The first hour of the retention period: the recorder and the prune command remove older hours. */
    public function retainedFrom(): int
    {
        return StatisticsEntry::hour($this->clock->now()->getTimestamp() - $this->configuration->settings()->retentionDays * 86400);
    }

    /**
     * The current hour, the last one that a period reports. A process whose clock was ahead may
     * have stored later hours. The chart cannot show them, so no other figure counts them.
     */
    private function until(): int
    {
        return StatisticsEntry::hour($this->clock->now()->getTimestamp());
    }

    /** @param list<string> $profiles */
    private function load(int $from, array $profiles): Counters
    {
        try {
            $data  = $this->repository->collapsed($from, $this->limit, $this->until());
            $first = $this->repository->firstHour($from);
        } catch (Throwable $error) {
            $this->failure ??= $error;

            return new Counters([], new PeriodFacts(covered: false), null);
        }
        // Hours that a clock which was ahead stored are no part of the period.
        $first   = $first > $this->until() ? null : $first;
        $covered = $this->covers($from, $first);
        $first ??= 0;
        [$entries, $named, $hosts, $last, $sent, $plain] = [[], [], [], 0, 0, false];
        foreach ($data['entries'] as $entry) {
            $last                     = max($last, $entry->lastSeen);
            $sent                     = $entry->violation() && $entry->sent() ? max($sent, $entry->lastSeen) : $sent;
            $named[$entry->profileId] = true;
            if ($entry->hostMode === StatisticsEntry::HOST_PLAIN) {
                $plain = true;
                // After a switch to hash mode a host recorded in clear text is reported under its
                // pseudonym, so that it stays one destination and its name is no longer shown.
                [$host, $mode] = $hosts[$entry->host] ??= $this->destinations->identify($entry->host);
                $entry         = $mode === StatisticsEntry::HOST_HMAC ? $entry->withHost($host, $mode) : $entry;
            }
            $entries[] = $entry;
        }
        if (!$data['truncated']) {
            return new Counters($entries, new PeriodFacts($last, $sent, false, $plain, $covered, $first), $covered ? $named : null);
        }
        try {
            $whole = $this->repository->periodFacts($from, $profiles, $this->until());
        } catch (Throwable $error) {
            $this->failure ??= $error;

            return new Counters($entries, new PeriodFacts($last, $sent, true, $plain, $covered, $first), null);
        }
        // A database that ignores case names one spelling for all: each of them counts as named.
        foreach ($profiles as $id) {
            foreach ($whole['profiles'] as $name) {
                if (strcasecmp($id, $name) === 0) {
                    $named[$id] = true;
                }
            }
        }

        return new Counters($entries, new PeriodFacts($whole['lastDecision'], $whole['sentUntil'], true, $whole['plainHosts'], $covered, $first), $covered ? $named : null);
    }

    /** Tells a table that has to be created or updated from any other failure. Only the log can name the latter. */
    private function tableIsOutdated(Throwable $failure): bool
    {
        try {
            if ($this->repository->isOutdated()) {
                return true;
            }
        } catch (Throwable) {
            // This query failed as well. The first failure is the one to report.
        }
        $this->logger->error('The decision statistics could not be read.', ['exception' => $failure]);

        return false;
    }
}
