<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

use DateTimeImmutable;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;
use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Throwable;

/**
 * Read model of the control center: turns the stored counters into reports per extension,
 * destination, reason code and endpoint profile.
 *
 * @phpstan-import-type EndpointConfiguration from \Netresearch\HttpGuard\GuardConfig
 *
 * @phpstan-type Totals array{allowed:int,blocked:int,wouldDeny:int,unverifiable:int,total:int}
 * @phpstan-type Dataset array{entries:list<StatisticsEntry>,truncated:bool,observed:int,plainHosts:bool,used:array<string,true>|null,aliases:array<string,string>}
 * @phpstan-type Storage array{enabled:bool,available:bool,rows:int,oldest:?int,newest:?int,retentionDays:int,maxRowsPerHour:int,recordDestinations:bool,destinationSource:string,guardMode:string}
 */
final class ControlCenter
{
    /** Counters read for one analysis; more than this marks the result as truncated. */
    public const DATASET_LIMIT = 20000;

    private const NO_DECISIONS = ['allowed' => 0, 'blocked' => 0, 'wouldDeny' => 0, 'unverifiable' => 0, 'total' => 0];

    /** @var array<int,Dataset> */
    private array $datasets = [];

    /** @var array<int,array<string,int>>|null */
    private ?array $hours = null;

    public function __construct(
        private readonly StatisticsRepository $repository,
        private readonly StatisticsConfiguration $configuration,
        private readonly ConfigurationLoader $loader,
        private readonly DestinationIdentifier $destinations,
        private readonly CallerCatalog $callers,
        private readonly RiskAssessor $assessor,
        private readonly ClockInterface $clock,
        private readonly int $datasetLimit = self::DATASET_LIMIT,
    ) {}

    /**
     * State of the statistics store. "available" is false when the table cannot be read.
     * "guardMode" is the configured mode of the guard, empty when the configuration is invalid.
     * Counting the rows reads the whole table. Without $size the table is only probed: "rows"
     * and "newest" are then not determined, which is enough for the list views.
     *
     * @return Storage
     */
    public function storage(bool $size = true): array
    {
        $settings = $this->configuration->settings();
        try {
            $summary   = $size ? $this->repository->summary() : ['rows' => 0, 'oldest' => $this->repository->firstHour(), 'newest' => null];
            $available = true;
        } catch (Throwable) {
            $summary   = ['rows' => 0, 'oldest' => null, 'newest' => null];
            $available = false;
        }

        return [
            'enabled'            => $settings->enabled,
            'available'          => $available,
            'rows'               => $summary['rows'],
            'oldest'             => $summary['oldest'],
            'newest'             => $summary['newest'],
            'retentionDays'      => $settings->retentionDays,
            'maxRowsPerHour'     => $settings->maxRowsPerHour,
            'recordDestinations' => $settings->recordDestinations,
            'destinationSource'  => $settings->recordDestinations ? $this->destinations->source() : DestinationIdentifier::SOURCE_NONE,
            'guardMode'          => $this->guardMode(),
        ];
    }

    /**
     * @return array<string,Totals> period value => decisions
     */
    public function totals(): array
    {
        $now    = $this->now();
        $totals = [];
        foreach (Period::cases() as $period) {
            $from = $this->from($period, $now);
            $sum  = self::NO_DECISIONS;
            foreach ($this->hours() as $bucket => $decisions) {
                if ($bucket >= $from) {
                    $sum = $this->sum($sum, $decisions);
                }
            }
            $totals[$period->value] = $sum;
        }

        return $totals;
    }

