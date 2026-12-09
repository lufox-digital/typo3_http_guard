<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Analysis\DenialReport;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Analysis\TrendPoint;
use Netresearch\NrHttpGuard\Analysis\UsageFacts;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Backend\View\Presenter;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use Netresearch\NrHttpGuard\Tests\Fixtures\FileLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\RouteLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The labels of these tests echo the requested key and arguments, so each expectation states
 * exactly which text the presenter asks for. A separate test checks the keys against the
 * shipped language files.
 */
final class PresenterTest extends TestCase
{
    private const MANUAL = 'https://docs.typo3.org/p/netresearch/nr-http-guard/main/en-us/Operations/Reasons.html#operations-reasons';

    private KeyLabels $labels;
    private Presenter $presenter;
    private string $timezone = 'UTC';

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        $this->labels    = new KeyLabels();
        $this->presenter = new Presenter($this->labels, new RouteLinks());
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    public function testTheFrameOffersEveryViewAndPeriodAndExplainsTheStateOfTheStore(): void
    {
        $query = new ViewQuery(Period::Week, caller: 'news', sort: 'total', page: 3);
        $own   = ['state' => 0, 'title' => 'own', 'text' => 'notice'];
        $frame = $this->presenter->frame('destinations', $query, self::storage(['available' => false, 'enabled' => false]), true, [$own]);
        self::assertSame(['view', 'ui', 'tabs', 'periods', 'notices', 'timeZone'], array_keys($frame));
        self::assertSame('destinations', $frame['view']);
        self::assertSame(
            [
                ['label' => '[tab.overview]', 'url' => '/overview?period=7d', 'active' => false],
                ['label' => '[tab.extensions]', 'url' => '/extensions?period=7d', 'active' => false],
                ['label' => '[tab.destinations]', 'url' => '/destinations?period=7d', 'active' => true],
                ['label' => '[tab.denials]', 'url' => '/denials?period=7d', 'active' => false],
                ['label' => '[tab.profiles]', 'url' => '/profiles?period=7d', 'active' => false],
            ],
            $frame['tabs'],
        );
        // Another period keeps filter and sorting and starts on the first page.
        self::assertSame(
            [
                ['label' => '[period.24h]', 'url' => '/destinations?period=24h&caller=news&sort=total', 'active' => false],
                ['label' => '[period.7d]', 'url' => '/destinations?period=7d&caller=news&sort=total', 'active' => true],
                ['label' => '[period.30d]', 'url' => '/destinations?period=30d&caller=news&sort=total', 'active' => false],
            ],
            $frame['periods'],
        );
        self::assertSame(
            [
                ['state' => 2, 'title' => '[notice.storageUnavailable.title]', 'text' => '[notice.storageUnavailable.text|]'],
                ['state' => -1, 'title' => '[notice.recordingDisabled.title]', 'text' => '[notice.recordingDisabled.text|]'],
                ['state' => 1, 'title' => '[notice.truncated.title]', 'text' => '[notice.truncated.text|#20000]'],
                $own,
            ],
            $frame['notices'],
        );
        self::assertSame('[note.timeZone|Europe/Berlin]', $frame['timeZone']);
        self::assertIsArray($frame['ui']);
        self::assertCount(23, $frame['ui']);
        foreach ($frame['ui'] as $name => $text) {
            self::assertSame('[' . str_replace('_', '.', (string) $name) . ']', $text);
        }
        self::assertSame(['[filter.search]', '[pagination.previous]', '[risk.note]'], [$frame['ui']['filter_search'], $frame['ui']['pagination_previous'], $frame['ui']['risk_note']]);
    }

    public function testEveryViewSaysWhenTheGuardIsDisabledOrWasOnlyObserving(): void
    {
        $disabled  = ['state' => 1, 'title' => '[notice.guardDisabled.title]', 'text' => '[notice.guardDisabled.text|]'];
        $truncated = ['state' => 1, 'title' => '[notice.truncated.title]', 'text' => '[notice.truncated.text|#20000]'];
        $observed  = ['state' => 1, 'title' => '[notice.observeMode.title]', 'text' => '[notice.observeMode.text|#7]'];
        $storage   = self::storage(['guardMode' => 'disabled']);
        $page      = new ResultPage([], 0, 1, 1, true, 7);
        $query     = new ViewQuery();
        foreach (
            [
                $this->presenter->extensions($query, $storage, $page),
                $this->presenter->destinations($query, $storage, $page, []),
                $this->presenter->denials($query, $storage, $page, []),
                $this->presenter->profiles($query, $storage, $page, []),
            ] as $model
        ) {
            self::assertSame([$disabled, $truncated, $observed], $model['notices']);
        }
        // "observe" is no reason for the first notice; one observed decision is enough for the last.
        self::assertSame(
            [['state' => 1, 'title' => '[notice.observeMode.title]', 'text' => '[notice.observeMode.text|#1]']],
            $this->presenter->frame('overview', $query, self::storage(['guardMode' => 'observe']), false, [], 1)['notices'],
        );
        self::assertSame([], $this->presenter->frame('overview', $query, self::storage(['guardMode' => '']), false, [], 0)['notices']);
    }

    public function testAReadableRecordingStoreNeedsNoNotice(): void
    {
        self::assertSame([], $this->presenter->frame('overview', new ViewQuery(), self::storage())['notices']);
        self::assertSame(
            [['state' => 1, 'title' => '[notice.truncated.title]', 'text' => '[notice.truncated.text|#20000]']],
            $this->presenter->frame('overview', new ViewQuery(), self::storage(), true)['notices'],
        );
        self::assertSame(
            [-1],
            array_column(self::list($this->presenter->frame('overview', new ViewQuery(), self::storage(['enabled' => false]))['notices']), 'state'),
        );
        self::assertSame(
            [2],
            array_column(self::list($this->presenter->frame('overview', new ViewQuery(), self::storage(['available' => false]))['notices']), 'state'),
        );
    }

    public function testHostNamesKeptInClearTextAreNamedWhileNewDecisionsStoreNone(): void
    {
        $kept = ['state' => 1, 'title' => '[notice.destinationsPlainKept.title]', 'text' => '[notice.destinationsPlainKept.text|]'];
        foreach (['env', 'derived', 'none'] as $source) {
            self::assertSame([$kept], $this->presenter->frame('overview', new ViewQuery(), self::storage(['destinationSource' => $source]), false, [], 0, true)['notices'], $source);
        }
        // In plain mode host names in clear text are expected, and a period without them needs no notice.
        self::assertSame([], $this->presenter->frame('overview', new ViewQuery(), self::storage(), false, [], 0, true)['notices']);
        self::assertSame([], $this->presenter->frame('overview', new ViewQuery(), self::storage(['destinationSource' => 'env']), false, [], 0, false)['notices']);
        // Every list takes it from its page, the overview from the analysis of its short lists.
        $page = new ResultPage([], 0, 1, 1, false, 0, true);
        self::assertSame(
            ['[notice.destinationsPlainKept.title]', '[notice.destinationsPseudonymised.title]'],
            array_column(self::list($this->presenter->destinations(new ViewQuery(), self::storage(['destinationSource' => 'env']), $page, [])['notices']), 'title'),
        );
        self::assertSame([$kept], $this->presenter->denials(new ViewQuery(), self::storage(['destinationSource' => 'none']), $page, [])['notices']);
        $empty = new ResultPage([], 0, 1, 1, false);
        self::assertSame(
            [$kept],
            $this->presenter->overview(new ViewQuery(), self::storage(['destinationSource' => 'derived']), self::health(), [], [], $page, $empty, $empty)['notices'],
        );
    }

    public function testAPeriodLongerThanTheRetentionPeriodIsExplained(): void
    {
        $notice = ['state' => -1, 'title' => '[notice.beyondRetention.title]', 'text' => '[notice.beyondRetention.text|#7]'];
        self::assertSame([$notice], $this->presenter->frame('overview', new ViewQuery(Period::Month), self::storage(['retentionDays' => 7]))['notices']);
        // Seven days of retention keep the whole week: the period ends with the current hour.
        self::assertSame([], $this->presenter->frame('overview', new ViewQuery(Period::Week), self::storage(['retentionDays' => 7]))['notices']);
        self::assertSame([], $this->presenter->frame('overview', new ViewQuery(Period::Day), self::storage(['retentionDays' => 1]))['notices']);
        // Twenty-nine days leave out the first day of the 30-day period, thirty keep all of it.
        self::assertSame(
            [['state' => -1, 'title' => '[notice.beyondRetention.title]', 'text' => '[notice.beyondRetention.text|#29]']],
            $this->presenter->frame('overview', new ViewQuery(Period::Month), self::storage(['retentionDays' => 29]))['notices'],
        );
        self::assertSame([], $this->presenter->frame('overview', new ViewQuery(Period::Month), self::storage(['retentionDays' => 30]))['notices']);
        self::assertSame(
            [['state' => -1, 'title' => '[notice.beyondRetention.title]', 'text' => '[notice.beyondRetention.text|#1]']],
            $this->presenter->frame('extensions', new ViewQuery(Period::Week), self::storage(['retentionDays' => 1]))['notices'],
        );
    }

