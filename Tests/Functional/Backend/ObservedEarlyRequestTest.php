<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Backend;

use GuzzleHttp\Exception\ConnectException;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use Netresearch\NrHttpGuard\Tests\Functional\Core\CallersInTheLog;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LogLevel;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Log\Processor\IntrospectionProcessor;
use TYPO3\CMS\Core\Log\Writer\FileWriter;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/** Before the switch to enforce mode, administrators have to find the requests that would stop TYPO3 then. */
final class ObservedEarlyRequestTest extends FunctionalTestCase
{
    use CallersInTheLog;

    private const LOG = 'typo3temp/var/log/early.log';

    private const TABLE = 'tx_nrhttpguard_decision_stat';

    protected array $coreExtensionsToLoad = ['backend', 'fluid'];

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard', 'typo3conf/ext/nr_http_guard/Tests/Functional/Core/Fixtures/Extensions/early_client'];

    protected array $configurationToUseInTestInstance = [
        'EXTCONF'    => ['nr_http_guard' => ['mode' => 'observe']],
        'EXTENSIONS' => ['nr_http_guard' => ['statisticsEnabled' => '1']],
        'LOG'        => ['Netresearch' => ['HttpGuard' => [
            'writerConfiguration'    => [LogLevel::WARNING => [FileWriter::class => ['logFile' => self::LOG]]],
            'processorConfiguration' => [LogLevel::WARNING => [IntrospectionProcessor::class => ['appendFullBackTrace' => true]]],
        ]]],
    ];

    /** The control center cannot name these requests, so the manual points to the log and its command to the file. */
    #[Test]
    public function onlyTheLogShowsARequestWhileTypo3Starts(): void
    {
        foreach (self::events(self::LOG) as $event) {
            self::assertSame(['would_deny', PolicyException::CONFIGURATION_INVALID], [$event['decision'] ?? null, $event['reasonCode'] ?? null]);
            foreach (self::callers($event) as $page => $file) {
                self::assertSame(dirname(__DIR__) . '/Core/Fixtures/Extensions/early_client/ext_localconf.php', $file, $page);
            }
        }

        // A later violation is counted, so the missing rows are not those of a recording that does not work.
        try {
            $this->get(RequestFactory::class)->request('http://127.0.0.1:9/');
            self::fail('Something listens on the port that no service may use.');
        } catch (ConnectException) {
            $this->get(DecisionRecorder::class)->flush();
        }
        self::assertSame(
            [['decision' => 'would_deny', 'reason_code' => PolicyException::ADDRESS_FORBIDDEN]],
            $this->getConnectionPool()->getConnectionForTable(self::TABLE)->select(['decision', 'reason_code'], self::TABLE)->fetchAllAssociative(),
        );
    }
}
