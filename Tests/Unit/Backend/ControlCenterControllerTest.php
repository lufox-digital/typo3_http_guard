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
use Netresearch\NrHttpGuard\Backend\View\Presenter;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Tests\Fixtures\ControlCenters;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\RecordingModuleView;
use Netresearch\NrHttpGuard\Tests\Fixtures\RouteLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

final class ControlCenterControllerTest extends TestCase
{
    use ControlCenters;

    private const ACTIONS = ['overviewAction', 'extensionsAction', 'destinationsAction', 'denialsAction', 'profilesAction', 'exportAction'];

    private RecordingModuleView $view;
    private mixed $originalUser = null;
    private bool $hadUser       = false;
    private string $timezone    = 'UTC';

    /** @var array<string,mixed> */
    private array $health = [];

    protected function setUp(): void
    {
        $this->hadUser      = array_key_exists('BE_USER', $GLOBALS);
        $this->originalUser = $GLOBALS['BE_USER'] ?? null;
        $this->timezone     = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $this->view   = new RecordingModuleView();
        $this->health = [
            'available'                  => true,
            'configurationValid'         => true,
            'mode'                       => 'enforce',
            'policyRevision'             => 'revision-1',
            'protected'                  => true,
            'reasonCode'                 => '',
            'overdueReviews'             => [],
            'tlsVerificationNotRequired' => false,
            'proxyVariables'             => [],
        ];
    }

    protected function tearDown(): void
    {
        $this->closeControlCenter();
        date_default_timezone_set($this->timezone);
        if ($this->hadUser) {
            $GLOBALS['BE_USER'] = $this->originalUser;
        } else {
            unset($GLOBALS['BE_USER']);
        }
    }