    public function testTotalsRowsCutByTheRetentionPeriodSaySoWhateverPeriodIsSelected(): void
    {
        $empty  = new ResultPage([], 0, 1, 1, false);
        $labels = fn (int $days): array => array_map(
            static fn (array $row): mixed => self::list(self::map($row)['cells'])[0]['text'] ?? null,
            self::list(self::map($this->presenter->overview(new ViewQuery(), self::storage(['retentionDays' => $days]), self::health(), [], [], $empty, $empty, $empty)['totals'])['rows']),
        );
        self::assertSame(['[period.24h]', '[period.7d]', '[totals.retained|[period.30d]|#7]'], $labels(7));
        self::assertSame(['[period.24h]', '[period.7d]', '[totals.retained|[period.30d]|#29]'], $labels(29));
        self::assertSame(['[period.24h]', '[period.7d]', '[period.30d]'], $labels(30));
        self::assertSame(['[period.24h]', '[totals.retained|[period.7d]|#6]', '[totals.retained|[period.30d]|#6]'], $labels(6));
        self::assertSame(['[period.24h]', '[totals.retained|[period.7d]|#1]', '[totals.retained|[period.30d]|#1]'], $labels(1));
    }

    public function testTheTrendMarksColumnsThatCoverPartOfTheirTimeOrLieBeforeTheRetentionPeriod(): void
    {
        $hosts   = new ResultPage([], 0, 1, 1, false);
        $denials = new ResultPage([], 0, 1, 1, false);
        $trend   = [
            new TrendPoint(1000, '09-30', 0, 0, 0, TrendPoint::COVERAGE_EXPIRED, 87400),
            new TrendPoint(90000, '10-01', 3, 0, 1, TrendPoint::COVERAGE_PARTIAL, 172800),
            new TrendPoint(172800, '10-02', 5, 1, 0, TrendPoint::COVERAGE_FULL, 259200),
        ];
        $model = $this->presenter->overview(new ViewQuery(Period::Week), self::storage(), self::health(), [], $trend, $hosts, $hosts, $denials);
        $chart = self::map($model['chart']);
        $bars  = self::list($chart['bars']);
        self::assertSame(['expired', 'partial', 'full'], array_column($bars, 'coverage'));
        self::assertSame(
            [
                "[trend.tooltip|09-30|#0|#0|#0|#0]\n[trend.expired]",
                "[trend.tooltip|10-01|#4|#3|#0|#1]\n[trend.partial|@90000|@172800]",
                '[trend.tooltip|10-02|#6|#5|#1|#0]',
            ],
            array_column($bars, 'tooltip'),
        );
        // The legend explains the marks the chart uses.
        self::assertSame(
            ['allowed', 'blocked', 'not-blocked', 'partial', 'expired'],
            array_column(self::list($chart['legend']), 'series'),
        );
        self::assertSame(['[trend.legend.partial]', '[trend.legend.expired]'], array_slice(array_column(self::list($chart['legend']), 'label'), 3));
        self::assertSame(
            [
                ['type' => 'text', 'text' => '@1000', 'detail' => '[trend.expired]', 'code' => false],
                ['type' => 'text', 'text' => '@90000', 'detail' => '[trend.partial|@90000|@172800]', 'code' => false],
                ['type' => 'text', 'text' => '@172800', 'detail' => '', 'code' => false],
            ],
            array_column(array_column(self::list(self::map($model['trendTable'])['rows']), 'cells'), 0),
        );
        // Without such columns the legend shows the three series only.
        $full = $this->presenter->overview(new ViewQuery(Period::Week), self::storage(), self::health(), [], [$trend[2]], $hosts, $hosts, $denials);
        self::assertSame(['allowed', 'blocked', 'not-blocked'], array_column(self::list(self::map($full['chart'])['legend']), 'series'));
    }

    public function testExtensionsAreListedWithRiskFactorsFiguresAndLinks(): void
    {
        $query = new ViewQuery(Period::Day, search: 'n', sort: 'total', page: 2);
        $rows  = [
            self::subject('news', 'news', SubjectReport::KIND_EXTENSION, 'News', [Entries::entry(['hits' => 5])]),
            self::subject('.unknown', '.unknown', SubjectReport::KIND_UNKNOWN, '', [Entries::violation('address_forbidden', true, 'private_ipv4', 3, 'intranet.test')]),
        ];
        $model = $this->presenter->extensions($query, self::storage(), new ResultPage($rows, 27, 2, 2, false));

        self::assertSame(['extensions', '[tab.extensions]', '[lead.extensions]', true, []], [$model['view'], $model['heading'], $model['lead'], $model['riskNote'], $model['notices']]);
        $table = self::map($model['table']);
        self::assertSame(['[tab.extensions]', 11, '[empty.filtered]'], [$table['caption'], $table['columnCount'], $table['empty']]);
        $columns = self::list($table['columns']);
        self::assertSame(
            [
                '[column.extension]',
                '[column.risk]',
                '[column.factors]',
                '[column.total]',
                '[column.allowed]',
                '[column.blocked]',
                '[column.notBlocked]',
                '[column.cleartext]',
                '[column.unreviewed]',
                '[column.destinations]',
                '[column.lastSeen]',
            ],
            array_column($columns, 'label'),
        );
        self::assertSame([false, false, false, true, true, true, true, true, true, true, false], array_column($columns, 'numeric'));
        self::assertSame(
            [
                '/extensions?period=24h&search=n&sort=label&direction=asc',
                '/extensions?period=24h&search=n',
                '',
                '/extensions?period=24h&search=n&sort=total&direction=asc',
                '',
                '/extensions?period=24h&search=n&sort=blocked',
                '/extensions?period=24h&search=n&sort=notBlocked',
                '/extensions?period=24h&search=n&sort=cleartext',
                '/extensions?period=24h&search=n&sort=unreviewed',
                '/extensions?period=24h&search=n&sort=destinations',
                '/extensions?period=24h&search=n&sort=lastSeen',
            ],
            array_column($columns, 'sortUrl'),
        );
        self::assertSame(['none', 'none', 'none', 'descending', 'none', 'none', 'none', 'none', 'none', 'none', 'none'], array_column($columns, 'sorted'));
        self::assertSame(['', '', '', '▼', '', '', '', '', '', '', ''], array_column($columns, 'indicator'));

        $number = static fn (int $value): array => ['type' => 'number', 'text' => '#' . $value, 'numeric' => true];
        self::assertSame(
            [
                [
                    'cells' => [
                        [
                            'type'       => 'subject',
                            'label'      => 'news',
                            'code'       => true,
                            'badge'      => '[kind.extension]',
                            'badgeClass' => 'default',
                            'detail'     => 'News',
                            'links'      => [
                                ['label' => '[link.destinations]', 'url' => '/destinations?period=24h&caller=news'],
                                ['label' => '[link.denials]', 'url' => '/denials?period=24h&caller=news'],
                            ],
                        ],
                        [
                            'type'  => 'risk',
                            'level' => 'low',
                            'label' => '[level.low]',
                            'score' => '[risk.score|10]',
                            'bars'  => [
                                ['x' => 0, 'y' => 12, 'height' => 4, 'on' => true],
                                ['x' => 6, 'y' => 8, 'height' => 8, 'on' => false],
                                ['x' => 12, 'y' => 4, 'height' => 12, 'on' => false],
                                ['x' => 18, 'y' => 0, 'height' => 16, 'on' => false],
                            ],
                        ],
                        [
                            'type'    => 'factors',
                            'factors' => [
                                ['label' => '[factor.unreviewed_destination]', 'points' => '[factor.plus|10]', 'evidence' => '[factor.unreviewed_destination.evidence|#0|#5]'],
                            ],
                            'none' => '[factor.none]',
                        ],
                        $number(5),
                        $number(5),
                        $number(0),
                        $number(0),
                        $number(0),
                        $number(5),
                        $number(1),
                        ['type' => 'text', 'text' => '@2000', 'detail' => '', 'code' => false],
                    ],
                ],
                [
                    'cells' => [
                        [
                            'type'       => 'subject',
                            'label'      => '[caller.unknown]',
                            'code'       => false,
                            'badge'      => '[kind.unknown]',
                            'badgeClass' => 'warning',
                            'detail'     => '[caller.unknown.detail]',
                            'links'      => [
                                ['label' => '[link.destinations]', 'url' => '/destinations?period=24h&caller=.unknown'],
                                ['label' => '[link.denials]', 'url' => '/denials?period=24h&caller=.unknown'],
                            ],
                        ],
                        [
                            'type'  => 'risk',
                            'level' => 'medium',
                            'label' => '[level.medium]',
                            'score' => '[risk.score|30]',
                            'bars'  => [
                                ['x' => 0, 'y' => 12, 'height' => 4, 'on' => true],
                                ['x' => 6, 'y' => 8, 'height' => 8, 'on' => true],
                                ['x' => 12, 'y' => 4, 'height' => 12, 'on' => false],
                                ['x' => 18, 'y' => 0, 'height' => 16, 'on' => false],
                            ],
                        ],
                        [
                            'type'    => 'factors',
                            'factors' => [
                                ['label' => '[factor.internal_target]', 'points' => '[factor.plus|30]', 'evidence' => '[factor.internal_target.evidence|#3|#0] (private_ipv4)'],
                            ],
                            'none' => '[factor.none]',
                        ],
                        $number(3),
                        $number(0),
                        $number(3),
                        $number(0),
                        $number(0),
                        $number(0),
                        $number(1),
                        ['type' => 'text', 'text' => '@2000', 'detail' => '', 'code' => false],
                    ],
                ],
            ],
            $table['rows'],
        );
        $any = ['value' => '', 'label' => '[filter.any]', 'selected' => true];
        self::assertSame(
            [
                // The form keeps period and sorting; it sends the filters itself and starts on page one.
                'url'        => '/extensions?period=24h&sort=total',
                'search'     => 'n',
                'searchHelp' => '[filter.search.extensions]',
                'selects'    => [
                    [
                        // Here the filter selects rows: a row keeps all of its decisions.
                        'name'    => 'decision',
                        'label'   => '[filter.decision.rows]',
                        'options' => [
                            $any,
                            ['value' => 'allow', 'label' => '[decision.allow]', 'selected' => false],
                            ['value' => 'deny', 'label' => '[decision.deny]', 'selected' => false],
                            ['value' => 'would_deny', 'label' => '[decision.would_deny]', 'selected' => false],
                            ['value' => 'unverifiable', 'label' => '[decision.unverifiable]', 'selected' => false],
                        ],
                    ],
                    [
                        'name'    => 'level',
                        'label'   => '[filter.level]',
                        'options' => [
                            $any,
                            ['value' => 'medium', 'label' => '[filter.level.medium]', 'selected' => false],
                            ['value' => 'high', 'label' => '[filter.level.high]', 'selected' => false],
                            ['value' => 'critical', 'label' => '[filter.level.critical]', 'selected' => false],
                        ],
                    ],
                ],
                'active' => true,
            ],
            $model['filter'],
        );
        self::assertSame(
            ['summary' => '[pagination.summary|#26|#27|#27|#2|#2]', 'previousUrl' => '/extensions?period=24h&search=n&sort=total', 'nextUrl' => ''],
            $model['pagination'],
        );
        self::assertSame('/export?view=extensions&period=24h&search=n&sort=total', $model['exportUrl']);
    }

