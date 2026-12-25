<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use Netresearch\NrHttpGuard\Analysis\Destination;
use Netresearch\NrHttpGuard\Analysis\PeriodFacts;
use Netresearch\NrHttpGuard\Analysis\Profile;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\Reason;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\RiskFactor;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Analysis\UsageFacts;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Analysis\ViolationReport;
use Netresearch\NrHttpGuard\Statistics\CallerResolver;

/**
 * The tables of extensions, destinations, policy violations and profiles. A row shows
 * what is needed to decide where to look first; everything else stands in the row below it.
 *
 * @phpstan-import-type Table from Tables
 * @phpstan-import-type Details from Tables
 * @phpstan-import-type Cell from Tables
 */
final readonly class ListPresenter
{
    private const PROFILE_STATES = [
        ProfileReport::STATUS_EXPIRED        => 'danger',
        ProfileReport::STATUS_EXPIRES_SOON   => 'warning',
        ProfileReport::STATUS_REVIEW_OVERDUE => 'warning',
        ProfileReport::STATUS_REVIEW_DUE     => 'info',
        ProfileReport::STATUS_NOT_CONFIGURED => 'info',
        ProfileReport::STATUS_UNUSED         => 'default',
        ProfileReport::STATUS_OK             => 'success',
    ];

    public function __construct(private LabelsInterface $labels, private Wording $wording, private Tables $tables) {}

    /**
     * @param ResultPage<SubjectReport> $page
     *
     * @return Table
     */
    public function extensions(ViewQuery $query, ResultPage $page): array
    {
        $view = LinksInterface::VIEW_EXTENSIONS;
        $rows = [];
        foreach ($page->rows as $row) {
            $rows[] = $this->tables->row(
                [$this->tables->caller($row->key, $row->kind, $row->title, true), ...$this->subject($row)],
                $this->wording->caller($row->key, $row->kind, $row->title)['name'],
                $this->extension($row, $query, $page->facts),
            );
        }

        return $this->tables->table('hg-extension', $this->labels->get('tab.extensions'), [
            $this->tables->sortable('extension', 'label', $query, $view),
            ...$this->columns($query, $view),
        ], $rows);
    }

    /**
     * @param ResultPage<SubjectReport> $page
     *
     * @return Table
     */
    public function destinations(ViewQuery $query, ResultPage $page): array
    {
        $view = LinksInterface::VIEW_DESTINATIONS;
        $rows = [];
        foreach ($page->rows as $row) {
            if (!$row->destination instanceof Destination) {
                continue;
            }
            [$level, $blocked, $sent, $total, $last] = $this->subject($row);
            $rows[]                                  = $this->tables->row(
                [$this->tables->destination($row->destination, true), $level, $this->tables->names($this->wording->ranking($this->callers($row->facts))), $blocked, $sent, $total, $last],
                $this->wording->destination($row->destination)['name'],
                $this->destination($row, $row->destination, $query, $page->facts),
            );
        }
        [$level, $blocked, $sent, $total, $last] = $this->columns($query, $view);

        return $this->tables->table('hg-destination', $this->labels->get('tab.destinations'), [
            $this->tables->sortable('destination', 'label', $query, $view),
            $level,
            $this->tables->column('extensions'),
            $blocked,
            $sent,
            $total,
            $last,
        ], $rows);
    }

    /**
     * @param ResultPage<ViolationReport> $page
     * @param bool                        $short leaves out sorting and the time of the first violation, for the overview
     *
     * @return Table
     */
    public function violations(ViewQuery $query, ResultPage $page, bool $short = false): array
    {
        $view = LinksInterface::VIEW_VIOLATIONS;
        $rows = [];
        foreach ($page->rows as $row) {
            $reason = $this->wording->reason($row->reason);
            // What a name such as "Unknown" means stands in the row below.
            $cells = [
                $this->tables->level($row->level),
                $this->reason($row),
                ['detail' => ''] + $this->tables->caller($row->caller, $row->kind, $row->title),
                ['detail' => ''] + $this->tables->destination($row->destination),
                $this->tables->number($row->blocked),
                $this->tables->number($row->sentAnyway()),
            ];
            if (!$short) {
                $cells[] = $this->tables->time($row->firstSeen, detail: $this->ongoing($row->firstSeen, $page->facts) ? $this->labels->get('violation.earlier') : '');
            }
            $cells[] = $this->tables->time($row->lastSeen);
            $rows[]  = $this->tables->row(
                $cells,
                implode(', ', [$reason, $this->wording->caller($row->caller, $row->kind, $row->title)['name'], $this->wording->destination($row->destination)['name']]),
                $this->violation($row, $query, $page->facts),
            );
        }
        $columns = $short ? [
            $this->tables->column('level'),
            $this->tables->column('reason'),
            $this->tables->column('extension'),
            $this->tables->column('destination'),
            $this->tables->column('blocked', true),
            $this->tables->column('sent', true),
            $this->tables->column('lastViolation'),
        ] : [
            $this->tables->sortable('level', 'level', $query, $view),
            $this->tables->column('reason'),
            $this->tables->sortable('extension', 'label', $query, $view),
            $this->tables->sortable('destination', 'destination', $query, $view),
            $this->tables->sortable('blocked', 'blocked', $query, $view, true),
            $this->tables->sortable('sent', 'sentAnyway', $query, $view, true),
            $this->tables->sortable('firstViolation', 'firstViolation', $query, $view),
            $this->tables->sortable('lastViolation', 'lastViolation', $query, $view),
        ];

        return $this->tables->table('hg-violation', $this->labels->get('tab.violations'), $columns, $rows);
    }

    /**
     * @param ResultPage<ProfileReport> $page
     *
     * @return Table
     */
    public function profiles(ViewQuery $query, ResultPage $page): array
    {
        $view = LinksInterface::VIEW_PROFILES;
        $rows = [];
        foreach ($page->rows as $row) {
            $badges = [];
            foreach ($row->statuses as $status) {
                $badges[] = ['class' => self::PROFILE_STATES[$status] ?? 'default', 'label' => $this->labels->get('status.' . $status)];
            }
            $countable = $row->countable();
            $rows[]    = $this->tables->row([
                $this->tables->named($row->id, $row->profile->address, true),
                $this->tables->badges($badges),
                $this->tables->text($row->profile->owner, $row->profile->purpose),
                $this->tables->day($row->profile->reviewAfter, $this->labels->get('profile.noDate')),
                $this->tables->time($row->profile->expiresAt, $this->labels->get('profile.noDate')),
                $this->countable($row->facts->blocked, $countable),
                $this->countable($row->facts->sentAnyway(), $countable),
                $this->countable($row->facts->total, $countable),
            ], $row->id, $this->profile($row, $query, $page->facts));
        }

        return $this->tables->table('hg-profile', $this->labels->get('tab.profiles'), [
            $this->tables->sortable('profile', 'label', $query, $view),
            $this->tables->sortable('status', 'level', $query, $view),
            $this->tables->column('owner'),
            $this->tables->column('reviewAfter'),
            $this->tables->column('expiresAt'),
            $this->tables->sortable('blocked', 'blocked', $query, $view, true),
            $this->tables->sortable('sent', 'sentAnyway', $query, $view, true),
            $this->tables->sortable('total', 'total', $query, $view, true),
        ], $rows);
    }

    /**
     * Level, blocked, sent anyway, decisions and last violation of an extension or a destination.
     *
     * @return array{Cell,Cell,Cell,Cell,Cell}
     */
    private function subject(SubjectReport $row): array
    {
        $main = $row->assessment->main();

        return [
            $this->tables->level($row->assessment->level, $main instanceof RiskFactor ? $this->wording->factor($main) : ''),
            $this->tables->number($row->facts->blocked),
            $this->tables->number($row->facts->sentAnyway()),
            $this->tables->number($row->facts->total),
            $this->tables->time($row->facts->lastViolation, $this->labels->get('violation.none')),
        ];
    }

    /**
     * The columns of the cells that subject() returns.
     *
     * @param LinksInterface::VIEW_* $view
     *
     * @return array{array{label:string,numeric:bool,sortUrl:string,sorted:string,icon:string},array{label:string,numeric:bool,sortUrl:string,sorted:string,icon:string},array{label:string,numeric:bool,sortUrl:string,sorted:string,icon:string},array{label:string,numeric:bool,sortUrl:string,sorted:string,icon:string},array{label:string,numeric:bool,sortUrl:string,sorted:string,icon:string}}
     */
    private function columns(ViewQuery $query, string $view): array
    {
        return [
            $this->tables->sortable('level', 'level', $query, $view),
            $this->tables->sortable('blocked', 'blocked', $query, $view, true),
            $this->tables->sortable('sent', 'sentAnyway', $query, $view, true),
            $this->tables->sortable('total', 'total', $query, $view, true),
            $this->tables->sortable('lastViolation', 'lastViolation', $query, $view),
        ];
    }

    /** @return Details */
    private function extension(SubjectReport $row, ViewQuery $query, PeriodFacts $period): array
    {
        $name  = $this->wording->caller($row->key, $row->kind, $row->title)['name'];
        $links = [$this->tables->link($this->labels->format('link.destinationsOf', [$name]), LinksInterface::VIEW_DESTINATIONS, $this->only($query, ['caller' => $row->key]))];
        if ($row->facts->violations() > 0) {
            $links[] = $this->tables->link($this->labels->format('link.violationsOf', [$name]), LinksInterface::VIEW_VIOLATIONS, $this->only($query, ['caller' => $row->key]));
        }
        $destinations = count($row->facts->destinations);
        $facts        = $destinations === 0 ? [] : [$this->labels->format('fact.destinations', [$this->labels->number($destinations)])];

        return ['blocks' => [$this->factors($row), $this->figures($row->facts, $period, $facts)], 'links' => $links];
    }

    /** @return Details */
    private function destination(SubjectReport $row, Destination $destination, ViewQuery $query, PeriodFacts $period): array
    {
        $facts = $row->profiles === [] ? [] : [$this->labels->format('fact.bound', [implode(', ', $row->profiles)])];
        $links = [];
        if ($destination->named() && $row->facts->violations() > 0) {
            $links[] = $this->tables->link($this->labels->get('link.violationsTo'), LinksInterface::VIEW_VIOLATIONS, $this->only($query, ['caller' => $query->caller, 'destination' => $destination->address(true)]));
        }
        foreach ($row->profiles as $profile) {
            $links[] = $this->tables->link($this->labels->format('link.profile', [$profile]), LinksInterface::VIEW_PROFILES, $this->only($query, ['profile' => $profile]));
        }

        return ['blocks' => [$this->factors($row), $this->figures($row->facts, $period, $facts)], 'links' => $links];
    }

    /** @return Details */
    private function violation(ViolationReport $row, ViewQuery $query, PeriodFacts $period): array
    {
        $facts = [$this->course($row, $period)];
        if ($row->wouldDeny > 0 && $row->unverifiable > 0) {
            $facts[] = $this->labels->format('fact.unverifiable', [$this->labels->number($row->unverifiable)]);
        }
        if ($row->profile !== '') {
            $facts[] = $this->labels->format('fact.profile', [$row->profile]);
        } elseif ($row->profiles !== []) {
            $facts[] = $this->labels->format('fact.unused', [implode(', ', $row->profiles)]);
        }
        if ($row->addressClass !== '') {
            $facts[] = $this->labels->format('fact.class', [$row->addressClass]);
        }
        $caller      = $this->wording->caller($row->caller, $row->kind, $row->title);
        $destination = $this->wording->destination($row->destination);
        foreach (['extension' => $caller, 'destination' => $destination] as $column => $named) {
            if ($named['detail'] !== '') {
                $facts[] = $this->labels->format('fact.named', [$this->labels->get('column.' . $column), $named['name'], $named['detail']]);
            }
        }
        $connection = $row->destination->connection();
        $name       = $caller['name'];
        $links      = [$this->tables->link($this->labels->format('link.requestsOf', [$name]), LinksInterface::VIEW_DESTINATIONS, $this->only($query, ['caller' => $row->caller]))];
        foreach ($row->profile === '' ? $row->profiles : [$row->profile] as $profile) {
            $links[] = $this->tables->link($this->labels->format('link.profile', [$profile]), LinksInterface::VIEW_PROFILES, $this->only($query, ['profile' => $profile]));
        }
        $links[] = $this->tables->manual('link.reason', $connection ? Manual::ConnectionReasons : Manual::Reasons);

        return [
            'blocks' => [
                $this->tables->block('details.what', [$this->wording->happened($row->reason, $connection)], $facts),
                $this->tables->block('details.next', [$this->wording->advice($row->reason, $connection, $row->profile !== '', $row->addressClass)]),
                $this->tables->block('details.where', [$this->labels->get('reason.where'), $connection ? $this->labels->format('profile.test', [$row->profile]) : $this->labels->get('reason.test')]),
            ],
            'links' => $links,
        ];
    }

    /** @return Details */
    private function profile(ProfileReport $row, ViewQuery $query, PeriodFacts $period): array
    {
        $connection = $row->profile->kind === Profile::KIND_CONNECTION;
        $blocks     = [$this->tables->block('details.next', array_map(fn (string $status): string => $this->nextStep($row, $status), $row->statuses))];
        if ($row->configured) {
            $blocks[] = $this->tables->block('details.profile', $connection ? [$this->labels->format('profile.test', [$row->id])] : [], $this->permissions($row->profile));
        }
        if ($row->countable() && $row->facts->total > 0) {
            $blocks[] = $this->figures($row->facts, $period, [$this->labels->format('fact.extensions', [$this->wording->ranking($this->callers($row->facts))])], false);
        }
        $links = [];
        if ($row->facts->violations() > 0) {
            $links[] = $this->tables->link($this->labels->format('link.violationsOf', [$row->id]), LinksInterface::VIEW_VIOLATIONS, $this->only($query, ['caller' => $query->caller, 'profile' => $row->id]));
        }

        $links[] = $connection ? $this->tables->manual('link.connections', Manual::Connections) : $this->tables->manual('link.endpoints', Manual::Endpoints);

        return ['blocks' => $blocks, 'links' => $links];
    }

    private function nextStep(ProfileReport $row, string $status): string
    {
        $variant = match (true) {
            // Only the use of a connection profile is still counted after its expiry.
            $status === ProfileReport::STATUS_EXPIRED && $row->profile->kind === Profile::KIND_CONNECTION => '.connection',
            // The status only tells that no date is due.
            $status === ProfileReport::STATUS_OK && $row->facts->violations() > 0 => '.violations',
            default                                                               => '',
        };

        return $this->labels->get('status.' . $status . $variant . '.next');
    }

    /** @return list<string> the kind of a profile and what it permits */
    private function permissions(Profile $profile): array
    {
        $facts = [$this->labels->get('fact.kind.' . $profile->kind)];
        if ($profile->kind === Profile::KIND_ENDPOINT) {
            $facts[] = $this->labels->format('fact.methods', [implode(', ', $profile->methods)]);
            $facts[] = $this->labels->format('fact.redirects', [$profile->redirects]);
        }
        if ($profile->dataPorts !== null) {
            $facts[] = $this->labels->format('fact.dataPorts', $profile->dataPorts);
        }

        return $facts;
    }

    /** @return array{title:string,texts:list<string>,facts:list<string>} */
    private function factors(SubjectReport $row): array
    {
        $factors = $row->assessment->factors;
        $note    = match (count($factors)) {
            0       => [$this->labels->get('details.factors.none')],
            1       => [],
            default => [$this->labels->get('details.factors.note')],
        };

        return $this->tables->block('details.factors', $note, array_map($this->wording->evidence(...), $factors));
    }

    /**
     * @param list<string> $facts facts that stand first
     *
     * @return array{title:string,texts:list<string>,facts:list<string>}
     */
    private function figures(UsageFacts $usage, PeriodFacts $period, array $facts, bool $profiles = true): array
    {
        foreach (['cleartext' => $usage->cleartextSent, 'withoutProfile' => $usage->withoutProfile, 'unverifiable' => $usage->unverifiable] as $label => $count) {
            if ($count > 0) {
                $facts[] = $this->labels->format('fact.' . $label, [$this->labels->number($count)]);
            }
        }
        if ($profiles && $usage->profiles !== []) {
            $facts[] = $this->labels->format('fact.profiles', [$this->wording->ranking($usage->profiles)]);
        }
        if ($usage->firstSeen > 0) {
            $facts[] = $this->labels->format('fact.first', [$this->since($usage->firstSeen, $period)]);
        }
        if ($usage->lastSeen > 0) {
            $facts[] = $this->labels->format('fact.last', [$this->labels->time($usage->lastSeen)]);
        }

        return $this->tables->block('details.figures', [], $facts);
    }

    /** What became of the requests over time: blocked, sent, or one after the other when the mode was changed. */
    private function course(ViolationReport $row, PeriodFacts $period): string
    {
        $blocked = $this->labels->number($row->blocked);
        $sent    = $this->labels->number($row->sentAnyway());

        return match (true) {
            $row->sentAnyway() === 0              => $this->labels->format('fact.blocked', [$blocked, $this->labels->time($row->lastSeen)]),
            $row->blocked === 0                   => $this->labels->format('fact.sent', [$sent, $this->since($row->firstSeen, $period)]),
            $row->sentSince >= $row->blockedUntil => $this->labels->format('fact.blockedThenSent', [$this->labels->time($row->blockedUntil), $blocked, $this->labels->time($row->sentSince), $sent]),
            default                               => $this->labels->format('fact.sentThenBlocked', [$this->labels->time($row->sentUntil), $sent, $this->labels->time($row->blockedUntil), $blocked]),
        };
    }

    /**
     * What falls into the first hour with counters may have begun before: earlier decisions lie
     * outside the period, were deleted or were never recorded.
     */
    private function ongoing(int $first, PeriodFacts $period): bool
    {
        return $period->firstHour > 0 && $first < $period->firstHour + 3600;
    }

    /** The time of a first decision for a sentence. */
    private function since(int $first, PeriodFacts $period): string
    {
        return $this->labels->time($first) . ($this->ongoing($first, $period) ? ' ' . $this->labels->get('violation.earlier') : '');
    }

    /** @return Cell */
    private function reason(ViolationReport $row): array
    {
        return ['type' => 'name', 'name' => $this->wording->reason($row->reason), 'code' => false, 'badge' => '', 'detail' => Reason::code($row->reason), 'header' => true, 'numeric' => false];
    }

    /** @return Cell */
    private function countable(int $value, bool $countable): array
    {
        return $countable ? $this->tables->number($value) : $this->tables->figure($this->labels->get('profile.notCountable'));
    }

    /** @return array<string,int> name for display => decisions */
    private function callers(UsageFacts $facts): array
    {
        $counts = [];
        foreach ($facts->callers as $caller => $count) {
            $kind = match ($caller) {
                CallerResolver::UNKNOWN => SubjectReport::KIND_UNKNOWN,
                CallerResolver::PROJECT => SubjectReport::KIND_PROJECT,
                default                 => SubjectReport::KIND_EXTENSION,
            };
            $counts[$this->wording->caller((string) $caller, $kind, '')['name']] = $count;
        }

        return $counts;
    }

    /**
     * Arguments for a view that shows only what belongs to a row, in the same period.
     *
     * @param array{caller?:string,profile?:string,destination?:string} $filter
     *
     * @return array<string,string>
     */
    private function only(ViewQuery $query, array $filter): array
    {
        return $query->reset()->with($filter)->arguments();
    }
}
