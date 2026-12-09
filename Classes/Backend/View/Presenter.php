<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use Netresearch\NrHttpGuard\Analysis\ControlCenter;
use Netresearch\NrHttpGuard\Analysis\DenialReport;
use Netresearch\NrHttpGuard\Analysis\HealthInterface;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\RiskAssessment;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Analysis\TrendChart;
use Netresearch\NrHttpGuard\Analysis\TrendPoint;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Statistics\CallerResolver;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;

/**
 * Turns the reports of the control center into the variables of the module templates.
 *
 * Every text for a person comes from the language file. Nothing in here is HTML: the
 * templates escape each value, and class name parts are taken from fixed lists only.
 *
 * @phpstan-import-type Storage from ControlCenter
 * @phpstan-import-type Totals from ControlCenter
 * @phpstan-import-type Health from HealthInterface
 *
 * @phpstan-type Cell array<string,mixed>
 * @phpstan-type Row array{cells:list<Cell>}
 * @phpstan-type Notice array{state:int,title:string,text:string}
 * @phpstan-type Column array{label:string,numeric:bool,sortUrl:string,sorted:string,indicator:string}
 * @phpstan-type Table array{caption:string,columns:list<Column>,columnCount:int,rows:list<Row>,empty:string}
 */
final readonly class Presenter
{
    /** Labels the templates show as they are. */
    private const UI = [
        'title',
        'intro',
        'views',
        'period',
        'filter.search',
        'filter.apply',
        'filter.reset',
        'pagination.label',
        'pagination.previous',
        'pagination.next',
        'export.csv',
        'export.help',
        'sort.by',
        'health.title',
        'health.warnings',
        'totals.title',
        'trend.title',
        'trend.table',
        'storage.title',
        'top.all',
        'risk.note',
        'manual.reasons',
        'manual.opens',
    ];

    private const KIND_BADGES = [
        SubjectReport::KIND_EXTENSION => 'default',
        SubjectReport::KIND_CORE      => 'info',
        SubjectReport::KIND_LIBRARY   => 'default',
        SubjectReport::KIND_PROJECT   => 'default',
        SubjectReport::KIND_UNKNOWN   => 'warning',
        SubjectReport::KIND_HOST      => 'default',
        SubjectReport::KIND_HMAC      => 'info',
        SubjectReport::KIND_NONE      => 'warning',
        SubjectReport::KIND_FOLDED    => 'warning',
    ];

    private const STATUS_BADGES = [
        ProfileReport::STATUS_EXPIRED        => 'danger',
        ProfileReport::STATUS_NOT_CONFIGURED => 'danger',
        ProfileReport::STATUS_REVIEW_OVERDUE => 'warning',
        ProfileReport::STATUS_EXPIRES_SOON   => 'warning',
        ProfileReport::STATUS_UNUSED         => 'default',
        ProfileReport::STATUS_OK             => 'success',
    ];

    /** Entries of a list inside a table cell before the rest is summed up. */
    private const LIST_LENGTH = 5;

    public function __construct(private LabelsInterface $labels, private LinksInterface $links) {}

    /**
     * What every view shows: title, tabs, period switch and the notices about the store.
     *
     * @param LinksInterface::VIEW_* $view
     * @param Storage                $storage
     * @param list<Notice>           $notices    notices of the view, shown after those about the store
     * @param int                    $observed   decisions of the period that were taken in observe mode
     * @param bool                   $plainHosts whether counters of the period hold a host name in clear text
     *
     * @return array<string,mixed>
     */
    public function frame(string $view, ViewQuery $query, array $storage, bool $truncated = false, array $notices = [], int $observed = 0, bool $plainHosts = false): array
    {
        $ui = [];
        foreach (self::UI as $key) {
            $ui[str_replace('.', '_', $key)] = $this->labels->get($key);
        }
        $tabs = [];
        foreach ([LinksInterface::VIEW_OVERVIEW, ...LinksInterface::LISTS] as $id) {
            $tabs[] = [
                'label'  => $this->labels->get('tab.' . $id),
                'url'    => $this->links->to($id, ['period' => $query->period->value]),
                'active' => $id === $view,
            ];
        }
        $periods = [];
        foreach (Period::cases() as $period) {
            $periods[] = [
                'label'  => $this->labels->get('period.' . $period->value),
                'url'    => $this->links->to($view, $query->withPeriod($period)->arguments()),
                'active' => $period === $query->period,
            ];
        }
        $general = [];
        if (!$storage['available']) {
            $general[] = $this->notice('storageUnavailable', 2);
        }
        if (!$storage['enabled']) {
            $general[] = $this->notice('recordingDisabled', -1);
        }
        if ($storage['guardMode'] === 'disabled') {
            $general[] = $this->notice('guardDisabled', 1);
        }
        if ($truncated) {
            $general[] = $this->notice('truncated', 1, [$this->labels->number(ControlCenter::DATASET_LIMIT)]);
        }
        if ($observed > 0) {
            $general[] = $this->notice('observeMode', 1, [$this->labels->number($observed)]);
        }
        // The period ends with the current hour, so a retention period of as many days keeps all of it.
        if ($query->period->hours() > $storage['retentionDays'] * 24) {
            $general[] = $this->notice('beyondRetention', -1, [$this->labels->number($storage['retentionDays'])]);
        }
        // Host names recorded in plain mode stay in clear text after a switch to hash mode or after destinations were turned off.
        if ($plainHosts && $storage['destinationSource'] !== DestinationIdentifier::SOURCE_PLAIN) {
            $general[] = $this->notice('destinationsPlainKept', 1);
        }

        return [
            'view'     => $view,
            'ui'       => $ui,
            'tabs'     => $tabs,
            'periods'  => $periods,
            'notices'  => [...$general, ...$notices],
            'timeZone' => $this->labels->format('note.timeZone', [date_default_timezone_get()]),
        ];
    }

    /**
     * @param Storage                   $storage
     * @param Health                    $health
     * @param array<string,Totals>      $totals
     * @param list<TrendPoint>          $trend
     * @param ResultPage<SubjectReport> $extensions
     * @param ResultPage<SubjectReport> $destinations
     * @param ResultPage<DenialReport>  $denials
     *
     * @return array<string,mixed>
     */
    public function overview(
        ViewQuery $query,
        array $storage,
        array $health,
        array $totals,
        array $trend,
        ResultPage $extensions,
        ResultPage $destinations,
        ResultPage $denials,
    ): array {
        $frame   = $this->frame(LinksInterface::VIEW_OVERVIEW, $query, $storage, $extensions->truncated, [], $extensions->observed, $extensions->plainHosts);
        $period  = ['period' => $query->period->value];
        $current = $totals[$query->period->value] ?? ['allowed' => 0, 'blocked' => 0, 'wouldDeny' => 0, 'unverifiable' => 0, 'total' => 0];
        $number  = $this->labels->number(...);
        $compact = [
            $this->column(LinksInterface::VIEW_OVERVIEW, $query, 'risk'),
            $this->column(LinksInterface::VIEW_OVERVIEW, $query, 'total', '', true),
            $this->column(LinksInterface::VIEW_OVERVIEW, $query, 'blocked', '', true),
            $this->column(LinksInterface::VIEW_OVERVIEW, $query, 'notBlocked', '', true),
        ];
        $reasons = [];
        foreach ($denials->rows as $row) {
            $reasons[] = [
                'cells' => [
                    ['type' => 'text', 'text' => $row->reason, 'detail' => $this->labels->get('reason.' . $row->reason . '.trigger'), 'code' => true],
                    $this->number($row->total()),
                    $this->number($row->blocked),
                    $this->number($row->notBlocked),
                ],
            ];
        }
        $share = fn (int $part): string => $current['total'] > 0
            ? $this->labels->format('tile.share', [$number((int) round(100 * $part / $current['total']))])
            : '';

        return $frame + [
            'health' => $this->health($health),
            'tiles'  => [
                ['label' => $this->labels->get('tile.total'), 'value' => $number($current['total']), 'detail' => $this->labels->get('period.' . $query->period->value), 'series' => ''],
                ['label' => $this->labels->get('tile.allowed'), 'value' => $number($current['allowed']), 'detail' => $share($current['allowed']), 'series' => TrendChart::SERIES_ALLOWED],
                ['label' => $this->labels->get('tile.blocked'), 'value' => $number($current['blocked']), 'detail' => $share($current['blocked']), 'series' => TrendChart::SERIES_BLOCKED],
                [
                    'label'  => $this->labels->get('tile.notBlocked'),
                    'value'  => $number($current['wouldDeny'] + $current['unverifiable']),
                    'detail' => $share($current['wouldDeny'] + $current['unverifiable']),
                    'series' => TrendChart::SERIES_NOT_BLOCKED,
                ],
            ],
            'totals'     => $this->totals($totals, $storage['retentionDays']),
            'chart'      => $this->chart($trend, $query->period),
            'trendTable' => $this->trendTable($trend, $query->period),
            'top'        => [
                [
                    'title' => $this->labels->get('top.extensions'),
                    'url'   => $this->links->to(LinksInterface::VIEW_EXTENSIONS, $period),
                    'table' => $this->table('top.extensions', [$this->column(LinksInterface::VIEW_OVERVIEW, $query, 'extension'), ...$compact], $this->subjects($extensions, true)),
                ],
                [
                    'title' => $this->labels->get('top.destinations'),
                    'url'   => $this->links->to(LinksInterface::VIEW_DESTINATIONS, $period),
                    'table' => $this->table('top.destinations', [$this->column(LinksInterface::VIEW_OVERVIEW, $query, 'destination'), ...$compact], $this->subjects($destinations, false)),
                ],
                [
                    'title' => $this->labels->get('top.denials'),
                    'url'   => $this->links->to(LinksInterface::VIEW_DENIALS, $period),
                    'table' => $this->table(
                        'top.denials',
                        [
                            $this->column(LinksInterface::VIEW_OVERVIEW, $query, 'reason'),
                            $this->column(LinksInterface::VIEW_OVERVIEW, $query, 'total', '', true),
                            $this->column(LinksInterface::VIEW_OVERVIEW, $query, 'blocked', '', true),
                            $this->column(LinksInterface::VIEW_OVERVIEW, $query, 'notBlocked', '', true),
                        ],
                        $reasons,
                    ),
                ],
            ],
            'storage' => $this->storage($storage),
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
        $view    = LinksInterface::VIEW_EXTENSIONS;
        $period  = ['period' => $query->period->value];
        $columns = [
            $this->column($view, $query, 'extension', 'label'),
            $this->column($view, $query, 'risk', 'risk'),
            $this->column($view, $query, 'factors'),
            $this->column($view, $query, 'total', 'total', true),
            $this->column($view, $query, 'allowed', '', true),
            $this->column($view, $query, 'blocked', 'blocked', true),
            $this->column($view, $query, 'notBlocked', 'notBlocked', true),
            $this->column($view, $query, 'cleartext', 'cleartext', true),
            $this->column($view, $query, 'unreviewed', 'unreviewed', true),
            $this->column($view, $query, 'destinations', 'destinations', true),
            $this->column($view, $query, 'lastSeen', 'lastSeen'),
        ];
        $rows = [];
        foreach ($page->rows as $row) {
            $caller = $period + ['caller' => $row->key];
            $rows[] = [
                'cells' => [
                    $this->caller(
                        $row,
                        [
                            ['label' => $this->labels->get('link.destinations'), 'url' => $this->links->to(LinksInterface::VIEW_DESTINATIONS, $caller)],
                            ['label' => $this->labels->get('link.denials'), 'url' => $this->links->to(LinksInterface::VIEW_DENIALS, $caller)],
                        ],
                    ),
                    $this->risk($row->assessment),
                    $this->factors($row->assessment),
                    $this->number($row->facts->total),
                    $this->number($row->facts->allowed),
                    $this->number($row->facts->blocked),
                    $this->number($row->facts->notBlocked()),
                    $this->number($row->facts->cleartextSent),
                    $this->number($row->facts->unboundSent),
                    $this->number(count($row->facts->destinations)),
                    $this->text($this->labels->time($row->facts->lastSeen)),
                ],
            ];
        }
        $notices = [];
        if ($storage['destinationSource'] === DestinationIdentifier::SOURCE_NONE) {
            $notices[] = $this->notice('destinationsNotRecorded', -1);
        }

        return $this->listing($view, $query, $storage, $page, $columns, $rows, $notices, [$this->decisions($query), $this->levels($query)]);
    }

    /**
     * @param Storage                   $storage
     * @param ResultPage<SubjectReport> $page
     * @param list<string>              $callers
     *
     * @return array<string,mixed>
     */
    public function destinations(ViewQuery $query, array $storage, ResultPage $page, array $callers): array
    {
        $view    = LinksInterface::VIEW_DESTINATIONS;
        $columns = [
            $this->column($view, $query, 'destination', 'label'),
            $this->column($view, $query, 'risk', 'risk'),
            $this->column($view, $query, 'factors'),
            $this->column($view, $query, 'total', 'total', true),
            $this->column($view, $query, 'allowed', '', true),
            $this->column($view, $query, 'blocked', 'blocked', true),
            $this->column($view, $query, 'notBlocked', 'notBlocked', true),
            $this->column($view, $query, 'cleartext', 'cleartext', true),
            $this->column($view, $query, 'unreviewed', 'unreviewed', true),
            $this->column($view, $query, 'callers'),
            $this->column($view, $query, 'lastSeen', 'lastSeen'),
        ];
        $rows = [];
        foreach ($page->rows as $row) {
            $rows[] = [
                'cells' => [
                    $this->destination($row),
                    $this->risk($row->assessment),
                    $this->factors($row->assessment),
                    $this->number($row->facts->total),
                    $this->number($row->facts->allowed),
                    $this->number($row->facts->blocked),
                    $this->number($row->facts->notBlocked()),
                    $this->number($row->facts->cleartextSent),
                    $this->number($row->facts->unboundSent),
                    $this->counted($row->facts->callers, true),
                    $this->text($this->labels->time($row->facts->lastSeen)),
                ],
            ];
        }
        $notices = match ($storage['destinationSource']) {
            DestinationIdentifier::SOURCE_NONE                                       => [$this->notice('destinationsNotRecorded', -1)],
            DestinationIdentifier::SOURCE_ENV, DestinationIdentifier::SOURCE_DERIVED => [$this->notice('destinationsPseudonymised', -1)],
            default                                                                  => [],
        };

        return $this->listing($view, $query, $storage, $page, $columns, $rows, $notices, [$this->callers($query, $callers), $this->decisions($query), $this->levels($query)]);
    }

    /**
     * @param Storage                  $storage
     * @param ResultPage<DenialReport> $page
     * @param list<string>             $callers
     *
     * @return array<string,mixed>
     */
    public function denials(ViewQuery $query, array $storage, ResultPage $page, array $callers): array
    {
        $view    = LinksInterface::VIEW_DENIALS;
        $columns = [
            $this->column($view, $query, 'reason', 'label'),
            $this->column($view, $query, 'factor', 'risk'),
            $this->column($view, $query, 'total', 'total', true),
            $this->column($view, $query, 'blocked', 'blocked', true),
            $this->column($view, $query, 'notBlocked', 'notBlocked', true),
            $this->column($view, $query, 'addressClasses'),
            $this->column($view, $query, 'callers'),
            $this->column($view, $query, 'destinations', '', true),
            $this->column($view, $query, 'lastSeen', 'lastSeen'),
        ];
        $manual = $this->manual();
        $rows   = [];
        foreach ($page->rows as $row) {
            $weight = RiskAssessor::WEIGHTS[$row->factor] ?? null;
            $rows[] = [
                'cells' => [
                    [
                        'type'      => 'reason',
                        'code'      => $row->reason,
                        'trigger'   => $this->labels->get('reason.' . $row->reason . '.trigger'),
                        'next'      => $this->labels->get('reason.' . $row->reason . '.next'),
                        'manualUrl' => $manual,
                    ],
                    $weight === null
                        ? $this->text($this->labels->get('factor.none'))
                        : $this->text($this->labels->get('factor.' . $row->factor), $this->labels->format('factor.points', [$weight['blocked'], $weight['sent']])),
                    $this->number($row->total()),
                    $this->number($row->blocked),
                    $this->number($row->notBlocked),
                    $this->counted($row->addressClasses, false),
                    $this->counted($row->callers, true),
                    $this->number($row->destinations),
                    $this->text($this->labels->time($row->lastSeen)),
                ],
            ];
        }
        // Here the filter restricts the counted decisions; in the other lists it selects rows.
        $decisions = $this->decisions($query, ['deny', 'would_deny', 'unverifiable'], 'filter.decision.counted');

        return $this->listing($view, $query, $storage, $page, $columns, $rows, [], [$this->callers($query, $callers), $decisions]);
    }

    /**
     * @param Storage                   $storage
     * @param ResultPage<ProfileReport> $page
     * @param list<string>              $callers
     *
     * @return array<string,mixed>
     */
    public function profiles(ViewQuery $query, array $storage, ResultPage $page, array $callers): array
    {
        $view    = LinksInterface::VIEW_PROFILES;
        $columns = [
            $this->column($view, $query, 'profile', 'label'),
            $this->column($view, $query, 'status', 'risk'),
            $this->column($view, $query, 'owner'),
            $this->column($view, $query, 'scope'),
            $this->column($view, $query, 'reviewAfter'),
            $this->column($view, $query, 'expiresAt'),
            $this->column($view, $query, 'total', 'total', true),
            $this->column($view, $query, 'blocked', 'blocked', true),
            $this->column($view, $query, 'notBlocked', 'notBlocked', true),
            $this->column($view, $query, 'lastSeen', 'lastSeen'),
        ];
        $rows = [];
        foreach ($page->rows as $row) {
            $badges = [];
            foreach ($row->statuses as $status) {
                $badges[] = ['label' => $this->labels->get('status.' . $status), 'class' => self::STATUS_BADGES[$status] ?? 'default'];
            }
            $rows[] = [
                'cells' => [
                    ['type' => 'text', 'text' => $row->id, 'detail' => $row->origin, 'code' => true],
                    ['type' => 'badges', 'badges' => $badges],
                    $this->text($row->owner, $row->purpose),
                    $this->text(implode(', ', $row->methods), $row->configured ? $this->labels->format('profile.redirects', [$row->redirects]) : ''),
                    $this->text($row->reviewAfter),
                    $this->text($row->expiresAt),
                    $this->number($row->facts->total),
                    $this->number($row->facts->blocked),
                    $this->number($row->facts->notBlocked()),
                    $this->text($this->labels->time($row->facts->lastSeen)),
                ],
            ];
        }

        return $this->listing($view, $query, $storage, $page, $columns, $rows, [], [$this->callers($query, $callers)]);
    }

    /**
     * Export rows with fixed English column names and unformatted values. The last column,
     * "analysis_complete", is "no" on every row when the analysis of the period was shortened.
     *
     * @param LinksInterface::VIEW_*                               $view
     * @param ResultPage<SubjectReport|DenialReport|ProfileReport> $page
     *
     * @return array{header:list<string>,rows:list<list<int|string>>}
     */
    public function export(string $view, ResultPage $page): array
    {
        // A shortened analysis misses counters: every row says so, the file name too.
        $complete = $page->truncated ? 'no' : 'yes';
        $rows     = [];
        foreach ($page->rows as $row) {
            $rows[] = [...$this->exportRow($row), $complete];
        }
        $header = match ($view) {
            LinksInterface::VIEW_DENIALS  => ['reason_code', 'risk_factor', 'decisions', 'blocked', 'not_blocked', 'address_classes', 'callers', 'destinations', 'last_seen_utc'],
            LinksInterface::VIEW_PROFILES => [
                'profile',
                'configured',
                'origin',
                'owner',
                'purpose',
                'methods',
                'redirects',
                'review_after',
                'expires_at',
                'status',
                'decisions',
                'allowed',
                'blocked',
                'would_deny',
                'unverifiable',
                'last_seen_utc',
            ],
            default => [
                $view === LinksInterface::VIEW_DESTINATIONS ? 'destination' : 'caller',
                'kind',
                'title',
                'endpoint_profiles',
                'risk_level',
                'risk_score',
                'risk_factors',
                'decisions',
                'allowed',
                'blocked',
                'would_deny',
                'unverifiable',
                'sent_without_tls',
                'sent_without_profile',
                'sent_to_unusual_port',
                'callers',
                'destinations',
                'first_seen_utc',
                'last_seen_utc',
            ],
        };

        return ['header' => [...$header, 'analysis_complete'], 'rows' => $rows];
    }

    /**
     * One export row without the "analysis_complete" column.
     *
     * @return list<int|string>
     */
    private function exportRow(SubjectReport|DenialReport|ProfileReport $row): array
    {
        if ($row instanceof SubjectReport) {
            $factors = [];
            foreach ($row->assessment->factors as $factor) {
                $factors[] = $factor->id . ':' . $factor->points;
            }

            return [
                $row->key,
                $row->kind,
                $row->kind === SubjectReport::KIND_HMAC || $row->kind === SubjectReport::KIND_HOST ? '' : $row->title,
                implode(' ', $row->aliases),
                $row->assessment->level,
                $row->assessment->score,
                implode(' ', $factors),
                $row->facts->total,
                $row->facts->allowed,
                $row->facts->blocked,
                $row->facts->wouldDeny,
                $row->facts->unverifiable,
                $row->facts->cleartextSent,
                $row->facts->unboundSent,
                $row->facts->unusualPortSent,
                count($row->facts->callers),
                count($row->facts->destinations),
                $this->instant($row->facts->firstSeen),
                $this->instant($row->facts->lastSeen),
            ];
        }
        if ($row instanceof DenialReport) {
            return [
                $row->reason,
                $row->factor,
                $row->total(),
                $row->blocked,
                $row->notBlocked,
                $this->pairs($row->addressClasses),
                $this->pairs($row->callers),
                $row->destinations,
                $this->instant($row->lastSeen),
            ];
        }

        return [
            $row->id,
            $row->configured ? 'yes' : 'no',
            $row->origin,
            $row->owner,
            $row->purpose,
            implode(' ', $row->methods),
            $row->redirects,
            $row->reviewAfter,
            $row->expiresAt,
            implode(' ', $row->statuses),
            $row->facts->total,
            $row->facts->allowed,
            $row->facts->blocked,
            $row->facts->wouldDeny,
            $row->facts->unverifiable,
            $this->instant($row->facts->lastSeen),
        ];
    }

    /**
     * Compact rows for the overview.
     *
     * @param ResultPage<SubjectReport> $page
     *
     * @return list<Row>
     */
    private function subjects(ResultPage $page, bool $callers): array
    {
        $rows = [];
        foreach ($page->rows as $row) {
            $rows[] = [
                'cells' => [
                    $callers ? $this->caller($row, []) : $this->destination($row),
                    $this->risk($row->assessment),
                    $this->number($row->facts->total),
                    $this->number($row->facts->blocked),
                    $this->number($row->facts->notBlocked()),
                ],
            ];
        }

        return $rows;
    }

    /**
     * @param LinksInterface::VIEW_*    $view
     * @param Storage                   $storage
     * @param ResultPage<mixed>         $page
     * @param list<Column>              $columns
     * @param list<Row>                 $rows
     * @param list<Notice>              $notices
     * @param list<array<string,mixed>> $selects
     *
     * @return array<string,mixed>
     */
    private function listing(string $view, ViewQuery $query, array $storage, ResultPage $page, array $columns, array $rows, array $notices, array $selects): array
    {
        $shown   = $query->withPage($page->page);
        $first   = $page->total === 0 ? 0 : ($page->page - 1) * ViewQuery::PAGE_SIZE + 1;
        $sorting = array_intersect_key($query->arguments(), ['period' => true, 'sort' => true, 'direction' => true]);

        return $this->frame($view, $query, $storage, $page->truncated, $notices, $page->observed, $page->plainHosts) + [
            'heading'  => $this->labels->get('tab.' . $view),
            'lead'     => $this->labels->get('lead.' . $view),
            'riskNote' => $view === LinksInterface::VIEW_EXTENSIONS || $view === LinksInterface::VIEW_DESTINATIONS,
            'filter'   => [
                // The form sends the filters itself; its address keeps the period and the sorting.
                'url'        => $this->links->to($view, $sorting),
                'search'     => $query->search,
                'searchHelp' => $this->labels->get('filter.search.' . $view),
                'selects'    => $selects,
                'active'     => $query->filtered(),
            ],
            'table'      => $this->table('tab.' . $view, $columns, $rows, $query->filtered() ? 'empty.filtered' : 'empty.' . $view),
            'pagination' => [
                'summary' => $this->labels->format(
                    'pagination.summary',
                    [
                        $this->labels->number($first),
                        $this->labels->number($first === 0 ? 0 : $first + count($rows) - 1),
                        $this->labels->number($page->total),
                        $this->labels->number($page->page),
                        $this->labels->number($page->pages),
                    ],
                ),
                'previousUrl' => $page->page > 1 ? $this->links->to($view, $shown->withPage($page->page - 1)->arguments()) : '',
                'nextUrl'     => $page->page < $page->pages ? $this->links->to($view, $shown->withPage($page->page + 1)->arguments()) : '',
            ],
            'exportUrl' => $page->total > 0 ? $this->links->to(LinksInterface::VIEW_EXPORT, ['view' => $view] + $query->withPage(1)->arguments()) : '',
        ];
    }

    /**
     * @param LinksInterface::VIEW_* $view
     *
     * @return Column
     */
    private function column(string $view, ViewQuery $query, string $label, string $sort = '', bool $numeric = false): array
    {
        [$sorted, $indicator] = match (true) {
            $sort === '' || $query->sort !== $sort => ['none', ''],
            $query->descending                     => ['descending', '▼'],
            default                                => ['ascending', '▲'],
        };

        return [
            'label'     => $this->labels->get('column.' . $label),
            'numeric'   => $numeric,
            'sortUrl'   => $sort === '' ? '' : $this->links->to($view, $query->withSort($sort)->arguments()),
            'sorted'    => $sorted,
            'indicator' => $indicator,
        ];
    }

    /**
     * @param list<Column> $columns
     * @param list<Row>    $rows
     *
     * @return Table
     */
    private function table(string $caption, array $columns, array $rows, string $empty = 'empty.period'): array
    {
        return [
            'caption'     => $this->labels->get($caption),
            'columns'     => $columns,
            'columnCount' => count($columns),
            'rows'        => $rows,
            'empty'       => $this->labels->get($empty),
        ];
    }

    /** @return Cell */
    private function number(int $value): array
    {
        return ['type' => 'number', 'text' => $this->labels->number($value), 'numeric' => true];
    }

    /** @return Cell */
    private function text(string $text, string $detail = ''): array
    {
        return ['type' => 'text', 'text' => $text, 'detail' => $detail, 'code' => false];
    }

    /**
     * @param list<array{label:string,url:string}> $links
     *
     * @return Cell
     */
    private function caller(SubjectReport $row, array $links): array
    {
        $named = !in_array($row->key, [CallerResolver::UNKNOWN, CallerResolver::PROJECT, ''], true);

        return [
            'type'       => 'subject',
            'label'      => $named ? $row->label : $this->labels->get('caller.' . $row->kind),
            'code'       => $named,
            'badge'      => $this->labels->get('kind.' . $row->kind),
            'badgeClass' => self::KIND_BADGES[$row->kind] ?? 'default',
            'detail'     => $named ? $row->title : $this->labels->get('caller.' . $row->kind . '.detail'),
            'links'      => $links,
        ];
    }

    /** @return Cell */
    private function destination(SubjectReport $row): array
    {
        $named  = $row->kind === SubjectReport::KIND_HOST || $row->kind === SubjectReport::KIND_HMAC;
        $detail = $row->aliases === [] ? '' : $this->labels->format('destination.profiles', [implode(', ', $row->aliases)]);

        return [
            'type'       => 'subject',
            'label'      => $named ? $row->label : $this->labels->get('destination.' . $row->kind),
            'code'       => $named,
            'badge'      => $this->labels->get('kind.' . $row->kind),
            'badgeClass' => self::KIND_BADGES[$row->kind] ?? 'default',
            'detail'     => $named ? $detail : $this->labels->get('destination.' . $row->kind . '.detail'),
            'links'      => [],
        ];
    }

    /** @return Cell */
    private function risk(RiskAssessment $assessment): array
    {
        $bars = [];
        for ($index = 0; $index < 4; ++$index) {
            $height = 4 + 4 * $index;
            $bars[] = ['x' => 6 * $index, 'y' => 16 - $height, 'height' => $height, 'on' => $index <= $assessment->rank()];
        }

        return [
            'type'  => 'risk',
            'level' => in_array($assessment->level, [RiskAssessor::LEVEL_MEDIUM, RiskAssessor::LEVEL_HIGH, RiskAssessor::LEVEL_CRITICAL], true)
                ? $assessment->level
                : RiskAssessor::LEVEL_LOW,
            'label' => $this->labels->get('level.' . $assessment->level),
            'score' => $this->labels->format('risk.score', [$assessment->score]),
            'bars'  => $bars,
        ];
    }

    /** @return Cell */
    private function factors(RiskAssessment $assessment): array
    {
        $factors = [];
        foreach ($assessment->factors as $factor) {
            $evidence = $this->labels->format(
                'factor.' . $factor->id . '.evidence',
                [$this->labels->number($factor->blocked), $this->labels->number($factor->notBlocked)],
            );
            $factors[] = [
                'label'    => $this->labels->get('factor.' . $factor->id),
                'points'   => $this->labels->format('factor.plus', [$factor->points]),
                'evidence' => $factor->details === [] ? $evidence : $evidence . ' (' . implode(', ', $factor->details) . ')',
            ];
        }

        return ['type' => 'factors', 'factors' => $factors, 'none' => $this->labels->get('factor.none')];
    }

    /**
     * The entries with the most decisions, the rest summed up.
     *
     * @param array<array-key,int> $counts
     *
     * @return Cell
     */
    private function counted(array $counts, bool $callers): array
    {
        arsort($counts, SORT_NUMERIC);
        $items = [];
        foreach (array_slice($counts, 0, self::LIST_LENGTH, true) as $name => $hits) {
            $name = (string) $name;
            if ($callers && in_array($name, [CallerResolver::UNKNOWN, CallerResolver::PROJECT], true)) {
                $name = $this->labels->get('caller.' . ($name === CallerResolver::UNKNOWN ? SubjectReport::KIND_UNKNOWN : SubjectReport::KIND_PROJECT));
            }
            $items[] = $this->labels->format('list.item', [$name, $this->labels->number($hits)]);
        }
        if (count($counts) > self::LIST_LENGTH) {
            $items[] = $this->labels->format('list.more', [$this->labels->number(count($counts) - self::LIST_LENGTH)]);
        }

        return ['type' => 'list', 'items' => $items];
    }

    /**
     * @param list<string> $callers
     *
     * @return array<string,mixed>
     */
    private function callers(ViewQuery $query, array $callers): array
    {
        if ($query->caller !== '' && !in_array($query->caller, $callers, true)) {
            $callers[] = $query->caller;
        }
        $options = [['value' => '', 'label' => $this->labels->get('filter.any'), 'selected' => $query->caller === '']];
        foreach ($callers as $caller) {
            $label = match ($caller) {
                CallerResolver::UNKNOWN => $this->labels->get('caller.' . SubjectReport::KIND_UNKNOWN),
                CallerResolver::PROJECT => $this->labels->get('caller.' . SubjectReport::KIND_PROJECT),
                default                 => $caller,
            };
            $options[] = ['value' => $caller, 'label' => $label, 'selected' => $caller === $query->caller];
        }

        return ['name' => 'caller', 'label' => $this->labels->get('filter.caller'), 'options' => $options];
    }

    /**
     * @param list<string> $decisions
     * @param string       $label     "filter.decision.rows" where the filter selects rows that keep all their decisions
     *
     * @return array<string,mixed>
     */
    private function decisions(ViewQuery $query, array $decisions = ViewQuery::DECISIONS, string $label = 'filter.decision.rows'): array
    {
        $options = [['value' => '', 'label' => $this->labels->get('filter.any'), 'selected' => $query->decision === '']];
        foreach ($decisions as $decision) {
            $options[] = ['value' => $decision, 'label' => $this->labels->get('decision.' . $decision), 'selected' => $decision === $query->decision];
        }

        return ['name' => 'decision', 'label' => $this->labels->get($label), 'options' => $options];
    }

    /** @return array<string,mixed> */
    private function levels(ViewQuery $query): array
    {
        $options = [['value' => '', 'label' => $this->labels->get('filter.any'), 'selected' => $query->level === '']];
        foreach (ViewQuery::LEVELS as $level) {
            $options[] = ['value' => $level, 'label' => $this->labels->get('filter.level.' . $level), 'selected' => $level === $query->level];
        }

        return ['name' => 'level', 'label' => $this->labels->get('filter.level'), 'options' => $options];
    }

    /**
     * @param Health $health
     *
     * @return array<string,mixed>
     */
    private function health(array $health): array
    {
        if (!$health['available']) {
            return [
                'state'      => 'danger',
                'stateLabel' => $this->labels->get('health.state.danger'),
                'headline'   => $this->labels->get('health.unavailable'),
                'items'      => [],
                'warnings'   => [],
            ];
        }
        [$state, $headline] = match (true) {
            !$health['configurationValid'] => ['danger', 'health.invalid'],
            $health['mode'] === 'disabled' => ['warning', 'health.disabled'],
            $health['reasonCode'] !== ''   => ['danger', 'health.unsupported'],
            $health['mode'] === 'observe'  => ['warning', 'health.observe'],
            $health['protected']           => ['success', 'health.protected'],
            default                        => ['warning', 'health.unprotected'],
        };
        $items = [];
        if ($health['mode'] !== '') {
            $items[] = ['label' => $this->labels->get('health.mode'), 'value' => $health['mode'], 'detail' => $this->labels->get('mode.' . $health['mode']), 'code' => true];
        }
        if ($health['policyRevision'] !== '') {
            $items[] = ['label' => $this->labels->get('health.revision'), 'value' => $health['policyRevision'], 'detail' => $this->labels->get('health.revision.detail'), 'code' => true];
        }
        if ($health['reasonCode'] !== '') {
            $items[] = [
                'label'  => $this->labels->get('health.reason'),
                'value'  => $health['reasonCode'],
                'detail' => $this->labels->get('reason.' . $health['reasonCode'] . '.next'),
                'code'   => true,
            ];
        }
        $warnings = [];
        if ($health['overdueReviews'] !== []) {
            $warnings[] = $this->labels->format('health.overdue', [implode(', ', $health['overdueReviews'])]);
        }
        if ($health['tlsVerificationNotRequired']) {
            $warnings[] = $this->labels->get('health.tls');
        }
        if ($health['proxyVariables'] !== []) {
            $warnings[] = $this->labels->format('health.proxy', [implode(', ', $health['proxyVariables'])]);
        }

        return [
            'state'      => $state,
            'stateLabel' => $this->labels->get('health.state.' . $state),
            'headline'   => $this->labels->get($headline),
            'items'      => $items,
            'warnings'   => $warnings,
        ];
    }

    /**
     * @param array<string,Totals> $totals
     *
     * @return Table
     */
    private function totals(array $totals, int $retentionDays): array
    {
        $columns = [];
        foreach (['period' => false, 'allowed' => true, 'blocked' => true, 'wouldDeny' => true, 'unverifiable' => true, 'total' => true] as $label => $numeric) {
            $columns[] = ['label' => $this->labels->get('column.' . $label), 'numeric' => $numeric, 'sortUrl' => '', 'sorted' => 'none', 'indicator' => ''];
        }
        $rows = [];
        foreach (Period::cases() as $period) {
            $sum   = $totals[$period->value] ?? ['allowed' => 0, 'blocked' => 0, 'wouldDeny' => 0, 'unverifiable' => 0, 'total' => 0];
            $label = $this->labels->get('period.' . $period->value);
            // Every row is shown whatever period is selected: a row cut by the retention period says so itself.
            if ($period->hours() > $retentionDays * 24) {
                $label = $this->labels->format('totals.retained', [$label, $this->labels->number($retentionDays)]);
            }
            $rows[] = [
                'cells' => [
                    $this->text($label),
                    $this->number($sum['allowed']),
                    $this->number($sum['blocked']),
                    $this->number($sum['wouldDeny']),
                    $this->number($sum['unverifiable']),
                    $this->number($sum['total']),
                ],
            ];
        }

        return $this->table('totals.title', $columns, $rows);
    }

    /**
     * @param list<TrendPoint> $trend
     *
     * @return array<string,mixed>
     */
    private function chart(array $trend, Period $period): array
    {
        $chart = TrendChart::build($trend);
        $bars  = [];
        $total = 0;
        $marks = [];
        foreach ($chart['bars'] as $bar) {
            $total += $bar['total'];
            $note                    = $this->coverage($bar['coverage'], $bar['start'], $bar['until']);
            $marks[$bar['coverage']] = true;
            $bars[]                  = $bar + [
                'tooltip' => $this->labels->format(
                    'trend.tooltip',
                    [
                        $bar['label'],
                        $this->labels->number($bar['total']),
                        $this->labels->number($bar['allowed']),
                        $this->labels->number($bar['blocked']),
                        $this->labels->number($bar['notBlocked']),
                    ],
                ) . ($note === '' ? '' : "\n" . $note),
            ];
        }
        $ticks = [];
        foreach ($chart['ticks'] as $tick) {
            $ticks[] = $tick + ['label' => $this->labels->number($tick['value']), 'labelY' => $tick['y'] + 4];
        }
        $legend = [];
        foreach ([TrendChart::SERIES_ALLOWED => 'tile.allowed', TrendChart::SERIES_BLOCKED => 'tile.blocked', TrendChart::SERIES_NOT_BLOCKED => 'tile.notBlocked'] as $series => $label) {
            $legend[] = ['series' => $series, 'label' => $this->labels->get($label)];
        }
        foreach ([TrendPoint::COVERAGE_PARTIAL, TrendPoint::COVERAGE_EXPIRED] as $coverage) {
            if (isset($marks[$coverage])) {
                $legend[] = ['series' => $coverage, 'label' => $this->labels->get('trend.legend.' . $coverage)];
            }
        }

        return [
            'width'       => $chart['width'],
            'height'      => $chart['height'],
            'left'        => $chart['left'],
            'right'       => $chart['right'],
            'top'         => $chart['top'],
            'baseline'    => $chart['baseline'],
            'labelY'      => $chart['labelY'],
            'tickX'       => $chart['left'] - 6,
            'slot'        => TrendChart::SLOT,
            'plotHeight'  => TrendChart::PLOT_HEIGHT,
            'ticks'       => $ticks,
            'bars'        => $bars,
            'legend'      => $legend,
            'empty'       => $total === 0,
            'emptyText'   => $this->labels->get('empty.period'),
            'description' => $this->labels->format(
                'trend.description',
                [$this->labels->get('period.' . $period->value), $this->labels->get($period === Period::Day ? 'trend.hour' : 'trend.day')],
            ),
        ];
    }

    /**
     * @param list<TrendPoint> $trend
     *
     * @return Table
     */
    private function trendTable(array $trend, Period $period): array
    {
        $columns = [];
        foreach ([$period === Period::Day ? 'hour' : 'day' => false, 'allowed' => true, 'blocked' => true, 'notBlocked' => true, 'total' => true] as $label => $numeric) {
            $columns[] = ['label' => $this->labels->get('column.' . $label), 'numeric' => $numeric, 'sortUrl' => '', 'sorted' => 'none', 'indicator' => ''];
        }
        $rows = [];
        foreach ($trend as $point) {
            $rows[] = [
                'cells' => [
                    $this->text($this->labels->time($point->start), $this->coverage($point->coverage, $point->start, $point->until)),
                    $this->number($point->allowed),
                    $this->number($point->blocked),
                    $this->number($point->notBlocked),
                    $this->number($point->total()),
                ],
            ];
        }

        return $this->table('trend.table', $columns, $rows);
    }

    /** What a trend column misses, or an empty string when it covers its whole hour or day. */
    private function coverage(string $coverage, int $start, int $until): string
    {
        return match ($coverage) {
            TrendPoint::COVERAGE_PARTIAL => $this->labels->format('trend.partial', [$this->labels->time($start), $this->labels->time($until)]),
            TrendPoint::COVERAGE_EXPIRED => $this->labels->get('trend.expired'),
            default                      => '',
        };
    }

    /**
     * @param Storage $storage
     *
     * @return list<array{label:string,value:string}>
     */
    private function storage(array $storage): array
    {
        $never = $this->labels->get('storage.never');
        $time  = fn (?int $timestamp): string => $timestamp === null || $timestamp <= 0 ? $never : $this->labels->time($timestamp);

        return [
            ['label' => $this->labels->get('storage.recording'), 'value' => $this->labels->get($storage['enabled'] ? 'storage.on' : 'storage.off')],
            ['label' => $this->labels->get('storage.rows'), 'value' => $this->labels->number($storage['rows'])],
            ['label' => $this->labels->get('storage.oldest'), 'value' => $time($storage['oldest'])],
            ['label' => $this->labels->get('storage.newest'), 'value' => $time($storage['newest'])],
            ['label' => $this->labels->get('storage.retention'), 'value' => $this->labels->number($storage['retentionDays'])],
            ['label' => $this->labels->get('storage.limit'), 'value' => $this->labels->number($storage['maxRowsPerHour'])],
            ['label' => $this->labels->get('storage.destinations'), 'value' => $this->labels->get('storage.source.' . $storage['destinationSource'])],
        ];
    }

    /**
     * @param list<int|string> $arguments
     *
     * @return Notice
     */
    private function notice(string $key, int $state, array $arguments = []): array
    {
        return [
            'state' => $state,
            'title' => $this->labels->get('notice.' . $key . '.title'),
            'text'  => $this->labels->format('notice.' . $key . '.text', $arguments),
        ];
    }

    private function manual(): string
    {
        return 'https://docs.typo3.org/p/netresearch/nr-http-guard/main/'
            . ($this->labels->manualLanguage() === 'de' ? 'de-de' : 'en-us')
            . '/Operations/Reasons.html#operations-reasons';
    }

    /** @param array<string,int> $counts */
    private function pairs(array $counts): string
    {
        $pairs = [];
        foreach ($counts as $name => $hits) {
            $pairs[] = $name . ':' . $hits;
        }

        return implode(' ', $pairs);
    }

    private function instant(int $timestamp): string
    {
        return $timestamp <= 0 ? '' : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
