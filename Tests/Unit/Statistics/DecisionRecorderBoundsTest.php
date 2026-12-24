<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Netresearch\NrHttpGuard\Statistics\CallerResolver;
use Netresearch\NrHttpGuard\Statistics\CallerResolverInterface;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use Netresearch\NrHttpGuard\Tests\Fixtures\RecorderHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Limits and edge values of the recorder, with a caller that is given instead of derived. */
final class DecisionRecorderBoundsTest extends TestCase
{
    /** 2026-10-09T12:00:00Z */
    private const HOUR = 1_791_547_200;

    private ?AdapterRuntimeFixture $fixture = null;
    private ?RecorderHarness $harness       = null;

    protected function tearDown(): void
    {
        $this->harness?->close();
        $this->fixture?->restore();
        $this->harness = null;
        $this->fixture = null;
    }

    public function testADiagnosticEvaluationIsNotCountedAtAll(): void
    {
        $harness = $this->harness(null);
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->record(RecorderHarness::event('deny', reason: 'address_forbidden'));
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        $harness->shutdown();
        $harness->recorder->flush();
        self::assertSame(0, $harness->database->queryBuilders);
        self::assertSame([], $harness->rows());
        self::assertSame([], $harness->logs);
    }

    public function testTheDocumentedLimitsOfAProcess(): void
    {
        // The manual states these numbers: 200 counters with a destination per kind, 400 in all,
        // a write after five minutes, six expired hours per write and three final writes.
        self::assertSame(
            [200, 300, 6, 3],
            [DecisionRecorder::MAX_KEYS, DecisionRecorder::MAX_AGE_SECONDS, DecisionRecorder::PRUNE_HOURS, DecisionRecorder::FINAL_ROUNDS],
        );
    }

    #[DataProvider('callerLabels')]
    public function testOnlyWellFormedCallerLabelsAreStored(string $label, string $expected): void
    {
        $harness = $this->harness($label);
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->flush();
        self::assertSame($expected, $harness->rows()[0]['caller']);
    }

    /** @return iterable<string,array{string,string}> */
    public static function callerLabels(): iterable
    {
        $sixty = str_repeat('a', 60);
        yield 'package key' => ['news', 'news'];
        yield 'Composer name' => ['acme/http-kit', 'acme/http-kit'];
        yield 'project code' => [CallerResolver::PROJECT, CallerResolver::PROJECT];
        yield 'unknown' => [CallerResolver::UNKNOWN, CallerResolver::UNKNOWN];
        yield 'sixty characters' => [$sixty, $sixty];
        yield 'sixty characters on both sides' => [$sixty . '/' . $sixty, $sixty . '/' . $sixty];
        yield 'sixty-one characters' => [$sixty . 'a', CallerResolver::UNKNOWN];
        yield 'sixty-one characters after the slash' => ['acme/' . $sixty . 'a', CallerResolver::UNKNOWN];
        yield 'empty' => ['', CallerResolver::UNKNOWN];
        yield 'two slashes' => ['a/b/c', CallerResolver::UNKNOWN];
        yield 'markup' => ['<script>', CallerResolver::UNKNOWN];
        yield 'text before the label' => ['x news', CallerResolver::UNKNOWN];
        yield 'text after the label' => ['news x', CallerResolver::UNKNOWN];
        yield 'line break after the label' => ["news\n", CallerResolver::UNKNOWN];
    }

