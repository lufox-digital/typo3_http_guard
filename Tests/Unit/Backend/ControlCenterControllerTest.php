<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use Netresearch\NrHttpGuard\Analysis\ControlCenter;
use Netresearch\NrHttpGuard\Analysis\CsvExporter;
use Netresearch\NrHttpGuard\Analysis\HealthInterface;
use Netresearch\NrHttpGuard\Backend\Controller\ControlCenterController;
use Netresearch\NrHttpGuard\Backend\View\ExportPresenter;
use Netresearch\NrHttpGuard\Backend\View\ViewHeader;
use Netresearch\NrHttpGuard\Backend\View\Wording;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Tests\Fixtures\ControlCenters;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\ModuleData;
use Netresearch\NrHttpGuard\Tests\Fixtures\RecordingModuleView;
use Netresearch\NrHttpGuard\Tests\Fixtures\RouteLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Module\ModuleData as StoredModuleData;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

final class ControlCenterControllerTest extends TestCase
{
    use ControlCenters;

    private const LISTS = ['extensionsAction', 'destinationsAction', 'violationsAction', 'profilesAction'];

    private RecordingModuleView $view;
    private string $timezone = 'UTC';
    private string $mode     = 'enforce';

    /** @var array<string,mixed> */
    private array $globals = [];

    protected function setUp(): void
    {
        foreach (['BE_USER', 'TYPO3_CONF_VARS'] as $name) {
            if (array_key_exists($name, $GLOBALS)) {
                $this->globals[$name] = $GLOBALS[$name];
            }
        }
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $this->view = new RecordingModuleView();
    }

    protected function tearDown(): void
    {
        $this->closeControlCenter();
        date_default_timezone_set($this->timezone);
        foreach (['BE_USER', 'TYPO3_CONF_VARS'] as $name) {
            unset($GLOBALS[$name]);
            if (array_key_exists($name, $this->globals)) {
                $GLOBALS[$name] = $this->globals[$name];
            }
        }
    }

    /** @return iterable<string,array{string,string}> */
    public static function refusedCalls(): iterable
    {
        foreach (['overviewAction', ...self::LISTS, 'exportAction'] as $action) {
            foreach (['nobody', 'editor', 'foreign'] as $user) {
                yield $action . ' by ' . $user => [$action, $user];
            }
        }
    }

    #[DataProvider('refusedCalls')]
    public function testEveryActionRefusesAnyoneButAnAdministrator(string $action, string $user): void
    {
        match ($user) {
            'nobody' => $this->signOut(),
            'editor' => $this->signIn(false),
            default  => $GLOBALS['BE_USER'] = new class {
                public function isAdmin(): bool
                {
                    return true;
                }
            },
        };
        $controller = $this->controller($this->controlCenter());
        $this->record($this->decided(0));
        $response = $this->call($controller, $action, self::request(['view' => 'extensions']));
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('[error.forbidden]', (string) $response->getBody());
        self::assertSame([], $this->view->rendered);
        self::assertFalse($response->hasHeader('Content-Disposition'));
        // A form is refused like every other request, before anything is read from it.
        self::assertSame(403, $this->call($controller, $action, self::request([], ['search' => 'a']))->getStatusCode());
    }

