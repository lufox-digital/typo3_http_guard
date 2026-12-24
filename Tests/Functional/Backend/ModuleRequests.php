<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Http\RouteDispatcher;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;

/** Requests to the module as the backend sends them, for tests in a booted TYPO3. */
trait ModuleRequests
{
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
