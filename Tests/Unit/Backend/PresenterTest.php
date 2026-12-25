<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Analysis\CounterReader;
use Netresearch\NrHttpGuard\Analysis\Destination;
use Netresearch\NrHttpGuard\Analysis\HealthInterface;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\PeriodFacts;
use Netresearch\NrHttpGuard\Analysis\Profile;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\Reason;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Analysis\TrendPoint;
use Netresearch\NrHttpGuard\Analysis\UsageFacts;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Analysis\ViolationReport;
use Netresearch\NrHttpGuard\Backend\View\LinksInterface;
use Netresearch\NrHttpGuard\Backend\View\Manual;
use Netresearch\NrHttpGuard\Backend\View\Presenter;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use Netresearch\NrHttpGuard\Tests\Fixtures\FileLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\ModuleData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type Health from HealthInterface
 * @phpstan-import-type Storage from CounterReader
 */
final class PresenterTest extends TestCase
{
    public function testTheHeaderOffersTheExportOfWhatIsShown(): void
    {
        $query  = new ViewQuery(Period::Week, caller: 'news', page: 3);
        $header = self::presenter()->header(LinksInterface::VIEW_EXTENSIONS, $query);
        self::assertSame(
            ['[title]', '[tab.extensions]', '/extensions?period=7d&caller=news&page=3', 'route.extensions', ['period' => '7d', 'caller' => 'news', 'page' => '3'], '[export.help.list]'],
            [$header->title, $header->view, $header->url, $header->route, $header->arguments, $header->exportHelp],
        );
        // The file holds every row that the filters select, not the page on the screen.
        self::assertSame(
            ['[export.csv]' => '/export?view=extensions&period=7d&caller=news', '[export.excel]' => '/export?view=extensions&period=7d&caller=news&format=excel'],
            $header->exports,
        );
        // The overview has no rows of its own: its file holds the violations.
        $overview = self::presenter()->header(LinksInterface::VIEW_OVERVIEW, new ViewQuery());
        self::assertSame(['[tab.overview]', '/overview?period=24h', '[export.help.overview]'], [$overview->view, $overview->url, $overview->exportHelp]);
        self::assertSame('/export?view=violations&period=24h', $overview->exports['[export.csv]']);
    }

    public function testEveryViewHasTabsPeriodsAndNotes(): void
    {
        $query = new ViewQuery(Period::Week, caller: 'news', search: 'erp', sort: 'total', page: 2);
        $view  = self::presenter()->extensions($query, ModuleData::storage(), self::page([], 2));
        self::assertSame('[tab.extensions]', $view['heading']);
        // The filters that a view has as well go with the reader, search, sorting and page do not.
        self::assertSame(
            [
                ['label' => '[tab.overview]', 'url' => '/overview?period=7d', 'active' => false],
                ['label' => '[tab.violations]', 'url' => '/violations?period=7d&caller=news', 'active' => false],
                ['label' => '[tab.extensions]', 'url' => '/extensions?period=7d&caller=news&search=erp&sort=total&page=2', 'active' => true],
                ['label' => '[tab.destinations]', 'url' => '/destinations?period=7d&caller=news', 'active' => false],
                ['label' => '[tab.profiles]', 'url' => '/profiles?period=7d&caller=news', 'active' => false],
            ],
            $view['tabs'],
        );
        // Another period keeps filters and sorting, but not the page.
        self::assertSame(
            [
                ['label' => '[period.24h]', 'url' => '/extensions?period=24h&caller=news&search=erp&sort=total', 'active' => false],
                ['label' => '[period.7d]', 'url' => '/extensions?period=7d&caller=news&search=erp&sort=total', 'active' => true],
                ['label' => '[period.30d]', 'url' => '/extensions?period=30d&caller=news&search=erp&sort=total', 'active' => false],
            ],
            $view['periods'],
        );
        self::assertSame('[note.timeZone|' . date_default_timezone_get() . ']', $view['timeZone']);
        self::assertSame(['url' => Manual::Scope->url('en'), 'label' => '[note.scope]', 'external' => true], $view['scope']);
        $ui = $view['ui'];
        self::assertIsArray($ui);
        self::assertSame('[filter.search]', $ui['filter_search']);
    }

