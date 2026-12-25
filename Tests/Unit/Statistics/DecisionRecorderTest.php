<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Statistics\CallerResolver;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use Netresearch\NrHttpGuard\Statistics\FlushStatisticsListener;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use Netresearch\NrHttpGuard\Tests\Fixtures\PackageStubs;
use Netresearch\NrHttpGuard\Tests\Fixtures\RecorderHarness;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DecisionRecorderTest extends TestCase
{
    use PackageStubs;

    private ?AdapterRuntimeFixture $fixture = null;
    private ?RecorderHarness $harness       = null;

    protected function tearDown(): void
    {
        $this->harness?->close();
        $this->fixture?->restore();
        $this->harness = null;
        $this->fixture = null;
    }

    public function testEveryHarnessIsUndoneBeforeTheNextOneAndAfterTheTest(): void
    {
        $globals = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $proxies = self::proxyVariables();
        $this->harness(['logging' => ['hostMode' => 'hash']], encryptionKey: '');
        $this->harness();
        $this->tearDown();
        self::assertSame($globals, $GLOBALS['TYPO3_CONF_VARS'] ?? null);
        self::assertSame($proxies, self::proxyVariables());
    }

    public function testDecisionsAreBufferedAndStoredOnceWhenTheProcessEnds(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->record(RecorderHarness::event(time: '2026-10-09T12:59:59.000+00:00'));
        $harness->recorder->record(RecorderHarness::event('deny', 'erp.test', 'address_forbidden', addressClass: 'private_ipv4'));
        self::assertSame([], $harness->rows(), 'nothing is written while the request runs');
        self::assertSame(0, $harness->database->queryBuilders);
        self::assertCount(1, $harness->scheduled, 'one shutdown hook, however many decisions');
        self::assertSame(['buffered' => 2, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());

        $harness->shutdown();
        $rows = $harness->rows();
        self::assertCount(2, $rows);
        self::assertEquals(
            [
                'bucket'        => 1791547200,
                'caller'        => 'nr_http_guard',
                'host'          => 'api.example',
                'host_mode'     => 'plain',
                'scheme'        => 'https',
                'port'          => 443,
                'guard_mode'    => 'enforce',
                'decision'      => 'allow',
                'reason_code'   => '',
                'profile_id'    => '',
                'address_class' => 'ordinary_global_unicast',
                'hits'          => 2,
                'first_seen'    => 1791547210,
                'last_seen'     => 1791550799,
            ],
            array_diff_key($rows[0], ['key_hash' => true]),
        );
        self::assertSame(['erp.test', 'deny', 'address_forbidden', 'private_ipv4', 1], [$rows[1]['host'], $rows[1]['decision'], $rows[1]['reason_code'], $rows[1]['address_class'], (int) $rows[1]['hits']]);
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());

        // A second shutdown run, or a flush without new decisions, writes nothing.
        $queries = $harness->database->queryBuilders;
        $harness->shutdown();
        $harness->recorder->flush();
        self::assertSame($queries, $harness->database->queryBuilders);
        self::assertCount(1, $harness->scheduled);
    }

    public function testEveryDimensionIsReducedToItsKnownValues(): void
    {
        $harness = $this->harness(['endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]]);
        $harness->recorder->record(new DecisionEvent(1, 'not a time', 'surprise', 'approve', 'made_up_reason', 'erp', 'r', "class\nwith break", 'gopher', 70000, 'dns', 'x', "evil.example\r\nInjected: 1"));
        $harness->recorder->record(new DecisionEvent(1, '2026-10-09T12:00:10.000+00:00', 'observe', 'would_deny', 'endpoint_mismatch', 'unknown-profile', 'r', null, null, null, 'none', 'x', null));
        $harness->recorder->record(new DecisionEvent(1, '2026-10-09T12:00:10.000+00:00', 'observe', 'unverifiable', null, 'erp', 'r', 'mixed', 'http', 0, 'none', 'x', 'ERP.test.'));
        $harness->shutdown();
        $rows = array_map(static fn (array $row): array => array_diff_key($row, ['key_hash' => true, 'bucket' => true, 'first_seen' => true, 'last_seen' => true, 'hits' => true, 'caller' => true]), $harness->rows());
        self::assertEqualsCanonicalizing(
            [
                ['host' => '', 'host_mode' => 'none', 'scheme' => '', 'port' => 0, 'guard_mode' => 'enforce', 'decision' => 'unverifiable', 'reason_code' => 'configuration_invalid', 'profile_id' => 'erp', 'address_class' => ''],
                ['host' => '', 'host_mode' => 'none', 'scheme' => '', 'port' => 0, 'guard_mode' => 'observe', 'decision' => 'would_deny', 'reason_code' => 'endpoint_mismatch', 'profile_id' => '', 'address_class' => ''],
                ['host' => 'erp.test', 'host_mode' => 'plain', 'scheme' => 'http', 'port' => 0, 'guard_mode' => 'observe', 'decision' => 'unverifiable', 'reason_code' => '', 'profile_id' => 'erp', 'address_class' => 'mixed'],
            ],
            $rows,
        );
        // The unparsable time falls back to the recorder clock.
        self::assertContains($harness->now - $harness->now % 3600, array_map(static fn (array $row): int => (int) $row['bucket'], $harness->rows()));
    }

    public function testHashModeStoresOnlyAKeyedIdentifier(): void
    {
        $harness = $this->harness(['logging' => ['hostMode' => 'hash']], new StatisticsSettings(enabled: true, deriveDestinationKey: true), encryptionKey: 'installation secret');
        $harness->recorder->record(RecorderHarness::event(host: 'Secret-Partner.example'));
        $harness->shutdown();
        $row = $harness->rows()[0];
        self::assertSame('hmac', $row['host_mode']);
        self::assertSame($harness->destinations->identify('secret-partner.example')[0], $row['host']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', (string) $row['host']);
        self::assertStringNotContainsStringIgnoringCase('partner', json_encode($harness->rows(), JSON_THROW_ON_ERROR));
    }

    public function testHashModeWithoutAConfiguredKeyStoresNoDestinationUnlessAKeyIsDerivedOnRequest(): void
    {
        // The default: the decision log keeps no destination here, so the statistics keep none either.
        $harness = $this->harness(['logging' => ['hostMode' => 'hash']], encryptionKey: 'installation secret');
        $harness->recorder->record(RecorderHarness::event(host: 'secret-partner.example'));
        $harness->shutdown();
        self::assertSame(['', 'none', 443], [$harness->rows()[0]['host'], $harness->rows()[0]['host_mode'], (int) $harness->rows()[0]['port']]);
        $harness->close();
    }

    public function testHashModeWithoutAnyKeyAndDisabledDestinationsStoreNoDestination(): void
    {
        $harness = $this->harness(['logging' => ['hostMode' => 'hash']], new StatisticsSettings(enabled: true, deriveDestinationKey: true), encryptionKey: '');
        $harness->recorder->record(RecorderHarness::event(host: 'secret-partner.example'));
        $harness->shutdown();
        self::assertSame(['', 'none', 443], [$harness->rows()[0]['host'], $harness->rows()[0]['host_mode'], (int) $harness->rows()[0]['port']]);

        $harness = $this->harness(['logging' => ['hostMode' => 'plain']], new StatisticsSettings(enabled: true, recordDestinations: false));
        $harness->recorder->record(RecorderHarness::event(host: 'secret-partner.example'));
        $harness->shutdown();
        self::assertSame(['', 'none'], [$harness->rows()[0]['host'], $harness->rows()[0]['host_mode']]);
    }

    public function testDisabledStatisticsRecordNothing(): void
    {
        $harness = $this->harness([], new StatisticsSettings(enabled: false));
        $harness->recorder->record(RecorderHarness::event());
        $harness->shutdown();
        $harness->recorder->flush();
        self::assertSame([], $harness->rows());
        self::assertCount(1, $harness->scheduled, 'the hook is registered and finds nothing to do');
        self::assertSame(0, $harness->database->queryBuilders);
        self::assertSame([], $harness->logs);
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
    }

    public function testDestinationsBeyondTheKeyLimitAreFoldedAndFurtherKeysDropped(): void
    {
        $harness = $this->harness();
        for ($index = 0; $index < DecisionRecorder::MAX_KEYS + 25; ++$index) {
            $harness->recorder->record(RecorderHarness::event(host: 'host-' . $index . '.example', port: 1000 + $index));
        }
        self::assertSame(DecisionRecorder::MAX_KEYS + 1, $harness->recorder->metrics()['buffered']);
        // A known destination is still counted exactly after the limit was reached.
        $harness->recorder->record(RecorderHarness::event(host: 'host-0.example', port: 1000));
        self::assertSame(DecisionRecorder::MAX_KEYS + 1, $harness->recorder->metrics()['buffered']);
        // Folded counters differ only in bounded dimensions; twice the limit is the hard stop.
        for ($index = 0; $index < DecisionRecorder::MAX_KEYS + 10; ++$index) {
            $harness->recorder->record(RecorderHarness::event(host: 'x.example', addressClass: 'class-' . $index));
        }
        self::assertSame(['buffered' => 2 * DecisionRecorder::MAX_KEYS, 'dropped' => 11, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());

        $harness->shutdown();
        $rows   = $harness->rows();
        $folded = array_values(array_filter($rows, static fn (array $row): bool => $row['host_mode'] === 'folded' && $row['address_class'] === 'ordinary_global_unicast'));
        self::assertCount(2 * DecisionRecorder::MAX_KEYS, $rows);
        self::assertCount(1, $folded);
        self::assertSame(['', 0, 25], [$folded[0]['host'], (int) $folded[0]['port'], (int) $folded[0]['hits']]);
        self::assertSame(
            2,
            (int) array_values(array_filter($rows, static fn (array $row): bool => $row['host'] === 'host-0.example'))[0]['hits'],
        );
    }

    public function testAStorageFailurePausesRecordingForTheProcessAndNeverThrows(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->record(RecorderHarness::event('deny', 'erp.test', 'address_forbidden'));
        $harness->database->dropTable();
        $harness->shutdown();
        self::assertSame(['buffered' => 0, 'dropped' => 3, 'failures' => 1, 'paused' => true], $harness->recorder->metrics());
        self::assertCount(1, $harness->logs);
        self::assertSame('warning', $harness->logs[0]['level']);
        self::assertStringContainsString('recording is paused', $harness->logs[0]['message']);
        self::assertSame(['exception', 'code', 'decisions'], array_keys($harness->logs[0]['context']));
        self::assertSame(3, $harness->logs[0]['context']['decisions']);
        self::assertStringNotContainsString('api.example', json_encode($harness->logs, JSON_THROW_ON_ERROR));

        $queries = $harness->database->queryBuilders;
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->flush();
        $harness->shutdown();
        self::assertSame($queries, $harness->database->queryBuilders, 'a paused recorder does not touch the database again');
        self::assertSame(['buffered' => 0, 'dropped' => 3, 'failures' => 1, 'paused' => true], $harness->recorder->metrics());
        self::assertCount(1, $harness->logs);
    }

    public function testTheLoggerIsCreatedWithTheFirstMessage(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->flush();
        self::assertSame([], $harness->loggers, 'TYPO3 creates the log writers with the logger, and a writer may take an HTTP client before the guard is registered');
        $harness->recorder->record(RecorderHarness::event());
        $harness->database->dropTable();
        $harness->shutdown();
        self::assertSame([DecisionRecorder::class], $harness->loggers);
        self::assertCount(1, $harness->logs);
    }

    #[TestWith([true, false], 'a writer that fails')]
    #[TestWith([false, true], 'a writer that cannot be created')]
    public function testAFailingLogWriterDoesNotEscapeTheFlush(bool $writes, bool $starts): void
    {
        $harness                = $this->harness();
        $harness->logFailure    = $writes;
        $harness->loggerFailure = $starts;
        $harness->recorder->record(RecorderHarness::event());
        $harness->database->dropTable();
        $harness->shutdown();
        self::assertTrue($harness->recorder->metrics()['paused']);
        self::assertSame([], $harness->logs);
    }

    public function testALongRunningProcessStoresItsCountersAfterTheMaximumAge(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event());
        $harness->now += DecisionRecorder::MAX_AGE_SECONDS - 1;
        $harness->recorder->record(RecorderHarness::event());
        self::assertSame([], $harness->rows());
        ++$harness->now;
        $harness->recorder->record(RecorderHarness::event());
        self::assertSame(3, (int) $harness->rows()[0]['hits']);
        self::assertSame(0, $harness->recorder->metrics()['buffered']);
        // The age starts again with the next decision.
        $harness->now += 10;
        $harness->recorder->record(RecorderHarness::event());
        self::assertSame(3, (int) $harness->rows()[0]['hits']);
        $harness->shutdown();
        self::assertSame(4, (int) $harness->rows()[0]['hits']);
        self::assertCount(1, $harness->scheduled);
    }

    public function testAWorkerThatTakesNoFurtherDecisionStoresItsCountersBetweenTwoMessages(): void
    {
        $harness = $this->harness();
        $worker  = new FlushStatisticsListener($harness->recorder);
        $worker();
        $harness->recorder->record(RecorderHarness::event());
        $harness->now += DecisionRecorder::MAX_AGE_SECONDS - 1;
        $worker();
        self::assertSame([], $harness->rows());
        ++$harness->now;
        $worker();
        self::assertSame(1, (int) $harness->rows()[0]['hits']);
        self::assertSame(0, $harness->recorder->metrics()['buffered']);
    }

    public function testALongRunningProcessRecordsAgainSomeTimeAfterAStorageFailure(): void
    {
        $harness = $this->harness();
        $harness->database->renameTable(false);
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->flush();
        self::assertTrue($harness->recorder->metrics()['paused']);
        $harness->database->renameTable(true);

        $harness->now += DecisionRecorder::RETRY_SECONDS - 1;
        $harness->recorder->record(RecorderHarness::event());
        self::assertSame(['buffered' => 0, 'dropped' => 1, 'failures' => 1, 'paused' => true], $harness->recorder->metrics());
        ++$harness->now;
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->flush();
        self::assertSame(['buffered' => 0, 'dropped' => 1, 'failures' => 1, 'paused' => false], $harness->recorder->metrics());
        self::assertSame(1, (int) $harness->rows()[0]['hits']);
    }

    public function testAProcessThatIsEndingDoesNotTryAFailedStoreAgain(): void
    {
        $harness = $this->harness();
        $harness->database->dropTable();
        $harness->recorder->record(RecorderHarness::event());
        $harness->shutdown();
        $harness->now += DecisionRecorder::RETRY_SECONDS;
        $harness->recorder->record(RecorderHarness::event());
        self::assertSame(1, $harness->recorder->metrics()['failures']);
    }

    public function testTheFirstCounterOfAnHourAlsoRemovesSomeExpiredHours(): void
    {
        $harness = $this->harness([], new StatisticsSettings(enabled: true, retentionDays: 2));
        $hour    = $harness->now - $harness->now % 3600;
        $stored  = [];
        foreach (range(60, 48) as $hoursAgo) {
            $stored[] = Entries::entry(['bucket' => $hour - $hoursAgo * 3600]);
        }
        $harness->repository->add($stored, 1000);
        $oldest = static fn (): int => min(array_map(static fn (array $row): int => (int) $row['bucket'], $harness->rows()));

        // Twelve of these hours are older than two days. The first counter of an hour removes six.
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->flush();
        self::assertSame($hour - 54 * 3600, $oldest());
        self::assertCount(8, $harness->rows());

        // Further counters of the same hour remove nothing.
        $harness->recorder->record(RecorderHarness::event(host: 'other.example'));
        $harness->recorder->flush();
        self::assertSame($hour - 54 * 3600, $oldest());

        // The first counter of the next hour removes the next six.
        $harness->now += 3600;
        $harness->recorder->record(RecorderHarness::event(time: '2026-10-09T13:00:10.000+00:00'));
        $harness->recorder->flush();
        self::assertSame($hour - 48 * 3600, $oldest());
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
    }

    public function testAnInvalidGuardConfigurationCountsTheDecisionAsLostWithoutAnError(): void
    {
        $this->fixture                                          = new AdapterRuntimeFixture([], [], false);
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = ['unknownKey' => true];
        $harness                                                = $this->harness = new RecorderHarness($this->callers(), null, new ConfigurationLoader());
        $harness->recorder->record(RecorderHarness::event(profile: 'erp'));
        $harness->shutdown();
        self::assertSame([], $harness->rows());
        self::assertSame(['buffered' => 0, 'dropped' => 1, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        self::assertSame([['warning', ['decisions' => 1]]], array_map(static fn (array $log): array => [$log['level'], $log['context']], $harness->logs), 'the end of the process reports the loss');
    }

    public function testTheCallerIsTheAttributedPackage(): void
    {
        $root    = dirname(__DIR__, 3);
        $harness = $this->harness([], null, new CallerResolver($this->packageManager(['site_package' => ['path' => $root]])));
        $harness->recorder->record(RecorderHarness::event());
        $harness->shutdown();
        self::assertSame('site_package', $harness->rows()[0]['caller']);
    }

    /** A connection that is not HTTP keeps its profile and the scheme that this profile names. */
    public function testAConnectionProfileKeepsItsSchemeAndNoOtherDecisionDoes(): void
    {
        $connection = ['allowedCidrs' => ['10.23.5.0/24'], 'purpose' => 'Synthetic fixture', 'owner' => 'Test maintainers'];
        $harness    = $this->harness([
            'endpoints'   => ['erp' => AdapterRuntimeFixture::endpoint()],
            'connections' => ['stock' => ['target' => 'ftps://files.test'] + $connection, 'queue' => ['target' => 'tls://queue.test:5671'] + $connection],
        ]);
        foreach ([['stock', 'ftps', 990], ['queue', 'tls', 5671], ['queue', 'ftps', 990], ['erp', 'ftps', 443], ['gone', 'ftps', 990], [null, 'tls', 5671], [null, null, 0]] as [$profile, $scheme, $port]) {
            $harness->recorder->record(RecorderHarness::event(host: null, scheme: $scheme, port: $port, profile: $profile));
        }
        $harness->shutdown();
        self::assertEqualsCanonicalizing(
            [['stock', 'ftps', 990], ['queue', 'tls', 5671], ['queue', '', 990], ['erp', '', 443], ['', '', 990], ['', '', 5671], ['', '', 0]],
            array_map(static fn (array $row): array => [$row['profile_id'], $row['scheme'], (int) $row['port']], $harness->rows()),
        );
    }

    /** @param array<string,mixed> $extension */
    private function harness(array $extension = [], ?StatisticsSettings $settings = null, ?CallerResolver $callers = null, string $encryptionKey = 'installation secret'): RecorderHarness
    {
        // A second harness of a test starts from what the test found, not from the first one.
        $this->harness?->close();
        $this->fixture?->restore();
        $this->fixture                                      = new AdapterRuntimeFixture(array_replace_recursive(['logging' => ['hostMode' => 'plain']], $extension), [], false);
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = $encryptionKey;

        return $this->harness = new RecorderHarness($callers ?? $this->callers(), $settings, $this->fixture->loader);
    }

    /** @return array<string,string> */
    private static function proxyVariables(): array
    {
        $variables = array_filter(getenv(null, true), static fn (string $name): bool => in_array(strtolower($name), ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy'], true), ARRAY_FILTER_USE_KEY);

        return $variables + ['$_SERVER[HTTP_PROXY]' => (string) ($_SERVER['HTTP_PROXY'] ?? '')];
    }

    private function callers(): CallerResolver
    {
        return new CallerResolver($this->packageManager(['nr_http_guard' => ['path' => dirname(__DIR__, 3)]]));
    }
}
