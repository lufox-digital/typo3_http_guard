<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Backend;

use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/** Nobody switched the statistics on: a new installation records nothing and the module says so. */
final class RecordingByDefaultTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['backend', 'fluid'];

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard'];

    #[Test]
    public function anInstallationRecordsNothingUntilAnAdministratorSwitchesItOn(): void
    {
        self::assertFalse($this->get(StatisticsConfiguration::class)->settings()->enabled);
        try {
            $this->get(RequestFactory::class)->request('http://127.0.0.1:9/');
            self::fail('The request to a loopback address was sent.');
        } catch (OutboundPolicyExceptionInterface) {
            // The guard works without the statistics.
        }
        $recorder = $this->get(DecisionRecorder::class);
        self::assertSame(0, $recorder->metrics()['buffered']);
        $recorder->flush();
        self::assertSame(0, $this->getConnectionPool()->getConnectionForTable('tx_nrhttpguard_decision_stat')->count('*', 'tx_nrhttpguard_decision_stat', []));
        // What TYPO3 offers in its settings module and stores for a new installation is "off" too.
        $offered = $this->get(ExtensionConfiguration::class)->get('nr_http_guard');
        self::assertIsArray($offered);
        self::assertSame('0', $offered['statisticsEnabled']);
    }
}