    public function testTheOverviewStartsWithTheStateAndTheViolationsToCheckFirst(): void
    {
        $totals = ModuleData::totals(['24h' => ['allowed' => 3, 'total' => 3], '7d' => ['allowed' => 90, 'blocked' => 10, 'total' => 100]]);
        $trend  = [new TrendPoint(0, 86400, 90, 10, 0)];
        $view   = self::presenter()->overview(new ViewQuery(Period::Week), ModuleData::storage(['retentionDays' => 14, 'oldest' => 300]), ModuleData::health(), $totals, $trend, self::page([self::violation()]), self::page([self::profile([ProfileReport::STATUS_EXPIRED])]));
        self::assertSame(0, self::at($view, 'state', 'state'));
        self::assertSame(['hg-violation', '', '/violations?period=7d'], [self::at($view, 'first', 'table', 'id'), self::at($view, 'first', 'empty'), self::at($view, 'first', 'url')]);
        self::assertCount(7, (array) self::at($view, 'first', 'table', 'columns'));
        self::assertSame('[open.expired|[open.item|erp|@100]]', self::at($view, 'points', 0, 'text'));
        // Tiles and charts belong to the selected period, the table below to all of them.
        self::assertTrue($view['figures']);
        self::assertSame(['#100', '#90', '#10', '#0'], array_column((array) $view['tiles'], 'value'));
        self::assertSame(['[chart.violations.day]', '[chart.allowed.day]'], array_column((array) $view['charts'], 'title'));
        self::assertSame(['hg-trend', '[column.day]'], [self::at($view, 'trendTable', 'id'), self::at($view, 'trendTable', 'columns', 0, 'label')]);
        self::assertSame(['[period.24h]', '[period.7d]', '[totals.retained|[period.30d]|#14]'], array_map(static fn (mixed $row): mixed => self::at((array) $row, 'cells', 0, 'text'), (array) self::at($view, 'totals', 'rows')));
        self::assertSame('[status.mode]', self::at($view, 'status', 0, 'label'));
        self::assertSame(Manual::Levels->url('en'), self::at($view, 'levels', 'url'));
        self::assertTrue(self::at($view, 'tabs', 0, 'active'));
    }

    public function testAnOverviewWithoutViolationsAndDecisionsSaysSo(): void
    {
        $view = self::presenter()->overview(new ViewQuery(), ModuleData::storage(['oldest' => 400, 'newest' => 500]), ModuleData::health(), [], [new TrendPoint(0, 3600, 0, 0, 0)], self::page([]), self::page([]));
        self::assertSame('[empty.violations]', self::at($view, 'first', 'empty'));
        self::assertSame(['[chart.nothing]', '[chart.nothing]'], array_column((array) $view['charts'], 'empty'));
        self::assertSame(['#0', '#0', '#0', '#0'], array_column((array) $view['tiles'], 'value'));
        self::assertSame([], $view['points']);
        self::assertSame('[empty.unknown]', self::at(self::presenter()->overview(new ViewQuery(), ModuleData::storage(['oldest' => 400]), ModuleData::health(), [], [], self::page([], 1, new PeriodFacts()), self::page([])), 'first', 'empty'));
    }

    /**
     * A figure of zero says that nothing happened. The overview shows none when it cannot know that.
     *
     * @param array<string,mixed> $storage
     */
    #[DataProvider('overviewsWithoutFigures')]
    public function testTheOverviewShowsNoFiguresThatItDoesNotHave(array $storage, ?string $first): void
    {
        $view = self::presenter()->overview(new ViewQuery(), ModuleData::storage($storage), ModuleData::health(), [], [], self::page([], 1, new PeriodFacts()), self::page([]));
        self::assertFalse($view['figures']);
        self::assertSame($first, $view['first'] === null ? null : self::at($view, 'first', 'empty'));
        self::assertNotSame([], $view['status']);
    }