    public function testTheSelectedFiltersSortingAndPageAreKeptInEveryAddress(): void
    {
        $query = new ViewQuery(Period::Month, decision: 'deny', level: 'high', sort: 'label', descending: false, page: 2);
        $rows  = [self::subject('news', 'news', SubjectReport::KIND_EXTENSION, 'News', [Entries::entry()])];
        $model = $this->presenter->extensions($query, self::storage(['destinationSource' => 'none']), new ResultPage($rows, 51, 2, 3, true));
        self::assertSame(
            [
                'summary'     => '[pagination.summary|#26|#26|#51|#2|#3]',
                'previousUrl' => '/extensions?period=30d&decision=deny&level=high&sort=label&direction=asc',
                'nextUrl'     => '/extensions?period=30d&decision=deny&level=high&sort=label&direction=asc&page=3',
            ],
            $model['pagination'],
        );
        self::assertSame('/export?view=extensions&period=30d&decision=deny&level=high&sort=label&direction=asc', $model['exportUrl']);
        $filter = self::map($model['filter']);
        self::assertSame('/extensions?period=30d&sort=label&direction=asc', $filter['url']);
        $selects = self::list($filter['selects']);
        self::assertSame([false, false, true, false, false], array_column(self::list($selects[0]['options']), 'selected'));
        self::assertSame([false, false, true, false], array_column(self::list($selects[1]['options']), 'selected'));
        $columns = self::list(self::map($model['table'])['columns']);
        self::assertSame(['ascending', '▲', '/extensions?period=30d&decision=deny&level=high&sort=label'], [$columns[0]['sorted'], $columns[0]['indicator'], $columns[0]['sortUrl']]);
        self::assertSame(['none', '', '/extensions?period=30d&decision=deny&level=high'], [$columns[1]['sorted'], $columns[1]['indicator'], $columns[1]['sortUrl']]);
        // The analysis was cut, and extensions are counted without destinations.
        self::assertSame(
            [
                ['state' => 1, 'title' => '[notice.truncated.title]', 'text' => '[notice.truncated.text|#20000]'],
                ['state' => -1, 'title' => '[notice.destinationsNotRecorded.title]', 'text' => '[notice.destinationsNotRecorded.text|]'],
            ],
            $model['notices'],
        );
        $first = $this->presenter->extensions($query->withPage(1), self::storage(), new ResultPage($rows, 51, 1, 3, false));
        self::assertSame(
            ['summary' => '[pagination.summary|#1|#1|#51|#1|#3]', 'previousUrl' => '', 'nextUrl' => '/extensions?period=30d&decision=deny&level=high&sort=label&direction=asc&page=2'],
            $first['pagination'],
        );
    }

    public function testAnEmptyListSaysWhyAndOffersNoExport(): void
    {
        $empty = new ResultPage([], 0, 1, 1, false);
        foreach (['extensions', 'destinations', 'denials', 'profiles'] as $view) {
            $model = match ($view) {
                'extensions'   => $this->presenter->extensions(new ViewQuery(), self::storage(), $empty),
                'destinations' => $this->presenter->destinations(new ViewQuery(), self::storage(), $empty, []),
                'denials'      => $this->presenter->denials(new ViewQuery(), self::storage(), $empty, []),
                default        => $this->presenter->profiles(new ViewQuery(), self::storage(), $empty, []),
            };
            $table = self::map($model['table']);
            self::assertSame([[], '[empty.' . $view . ']', '[tab.' . $view . ']'], [$table['rows'], $table['empty'], $table['caption']]);
            self::assertSame(['summary' => '[pagination.summary|#0|#0|#0|#1|#1]', 'previousUrl' => '', 'nextUrl' => ''], $model['pagination']);
            self::assertSame('', $model['exportUrl']);
            self::assertFalse(self::map($model['filter'])['active']);
            self::assertSame('/' . $view . '?period=24h', self::map($model['filter'])['url']);
            self::assertSame('[filter.search.' . $view . ']', self::map($model['filter'])['searchHelp']);
            self::assertSame(in_array($view, ['extensions', 'destinations'], true), $model['riskNote']);
            self::assertSame('[lead.' . $view . ']', $model['lead']);
        }
        $filtered = $this->presenter->denials(new ViewQuery(caller: 'news'), self::storage(), $empty, ['news']);
        // In the denials the filter restricts what is counted, and the label says so.
        self::assertSame(['[filter.caller]', '[filter.decision.counted]'], array_column(self::list(self::map($filtered['filter'])['selects']), 'label'));
        self::assertSame('[filter.decision.rows]', self::list(self::map($this->presenter->destinations(new ViewQuery(), self::storage(), $empty, [])['filter'])['selects'])[1]['label']);
        self::assertSame('[empty.filtered]', self::map($filtered['table'])['empty']);
        self::assertTrue(self::map($filtered['filter'])['active']);
    }