    public function testTheOverviewShowsTheRequestedPeriodAndTheFirstViolations(): void
    {
        $this->signIn(true);
        $center = $this->controlCenter();
        $rows   = [];
        for ($index = 1; $index <= 7; ++$index) {
            $rows[] = $this->decided(0, ['caller' => 'ext' . $index, 'host' => 'h' . $index . '.example', 'hits' => $index]);
            $rows[] = $this->decided(30, ['caller' => 'old' . $index, 'host' => 'o' . $index . '.example', 'decision' => 'deny', 'reasonCode' => 'endpoint_mismatch', 'hits' => 10 + $index]);
        }
        $this->record(...$rows);
        $this->mode = 'observe';
        $response   = $this->controller($center)->overviewAction(self::request(['period' => '7d', 'sort' => 'label', 'search' => 'ext1', 'page' => '2']));
        self::assertSame(['rendered ControlCenter/Overview', 200], [(string) $response->getBody(), $response->getStatusCode()]);
        self::assertCount(1, $this->view->rendered);
        $rendered = $this->view->rendered[0];
        self::assertSame('ControlCenter/Overview', $rendered['template']);
        // Filters, sorting and paging of the lists do not apply to the overview.
        self::assertSame(['/overview?period=7d', ['period' => '7d']], [$rendered['header']->url, $rendered['header']->arguments]);
        self::assertSame('/export?view=violations&period=7d', $rendered['header']->exports['[export.csv]']);
        $view = $rendered['variables'];
        self::assertSame([false, true, false], array_column(self::rows($view['periods']), 'active'));
        self::assertSame('[state.observe.title]', self::at($view, 'state', 'title'));
        self::assertSame(['#126', '#28', '#98', '#0'], array_column(self::rows($view['tiles']), 'value'));
        $first = self::rows(self::at($view, 'first', 'table', 'rows'));
        self::assertCount(ControlCenterController::TOP_ROWS, $first);
        self::assertSame(['old7', '#17'], [self::at($first, 0, 'cells', 2, 'name'), self::at($first, 0, 'cells', 4, 'text')]);
        self::assertSame('#14', self::at($view, 'status', 3, 'value'));

        $this->controller($center)->overviewAction(self::request(['period' => 'nonsense']));
        self::assertSame([true, false, false], array_column(self::rows($this->view->rendered[1]['variables']['periods']), 'active'));
        self::assertSame(['#28', '#28', '#0', '#0'], array_column(self::rows($this->view->rendered[1]['variables']['tiles']), 'value'));
    }

    public function testTheOverviewNamesEveryOpenPointWhateverTheNumberOfProfiles(): void
    {
        $this->signIn(true);
        $profiles = [];
        for ($index = 10; $index < 40; ++$index) {
            $profiles['profile-' . $index] = self::profile(['reviewAfter' => '2026-10-01']);
        }
        $this->controller($this->controlCenter(['endpoints' => $profiles]))->overviewAction(self::request([]));
        $text = self::at($this->view->rendered[0]['variables'], 'points', 0, 'text');
        self::assertIsString($text);
        self::assertSame(30, substr_count($text, '[open.item|profile-'));
    }

    /** @return iterable<string,array{string,string,int}> */
    public static function listActions(): iterable
    {
        yield 'extensions' => ['extensionsAction', 'extensions', 2];

        yield 'destinations' => ['destinationsAction', 'destinations', 2];

        yield 'violations' => ['violationsAction', 'violations', 1];

        yield 'profiles' => ['profilesAction', 'profiles', 1];
    }

    #[DataProvider('listActions')]
    public function testListActionsRenderTheListWithTheValidatedRequest(string $action, string $view, int $rows): void
    {
        $this->signIn(true);
        $center = $this->controlCenter();
        $this->record(
            $this->decided(0, ['caller' => 'news', 'host' => 'erp.test', 'profileId' => 'erp', 'hits' => 4]),
            $this->decided(1, ['caller' => 'shop', 'host' => 'intranet.test', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'loopback', 'hits' => 2]),
            $this->decided(40, ['caller' => 'old', 'host' => 'old.example', 'decision' => 'deny', 'reasonCode' => 'scheme_forbidden']),
        );
        $response = $this->call($this->controller($center), $action, self::request(['period' => '24h', 'sort' => 'blocked', 'direction' => 'asc', 'level' => 'extreme']));
        self::assertSame(['rendered ControlCenter/List', 200], [(string) $response->getBody(), $response->getStatusCode()]);
        $rendered = $this->view->rendered[0];
        $address  = '?period=24h&sort=blocked&direction=asc';
        self::assertEquals(
            new ViewHeader(
                '[title]',
                '[tab.' . $view . ']',
                '/' . $view . $address,
                'route.' . $view,
                ['period' => '24h', 'sort' => 'blocked', 'direction' => 'asc'],
                ['[export.csv]' => '/export?view=' . $view . '&' . substr($address, 1), '[export.excel]' => '/export?view=' . $view . '&' . substr($address, 1) . '&format=excel'],
                '[export.help.list]',
            ),
            $rendered['header'],
        );
        $variables = $rendered['variables'];
        self::assertSame('[tab.' . $view . ']', $variables['heading']);
        self::assertCount($rows, self::rows(self::at($variables, 'table', 'rows')));
        self::assertSame('/' . $view . $address, self::at($variables, 'filter', 'url'));
        if ($view !== 'extensions') {
            self::assertSame(['', 'news', 'shop'], array_column(self::rows(self::at($variables, 'filter', 'selects', 0, 'options')), 'value'));
        }
    }

