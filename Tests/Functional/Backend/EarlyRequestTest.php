<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Tests\Functional\Backend;

use Lufox\HttpGuard\OutboundPolicyExceptionInterface;
use Lufox\HttpGuard\PolicyException;
use Lufox\LfHttpGuard\Statistics\DecisionRecorder;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * TYPO3 refuses a database connection while the ext_localconf.php files are loaded. The guard
 * must not need one there: every page would fail as soon as another extension creates a client.
 */
final class EarlyRequestTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['backend', 'fluid'];

    protected array $testExtensionsToLoad = ['lufox/lf-http-guard', 'typo3conf/ext/lf_http_guard/Tests/Functional/Backend/Fixtures/Extensions/early_request'];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => ['lf_http_guard' => ['statisticsEnabled' => '1']],
    ];

    /** The module does not name early requests as a cause of configuration_invalid, because the statistics never count one. */
    #[Test]
    public function typo3StartsWithAnExtensionThatCreatesAClientInItsConfigurationFile(): void
    {
        $settings = $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['early_request'] ?? null;
        self::assertIsArray($settings);
        $factory = $settings['factory'];
        self::assertIsString($factory);
        self::assertTrue(is_a($factory, RequestFactory::class, true));
        self::assertSame(PolicyException::CONFIGURATION_INVALID, $settings['reason']);

        // The same services count the decisions as soon as the database is available.
        self::assertSame([PolicyException::ADDRESS_FORBIDDEN], $this->countedReasons($this->get(RequestFactory::class)));
    }

    /** The module names this cause instead. */
    #[Test]
    public function aRequestFactoryWithAClientFactoryOfAnotherClassIsRefusedAndCounted(): void
    {
        $factory = GeneralUtility::makeInstance(RequestFactory::class, $this->createStub(GuzzleClientFactory::class));

        self::assertSame([PolicyException::CONFIGURATION_INVALID], $this->countedReasons($factory));
    }

    /** @return list<mixed> the reason codes in the database after a request that has to be refused */
    private function countedReasons(RequestFactory $factory): array
    {
        try {
            $factory->request('http://127.0.0.1:9/');
            self::fail('The request to a loopback address was sent.');
        } catch (OutboundPolicyExceptionInterface) {
            $recorder = $this->get(DecisionRecorder::class);
            self::assertSame(1, $recorder->metrics()['buffered']);
            $recorder->flush();
            self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $recorder->metrics());
        }

        return $this->getConnectionPool()->getConnectionForTable('tx_lfhttpguard_decision_stat')
            ->select(['reason_code'], 'tx_lfhttpguard_decision_stat')->fetchFirstColumn();
    }
}