    /**
     * Hourly points for a day, daily points (in the PHP default time zone) for longer periods.
     * A point says whether it covers its whole hour or day: the first day of a period usually
     * begins during the day, the current hour and day are still running, and the days before
     * the retention period count nothing.
     *
     * @return list<TrendPoint>
     */
    public function trend(Period $period): array
    {
        $now    = $this->now();
        $kept   = $this->retainedFrom($now);
        $hours  = $this->hours();
        $daily  = $period !== Period::Day;
        $groups = [];
        foreach (range($period->start($now), $now, 3600) as $bucket) {
            $key = $daily ? date('Y-m-d', $bucket) : (string) $bucket;
            $groups[$key] ??= ['first' => $bucket, 'last' => $bucket, 'sum' => self::NO_DECISIONS];
            $groups[$key]['last'] = $bucket;
            $groups[$key]['sum']  = $this->sum($groups[$key]['sum'], $hours[$bucket] ?? []);
        }
        $points = [];
        foreach ($groups as $key => $group) {
            $start = max($group['first'], $kept);
            $until = min($group['last'] + 3600, $now);
            // A day is whole when the hours before its first and after its last bucket belong to other days.
            $whole    = !$daily || (date('Y-m-d', $group['first'] - 3600) !== $key && date('Y-m-d', $group['last'] + 3600) !== $key);
            $coverage = match (true) {
                $group['last'] < $kept                                                   => TrendPoint::COVERAGE_EXPIRED,
                $whole && $start === $group['first'] && $until === $group['last'] + 3600 => TrendPoint::COVERAGE_FULL,
                default                                                                  => TrendPoint::COVERAGE_PARTIAL,
            };
            $points[] = new TrendPoint(
                $coverage === TrendPoint::COVERAGE_EXPIRED ? $group['first'] : $start,
                date($daily ? 'm-d' : 'H:i', $group['first']),
                $group['sum']['allowed'],
                $group['sum']['blocked'],
                $group['sum']['wouldDeny'] + $group['sum']['unverifiable'],
                $coverage,
                $until,
            );
        }

        return $points;
    }

    /** @return list<string> caller labels recorded in the period, for the filter list */
    public function callerLabels(Period $period): array
    {
        $labels = array_unique(array_map(static fn (StatisticsEntry $entry): string => $entry->caller, $this->dataset($period)['entries']));
        sort($labels, SORT_STRING);

        return $labels;
    }

    /** @return ResultPage<SubjectReport> */
    public function extensions(ViewQuery $query, int $pageSize = ViewQuery::PAGE_SIZE): ResultPage
    {
        $data    = $this->dataset($query->period);
        $overdue = $this->overdueProfiles();
        $rows    = [];
        foreach ($this->group($this->entries($data['entries'], $query), static fn (StatisticsEntry $entry): string => $entry->caller) as [$caller, $entries]) {
            $facts          = UsageFacts::fromEntries($entries, $data['aliases']);
            [$kind, $title] = $this->callers->describe($caller);
            $rows[]         = new SubjectReport($caller, $caller, $kind, $title, $facts, $this->assessor->assess($facts, $overdue));
        }
        $needle = self::lower($query->search);
        $rows   = array_filter(
            $rows,
            static fn (SubjectReport $row): bool => self::matches($row, $query)
                && ($needle === '' || str_contains(self::lower(implode(' ', [$row->label, $row->title])), $needle)),
        );

        return ResultPage::of($this->sortSubjects($rows, $query), $query->page, $pageSize, $data['truncated'], $data['observed'], $data['plainHosts']);
    }

    /** @return ResultPage<SubjectReport> */
    public function destinations(ViewQuery $query, int $pageSize = ViewQuery::PAGE_SIZE): ResultPage
    {
        $data    = $this->dataset($query->period);
        $overdue = $this->overdueProfiles();
        $aliases = $this->destinationAliases();
        $rows    = [];
        $groups  = $this->group(
            $this->entries($data['entries'], $query),
            static fn (StatisticsEntry $entry): string => self::destinationKey($entry),
        );
        foreach ($groups as [$key, $entries]) {
            $facts         = UsageFacts::fromEntries($entries, $data['aliases']);
            [$mode, $host] = explode(':', $key, 2) + ['', ''];
            $rows[]        = new SubjectReport(
                $key,
                $mode === StatisticsEntry::HOST_HMAC ? substr($host, 0, 12) : $host,
                $mode,
                $host,
                $facts,
                $this->assessor->assess($facts, $overdue),
                $aliases[$key] ?? [],
            );
        }
        $rows = array_filter($rows, fn (SubjectReport $row): bool => self::matches($row, $query) && $this->matchesDestination($row, $query->search));

        return ResultPage::of($this->sortSubjects($rows, $query), $query->page, $pageSize, $data['truncated'], $data['observed'], $data['plainHosts']);
    }