    /** @return iterable<string,array{array<string,mixed>,?string}> */
    public static function overviewsWithoutFigures(): iterable
    {
        yield 'recording is on, no decision yet' => [[], '[empty.never]'];

        yield 'recording is off and was never on' => [['enabled' => false], null];

        yield 'the table is missing' => [['available' => false, 'table' => false], null];

        yield 'a query failed' => [['available' => false, 'oldest' => 400], null];
    }

    public function testFiguresFromBeforeRecordingWasSwitchedOffStayVisible(): void
    {
        $view = self::presenter()->overview(new ViewQuery(), ModuleData::storage(['enabled' => false, 'oldest' => 400]), ModuleData::health(), [], [], self::page([]), self::page([]));
        self::assertSame([true, '[empty.violations]'], [$view['figures'], self::at($view, 'first', 'empty')]);
    }

    public function testTheFilterKeepsWhatWasSelected(): void
    {
        $query  = new ViewQuery(Period::Week, caller: 'removed_extension', decision: 'deny', level: 'high', binding: 'without', search: 'erp', sort: 'total', descending: false);
        $view   = self::presenter()->destinations($query, ModuleData::storage(), self::page([]), ['.project', '.unknown', 'news']);
        $filter = $view['filter'];
        self::assertIsArray($filter);
        self::assertSame(
            // Applying a filter keeps period and sorting; removing the filters keeps the period.
            ['/destinations?period=7d&sort=total&direction=asc', '/destinations?period=7d', 'erp', '[filter.search.destinations]', '[filter.decision.rows]'],
            [$filter['url'], $filter['resetUrl'], $filter['search'], $filter['searchHelp'], $filter['note']],
        );
        $selects = $filter['selects'];
        self::assertIsArray($selects);
        self::assertSame(['caller', 'decision', 'level', 'binding'], array_column($selects, 'name'));
        self::assertSame(['[filter.caller]', '[filter.decision]', '[filter.level]', '[filter.binding]'], array_column($selects, 'label'));
        self::assertSame(
            [
                ['value' => '', 'label' => '[filter.any]', 'selected' => false],
                ['value' => '.project', 'label' => '[caller.project]', 'selected' => false],
                ['value' => '.unknown', 'label' => '[caller.unknown]', 'selected' => false],
                ['value' => 'news', 'label' => 'news', 'selected' => false],
                // A bookmark can name an extension that sent nothing in this period.
                ['value' => 'removed_extension', 'label' => 'removed_extension', 'selected' => true],
            ],
            self::at($selects, 0, 'options'),
        );
        self::assertSame(['', 'allow', 'deny', 'sent_anyway', 'would_deny', 'unverifiable'], array_column((array) self::at($selects, 1, 'options'), 'value'));
        self::assertSame(['', 'low', 'medium', 'high', 'critical'], array_column((array) self::at($selects, 2, 'options'), 'value'));
        self::assertSame(['', 'with', 'without'], array_column((array) self::at($selects, 3, 'options'), 'value'));
        foreach (['deny', 'high', 'without'] as $index => $selected) {
            self::assertSame([$selected], array_column(array_filter((array) self::at($selects, $index + 1, 'options'), static fn (mixed $option): bool => self::at((array) $option, 'selected') === true), 'value'));
        }
        // Without a filter there is nothing to remove, and "any" is selected.
        $plain = self::presenter()->destinations(new ViewQuery(), ModuleData::storage(), self::page([]), ['news']);
        self::assertSame(['', true], [self::at($plain, 'filter', 'resetUrl'), self::at($plain, 'filter', 'selects', 0, 'options', 0, 'selected')]);
        // An extension key made of digits stays a text and can be selected.
        $digits = self::presenter()->destinations(new ViewQuery(caller: '123'), ModuleData::storage(), self::page([]), ['123', 'news']);
        self::assertSame(['value' => '123', 'label' => '123', 'selected' => true], self::at($digits, 'filter', 'selects', 0, 'options', 1));
    }

