<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Backend;

use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Netresearch\NrHttpGuard\Backend\View\Manual;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use Netresearch\NrHttpGuard\Statistics\FlushStatisticsListener;
use Netresearch\NrHttpGuard\Statistics\RecordingDecisionReporter;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Worker;
use Throwable;
use TYPO3\CMS\Backend\Http\RouteDispatcher;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Exception\InvalidRequestTokenException;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Core\EventDispatcher\ListenerProvider;
use TYPO3\CMS\Core\Http\Request;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Imaging\IconRegistry;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The control center in a booted TYPO3: service wiring, schema, module registration, access,
 * route protection, both languages and the rendered pages.
 */
final class ControlCenterModuleTest extends FunctionalTestCase
{
    use ModuleRequests;

    private const TABLE = 'tx_nrhttpguard_decision_stat';

    protected array $coreExtensionsToLoad = ['backend', 'fluid'];

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard'];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => ['nr_http_guard' => ['statisticsEnabled' => '1']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/be_users.csv');
    }

    #[Test]
    public function aBlockedRequestIsCountedThroughTheServicesOfTheContainer(): void
    {
        self::assertInstanceOf(RecordingDecisionReporter::class, $this->get(DecisionReporterInterface::class));
        $uri      = 'http://127.0.0.1:9/private?token=must-not-be-stored';
        $reasons  = [];
        $requests = [
            fn (): ResponseInterface => $this->get(RequestFactory::class)->request($uri),
            // The client that an extension gets injected. The container may create it with its first request.
            fn (): ResponseInterface => $this->get(ClientInterface::class)->sendRequest(new Request($uri)),
        ];
        foreach ($requests as $request) {
            try {
                $request();
            } catch (Throwable $exception) {
                self::assertInstanceOf(OutboundPolicyExceptionInterface::class, $exception);
                $reasons[] = $exception->reasonCode();
            }
        }
        self::assertCount(2, $reasons, 'the requests to a loopback address are blocked');
        $reason   = $reasons[0];
        $recorder = $this->get(DecisionRecorder::class);
        self::assertSame(1, $recorder->metrics()['buffered'], 'both are the same counter');
        $recorder->flush();
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $recorder->metrics());

        $rows = $this->getConnectionPool()->getConnectionForTable(self::TABLE)->select(['*'], self::TABLE)->fetchAllAssociative();
        self::assertCount(1, $rows);
        $row = $rows[0];
        self::assertSame(['deny', $reason, 'http', 9, 2], [$row['decision'], $row['reason_code'], $row['scheme'], (int) $row['port'], (int) $row['hits']]);
        // Both requests were started by this file, which belongs to the package of this extension.
        self::assertSame('nr_http_guard', $row['caller']);
        self::assertStringNotContainsString('must-not-be-stored', json_encode($row, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('private', (string) $row['host']);
    }

    #[Test]
    public function aMessengerWorkerReachesTheRecorderThroughTheEventDispatcher(): void
    {
        $listeners = $this->get(ListenerProvider::class)->getAllListenerDefinitions()[WorkerRunningEvent::class] ?? [];
        self::assertContains(FlushStatisticsListener::class, array_column($listeners, 'service'));
        $this->get(EventDispatcherInterface::class)->dispatch(new WorkerRunningEvent(new Worker([], new MessageBus()), true));
        self::assertSame(0, $this->get(DecisionRecorder::class)->metrics()['failures']);
    }

    #[Test]
    public function theModuleIsRegisteredForAdministratorsOnly(): void
    {
        $provider = $this->get(ModuleProvider::class);
        $admin    = $this->setUpBackendUser(1);
        self::assertTrue($provider->accessGranted('system_httpguard', $admin));
        $module = $provider->getModule('system_httpguard', $admin);
        self::assertNotNull($module);
        self::assertSame(['system', 'admin', 'module-nr-http-guard'], [$module->getParentIdentifier(), $module->getAccess(), $module->getIconIdentifier()]);
        self::assertTrue($this->get(IconRegistry::class)->isRegistered('module-nr-http-guard'));

        $editor = $this->setUpBackendUser(2);
        self::assertFalse($editor->isAdmin());
        self::assertFalse($provider->accessGranted('system_httpguard', $editor));
        self::assertNull($provider->getModule('system_httpguard', $editor));

        $router = $this->get(Router::class);
        foreach (['system_httpguard', 'system_httpguard.violations', 'system_httpguard.extensions', 'system_httpguard.destinations', 'system_httpguard.profiles', 'system_httpguard.export'] as $name) {
            self::assertTrue($router->hasRoute($name), $name);
            $route = $router->getRoute($name);
            self::assertNotSame('public', $route->getOption('access'), $name . ' needs a session and a route token');
            self::assertSame('system_httpguard', $route->getOption('module')?->getIdentifier(), $name);
        }
    }

    #[Test]
    public function anEditorIsRefusedByEveryActionEvenWithAValidRouteToken(): void
    {
        // The editor's own links carry a valid token of the editor's session: the dispatcher
        // passes such a request on, and the controller refuses it. In the backend, the module
        // access check of the middleware stops it before; the controller does not rely on that.
        $this->setUpBackendUser(2);
        foreach (['system_httpguard', 'system_httpguard.violations', 'system_httpguard.extensions', 'system_httpguard.destinations', 'system_httpguard.profiles', 'system_httpguard.export'] as $route) {
            $response = $this->get(RouteDispatcher::class)->dispatch($this->request($route, ['view' => 'extensions']));
            self::assertSame(403, $response->getStatusCode(), $route);
            self::assertSame('This module is available to administrators only.', (string) $response->getBody(), $route);
        }
    }

    #[Test]
    public function aRequestWithoutAValidRouteTokenIsRejectedBeforeTheController(): void
    {
        $this->setUpBackendUser(1);
        $request = $this->request('system_httpguard.export', ['view' => 'extensions']);
        $this->expectException(InvalidRequestTokenException::class);
        $this->get(RouteDispatcher::class)->dispatch($request->withQueryParams(['view' => 'extensions', 'token' => 'guessed']));
    }

    #[Test]
    public function theExportAnswersGetRequestsOnly(): void
    {
        $this->setUpBackendUser(1);
        try {
            $this->request('system_httpguard.export', ['view' => 'extensions'], [], 'POST');
            self::fail('The router accepted a POST request for the export.');
        } catch (Throwable $exception) {
            // TYPO3 13 and 14 name the exception class differently.
            self::assertStringEndsWith('\\MethodNotAllowedException', $exception::class);
        }
    }

    #[Test]
    public function everyViewRendersWithRecordedDataAndEscapesIt(): void
    {
        $this->setUpBackendUser(1);
        $hour = time() - time() % 3600;
        $rows = [
            ['caller' => 'news', 'host' => 'api.example', 'host_mode' => 'plain', 'scheme' => 'https', 'port' => 443, 'guard_mode' => 'enforce', 'decision' => 'allow', 'reason_code' => '', 'profile_id' => '', 'address_class' => 'public', 'hits' => 40],
            ['caller' => 'news', 'host' => 'intranet.example', 'host_mode' => 'plain', 'scheme' => 'http', 'port' => 8080, 'guard_mode' => 'observe', 'decision' => 'would_deny', 'reason_code' => 'address_forbidden', 'profile_id' => '', 'address_class' => 'private_ipv4', 'hits' => 3],
            // Values no recorder would write: the pages must still treat them as text.
            ['caller' => '<b>bold</b>', 'host' => '<img src=x onerror=alert(1)>', 'host_mode' => 'plain', 'scheme' => 'https', 'port' => 443, 'guard_mode' => 'enforce', 'decision' => 'deny', 'reason_code' => '"><script>alert(2)</script>', 'profile_id' => '<i>p</i>', 'address_class' => '<u>c</u>', 'hits' => 2],
            ['caller' => '=HYPERLINK("http://evil.example","x")', 'host' => '@SUM(1+1)', 'host_mode' => 'plain', 'scheme' => 'https', 'port' => 443, 'guard_mode' => 'enforce', 'decision' => 'deny', 'reason_code' => 'endpoint_mismatch', 'profile_id' => '', 'address_class' => 'public', 'hits' => 1],
        ];
        $connection = $this->getConnectionPool()->getConnectionForTable(self::TABLE);
        foreach ($rows as $index => $row) {
            $connection->insert(self::TABLE, $row + ['bucket' => $hour, 'key_hash' => hash('sha256', (string) $index), 'first_seen' => $hour, 'last_seen' => $hour + 60]);
        }

        $pages = [];
        foreach (['system_httpguard' => 'HTTP Guard control center', 'system_httpguard.violations' => 'Policy violations', 'system_httpguard.extensions' => 'Extensions', 'system_httpguard.destinations' => 'Destinations', 'system_httpguard.profiles' => 'Profiles'] as $route => $heading) {
            $response = $this->dispatch($route, ['period' => '7d']);
            self::assertSame(200, $response->getStatusCode(), $route);
            self::assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'), $route);
            $html          = (string) $response->getBody();
            $pages[$route] = $html;
            // The main heading names the view, as the title of the document does.
            self::assertStringContainsString('<h1>' . $heading . '</h1>', $html, $route);
            self::assertStringContainsString('control-center.css', $html, $route);
            self::assertStringContainsString('class="hg"', $html, $route);
            self::assertSame(1, substr_count($html, '<h1'), $route);
            // Nothing recorded becomes markup, and no Fluid tag or variable is left unrendered.
            foreach (['<b>bold</b>', '<img src=x', '<script>alert(2)', '<i>p</i>', '<u>c</u>', '<f:', '{ui.', '{table.', '{cell.', '{column.', '{fact.', '<html xmlns', '{policyFile}', '{typo3}', 'default-not-found'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $html, $route . ': ' . $forbidden);
            }
            // The view is exported from the document header, as plain CSV and as a file for spreadsheets.
            self::assertStringContainsString('CSV (comma, UTF-8)', $html, $route);
            self::assertSame(1, substr_count($html, 'format=excel'), $route);
        }
        self::assertStringContainsString('<h2 id="hg-first">Check this first</h2>', $pages['system_httpguard']);
        // The help leads to the manual of the installed version.
        self::assertStringContainsString('href="' . Manual::Scope->url('en', ExtensionManagementUtility::getExtensionVersion('nr_http_guard')) . '"', $pages['system_httpguard']);
        // The headings of the details follow the heading above their table.
        self::assertStringContainsString('<h3 class="hg-details__title">', $pages['system_httpguard']);
        self::assertStringContainsString('<h2 class="hg-details__title">', $pages['system_httpguard.violations']);
        // A table without links or buttons can be scrolled with the keyboard all the same.
        self::assertSame(2, substr_count($pages['system_httpguard'], 'role="group" tabindex="0"'));
        self::assertStringNotContainsString('role="group" tabindex="0"', $pages['system_httpguard.violations']);
        self::assertStringContainsString('hg-series--sent', $pages['system_httpguard']);
        self::assertStringContainsString('hg-series--blocked', $pages['system_httpguard']);
        // A screen reader reads the description of a chart and none of its bars.
        self::assertSame(1, preg_match('~<div class="hg-chart__frame" role="img" aria-label="[^"]+">(.*?)</figure>~s', $pages['system_httpguard'], $chart));
        foreach (['a bar' => '<svg class="hg-slot__bar"', 'its rounded end' => '<svg y="'] as $part => $tag) {
            self::assertGreaterThan(0, substr_count($chart[1], $tag), $part);
        }
        self::assertSame(0, preg_match('~<svg (?![^>]*aria-hidden="true")~', $chart[1]));
        // The list is sorted by level, highest first: exactly that column says so, and it links to the reverse order.
        self::assertSame(1, substr_count($pages['system_httpguard.extensions'], 'aria-sort="descending"'));
        self::assertSame(0, substr_count($pages['system_httpguard.extensions'], 'aria-sort="ascending"'));
        self::assertMatchesRegularExpression('~<th scope="col" aria-sort="descending"[^>]*>\s*<a class="hg-head hg-sort" href="[^"]*direction=asc[^"]*"~', $pages['system_httpguard.extensions']);
        self::assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $pages['system_httpguard.extensions']);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $pages['system_httpguard.destinations']);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;alert(2)&lt;/script&gt;', $pages['system_httpguard.violations']);
        // A long address may break before a dot, not inside a word.
        self::assertStringContainsString('<code class="hg-name">http://intranet<wbr>.example:8080</code>', $pages['system_httpguard.destinations']);
        self::assertStringContainsString('Internal network address', $pages['system_httpguard.violations']);
        // Every row with details has a button that names them, and the row that it opens.
        preg_match_all('~aria-controls="(hg-violation-\d+)"~', $pages['system_httpguard.violations'], $buttons);
        self::assertCount(3, $buttons[1]);
        foreach ($buttons[1] as $id) {
            self::assertSame(1, substr_count($pages['system_httpguard.violations'], ' id="' . $id . '"'));
        }
    }

    #[Test]
    public function longListsHaveTheStepsOfTheCore(): void
    {
        $this->setUpBackendUser(1);
        $hour       = time() - time() % 3600;
        $connection = $this->getConnectionPool()->getConnectionForTable(self::TABLE);
        for ($index = 0; $index < 60; ++$index) {
            $connection->insert(self::TABLE, ['bucket' => $hour, 'key_hash' => hash('sha256', (string) $index), 'caller' => 'news', 'host' => 'host' . $index . '.example', 'host_mode' => 'plain', 'scheme' => 'https', 'port' => 443, 'guard_mode' => 'enforce', 'decision' => 'allow', 'reason_code' => '', 'profile_id' => '', 'address_class' => 'public', 'hits' => 1, 'first_seen' => $hour, 'last_seen' => $hour]);
        }
        $page = fn (string $page): string => (string) $this->dispatch('system_httpguard.destinations', ['period' => '24h', 'page' => $page])->getBody();
        $list = $page('2');
        self::assertStringContainsString('<span class="page-link">Rows 26 to 50 of 60</span>', $list);
        self::assertSame(4, preg_match_all('~<a class="page-link" href="[^"]+" title="(?:First|Previous|Next|Last) page">~', $list));
        self::assertStringNotContainsString('page-item disabled', $list);
        self::assertStringNotContainsString('default-not-found', $list);
        // The first and the last page show the steps that lead nowhere without a link.
        self::assertSame([2, 2], [substr_count($page('1'), 'page-item disabled'), substr_count($page('3'), 'page-item disabled')]);
        $single = (string) $this->dispatch('system_httpguard.extensions', ['period' => '24h'])->getBody();
        self::assertStringContainsString('Rows 1 to 1 of 1', $single);
        self::assertStringNotContainsString('pagination-wrap', $single);
    }

    #[Test]
    public function aLinkShowsOnlyWhatBelongsToItsRow(): void
    {
        $this->setUpBackendUser(1);
        $hour       = time() - time() % 3600;
        $connection = $this->getConnectionPool()->getConnectionForTable(self::TABLE);
        // A search for the first host finds the other two as well.
        foreach (['api.example', 'api.example.org', 'shop-api.example'] as $index => $host) {
            $connection->insert(self::TABLE, ['bucket' => $hour, 'key_hash' => hash('sha256', (string) $index), 'caller' => 'news', 'host' => $host, 'host_mode' => 'plain', 'scheme' => 'https', 'port' => 443, 'guard_mode' => 'enforce', 'decision' => 'deny', 'reason_code' => 'address_forbidden', 'profile_id' => '', 'address_class' => 'private_ipv4', 'hits' => 1, 'first_seen' => $hour, 'last_seen' => $hour]);
        }
        $list = (string) $this->dispatch('system_httpguard.destinations', ['period' => '24h'])->getBody();
        preg_match_all('~href="([^"]*[?;]destination=[^"]*)"~', $list, $links);
        $selected = [];
        foreach ($links[1] as $link) {
            parse_str((string) parse_url(html_entity_decode($link), PHP_URL_QUERY), $query);
            $selected[] = $query['destination'];
            $page       = (string) $this->dispatch('system_httpguard.violations', array_diff_key($query, ['token' => '']))->getBody();
            self::assertStringContainsString('Rows 1 to 1 of 1', $page);
            // The form names the filter and offers to remove it.
            self::assertMatchesRegularExpression('~<select[^>]+name="destination"[^>]*>\s*<option value="">All</option>\s*<option value="' . preg_quote((string) $query['destination'], '~') . '" selected~', $page);
        }
        sort($selected);
        self::assertSame(['https://api.example', 'https://api.example.org', 'https://shop-api.example'], $selected);
        self::assertStringNotContainsString('name="destination"', $list);
    }

    /** With an extension selected, the figures of a row count only this extension. The list behind its link has to show the same. */
    #[Test]
    public function aLinkKeepsTheSelectedExtension(): void
    {
        $this->setUpBackendUser(1);
        $hour       = time() - time() % 3600;
        $connection = $this->getConnectionPool()->getConnectionForTable(self::TABLE);
        foreach (['news' => 3, 'shop' => 5] as $caller => $hits) {
            $connection->insert(self::TABLE, ['bucket' => $hour, 'key_hash' => hash('sha256', $caller), 'caller' => $caller, 'host' => 'api.example', 'host_mode' => 'plain', 'scheme' => 'https', 'port' => 443, 'guard_mode' => 'enforce', 'decision' => 'deny', 'reason_code' => 'endpoint_mismatch', 'profile_id' => 'gone', 'address_class' => 'unknown', 'hits' => $hits, 'first_seen' => $hour, 'last_seen' => $hour]);
        }
        foreach (['destinations' => 'destination', 'profiles' => 'profile'] as $view => $filter) {
            foreach (['news' => 1, '' => 2] as $caller => $rows) {
                $list = (string) $this->dispatch('system_httpguard.' . $view, array_filter(['period' => '24h', 'caller' => $caller], static fn (string $value): bool => $value !== ''))->getBody();
                self::assertSame(1, preg_match('~href="([^"]*violations[^"]*[?;]' . $filter . '=[^"]*)"~', $list, $link), $view . ' ' . $caller);
                parse_str((string) parse_url(html_entity_decode($link[1]), PHP_URL_QUERY), $query);
                self::assertSame($caller, $query['caller'] ?? '', $view);
                $page = (string) $this->dispatch('system_httpguard.violations', array_diff_key($query, ['token' => '']))->getBody();
                self::assertStringContainsString('Rows 1 to ' . $rows . ' of ' . $rows, $page, $view . ' ' . $caller);
            }
        }
    }

    #[Test]
    public function theFilterFormPostsToTheListAndTheExportSendsFormulaSafeCsv(): void
    {
        $this->setUpBackendUser(1);
        $hour       = time() - time() % 3600;
        $connection = $this->getConnectionPool()->getConnectionForTable(self::TABLE);
        // Counters from early in the period: the export is complete.
        foreach ([['news', 'api.example', 'allow', '', 5], ['=HYPERLINK("http://evil.example","x")', '@SUM(1+1)', 'deny', 'endpoint_mismatch', 1]] as $index => [$caller, $host, $decision, $reason, $hits]) {
            $connection->insert(self::TABLE, ['bucket' => $hour - 22 * 3600, 'key_hash' => hash('sha256', (string) $index), 'caller' => $caller, 'host' => $host, 'host_mode' => 'plain', 'scheme' => 'https', 'port' => 443, 'guard_mode' => 'enforce', 'decision' => $decision, 'reason_code' => $reason, 'profile_id' => '', 'address_class' => 'public', 'hits' => $hits, 'first_seen' => $hour, 'last_seen' => $hour]);
        }
        $answer = $this->dispatch('system_httpguard.extensions', ['period' => '24h', 'page' => '2'], ['search' => 'news']);
        self::assertSame(303, $answer->getStatusCode());
        parse_str((string) parse_url($answer->getHeaderLine('Location'), PHP_URL_QUERY), $address);
        self::assertSame(['period' => '24h', 'search' => 'news'], array_diff_key($address, ['token' => '']));
        self::assertNotSame('', $address['token'] ?? '');
        $filtered = (string) $this->dispatch('system_httpguard.extensions', ['period' => '24h', 'search' => 'news'])->getBody();
        self::assertStringContainsString('news', $filtered);
        self::assertStringNotContainsString('HYPERLINK', $filtered);
        self::assertMatchesRegularExpression('/<form[^>]+method="post"/i', $filtered);

        $response = $this->dispatch('system_httpguard.export', ['view' => 'extensions', 'period' => '24h']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/csv; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertMatchesRegularExpression('/^attachment; filename="http-guard-[a-z0-9-]*extensions-24h-\d{4}-\d\d-\d\d\.csv"$/D', $response->getHeaderLine('Content-Disposition'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $lines = explode("\r\n", trim((string) $response->getBody()));
        self::assertSame(['extension', 'extension_kind', 'extension_title', 'level', 'level_reasons'], array_slice(str_getcsv($lines[0], ',', '"', ''), 0, 5));
        self::assertCount(3, $lines);
        $cells = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), array_slice($lines, 1));
        $first = array_column($cells, 0);
        sort($first);
        self::assertSame(["'=HYPERLINK(\"http://evil.example\",\"x\")", 'news'], $first);

        $destinations = (string) $this->dispatch('system_httpguard.export', ['view' => 'destinations', 'period' => '24h', 'format' => 'excel'])->getBody();
        // The scheme in front of the host keeps the cell from starting a formula.
        self::assertStringContainsString('"https://@SUM(1+1)";"plain"', $destinations);
        self::assertSame(400, $this->dispatch('system_httpguard.export', ['view' => 'overview'])->getStatusCode());
    }

    #[Test]
    public function aMissingTableIsNamedAndNoFigureOfZeroIsShown(): void
    {
        $this->setUpBackendUser(1);
        $overview = (string) $this->dispatch('system_httpguard')->getBody();
        self::assertStringContainsString('No decisions recorded yet.', $overview);
        self::assertStringNotContainsString('id="hg-figures"', $overview);

        $connection = $this->getConnectionPool()->getConnectionForTable(self::TABLE);
        $connection->executeStatement(sprintf('ALTER TABLE %1$s RENAME TO %1$s_moved', self::TABLE));
        try {
            foreach (['system_httpguard', 'system_httpguard.violations', 'system_httpguard.extensions', 'system_httpguard.destinations', 'system_httpguard.profiles'] as $route) {
                $response = $this->dispatch($route);
                self::assertSame(200, $response->getStatusCode(), $route);
                self::assertStringContainsString('is missing or out of date', (string) $response->getBody(), $route);
            }
            $overview = (string) $this->dispatch('system_httpguard')->getBody();
            foreach (['id="hg-first"', 'id="hg-figures"', 'id="hg-totals"'] as $figures) {
                self::assertStringNotContainsString($figures, $overview);
            }
            self::assertStringContainsString('id="hg-status"', $overview);
            $export = $this->dispatch('system_httpguard.export', ['view' => 'violations']);
            self::assertSame(503, $export->getStatusCode());
            self::assertStringContainsString('nothing was exported', (string) $export->getBody());
        } finally {
            // Only on SQLite does the testing framework give each test new tables.
            $connection->executeStatement(sprintf('ALTER TABLE %1$s_moved RENAME TO %1$s', self::TABLE));
        }
    }

    #[Test]
    public function aGermanAdministratorReadsGermanTextsAndAnEmptyStoreIsExplained(): void
    {
        $this->setUpBackendUser(3);
        $overview = (string) $this->dispatch('system_httpguard')->getBody();
        self::assertStringContainsString('HTTP-Guard-Schaltzentrale', $overview);
        self::assertStringContainsString('Modus enforce: Der Guard blockiert Verstöße', $overview);
        self::assertStringContainsString('Noch keine Entscheidungen aufgezeichnet.', $overview);
        self::assertStringNotContainsString('Check this first', $overview);
        $extensions = (string) $this->dispatch('system_httpguard.extensions')->getBody();
        self::assertStringContainsString('Noch keine Entscheidungen aufgezeichnet.', $extensions);
        $profiles = (string) $this->dispatch('system_httpguard.profiles')->getBody();
        self::assertStringContainsString('Die Policy enthält kein Profil.', $profiles);
        // The first steps name the policy file of this installation.
        self::assertStringContainsString('system/additional.php', $profiles);
    }
}