    public function testDestinationsShowHowTheyWereRecordedAndWhoContactedThem(): void
    {
        $callers = ['.unknown' => 10, 'news' => 9, '.project' => 8, 'a' => 7, 'b' => 6, 'c' => 5, 'd' => 4];
        $many    = [];
        foreach ($callers as $caller => $hits) {
            $many[] = Entries::entry(['caller' => $caller, 'host' => 'erp.test', 'hits' => $hits]);
        }
        $pseudonym = str_repeat('ab', 32);
        $five      = [];
        foreach (['v' => 5, 'w' => 4, 'x' => 3, 'y' => 2, 'z' => 1] as $caller => $hits) {
            $five[] = Entries::entry(['caller' => $caller, 'host' => $pseudonym, 'hostMode' => StatisticsEntry::HOST_HMAC, 'hits' => $hits]);
        }
        $rows = [
            self::subject('plain:erp.test', 'erp.test', SubjectReport::KIND_HOST, 'erp.test', $many, ['erp', 'erp-write']),
            self::subject('hmac:' . $pseudonym, substr($pseudonym, 0, 12), SubjectReport::KIND_HMAC, $pseudonym, $five),
            self::subject('none:', '', SubjectReport::KIND_NONE, '', [Entries::entry(['host' => '', 'hostMode' => StatisticsEntry::HOST_NONE])]),
            self::subject('folded:', '', SubjectReport::KIND_FOLDED, '', [Entries::entry(['host' => '', 'hostMode' => StatisticsEntry::HOST_FOLDED, 'port' => 0])]),
        ];
        $query = new ViewQuery(caller: 'gone');
        $model = $this->presenter->destinations($query, self::storage(), new ResultPage($rows, 4, 1, 1, false), ['.project', '.unknown', 'news']);
        self::assertSame(['destinations', true, []], [$model['view'], $model['riskNote'], $model['notices']]);
        $table   = self::map($model['table']);
        $columns = self::list($table['columns']);
        self::assertSame(
            [
                '[column.destination]',
                '[column.risk]',
                '[column.factors]',
                '[column.total]',
                '[column.allowed]',
                '[column.blocked]',
                '[column.notBlocked]',
                '[column.cleartext]',
                '[column.unreviewed]',
                '[column.callers]',
                '[column.lastSeen]',
            ],
            array_column($columns, 'label'),
        );
        self::assertSame(
            ['label', '', '', 'total', '', 'blocked', 'notBlocked', 'cleartext', 'unreviewed', '', 'lastSeen'],
            array_map(
                static fn (array $column): string => preg_match('/sort=([A-Za-z]+)/', (string) $column['sortUrl'], $match) === 1 ? $match[1] : '',
                $columns,
            ),
        );
        self::assertSame('/destinations?period=24h&caller=gone&direction=asc', $columns[1]['sortUrl']);
        self::assertSame([false, false, false, true, true, true, true, true, true, false, false], array_column($columns, 'numeric'));
        $cells = static fn (int $row): array => self::list(self::list($table['rows'])[$row]['cells']);
        self::assertSame(
            [
                [
                    'type'       => 'subject',
                    'label'      => 'erp.test',
                    'code'       => true,
                    'badge'      => '[kind.plain]',
                    'badgeClass' => 'default',
                    'detail'     => '[destination.profiles|erp, erp-write]',
                    'links'      => [],
                ],
                '#49',
                '#49',
                '#0',
                '#0',
                '#0',
                '#49',
                [
                    'type'  => 'list',
                    'items' => [
                        '[list.item|[caller.unknown]|#10]',
                        '[list.item|news|#9]',
                        '[list.item|[caller.project]|#8]',
                        '[list.item|a|#7]',
                        '[list.item|b|#6]',
                        '[list.more|#2]',
                    ],
                ],
                '@2000',
            ],
            [$cells(0)[0], $cells(0)[3]['text'], $cells(0)[4]['text'], $cells(0)[5]['text'], $cells(0)[6]['text'], $cells(0)[7]['text'], $cells(0)[8]['text'], $cells(0)[9], $cells(0)[10]['text']],
        );
        self::assertSame(['risk', 'factors'], [$cells(0)[1]['type'], $cells(0)[2]['type']]);
        self::assertSame(
            [
                ['type' => 'subject', 'label' => 'abababababab', 'code' => true, 'badge' => '[kind.hmac]', 'badgeClass' => 'info', 'detail' => '', 'links' => []],
                // Exactly as many entries as the list shows: nothing is summed up.
                ['type' => 'list', 'items' => ['[list.item|v|#5]', '[list.item|w|#4]', '[list.item|x|#3]', '[list.item|y|#2]', '[list.item|z|#1]']],
            ],
            [$cells(1)[0], $cells(1)[9]],
        );
        self::assertSame(
            ['type' => 'subject', 'label' => '[destination.none]', 'code' => false, 'badge' => '[kind.none]', 'badgeClass' => 'warning', 'detail' => '[destination.none.detail]', 'links' => []],
            $cells(2)[0],
        );
        self::assertSame(
            ['type' => 'subject', 'label' => '[destination.folded]', 'code' => false, 'badge' => '[kind.folded]', 'badgeClass' => 'warning', 'detail' => '[destination.folded.detail]', 'links' => []],
            $cells(3)[0],
        );
        $selects = self::list(self::map($model['filter'])['selects']);
        self::assertSame(['caller', 'decision', 'level'], array_column($selects, 'name'));
        self::assertSame(
            [
                'name'    => 'caller',
                'label'   => '[filter.caller]',
                'options' => [
                    ['value' => '', 'label' => '[filter.any]', 'selected' => false],
                    ['value' => '.project', 'label' => '[caller.project]', 'selected' => false],
                    ['value' => '.unknown', 'label' => '[caller.unknown]', 'selected' => false],
                    ['value' => 'news', 'label' => 'news', 'selected' => false],
                    // A selected caller without decisions in the period stays selectable.
                    ['value' => 'gone', 'label' => 'gone', 'selected' => true],
                ],
            ],
            $selects[0],
        );
        $known = self::list(self::list(self::map($this->presenter->destinations(new ViewQuery(caller: 'news'), self::storage(), new ResultPage([], 0, 1, 1, false), ['news'])['filter'])['selects'])[0]['options']);
        self::assertSame([['', false], ['news', true]], array_map(static fn (array $option): array => [$option['value'], $option['selected']], $known));
    }

    /** @return iterable<string,array{0:string,1:list<string>,2:list<string>}> */
    public static function recordingModes(): iterable
    {
        yield 'plain' => ['plain', [], []];
        yield 'environment key' => ['env', ['[notice.destinationsPseudonymised.title]'], []];
        yield 'derived key' => ['derived', ['[notice.destinationsPseudonymised.title]'], []];
        yield 'none' => ['none', ['[notice.destinationsNotRecorded.title]'], ['[notice.destinationsNotRecorded.title]']];
    }

    /**
     * @param list<string> $destinations
     * @param list<string> $extensions
     */
    #[DataProvider('recordingModes')]
    public function testTheNoticeAboutDestinationsFollowsTheRecordingMode(string $source, array $destinations, array $extensions): void
    {
        $empty   = new ResultPage([], 0, 1, 1, false);
        $storage = self::storage(['destinationSource' => $source]);
        self::assertSame($destinations, array_column(self::list($this->presenter->destinations(new ViewQuery(), $storage, $empty, [])['notices']), 'title'));
        self::assertSame($extensions, array_column(self::list($this->presenter->extensions(new ViewQuery(), $storage, $empty)['notices']), 'title'));
        foreach (self::list($this->presenter->destinations(new ViewQuery(), $storage, $empty, [])['notices']) as $notice) {
            self::assertSame(-1, $notice['state']);
            self::assertSame(str_replace('.title]', '.text|]', (string) $notice['title']), $notice['text']);
        }
        self::assertSame([], $this->presenter->denials(new ViewQuery(), $storage, $empty, [])['notices']);
        self::assertSame([], $this->presenter->profiles(new ViewQuery(), $storage, $empty, [])['notices']);
    }

    public function testDenialsExplainTheReasonAndLinkToTheManual(): void
    {
        $rows = [
            new DenialReport('address_forbidden', 'internal_target', 3, 2, ['private_ipv4' => 4, 'loopback' => 1], ['news' => 5], 2, 1500),
            new DenialReport('future_reason', '', 1, 0, [], [], 0, 0),
        ];
        $query = new ViewQuery(decision: 'would_deny', sort: 'blocked', descending: false);
        $model = $this->presenter->denials($query, self::storage(), new ResultPage($rows, 2, 1, 1, false), ['news']);
        self::assertSame(['denials', false], [$model['view'], $model['riskNote']]);
        $table   = self::map($model['table']);
        $columns = self::list($table['columns']);
        self::assertSame(
            ['[column.reason]', '[column.factor]', '[column.total]', '[column.blocked]', '[column.notBlocked]', '[column.addressClasses]', '[column.callers]', '[column.destinations]', '[column.lastSeen]'],
            array_column($columns, 'label'),
        );
        self::assertSame(
            [
                '/denials?period=24h&decision=would_deny&sort=label&direction=asc',
                '/denials?period=24h&decision=would_deny',
                '/denials?period=24h&decision=would_deny&sort=total',
                '/denials?period=24h&decision=would_deny&sort=blocked',
                '/denials?period=24h&decision=would_deny&sort=notBlocked',
                '',
                '',
                '',
                '/denials?period=24h&decision=would_deny&sort=lastSeen',
            ],
            array_column($columns, 'sortUrl'),
        );
        self::assertSame(['ascending', '▲'], [$columns[3]['sorted'], $columns[3]['indicator']]);
        self::assertSame([false, false, true, true, true, false, false, true, false], array_column($columns, 'numeric'));
        $number = static fn (int $value): array => ['type' => 'number', 'text' => '#' . $value, 'numeric' => true];
        $text   = static fn (string $text, string $detail = ''): array => ['type' => 'text', 'text' => $text, 'detail' => $detail, 'code' => false];
        self::assertSame(
            [
                [
                    'cells' => [
                        [
                            'type'      => 'reason',
                            'code'      => 'address_forbidden',
                            'trigger'   => '[reason.address_forbidden.trigger]',
                            'next'      => '[reason.address_forbidden.next]',
                            'manualUrl' => self::MANUAL,
                        ],
                        $text('[factor.internal_target]', '[factor.points|30|55]'),
                        $number(5),
                        $number(3),
                        $number(2),
                        ['type' => 'list', 'items' => ['[list.item|private_ipv4|#4]', '[list.item|loopback|#1]']],
                        ['type' => 'list', 'items' => ['[list.item|news|#5]']],
                        $number(2),
                        $text('@1500'),
                    ],
                ],
                [
                    'cells' => [
                        [
                            'type'      => 'reason',
                            'code'      => 'future_reason',
                            'trigger'   => '[reason.future_reason.trigger]',
                            'next'      => '[reason.future_reason.next]',
                            'manualUrl' => self::MANUAL,
                        ],
                        $text('[factor.none]'),
                        $number(1),
                        $number(1),
                        $number(0),
                        ['type' => 'list', 'items' => []],
                        ['type' => 'list', 'items' => []],
                        $number(0),
                        $text(''),
                    ],
                ],
            ],
            $table['rows'],
        );
        $selects = self::list(self::map($model['filter'])['selects']);
        self::assertSame(['caller', 'decision'], array_column($selects, 'name'));
        // A decision that passed the policy is no denial and cannot be selected here.
        self::assertSame(
            [['', false], ['deny', false], ['would_deny', true], ['unverifiable', false]],
            array_map(static fn (array $option): array => [$option['value'], $option['selected']], self::list($selects[1]['options'])),
        );

        $german = (new Presenter(new KeyLabels('de'), new RouteLinks()))->denials($query, self::storage(), new ResultPage($rows, 2, 1, 1, false), []);
        self::assertSame(
            'https://docs.typo3.org/p/netresearch/nr-http-guard/main/de-de/Operations/Reasons.html#operations-reasons',
            self::list(self::list(self::map($german['table'])['rows'])[0]['cells'])[0]['manualUrl'],
        );
    }

