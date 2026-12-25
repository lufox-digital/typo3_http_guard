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
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Throwable;

/**
 * Read model of the control center: turns the stored counters into reports on policy
 * violations, extensions, destinations and profiles.
 *
 * @internal
 *
 * @phpstan-import-type Storage from CounterReader
 *
 * @phpstan-type Totals array{allowed:int,blocked:int,wouldDeny:int,unverifiable:int,total:int}
 */
final readonly class ControlCenter
{
    private const NO_DECISIONS = ['allowed' => 0, 'blocked' => 0, 'wouldDeny' => 0, 'unverifiable' => 0, 'total' => 0];

    /** Characters of a pseudonym that a search needs at least: a shorter text could match by chance. */
    private const PSEUDONYM_SEARCH = 6;

    public function __construct(
        private CounterReader $reader,
        private ConfigurationLoader $loader,
        private DestinationIdentifier $destinations,
        private CallerCatalog $callers,
        private RiskAssessor $assessor,
        private ClockInterface $clock,
    ) {}

    /** @return Storage see CounterReader::storage() */
    public function storage(bool $size = true): array
    {
        return $this->reader->storage($size);
    }

    /**
     * The time that the figures of a period cover.
     *
     * @return array{from:int,until:int} start of the first hour that is still kept, and now
     */
    public function span(Period $period): array
    {
        return ['from' => $this->reader->from($period), 'until' => $this->clock->now()->getTimestamp()];
    }

    public function facts(Period $period): PeriodFacts
    {
        return $this->counters($period)->facts;
    }

    /** @return array<string,Totals> period value => decisions */
    public function totals(): array
    {
        $totals = [];
        foreach (Period::cases() as $period) {
            $from = $this->reader->from($period);
            $sum  = self::NO_DECISIONS;
            foreach ($this->reader->hours() as $bucket => $decisions) {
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
        $now    = $this->clock->now()->getTimestamp();
        $kept   = $this->reader->retainedFrom();
        $hours  = $this->reader->hours();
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
                $until,
                $group['sum']['allowed'],
                $group['sum']['blocked'],
                $group['sum']['wouldDeny'] + $group['sum']['unverifiable'],
                $coverage,
            );
        }

        return $points;
    }

    /** @return list<string> caller labels recorded in the period, for the filter list */
    public function callerLabels(Period $period): array
    {
        $labels = array_values(array_unique(array_map(static fn (StatisticsEntry $entry): string => $entry->caller, $this->counters($period)->entries)));
        sort($labels, SORT_STRING);

        return $labels;
    }

    /**
     * One report per extension, destination and violated rule.
     *
     * @param array<string,string> $names reason as in Reason::of() => its name in the language of the reader, for the search
     *
     * @return ResultPage<ViolationReport>
     */
    public function violations(ViewQuery $query, int $pageSize = ViewQuery::PAGE_SIZE, array $names = []): ResultPage
    {
        $counters = $this->counters($query->period);
        $entries  = array_filter(
            $this->ofCaller($counters, $query),
            static fn (StatisticsEntry $entry): bool => $entry->violation()
                && ($query->profile === '' || $entry->profileId === $query->profile)
                && ($query->destination === '' || Destination::of($entry)->address(true) === $query->destination)
                && match ($query->binding) {
                    ViewQuery::BINDING_WITH    => $entry->profileId !== '',
                    ViewQuery::BINDING_WITHOUT => $entry->profileId === '',
                    default                    => true,
                },
        );
        $rows     = [];
        $profiles = $this->profilesByDestination();
        foreach ($this->group($entries, static fn (StatisticsEntry $entry): string => implode("\n", [
            $entry->caller,
            Destination::of($entry)->key(),
            $entry->profileId,
            Reason::of($entry),
            $entry->reasonCode === Reason::CODE_ADDRESS ? $entry->addressClass : '',
        ])) as $group) {
            $rows[] = $this->violation($group, $profiles);
        }
        $minimum    = RiskAssessor::rank($query->level);
        $needle     = self::lower($query->search);
        $identifier = $this->destinations->identify($query->search)[0];
        $rows       = array_filter(
            $rows,
            fn (ViolationReport $row): bool => $row->rank() >= $minimum
                && self::decided($query->decision, 0, $row->blocked, $row->wouldDeny, $row->unverifiable)
                && ($needle === ''
                    || self::contains([$row->caller, $row->title, $row->profile, $names[$row->reason] ?? '', $row->reason, $row->addressClass], $needle)
                    || $this->names($row->destination, $needle, $identifier)),
        );
        $value = static fn (ViolationReport $row): int|string => match ($query->sort) {
            'total'          => $row->total(),
            'blocked'        => $row->blocked,
            'sentAnyway'     => $row->sentAnyway(),
            'firstViolation' => $row->firstSeen,
            'lastViolation'  => $row->lastSeen,
            'label'          => $row->caller,
            'destination'    => $row->destination->address(),
            default          => $row->rank(),
        };
        usort(
            $rows,
            static fn (ViolationReport $left, ViolationReport $right): int => self::order(
                self::directed($query, $value($left), $value($right)),
                self::compare($right->total(), $left->total()),
                strcmp($left->caller, $right->caller),
                strcmp($left->destination->key(), $right->destination->key()),
                strcmp($left->reason, $right->reason),
                strcmp($left->addressClass, $right->addressClass),
                strcmp($left->profile, $right->profile),
            ),
        );

        return ResultPage::of($rows, $query->page, $pageSize, $counters->facts);
    }

    /** @return ResultPage<SubjectReport> */
    public function extensions(ViewQuery $query, int $pageSize = ViewQuery::PAGE_SIZE): ResultPage
    {
        $counters = $this->counters($query->period);
        $overdue  = $this->overdueProfiles();
        $needle   = self::lower($query->search);
        $rows     = [];
        foreach ($this->group($this->ofCaller($counters, $query), static fn (StatisticsEntry $entry): string => $entry->caller) as $entries) {
            $caller         = $entries[0]->caller;
            [$kind, $title] = $this->callers->describe($caller);
            if ($needle !== '' && !self::contains([$caller, $title], $needle)) {
                continue;
            }
            $facts  = new UsageFacts($entries);
            $rows[] = new SubjectReport($caller, $kind, $title, $facts, $this->assessor->assess($facts, $overdue));
        }

        return ResultPage::of($this->subjects($rows, $query), $query->page, $pageSize, $counters->facts);
    }

    /** @return ResultPage<SubjectReport> */
    public function destinations(ViewQuery $query, int $pageSize = ViewQuery::PAGE_SIZE): ResultPage
    {
        $counters   = $this->counters($query->period);
        $overdue    = $this->overdueProfiles();
        $profiles   = $this->profilesByDestination();
        $needle     = self::lower($query->search);
        $identifier = $this->destinations->identify($query->search)[0];
        $rows       = [];
        foreach ($this->group($this->ofCaller($counters, $query), static fn (StatisticsEntry $entry): string => Destination::of($entry)->key()) as $entries) {
            $destination = Destination::of($entries[0]);
            $bound       = $profiles[$destination->key()] ?? [];
            if ($needle !== '' && !self::contains($bound, $needle) && !$this->names($destination, $needle, $identifier)) {
                continue;
            }
            $facts  = new UsageFacts($entries);
            $rows[] = new SubjectReport($destination->key(), $destination->mode, '', $facts, $this->assessor->assess($facts, $overdue), $destination, $bound);
        }

        return ResultPage::of($this->subjects($rows, $query), $query->page, $pageSize, $counters->facts);
    }

    /** @return ResultPage<ProfileReport> */
    public function profiles(ViewQuery $query, int $pageSize = ViewQuery::PAGE_SIZE): ResultPage
    {
        $counters = $this->counters($query->period);
        $usage    = [];
        $bound    = array_filter($this->ofCaller($counters, $query), static fn (StatisticsEntry $entry): bool => $entry->profileId !== '');
        foreach ($this->group($bound, static fn (StatisticsEntry $entry): string => $entry->profileId) as $entries) {
            $usage[$entries[0]->profileId] = $entries;
        }
        $rows = [];
        foreach ($this->configured() as $id => $profile) {
            $countable = $this->countable($profile);
            // Whether a profile was used in the period does not depend on the extension filter.
            $used   = $counters->profiles === null || !$countable ? null : isset($counters->profiles[$id]);
            $rows[] = new ProfileReport($id, true, $profile, $this->statuses($profile, $used), new UsageFacts($usage[$id] ?? []), $countable);
            unset($usage[$id]);
        }
        foreach ($usage as $id => $entries) {
            // Only a connection profile has decisions about another protocol than HTTP.
            $connection = array_filter($entries, static fn (StatisticsEntry $entry): bool => Destination::of($entry)->connection()) !== [];
            $rows[]     = new ProfileReport(
                (string) $id,
                false,
                new Profile($connection ? Profile::KIND_CONNECTION : Profile::KIND_ENDPOINT),
                [ProfileReport::STATUS_NOT_CONFIGURED],
                new UsageFacts($entries),
            );
        }
        $needle = self::lower($query->search);
        $rows   = array_filter(
            $rows,
            // With an extension selected the list holds the profiles that this extension used.
            static fn (ProfileReport $row): bool => ($query->caller === '' || $row->facts->total > 0)
                && ($query->profile === '' || $row->id === $query->profile)
                && ($needle === '' || self::contains([$row->id, $row->profile->address, $row->profile->owner, $row->profile->purpose], $needle)),
        );
        $value = static function (ProfileReport $row) use ($query): int|string {
            // A figure that the list does not show has no say in its order.
            $facts = $row->countable ? $row->facts : new UsageFacts();

            return match ($query->sort) {
                'total'         => $facts->total,
                'blocked'       => $facts->blocked,
                'sentAnyway'    => $facts->sentAnyway(),
                'lastViolation' => $facts->lastViolation,
                'label'         => $row->id,
                default         => $row->urgency(),
            };
        };
        usort(
            $rows,
            static fn (ProfileReport $left, ProfileReport $right): int => self::order(
                self::directed($query, $value($left), $value($right)),
                strcmp($left->id, $right->id),
            ),
        );

        return ResultPage::of($rows, $query->page, $pageSize, $counters->facts);
    }

    /** @return list<string> identifiers of configured profiles whose review date has passed */
    public function overdueProfiles(): array
    {
        $now     = $this->clock->now();
        $overdue = [];
        foreach ($this->configured() as $id => $profile) {
            if ($profile->overdue($now)) {
                $overdue[] = $id;
            }
        }

        return $overdue;
    }

    /**
     * @param non-empty-list<StatisticsEntry>      $entries  decisions with the same caller, destination, profile and reason
     * @param array<string,non-empty-list<string>> $profiles profilesByDestination()
     */
    private function violation(array $entries, array $profiles): ViolationReport
    {
        $first          = $entries[0];
        $facts          = new UsageFacts($entries);
        $sent           = array_filter($entries, static fn (StatisticsEntry $entry): bool => $entry->sent());
        $blocked        = array_filter($entries, static fn (StatisticsEntry $entry): bool => !$entry->sent());
        $reason         = Reason::of($first);
        $destination    = Destination::of($first);
        [$kind, $title] = $this->callers->describe($first->caller);

        return new ViolationReport(
            $first->caller,
            $kind,
            $title,
            $destination,
            $reason,
            $first->reasonCode === Reason::CODE_ADDRESS ? $first->addressClass : '',
            $first->profileId,
            RiskAssessor::level($reason, $sent !== []),
            $facts->blocked,
            $facts->wouldDeny,
            $facts->unverifiable,
            $facts->firstSeen,
            $facts->lastSeen,
            $blocked === [] ? 0 : max(array_map(static fn (StatisticsEntry $entry): int => $entry->lastSeen, $blocked)),
            $sent === [] ? 0 : min(array_map(static fn (StatisticsEntry $entry): int => $entry->firstSeen, $sent)),
            $sent === [] ? 0 : max(array_map(static fn (StatisticsEntry $entry): int => $entry->lastSeen, $sent)),
            $first->profileId === '' ? $profiles[$destination->key()] ?? [] : [],
        );
    }

    /**
     * Whether the counters can tell the use of a profile. In enforce mode the guard creates no client for an
     * endpoint profile that has expired, and without a client there is no decision to count. Observe mode creates
     * the client, and a decision about a connection names the expired profile in both modes.
     */
    private function countable(Profile $profile): bool
    {
        return $profile->kind === Profile::KIND_CONNECTION || !$profile->expired($this->clock->now()) || $this->loader->load()->mode === 'observe';
    }

    /**
     * The review and use state of a configured profile, most urgent first.
     *
     * @param bool|null $used whether a decision of the period named the profile, null when nobody can tell
     *
     * @return non-empty-list<string> ProfileReport::STATUS_* values
     */
    private function statuses(Profile $profile, ?bool $used): array
    {
        $now      = $this->clock->now();
        $soon     = $now->modify('+' . ProfileReport::WARNING_DAYS . ' days');
        $statuses = [];
        if ($profile->expired($now)) {
            $statuses[] = ProfileReport::STATUS_EXPIRED;
        } elseif ($profile->expired($soon)) {
            $statuses[] = ProfileReport::STATUS_EXPIRES_SOON;
        }
        if ($profile->overdue($now)) {
            $statuses[] = ProfileReport::STATUS_REVIEW_OVERDUE;
        } elseif ($profile->reviewAfter !== '' && $profile->reviewAfter <= $soon->format('Y-m-d')) {
            $statuses[] = ProfileReport::STATUS_REVIEW_DUE;
        }
        if ($used === false) {
            $statuses[] = ProfileReport::STATUS_UNUSED;
        }

        return $statuses === [] ? [ProfileReport::STATUS_OK] : $statuses;
    }

    private function counters(Period $period): Counters
    {
        return $this->reader->read($period, array_map(strval(...), array_keys($this->configured())));
    }

    /** @return array<string,Profile> the profiles of the policy, none when it is invalid */
    private function configured(): array
    {
        try {
            return Profile::ofPolicy($this->loader->load());
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string,non-empty-list<string>> Destination::key() => profiles with that address */
    private function profilesByDestination(): array
    {
        $profiles = [];
        foreach ($this->configured() as $id => $profile) {
            $scheme        = strtolower((string) parse_url($profile->address, PHP_URL_SCHEME));
            $port          = parse_url($profile->address, PHP_URL_PORT);
            [$host, $mode] = $this->destinations->identify((string) parse_url($profile->address, PHP_URL_HOST));
            if ($host !== '') {
                $profiles[(new Destination($mode, $host, $scheme, is_int($port) ? $port : Destination::defaultPort($scheme)))->key()][] = $id;
            }
        }

        return $profiles;
    }

    /** @return array<StatisticsEntry> the entries of the selected extension, or all of them */
    private function ofCaller(Counters $counters, ViewQuery $query): array
    {
        return $query->caller === ''
            ? $counters->entries
            : array_filter($counters->entries, static fn (StatisticsEntry $entry): bool => $entry->caller === $query->caller);
    }

    /**
     * Groups entries by a key, in the order the keys first appear.
     *
     * @param iterable<StatisticsEntry>        $entries
     * @param callable(StatisticsEntry):string $key
     *
     * @return list<non-empty-list<StatisticsEntry>>
     */
    private function group(iterable $entries, callable $key): array
    {
        $groups = [];
        foreach ($entries as $entry) {
            $groups[$key($entry)][] = $entry;
        }

        return array_values($groups);
    }

    /**
     * Whether a search text names a destination: a part of its address, or for a pseudonym the
     * complete host name, the start of the pseudonym or the shortened address.
     *
     * @param string $identifier what the search text would be stored as if it were a host name
     */
    private function names(Destination $destination, string $needle, string $identifier): bool
    {
        if ($destination->mode !== StatisticsEntry::HOST_HMAC) {
            return $destination->named() && str_contains($destination->address(), $needle);
        }

        return $destination->host === $identifier
            || $destination->address() === $needle
            || strlen($needle) >= self::PSEUDONYM_SEARCH && str_starts_with($destination->host, $needle);
    }

    /** @param array<string> $texts */
    private static function contains(array $texts, string $needle): bool
    {
        foreach ($texts as $text) {
            if (str_contains(self::lower($text), $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Applies the filters for whole rows and sorts them.
     *
     * @param list<SubjectReport> $rows
     *
     * @return list<SubjectReport>
     */
    private function subjects(array $rows, ViewQuery $query): array
    {
        $minimum = RiskAssessor::rank($query->level);
        $rows    = array_filter($rows, static fn (SubjectReport $row): bool => $row->assessment->rank() >= $minimum && self::has($row->facts, $query));
        $value   = static fn (SubjectReport $row): int|string => match ($query->sort) {
            'total'         => $row->facts->total,
            'blocked'       => $row->facts->blocked,
            'sentAnyway'    => $row->facts->sentAnyway(),
            'lastViolation' => $row->facts->lastViolation,
            'label'         => $row->destination?->address() ?? $row->key,
            default         => $row->assessment->rank(),
        };
        usort(
            $rows,
            static fn (SubjectReport $left, SubjectReport $right): int => self::order(
                self::directed($query, $value($left), $value($right)),
                self::compare($right->facts->violations(), $left->facts->violations()),
                self::compare($right->facts->total, $left->facts->total),
                strcmp($left->key, $right->key),
            ),
        );

        return $rows;
    }

    /** Whether a subject belongs to a list with the selected decision and profile filter. */
    private static function has(UsageFacts $facts, ViewQuery $query): bool
    {
        return self::decided($query->decision, $facts->allowed, $facts->blocked, $facts->wouldDeny, $facts->unverifiable)
            && match ($query->binding) {
                ViewQuery::BINDING_WITH    => $facts->profiles !== [],
                ViewQuery::BINDING_WITHOUT => $facts->withoutProfile > 0,
                default                    => true,
            };
    }

    /**
     * Whether a row holds at least one of the selected decisions. The filter selects rows and
     * never changes their figures: a 0 always means that there was none.
     */
    private static function decided(string $decision, int $allowed, int $blocked, int $wouldDeny, int $unverifiable): bool
    {
        return match ($decision) {
            'allow'                         => $allowed > 0,
            'deny'                          => $blocked > 0,
            ViewQuery::DECISION_SENT_ANYWAY => $wouldDeny + $unverifiable > 0,
            'would_deny'                    => $wouldDeny > 0,
            'unverifiable'                  => $unverifiable > 0,
            default                         => true,
        };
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
}