    #[DataProvider('ports')]
    public function testOnlyRealPortNumbersAreStored(?int $port, int $expected): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event(port: $port));
        $harness->recorder->flush();
        self::assertSame($expected, (int) $harness->rows()[0]['port']);
    }

    /** @return iterable<string,array{?int,int}> */
    public static function ports(): iterable
    {
        yield 'lowest port' => [1, 1];
        yield 'ordinary port' => [8443, 8443];
        yield 'highest port' => [65535, 65535];
        yield 'above the highest port' => [65536, 0];
        yield 'zero' => [0, 0];
        yield 'negative' => [-5, 0];
        yield 'not known' => [null, 0];
    }

    #[DataProvider('addressClasses')]
    public function testOnlyWellFormedAddressClassesAreStored(?string $addressClass, string $expected): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event(addressClass: $addressClass));
        $harness->recorder->flush();
        self::assertSame($expected, $harness->rows()[0]['address_class']);
    }

    /** @return iterable<string,array{?string,string}> */
    public static function addressClasses(): iterable
    {
        $longest = str_repeat('c', 64);
        yield 'kernel class' => ['private_ipv4', 'private_ipv4'];
        yield 'every allowed character' => ['a+B-c_9', 'a+B-c_9'];
        yield 'sixty-four characters' => [$longest, $longest];
        yield 'sixty-five characters' => [$longest . 'c', ''];
        yield 'not known' => [null, ''];
        yield 'empty' => ['', ''];
        yield 'text before the class' => ['x private_ipv4', ''];
        yield 'text after the class' => ['private_ipv4 x', ''];
        yield 'line break after the class' => ["private_ipv4\n", ''];
    }

    #[DataProvider('times')]
    public function testADecisionIsCountedInTheHourItWasTaken(string $time, int $bucket, int $seen, int $now = self::HOUR + 7 * 3600 + 1234): void
    {
        $harness      = $this->harness();
        $harness->now = $now;
        $harness->recorder->record(RecorderHarness::event(time: $time));
        $harness->recorder->flush();
        $row = $harness->rows()[0];
        self::assertSame([$bucket, $seen, $seen], [(int) $row['bucket'], (int) $row['first_seen'], (int) $row['last_seen']]);
    }

    /** @return iterable<string,array{0:string,1:int,2:int,3?:int}> */
    public static function times(): iterable
    {
        $now = self::HOUR + 7 * 3600 + 1234;
        yield 'start of an hour' => ['2026-10-09T12:00:00.000+00:00', self::HOUR, self::HOUR];
        yield 'end of an hour' => ['2026-10-09T12:59:59.999+00:00', self::HOUR, self::HOUR + 3599];
        yield 'another time zone' => ['2026-10-09T14:30:00.000+02:00', self::HOUR, self::HOUR + 1800];
        // With today's clock this hour would have expired and be removed at once, hence the early clock.
        yield 'first second after the epoch' => ['1970-01-01T00:00:01+00:00', 0, 1, 7 * 3600 + 1234];
        yield 'the epoch itself is no decision time' => ['1970-01-01T00:00:00+00:00', $now - 1234, $now];
        yield 'before the epoch' => ['1969-12-31T23:59:59+00:00', $now - 1234, $now];
        yield 'not a time' => ['yesterday-ish', $now - 1234, $now];
        yield 'empty' => ['', $now - 1234, $now];
    }

    public function testADecisionStampedBeforeTheRetentionPeriodOpensAnExpiredHourThatIsRemovedAtOnce(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event(time: '1970-01-01T00:00:01+00:00'));
        $harness->recorder->flush();
        self::assertSame([], $harness->rows());
        // The decision was stored before its hour was removed: nothing was lost on the way.
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        self::assertSame([], $harness->logs);
    }

    public function testTheSameDecisionInAnotherHourIsAnotherCounter(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event(time: '2026-10-09T12:10:00.000+00:00'));
        $harness->recorder->record(RecorderHarness::event(time: '2026-10-09T13:10:00.000+00:00'));
        $harness->recorder->record(RecorderHarness::event(time: '2026-10-09T13:20:00.000+00:00'));
        self::assertSame(2, $harness->recorder->metrics()['buffered']);

        // Folded counters are kept per hour as well: fill the buffer up to its limit first.
        for ($index = 2; $index < DecisionRecorder::MAX_KEYS; ++$index) {
            $harness->recorder->record(RecorderHarness::event(host: 'host-' . $index . '.example'));
        }
        self::assertSame(DecisionRecorder::MAX_KEYS, $harness->recorder->metrics()['buffered']);
        $harness->recorder->record(RecorderHarness::event(host: 'late-1.example', time: '2026-10-09T12:30:00.000+00:00'));
        $harness->recorder->record(RecorderHarness::event(host: 'late-2.example', time: '2026-10-09T13:30:00.000+00:00'));
        $harness->recorder->record(RecorderHarness::event(host: 'late-3.example', time: '2026-10-09T13:40:00.000+00:00'));
        $harness->recorder->flush();
        $rows = $harness->rows();
        self::assertSame(
            [[self::HOUR, 1], [self::HOUR + 3600, 2]],
            self::pick($rows, static fn (array $row): bool => $row['host'] === 'api.example', ['bucket', 'hits']),
        );
        self::assertSame(
            [[self::HOUR, 1], [self::HOUR + 3600, 2]],
            self::pick($rows, static fn (array $row): bool => $row['host_mode'] === 'folded', ['bucket', 'hits']),
        );
    }

    public function testADecisionTakenWhileTheCountersAreStoredWaitsForTheNextFlush(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event(host: 'first.example'));
        $nested                            = 0;
        $harness->database->onQueryBuilder = static function () use ($harness, &$nested): void {
            if ($nested++ === 0) {
                // Storing the counters can itself cause a guarded request and with it a decision.
                $harness->recorder->record(RecorderHarness::event(host: 'second.example'));
                $harness->recorder->flush();
            }
        };
        $harness->recorder->flush();
        self::assertSame([['first.example']], self::pick($harness->rows(), null, ['host']));
        self::assertSame(['buffered' => 1, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        self::assertCount(1, $harness->scheduled);

        $harness->recorder->flush();
        self::assertSame([['first.example'], ['second.example']], self::pick($harness->rows(), null, ['host']));
        self::assertSame(0, $harness->recorder->metrics()['buffered']);
    }

    public function testCountersAreNeverWrittenIntoATransactionOfTheCallingCode(): void
    {
        $harness    = $this->harness();
        $connection = $harness->database->getConnectionForTable(StatisticsRepository::TABLE);
        $harness->recorder->record(RecorderHarness::event(host: 'first.example'));
        $connection->beginTransaction();
        $harness->recorder->flush();
        self::assertSame([], $harness->rows());
        self::assertSame(['buffered' => 1, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());

        // A long-running process stores its counters with a later decision, but not in here.
        $harness->now += DecisionRecorder::MAX_AGE_SECONDS;
        $harness->recorder->record(RecorderHarness::event(host: 'second.example'));
        self::assertSame([], $harness->rows());
        self::assertSame(2, $harness->recorder->metrics()['buffered']);
        $connection->rollBack();
        self::assertSame([], $harness->rows());

        $harness->recorder->record(RecorderHarness::event(host: 'second.example'));
        self::assertSame([['first.example', 1], ['second.example', 2]], self::pick($harness->rows(), null, ['host', 'hits']));
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        self::assertSame([], $harness->logs);
    }

    public function testCountersHeldInATransactionWhenTheProcessEndsAreCountedAsLostAndLogged(): void
    {
        $harness    = $this->harness();
        $connection = $harness->database->getConnectionForTable(StatisticsRepository::TABLE);
        $harness->recorder->record(RecorderHarness::event(host: 'first.example'));
        $harness->recorder->record(RecorderHarness::event(host: 'first.example'));
        $connection->beginTransaction();
        // The process ends inside a transaction of the calling code, for example after a fatal error.
        $harness->shutdown();
        self::assertSame([], $harness->rows(), 'nothing is written into the transaction');
        self::assertSame(['buffered' => 0, 'dropped' => 2, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        self::assertSame([['warning', ['decisions' => 2]]], array_map(static fn (array $log): array => [$log['level'], $log['context']], $harness->logs));
        self::assertStringContainsString('incomplete', $harness->logs[0]['message']);

        // A shutdown function that runs later inside the same transaction loses its decision as well.
        $harness->recorder->record(RecorderHarness::event('deny', 'late.example', 'address_forbidden'));
        self::assertSame([], $harness->rows());
        self::assertSame(['buffered' => 0, 'dropped' => 3, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        self::assertSame([2, 1], array_map(static fn (array $log): mixed => $log['context']['decisions'] ?? null, $harness->logs));
        $connection->rollBack();
        self::assertSame([], $harness->rows());
    }

    public function testDecisionsWithoutADestinationDoNotUseTheRoomOfThoseWithOne(): void
    {
        $harness = $this->harness();
        for ($index = 0; $index < 200; ++$index) {
            // Denials without a target, for example of addresses that could not be read: each is a counter of its own.
            $harness->recorder->record(RecorderHarness::event('deny', null, 'option_forbidden', scheme: null, port: null, addressClass: 'class-' . $index));
        }
        $harness->recorder->record(RecorderHarness::event('deny', 'internal.example', 'address_forbidden', port: 8080, addressClass: 'private_ipv4'));
        self::assertSame(201, $harness->recorder->metrics()['buffered']);
        $harness->shutdown();
        self::assertSame(
            [['internal.example', 'plain', 8080]],
            self::pick($harness->rows(), static fn (array $row): bool => $row['host_mode'] !== 'none', ['host', 'host_mode', 'port']),
        );
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
    }

    public function testDenialsKeepTheirDestinationWhenAllowedRequestsUsedUpTheBudgetOfTheProcess(): void
    {
        $harness = $this->harness();
        for ($index = 0; $index < DecisionRecorder::MAX_KEYS + 5; ++$index) {
            $harness->recorder->record(RecorderHarness::event(host: 'throwaway-' . $index . '.example'));
        }
        $harness->recorder->record(RecorderHarness::event('deny', 'a-internal.example', 'address_forbidden', scheme: 'http', port: 8080, addressClass: 'private_ipv4'));
        $harness->recorder->record(RecorderHarness::event('would_deny', 'b-internal.example', 'address_forbidden', 'observe', addressClass: 'loopback'));
        $harness->recorder->record(RecorderHarness::event('unverifiable', 'c-unknown.example', 'resolution_unverified'));
        self::assertSame(DecisionRecorder::MAX_KEYS + 4, $harness->recorder->metrics()['buffered']);
        $harness->shutdown();
        self::assertSame(
            [['a-internal.example', 'plain', 8080, 'deny'], ['b-internal.example', 'plain', 443, 'would_deny'], ['c-unknown.example', 'plain', 443, 'unverifiable']],
            self::pick($harness->rows(), static fn (array $row): bool => $row['decision'] !== 'allow', ['host', 'host_mode', 'port', 'decision']),
        );
        self::assertSame(
            [['', 0, 'allow', 5]],
            self::pick($harness->rows(), static fn (array $row): bool => $row['host_mode'] === 'folded', ['host', 'port', 'decision', 'hits']),
        );
        self::assertSame(0, $harness->recorder->metrics()['dropped']);
    }

    public function testEveryKindOfDecisionHasItsOwnBudgetAndItsOwnHardStop(): void
    {
        $harness = $this->harness();
        for ($index = 0; $index < DecisionRecorder::MAX_KEYS; ++$index) {
            $harness->recorder->record(RecorderHarness::event('deny', 'blocked-' . $index . '.example', 'address_forbidden'));
        }
        // The budget of failed decisions is used up: new destinations are folded into one counter.
        $harness->recorder->record(RecorderHarness::event('deny', 'one-more.example', 'address_forbidden'));
        $harness->recorder->record(RecorderHarness::event('deny', 'yet-another.example', 'address_forbidden', port: 8443));
        self::assertSame(DecisionRecorder::MAX_KEYS + 1, $harness->recorder->metrics()['buffered']);
        // An allowed decision still keeps its destination.
        $harness->recorder->record(RecorderHarness::event(host: 'allowed.example'));
        // Folded counters differ only in bounded dimensions; twice the budget is the hard stop.
        for ($index = 0; $index < DecisionRecorder::MAX_KEYS + 3; ++$index) {
            $harness->recorder->record(RecorderHarness::event('deny', 'x.example', 'address_forbidden', addressClass: 'class-' . $index));
        }
        self::assertSame(['buffered' => 2 * DecisionRecorder::MAX_KEYS + 1, 'dropped' => 4, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        // A counter that exists is still counted after the hard stop.
        $harness->recorder->record(RecorderHarness::event('deny', 'blocked-0.example', 'address_forbidden'));
        $harness->recorder->record(RecorderHarness::event('deny', 'x.example', 'address_forbidden', addressClass: 'class-0'));
        self::assertSame(4, $harness->recorder->metrics()['dropped']);

        $harness->shutdown();
        $rows = $harness->rows();
        self::assertCount(2 * DecisionRecorder::MAX_KEYS + 1, $rows);
        self::assertSame([['allowed.example', 'plain', 443]], self::pick($rows, static fn (array $row): bool => $row['decision'] === 'allow', ['host', 'host_mode', 'port']));
        self::assertSame(
            [['', 0, 2]],
            self::pick($rows, static fn (array $row): bool => $row['host_mode'] === 'folded' && $row['address_class'] === 'ordinary_global_unicast', ['host', 'port', 'hits']),
        );
        self::assertSame([['blocked-0.example', 2]], self::pick($rows, static fn (array $row): bool => $row['host'] === 'blocked-0.example', ['host', 'hits']));
        self::assertSame([[2]], self::pick($rows, static fn (array $row): bool => $row['address_class'] === 'class-0', ['hits']));

        // The budgets start again with an empty buffer.
        $harness->recorder->record(RecorderHarness::event('deny', 'fresh.example', 'address_forbidden', time: '2026-10-09T13:00:10.000+00:00'));
        $harness->recorder->flush();
        self::assertSame([['fresh.example', 'plain']], self::pick($harness->rows(), static fn (array $row): bool => (int) $row['bucket'] === self::HOUR + 3600, ['host', 'host_mode']));
    }

    public function testADecisionWithoutADestinationIsNeverFolded(): void
    {
        $harness = $this->harness();
        for ($index = 0; $index < DecisionRecorder::MAX_KEYS; ++$index) {
            $harness->recorder->record(RecorderHarness::event('deny', 'blocked-' . $index . '.example', 'address_forbidden'));
        }
        // A denial that never had a target has no destination to lose.
        $harness->recorder->record(RecorderHarness::event('deny', null, 'option_forbidden', scheme: null, port: null, addressClass: null));
        $harness->recorder->record(RecorderHarness::event('deny', 'one-more.example', 'address_forbidden'));
        $harness->shutdown();
        self::assertSame(
            [['', 'folded', 'address_forbidden'], ['', 'none', 'option_forbidden']],
            self::pick($harness->rows(), static fn (array $row): bool => $row['host'] === '', ['host', 'host_mode', 'reason_code']),
        );
    }

    public function testADecisionTakenAfterTheShutdownFlushIsStoredAtOnce(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event(host: 'first.example'));
        $harness->recorder->flush();
        $harness->recorder->record(RecorderHarness::event(host: 'second.example'));
        self::assertSame([['first.example']], self::pick($harness->rows(), null, ['host']), 'while the process runs, counters wait in the buffer');
        $harness->shutdown();
        // A later shutdown function or a destructor still sends a guarded request.
        $harness->recorder->record(RecorderHarness::event('deny', 'late.example', 'address_forbidden'));
        self::assertSame([['first.example'], ['late.example'], ['second.example']], self::pick($harness->rows(), null, ['host']));
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        self::assertCount(1, $harness->scheduled, 'the shutdown hook is registered once');
    }

    public function testTheShutdownHookIsRegisteredBeforeTheFirstDecision(): void
    {
        $harness = $this->harness();
        self::assertCount(1, $harness->scheduled, 'the recorder registers its hook when it is created');
        // PHP runs its shutdown functions. Nothing was recorded, so nothing is written.
        $harness->shutdown();
        self::assertSame(0, $harness->database->queryBuilders);
        self::assertSame([], $harness->logs);
        // A destructor sends a guarded request afterwards: a hook registered now would never run.
        $harness->recorder->record(RecorderHarness::event('deny', 'late.example', 'address_forbidden'));
        self::assertSame([['late.example', 1]], self::pick($harness->rows(), null, ['host', 'hits']));
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        self::assertCount(1, $harness->scheduled);
    }

    public function testDecisionsTakenWhileTheFinalWriteRunsAreStoredRightAfterIt(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event(host: 'first.example'));
        $nested                            = 0;
        $harness->database->onQueryBuilder = static function () use ($harness, &$nested): void {
            if ($nested++ === 0) {
                // A log writer or a database middleware sends a guarded request while the counters are stored.
                $harness->recorder->record(RecorderHarness::event('deny', 'during.example', 'address_forbidden'));
            }
        };
        $harness->shutdown();
        self::assertSame([['during.example'], ['first.example']], self::pick($harness->rows(), null, ['host']));
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        self::assertSame([], $harness->logs);
    }

    public function testTheFinalWriteGivesUpOnDecisionsThatEveryWriteCausesAgain(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event(host: 'first.example'));
        $taken                             = 0;
        $harness->database->onQueryBuilder = static function () use ($harness, &$taken): void {
            // Every statement of the write causes another guarded request to a new destination.
            $harness->recorder->record(RecorderHarness::event('deny', 'echo-' . ++$taken . '.example', 'address_forbidden'));
        };
        $harness->shutdown();
        $metrics = $harness->recorder->metrics();
        self::assertSame(0, $metrics['buffered']);
        self::assertGreaterThan(0, $metrics['dropped']);
        self::assertSame(1 + $taken, count($harness->rows()) + $metrics['dropped'], 'every decision is stored or counted as lost');
        self::assertSame([$metrics['dropped']], array_map(static fn (array $log): mixed => $log['context']['decisions'] ?? null, $harness->logs));
    }

    public function testAFailedRemovalOfExpiredHoursIsReportedOnItsOwnAndRecordingGoesOn(): void
    {
        $harness                           = $this->harness();
        $failed                            = false;
        $harness->database->onQueryBuilder = static function () use ($harness, &$failed): void {
            // The counter is stored. Removing expired hours fails, for example on a lock wait timeout.
            if (!$failed && $harness->rows() !== []) {
                $failed = true;

                throw new RuntimeException('Lock wait timeout exceeded', 1205);
            }
        };
        $harness->recorder->record(RecorderHarness::event(host: 'first.example'));
        $harness->recorder->flush();
        self::assertTrue($failed);
        self::assertSame([['first.example', 1]], self::pick($harness->rows(), null, ['host', 'hits']));
        self::assertSame(['buffered' => 0, 'dropped' => 0, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
        self::assertSame([['warning', ['exception' => RuntimeException::class, 'code' => 1205]]], array_map(static fn (array $log): array => [$log['level'], $log['context']], $harness->logs));
        self::assertStringContainsString('expired', $harness->logs[0]['message']);
        self::assertStringNotContainsString('could not be stored', $harness->logs[0]['message']);

        $harness->recorder->record(RecorderHarness::event(host: 'first.example'));
        $harness->recorder->flush();
        self::assertSame([['first.example', 2]], self::pick($harness->rows(), null, ['host', 'hits']));
        self::assertCount(1, $harness->logs);
    }

    public function testTheEndOfTheProcessReportsTheLossesTheLogDoesNotHaveYet(): void
    {
        $harness = $this->harness('news', new StatisticsSettings(enabled: true, maxRowsPerHour: 1));
        $harness->recorder->record(RecorderHarness::event(host: 'a.example'));
        $harness->recorder->record(RecorderHarness::event(host: 'b.example'));
        // Folded with its scheme into a third counter, which an hour with a limit of one does not take.
        $harness->recorder->record(RecorderHarness::event(host: 'c.example', scheme: 'http', port: 80));
        $harness->recorder->flush();
        self::assertSame(['decisions' => 1], $harness->logs[0]['context'] ?? null, 'the first loss of a process is logged at once');

        // A long-running process loses more; the log learns about it when the process ends.
        $harness->recorder->record(RecorderHarness::event(host: 'd.example', scheme: 'http', port: 80));
        $harness->recorder->record(RecorderHarness::event(host: 'e.example', scheme: 'http', port: 80));
        $harness->recorder->flush();
        self::assertCount(1, $harness->logs);
        self::assertSame(3, $harness->recorder->metrics()['dropped']);
        $harness->shutdown();
        self::assertSame([1, 2], array_map(static fn (array $log): mixed => $log['context']['decisions'] ?? null, $harness->logs), 'the numbers add up to every lost decision');
        self::assertStringContainsString('incomplete', $harness->logs[1]['message']);
        $harness->shutdown();
        self::assertCount(2, $harness->logs, 'nothing new, nothing logged');
    }

    public function testAnEntryAboutLostDecisionsThatCausesFurtherOnesIsNotRepeatedForEver(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event(host: 'first.example'));
        // A log writer that sends every entry with a guarded request. The limit only ends a failing test.
        $harness->onLog = static function () use ($harness): void {
            if (count($harness->logs) < 50) {
                $harness->recorder->record(RecorderHarness::event(host: 'logs.example'));
            }
        };
        // An exception ends the process inside a transaction of the calling code: nothing can be stored.
        $harness->database->getConnectionForTable(StatisticsRepository::TABLE)->beginTransaction();
        $harness->shutdown();
        self::assertSame([1, 1], array_map(static fn (array $log): mixed => $log['context']['decisions'] ?? null, $harness->logs), 'the second entry counts the request of the first one');
        self::assertSame(['buffered' => 0, 'dropped' => 3, 'failures' => 0, 'paused' => false], $harness->recorder->metrics());
    }

    public function testOnlyDecisionsThatDidNotReachTheTableCountAsLost(): void
    {
        $harness = $this->harness();
        foreach (['12:10', '12:20', '13:10', '13:20', '13:30'] as $time) {
            $harness->recorder->record(RecorderHarness::event(time: '2026-10-09T' . $time . ':00.000+00:00'));
        }
        $stored                            = [];
        $harness->database->onQueryBuilder = static function () use ($harness, &$stored): void {
            // The table disappears as soon as the counter of the first hour has been stored.
            if ($stored === [] && $harness->rows() !== []) {
                $stored = $harness->rows();
                $harness->database->dropTable();
            }
        };
        $harness->shutdown();
        self::assertSame([[self::HOUR, 2]], self::pick($stored, null, ['bucket', 'hits']));
        self::assertSame(['buffered' => 0, 'dropped' => 3, 'failures' => 1, 'paused' => true], $harness->recorder->metrics());
        self::assertCount(1, $harness->logs);
        self::assertSame(['exception' => TableNotFoundException::class, 'decisions' => 3], array_diff_key($harness->logs[0]['context'], ['code' => true]));
    }

    public function testDecisionsThatCouldNotBeStoredAddUpOverTheWholeProcess(): void
    {
        $harness = $this->harness('news', new StatisticsSettings(enabled: true, maxRowsPerHour: 1));
        $harness->recorder->record(RecorderHarness::event(host: 'a.example'));
        $harness->recorder->record(RecorderHarness::event('deny', 'b.example', 'address_forbidden'));
        $harness->recorder->record(RecorderHarness::event('would_deny', 'c.example', 'address_forbidden', 'observe'));
        $harness->recorder->record(RecorderHarness::event('unverifiable', 'd.example', 'resolution_unverified'));
        $harness->recorder->flush();
        self::assertCount(3, $harness->rows(), 'the allowed counter, one failed decision with its destination and one folded counter fit');
        self::assertSame(1, $harness->recorder->metrics()['dropped']);
        self::assertSame([['warning', ['decisions' => 1]]], array_map(static fn (array $log): array => [$log['level'], $log['context']], $harness->logs));
        self::assertStringContainsString('incomplete', $harness->logs[0]['message']);

        $harness->recorder->record(RecorderHarness::event(host: 'a.example'));
        $harness->recorder->record(RecorderHarness::event('unverifiable', 'e.example', 'resolution_unverified'));
        $harness->recorder->flush();
        self::assertSame(2, $harness->recorder->metrics()['dropped'], 'a later flush adds to the count');
        self::assertCount(1, $harness->logs, 'a process reports missing decisions once');

        $harness->recorder->record(RecorderHarness::event(host: 'a.example'));
        $harness->recorder->record(RecorderHarness::event(host: 'a.example'));
        $harness->recorder->record(RecorderHarness::event('deny', 'b.example', 'address_forbidden'));
        $harness->database->dropTable();
        $harness->recorder->flush();
        self::assertSame(['buffered' => 0, 'dropped' => 5, 'failures' => 1, 'paused' => true], $harness->recorder->metrics());
        self::assertCount(2, $harness->logs);
        self::assertStringContainsString('recording is paused', $harness->logs[1]['message']);
        self::assertSame(3, $harness->logs[1]['context']['decisions']);
    }

    public function testAFailedWriteAlsoLosesTheDecisionsTakenDuringItAndTheLogStillAddsUp(): void
    {
        $harness = $this->harness('news', new StatisticsSettings(enabled: true, maxRowsPerHour: 1));
        // The first write loses one decision to the hard stop of the hour and logs it at once.
        $harness->recorder->record(RecorderHarness::event(host: 'a.example'));
        $harness->recorder->record(RecorderHarness::event('deny', 'b.example', 'address_forbidden'));
        $harness->recorder->record(RecorderHarness::event('would_deny', 'c.example', 'address_forbidden', 'observe'));
        $harness->recorder->record(RecorderHarness::event('unverifiable', 'd.example', 'resolution_unverified'));
        $harness->recorder->flush();
        self::assertSame([1], array_map(static fn (array $log): mixed => $log['context']['decisions'] ?? null, $harness->logs));

        $failed                            = false;
        $harness->database->onQueryBuilder = static function () use ($harness, &$failed): void {
            if (!$failed) {
                $failed = true;
                // A guarded request while the counters are stored, then the table is gone.
                $harness->recorder->record(RecorderHarness::event('deny', 'during.example', 'address_forbidden'));
                $harness->database->dropTable();
            }
        };
        $harness->recorder->record(RecorderHarness::event(host: 'a.example'));
        $harness->recorder->flush();
        self::assertTrue($failed);
        self::assertSame(['buffered' => 0, 'dropped' => 3, 'failures' => 1, 'paused' => true], $harness->recorder->metrics());
        self::assertStringContainsString('recording is paused', $harness->logs[1]['message'] ?? '');
        self::assertSame(2, $harness->logs[1]['context']['decisions'] ?? null, 'the counter of the write and the decision taken during it');

        // Recording is paused: nothing is written at the end, and no loss is logged twice.
        $harness->shutdown();
        self::assertSame([1, 2], array_map(static fn (array $log): mixed => $log['context']['decisions'] ?? null, $harness->logs));
        self::assertSame(3, $harness->recorder->metrics()['dropped'], 'the logged numbers add up to every lost decision');
    }

    public function testACompleteFlushWritesNoLogEntry(): void
    {
        $harness = $this->harness();
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->record(RecorderHarness::event('deny', 'erp.test', 'address_forbidden'));
        $harness->shutdown();
        self::assertCount(2, $harness->rows());
        self::assertSame([], $harness->logs);
    }

    public function testAnEmptyBufferCausesNoDatabaseWork(): void
    {
        $harness = $this->harness();
        $harness->recorder->flush();
        self::assertSame(0, $harness->database->queryBuilders);
        $harness->recorder->record(RecorderHarness::event());
        $harness->recorder->flush();
        $used = $harness->database->queryBuilders;
        self::assertGreaterThan(0, $used);
        $harness->recorder->flush();
        self::assertSame($used, $harness->database->queryBuilders);
    }

    #[DataProvider('retentionClocks')]
    public function testPruningKeepsExactlyTheRetentionPeriod(int $now, int $oldestKept): void
    {
        $harness      = $this->harness('news', new StatisticsSettings(enabled: true, retentionDays: 2));
        $harness->now = $now;
        $stored       = [];
        foreach ([50, 49, 48, 47] as $hoursAgo) {
            $stored[] = Entries::entry(['bucket' => self::HOUR - $hoursAgo * 3600]);
        }
        $harness->repository->add($stored, 1000);

        // The first counter of the current hour removes what is older than two days.
        $harness->recorder->record(RecorderHarness::event(time: gmdate('Y-m-d\TH:i:s.000+00:00', $now)));
        $harness->recorder->flush();
        $buckets = array_map(static fn (array $row): int => (int) $row['bucket'], $harness->rows());
        self::assertSame($oldestKept, min($buckets));
        self::assertSame(self::HOUR, max($buckets));
        self::assertFalse($harness->recorder->metrics()['paused']);
    }

    /** @return iterable<string,array{int,int}> */
    public static function retentionClocks(): iterable
    {
        // The hour that contains the cut-off is kept completely.
        yield 'on the hour' => [self::HOUR, self::HOUR - 48 * 3600];
        yield 'two seconds before the next hour' => [self::HOUR + 3598, self::HOUR - 48 * 3600];
    }

    /**
     * @param list<array<string,mixed>>                 $rows
     * @param (callable(array<string,mixed>):bool)|null $filter
     * @param list<string>                              $columns
     *
     * @return list<list<mixed>>
     */
    private static function pick(array $rows, ?callable $filter, array $columns): array
    {
        $picked = [];
        foreach ($rows as $row) {
            if ($filter !== null && !$filter($row)) {
                continue;
            }
            $picked[] = array_map(static fn (string $column): mixed => is_numeric($row[$column] ?? null) ? (int) $row[$column] : ($row[$column] ?? null), $columns);
        }

        return $picked;
    }

    private function harness(?string $caller = 'news', ?StatisticsSettings $settings = null): RecorderHarness
    {
        $this->harness?->close();
        $this->fixture?->restore();
        $this->fixture                                      = new AdapterRuntimeFixture(['logging' => ['hostMode' => 'plain']], [], false);
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'installation secret';
        $callers                                            = new class ($caller) implements CallerResolverInterface {
            public function __construct(private readonly ?string $caller) {}

            public function resolve(): ?string
            {
                return $this->caller;
            }
        };

        return $this->harness = new RecorderHarness($callers, $settings, $this->fixture->loader);
    }
}
