<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Backend;

use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * TYPO3 refuses a database connection while the ext_localconf.php files are loaded. The guard
 * must not need one there: every page would fail as soon as another extension creates a client.
 */
final class EarlyRequestTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['backend', 'fluid'];

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard', 'typo3conf/ext/nr_http_guard/Tests/Functional/Backend/Fixtures/Extensions/early_request'];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => ['nr_http_guard' => ['statisticsEnabled' => '1']],
    ];

    #[Test]
    public function typo3StartsWithAnExtensionThatCreatesAClientInItsConfigurationFile(): void
    {
        $settings = $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['early_request'] ?? null;
        self::assertIsArray($settings);
        $factory = $settings['factory'];
        self::assertIsString($factory);
        self::assertTrue(is_a($factory, RequestFactory::class, true));

        // The same services count the decisions as soon as the database is available.
        try {
            $this->get(RequestFactory::class)->request('http://127.0.0.1:9/');
            self::fail('The request to a loopback address was sent.');
        } catch (OutboundPolicyExceptionInterface) {
            $recorder = $this->get(DecisionRecorder::class);
            self::assertSame(1, $recorder->metrics()['buffered']);
            $recorder->flush();
            self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $recorder->metrics());
        }
        self::assertSame(1, $this->getConnectionPool()->getConnectionForTable('tx_nrhttpguard_decision_stat')->count('*', 'tx_nrhttpguard_decision_stat', []));
    }
}