    /**
     * Links select one profile or one destination. The form shows such a filter only while it is
     * set: it can be removed there, but no list offers it.
     */
    public function testAFilterThatALinkHasSetCanBeRemovedInTheForm(): void
    {
        $pseudonym = 'https://' . str_repeat('0a', 32) . ':8443';
        $selects   = static fn (array $view): array => (array) self::at($view, 'filter', 'selects');
        $select    = static fn (string $name, string $value, string $label): array => [
            'name'    => $name,
            'label'   => '[filter.' . $name . ']',
            'options' => [['value' => '', 'label' => '[filter.any]', 'selected' => false], ['value' => $value, 'label' => $label, 'selected' => true]],
        ];
        $violations = $selects(self::presenter()->violations(new ViewQuery(profile: 'erp', destination: $pseudonym), ModuleData::storage(), self::page([]), []));
        self::assertSame(['profile', 'destination', 'caller', 'decision', 'level', 'binding'], array_column($violations, 'name'));
        self::assertSame($select('profile', 'erp', 'erp'), $violations[0]);
        self::assertSame($select('destination', $pseudonym, 'https://0a0a0a0a0a0a:8443'), $violations[1]);
        $profiles = self::presenter()->profiles(new ViewQuery(Period::Week, profile: '2026'), ModuleData::storage(), self::page([]), []);
        self::assertSame(['profile', 'caller'], array_column($selects($profiles), 'name'));
        self::assertSame($select('profile', '2026', '2026'), $selects($profiles)[0]);
        self::assertSame('/profiles?period=7d', self::at($profiles, 'filter', 'resetUrl'));
        self::assertSame([false, '[empty.filtered]'], [$profiles['steps'], $profiles['empty']]);
    }

    public function testTheSearchHelpExplainsPseudonyms(): void
    {
        $help = static fn (string $source): mixed => self::at(self::presenter()->destinations(new ViewQuery(), ModuleData::storage(['destinationSource' => $source]), self::page([]), []), 'filter', 'searchHelp');
        self::assertSame('[filter.search.destinations]', $help(DestinationIdentifier::SOURCE_PLAIN));
        self::assertSame('[filter.search.pseudonyms]', $help(DestinationIdentifier::SOURCE_ENV));
        self::assertSame('[filter.search.pseudonyms]', $help(DestinationIdentifier::SOURCE_DERIVED));
        self::assertSame('[filter.search.extensions]', self::at(self::presenter()->extensions(new ViewQuery(), ModuleData::storage(['destinationSource' => DestinationIdentifier::SOURCE_ENV]), self::page([])), 'filter', 'searchHelp'));
    }

    public function testEveryListOffersTheFiltersThatApplyToIt(): void
    {
        $presenter = self::presenter();
        $names     = static fn (array $view): array => array_column((array) self::at($view, 'filter', 'selects'), 'name');
        self::assertSame(['decision', 'level', 'binding'], $names($presenter->extensions(new ViewQuery(), ModuleData::storage(), self::page([]))));
        self::assertSame(['caller', 'decision', 'level', 'binding'], $names($presenter->violations(new ViewQuery(), ModuleData::storage(), self::page([]), [])));
        self::assertSame(['caller'], $names($presenter->profiles(new ViewQuery(), ModuleData::storage(), self::page([]), [])));
        // A violation is never allowed.
        self::assertSame(['', 'deny', 'sent_anyway', 'would_deny', 'unverifiable'], array_column((array) self::at($presenter->violations(new ViewQuery(), ModuleData::storage(), self::page([]), []), 'filter', 'selects', 1, 'options'), 'value'));
    }

