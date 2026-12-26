<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Core;

use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\EventListener\CacheFlushListener;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use TYPO3\CMS\Core\Cache\Event\CacheFlushEvent;
use TYPO3\CMS\Core\Core\Event\BootCompletedEvent;
use TYPO3\CMS\Core\Error\PageErrorHandler\PageContentErrorHandler;
use TYPO3\CMS\Core\EventDispatcher\ListenerProvider;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * What TYPO3 itself does with a request that the guard refuses. The Core knows its own exceptions
 * and those of Guzzle: a refusal of another kind would end the page that only wanted to show an
 * error page or to look for a new version.
 */
final class CoreRequestsTest extends FunctionalTestCase
{
    use RefusedRequests;

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard'];

    #[Test]
    public function aMissingPageKeepsItsStatusWhenItsErrorPageIsRefused(): void
    {
        $handler  = new PageContentErrorHandler(404, ['errorContentSource' => self::REFUSED]);
        $response = $handler->handlePageError(new ServerRequest('https://www.example.org/missing'), 'Page not found');

        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('the error page itself is not accessible', (string) $response->getBody());
    }

    #[Test]
    public function getUrlAnswersFalse(): void
    {
        self::assertFalse(GeneralUtility::getUrl(self::REFUSED));
    }

    /**
     * The manual warns about this limit. If the test fails, TYPO3 sends such an address through its RequestFactory:
     * then the warning has to go.
     */
    #[Test]
    public function getUrlLeavesASchemeInUpperCaseToPhp(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $url     = '127.0.0.1:' . explode(':', (string) stream_socket_get_name($server, false))[1] . '/';
        $timeout = ini_set('default_socket_timeout', '1');
        try {
            foreach (['http://' => false, 'HTTP://' => true] as $scheme => $reached) {
                // PHP connects and waits for an answer that never comes.
                @GeneralUtility::getUrl($scheme . $url);
                $connection = @stream_socket_accept($server, 0);
                self::assertSame($reached, is_resource($connection), $scheme);
            }
        } finally {
            ini_set('default_socket_timeout', (string) $timeout);
            fclose($server);
        }
    }

    /** Extensions such as crawler and powermail pass the argument that the class of the Core expects. */
    #[Test]
    public function aFactoryThatAnExtensionCreatesWithTheArgumentOfTheCoreIsGuarded(): void
    {
        $factory = GeneralUtility::makeInstance(RequestFactory::class, GeneralUtility::makeInstance(GuzzleClientFactory::class));

        self::assertSame(PolicyException::ADDRESS_FORBIDDEN, self::refusal(static fn () => $factory->request(self::REFUSED)));
    }

    #[Test]
    public function theClientsThatTheCoreOffersAreGuarded(): void
    {
        $request = new \GuzzleHttp\Psr7\Request('GET', self::REFUSED);

        self::assertSame(PolicyException::ADDRESS_FORBIDDEN, self::refusal(fn () => $this->get(ClientInterface::class)->sendRequest($request)));
        self::assertSame(PolicyException::ADDRESS_FORBIDDEN, self::refusal(fn () => $this->get(GuzzleClientFactory::class)->getClient()->send($request)));
    }

    /** The scheduler task that updates the language packs announces the end of the boot once more. */
    #[Test]
    public function aSecondEndOfTheBootInOneProcessKeepsTheGuard(): void
    {
        $handlers = $this->handlers();
        $this->get(EventDispatcherInterface::class)->dispatch(new BootCompletedEvent(true));

        self::assertSame($handlers, $this->handlers());
        self::assertSame(PolicyException::ADDRESS_FORBIDDEN, self::refusal(fn () => $this->get(RequestFactory::class)->request(self::REFUSED)));
    }

    #[Test]
    public function aRequestIsRefusedWhenAnExtensionHasReplacedTheHandlers(): void
    {
        self::assertCount(2, $this->handlers());
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] = [];

        self::assertSame(PolicyException::CONFIGURATION_INVALID, self::refusal(fn () => $this->get(RequestFactory::class)->request(self::REFUSED)));
    }

    /** Otherwise a deployment goes on although the site answers every request with an error. */
    #[Test]
    public function aCacheFlushReachesTheListenerThatNamesTheReason(): void
    {
        $listeners = $this->get(ListenerProvider::class)->getAllListenerDefinitions()[CacheFlushEvent::class] ?? [];

        self::assertContains(CacheFlushListener::class, array_column($listeners, 'service'));
    }

    /** @return list<int|string> the names under which the handlers are registered, in their order */
    private function handlers(): array
    {
        $handlers = $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'];
        self::assertIsArray($handlers);

        return array_keys($handlers);
    }
}
