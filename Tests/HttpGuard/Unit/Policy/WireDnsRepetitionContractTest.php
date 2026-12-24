<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use Netresearch\HttpGuard\{PolicyException, WireDnsQuery};
use Netresearch\HttpGuard\Tests\Unit\Policy\Fixtures\WireIoBoundaryState as State;
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;

/**
 * RFC 1035, section 4.2.1: datagrams can be lost, so a question has to be sent again. The tests run in virtual time, and with
 * them the waits that a signal interrupts.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WireDnsRepetitionContractTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/Fixtures/WireIoBoundaryShim.php';
        State::$elapsed = 0.0;
    }

    /** @param list<float> $sent */
    #[DataProvider('answerTimes')]
    public function testTheQuestionIsSentAgainUntilAnAnswerArrives(float $timeout, float $answered, array $sent): void
    {
        State::$script = [[$answered, 'datagram']];
        $answer        = (new WireDnsQuery(['127.0.0.1'], 5353, $timeout))->query('wire.example.', 1);
        self::assertSame('203.0.115.7', $answer->records[0]['ip']);
        self::assertSame($sent, array_column(State::$datagrams, 0));
        self::assertCount(1, array_unique(array_column(State::$datagrams, 1)), 'Same question with the same transaction ID');
        self::assertSame($answered, State::$elapsed);
        self::assertSame([1, 1, 1], [State::$opened, State::$reads, State::$closed]);
    }

    /** @return iterable<string, array{float, float, list<float>}> */
    public static function answerTimes(): iterable
    {
        yield 'at once' => [1.0, 0.0, [0.0]];
        yield 'at the end of the first wait' => [1.0, 0.25, [0.0]];
        yield 'during the second wait' => [1.0, 0.5, [0.0, 0.25]];
        yield 'at the end of the second wait' => [1.0, 0.75, [0.0, 0.25]];
        yield 'during the third wait' => [1.0, 0.875, [0.0, 0.25, 0.75]];
        yield 'at the deadline' => [1.0, 1.0, [0.0, 0.25, 0.75]];
        yield 'longer deadline' => [2.0, 1.75, [0.0, 0.5, 1.5]];
    }

    public function testWithoutAnAnswerTheQuestionEndsAtItsDeadlineAfterThreeDatagrams(): void
    {
        $this->assertRefused(new WireDnsQuery(['127.0.0.1'], 5353));
        self::assertSame([0.0, 0.25, 0.75], array_column(State::$datagrams, 0));
        self::assertSame(1.0, State::$elapsed);
        self::assertSame([1, 0, 1], [State::$opened, State::$reads, State::$closed]);
    }

    public function testEveryNameServerHasATimeOfItsOwn(): void
    {
        State::$script = [[1.5, 'datagram']];
        $answer        = (new WireDnsQuery(['127.0.0.1', '::1', '203.0.115.7'], 5353))->query('wire.example.', 1);
        self::assertTrue($answer->complete);
        self::assertSame([0.0, 0.25, 0.75, 1.0, 1.25], array_column(State::$datagrams, 0));
        self::assertSame(['udp://127.0.0.1:5353', 'udp://[::1]:5353'], State::$authorities);
        self::assertSame([2, 1, 2], [State::$opened, State::$reads, State::$closed]);
    }

    public function testTheQuestionOverTcpHasOnlyTheTimeThatIsLeft(): void
    {
        State::$fault  = 'tcp-fragments';
        State::$script = [[0.5, 'datagram']];
        $answer        = (new WireDnsQuery(['127.0.0.1'], 5353))->query('wire.example.', 1);
        self::assertSame('203.0.115.7', $answer->records[0]['ip']);
        self::assertSame([0.0, 0.25], array_column(State::$datagrams, 0));
        self::assertSame(['udp://127.0.0.1:5353', 'tcp://127.0.0.1:5353'], State::$authorities);
        self::assertSame([1.0, 0.5], State::$timeouts);
    }

    /** @param list<float> $sent */
    #[DataProvider('failedWaits')]
    public function testAFailedWaitEndsTheQuestionWithoutAnotherDatagram(float $failed, string $event, array $sent): void
    {
        State::$script = [[$failed, $event], [$failed, 'datagram']];
        $this->assertRefused(new WireDnsQuery(['127.0.0.1'], 5353));
        self::assertSame($sent, array_column(State::$datagrams, 0));
        self::assertSame($failed, State::$elapsed);
        self::assertSame([1, 0, 1], [State::$opened, State::$reads, State::$closed]);
    }

    /** @return iterable<string, array{float, string, list<float>}> */
    public static function failedWaits(): iterable
    {
        foreach (['warning', 'false', 'two'] as $event) {
            yield $event . ' during the first wait' => [0.125, $event, [0.0]];
            yield $event . ' during the last wait' => [0.875, $event, [0.0, 0.25, 0.75]];
        }
    }

    public function testAFailedRepetitionEndsTheQuestion(): void
    {
        State::$fault  = 'second-write-false';
        State::$script = [[0.5, 'datagram']];
        $this->assertRefused(new WireDnsQuery(['127.0.0.1'], 5353));
        self::assertSame(0.25, State::$elapsed);
        self::assertSame([1, 2, 0, 1], [State::$opened, State::$writes, State::$reads, State::$closed]);
    }

    /** One attempt to guess the transaction ID per question and name server, as without the repetition. */
    #[DataProvider('unusableDatagrams')]
    public function testTheFirstDatagramThatArrivesDecides(string $fault): void
    {
        State::$fault  = $fault;
        State::$script = [[0.5, 'datagram'], [0.5, 'datagram']];
        $this->assertRefused(new WireDnsQuery(['127.0.0.1'], 5353));
        self::assertSame([0.0, 0.25], array_column(State::$datagrams, 0));
        self::assertSame(0.5, State::$elapsed);
        self::assertSame([1, 1, 1], [State::$opened, State::$reads, State::$closed]);
    }

    /** @return iterable<string, array{string}> */
    public static function unusableDatagrams(): iterable
    {
        yield 'another transaction ID' => ['foreign-id'];
        yield 'error of the name server' => ['server-failure'];
        yield 'empty' => ['read-empty'];
    }

    /**
     * A signal that the process handles ends the call of stream_select(), but not the wait.
     *
     * @param list<array{float, string}> $script
     * @param list<float>                $sent
     */
    #[DataProvider('interruptedWaits')]
    public function testAnInterruptedWaitGoesOnUntilTheSameTime(array $script, array $sent): void
    {
        State::$script = $script;
        $answer        = (new WireDnsQuery(['127.0.0.1'], 5353))->query('wire.example.', 1);
        self::assertSame('203.0.115.7', $answer->records[0]['ip']);
        self::assertSame($sent, array_column(State::$datagrams, 0));
        self::assertSame([], State::$script);
        self::assertSame([1, 1, 1], [State::$opened, State::$reads, State::$closed]);
    }

    /** @return iterable<string, array{list<array{float, string}>, list<float>}> */
    public static function interruptedWaits(): iterable
    {
        yield 'once' => [[[0.125, 'interrupted'], [0.1875, 'datagram']], [0.0]];
        yield 'at once' => [[[0.0, 'interrupted'], [0.0, 'interrupted'], [0.0, 'datagram']], [0.0]];
        yield 'at the end of a wait' => [[[0.25, 'interrupted'], [0.5, 'datagram']], [0.0, 0.25]];
        yield 'in every wait' => [
            [[0.125, 'interrupted'], [0.5, 'interrupted'], [0.625, 'interrupted'], [0.875, 'interrupted'], [1.0, 'datagram']],
            [0.0, 0.25, 0.75],
        ];
    }

    public function testInterruptionsDoNotExtendTheTimeOfAQuestion(): void
    {
        State::$script = array_map(static fn (int $n): array => [$n / 64, 'interrupted'], range(1, 128));
        $this->assertRefused(new WireDnsQuery(['127.0.0.1'], 5353));
        self::assertSame([0.0, 0.25, 0.75], array_column(State::$datagrams, 0));
        self::assertSame(1.0, State::$elapsed);
        self::assertSame([1, 0, 1], [State::$opened, State::$reads, State::$closed]);
    }

    public function testAnErrorAfterAnInterruptionEndsTheQuestion(): void
    {
        State::$script = [[0.125, 'interrupted'], [0.1875, 'warning'], [0.1875, 'datagram']];
        $this->assertRefused(new WireDnsQuery(['127.0.0.1'], 5353));
        self::assertSame(0.1875, State::$elapsed);
        self::assertSame([1, 1, 0, 1], [State::$opened, State::$writes, State::$reads, State::$closed]);
    }

    /** Opening the TCP connection must not wait by itself: that wait could not go on after a signal. */
    public function testEveryWaitOfAQuestionOverTcpGoesOnAfterAnInterruption(): void
    {
        State::$elapsed = null;
        State::$fault   = 'tcp-interrupted';
        $answer         = (new WireDnsQuery(['127.0.0.1'], 5353))->query('wire.example.', 1);
        self::assertSame('203.0.115.7', $answer->records[0]['ip']);
        self::assertSame(
            [
                'ready-write', 'ready-write', 'write', 'ready-read', 'ready-read', 'read',
                'ready-write', 'ready-write', 'write', 'ready-read', 'ready-read', 'read', 'ready-read', 'ready-read', 'read',
            ],
            State::$events,
        );
        self::assertSame([STREAM_CLIENT_CONNECT, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT], State::$flags);
        self::assertSame(2, State::$closed);
    }

    private function assertRefused(WireDnsQuery $query): void
    {
        try {
            $query->query('wire.example.', 1);
            self::fail('A question without a valid answer produced a resolution');
        } catch (PolicyException $exception) {
            self::assertSame('resolution_unverified', $exception->reasonCode());
        }
    }
}