    public function testProfilesShowStatusBadgesOwnerAndScope(): void
    {
        $used = UsageFacts::fromEntries([Entries::entry(['profileId' => 'legacy', 'hits' => 2]), Entries::violation('endpoint_mismatch', true, 'unknown', 3), Entries::violation('grant_invalid', false)]);
        $rows = [
            new ProfileReport('erp', true, 'https://erp.test', 'Team', 'Billing', ['GET', 'POST'], 'same-origin', '2026-01-01', '2027-01-01T00:00:00Z', ['expired', 'review_overdue', 'expires_soon', 'unused'], new UsageFacts()),
            new ProfileReport('legacy', false, '', '', '', [], '', '', '', ['not_configured'], $used),
            new ProfileReport('fine', true, 'https://fine.test', 'Ops', 'Sync', ['GET'], 'none', '', '', ['ok', 'later_status'], new UsageFacts()),
        ];
        $model   = $this->presenter->profiles(new ViewQuery(), self::storage(), new ResultPage($rows, 3, 1, 1, false), ['news']);
        $table   = self::map($model['table']);
        $columns = self::list($table['columns']);
        self::assertSame(
            ['[column.profile]', '[column.status]', '[column.owner]', '[column.scope]', '[column.reviewAfter]', '[column.expiresAt]', '[column.total]', '[column.blocked]', '[column.notBlocked]', '[column.lastSeen]'],
            array_column($columns, 'label'),
        );
        self::assertSame(
            ['/profiles?period=24h&sort=label&direction=asc', '/profiles?period=24h&direction=asc', '', '', '', '', '/profiles?period=24h&sort=total', '/profiles?period=24h&sort=blocked', '/profiles?period=24h&sort=notBlocked', '/profiles?period=24h&sort=lastSeen'],
            array_column($columns, 'sortUrl'),
        );
        self::assertSame(['descending', '▼'], [$columns[1]['sorted'], $columns[1]['indicator']]);
        self::assertSame([false, false, false, false, false, false, true, true, true, false], array_column($columns, 'numeric'));
        $number = static fn (int $value): array => ['type' => 'number', 'text' => '#' . $value, 'numeric' => true];
        $text   = static fn (string $text, string $detail = ''): array => ['type' => 'text', 'text' => $text, 'detail' => $detail, 'code' => false];
        self::assertSame(
            [
                [
                    'cells' => [
                        ['type' => 'text', 'text' => 'erp', 'detail' => 'https://erp.test', 'code' => true],
                        [
                            'type'   => 'badges',
                            'badges' => [
                                ['label' => '[status.expired]', 'class' => 'danger'],
                                ['label' => '[status.review_overdue]', 'class' => 'warning'],
                                ['label' => '[status.expires_soon]', 'class' => 'warning'],
                                ['label' => '[status.unused]', 'class' => 'default'],
                            ],
                        ],
                        $text('Team', 'Billing'),
                        $text('GET, POST', '[profile.redirects|same-origin]'),
                        $text('2026-01-01'),
                        $text('2027-01-01T00:00:00Z'),
                        $number(0),
                        $number(0),
                        $number(0),
                        $text(''),
                    ],
                ],
                [
                    'cells' => [
                        ['type' => 'text', 'text' => 'legacy', 'detail' => '', 'code' => true],
                        ['type' => 'badges', 'badges' => [['label' => '[status.not_configured]', 'class' => 'danger']]],
                        $text(''),
                        $text(''),
                        $text(''),
                        $text(''),
                        $number(6),
                        $number(3),
                        $number(1),
                        $text('@2000'),
                    ],
                ],
                [
                    'cells' => [
                        ['type' => 'text', 'text' => 'fine', 'detail' => 'https://fine.test', 'code' => true],
                        ['type' => 'badges', 'badges' => [['label' => '[status.ok]', 'class' => 'success'], ['label' => '[status.later_status]', 'class' => 'default']]],
                        $text('Ops', 'Sync'),
                        $text('GET', '[profile.redirects|none]'),
                        $text(''),
                        $text(''),
                        $number(0),
                        $number(0),
                        $number(0),
                        $text(''),
                    ],
                ],
            ],
            $table['rows'],
        );
        self::assertSame(['caller'], array_column(self::list(self::map($model['filter'])['selects']), 'name'));
        self::assertFalse($model['riskNote']);
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:string,2:string,3:list<string>,4:list<string>}> */
    public static function healthStates(): iterable
    {
        yield 'diagnostic failed' => [['available' => false, 'mode' => 'enforce', 'protected' => true], 'danger', '[health.unavailable]', [], []];
        yield 'invalid configuration' => [
            ['configurationValid' => false, 'mode' => '', 'policyRevision' => '', 'protected' => false, 'reasonCode' => 'configuration_invalid'],
            'danger',
            '[health.invalid]',
            ['[health.reason]=configuration_invalid=[reason.configuration_invalid.next]'],
            [],
        ];
        yield 'invalid wins over disabled' => [['configurationValid' => false, 'mode' => 'disabled', 'policyRevision' => ''], 'danger', '[health.invalid]', ['[health.mode]=disabled=[mode.disabled]'], []];
        yield 'disabled' => [
            ['mode' => 'disabled', 'protected' => false, 'reasonCode' => 'proxy_unsupported'],
            'warning',
            '[health.disabled]',
            ['[health.mode]=disabled=[mode.disabled]', '[health.revision]=rev-7=[health.revision.detail]', '[health.reason]=proxy_unsupported=[reason.proxy_unsupported.next]'],
            [],
        ];
        yield 'unsupported environment' => [
            ['protected' => false, 'reasonCode' => 'transport_unsupported'],
            'danger',
            '[health.unsupported]',
            ['[health.mode]=enforce=[mode.enforce]', '[health.revision]=rev-7=[health.revision.detail]', '[health.reason]=transport_unsupported=[reason.transport_unsupported.next]'],
            [],
        ];
        yield 'unsupported wins over observe' => [['mode' => 'observe', 'protected' => false, 'reasonCode' => 'proxy_unsupported', 'policyRevision' => ''], 'danger', '[health.unsupported]', ['[health.mode]=observe=[mode.observe]', '[health.reason]=proxy_unsupported=[reason.proxy_unsupported.next]'], []];
        yield 'observe' => [['mode' => 'observe', 'protected' => false], 'warning', '[health.observe]', ['[health.mode]=observe=[mode.observe]', '[health.revision]=rev-7=[health.revision.detail]'], []];
        yield 'observe wins over protected' => [['mode' => 'observe', 'protected' => true, 'policyRevision' => ''], 'warning', '[health.observe]', ['[health.mode]=observe=[mode.observe]'], []];
        yield 'protected' => [[], 'success', '[health.protected]', ['[health.mode]=enforce=[mode.enforce]', '[health.revision]=rev-7=[health.revision.detail]'], []];
        yield 'not protected without reason' => [['protected' => false, 'policyRevision' => ''], 'warning', '[health.unprotected]', ['[health.mode]=enforce=[mode.enforce]'], []];
        yield 'warnings' => [
            ['overdueReviews' => ['erp', 'crm'], 'tlsVerificationNotRequired' => true, 'proxyVariables' => ['HTTPS_PROXY', 'http_proxy']],
            'success',
            '[health.protected]',
            ['[health.mode]=enforce=[mode.enforce]', '[health.revision]=rev-7=[health.revision.detail]'],
            ['[health.overdue|erp, crm]', '[health.tls]', '[health.proxy|HTTPS_PROXY, http_proxy]'],
        ];
        yield 'one warning' => [['tlsVerificationNotRequired' => true, 'policyRevision' => ''], 'success', '[health.protected]', ['[health.mode]=enforce=[mode.enforce]'], ['[health.tls]']];
    }

