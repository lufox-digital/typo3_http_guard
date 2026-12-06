<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Backend;

use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Netresearch\NrHttpGuard\Backend\Controller\ControlCenterController;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use Netresearch\NrHttpGuard\Statistics\RecordingDecisionReporter;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use TYPO3\CMS\Backend\Http\RouteDispatcher;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Exception\InvalidRequestTokenException;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Imaging\IconRegistry;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The control center in a booted TYPO3: service wiring, schema, module registration, access,
 * route protection, both languages and the rendered pages.
 */
final class ControlCenterModuleTest extends FunctionalTestCase
{
    private const TABLE = 'tx_nrhttpguard_decision_stat';

    protected array $coreExtensionsToLoad = ['backend', 'fluid'];

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/be_users.csv');
    }

    #[Test]
    public function aBlockedRequestIsCountedThroughTheServicesOfTheContainer(): void
    {
        self::assertInstanceOf(RecordingDecisionReporter::class, $this->get(DecisionReporterInterface::class));
        $reason = null;
        try {
            $this->get(RequestFactory::class)->request('http://127.0.0.1:9/private?token=must-not-be-stored');
        } catch (Throwable $exception) {
            self::assertInstanceOf(OutboundPolicyExceptionInterface::class, $exception);
            $reason = $exception->reasonCode();
        }
        self::assertNotNull($reason, 'the request to a loopback address is blocked');
        $recorder = $this->get(DecisionRecorder::class);
        self::assertSame(1, $recorder->metrics()['buffered']);
        $recorder->flush();
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $recorder->metrics());

        $rows = $this->getConnectionPool()->getConnectionForTable(self::TABLE)->select(['*'], self::TABLE)->fetchAllAssociative();
        self::assertCount(1, $rows);
        $row = $rows[0];
        self::assertSame(['deny', $reason, 'http', 9, 1], [$row['decision'], $row['reason_code'], $row['scheme'], (int) $row['port'], (int) $row['hits']]);
        // The request was started by this file, which belongs to the package of this extension.
        self::assertSame('nr_http_guard', $row['caller']);
        self::assertStringNotContainsString('must-not-be-stored', json_encode($row, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('private', (string) $row['host']);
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
        foreach (['system_httpguard', 'system_httpguard.extensions', 'system_httpguard.destinations', 'system_httpguard.denials', 'system_httpguard.profiles', 'system_httpguard.export'] as $name) {
            self::assertTrue($router->hasRoute($name), $name);
            $route = $router->getRoute($name);
            self::assertNotSame('public', $route->getOption('access'), $name . ' needs a session and a route token');
            self::assertSame('system_httpguard', $route->getOption('module')?->getIdentifier(), $name);
        }
    }

    #[Test]
    public function anEditorIsRefusedByEveryActionEvenWithAValidRouteToken(): void
    {
        $this->setUpBackendUser(1);
        $requests = [];
        foreach (['overview' => 'system_httpguard', 'extensions' => 'system_httpguard.extensions', 'destinations' => 'system_httpguard.destinations', 'denials' => 'system_httpguard.denials', 'profiles' => 'system_httpguard.profiles', 'export' => 'system_httpguard.export'] as $action => $route) {
            $requests[$action] = $this->request($route, ['view' => 'extensions']);
        }
        $this->setUpBackendUser(2);
        $controller = $this->get(ControlCenterController::class);
        foreach ($requests as $action => $request) {
            $response = $controller->{$action . 'Action'}($request);
            self::assertSame(403, $response->getStatusCode(), $action);
            self::assertSame('This module is available to administrators only.', (string) $response->getBody(), $action);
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
        foreach (['system_httpguard' => 'Guard state', 'system_httpguard.extensions' => 'Extensions', 'system_httpguard.destinations' => 'Destinations', 'system_httpguard.denials' => 'Denials', 'system_httpguard.profiles' => 'Endpoint profiles'] as $route => $heading) {
            $response = $this->dispatch($route, ['period' => '7d']);
            self::assertSame(200, $response->getStatusCode(), $route);
            self::assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'), $route);
            $html          = (string) $response->getBody();
            $pages[$route] = $html;
            self::assertStringContainsString($heading, $html, $route);
            self::assertStringContainsString('control-center.css', $html, $route);
            self::assertStringContainsString('class="hg"', $html, $route);
            // Nothing recorded becomes markup, and no Fluid tag or variable is left unrendered.
            foreach (['<b>bold</b>', '<img src=x', '<script>alert(2)', '<i>p</i>', '<u>c</u>', '<f:', '{ui.', '{table.', '{cell.', '{column.', '<html xmlns'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $html, $route . ': ' . $forbidden);
            }
        }
        self::assertStringContainsString('<svg', $pages['system_httpguard']);
        // The list is sorted by risk, highest first: exactly that column says so, and it links to the reverse order.
        self::assertSame(1, substr_count($pages['system_httpguard.extensions'], 'aria-sort="descending"'));
        self::assertSame(0, substr_count($pages['system_httpguard.extensions'], 'aria-sort="ascending"'));
        self::assertMatchesRegularExpression('~<th scope="col" aria-sort="descending"[^>]*>\s*<a href="[^"]*direction=asc[^"]*"~', $pages['system_httpguard.extensions']);
        self::assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $pages['system_httpguard.extensions']);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $pages['system_httpguard.destinations']);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;alert(2)&lt;/script&gt;', $pages['system_httpguard.denials']);
        self::assertStringContainsString('intranet.example', $pages['system_httpguard.destinations']);
        self::assertStringContainsString('address_forbidden', $pages['system_httpguard.denials']);
    }

    #[Test]
    public function theFilterFormPostsToTheListAndTheExportSendsFormulaSafeCsv(): void
    {
        $this->setUpBackendUser(1);
        $hour       = time() - time() % 3600;
        $connection = $this->getConnectionPool()->getConnectionForTable(self::TABLE);
        foreach ([['news', 'api.example', 'allow', '', 5], ['=HYPERLINK("http://evil.example","x")', '@SUM(1+1)', 'deny', 'endpoint_mismatch', 1]] as $index => [$caller, $host, $decision, $reason, $hits]) {
            $connection->insert(self::TABLE, ['bucket' => $hour, 'key_hash' => hash('sha256', (string) $index), 'caller' => $caller, 'host' => $host, 'host_mode' => 'plain', 'scheme' => 'https', 'port' => 443, 'guard_mode' => 'enforce', 'decision' => $decision, 'reason_code' => $reason, 'profile_id' => '', 'address_class' => 'public', 'hits' => $hits, 'first_seen' => $hour, 'last_seen' => $hour]);
        }
        $filtered = (string) $this->dispatch('system_httpguard.extensions', ['period' => '24h'], ['search' => 'news'])->getBody();
        self::assertStringContainsString('news', $filtered);
        self::assertStringNotContainsString('HYPERLINK', $filtered);
        self::assertMatchesRegularExpression('/<form[^>]+method="post"/i', $filtered);

        $response = $this->dispatch('system_httpguard.export', ['view' => 'extensions', 'period' => '24h']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/csv; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="http-guard-extensions-24h.csv"', $response->getHeaderLine('Content-Disposition'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $lines = explode("\r\n", trim((string) $response->getBody()));
        self::assertSame(['caller', 'kind', 'title', 'endpoint_profiles', 'risk_level', 'risk_score'], array_slice(str_getcsv($lines[0], ',', '"', ''), 0, 6));
        self::assertCount(3, $lines);
        $cells = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), array_slice($lines, 1));
        $first = array_column($cells, 0);
        sort($first);
        self::assertSame(["'=HYPERLINK(\"http://evil.example\",\"x\")", 'news'], $first);

        $destinations = (string) $this->dispatch('system_httpguard.export', ['view' => 'destinations', 'period' => '24h'])->getBody();
        // The destination is exported with the form it was recorded in, which also keeps the cell from starting a formula.
        self::assertStringContainsString('"plain:@SUM(1+1)","plain"', $destinations);
        self::assertSame(400, $this->dispatch('system_httpguard.export', ['view' => 'overview'])->getStatusCode());
    }

    #[Test]
    public function aGermanAdministratorReadsGermanTextsAndAnEmptyStoreIsExplained(): void
    {
        $this->setUpBackendUser(3);
        $overview = (string) $this->dispatch('system_httpguard')->getBody();
        self::assertStringContainsString('Zustand des Guards', $overview);
        self::assertStringContainsString('Übersicht', $overview);
        self::assertStringNotContainsString('Guard state', $overview);
        $extensions = (string) $this->dispatch('system_httpguard.extensions')->getBody();
        self::assertStringContainsString('In diesem Zeitraum wurde keine Entscheidung aufgezeichnet.', $extensions);
        self::assertStringContainsString('Endpoint-Profile', $extensions);
    }

    /**
     * @param array<string,string> $query
     * @param array<string,string> $body
     */
    private function dispatch(string $route, array $query = [], array $body = []): ResponseInterface
    {
        $response = $this->get(RouteDispatcher::class)->dispatch($this->request($route, $query, $body));
        $target   = getenv('HTTP_GUARD_RENDER_DIR');
        if (is_string($target) && $target !== '' && is_dir($target) && str_contains($response->getHeaderLine('Content-Type'), 'text/html')) {
            $user = $GLOBALS['BE_USER'] instanceof BackendUserAuthentication ? (string) ($GLOBALS['BE_USER']->user['username'] ?? '') : '';
            file_put_contents($target . '/' . $route . '-' . $user . ($body === [] ? '' : '-filtered') . '.html', (string) $response->getBody());
        }

        return $response;
    }

    /**
     * A backend request as the backend middlewares hand it to the dispatcher, with the token
     * the backend puts into every module link of the current user.
     *
     * @param array<string,string> $query
     * @param array<string,string> $body
     */
    private function request(string $route, array $query = [], array $body = [], ?string $method = null): ServerRequestInterface
    {
        $user = $GLOBALS['BE_USER'];
        self::assertInstanceOf(BackendUserAuthentication::class, $user);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($user);
        $uri             = $this->get(UriBuilder::class)->buildUriFromRoute($route, $query);
        parse_str($uri->getQuery(), $parameters);
        $method ??= $body === [] ? 'GET' : 'POST';
        $server = [
            'HTTP_HOST'       => 'typo3-testing.local',
            'SERVER_NAME'     => 'typo3-testing.local',
            'HTTPS'           => 'on',
            'SERVER_PORT'     => '443',
            'REMOTE_ADDR'     => '127.0.0.1',
            'SCRIPT_NAME'     => '/index.php',
            'SCRIPT_FILENAME' => $this->instancePath . '/index.php',
            'DOCUMENT_ROOT'   => $this->instancePath,
            'QUERY_STRING'    => $uri->getQuery(),
            'REQUEST_URI'     => $uri->getPath() . '?' . $uri->getQuery(),
            'REQUEST_METHOD'  => $method,
        ];
        $request = new ServerRequest('https://typo3-testing.local' . $uri->getPath() . '?' . $uri->getQuery(), $method, null, [], $server);
        $request = $request
            ->withAttribute('normalizedParams', new NormalizedParams($server, (array) ($GLOBALS['TYPO3_CONF_VARS']['SYS'] ?? []), $this->instancePath . '/index.php', $this->instancePath . '/'))
            ->withQueryParams($parameters)
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
        // The router of the backend finds the route from the address, as for a real request.
        $result = $this->get(Router::class)->matchResult($request);
        self::assertSame($route, $result->getRoute()->getOption('_identifier'));
        $request = $request
            ->withAttribute('route', $result->getRoute())
            ->withAttribute('routing', $result)
            ->withAttribute('module', $this->get(ModuleProvider::class)->getModule('system_httpguard', $user));
        if ($body !== []) {
            $request = $request->withParsedBody($body);
        }
        $GLOBALS['TYPO3_REQUEST'] = $request;

        return $request;
    }
}