    public function testEveryListSaysWhatItShowsAndWhereToReadMore(): void
    {
        $presenter = self::presenter();
        $query     = new ViewQuery();
        $storage   = ModuleData::storage();
        $facts     = static fn (array $view): array => [$view['heading'], $view['lead'], array_column((array) $view['links'], 'url'), self::at($view, 'levels', 'url'), self::at($view, 'filter', 'note')];
        $levels    = Manual::Levels->url('en');
        self::assertSame(['[tab.extensions]', '[lead.extensions]', [Manual::Attribution->url('en')], $levels, '[filter.decision.rows]'], $facts($presenter->extensions($query, $storage, self::page([]))));
        self::assertSame(['[tab.destinations]', '[lead.destinations]', [], $levels, '[filter.decision.rows]'], $facts($presenter->destinations($query, $storage, self::page([]), [])));
        self::assertSame(['[tab.violations]', '[lead.violations]', [], $levels, '[filter.decision.rows]'], $facts($presenter->violations($query, $storage, self::page([]), [])));
        // Profiles have a state and no level.
        self::assertSame(['[tab.profiles]', '[lead.profiles]', [Manual::Endpoints->url('en'), Manual::Connections->url('en')], null, ''], $facts($presenter->profiles($query, $storage, self::page([]), [])));
    }

    public function testAnEmptyListOfProfilesShowsTheFirstSteps(): void
    {
        $view = static fn (ViewQuery $query, array $rows): array => self::presenter()->profiles($query, ModuleData::storage(), self::page($rows), []);
        self::assertSame([true, '[empty.profiles]'], [$view(new ViewQuery(), [])['steps'], $view(new ViewQuery(), [])['empty']]);
        self::assertSame([false, '[empty.search|x]'], [$view(new ViewQuery(search: 'x'), [])['steps'], $view(new ViewQuery(search: 'x'), [])['empty']]);
        self::assertSame([false, ''], [$view(new ViewQuery(), [self::profile([ProfileReport::STATUS_OK])])['steps'], $view(new ViewQuery(), [self::profile([ProfileReport::STATUS_OK])])['empty']]);
        self::assertFalse(self::presenter()->extensions(new ViewQuery(), ModuleData::storage(), self::page([]))['steps']);
    }

    public function testPagesAreLinkedWithTheFilters(): void
    {
        $rows  = array_fill(0, 60, self::subject());
        $pages = static function (int $page) use ($rows): array {
            $pages = self::presenter()->extensions(new ViewQuery(decision: 'deny', page: $page), ModuleData::storage(), self::page($rows, $page))['pagination'];
            self::assertIsArray($pages);

            return [array_column((array) $pages['back'], 'url'), $pages['summary'], array_column((array) $pages['forward'], 'url')];
        };
        [$one, $two, $three] = ['/extensions?period=24h&decision=deny', '/extensions?period=24h&decision=deny&page=2', '/extensions?period=24h&decision=deny&page=3'];
        self::assertSame([['', ''], '[pagination.summary|#1|#25|#60]', [$two, $three]], $pages(1));
        self::assertSame([[$one, $one], '[pagination.summary|#26|#50|#60]', [$three, $three]], $pages(2));
        self::assertSame([[$one, $two], '[pagination.summary|#51|#60|#60]', ['', '']], $pages(3));
        $view = self::presenter()->extensions(new ViewQuery(), ModuleData::storage(), self::page($rows));
        self::assertSame(['label' => '[pagination.first]', 'icon' => 'actions-view-paging-first', 'url' => ''], self::at($view, 'pagination', 'back', 0));
        self::assertSame(['actions-view-paging-next', 'actions-view-paging-last'], array_column((array) self::at($view, 'pagination', 'forward'), 'icon'));
        // A list on a single page names its rows and has no steps.
        $single = self::presenter()->extensions(new ViewQuery(), ModuleData::storage(), self::page([self::subject()]));
        self::assertSame(['summary' => '[pagination.summary|#1|#1|#1]', 'back' => [], 'forward' => []], $single['pagination']);
    }