    public function testViolationsAreFoundByTheNameOfTheirReason(): void
    {
        $this->signIn(true);
        $center = $this->controlCenter();
        $this->record(
            $this->decided(0, ['caller' => 'news', 'decision' => 'deny', 'reasonCode' => 'endpoint_mismatch']),
            $this->decided(0, ['caller' => 'shop', 'decision' => 'deny', 'reasonCode' => 'scheme_forbidden']),
        );
        $controller = $this->controller($center);
        $controller->violationsAction(self::request(['search' => '[reason.endpoint_mismatch']));
        $rows = self::rows(self::at($this->view->rendered[0]['variables'], 'table', 'rows'));
        self::assertSame(['news'], array_map(static fn (array $row): mixed => self::at($row, 'cells', 2, 'name'), $rows));
        $lines = explode("\r\n", (string) $controller->exportAction(self::request(['view' => 'violations', 'search' => '[reason.endpoint_mismatch']))->getBody());
        self::assertCount(3, $lines);
    }

    public function testThePeriodThatTheUserChoseLastAppliesUntilTheAddressNamesAnother(): void
    {
        $this->signIn(true);
        $controller = $this->controller($this->controlCenter());
        $stored     = static fn (array $query, mixed $settings): ServerRequestInterface => self::request($query)->withAttribute('moduleData', $settings);
        $settings   = new StoredModuleData('system_httpguard', ['period' => '30d']);
        $controller->overviewAction($stored([], $settings));
        $controller->extensionsAction($stored(['caller' => 'news'], $settings));
        $controller->extensionsAction($stored(['period' => '7d'], $settings));
        $controller->overviewAction($stored([], new StoredModuleData('system_httpguard', ['period' => ['30d']])));
        $controller->overviewAction($stored([], ['period' => '30d']));
        self::assertSame(['30d', '30d', '7d', '24h', '24h'], array_map(static fn (array $rendered): string => $rendered['header']->arguments['period'], $this->view->rendered));
        $file = $controller->exportAction($stored(['view' => 'extensions'], $settings))->getHeaderLine('Content-Disposition');
        self::assertStringContainsString('-extensions-30d-', $file);
    }

    #[DataProvider('listActions')]
    public function testASubmittedFilterFormLeadsToTheAddressOfTheFilteredList(string $action, string $view, int $rows): void
    {
        $this->signIn(true);
        $center = $this->controlCenter();
        $this->record($this->decided(0, ['caller' => 'shop', 'host' => 'erp.test', 'profileId' => 'erp', 'hits' => $rows]));
        $controller = $this->controller($center);

        // The form wins over the arguments of the address, both are validated, and the list starts at its first page.
        $address  = ['period' => '30d', 'caller' => 'shop', 'search' => 'from address', 'sort' => 'total', 'page' => '3'];
        $response = $this->call($controller, $action, self::request($address, ['caller' => 'news', 'search' => "bad\x07input", 'level' => 'extreme']));
        self::assertSame([303, '/' . $view . '?period=30d&caller=news&sort=total', ''], [$response->getStatusCode(), $response->getHeaderLine('Location'), (string) $response->getBody()]);

        // An emptied field takes its filter back.
        $response = $this->call($controller, $action, self::request($address, ['caller' => '', 'search' => ' solr ', 'decision' => 'deny', 'level' => 'high']));
        self::assertSame('/' . $view . '?period=30d&decision=deny&level=high&search=solr&sort=total', $response->getHeaderLine('Location'));

        // The same holds for the profile and the destination that a link has selected.
        $address = ['profile' => 'erp', 'destination' => 'https://erp.test'];
        foreach ([[$address, '&profile=erp&destination=https%3A%2F%2Ferp.test'], [['profile' => '', 'destination' => 'https://erp.test'], '&destination=https%3A%2F%2Ferp.test'], [['profile' => '', 'destination' => ''], '']] as [$form, $kept]) {
            $response = $this->call($controller, $action, self::request($address, $form));
            self::assertSame('/' . $view . '?period=24h' . $kept, $response->getHeaderLine('Location'));
        }
        self::assertSame([], $this->view->rendered);

        // Without form data there is nothing to submit: the address alone counts.
        $this->call($controller, $action, self::request(['period' => '7d'], []));
        self::assertSame(['period' => '7d'], $this->view->rendered[0]['header']->arguments);
    }

