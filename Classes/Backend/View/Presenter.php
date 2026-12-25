<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use Netresearch\NrHttpGuard\Analysis\Destination;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\PeriodFacts;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Analysis\TrendPoint;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Analysis\ViolationReport;
use Netresearch\NrHttpGuard\Statistics\CallerResolver;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;

/**
 * Turns the results of the analysis into the variables of the control center templates.
 *
 * The templates only print: every text, figure, address and state that they show is prepared
 * here or in the presenters for lists, charts, state and export.
 *
 * @internal
 *
 * @phpstan-import-type Storage from \Netresearch\NrHttpGuard\Analysis\CounterReader
 * @phpstan-import-type Totals from \Netresearch\NrHttpGuard\Analysis\ControlCenter
 * @phpstan-import-type Health from \Netresearch\NrHttpGuard\Analysis\HealthInterface
 * @phpstan-import-type Notice from StatePresenter
 * @phpstan-import-type Table from Tables
 *
 * @phpstan-type Step array{label:string,icon:string,url:string}
 */
final readonly class Presenter
{
    /** Labels that the templates print unchanged. */
    private const STATIC_LABELS = [
        'views', 'period', 'state.cause', 'first.title', 'first.all', 'open.title', 'figures.title', 'chart.table', 'totals.title', 'status.title', 'status.copy',
        'column.details', 'sort.by', 'manual.opens', 'filter.label', 'filter.search', 'filter.apply', 'filter.reset', 'pagination.label',
        'note.figures', 'note.level', 'profiles.step.1', 'profiles.step.2', 'provided.by',
    ];

    private const TABS = [
        LinksInterface::VIEW_OVERVIEW,
        LinksInterface::VIEW_VIOLATIONS,
        LinksInterface::VIEW_EXTENSIONS,
        LinksInterface::VIEW_DESTINATIONS,
        LinksInterface::VIEW_PROFILES,
    ];

    /** Filters of each view besides the search. A change to another tab keeps those that it has as well. */
    private const FILTERS = [
        LinksInterface::VIEW_OVERVIEW     => [],
        LinksInterface::VIEW_VIOLATIONS   => ['caller', 'profile', 'destination', 'decision', 'level', 'binding'],
        LinksInterface::VIEW_EXTENSIONS   => ['decision', 'level', 'binding'],
        LinksInterface::VIEW_DESTINATIONS => ['caller', 'decision', 'level', 'binding'],
        LinksInterface::VIEW_PROFILES     => ['caller', 'profile'],
    ];

    public function __construct(
        private LabelsInterface $labels,
        private LinksInterface $links,
        private Tables $tables,
        private ListPresenter $lists,
        private ChartPresenter $charts,
        private StatePresenter $states,
    ) {}

    /** @param LinksInterface::VIEW_* $view */
    public function header(string $view, ViewQuery $query): ViewHeader
    {
        $export = $view === LinksInterface::VIEW_OVERVIEW ? LinksInterface::VIEW_VIOLATIONS : $view;
        $all    = ['view' => $export] + $query->withPage(1)->arguments();

        return new ViewHeader(
            $this->labels->get('title'),
            $this->labels->get('tab.' . $view),
            $this->links->to($view, $query->arguments()),
            $this->links->route($view),
            $query->arguments(),
            [
                $this->labels->get('export.csv')   => $this->links->to(LinksInterface::VIEW_EXPORT, $all),
                $this->labels->get('export.excel') => $this->links->to(LinksInterface::VIEW_EXPORT, $all + ['format' => 'excel']),
            ],
            $this->labels->get($view === LinksInterface::VIEW_OVERVIEW ? 'export.help.overview' : 'export.help.list'),
        );
    }

    /**
     * @param Storage                     $storage
     * @param Health                      $health
     * @param array<string,Totals>        $totals
     * @param list<TrendPoint>            $trend
     * @param ResultPage<ViolationReport> $violations the violations to check first
     * @param ResultPage<ProfileReport>   $profiles   every profile
     *
     * @return array<string,mixed>
     */
    public function overview(ViewQuery $query, array $storage, array $health, array $totals, array $trend, ResultPage $violations, ResultPage $profiles): array
    {
        $facts = $violations->facts;
        $sum   = $totals[$query->period->value] ?? ['allowed' => 0, 'blocked' => 0, 'wouldDeny' => 0, 'unverifiable' => 0, 'total' => 0];

        return $this->frame(LinksInterface::VIEW_OVERVIEW, $query, $storage, $facts) + [
            'state' => $this->states->state($health, $totals, $storage),
            // Without a stored decision, or when they cannot be read, a figure of zero would be wrong.
            'figures' => $storage['available'] && $storage['oldest'] !== null,
            'first'   => !$storage['available'] || (!$storage['enabled'] && $storage['oldest'] === null) ? null : [
                'table' => $this->lists->violations($query, $violations, short: true),
                'empty' => $violations->rows === [] ? $this->states->nothing(LinksInterface::VIEW_VIOLATIONS, $query, $storage, $facts) : '',
                'url'   => $this->links->to(LinksInterface::VIEW_VIOLATIONS, $query->reset()->arguments()),
            ],
            'points'     => $this->states->points($health, $storage, $profiles->rows),
            'tiles'      => $this->charts->tiles($sum),
            'charts'     => $this->charts->charts($trend, $query->period, $sum['total'] > 0),
            'trendTable' => $this->charts->trend($trend, $query->period),
            'totals'     => $this->charts->totals($totals, $storage['retentionDays']),
            'status'     => $this->states->facts($health, $storage, $facts),
            'levels'     => $this->tables->manual('note.levels', Manual::Levels),
        ];
    }

    /**
     * @param Storage                   $storage
     * @param ResultPage<SubjectReport> $page
     *
     * @return array<string,mixed>
     */
    public function extensions(ViewQuery $query, array $storage, ResultPage $page): array
    {
        return $this->listing(LinksInterface::VIEW_EXTENSIONS, $query, $storage, $page, $this->lists->extensions($query, $page), [
            $this->decisions($query),
            $this->levels($query),
            $this->bindings($query),
        ], ['links' => [$this->tables->manual('lead.extensions.link', Manual::Attribution)]]);
    }

    /**
     * @param Storage                   $storage
     * @param ResultPage<SubjectReport> $page
     * @param list<string>              $callers caller labels for the filter
     *
     * @return array<string,mixed>
     */
    public function destinations(ViewQuery $query, array $storage, ResultPage $page, array $callers): array
    {
        return $this->listing(LinksInterface::VIEW_DESTINATIONS, $query, $storage, $page, $this->lists->destinations($query, $page), [
            $this->callers($query, $callers),
            $this->decisions($query),
            $this->levels($query),
            $this->bindings($query),
        ]);
    }

    /**
     * @param Storage                     $storage
     * @param ResultPage<ViolationReport> $page
     * @param list<string>                $callers caller labels for the filter
     *
     * @return array<string,mixed>
     */
    public function violations(ViewQuery $query, array $storage, ResultPage $page, array $callers): array
    {
        $notices = $storage['guardMode'] !== 'observe' || $page->rows === [] ? [] : [[
            'state' => -1,
            'title' => $this->labels->get('violations.observe.title'),
            'text'  => $this->labels->get('violations.observe.text'),
            'link'  => $this->tables->manual('violations.observe.link', Manual::Rollout),
        ]];

        return $this->listing(LinksInterface::VIEW_VIOLATIONS, $query, $storage, $page, $this->lists->violations($query, $page, $storage['oldest'] ?? 0), [
            ...$this->exact(['profile' => $query->profile, 'destination' => $query->destination]),
            $this->callers($query, $callers),
            $this->decisions($query, false),
            $this->levels($query),
            $this->bindings($query),
        ], ['notices' => $notices]);
    }

    /**
     * @param Storage                   $storage
     * @param ResultPage<ProfileReport> $page
     * @param list<string>              $callers caller labels for the filter
     *
     * @return array<string,mixed>
     */
    public function profiles(ViewQuery $query, array $storage, ResultPage $page, array $callers): array
    {
        return $this->listing(LinksInterface::VIEW_PROFILES, $query, $storage, $page, $this->lists->profiles($query, $page), [
            ...$this->exact(['profile' => $query->profile]),
            $this->callers($query, $callers),
        ], ['links' => [$this->tables->manual('link.endpoints', Manual::Endpoints), $this->tables->manual('link.connections', Manual::Connections)]]);
    }

    /**
     * What every view shows: headings, tabs, periods, notices and the notes at the end.
     *
     * @param LinksInterface::VIEW_* $view
     * @param Storage                $storage
     *
     * @return array<string,mixed>
     */
    private function frame(string $view, ViewQuery $query, array $storage, PeriodFacts $facts): array
    {
        $ui = [];
        foreach (self::STATIC_LABELS as $label) {
            $ui[str_replace('.', '_', $label)] = $this->labels->get($label);
        }
        $tabs = [];
        foreach (self::TABS as $tab) {
            $tabs[] = ['label' => $this->labels->get('tab.' . $tab), 'url' => $this->links->to($tab, ($tab === $view ? $query : $this->carried($query, $tab))->arguments()), 'active' => $tab === $view];
        }
        $periods = [];
        foreach (Period::cases() as $period) {
            $periods[] = ['label' => $this->labels->get('period.' . $period->value), 'url' => $this->links->to($view, $query->withPeriod($period)->arguments()), 'active' => $period === $query->period];
        }

        return [
            'ui'       => $ui,
            'heading'  => $this->labels->get($view === LinksInterface::VIEW_OVERVIEW ? 'title' : 'tab.' . $view),
            'tabs'     => $tabs,
            'periods'  => $periods,
            'notices'  => $this->states->notices($view, $query->period, $storage, $facts),
            'scope'    => $this->tables->manual('note.scope', Manual::Scope),
            'timeZone' => $this->labels->format('note.timeZone', [date_default_timezone_get()]),
        ];
    }

    /**
     * The filters that a change to another tab keeps.
     *
     * @param LinksInterface::VIEW_* $view
     */
    private function carried(ViewQuery $query, string $view): ViewQuery
    {
        $kept = $query->keep(self::FILTERS[$view] ?? []);

        // No violation is an allowed decision: the filter would empty the list.
        return $view === LinksInterface::VIEW_VIOLATIONS && $kept->decision === 'allow' ? $kept->with(['decision' => '']) : $kept;
    }

    /**
     * @param LinksInterface::VIEW_*                                                                             $view
     * @param Storage                                                                                            $storage
     * @param ResultPage<SubjectReport>|ResultPage<ViolationReport>|ResultPage<ProfileReport>                    $page
     * @param Table                                                                                              $table
     * @param list<array{name:string,label:string,options:list<array{value:string,label:string,selected:bool}>}> $selects
     * @param array{notices?:list<Notice>,links?:list<array{url:string,label:string,external:bool}>}             $extra
     *
     * @return array<string,mixed>
     */
    private function listing(string $view, ViewQuery $query, array $storage, ResultPage $page, array $table, array $selects, array $extra = []): array
    {
        $frame   = $this->frame($view, $query, $storage, $page->facts);
        $notices = [...$this->states->notices($view, $query->period, $storage, $page->facts), ...$extra['notices'] ?? []];
        if ($query->binding === ViewQuery::BINDING_WITHOUT) {
            $notices[] = [
                'state' => -1,
                'title' => $this->labels->get('binding.without.title'),
                'text'  => $this->labels->get('binding.without.text'),
                'link'  => $this->tables->manual('link.endpoints', Manual::Endpoints),
            ];
        }
        $searchHelp = $view === LinksInterface::VIEW_DESTINATIONS && in_array($storage['destinationSource'], [DestinationIdentifier::SOURCE_ENV, DestinationIdentifier::SOURCE_DERIVED], true) ? 'pseudonyms' : $view;

        return [
            'notices' => $notices,
            'lead'    => $this->labels->get('lead.' . $view),
            'links'   => $extra['links'] ?? [],
            'filter'  => [
                // Sorting is kept when a filter is applied, the page is not.
                'url'        => $this->links->to($view, $query->reset()->with(['sort' => $query->sort, 'descending' => $query->descending])->arguments()),
                'resetUrl'   => $query->filtered() ? $this->links->to($view, $query->reset()->arguments()) : '',
                'search'     => $query->search,
                'searchHelp' => $this->labels->get('filter.search.' . $searchHelp),
                'selects'    => $selects,
                'note'       => in_array('decision', self::FILTERS[$view] ?? [], true) ? $this->labels->get('filter.decision.rows') : '',
            ],
            'table'      => $table,
            'empty'      => $page->rows === [] ? $this->states->nothing($view, $query, $storage, $page->facts) : '',
            'steps'      => $view === LinksInterface::VIEW_PROFILES && $page->rows === [] && !$query->filtered(),
            'pagination' => $this->pagination($view, $query, $page),
            'levels'     => $view === LinksInterface::VIEW_PROFILES ? null : $this->tables->manual('note.levels', Manual::Levels),
        ] + $frame;
    }

    /**
     * Which rows are shown, and the way to the other pages. A step without an address leads nowhere.
     *
     * @param LinksInterface::VIEW_*                                                          $view
     * @param ResultPage<SubjectReport>|ResultPage<ViolationReport>|ResultPage<ProfileReport> $page
     *
     * @return array{summary:string,back:list<Step>,forward:list<Step>}
     */
    private function pagination(string $view, ViewQuery $query, ResultPage $page): array
    {
        $first = ($page->page - 1) * ViewQuery::PAGE_SIZE + 1;
        $step  = fn (string $name, int $number, bool $possible): array => [
            'label' => $this->labels->get('pagination.' . $name),
            'icon'  => 'actions-view-paging-' . $name,
            'url'   => $possible ? $this->links->to($view, $query->withPage($number)->arguments()) : '',
        ];
        $back    = $page->page > 1;
        $forward = $page->page < $page->pages;

        return [
            'summary' => $this->labels->format('pagination.summary', [
                $this->labels->number($first),
                $this->labels->number($first + count($page->rows) - 1),
                $this->labels->number($page->total),
            ]),
            'back'    => $page->pages > 1 ? [$step('first', 1, $back), $step('previous', $page->page - 1, $back)] : [],
            'forward' => $page->pages > 1 ? [$step('next', $page->page + 1, $forward), $step('last', $page->pages, $forward)] : [],
        ];
    }

    /**
     * The filters for one profile or one destination. Links set them, no list offers them: they
     * stand in the form only while they select something, so that the reader sees them there and
     * can remove them.
     *
     * @param array<string,string> $filters name => value
     *
     * @return list<array{name:string,label:string,options:list<array{value:string,label:string,selected:bool}>}>
     */
    private function exact(array $filters): array
    {
        $selects = [];
        foreach ($filters as $name => $value) {
            if ($value !== '') {
                $selects[] = $this->select($name, [$value => $name === 'destination' ? Destination::shorten($value) : $value], $value);
            }
        }

        return $selects;
    }

    /**
     * @param list<string> $callers
     *
     * @return array{name:string,label:string,options:list<array{value:string,label:string,selected:bool}>}
     */
    private function callers(ViewQuery $query, array $callers): array
    {
        // A bookmark can name an extension without decisions in this period: it stays selected.
        if ($query->caller !== '' && !in_array($query->caller, $callers, true)) {
            $callers[] = $query->caller;
        }
        $options = [];
        foreach ($callers as $caller) {
            $options[$caller] = match ($caller) {
                CallerResolver::UNKNOWN => $this->labels->get('caller.unknown'),
                CallerResolver::PROJECT => $this->labels->get('caller.project'),
                default                 => $caller,
            };
        }

        return $this->select('caller', $options, $query->caller);
    }

    /**
     * @param bool $allowed whether the list also holds allowed decisions
     *
     * @return array{name:string,label:string,options:list<array{value:string,label:string,selected:bool}>}
     */
    private function decisions(ViewQuery $query, bool $allowed = true): array
    {
        $options = [];
        foreach (ViewQuery::DECISIONS as $decision) {
            if ($allowed || $decision !== 'allow') {
                $options[$decision] = $this->labels->get('decision.' . $decision);
            }
        }

        return $this->select('decision', $options, $query->decision);
    }

    /** @return array{name:string,label:string,options:list<array{value:string,label:string,selected:bool}>} */
    private function levels(ViewQuery $query): array
    {
        $options = [];
        foreach (ViewQuery::LEVELS as $level) {
            $options[$level] = $this->labels->get('filter.level.' . $level);
        }

        return $this->select('level', $options, $query->level);
    }

    /** @return array{name:string,label:string,options:list<array{value:string,label:string,selected:bool}>} */
    private function bindings(ViewQuery $query): array
    {
        $options = [];
        foreach (ViewQuery::BINDINGS as $binding) {
            $options[$binding] = $this->labels->get('filter.binding.' . $binding);
        }

        return $this->select('binding', $options, $query->binding);
    }

    /**
     * @param array<array-key,string> $options value => label
     *
     * @return array{name:string,label:string,options:list<array{value:string,label:string,selected:bool}>}
     */
    private function select(string $name, array $options, string $selected): array
    {
        $list = [['value' => '', 'label' => $this->labels->get('filter.any'), 'selected' => $selected === '']];
        foreach ($options as $value => $label) {
            $list[] = ['value' => (string) $value, 'label' => $label, 'selected' => (string) $value === $selected];
        }

        return ['name' => $name, 'label' => $this->labels->get('filter.' . $name), 'options' => $list];
    }
}
