<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Backend;

use Netresearch\HttpGuard\ConnectionClientFactoryInterface;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/** A connection that is not HTTP, from the service that an extension uses to the page of the module. */
final class ConnectionProfileTest extends FunctionalTestCase
{
    use ModuleRequests;

    private const TABLE = 'tx_nrhttpguard_decision_stat';

    protected array $coreExtensionsToLoad = ['backend', 'fluid'];

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard'];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => ['nr_http_guard' => ['statisticsEnabled' => '1']],
        'EXTCONF'    => [
            'nr_http_guard' => [
                'logging'     => ['hostMode' => 'plain'],
                'resolver'    => ['staticHosts' => ['queue.test' => ['127.0.0.1']]],
                'connections' => [
                    'queue' => [
                        'target'        => 'tcp://queue.test:1',
                        'allowedCidrs'  => ['127.0.0.1/32'],
                        'allowLoopback' => true,
                        'purpose'       => 'Synthetic fixture',
                        'owner'         => 'Test maintainers',
                        'reviewAfter'   => '2026-01-01',
                    ],
                ],
            ],
        ],
    ];

    #[Test]
    public function aConnectionIsCountedAndShownWithItsProfile(): void
    {
        $category = null;
        try {
            $this->get(ConnectionClientFactoryInterface::class)->openSocket('queue', 2000);
        } catch (OutboundConnectionException $exception) {
            $category = $exception->category();
        }
        self::assertSame('connect_failed', $category, 'the policy permits the connection, and nothing listens on port 1');
        $this->get(DecisionRecorder::class)->flush();
        $rows = $this->getConnectionPool()->getConnectionForTable(self::TABLE)->select(['*'], self::TABLE)->fetchAllAssociative();
        self::assertCount(1, $rows);
        self::assertSame(
            ['allow', 'queue', 'tcp', 'queue.test', 1, 1],
            [$rows[0]['decision'], $rows[0]['profile_id'], $rows[0]['scheme'], $rows[0]['host'], (int) $rows[0]['port'], (int) $rows[0]['hits']],
        );

        $this->importCSVDataSet(__DIR__ . '/Fixtures/be_users.csv');
        $this->setUpBackendUser(1);
        self::assertStringContainsString('Profiles whose review is overdue: queue', (string) $this->dispatch('system_httpguard')->getBody());
        self::assertStringContainsString('Requests without encryption (http://, ftp://, tcp://)', (string) $this->dispatch('system_httpguard.extensions')->getBody());
        $profiles = (string) $this->dispatch('system_httpguard.profiles')->getBody();
        foreach (['tcp://queue.test:1', 'Connection profile, listed under connections', 'http-guard:connection-check queue', 'Connection profiles in the manual'] as $text) {
            self::assertStringContainsString($text, $profiles);
        }
        self::assertStringContainsString('tcp://queue.test:1', (string) $this->dispatch('system_httpguard.destinations')->getBody());
        self::assertStringContainsString('"queue","connection","yes","review_overdue","tcp://queue.test:1"', (string) $this->dispatch('system_httpguard.export', ['view' => 'profiles'])->getBody());
    }
}