    public function testAChangeOfTheViewKeepsTheFiltersThatItHas(): void
    {
        $storage = ModuleData::storage();
        $urls    = static fn (array $view): array => array_column((array) $view['tabs'], 'url');
        $query   = new ViewQuery(caller: 'news', decision: 'deny', level: 'high', binding: 'with');
        self::assertSame(
            [
                '/overview?period=24h',
                '/violations?period=24h&caller=news&decision=deny&level=high&binding=with',
                '/extensions?period=24h&decision=deny&level=high&binding=with',
                '/destinations?period=24h&caller=news&decision=deny&level=high&binding=with',
                '/profiles?period=24h&caller=news',
            ],
            $urls(self::presenter()->violations($query, $storage, self::page([]), [])),
        );
        // One profile stays selected where the view has that filter, one destination only on the violations.
        $exact = $urls(self::presenter()->violations(new ViewQuery(profile: 'erp', destination: 'https://erp.test'), $storage, self::page([]), []));
        self::assertSame(['/violations?period=24h&profile=erp&destination=https%3A%2F%2Ferp.test', '/extensions?period=24h', '/destinations?period=24h', '/profiles?period=24h&profile=erp'], array_slice($exact, 1));
        // No violation is an allowed decision: the filter would empty the list.
        $allowed = $urls(self::presenter()->extensions(new ViewQuery(decision: 'allow', level: 'low'), $storage, self::page([])));
        self::assertSame(['/violations?period=24h&level=low', '/destinations?period=24h&decision=allow&level=low'], [$allowed[1], $allowed[3]]);
    }

    public function testViolationsInObserveModeLeadToTheRollout(): void
    {
        $titles  = static fn (string $mode, array $rows, string $binding = ''): array => array_column((array) self::presenter()->violations(new ViewQuery(binding: $binding), ModuleData::storage(['guardMode' => $mode]), self::page($rows), [])['notices'], 'title');
        $observe = '[violations.observe.title]';
        self::assertSame([$observe], $titles('observe', [self::violation()]));
        self::assertSame([], $titles('observe', []), 'nothing is listed that would be blocked');
        self::assertSame([], $titles('enforce', [self::violation()]));
        self::assertSame(['[notice.guardDisabled.title]'], $titles('disabled', [self::violation()]));
        // Requests without a profile are the rule for public hosts: the filter must not read as a list of mistakes.
        self::assertSame([$observe, '[binding.without.title]'], $titles('observe', [self::violation()], 'without'));
        self::assertSame([], $titles('enforce', [self::violation()], 'with'));
        $notices = self::presenter()->violations(new ViewQuery(binding: 'without'), ModuleData::storage(['guardMode' => 'observe']), self::page([self::violation()]), [])['notices'];
        self::assertSame(
            [
                ['state' => -1, 'title' => $observe, 'text' => '[violations.observe.text]', 'link' => ['url' => Manual::Rollout->url('en'), 'label' => '[violations.observe.link]', 'external' => true]],
                ['state' => -1, 'title' => '[binding.without.title]', 'text' => '[binding.without.text]', 'link' => ['url' => Manual::Endpoints->url('en'), 'label' => '[link.endpoints]', 'external' => true]],
            ],
            $notices,
        );
    }

    /** A violation that went on before the period began has older counters: the oldest one says nothing about it. */
    public function testTheFirstHourOfThePeriodTellsWhetherAViolationMayBeOlder(): void
    {
        $detail = static fn (int $firstHour): mixed => self::at(self::presenter()->violations(new ViewQuery(), ModuleData::storage(['oldest' => 0]), self::page([self::violation()], facts: new PeriodFacts(6000, firstHour: $firstHour)), []), 'table', 'rows', 0, 'cells', 6, 'detail');
        self::assertSame(['[violation.earlier]', ''], [$detail(3600), $detail(0)]);
    }