    public function testTheExportSendsEveryFilteredRowAsCsv(): void
    {
        $this->signIn(true);
        $center                     = $this->controlCenter();
        $GLOBALS['TYPO3_CONF_VARS'] = ['SYS' => ['sitename' => 'Shop Süd']];
        $entries                    = [$this->decided(0, ['caller' => '=SUM(A1)', 'host' => 'evil.example', 'hits' => 99])];
        for ($index = 10; $index < 40; ++$index) {
            $entries[] = $this->decided(0, ['caller' => 'ext' . $index, 'host' => 'h' . $index . '.example', 'hits' => $index]);
        }
        // An early counter: the file covers the whole period.
        $entries[] = $this->decided(165, ['caller' => 'ext39', 'host' => 'h39.example', 'hits' => 1]);
        $this->record(...$entries);
        $response = $this->controller($center)->exportAction(self::request(['view' => 'extensions', 'sort' => 'total', 'page' => '2', 'period' => '7d']));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['text/csv; charset=utf-8', 'attachment; filename="http-guard-shop-sued-extensions-7d-2026-10-09.csv"', 'nosniff', 'no-store'],
            [
                $response->getHeaderLine('Content-Type'),
                $response->getHeaderLine('Content-Disposition'),
                $response->getHeaderLine('X-Content-Type-Options'),
                $response->getHeaderLine('Cache-Control'),
            ],
        );
        $lines = explode("\r\n", (string) $response->getBody());
        self::assertCount(33, $lines);
        self::assertSame('', $lines[32]);
        self::assertStringStartsWith('"extension","extension_kind","extension_title","level",', $lines[0]);
        // Sorted as requested and not cut to a page; a formula in recorded data is defused.
        self::assertStringStartsWith('"\'=SUM(A1)","extension","",', $lines[1]);
        self::assertStringStartsWith('"ext39",', $lines[2]);
        self::assertStringStartsWith('"ext10",', $lines[31]);
        self::assertStringEndsWith(',"yes","Shop Süd","2026-10-09T12:20:00Z","2026-10-02T13:00:00Z","2026-10-09T12:20:00Z","","enforce","' . $center->storage(false)['policyRevision'] . '"', $lines[31]);
        self::assertSame([], $this->view->rendered);

        $excel = (string) $this->controller($center)->exportAction(self::request(['view' => 'destinations', 'search' => 'h12', 'format' => 'excel']))->getBody();
        self::assertStringStartsWith("\xEF\xBB\xBF\"destination\";\"destination_kind\";", $excel);
        $lines = explode("\r\n", $excel);
        self::assertCount(3, $lines);
        self::assertStringStartsWith('"https://h12.example";"plain";"https";"443";', $lines[1]);