    /** @return ResultPage<DenialReport> */
    public function denials(ViewQuery $query, int $pageSize = ViewQuery::PAGE_SIZE): ResultPage
    {
        $data   = $this->dataset($query->period);
        $groups = $this->group(
            array_filter(
                $this->entries($data['entries'], $query),
                static fn (StatisticsEntry $entry): bool => $entry->violation() && ($query->decision === '' || $entry->decision === $query->decision),
            ),
            static fn (StatisticsEntry $entry): string => $entry->reasonCode,
        );
        $needle = self::lower($query->search);
        $rows   = [];
        foreach ($groups as [$reason, $entries]) {
            if ($needle !== '' && !str_contains($reason, $needle)) {
                continue;
            }
            $facts   = UsageFacts::fromEntries($entries, $data['aliases']);
            $classes = [];
            foreach ($entries as $entry) {
                if ($entry->addressClass !== '' && $entry->addressClass !== 'unknown') {
                    $classes[$entry->addressClass] = ($classes[$entry->addressClass] ?? 0) + $entry->hits;
                }
            }
            arsort($classes, SORT_NUMERIC);
            $callers = $facts->callers;
            arsort($callers, SORT_NUMERIC);
            $rows[] = new DenialReport(
                $reason,
                $this->reasonFactor($reason, $facts),
                $facts->blocked,
                $facts->notBlocked(),
                $classes,
                $callers,
                count($facts->destinations),
                $facts->lastSeen,
            );
        }
        $value = static fn (DenialReport $row): int|string => match ($query->sort) {
            'blocked'    => $row->blocked,
            'notBlocked' => $row->notBlocked,
            'lastSeen'   => $row->lastSeen,
            'label'      => $row->reason,
            'total'      => $row->total(),
            default      => RiskAssessor::weight($row->factor, $row->notBlocked > 0),
        };
        usort(
            $rows,
            static fn (DenialReport $left, DenialReport $right): int => self::order(
                self::directed($query, $value($left), $value($right)),
                self::directed($query, $left->total(), $right->total()),
                strcmp($left->reason, $right->reason),
            ),
        );

        return ResultPage::of($rows, $query->page, $pageSize, $data['truncated'], $data['observed'], $data['plainHosts']);
    }

    /** @return ResultPage<ProfileReport> */
    public function profiles(ViewQuery $query, int $pageSize = ViewQuery::PAGE_SIZE): ResultPage
    {
        $data  = $this->dataset($query->period);
        $usage = [];
        $bound = array_filter($this->entries($data['entries'], $query), static fn (StatisticsEntry $entry): bool => $entry->profileId !== '');
        foreach ($this->group($bound, static fn (StatisticsEntry $entry): string => $entry->profileId) as [$id, $entries]) {
            $usage[$id] = [$id, $entries];
        }
        // Whether a profile was used in the period does not depend on the extension filter.
        $used = $data['used'];
        $now  = $this->clock->now();
        $rows = [];
        foreach ($this->endpoints() as $id => $endpoint) {
            $rows[] = new ProfileReport(
                $id,
                true,
                $endpoint['origin'],
                $endpoint['owner'],
                $endpoint['purpose'],
                $endpoint['methods'],
                $endpoint['redirects'],
                $endpoint['reviewAfter'] ?? '',
                $endpoint['expiresAt'] ?? '',
                $this->statuses($endpoint, $used === null ? null : isset($used[$id]), $now),
                UsageFacts::fromEntries($usage[$id][1] ?? [], $data['aliases']),
            );
            unset($usage[$id]);
        }
        foreach ($usage as [$id, $entries]) {
            $rows[] = new ProfileReport($id, false, '', '', '', [], '', '', '', [ProfileReport::STATUS_NOT_CONFIGURED], UsageFacts::fromEntries($entries, $data['aliases']));
        }
        $needle = self::lower($query->search);
        if ($needle !== '') {
            $rows = array_filter(
                $rows,
                static fn (ProfileReport $row): bool => str_contains(self::lower(implode(' ', [$row->id, $row->origin, $row->owner, $row->purpose])), $needle),
            );
        }
        $value = static fn (ProfileReport $row): int|string => match ($query->sort) {
            'total'      => $row->facts->total,
            'blocked'    => $row->facts->blocked,
            'notBlocked' => $row->facts->notBlocked(),
            'lastSeen'   => $row->facts->lastSeen,
            'label'      => $row->id,
            default      => (int) $row->urgent(),
        };
        usort(
            $rows,
            static fn (ProfileReport $left, ProfileReport $right): int => self::order(
                self::directed($query, $value($left), $value($right)),
                strcmp($left->id, $right->id),
            ),
        );

        return ResultPage::of($rows, $query->page, $pageSize, $data['truncated'], $data['observed'], $data['plainHosts']);
    }