    /**
     * Whatever the state is, every text exists in both languages and has no gap.
     *
     * @param Health  $health
     * @param Storage $storage
     */
    #[DataProvider('situations')]
    public function testEveryTextExistsInEverySituation(array $health, array $storage, PeriodFacts $facts, bool $rows): void
    {
        foreach (['en', 'de'] as $language) {
            $texts     = [];
            $labels    = new FileLabels($language);
            $presenter = ModuleData::presenter($labels);
            $totals    = ModuleData::totals(['24h' => ['blocked' => 1, 'wouldDeny' => 1, 'total' => 2], '7d' => ['allowed' => 1, 'blocked' => 1, 'wouldDeny' => 1, 'unverifiable' => 1, 'total' => 4]]);
            $trend     = [new TrendPoint(0, 3600, 0, 0, 0, TrendPoint::COVERAGE_EXPIRED), new TrendPoint(3600, 7000, 1, 2, 3, TrendPoint::COVERAGE_PARTIAL)];
            $violation = $rows ? array_map(static fn (string $reason): ViolationReport => self::violation($reason), Reason::ALL) : [];
            $profile   = $rows ? [self::profile([ProfileReport::STATUS_EXPIRED]), self::profile([ProfileReport::STATUS_EXPIRES_SOON, ProfileReport::STATUS_REVIEW_OVERDUE]), self::profile([ProfileReport::STATUS_REVIEW_DUE, ProfileReport::STATUS_UNUSED]), self::profile([ProfileReport::STATUS_NOT_CONFIGURED]), self::profile([ProfileReport::STATUS_OK])] : [];
            $subject   = $rows ? [self::subject(), self::subject('.unknown', SubjectReport::KIND_UNKNOWN), self::subject('.project', SubjectReport::KIND_PROJECT), self::subject('vendor/library', SubjectReport::KIND_LIBRARY), self::subject('core', SubjectReport::KIND_CORE)] : [];
            foreach (Period::cases() as $period) {
                foreach ([new ViewQuery($period), new ViewQuery($period, search: 'x'), new ViewQuery($period, level: 'low', binding: 'without')] as $query) {
                    $views = [
                        $presenter->overview($query, $storage, $health, $totals, $trend, self::page($violation, 1, $facts), self::page($profile, 1, $facts)),
                        $presenter->extensions($query, $storage, self::page($subject, 1, $facts)),
                        $presenter->destinations($query, $storage, self::page($subject, 1, $facts), ['.unknown', '.project', 'news']),
                        $presenter->violations($query, $storage, self::page($violation, 1, $facts), ['news']),
                        $presenter->profiles($query, $storage, self::page($profile, 1, $facts), ['news']),
                    ];
                    array_walk_recursive($views, static function (mixed $value) use (&$texts): void {
                        if (is_string($value)) {
                            $texts[$value] = true;
                        }
                    });
                }
            }
            foreach ([LinksInterface::VIEW_OVERVIEW, ...LinksInterface::LISTS] as $view) {
                self::assertNotSame('', $presenter->header($view, new ViewQuery())->view);
            }
            self::assertSame([], $labels->missing, $language);
            self::assertSame([], preg_grep('/%\d*\$?[sd]|\{(?:policyFile|typo3)\}|\s{2}/', array_map(strval(...), array_keys($texts))), $language . ': no gap is left open');
        }
    }

