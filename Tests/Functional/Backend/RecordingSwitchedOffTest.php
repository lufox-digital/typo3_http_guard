<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Tests\Functional\Backend;

use Lufox\HttpGuard\OutboundPolicyExceptionInterface;
use Lufox\LfHttpGuard\Statistics\DecisionRecorder;
use Lufox\LfHttpGuard\Statistics\StatisticsConfiguration;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The extension settings are read where TYPO3 keeps them, not through its API (see
 * StatisticsConfiguration). If TYPO3 ever keeps them elsewhere, the settings of the site would
 * have no effect. This test would notice it.
 */
final class RecordingSwitchedOffTest extends FunctionalTestCase
{
    use ModuleRequests;

    protected array $coreExtensionsToLoad = ['backend', 'fluid'];

    protected array $testExtensionsToLoad = ['lufox/lf-http-guard'];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => ['lf_http_guard' => ['statisticsEnabled' => '0', 'statisticsRetentionDays' => '7']],
    ];

    #[Test]
    public function aSiteThatSwitchedTheStatisticsOffRecordsNothing(): void
    {
        $api      = $this->get(ExtensionConfiguration::class)->get('lf_http_guard');
        $settings = $this->get(StatisticsConfiguration::class)->settings();
        self::assertIsArray($api);
        self::assertSame(['0', '7'], [$api['statisticsEnabled'], $api['statisticsRetentionDays']]);
        self::assertSame([false, 7], [$settings->enabled, $settings->retentionDays]);

        try {
            $this->get(RequestFactory::class)->request('http://127.0.0.1:9/');
            self::fail('The request to a loopback address was sent.');
        } catch (OutboundPolicyExceptionInterface) {
            // The guard works without the statistics.
        }
        $recorder = $this->get(DecisionRecorder::class);
        self::assertSame(0, $recorder->metrics()['buffered']);
        $recorder->flush();
        self::assertSame(0, $this->getConnectionPool()->getConnectionForTable('tx_lfhttpguard_decision_stat')->count('*', 'tx_lfhttpguard_decision_stat', []));
    }

    /** Recording is off by default, so this is what most administrators see first. */
    #[Test]
    public function theOverviewNamesTheStateOfTheGuardBeforeTheMissingRecording(): void
    {
        $this->importCSVDataSet(__DIR__ . '/Fixtures/be_users.csv');
        $this->setUpBackendUser(1);
        $overview = (string) $this->dispatch('system_httpguard')->getBody();
        $state    = strpos($overview, 'Enforce mode: the guard blocks violations');
        $notice   = strpos($overview, 'Recording is switched off');
        self::assertIsInt($state);
        self::assertIsInt($notice);
        self::assertLessThan($notice, $state);
        self::assertStringContainsString('Recording is switched off', (string) $this->dispatch('system_httpguard.violations')->getBody());
    }
}