    /** @return iterable<string,array{0:string,1:string}> */
    public static function refusedCalls(): iterable
    {
        foreach (self::ACTIONS as $action) {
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
        $response = $this->call($controller, $action, ['view' => 'extensions']);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('[error.forbidden]', (string) $response->getBody());
        self::assertSame([], $this->view->rendered);
        self::assertFalse($response->hasHeader('Content-Disposition'));
    }

    public function testTheOverviewShowsTheRequestedPeriodWithShortLists(): void
    {
        $this->signIn(true);
        $center = $this->controlCenter();
        $rows   = [];
        for ($index = 1; $index <= 7; ++$index) {
            $rows[] = $this->decided(0, ['caller' => 'ext' . $index, 'host' => 'h' . $index . '.example', 'hits' => $index]);
            $rows[] = $this->decided(30, ['caller' => 'old' . $index, 'host' => 'o' . $index . '.example', 'decision' => 'deny', 'reasonCode' => 'endpoint_mismatch', 'hits' => 10 + $index]);
        }
        $this->record(...$rows);
        $this->health['mode'] = 'observe';
        $response             = $this->controller($center)->overviewAction(self::request(['period' => '7d', 'sort' => 'label', 'search' => 'ext1', 'page' => '2']));
        self::assertSame(['rendered ControlCenter/Overview', 200], [(string) $response->getBody(), $response->getStatusCode()]);
        self::assertCount(1, $this->view->rendered);
        $rendered = $this->view->rendered[0];
        self::assertSame(['ControlCenter/Overview', '[title]'], [$rendered['template'], $rendered['title']]);
        $variables = $rendered['variables'];
        self::assertSame('overview', $variables['view']);
        self::assertSame([false, true, false], array_column(self::rows($variables['periods']), 'active'));
        // Filters, sorting and paging of the lists do not apply to the overview.
        self::assertSame('/overview?period=7d', self::rows($variables['periods'])[1]['url']);
        self::assertSame('[health.observe]', self::map($variables['health'])['headline']);
        self::assertSame(['#126', '#28', '#98', '#0'], array_column(self::rows($variables['tiles']), 'value'));
        $top = self::rows($variables['top']);
        self::assertSame(['/extensions?period=7d', '/destinations?period=7d', '/denials?period=7d'], array_column($top, 'url'));
        self::assertSame([ControlCenterController::TOP_ROWS, ControlCenterController::TOP_ROWS, 1], array_map(static fn (array $list): int => count(self::rows(self::map($list['table'])['rows'])), $top));
        // The first extension is the one with the highest indicator, then the one with the most decisions.
        self::assertSame('old7', self::cell($top[0], 0, 0)['label']);
        self::assertSame(['endpoint_mismatch', '#98'], [self::cell($top[2], 0, 0)['text'], self::cell($top[2], 0, 1)['text']]);
        self::assertSame(['[storage.on]', '#14'], array_slice(array_column(self::rows($variables['storage']), 'value'), 0, 2));

        $day = $this->controller($center)->overviewAction(self::request(['period' => 'nonsense']));
        self::assertSame(200, $day->getStatusCode());
        self::assertSame([true, false, false], array_column(self::rows($this->view->rendered[1]['variables']['periods']), 'active'));
        self::assertSame(['#28', '#28', '#0', '#0'], array_column(self::rows($this->view->rendered[1]['variables']['tiles']), 'value'));
    }

    /** @return iterable<string,array{0:string,1:string,2:int}> */
    public static function listActions(): iterable
    {
        yield 'extensions' => ['extensionsAction', 'extensions', 2];
        yield 'destinations' => ['destinationsAction', 'destinations', 2];
        yield 'denials' => ['denialsAction', 'denials', 1];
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
        $response = $this->call($this->controller($center), $action, ['period' => '24h', 'sort' => 'total', 'direction' => 'asc']);
        self::assertSame(['rendered ControlCenter/List', 200], [(string) $response->getBody(), $response->getStatusCode()]);
        $rendered = $this->view->rendered[0];
        self::assertSame(['ControlCenter/List', '[title]', $view], [$rendered['template'], $rendered['title'], $rendered['variables']['view']]);
        $table = self::map($rendered['variables']['table']);
        self::assertCount($rows, self::rows($table['rows']));
        self::assertSame('/' . $view . '?period=24h&sort=total&direction=asc', self::map($rendered['variables']['filter'])['url']);
        self::assertSame('/export?view=' . $view . '&period=24h&sort=total&direction=asc', $rendered['variables']['exportUrl']);
        if ($view !== 'extensions') {
            $callers = self::rows(self::rows(self::map($rendered['variables']['filter'])['selects'])[0]['options']);
            self::assertSame(['', 'news', 'shop'], array_column($callers, 'value'));
        }

        // A submitted filter form wins over the arguments of the address, and both are validated.
        $posted = self::request(['period' => '24h', 'caller' => 'shop', 'search' => 'from address'], ['period' => '30d', 'caller' => 'news', 'search' => "bad\x07input", 'level' => 'extreme']);
        $this->call($this->controller($center), $action, [], $posted);
        $variables = $this->view->rendered[1]['variables'];
        self::assertSame([false, false, true], array_column(self::rows($variables['periods']), 'active'));
        self::assertSame('', self::map($variables['filter'])['search']);
        self::assertSame('/' . $view . '?period=30d&caller=news', self::rows($variables['periods'])[2]['url']);
    }

    public function testTheExportSendsEveryFilteredRowAsCsv(): void
    {
        $this->signIn(true);
        $center  = $this->controlCenter();
        $entries = [$this->decided(0, ['caller' => '=SUM(A1)', 'host' => 'evil.example', 'hits' => 99])];
        for ($index = 10; $index < 40; ++$index) {
            $entries[] = $this->decided(0, ['caller' => 'ext' . $index, 'host' => 'h' . $index . '.example', 'hits' => $index]);
        }
        $this->record(...$entries);
        $response = $this->controller($center)->exportAction(self::request(['view' => 'extensions', 'sort' => 'total', 'page' => '2', 'period' => '7d']));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['text/csv; charset=utf-8', 'attachment; filename="http-guard-extensions-7d.csv"', 'nosniff', 'no-store'],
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
        self::assertStringStartsWith('"caller","kind","title","endpoint_profiles","risk_level","risk_score","risk_factors","decisions",', $lines[0]);
        // Sorted as requested and not cut to a page; a formula in recorded data is defused.
        self::assertStringStartsWith('"\'=SUM(A1)","extension","","","low","10","unreviewed_destination:10","99","99","0",', $lines[1]);
        self::assertStringStartsWith('"ext39","extension","","","low","10","unreviewed_destination:10","39",', $lines[2]);
        self::assertStringStartsWith('"ext10",', $lines[31]);
        self::assertSame([], $this->view->rendered);

        $filtered = $this->controller($center)->exportAction(self::request(['view' => 'destinations', 'search' => 'h12']));
        self::assertSame('attachment; filename="http-guard-destinations-24h.csv"', $filtered->getHeaderLine('Content-Disposition'));
        $lines = explode("\r\n", (string) $filtered->getBody());
        self::assertCount(3, $lines);
        self::assertStringStartsWith('"destination","kind",', $lines[0]);
        self::assertStringStartsWith('"plain:h12.example","plain","","","low","10",', $lines[1]);

        $denials = explode("\r\n", (string) $this->controller($center)->exportAction(self::request(['view' => 'denials']))->getBody());
        self::assertSame(['"reason_code","risk_factor","decisions","blocked","not_blocked","address_classes","callers","destinations","last_seen_utc","analysis_complete"', ''], $denials);
        $profiles = explode("\r\n", (string) $this->controller($center)->exportAction(self::request(['view' => 'profiles']))->getBody());
        self::assertCount(2, $profiles);
        self::assertStringStartsWith('"profile","configured","origin",', $profiles[0]);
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
        self::assertSame('attachment; filename="http-guard-extensions-24h-incomplete.csv"', $response->getHeaderLine('Content-Disposition'));
        $lines = explode("\r\n", (string) $response->getBody());
        self::assertStringEndsWith(',"analysis_complete"', $lines[0]);
        // The counter of "shop" did not fit into the analysis: the file says that it is not complete.
        self::assertSame([1, 0], [count($lines) - 2, substr_count((string) $response->getBody(), '"shop"')]);
        self::assertStringEndsWith(',"no"', $lines[1]);
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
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
        $center = $this->controlCenter([], new StatisticsSettings(enabled: false), false);
        foreach (['overviewAction', 'extensionsAction', 'destinationsAction', 'denialsAction', 'profilesAction'] as $index => $action) {
            self::assertSame(200, $this->call($this->controller($center), $action, [])->getStatusCode());
            self::assertSame(
                [['state' => 2, 'title' => '[notice.storageUnavailable.title]', 'text' => '[notice.storageUnavailable.text|]'], -1],
                [self::rows($this->view->rendered[$index]['variables']['notices'])[0], self::rows($this->view->rendered[$index]['variables']['notices'])[1]['state']],
            );
        }
        $export = $this->controller($center)->exportAction(self::request(['view' => 'extensions']));
        self::assertSame(200, $export->getStatusCode());
        self::assertCount(2, explode("\r\n", (string) $export->getBody()));
    }

    public function testOnlyTheOverviewCountsTheRowsOfTheTable(): void
    {
        $this->signIn(true);
        $center = $this->controlCenter();
        $this->record(
            $this->decided(0, ['hits' => 4]),
            $this->decided(1, ['caller' => 'shop', 'host' => 'intranet.test', 'decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'loopback']),
        );
        $database = $this->statistics;
        self::assertNotNull($database);
        $counting = [];
        foreach (['overviewAction', 'extensionsAction', 'destinationsAction', 'denialsAction', 'profilesAction'] as $action) {
            $before = count($database->statements());
            self::assertSame(200, $this->call($this->controller($center), $action, [])->getStatusCode());
            $counting[$action] = count(array_filter(array_slice($database->statements(), $before), static fn (string $sql): bool => str_contains($sql, 'COUNT(')));
        }
        // Counting reads the whole table. The lists do not show its size and must not pay for it on every page.
        self::assertSame(['overviewAction' => 1, 'extensionsAction' => 0, 'destinationsAction' => 0, 'denialsAction' => 0, 'profilesAction' => 0], $counting);
    }

    private function controller(ControlCenter $center): ControlCenterController
    {
        $labels = new KeyLabels();
        $report = $this->health;
        $health = new class ($report) implements HealthInterface {
            /** @param array<string,mixed> $report */
            public function __construct(private readonly array $report) {}

            public function report(): array
            {
                return $this->report;
            }
        };
        $factory = new HttpFactory();

        return new ControlCenterController($center, $health, new Presenter($labels, new RouteLinks()), $this->view, $labels, new CsvExporter(), $factory, $factory);
    }

    /** @param array<string,mixed> $query */
    private function call(ControlCenterController $controller, string $action, array $query, ?ServerRequestInterface $request = null): ResponseInterface
    {
        $request ??= self::request($query);

        return match ($action) {
            'overviewAction'     => $controller->overviewAction($request),
            'extensionsAction'   => $controller->extensionsAction($request),
            'destinationsAction' => $controller->destinationsAction($request),
            'denialsAction'      => $controller->denialsAction($request),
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

    /** @return list<array<string,mixed>> */
    private static function rows(mixed $value): array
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

    /**
     * @param array<string,mixed> $list
     *
     * @return array<string,mixed>
     */
    private static function cell(array $list, int $row, int $cell): array
    {
        return self::map(self::rows(self::map(self::rows(self::map($list['table'])['rows'])[$row])['cells'])[$cell]);
    }
}