    /**
     * @param array<string,mixed> $health
     * @param list<string>        $items
     * @param list<string>        $warnings
     */
    #[DataProvider('healthStates')]
    public function testTheOverviewStatesTheHealthOfTheGuard(array $health, string $state, string $headline, array $items, array $warnings): void
    {
        $model  = $this->overview(new ViewQuery(), self::health($health));
        $report = self::map($model['health']);
        self::assertSame(['state', 'stateLabel', 'headline', 'items', 'warnings'], array_keys($report));
        self::assertSame([$state, '[health.state.' . $state . ']', $headline, $warnings], [$report['state'], $report['stateLabel'], $report['headline'], $report['warnings']]);
        self::assertSame(
            $items,
            array_map(static fn (array $item): string => $item['label'] . '=' . $item['value'] . '=' . $item['detail'], self::list($report['items'])),
        );
        foreach (self::list($report['items']) as $item) {
            self::assertSame(['label', 'value', 'detail', 'code'], array_keys($item));
            self::assertTrue($item['code']);
        }
        self::assertSame([], $model['notices'], 'notices come from the store and the period, not from the diagnostic');
    }

    public function testTheOverviewCombinesTilesTotalsTrendShortListsAndTheStore(): void
    {
        $totals = [
            '24h' => ['allowed' => 2, 'blocked' => 1, 'wouldDeny' => 0, 'unverifiable' => 0, 'total' => 3],
            '7d'  => ['allowed' => 20, 'blocked' => 3, 'wouldDeny' => 5, 'unverifiable' => 2, 'total' => 30],
            '30d' => ['allowed' => 200, 'blocked' => 30, 'wouldDeny' => 50, 'unverifiable' => 20, 'total' => 300],
        ];
        $trend      = [new TrendPoint(100, '10:00', 2, 1, 0), new TrendPoint(3700, '11:00', 0, 0, 0)];
        $extensions = new ResultPage([self::subject('news', 'news', SubjectReport::KIND_EXTENSION, 'News', [Entries::entry(['hits' => 5])])], 9, 1, 2, true, 4);
        $hosts      = new ResultPage([self::subject('plain:erp.test', 'erp.test', SubjectReport::KIND_HOST, 'erp.test', [Entries::violation('address_forbidden', false, 'metadata_hard_deny', 2, 'erp.test')], ['erp'])], 1, 1, 1, false);
        $denials    = new ResultPage([new DenialReport('address_forbidden', 'metadata_target', 4, 2, [], [], 1, 900)], 1, 1, 1, false);
        $model      = $this->presenter->overview(new ViewQuery(), self::storage(['oldest' => null, 'newest' => 0, 'guardMode' => 'disabled']), self::health(), $totals, $trend, $extensions, $hosts, $denials);
        self::assertSame(
            ['view', 'ui', 'tabs', 'periods', 'notices', 'timeZone', 'health', 'tiles', 'totals', 'chart', 'trendTable', 'top', 'storage'],
            array_keys($model),
        );
        self::assertSame('overview', $model['view']);
        // The short lists come from the same analysis: when it was cut, the overview says so.
        // It also says that the guard is disabled and how much of the period was only observed.
        self::assertSame(
            ['[notice.guardDisabled.text|]', '[notice.truncated.text|#20000]', '[notice.observeMode.text|#4]'],
            array_column(self::list($model['notices']), 'text'),
        );
        self::assertSame(
            [
                ['label' => '[tile.total]', 'value' => '#3', 'detail' => '[period.24h]', 'series' => ''],
                ['label' => '[tile.allowed]', 'value' => '#2', 'detail' => '[tile.share|#67]', 'series' => 'allowed'],
                ['label' => '[tile.blocked]', 'value' => '#1', 'detail' => '[tile.share|#33]', 'series' => 'blocked'],
                ['label' => '[tile.notBlocked]', 'value' => '#0', 'detail' => '[tile.share|#0]', 'series' => 'not-blocked'],
            ],
            $model['tiles'],
        );
        $week = $this->presenter->overview(new ViewQuery(Period::Week), self::storage(), self::health(), $totals, $trend, $extensions, $hosts, $denials);
        self::assertSame(
            [['#30', '[period.7d]'], ['#20', '[tile.share|#67]'], ['#3', '[tile.share|#10]'], ['#7', '[tile.share|#23]']],
            array_map(static fn (array $tile): array => [$tile['value'], $tile['detail']], self::list($week['tiles'])),
        );
        $none = $this->presenter->overview(new ViewQuery(Period::Month), self::storage(), self::health(), [], [], $hosts, $hosts, $denials);
        self::assertSame(
            [['#0', '[period.30d]'], ['#0', ''], ['#0', ''], ['#0', '']],
            array_map(static fn (array $tile): array => [$tile['value'], $tile['detail']], self::list($none['tiles'])),
        );
        self::assertSame([], $none['notices']);

        $plain  = static fn (string $label, bool $numeric): array => ['label' => $label, 'numeric' => $numeric, 'sortUrl' => '', 'sorted' => 'none', 'indicator' => ''];
        $number = static fn (int $value): array => ['type' => 'number', 'text' => '#' . $value, 'numeric' => true];
        $text   = static fn (string $text): array => ['type' => 'text', 'text' => $text, 'detail' => '', 'code' => false];
        self::assertSame(
            [
                'caption' => '[totals.title]',
                'columns' => [
                    $plain('[column.period]', false),
                    $plain('[column.allowed]', true),
                    $plain('[column.blocked]', true),
                    $plain('[column.wouldDeny]', true),
                    $plain('[column.unverifiable]', true),
                    $plain('[column.total]', true),
                ],
                'columnCount' => 6,
                'rows'        => [
                    ['cells' => [$text('[period.24h]'), $number(2), $number(1), $number(0), $number(0), $number(3)]],
                    ['cells' => [$text('[period.7d]'), $number(20), $number(3), $number(5), $number(2), $number(30)]],
                    ['cells' => [$text('[period.30d]'), $number(200), $number(30), $number(50), $number(20), $number(300)]],
                ],
                'empty' => '[empty.period]',
            ],
            $model['totals'],
        );
        self::assertSame(
            [[$text('[period.24h]'), $number(0), $number(0), $number(0), $number(0), $number(0)]],
            array_column(array_slice(self::list(self::map($none['totals'])['rows']), 0, 1), 'cells'),
        );
        self::assertSame(
            [
                'caption' => '[trend.table]',
                'columns' => [
                    $plain('[column.hour]', false),
                    $plain('[column.allowed]', true),
                    $plain('[column.blocked]', true),
                    $plain('[column.notBlocked]', true),
                    $plain('[column.total]', true),
                ],
                'columnCount' => 5,
                'rows'        => [
                    ['cells' => [$text('@100'), $number(2), $number(1), $number(0), $number(3)]],
                    ['cells' => [$text('@3700'), $number(0), $number(0), $number(0), $number(0)]],
                ],
                'empty' => '[empty.period]',
            ],
            $model['trendTable'],
        );
        self::assertSame('[column.day]', self::list(self::map($week['trendTable'])['columns'])[0]['label']);
        self::assertSame('[column.day]', self::list(self::map($none['trendTable'])['columns'])[0]['label']);

        $chart = self::map($model['chart']);
        self::assertSame(
            ['width', 'height', 'left', 'right', 'top', 'baseline', 'labelY', 'tickX', 'slot', 'plotHeight', 'ticks', 'bars', 'legend', 'empty', 'emptyText', 'description'],
            array_keys($chart),
        );
        self::assertSame(
            [96, 150, 48, 96, 8, 128, 143, 42, 24, 120, false, '[empty.period]', '[trend.description|[period.24h]|[trend.hour]]'],
            [$chart['width'], $chart['height'], $chart['left'], $chart['right'], $chart['top'], $chart['baseline'], $chart['labelY'], $chart['tickX'], $chart['slot'], $chart['plotHeight'], $chart['empty'], $chart['emptyText'], $chart['description']],
        );
        self::assertSame(
            [
                ['value' => 0, 'y' => 128, 'label' => '#0', 'labelY' => 132],
                ['value' => 2, 'y' => 68, 'label' => '#2', 'labelY' => 72],
                ['value' => 4, 'y' => 8, 'label' => '#4', 'labelY' => 12],
            ],
            $chart['ticks'],
        );
        self::assertSame(
            [
                ['series' => 'allowed', 'label' => '[tile.allowed]'],
                ['series' => 'blocked', 'label' => '[tile.blocked]'],
                ['series' => 'not-blocked', 'label' => '[tile.notBlocked]'],
            ],
            $chart['legend'],
        );
        $bars = self::list($chart['bars']);
        self::assertSame(['[trend.tooltip|10:00|#3|#2|#1|#0]', '[trend.tooltip|11:00|#0|#0|#0|#0]'], array_column($bars, 'tooltip'));
        self::assertSame([48, 52, 60, '10:00', true, 100, 3, 2, 1, 0], array_slice(array_values($bars[0]), 0, 10));
        self::assertSame(['allowed', 'blocked'], array_column(self::list($bars[0]['segments']), 'series'));
        self::assertSame('[trend.description|[period.7d]|[trend.day]]', self::map($week['chart'])['description']);
        self::assertSame([true, '[trend.description|[period.30d]|[trend.day]]', []], [self::map($none['chart'])['empty'], self::map($none['chart'])['description'], self::map($none['chart'])['bars']]);
        // One decision is enough for a chart.
        $one = $this->presenter->overview(new ViewQuery(), self::storage(), self::health(), [], [new TrendPoint(1, 'a', 0, 0, 1)], $hosts, $hosts, $denials);
        self::assertFalse(self::map($one['chart'])['empty']);

        $top = self::list($model['top']);
        self::assertSame(
            [['[top.extensions]', '/extensions?period=24h'], ['[top.destinations]', '/destinations?period=24h'], ['[top.denials]', '/denials?period=24h']],
            array_map(static fn (array $list): array => [$list['title'], $list['url']], $top),
        );
        self::assertSame(['/extensions?period=7d', '/destinations?period=7d', '/denials?period=7d'], array_column(self::list($week['top']), 'url'));
        $compact = [$plain('[column.risk]', false), $plain('[column.total]', true), $plain('[column.blocked]', true), $plain('[column.notBlocked]', true)];
        self::assertSame(
            [
                'caption'     => '[top.extensions]',
                'columns'     => [$plain('[column.extension]', false), ...$compact],
                'columnCount' => 5,
                'rows'        => [
                    [
                        'cells' => [
                            ['type' => 'subject', 'label' => 'news', 'code' => true, 'badge' => '[kind.extension]', 'badgeClass' => 'default', 'detail' => 'News', 'links' => []],
                            [
                                'type'  => 'risk',
                                'level' => 'low',
                                'label' => '[level.low]',
                                'score' => '[risk.score|10]',
                                'bars'  => [
                                    ['x' => 0, 'y' => 12, 'height' => 4, 'on' => true],
                                    ['x' => 6, 'y' => 8, 'height' => 8, 'on' => false],
                                    ['x' => 12, 'y' => 4, 'height' => 12, 'on' => false],
                                    ['x' => 18, 'y' => 0, 'height' => 16, 'on' => false],
                                ],
                            ],
                            $number(5),
                            $number(0),
                            $number(0),
                        ],
                    ],
                ],
                'empty' => '[empty.period]',
            ],
            $top[0]['table'],
        );
        $destination = self::map($top[1]['table']);
        self::assertSame(['[top.destinations]', [$plain('[column.destination]', false), ...$compact]], [$destination['caption'], $destination['columns']]);
        $cells = self::list(self::list($destination['rows'])[0]['cells']);
        self::assertSame(
            ['type' => 'subject', 'label' => 'erp.test', 'code' => true, 'badge' => '[kind.plain]', 'badgeClass' => 'default', 'detail' => '[destination.profiles|erp]', 'links' => []],
            $cells[0],
        );
        // A metadata address that was not blocked: the highest level, all four bars.
        self::assertSame(['critical', '[level.critical]', '[risk.score|90]', [true, true, true, true]], [$cells[1]['level'], $cells[1]['label'], $cells[1]['score'], array_column(self::list($cells[1]['bars']), 'on')]);
        self::assertSame([$number(2), $number(0), $number(2)], array_slice($cells, 2));
        self::assertSame(
            [
                'caption'     => '[top.denials]',
                'columns'     => [$plain('[column.reason]', false), $plain('[column.total]', true), $plain('[column.blocked]', true), $plain('[column.notBlocked]', true)],
                'columnCount' => 4,
                'rows'        => [
                    [
                        'cells' => [
                            ['type' => 'text', 'text' => 'address_forbidden', 'detail' => '[reason.address_forbidden.trigger]', 'code' => true],
                            $number(6),
                            $number(4),
                            $number(2),
                        ],
                    ],
                ],
                'empty' => '[empty.period]',
            ],
            $top[2]['table'],
        );
        self::assertSame(
            [
                ['label' => '[storage.recording]', 'value' => '[storage.on]'],
                ['label' => '[storage.rows]', 'value' => '#12'],
                ['label' => '[storage.oldest]', 'value' => '[storage.never]'],
                ['label' => '[storage.newest]', 'value' => '[storage.never]'],
                ['label' => '[storage.retention]', 'value' => '#90'],
                ['label' => '[storage.limit]', 'value' => '#1000'],
                ['label' => '[storage.destinations]', 'value' => '[storage.source.plain]'],
            ],
            $model['storage'],
        );
        $other = $this->presenter->overview(new ViewQuery(), self::storage(['enabled' => false, 'oldest' => 1, 'newest' => 2000, 'retentionDays' => 7, 'maxRowsPerHour' => 50, 'destinationSource' => 'derived', 'rows' => 0]), self::health(), [], [], $hosts, $hosts, $denials);
        self::assertSame(
            ['[storage.off]', '#0', '@1', '@2000', '#7', '#50', '[storage.source.derived]'],
            array_column(self::list($other['storage']), 'value'),
        );
    }