    /** @return list<string> identifiers of configured profiles whose review date has passed */
    public function overdueProfiles(): array
    {
        $today   = $this->clock->now()->format('Y-m-d');
        $overdue = [];
        foreach ($this->endpoints() as $id => $endpoint) {
            if ($endpoint['reviewAfter'] !== null && $endpoint['reviewAfter'] < $today) {
                $overdue[] = $id;
            }
        }

        return $overdue;
    }

    /** The stored value a host name would have, for looking up a pseudonymised destination. */
    public function destinationKeyFor(string $host): string
    {
        [$identifier, $mode] = $this->destinations->identify($host);

        return $identifier === '' ? '' : $mode . ':' . $identifier;
    }

    /**
     * The review and use state of a configured profile, most urgent first.
     *
     * @param EndpointConfiguration $endpoint
     * @param bool|null             $used     whether a decision of the period named the profile, null when unknown
     *
     * @return non-empty-list<string> ProfileReport::STATUS_* values
     */
    private function statuses(array $endpoint, ?bool $used, DateTimeImmutable $now): array
    {
        $statuses = [];
        $expires  = $endpoint['expiresAt'] === null ? null : $this->instant($endpoint['expiresAt']);
        if ($expires instanceof DateTimeImmutable && $now >= $expires) {
            $statuses[] = ProfileReport::STATUS_EXPIRED;
        } elseif ($expires instanceof DateTimeImmutable && $expires->getTimestamp() - $now->getTimestamp() <= ProfileReport::EXPIRY_WARNING_DAYS * 86400) {
            $statuses[] = ProfileReport::STATUS_EXPIRES_SOON;
        }
        if ($endpoint['reviewAfter'] !== null && $endpoint['reviewAfter'] < $now->format('Y-m-d')) {
            $statuses[] = ProfileReport::STATUS_REVIEW_OVERDUE;
        }
        // After its expiry a profile is never named in a decision: the guard rejects the grant
        // first. Whether it is still in use cannot be told, so it is not called unused.
        // Nor is a profile whose use cannot be told because the counters could not be read.
        if ($used === false && !in_array(ProfileReport::STATUS_EXPIRED, $statuses, true)) {
            $statuses[] = ProfileReport::STATUS_UNUSED;
        }

        return $statuses === [] ? [ProfileReport::STATUS_OK] : $statuses;
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    /** The first hour of the retention period: the recorder and the prune command remove older hours. */
    private function retainedFrom(int $now): int
    {
        $before = $now - $this->configuration->settings()->retentionDays * 86400;

        return $before - $before % 3600;
    }

    /**
     * The first hour a period reports. Hours before the retention period are left out even
     * while they are still stored, so that every figure covers the same hours.
     */
    private function from(Period $period, int $now): int
    {
        return max($period->start($now), $this->retainedFrom($now));
    }

    private function guardMode(): string
    {
        try {
            return $this->loader->load()->mode;
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * The counters of a period, how many of its decisions were taken in observe mode, whether
     * a counter holds a host name in clear text (one recorded in plain mode stays so after a
     * switch to hash mode or after destinations were turned off), which profiles a decision
     * named, and the destination each clear-text host has now.
     *
     * A truncated analysis takes the observe-mode count, the clear-text flag and the used
     * profiles from every counter of the period. When that cannot be read, or the store not at
     * all, the used profiles are unknown (null).
     *
     * @return Dataset
     */
    private function dataset(Period $period): array
    {
        $from = $this->from($period, $this->now());
        if (!isset($this->datasets[$from])) {
            $available = true;
            try {
                $data = $this->repository->collapsed($from, $this->datasetLimit);
            } catch (Throwable) {
                // A store that cannot be read gives empty reports; storage() tells that it is unavailable.
                $data      = ['entries' => [], 'truncated' => false];
                $available = false;
            }
            $observed = 0;
            $plain    = false;
            $used     = [];
            $aliases  = [];
            foreach ($data['entries'] as $entry) {
                if ($entry->guardMode === 'observe') {
                    $observed += $entry->hits;
                }
                $used[$entry->profileId] = true;
                if ($entry->hostMode === StatisticsEntry::HOST_PLAIN) {
                    $plain = true;
                    $aliases[self::destinationKey($entry)] ??= $this->destinationKeyFor($entry->host);
                }
            }
            if ($data['truncated']) {
                try {
                    $profiles = array_keys($this->endpoints());
                    $whole    = $this->repository->periodFacts($from, $profiles);
                    $observed = $whole['observed'];
                    $plain    = $whole['plainHosts'];
                    // A database that ignores case names one spelling for all: each of them counts as used.
                    foreach ($whole['profiles'] as $named) {
                        foreach ($profiles as $id) {
                            if (strcasecmp($id, $named) === 0) {
                                $used[$id] = true;
                            }
                        }
                    }
                } catch (Throwable) {
                    $available = false;
                }
            }
            $this->datasets[$from] = $data + [
                'observed'   => $observed,
                'plainHosts' => $plain,
                'used'       => $available ? $used : null,
                // After a switch to hash mode a host counts as one destination with its old and its new value.
                'aliases' => array_filter($aliases, static fn (string $current, string $old): bool => $current !== '' && $current !== $old, ARRAY_FILTER_USE_BOTH),
            ];
        }

        return $this->datasets[$from];
    }

    /** @return array<int,array<string,int>> */
    private function hours(): array
    {
        if ($this->hours === null) {
            try {
                $this->hours = $this->repository->decisionsByHour($this->from(Period::Month, $this->now()));
            } catch (Throwable) {
                $this->hours = [];
            }
        }

        return $this->hours;
    }

    /** @return array<string,EndpointConfiguration> */
    private function endpoints(): array
    {
        try {
            return $this->loader->load()->data['endpoints'];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param list<StatisticsEntry> $entries
     *
     * @return array<StatisticsEntry> the entries of the selected caller, or all of them
     */
    private function entries(array $entries, ViewQuery $query): array
    {
        if ($query->caller === '') {
            return $entries;
        }

        return array_filter($entries, static fn (StatisticsEntry $entry): bool => $entry->caller === $query->caller);
    }

    /**
     * Groups entries by a string key, in the order the keys first appear. The result holds
     * pairs with the key as a string: as an array key PHP would turn a numeric one into an
     * integer.
     *
     * @param iterable<StatisticsEntry>        $entries
     * @param callable(StatisticsEntry):string $key
     *
     * @return list<array{0:string,1:list<StatisticsEntry>}>
     */
    private function group(iterable $entries, callable $key): array
    {
        $groups = [];
        foreach ($entries as $entry) {
            $name = $key($entry);
            $groups[$name] ??= [$name, []];
            $groups[$name][1][] = $entry;
        }

        return array_values($groups);
    }

    /** @return array<string,list<string>> destination key => profile identifiers with that origin host */
    private function destinationAliases(): array
    {
        $aliases = [];
        foreach ($this->endpoints() as $id => $endpoint) {
            $host = parse_url($endpoint['origin'], PHP_URL_HOST);
            $key  = $this->destinationKeyFor(is_string($host) ? $host : '');
            if ($key !== '') {
                $aliases[$key][] = $id;
            }
        }

        return $aliases;
    }

    private function matchesDestination(SubjectReport $row, string $search): bool
    {
        $needle = self::lower($search);
        if ($needle === '') {
            return true;
        }

        return match ($row->kind) {
            SubjectReport::KIND_HOST => str_contains($row->title, $needle),
            // A pseudonym is found by the exact host, by the start of the identifier or by a profile.
            SubjectReport::KIND_HMAC => $row->key === $this->destinationKeyFor($search)
                || (strlen($needle) >= 6 && str_starts_with($row->title, $needle))
                || array_filter($row->aliases, static fn (string $alias): bool => str_contains(self::lower($alias), $needle)) !== [],
            default => false,
        };
    }

    private static function destinationKey(StatisticsEntry $entry): string
    {
        return match ($entry->hostMode) {
            StatisticsEntry::HOST_PLAIN, StatisticsEntry::HOST_HMAC => $entry->hostMode . ':' . $entry->host,
            StatisticsEntry::HOST_FOLDED                            => StatisticsEntry::HOST_FOLDED . ':',
            default                                                 => StatisticsEntry::HOST_NONE . ':',
        };
    }

    private static function matches(SubjectReport $row, ViewQuery $query): bool
    {
        $decision = match ($query->decision) {
            'allow'        => $row->facts->allowed > 0,
            'deny'         => $row->facts->blocked > 0,
            'would_deny'   => $row->facts->wouldDeny > 0,
            'unverifiable' => $row->facts->unverifiable > 0,
            default        => true,
        };

        return $decision && ($query->level === '' || $row->assessment->rank() >= RiskAssessor::rank($query->level));
    }

    /**
     * @param array<SubjectReport> $rows
     *
     * @return list<SubjectReport>
     */
    private function sortSubjects(array $rows, ViewQuery $query): array
    {
        $value = static fn (SubjectReport $row): int|string => match ($query->sort) {
            'total'        => $row->facts->total,
            'blocked'      => $row->facts->blocked,
            'notBlocked'   => $row->facts->notBlocked(),
            'cleartext'    => $row->facts->cleartextSent,
            'unreviewed'   => $row->facts->unboundSent,
            'destinations' => count($row->facts->destinations),
            'lastSeen'     => $row->facts->lastSeen,
            'label'        => $row->key,
            default        => $row->assessment->score,
        };
        usort(
            $rows,
            static fn (SubjectReport $left, SubjectReport $right): int => self::order(
                self::directed($query, $value($left), $value($right)),
                self::directed($query, $left->facts->total, $right->facts->total),
                strcmp($left->key, $right->key),
            ),
        );

        return $rows;
    }

    private static function lower(string $value): string
    {
        return mb_strtolower($value, 'UTF-8');
    }

    /** The first comparison that tells two rows apart decides their order. */
    private static function order(int ...$comparisons): int
    {
        foreach ($comparisons as $comparison) {
            if ($comparison !== 0) {
                return $comparison;
            }
        }

        return 0;
    }

    /** Compares two values of a column in the direction the query asks for. */
    private static function directed(ViewQuery $query, int|string $first, int|string $second): int
    {
        return $query->descending ? self::compare($second, $first) : self::compare($first, $second);
    }

    /** Text is compared byte by byte: PHP would compare two numeric strings as numbers. */
    private static function compare(int|string $left, int|string $right): int
    {
        return is_int($left) && is_int($right) ? $left <=> $right : strcmp((string) $left, (string) $right);
    }

    private function reasonFactor(string $reason, UsageFacts $facts): string
    {
        if ($reason !== 'address_forbidden') {
            return RiskAssessor::REASON_FACTORS[$reason] ?? '';
        }
        foreach ([UsageFacts::ADDRESS_METADATA => 'metadata_target', UsageFacts::ADDRESS_MIXED => 'mixed_addresses', UsageFacts::ADDRESS_INTERNAL => 'internal_target'] as $category => $factor) {
            if (isset($facts->addresses[$category])) {
                return $factor;
            }
        }

        return 'forbidden_address';
    }

    /**
     * @param Totals            $sum
     * @param array<string,int> $decisions
     *
     * @return Totals
     */
    private function sum(array $sum, array $decisions): array
    {
        foreach ($decisions as $decision => $hits) {
            $field = match ($decision) {
                'allow'      => 'allowed',
                'deny'       => 'blocked',
                'would_deny' => 'wouldDeny',
                default      => 'unverifiable',
            };
            $sum[$field] += $hits;
            $sum['total'] += $hits;
        }

        return $sum;
    }

    private function instant(string $value): ?DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }
}
