<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Analysis\Destination;
use Netresearch\NrHttpGuard\Analysis\Reason;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Analysis\RiskFactor;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Backend\View\Wording;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Tests\Fixtures\FileLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WordingTest extends TestCase
{
    #[DataProvider('languages')]
    public function testEveryReasonLevelAndHintHasItsOwnTexts(string $language): void
    {
        $labels  = new FileLabels($language);
        $wording = new Wording($labels);
        $names   = $wording->reasons();
        self::assertSame(Reason::ALL, array_keys($names));
        self::assertSame($names, array_unique($names), 'two reasons with the same name cannot be told apart');
        foreach (Reason::ALL as $reason) {
            foreach ([false, true] as $connection) {
                self::assertNotSame('', $wording->happened($reason, $connection), $reason);
                self::assertNotSame('', $wording->advice($reason, $connection), $reason);
                self::assertNotSame('', $wording->advice($reason, $connection, true), $reason);
            }
            self::assertSame($names[$reason], $wording->factor(new RiskFactor($reason, 'low', 1, 0)));
        }
        foreach ([RiskAssessor::LEVEL_NONE, RiskAssessor::LEVEL_LOW, RiskAssessor::LEVEL_MEDIUM, RiskAssessor::LEVEL_HIGH, RiskAssessor::LEVEL_CRITICAL] as $level) {
            self::assertNotSame($level, $wording->level($level));
        }
        foreach ([RiskAssessor::HINT_CLEARTEXT, RiskAssessor::HINT_DESTINATIONS, RiskAssessor::HINT_REVIEW, RiskAssessor::HINT_PORT] as $hint) {
            self::assertNotSame('', $wording->factor(new RiskFactor($hint, 'low', 0, 1)));
        }
        self::assertSame([], $labels->missing);
    }

    /** @return iterable<string,array{string}> */
    public static function languages(): iterable
    {
        yield 'English' => ['en'];

        yield 'German' => ['de'];
    }

    /** The same reason has other causes for a file transfer or a socket, and another remedy when a profile exists. */
    public function testReasonsAreExplainedForTheKindOfConnectionAndWithItsProfileInMind(): void
    {
        $wording = new Wording(new KeyLabels());
        $own     = static fn (callable $text, string $case): array => array_values(array_filter(Reason::ALL, static fn (string $reason): bool => str_contains((string) $text($reason), $case)));
        $causes  = ['endpoint_mismatch', 'invalid_target', 'option_forbidden', 'transport_unsupported'];
        self::assertSame($causes, $own(static fn (string $reason): string => $wording->happened($reason, true), '.connection.what'));
        self::assertSame($causes, $own(static fn (string $reason): string => $wording->advice($reason, true, true), '.connection.next'));
        foreach ([true, false] as $connection) {
            self::assertSame([Reason::ADDRESS_LOCAL, Reason::ADDRESS_INTERNAL], $own(static fn (string $reason): string => $wording->advice($reason, $connection, true), '.bound.next'));
        }
        self::assertSame([], $own(static fn (string $reason): string => $wording->happened($reason) . $wording->advice($reason), '.connection.'));
        self::assertSame([], $own(static fn (string $reason): string => $wording->advice($reason), '.bound.'));
    }

    public function testAReasonThatThisVersionDoesNotKnowIsShownByItsCode(): void
    {
        $wording = new Wording(new FileLabels());
        self::assertSame('new_code', $wording->reason('new_code'));
        self::assertSame('address_forbidden', $wording->reason('address_forbidden.new'));
        self::assertSame('new_level', $wording->level('new_level'));
    }

    public function testAFactorStatesItsDecisions(): void
    {
        $wording = new Wording(new KeyLabels());
        self::assertSame('[factor.reason|[reason.endpoint_mismatch.name]|#3|#2]', $wording->evidence(new RiskFactor('endpoint_mismatch', 'medium', 3, 2)));
        // A hint concerns requests that the policy allowed: nothing was blocked.
        self::assertSame('[factor.hint|[hint.cleartext]|#5]', $wording->evidence(new RiskFactor(RiskAssessor::HINT_CLEARTEXT, 'medium', 0, 5)));
    }

    /** @param array{name:string,code:bool,badge:string,detail:string} $expected */
    #[DataProvider('callers')]
    public function testCallersAreNamedByWhatIsKnownAboutThem(string $caller, string $kind, string $title, array $expected): void
    {
        self::assertSame($expected, (new Wording(new KeyLabels()))->caller($caller, $kind, $title));
    }

    /** @return iterable<string,array{string,string,string,array{name:string,code:bool,badge:string,detail:string}}> */
    public static function callers(): iterable
    {
        yield 'extension' => ['news', SubjectReport::KIND_EXTENSION, 'News', ['name' => 'news', 'code' => true, 'badge' => '', 'detail' => 'News']];

        yield 'extension without a title' => ['shop', SubjectReport::KIND_EXTENSION, '', ['name' => 'shop', 'code' => true, 'badge' => '', 'detail' => '']];

        yield 'core' => ['core', SubjectReport::KIND_CORE, 'TYPO3 Core', ['name' => 'core', 'code' => true, 'badge' => '', 'detail' => '[kind.core]: TYPO3 Core']];

        yield 'core without a title' => ['core', SubjectReport::KIND_CORE, '', ['name' => 'core', 'code' => true, 'badge' => '', 'detail' => '[kind.core]']];

        yield 'library' => ['vendor/importer', SubjectReport::KIND_LIBRARY, '', ['name' => 'vendor/importer', 'code' => true, 'badge' => '', 'detail' => '[kind.library]']];

        yield 'code of the project' => ['.project', SubjectReport::KIND_PROJECT, '', ['name' => '[caller.project]', 'code' => false, 'badge' => '', 'detail' => '[caller.project.detail]']];

        yield 'unknown caller' => ['.unknown', SubjectReport::KIND_UNKNOWN, '', ['name' => '[caller.unknown]', 'code' => false, 'badge' => '', 'detail' => '[caller.unknown.detail]']];
    }

    /** @param array{name:string,code:bool,badge:string,detail:string} $expected */
    #[DataProvider('destinations')]
    public function testDestinationsAreNamedByWhatWasRecorded(Destination $destination, array $expected): void
    {
        self::assertSame($expected, (new Wording(new KeyLabels()))->destination($destination));
    }

    /** @return iterable<string,array{Destination,array{name:string,code:bool,badge:string,detail:string}}> */
    public static function destinations(): iterable
    {
        yield 'host name' => [new Destination(StatisticsEntry::HOST_PLAIN, 'erp.test', 'https', 8443), ['name' => 'https://erp.test:8443', 'code' => true, 'badge' => '', 'detail' => '']];

        yield 'pseudonym' => [new Destination(StatisticsEntry::HOST_HMAC, str_repeat('ab', 32), 'https', 443), ['name' => 'https://abababababab', 'code' => true, 'badge' => '[badge.pseudonym]', 'detail' => '']];

        yield 'summed-up destinations' => [new Destination(StatisticsEntry::HOST_FOLDED, '', 'https', 0), ['name' => '[destination.folded]', 'code' => false, 'badge' => '', 'detail' => '[destination.folded.detail]']];

        yield 'refused before the target was read' => [new Destination(StatisticsEntry::HOST_NONE, '', '', 0), ['name' => '[destination.unknown]', 'code' => false, 'badge' => '', 'detail' => '[destination.unknown.detail]']];

        yield 'not recorded because of a setting' => [new Destination(StatisticsEntry::HOST_NONE, '', 'https', 443), ['name' => '[destination.none]', 'code' => false, 'badge' => '', 'detail' => '[destination.none.detail]']];
    }

    public function testARankingListsTheMostFrequentNamesAndCountsTheRest(): void
    {
        $wording = new Wording(new KeyLabels());
        self::assertSame('', $wording->ranking([]));
        self::assertSame('[list.item|b|#5], [list.item|a|#2]', $wording->ranking(['a' => 2, 'b' => 5]));
        self::assertSame('[list.item|a|#1], [list.item|b|#1], [list.item|c|#1]', $wording->ranking(['a' => 1, 'b' => 1, 'c' => 1]));
        self::assertSame('[list.item|123|#9], [list.item|b|#4], [list.item|d|#3] [list.more|#2]', $wording->ranking(['a' => 1, 'b' => 4, 'c' => 2, 'd' => 3, '123' => 9]));
    }
}
