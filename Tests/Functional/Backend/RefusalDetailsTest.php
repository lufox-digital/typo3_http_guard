<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Backend;

use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use Netresearch\NrHttpGuard\Tests\Functional\Backend\Fixtures\RedirectingServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/** The module names the server and the cause of a refusal that the address of the request does not explain. */
final class RefusalDetailsTest extends FunctionalTestCase
{
    use ModuleRequests;

    protected array $coreExtensionsToLoad = ['backend', 'fluid'];

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard'];

    protected array $configurationToUseInTestInstance = [
        'EXTCONF'    => ['nr_http_guard' => ['logging' => ['hostMode' => 'plain']]],
        'EXTENSIONS' => ['nr_http_guard' => ['statisticsEnabled' => '1']],
        'HTTP'       => ['handler' => ['network' => RedirectingServer::class . '::handler']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/be_users.csv');
    }

    #[Test]
    public function aRefusedRedirectStandsWithTheServerThatSentIt(): void
    {
        try {
            $this->get(RequestFactory::class)->request('https://news.example/feed');
            self::fail('The redirect to another host was followed.');
        } catch (OutboundPolicyExceptionInterface $exception) {
            self::assertSame(PolicyException::REDIRECT_FORBIDDEN, $exception->reasonCode());
        }
        $this->get(DecisionRecorder::class)->flush();
        $this->setUpBackendUser(1);

        self::assertStringContainsString('<code class="hg-name">https://news<wbr>.example</code>', (string) $this->dispatch('system_httpguard.violations')->getBody());
    }

    /**
     * The page of an administrator can show what a command does not find: a handler that only web requests add.
     *
     * @param list<string> $texts
     */
    #[DataProvider('administrators')]
    #[Test]
    public function aHandlerThatWasAddedAfterTheStartOfTypo3IsNamed(int $user, array $texts): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['vendor/logger'] = static fn (callable $next): callable => $next;
        $this->setUpBackendUser($user);
        $page = html_entity_decode((string) $this->dispatch('system_httpguard')->getBody(), ENT_QUOTES | ENT_HTML5);
        foreach ($texts as $text) {
            self::assertStringContainsString($text, $page);
        }
    }

    /** @return iterable<string,array{int,list<string>}> */
    public static function administrators(): iterable
    {
        $cause = " <span lang=\"en\">\$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['vendor/logger'] comes after the last handler of HTTP Guard.";
        yield 'English' => [1, ['HTTP Guard is not set up correctly', 'The check reports:' . $cause]];
        yield 'German' => [3, ['HTTP Guard ist nicht korrekt eingerichtet', 'Die Prüfung meldet auf Englisch:' . $cause]];
    }
}