    /** @return iterable<string,array{Health,Storage,PeriodFacts,bool}> */
    public static function situations(): iterable
    {
        $facts = new PeriodFacts(7000, 3000, true, true);

        yield 'enforce mode with every kind of row' => [ModuleData::health(['proxyVariables' => ['HTTP_PROXY'], 'tlsVerificationNotRequired' => true]), ModuleData::storage(['oldest' => 3600, 'newest' => 7000, 'retentionDays' => 5]), $facts, true];

        yield 'observe mode with pseudonyms' => [ModuleData::health(['mode' => 'observe', 'protected' => false]), ModuleData::storage(['guardMode' => 'observe', 'destinationSource' => DestinationIdentifier::SOURCE_DERIVED]), $facts, true];

        yield 'key from the environment, nothing recorded yet' => [ModuleData::health(), ModuleData::storage(['destinationSource' => DestinationIdentifier::SOURCE_ENV]), new PeriodFacts(), false];

        yield 'older decisions only' => [ModuleData::health(['protected' => false]), ModuleData::storage(['newest' => 500]), new PeriodFacts(), false];

        yield 'destinations switched off' => [ModuleData::health(), ModuleData::storage(['destinationSource' => DestinationIdentifier::SOURCE_NONE, 'recordDestinations' => false]), $facts, false];

        yield 'no key for destinations' => [ModuleData::health(), ModuleData::storage(['destinationSource' => DestinationIdentifier::SOURCE_NONE]), $facts, true];

        yield 'the key for destinations does not arrive' => [ModuleData::health(), ModuleData::storage(['destinationSource' => DestinationIdentifier::SOURCE_KEY_MISSING, 'destinationKey' => 'HTTP_GUARD_KEY']), $facts, true];

        yield 'guard switched off' => [ModuleData::health(['mode' => 'disabled', 'protected' => false]), ModuleData::storage(['guardMode' => 'disabled']), new PeriodFacts(), false];

        yield 'changed handlers' => [ModuleData::health(['configurationValid' => false, 'mode' => '', 'policyRevision' => '', 'reasonCode' => 'configuration_invalid', 'cause' => 'A handler was changed.']), ModuleData::storage(['guardMode' => '', 'policyRevision' => '']), new PeriodFacts(), false];

        yield 'diagnosis and table unavailable' => [ModuleData::health(['available' => false]), ModuleData::storage(['available' => false]), new PeriodFacts(), false];

        yield 'recording switched off' => [ModuleData::health(['reasonCode' => 'proxy_unsupported']), ModuleData::storage(['enabled' => false]), new PeriodFacts(), false];
    }

    private static function presenter(): Presenter
    {
        return ModuleData::presenter(new KeyLabels());
    }

    /**
     * @template R
     *
     * @param list<R> $rows
     *
     * @return ResultPage<R>
     */
    private static function page(array $rows, int $page = 1, PeriodFacts $facts = new PeriodFacts(2000)): ResultPage
    {
        return ResultPage::of($rows, $page, 25, $facts);
    }

    private static function violation(string $reason = Reason::ADDRESS_INTERNAL): ViolationReport
    {
        return new ViolationReport('news', SubjectReport::KIND_EXTENSION, 'News', new Destination(StatisticsEntry::HOST_PLAIN, 'intranet.test', 'https', 443), $reason, 'private_ipv4', 'erp', 'high', 2, 3, 1, 5000, 6000, 5500, 5600, 6000);
    }

    /** @param non-empty-list<string> $statuses */
    private static function profile(array $statuses): ProfileReport
    {
        return new ProfileReport('erp', true, new Profile(Profile::KIND_ENDPOINT, 'https://erp.test', 'Team', 'Orders', '2026-10-01', 100, ['GET'], 'none'), $statuses, new UsageFacts([Entries::violation('redirect_forbidden')]));
    }

    private static function subject(string $caller = 'news', string $kind = SubjectReport::KIND_EXTENSION): SubjectReport
    {
        $facts = new UsageFacts([Entries::entry(['scheme' => 'http', 'port' => 80, 'profileId' => 'erp']), Entries::violation('resolution_unverified', false), Entries::violation('endpoint_mismatch')]);

        return new SubjectReport($caller, $kind, 'Title', $facts, (new RiskAssessor())->assess($facts), new Destination(StatisticsEntry::HOST_HMAC, str_repeat('ab', 32), 'https', 443), ['erp']);
    }

    /** @param array<array-key,mixed> $data */
    private static function at(array $data, int|string ...$path): mixed
    {
        $value = $data;
        foreach ($path as $key) {
            if (!is_array($value)) {
                return null;
            }
            $value = $value[$key] ?? null;
        }

        return $value;
    }
}