    public function testHighRiskFillsThreeBarsAndAnUnknownLevelIsShownAsLow(): void
    {
        $high = self::subject('shop', 'shop', SubjectReport::KIND_EXTENSION, '', [Entries::violation('address_forbidden', false, 'loopback', 1, 'localhost')]);
        self::assertSame('high', $high->assessment->level);
        $model = $this->presenter->extensions(new ViewQuery(), self::storage(), new ResultPage([$high], 1, 1, 1, false));
        $risk  = self::list(self::list(self::map($model['table'])['rows'])[0]['cells'])[1];
        self::assertSame(['high', [true, true, true, false]], [$risk['level'], array_column(self::list($risk['bars']), 'on')]);

        $odd   = new SubjectReport('x', 'x', SubjectReport::KIND_LIBRARY, '', new UsageFacts(), new \Netresearch\NrHttpGuard\Analysis\RiskAssessment(7, 'weird" class', []));
        $model = $this->presenter->extensions(new ViewQuery(), self::storage(), new ResultPage([$odd], 1, 1, 1, false));
        $cells = self::list(self::list(self::map($model['table'])['rows'])[0]['cells']);
        // Only a known level becomes part of a class name.
        self::assertSame(['low', '[level.weird" class]', [true, false, false, false]], [$cells[1]['level'], $cells[1]['label'], array_column(self::list($cells[1]['bars']), 'on')]);
        self::assertSame(['type' => 'factors', 'factors' => [], 'none' => '[factor.none]'], $cells[2]);
        self::assertSame(['[kind.library]', 'default', 'x', true], [$cells[0]['badge'], $cells[0]['badgeClass'], $cells[0]['label'], $cells[0]['code']]);

        $project = new SubjectReport('.project', '.project', SubjectReport::KIND_PROJECT, '', new UsageFacts(), (new RiskAssessor())->assess(new UsageFacts()));
        $core    = new SubjectReport('core', 'core', SubjectReport::KIND_CORE, 'TYPO3 Core', new UsageFacts(), (new RiskAssessor())->assess(new UsageFacts()));
        $later   = new SubjectReport('later', 'later', 'later_kind', 'Later', new UsageFacts(), (new RiskAssessor())->assess(new UsageFacts()));
        $model   = $this->presenter->extensions(new ViewQuery(), self::storage(), new ResultPage([$project, $core, $later], 3, 1, 1, false));
        $rows    = self::list(self::map($model['table'])['rows']);
        self::assertSame(
            [
                ['[caller.project]', false, '[kind.project]', 'default', '[caller.project.detail]'],
                ['core', true, '[kind.core]', 'info', 'TYPO3 Core'],
                ['later', true, '[kind.later_kind]', 'default', 'Later'],
            ],
            array_map(
                static function (array $row): array {
                    $cell = self::list($row['cells'])[0];

                    return [$cell['label'], $cell['code'], $cell['badge'], $cell['badgeClass'], $cell['detail']];
                },
                $rows,
            ),
        );
    }