        foreach (['violations' => '"level","reason_code",', 'profiles' => '"profile","profile_kind","configured",'] as $view => $columns) {
            $lines = explode("\r\n", (string) $this->controller($center)->exportAction(self::request(['view' => $view]))->getBody());
            self::assertStringStartsWith($columns, $lines[0]);
        }
    }

    public function testTheNameOfTheSiteMayBeMissing(): void
    {
        $this->signIn(true);
        $center = $this->controlCenter();
        foreach ([null, [], ['SYS' => 'none'], ['SYS' => []], ['SYS' => ['sitename' => ['a']]]] as $configuration) {
            $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
            self::assertSame(
                'attachment; filename="http-guard-extensions-24h-2026-10-09-incomplete.csv"',
                $this->controller($center)->exportAction(self::request(['view' => 'extensions']))->getHeaderLine('Content-Disposition'),
            );
        }
    }

    public function testTheExportOfAShortenedAnalysisSaysSoInItsNameAndOnEveryRow(): void
    {
        $this->signIn(true);
        $center = $this->controlCenter([], null, true, 2);
        $this->record(
            $this->decided(0, ['caller' => 'news', 'host' => 'a.example', 'hits' => 5]),
            $this->decided(0, ['caller' => 'news', 'host' => 'b.example', 'hits' => 4]),
            $this->decided(0, ['caller' => 'shop', 'host' => 'c.example', 'hits' => 1]),
        );
        $response = $this->controller($center)->exportAction(self::request(['view' => 'extensions']));
        self::assertStringEndsWith('-incomplete.csv"', $response->getHeaderLine('Content-Disposition'));
        $lines = explode("\r\n", (string) $response->getBody());
        // The counter of "shop" did not fit into the analysis: the file says that it is not complete.
        self::assertSame([1, 0], [count($lines) - 2, substr_count((string) $response->getBody(), '"shop"')]);
        self::assertSame('no', array_combine(str_getcsv($lines[0], ',', '"', ''), str_getcsv($lines[1], ',', '"', ''))['analysis_complete'] ?? null);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function unknownExports(): iterable
    {
        yield 'no view' => [[]];

        yield 'overview' => [['view' => 'overview']];

        yield 'export' => [['view' => 'export']];

        yield 'unknown' => [['view' => 'users']];

        yield 'list' => [['view' => ['extensions']]];

        yield 'number' => [['view' => 0]];
    }

    /** @param array<string,mixed> $query */
    #[DataProvider('unknownExports')]
    public function testTheExportRefusesAnythingButAListView(array $query): void
    {
        $this->signIn(true);
        $response = $this->controller($this->controlCenter())->exportAction(self::request($query));
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('[error.request]', (string) $response->getBody());
        self::assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertFalse($response->hasHeader('Content-Disposition'));
    }

    public function testAnUnreadableStoreStillRendersEveryView(): void
    {
        $this->signIn(true);
        $center = $this->controlCenter([], new StatisticsSettings(enabled: true), false);
        foreach (['overviewAction', ...self::LISTS] as $index => $action) {
            self::assertSame(200, $this->call($this->controller($center), $action, self::request([]))->getStatusCode());
            self::assertSame(['[notice.storageUnavailable.title]'], array_column(self::rows($this->view->rendered[$index]['variables']['notices']), 'title'));
        }
        // A file without rows would say that there was nothing to report.
        $export = $this->controller($center)->exportAction(self::request(['view' => 'extensions']));
        self::assertSame([503, '[error.unreadable]'], [$export->getStatusCode(), (string) $export->getBody()]);
        self::assertFalse($export->hasHeader('Content-Disposition'));

        // Without recording nothing needs the table. The name of the file says that it is incomplete.
        $export = $this->controller($this->controlCenter([], new StatisticsSettings(enabled: false), false))->exportAction(self::request(['view' => 'extensions']));
        self::assertSame(200, $export->getStatusCode());
        self::assertCount(2, explode("\r\n", (string) $export->getBody()));
        self::assertStringContainsString('-incomplete.csv', $export->getHeaderLine('Content-Disposition'));
    }

    /** The overview asks for the state of the store last: only then it knows that a query failed. */
    public function testAQueryThatFailsIsNamedInEveryViewAndExportsNothing(): void
    {
        $this->signIn(true);
        foreach (['overviewAction', ...self::LISTS] as $index => $action) {
            $center = $this->controlCenter();
            $this->record($this->decided(1, ['decision' => 'deny', 'reasonCode' => 'address_forbidden']));
            $this->failing('/failure_rank/');
            self::assertSame(200, $this->call($this->controller($center), $action, self::request([]))->getStatusCode());
            self::assertSame(['[notice.readFailed.title]'], array_column(self::rows($this->view->rendered[$index]['variables']['notices']), 'title'), $action);
        }
        $export = $this->controller($center)->exportAction(self::request(['view' => 'violations']));
        self::assertSame([503, '[error.unreadable]'], [$export->getStatusCode(), (string) $export->getBody()]);
    }

    public function testOnlyTheOverviewAndEmptyListsCountTheRowsOfTheTable(): void
    {
        $this->signIn(true);
        $center = $this->controlCenter();
        $this->record(
            $this->decided(0, ['hits' => 4]),
            $this->decided(1, ['caller' => 'shop', 'host' => 'intranet.test', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'loopback', 'profileId' => 'erp']),
        );
        $database = $this->statistics;
        self::assertNotNull($database);
        $counting = function (string $action, array $query) use ($center, $database): int {
            $before = count($database->statements());
            self::assertSame(200, $this->call($this->controller($center), $action, self::request($query))->getStatusCode());

            return count(array_filter(array_slice($database->statements(), $before), static fn (string $sql): bool => str_contains($sql, 'COUNT(')));
        };
        // Counting reads the whole table. A list does not show its size and must not pay for it on every page.
        self::assertSame(1, $counting('overviewAction', []));
        foreach (self::LISTS as $action) {
            self::assertSame(0, $counting($action, []), $action);
            // An empty list explains itself with the time of the last decision.
            self::assertSame(1, $counting($action, ['search' => 'nothing matches']), $action);
        }
        self::assertSame(0, $counting('exportAction', ['view' => 'extensions']));
    }

    private function controller(ControlCenter $center): ControlCenterController
    {
        $labels  = new KeyLabels();
        $wording = new Wording($labels);
        $health  = $this->createStub(HealthInterface::class);
        $health->method('report')->willReturn(ModuleData::health(['mode' => $this->mode, 'protected' => $this->mode === 'enforce']));
        $factory = new HttpFactory();

        return new ControlCenterController($center, $health, ModuleData::presenter($labels), new ExportPresenter($wording), $wording, $this->view, $labels, new RouteLinks(), new CsvExporter(), $factory, $factory);
    }

    private function call(ControlCenterController $controller, string $action, ServerRequestInterface $request): ResponseInterface
    {
        return match ($action) {
            'overviewAction'     => $controller->overviewAction($request),
            'extensionsAction'   => $controller->extensionsAction($request),
            'destinationsAction' => $controller->destinationsAction($request),
            'violationsAction'   => $controller->violationsAction($request),
            'profilesAction'     => $controller->profilesAction($request),
            default              => $controller->exportAction($request),
        };
    }

    /**
     * @param array<string,mixed>      $query
     * @param array<string,mixed>|null $body
     */
    private static function request(array $query, ?array $body = null): ServerRequestInterface
    {
        $request = (new ServerRequest($body === null ? 'GET' : 'POST', 'https://backend.example/typo3/module/system/http-guard'))->withQueryParams($query);

        return $body === null ? $request : $request->withParsedBody($body);
    }

    private function signIn(bool $administrator): void
    {
        $user = $this->createStub(BackendUserAuthentication::class);
        $user->method('isAdmin')->willReturn($administrator);
        $GLOBALS['BE_USER'] = $user;
    }

    private function signOut(): void
    {
        unset($GLOBALS['BE_USER']);
    }

    /** @return list<array<array-key,mixed>> */
    private static function rows(mixed $value): array
    {
        self::assertIsArray($value);
        $rows = [];
        foreach ($value as $row) {
            self::assertIsArray($row);
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param array<array-key,mixed> $data */
    private static function at(array $data, int|string ...$path): mixed
    {
        $value = $data;
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }
}