    public function testExportRowsHaveFixedColumnNamesAndUnformattedValues(): void
    {
        $subjects = new ResultPage(
            [
                self::subject('news', 'news', SubjectReport::KIND_EXTENSION, 'News', [Entries::entry(['hits' => 5]), Entries::violation('address_forbidden', true, 'private_ipv4', 3, 'intranet.test')]),
                self::subject('plain:erp.test', 'erp.test', SubjectReport::KIND_HOST, 'erp.test', [Entries::entry(['scheme' => 'http', 'port' => 8080, 'guardMode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'endpoint_mismatch', 'hits' => 2, 'firstSeen' => 0, 'lastSeen' => 86400]), Entries::entry(['guardMode' => 'observe', 'decision' => 'unverifiable', 'reasonCode' => 'option_forbidden', 'caller' => 'shop'])], ['erp', 'erp-write']),
                self::subject('hmac:' . str_repeat('c', 64), 'cccccccccccc', SubjectReport::KIND_HMAC, str_repeat('c', 64), []),
            ],
            3,
            1,
            1,
            false,
        );
        $header = ['caller', 'kind', 'title', 'endpoint_profiles', 'risk_level', 'risk_score', 'risk_factors', 'decisions', 'allowed', 'blocked', 'would_deny', 'unverifiable', 'sent_without_tls', 'sent_without_profile', 'sent_to_unusual_port', 'callers', 'destinations', 'first_seen_utc', 'last_seen_utc', 'analysis_complete'];
        self::assertSame(
            [
                'header' => $header,
                'rows'   => [
                    ['news', 'extension', 'News', '', 'medium', 40, 'internal_target:30 unreviewed_destination:10', 8, 5, 3, 0, 0, 0, 5, 0, 1, 2, '1970-01-01T00:16:40Z', '1970-01-01T00:33:20Z', 'yes'],
                    ['plain:erp.test', 'plain', '', 'erp erp-write', 'critical', 85, 'policy_violation:30 cleartext:20 unsafe_options:20 unreviewed_destination:10 unusual_port:5', 3, 0, 0, 2, 1, 2, 3, 2, 2, 1, '1970-01-01T00:16:40Z', '1970-01-02T00:00:00Z', 'yes'],
                    ['hmac:' . str_repeat('c', 64), 'hmac', '', '', 'low', 0, '', 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, '', '', 'yes'],
                ],
            ],
            $this->presenter->export('extensions', $subjects),
        );
        self::assertSame(['destination', ...array_slice($header, 1)], $this->presenter->export('destinations', $subjects)['header']);
        self::assertSame(
            [
                'header' => ['reason_code', 'risk_factor', 'decisions', 'blocked', 'not_blocked', 'address_classes', 'callers', 'destinations', 'last_seen_utc', 'analysis_complete'],
                'rows'   => [
                    ['address_forbidden', 'internal_target', 5, 3, 2, 'private_ipv4:4 loopback:1', 'news:5 vendor/package:1', 2, '1970-01-01T00:25:00Z', 'no'],
                    ['future_reason', '', 1, 0, 1, '', '', 0, '', 'no'],
                ],
            ],
            $this->presenter->export(
                'denials',
                new ResultPage(
                    [
                        new DenialReport('address_forbidden', 'internal_target', 3, 2, ['private_ipv4' => 4, 'loopback' => 1], ['news' => 5, 'vendor/package' => 1], 2, 1500),
                        new DenialReport('future_reason', '', 0, 1, [], [], 0, 0),
                    ],
                    2,
                    1,
                    1,
                    true,
                ),
            ),
            'a shortened analysis is marked on every row',
        );
        $used = UsageFacts::fromEntries([Entries::entry(['hits' => 2]), Entries::violation('endpoint_mismatch', true, 'unknown', 3), Entries::violation('grant_invalid', false), Entries::entry(['guardMode' => 'observe', 'decision' => 'unverifiable', 'reasonCode' => 'option_forbidden', 'hits' => 4, 'lastSeen' => 3600])]);
        self::assertSame(
            [
                'header' => ['profile', 'configured', 'origin', 'owner', 'purpose', 'methods', 'redirects', 'review_after', 'expires_at', 'status', 'decisions', 'allowed', 'blocked', 'would_deny', 'unverifiable', 'last_seen_utc', 'analysis_complete'],
                'rows'   => [
                    ['erp', 'yes', 'https://erp.test', 'Team', 'Billing', 'GET POST', 'same-origin', '2026-01-01', '2027-01-01T00:00:00Z', 'review_overdue unused', 0, 0, 0, 0, 0, '', 'yes'],
                    ['legacy', 'no', '', '', '', '', '', '', '', 'not_configured', 10, 2, 3, 1, 4, '1970-01-01T01:00:00Z', 'yes'],
                ],
            ],
            $this->presenter->export(
                'profiles',
                new ResultPage(
                    [
                        new ProfileReport('erp', true, 'https://erp.test', 'Team', 'Billing', ['GET', 'POST'], 'same-origin', '2026-01-01', '2027-01-01T00:00:00Z', ['review_overdue', 'unused'], new UsageFacts()),
                        new ProfileReport('legacy', false, '', '', '', [], '', '', '', ['not_configured'], $used),
                    ],
                    2,
                    1,
                    1,
                    false,
                ),
            ),
        );
        self::assertSame([], $this->presenter->export('profiles', new ResultPage([], 0, 1, 1, false))['rows']);
    }

    public function testEveryRequestedLabelExistsInBothLanguageFiles(): void
    {
        $empty = new ResultPage([], 0, 1, 1, true);
        $query = new ViewQuery(caller: '.unknown', decision: 'deny');
        $all   = self::storage(['available' => false, 'enabled' => false, 'destinationSource' => 'none']);
        $this->presenter->extensions($query, $all, $empty);
        $this->presenter->extensions(new ViewQuery(), $all, $empty);
        $this->presenter->destinations($query, self::storage(['destinationSource' => 'env']), $empty, ['.project']);
        $this->presenter->destinations(new ViewQuery(), $all, $empty, []);
        $this->presenter->denials(new ViewQuery(), $all, $empty, []);
        $this->presenter->profiles(new ViewQuery(), $all, $empty, []);
        $this->overview(new ViewQuery(), self::health(['mode' => 'disabled', 'overdueReviews' => ['a'], 'tlsVerificationNotRequired' => true, 'proxyVariables' => ['b']]));
        $requested = array_keys($this->labels->requested);
        self::assertGreaterThan(100, count($requested));
        foreach (['en', 'de'] as $language) {
            $file = new FileLabels($language);
            self::assertSame([], array_values(array_diff($requested, array_keys($file->labels))), $language);
            // The same views with the real texts: every placeholder can be filled.
            $presenter = new Presenter($file, new RouteLinks());
            $presenter->extensions($query, $all, $empty);
            $presenter->destinations($query, self::storage(['destinationSource' => 'env']), $empty, ['.project']);
            $presenter->denials(new ViewQuery(), $all, $empty, []);
            $presenter->profiles(new ViewQuery(), $all, $empty, []);
            $model = $this->overview(new ViewQuery(), self::health(['mode' => 'disabled', 'overdueReviews' => ['a'], 'tlsVerificationNotRequired' => true, 'proxyVariables' => ['b']]), $presenter);
            self::assertSame([], $file->missing, $language);
            self::assertStringNotContainsString('%', implode(' ', array_column(self::list($model['notices']), 'text')));
        }
    }

    /**
     * @param array<string,mixed> $health
     *
     * @return array<string,mixed>
     */
    private function overview(ViewQuery $query, array $health, ?Presenter $presenter = null): array
    {
        $subjects = new ResultPage(
            [self::subject('.unknown', '.unknown', SubjectReport::KIND_UNKNOWN, '', [Entries::violation('address_forbidden', false, 'metadata_hard_deny', 2)])],
            1,
            1,
            1,
            false,
        );
        $hosts = new ResultPage(
            [
                self::subject('none:', '', SubjectReport::KIND_NONE, '', [Entries::entry(['scheme' => 'http', 'port' => 8080])]),
                self::subject('folded:', '', SubjectReport::KIND_FOLDED, '', [Entries::entry()]),
            ],
            2,
            1,
            1,
            false,
        );

        return ($presenter ?? $this->presenter)->overview(
            $query,
            self::storage(),
            $health,
            ['24h' => ['allowed' => 1, 'blocked' => 1, 'wouldDeny' => 1, 'unverifiable' => 1, 'total' => 4]],
            [new TrendPoint(100, '10:00', 1, 1, 2)],
            $subjects,
            $hosts,
            new ResultPage([new DenialReport('address_forbidden', 'metadata_target', 1, 2, [], [], 1, 5)], 1, 1, 1, false),
        );
    }

    /**
     * @param array<string,mixed> $overrides
     *
     * @return array<string,mixed>
     */
    private static function health(array $overrides = []): array
    {
        return $overrides + [
            'available'                  => true,
            'configurationValid'         => true,
            'mode'                       => 'enforce',
            'policyRevision'             => 'rev-7',
            'protected'                  => true,
            'reasonCode'                 => '',
            'overdueReviews'             => [],
            'tlsVerificationNotRequired' => false,
            'proxyVariables'             => [],
        ];
    }

    /**
     * @param array<string,mixed> $overrides
     *
     * @return array<string,mixed>
     */
    private static function storage(array $overrides = []): array
    {
        return $overrides + [
            'enabled'            => true,
            'available'          => true,
            'rows'               => 12,
            'oldest'             => 1000,
            'newest'             => 2000,
            'retentionDays'      => 90,
            'maxRowsPerHour'     => 1000,
            'recordDestinations' => true,
            'destinationSource'  => 'plain',
            'guardMode'          => 'enforce',
        ];
    }

    /**
     * @param list<StatisticsEntry> $entries
     * @param list<string>          $aliases
     */
    private static function subject(string $key, string $label, string $kind, string $title, array $entries, array $aliases = []): SubjectReport
    {
        $facts = UsageFacts::fromEntries($entries);

        return new SubjectReport($key, $label, $kind, $title, $facts, (new RiskAssessor())->assess($facts), $aliases);
    }

    /** @return list<array<string,mixed>> */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);
        $rows = [];
        foreach ($value as $row) {
            $rows[] = self::map($row);
        }

        return $rows;
    }

    /** @return array<string,mixed> */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);
        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
