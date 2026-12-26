<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Analysis\CounterReader;
use Netresearch\NrHttpGuard\Analysis\HealthInterface;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\PeriodFacts;
use Netresearch\NrHttpGuard\Analysis\Profile;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\UsageFacts;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Backend\View\LinksInterface;
use Netresearch\NrHttpGuard\Backend\View\Manual;
use Netresearch\NrHttpGuard\Backend\View\StatePresenter;
use Netresearch\NrHttpGuard\Backend\View\Tables;
use Netresearch\NrHttpGuard\Backend\View\Wording;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\ModuleData;
use Netresearch\NrHttpGuard\Tests\Fixtures\RouteLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type Health from HealthInterface
 * @phpstan-import-type Storage from CounterReader
 */
final class StatePresenterTest extends TestCase
{
    /** Another extension has changed the handlers after TYPO3 had started. */
    private const CHANGED = ['configurationValid' => false, 'mode' => '', 'reasonCode' => 'configuration_invalid', 'protected' => false];

    /**
     * @param Health            $health
     * @param list<string>      $texts
     * @param array<string,int> $further figures of the week besides the allowed and blocked ones
     */
    #[DataProvider('states')]
    public function testTheOverviewStatesWhatTheGuardDoes(array $health, int $state, string $title, array $texts, array $further = []): void
    {
        $storage = ModuleData::storage(['guardMode' => $health['mode']]);
        $actual  = self::presenter()->state($health, ModuleData::totals(['7d' => $further + ['allowed' => 90, 'blocked' => 7, 'total' => 97]]), $storage);
        self::assertSame([$state, '[state.' . $title . '.title]', $texts, null], [$actual['state'], $actual['title'], $actual['texts'], $actual['link']]);
    }

    /** @return iterable<string,array{0:Health,1:int,2:string,3:list<string>,4?:array<string,int>}> */
    public static function states(): iterable
    {
        yield 'the diagnosis failed' => [ModuleData::health(['available' => false, 'mode' => 'disabled']), 2, 'unavailable', ['[state.doctor]']];

        yield 'changed handlers' => [ModuleData::health(self::CHANGED), 2, 'invalid', ['[state.invalid.text]', '[state.doctor]']];

        // The clients of TYPO3 leave out the guard. Observe mode would not block them either.
        yield 'clients without the guard' => [ModuleData::health(['mode' => 'observe'] + self::CHANGED), 2, 'invalid', ['[state.invalid.text]', '[state.doctor]']];

        yield 'switched off' => [ModuleData::health(['mode' => 'disabled', 'protected' => false]), 2, 'disabled', ['[state.disabled.text]']];

        yield 'switched off, and clients without the guard' => [ModuleData::health(['mode' => 'disabled'] + self::CHANGED), 2, 'disabled', ['[state.disabled.text]']];

        yield 'a setting that stops the guard' => [
            ModuleData::health(['reasonCode' => 'proxy_unsupported', 'protected' => false]), 2, 'unsupported', ['[reason.proxy_unsupported.what]', '[reason.proxy_unsupported.next]'],
        ];

        yield 'settings of TYPO3 that block every request' => [
            ModuleData::health(['reasonCode' => 'option_forbidden', 'protected' => false, 'refusedHttpSettings' => ['HTTP.debug', 'HTTP.stream']]), 2, 'settings', ['[state.settings.text|HTTP.debug, HTTP.stream]'],
        ];

        yield 'protected' => [ModuleData::health(), 0, 'enforce', ['[state.blocked|#0|#7|[state.week]]']];

        yield 'not protected, with violations of both kinds' => [
            ModuleData::health(['protected' => false]), 1, 'unprotected', ['[state.doctor]', '[state.blocked|#0|#7|[state.week]]', '[state.sentBefore|#1|[state.week]]'], ['wouldDeny' => 1],
        ];

        yield 'not protected for a reason that has no code' => [ModuleData::health(['protected' => false]), 1, 'unprotected', ['[state.doctor]', '[state.blocked|#0|#7|[state.week]]']];
    }

    /** A command may find nothing: a handler that only web requests add does not exist there. */
    public function testTheCauseOfAChangedRegistrationStandsInTheOverview(): void
    {
        $state = self::presenter()->state(ModuleData::health(['cause' => 'A handler was changed.'] + self::CHANGED), [], ModuleData::storage());
        self::assertSame([['[state.invalid.text]'], 'A handler was changed.'], [$state['texts'], $state['cause']]);
        self::assertSame('', self::presenter()->state(ModuleData::health(), [], ModuleData::storage())['cause']);
    }

    public function testObserveModeSaysThatNothingIsBlockedAndLinksToWhatWouldBe(): void
    {
        $health  = ModuleData::health(['mode' => 'observe', 'protected' => false]);
        $storage = ModuleData::storage(['guardMode' => 'observe']);
        $none    = self::presenter()->state($health, ModuleData::totals(['7d' => ['allowed' => 5, 'total' => 5]]), $storage);
        self::assertSame([1, '[state.observe.title]', null], [$none['state'], $none['title'], $none['link']]);
        // Periods without figures count nothing.
        $unread = self::presenter()->state($health, [], $storage);
        self::assertSame([['[state.nothing|[state.week]]'], null], [$unread['texts'], $unread['link']]);
        $week = ['allowed' => 0, 'blocked' => 5, 'wouldDeny' => 2, 'unverifiable' => 1, 'total' => 8];
        self::assertSame(['[state.sent|#0|#3|[state.week]]', '[state.blockedBefore|#5|[state.week]]'], self::presenter()->state($health, ['7d' => $week], $storage)['texts']);
        self::assertSame(['[state.blocked|#0|#5|[state.week]]', '[state.sentBefore|#3|[state.week]]'], self::presenter()->state(ModuleData::health(), ['7d' => $week], ModuleData::storage())['texts']);
        $calm = ['allowed' => 4, 'blocked' => 0, 'wouldDeny' => 0, 'unverifiable' => 0, 'total' => 4];
        self::assertSame(['[state.none|[state.week]|#0]'], self::presenter()->state(ModuleData::health(), ['7d' => $calm], ModuleData::storage(['newest' => null]))['texts']);
        $url = '/violations?period=30d&decision=sent_anyway';
        foreach (['wouldDeny', 'unverifiable'] as $kind) {
            $some = self::presenter()->state($health, ModuleData::totals(['30d' => [$kind => 1, 'total' => 1]]), $storage);
            self::assertSame(['url' => $url, 'label' => '[state.wouldBlock]', 'external' => false], $some['link']);
        }
    }

    /** Observe mode sends every request, so what would stop the guard in enforce mode is no reason to report a failure. */
    public function testObserveModeNamesWhatStandsInTheWayOfEnforceMode(): void
    {
        $totals  = ModuleData::totals(['7d' => ['wouldDeny' => 2, 'total' => 2], '30d' => ['wouldDeny' => 2, 'total' => 2]]);
        $storage = ModuleData::storage(['guardMode' => 'observe']);
        foreach (['proxy_unsupported', 'transport_unsupported'] as $reason) {
            $state = self::presenter()->state(ModuleData::health(['mode' => 'observe', 'protected' => false, 'reasonCode' => $reason]), $totals, $storage);
            self::assertSame(
                [
                    1,
                    '[state.observe.title]',
                    ['[state.sent|#0|#2|[state.week]]', '[state.obstacle]', '[reason.' . $reason . '.what]', '[reason.' . $reason . '.next]'],
                    '/violations?period=30d&decision=sent_anyway',
                ],
                [$state['state'], $state['title'], $state['texts'], $state['link']['url'] ?? null],
            );
        }
    }

    /**
     * @param array<string,array<string,int>> $totals
     * @param array<string,mixed>             $storage
     * @param list<string>                    $texts
     */
    #[DataProvider('findings')]
    public function testTheStateNamesTheViolationsOfTheLastDayAndWeek(string $mode, array $totals, array $storage, array $texts): void
    {
        $state = self::presenter()->state(ModuleData::health(['mode' => $mode]), ModuleData::totals($totals), ModuleData::storage($storage + ['guardMode' => $mode]));
        self::assertSame($texts, $state['texts']);
    }

    /** @return iterable<string,array{string,array<string,array<string,int>>,array<string,mixed>,list<string>}> */
    public static function findings(): iterable
    {
        yield 'recording is off' => ['enforce', [], ['enabled' => false], ['[state.unknown]']];

        yield 'the table is missing' => ['enforce', [], ['available' => false, 'table' => false], ['[state.unknown]']];

        yield 'a query failed' => ['enforce', [], ['available' => false], ['[state.unreadable]']];

        yield 'a query failed while recording is off' => ['enforce', [], ['available' => false, 'enabled' => false], ['[state.unreadable]']];

        yield 'no request at all' => ['enforce', [], [], ['[state.nothing|[state.week]]']];

        yield 'no violation' => ['enforce', ['24h' => ['allowed' => 3, 'total' => 3], '7d' => ['allowed' => 9, 'total' => 9]], ['newest' => 500], ['[state.none|[state.week]|#3]', '[state.last|@500]']];

        yield 'no violation, with the time from which that is known' => ['enforce', ['24h' => ['allowed' => 3, 'total' => 3], '7d' => ['allowed' => 9, 'total' => 9]], ['newest' => 500, 'oldest' => 400], ['[state.none|[state.week]|#3]', '[state.last|@500]', '[state.since|@400]']];

        yield 'no violation, time of the last decision unknown' => ['enforce', ['7d' => ['allowed' => 9, 'total' => 9]], ['newest' => null], ['[state.none|[state.week]|#0]']];

        yield 'blocked, and sent anyway before the switch to enforce mode' => [
            'enforce',
            ['24h' => ['blocked' => 2, 'total' => 2], '7d' => ['blocked' => 5, 'wouldDeny' => 3, 'unverifiable' => 1, 'total' => 9]],
            [],
            ['[state.blocked|#2|#5|[state.week]]', '[state.sentBefore|#4|[state.week]]'],
        ];

        yield 'as many blocked as sent' => [
            'enforce', ['7d' => ['blocked' => 4, 'wouldDeny' => 4, 'total' => 8]], [], ['[state.blocked|#0|#4|[state.week]]', '[state.sentBefore|#4|[state.week]]'],
        ];

        yield 'sent anyway, and blocked before the switch to observe mode' => [
            'observe',
            ['24h' => ['wouldDeny' => 1, 'unverifiable' => 1, 'total' => 2], '7d' => ['blocked' => 5, 'wouldDeny' => 3, 'unverifiable' => 1, 'total' => 9]],
            [],
            ['[state.sent|#2|#4|[state.week]]', '[state.blockedBefore|#5|[state.week]]'],
        ];

        yield 'only blocked before the switch to observe mode' => ['observe', ['7d' => ['blocked' => 5, 'total' => 5]], [], ['[state.blockedBefore|#5|[state.week]]']];

        yield 'only sent in observe mode' => ['observe', ['7d' => ['wouldDeny' => 5, 'total' => 5]], [], ['[state.sent|#0|#5|[state.week]]']];

        yield 'less than a week is kept' => ['enforce', ['7d' => ['blocked' => 5, 'total' => 5]], ['retentionDays' => 6], ['[state.blocked|#0|#5|[state.kept]]']];

        yield 'exactly a week is kept' => ['enforce', ['7d' => ['blocked' => 5, 'total' => 5]], ['retentionDays' => 7], ['[state.blocked|#0|#5|[state.week]]']];
    }

    public function testNothingIsOpenOnAReviewedInstallation(): void
    {
        self::assertSame([], self::presenter()->points(ModuleData::health(), ModuleData::storage(), [self::profile('erp', [ProfileReport::STATUS_OK]), self::profile('old', [ProfileReport::STATUS_UNUSED])]));
    }

    public function testOpenPointsAreListedMostUrgentFirst(): void
    {
        $points = self::presenter()->points(
            ModuleData::health(['proxyVariables' => ['HTTP_PROXY', 'NO_PROXY'], 'tlsVerificationNotRequired' => true]),
            ModuleData::storage(['destinationSource' => DestinationIdentifier::SOURCE_NONE]),
            [
                self::profile('due', [ProfileReport::STATUS_REVIEW_DUE], reviewAfter: '2026-11-01'),
                self::profile('late', [ProfileReport::STATUS_REVIEW_OVERDUE, ProfileReport::STATUS_UNUSED], reviewAfter: '2026-10-01'),
                self::profile('soon', [ProfileReport::STATUS_EXPIRES_SOON, ProfileReport::STATUS_REVIEW_OVERDUE], 900, '2026-10-02'),
                self::profile('gone', [ProfileReport::STATUS_EXPIRED], 100),
                self::profile('away', [ProfileReport::STATUS_EXPIRED], 200),
            ],
        );
        self::assertSame(
            [
                ['danger', '[open.expired|[open.item|gone|@100], [open.item|away|@200]]'],
                ['warning', '[open.expiresSoon|[open.item|soon|@900]]'],
                ['warning', '[open.reviewOverdue|[open.item|late|2026-10-01], [open.item|soon|2026-10-02]]'],
                ['warning', '[open.proxy|HTTP_PROXY, NO_PROXY]'],
                ['info', '[open.reviewDue|[open.item|due|2026-11-01]]'],
                ['info', '[open.tls]'],
                ['info', '[notice.destinationsNotRecorded.text]'],
            ],
            array_map(static fn (array $point): array => [$point['priority'], $point['text']], $points),
        );
        self::assertSame(['[priority.danger]', '/profiles'], [$points[0]['label'], $points[0]['link']['url'] ?? '']);
        self::assertSame([Manual::Reasons->url('en'), Manual::Tls->url('en'), Manual::Destinations->url('en')], [$points[3]['link']['url'] ?? '', $points[5]['link']['url'] ?? '', $points[6]['link']['url'] ?? '']);
        // Before the switch to enforce mode there is time to change the settings with which it refuses every request.
        $settings = ['mode' => 'observe', 'protected' => false, 'refusedHttpSettings' => ['HTTP.debug', 'HTTP.verify']];
        $observe  = self::presenter()->points(ModuleData::health($settings), ModuleData::storage(), []);
        self::assertSame([['warning', '[open.settings|HTTP.debug, HTTP.verify]', Manual::Doctor->url('en')]], array_map(static fn (array $point): array => [$point['priority'], $point['text'], $point['link']['url'] ?? ''], $observe));
        self::assertSame([], self::presenter()->points(ModuleData::health(['mode' => 'enforce'] + $settings), ModuleData::storage(), []));
        // Switched off in the settings, not missing a key: another text, and none when nothing is recorded at all.
        $off = ['destinationSource' => DestinationIdentifier::SOURCE_NONE, 'recordDestinations' => false];
        self::assertSame(['[notice.destinationsOff.text]'], array_column(self::presenter()->points(ModuleData::health(), ModuleData::storage($off), []), 'text'));
        self::assertSame([], self::presenter()->points(ModuleData::health(), ModuleData::storage($off + ['enabled' => false]), []));
    }

    /** Without a key is the default. A key that the policy names and PHP does not get is a fault in the settings of the server. */
    public function testAKeyThatDoesNotArriveIsAWarning(): void
    {
        $missing = ['destinationSource' => DestinationIdentifier::SOURCE_KEY_MISSING, 'destinationKey' => 'HTTP_GUARD_KEY'];
        $points  = static fn (array $storage): array => array_map(static fn (array $point): array => [$point['priority'], $point['text'], $point['link']['url'] ?? ''], self::presenter()->points(ModuleData::health(), ModuleData::storage($storage), []));
        self::assertSame([['warning', '[notice.destinationsNotRecorded.key|HTTP_GUARD_KEY]', Manual::Destinations->url('en')]], $points($missing));
        self::assertSame([], $points($missing + ['enabled' => false]));
        self::assertContains('[storage.source.missing]', array_column(self::presenter()->facts(ModuleData::health(), ModuleData::storage($missing), new PeriodFacts(1000)), 'value'));
    }

    /**
     * @param LinksInterface::VIEW_*         $view
     * @param array<string,mixed>            $storage
     * @param list<array{int,string,string}> $expected
     */
    #[DataProvider('notices')]
    public function testNoticesSayWhatAReaderHasToKnowAboutTheFigures(string $view, Period $period, array $storage, PeriodFacts $facts, array $expected): void
    {
        self::assertSame(
            $expected,
            array_map(static fn (array $notice): array => [$notice['state'], $notice['title'], $notice['text']], self::presenter()->notices($view, $period, ModuleData::storage($storage), $facts)),
        );
    }

    /** @return iterable<string,array{string,Period,array<string,mixed>,PeriodFacts,list<array{int,string,string}>}> */
    public static function notices(): iterable
    {
        $facts   = new PeriodFacts(1000);
        $notice  = static fn (int $state, string $key, string $argument = '', string $text = 'text'): array => [$state, '[notice.' . $key . '.title]', '[notice.' . $key . '.' . $text . '|' . $argument . ']'];
        $keyless = ['destinationSource' => DestinationIdentifier::SOURCE_NONE];
        $derived = ['destinationSource' => DestinationIdentifier::SOURCE_DERIVED];

        yield 'nothing to say' => [LinksInterface::VIEW_EXTENSIONS, Period::Month, [], $facts, []];

        yield 'a missing table hides every other notice' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, ['available' => false, 'table' => false, 'guardMode' => 'disabled'], $facts, [$notice(2, 'storageUnavailable')]];

        yield 'so does a query that failed' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, ['available' => false, 'guardMode' => 'disabled'], $facts, [$notice(2, 'readFailed')]];

        yield 'a failed query is a fault without recording as well' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, ['available' => false, 'enabled' => false], $facts, [$notice(2, 'readFailed')]];

        // Off is the default: a hint on how to begin, and no warning.
        $off      = [[-1, '[notice.recordingDisabled.title]', '[notice.recordingDisabled.text]']];
        $outdated = [1, '[notice.recordingDisabled.title]', '[notice.recordingDisabled.outdated]'];

        yield 'without recording a missing table is no fault' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, ['available' => false, 'table' => false, 'enabled' => false, 'oldest' => null], new PeriodFacts(covered: false), $off];

        yield 'nothing was ever recorded' => [LinksInterface::VIEW_OVERVIEW, Period::Day, ['enabled' => false, 'oldest' => null], new PeriodFacts(covered: false), $off];

        yield 'a disabled guard on a list' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, ['guardMode' => 'disabled'], $facts, [$notice(2, 'guardDisabled')]];

        // The state at the top of the overview says so already.
        yield 'a disabled guard on the overview' => [LinksInterface::VIEW_OVERVIEW, Period::Day, ['guardMode' => 'disabled'], $facts, []];

        yield 'recording was switched off' => [LinksInterface::VIEW_OVERVIEW, Period::Day, ['enabled' => false, 'oldest' => 800], $facts, [$outdated]];

        // A shorter period helps, except on the shortest one.
        yield 'an incomplete analysis of a day' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, [], new PeriodFacts(1000, 0, true), [$notice(1, 'truncated', '#20000', 'shortest')]];

        yield 'an incomplete analysis of a week' => [LinksInterface::VIEW_EXTENSIONS, Period::Week, [], new PeriodFacts(1000, 0, true), [$notice(1, 'truncated', '#20000')]];

        yield 'an incomplete analysis of 30 days' => [LinksInterface::VIEW_EXTENSIONS, Period::Month, [], new PeriodFacts(1000, 0, true), [$notice(1, 'truncated', '#20000')]];

        yield 'counters that begin late in the period' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, [], new PeriodFacts(1000, covered: false, firstHour: 800), [$notice(-1, 'startsLate', '@800')]];

        yield 'a period without counters has a text of its own' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, [], new PeriodFacts(covered: false), []];

        yield 'without recording the missing counters are explained once' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, ['enabled' => false, 'oldest' => 800], new PeriodFacts(1000, covered: false, firstHour: 800), [$outdated]];

        yield 'requests sent anyway earlier in the period' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, [], new PeriodFacts(1000, 900), [$notice(-1, 'observeBefore', '@900')]];

        yield 'observe mode now needs no notice about the past' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, ['guardMode' => 'observe'], new PeriodFacts(1000, 900), []];

        yield 'several notices, the most important first' => [
            LinksInterface::VIEW_EXTENSIONS, Period::Month, ['guardMode' => 'disabled', 'enabled' => false, 'oldest' => 800, 'retentionDays' => 7], new PeriodFacts(1000, 0, true), [$notice(2, 'guardDisabled'), $outdated, $notice(1, 'truncated', '#20000'), $notice(-1, 'beyondRetention', '#7')],
        ];

        yield 'a period longer than the retention period' => [LinksInterface::VIEW_EXTENSIONS, Period::Month, ['retentionDays' => 29], $facts, [$notice(-1, 'beyondRetention', '#29')]];

        yield 'destinations without a key' => [LinksInterface::VIEW_DESTINATIONS, Period::Day, $keyless, $facts, [[-1, '[notice.destinationsNotRecorded.title]', '[notice.destinationsNotRecorded.text]']]];

        yield 'destinations without the key that the policy names' => [LinksInterface::VIEW_DESTINATIONS, Period::Day, ['destinationSource' => DestinationIdentifier::SOURCE_KEY_MISSING, 'destinationKey' => 'HTTP_GUARD_KEY'], $facts, [[1, '[notice.destinationsNotRecorded.title]', '[notice.destinationsNotRecorded.key|HTTP_GUARD_KEY]']]];

        yield 'destinations switched off' => [LinksInterface::VIEW_DESTINATIONS, Period::Day, $keyless + ['recordDestinations' => false], $facts, [[-1, '[notice.destinationsNotRecorded.title]', '[notice.destinationsOff.text]']]];

        yield 'missing destinations concern only their own list' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, $keyless, $facts, []];

        // With a key the module shows the pseudonym of such a name, and only the table still holds the name.
        foreach ([DestinationIdentifier::SOURCE_DERIVED, DestinationIdentifier::SOURCE_ENV] as $source) {
            yield 'clear text from before the switch to pseudonyms, key: ' . $source => [LinksInterface::VIEW_VIOLATIONS, Period::Day, ['destinationSource' => $source], new PeriodFacts(1000, 0, false, true), [$notice(-1, 'destinationsPlainKept', text: 'hidden')]];
        }

        yield 'clear text from before the destinations were switched off' => [LinksInterface::VIEW_VIOLATIONS, Period::Day, $keyless, new PeriodFacts(1000, 0, false, true), [$notice(-1, 'destinationsPlainKept')]];

        yield 'clear text from before the key was lost' => [LinksInterface::VIEW_VIOLATIONS, Period::Day, ['destinationSource' => DestinationIdentifier::SOURCE_KEY_MISSING], new PeriodFacts(1000, 0, false, true), [$notice(-1, 'destinationsPlainKept')]];

        yield 'the list of extensions shows no host' => [LinksInterface::VIEW_EXTENSIONS, Period::Day, $derived, new PeriodFacts(1000, 0, false, true), []];

        yield 'clear text is what the settings ask for' => [LinksInterface::VIEW_DESTINATIONS, Period::Day, [], new PeriodFacts(1000, 0, false, true), []];
    }

    public function testTheNoticeOnMissingRecordingLeadsToTheSetup(): void
    {
        foreach ([null, 800] as $oldest) {
            $notices = self::presenter()->notices(LinksInterface::VIEW_OVERVIEW, Period::Day, ModuleData::storage(['enabled' => false, 'oldest' => $oldest]), new PeriodFacts(covered: false));
            self::assertSame(['url' => Manual::Setup->url('en'), 'label' => '[open.recording.link]', 'external' => true], $notices[0]['link'] ?? null);
        }
    }

    public function testTheNoticeOnMissingDestinationsLeadsToTheSettings(): void
    {
        $notices = self::presenter()->notices(LinksInterface::VIEW_DESTINATIONS, Period::Day, ModuleData::storage(['destinationSource' => DestinationIdentifier::SOURCE_NONE]), new PeriodFacts(1000));
        self::assertSame(['url' => Manual::Destinations->url('en'), 'label' => '[open.destinations.link]', 'external' => true], $notices[0]['link'] ?? null);
    }

    public function testTheFactsNamePolicyAndRecording(): void
    {
        $facts = self::presenter()->facts(ModuleData::health(), ModuleData::storage(['rows' => 42, 'oldest' => 3600, 'newest' => 7200]), new PeriodFacts(7200));
        self::assertSame(
            [
                ['[status.mode]', 'enforce', '[mode.enforce]', true, ''],
                ['[status.revision]', substr(ModuleData::REVISION, 0, 12), '[status.revision.detail]', true, ModuleData::REVISION],
                ['[storage.recording]', '[storage.on]', '', false, ''],
                ['[storage.rows]', '#42', '', false, ''],
                ['[storage.oldest]', '@3600', '', false, ''],
                ['[storage.newest]', '@7200', '', false, ''],
                ['[storage.retention]', '#30', '', false, ''],
                ['[storage.limit]', '[storage.limit.value|#500]', '', false, ''],
                ['[storage.destinations]', '[storage.source.plain]', '', false, ''],
            ],
            array_map(static fn (array $fact): array => [$fact['label'], $fact['value'], $fact['detail'], $fact['code'], $fact['copy']], $facts),
        );
        $value = static fn (array $health, array $storage, PeriodFacts $period): array => array_column(self::presenter()->facts(ModuleData::health($health), ModuleData::storage($storage), $period), 'value', 'label');
        self::assertSame('[storage.off]', $value([], ['enabled' => false, 'guardMode' => 'disabled'], new PeriodFacts())['[storage.recording]']);
        self::assertSame('[storage.paused]', $value([], ['guardMode' => 'disabled'], new PeriodFacts())['[storage.recording]']);
        $empty = $value([], ['oldest' => null, 'newest' => null], new PeriodFacts());
        self::assertSame(['[storage.never]', '[storage.never]'], [$empty['[storage.oldest]'], $empty['[storage.newest]']]);
        self::assertSame('[storage.never]', $value([], ['newest' => 0], new PeriodFacts())['[storage.newest]']);
        // An invalid policy has neither a mode nor a revision, an unreadable table no size.
        self::assertSame(
            ['[storage.recording]', '[storage.retention]', '[storage.limit]', '[storage.destinations]'],
            array_keys($value(['mode' => '', 'policyRevision' => ''], ['available' => false], new PeriodFacts())),
        );
        $kept = self::presenter()->facts(ModuleData::health(), ModuleData::storage(['destinationSource' => DestinationIdentifier::SOURCE_ENV]), new PeriodFacts(1, 0, false, true));
        self::assertSame(['[storage.source.env]', '[storage.plainKept]'], [$kept[8]['value'], $kept[8]['detail']]);
        // Clear text that the settings ask for, or that is gone, needs no remark.
        $plain = self::presenter()->facts(ModuleData::health(), ModuleData::storage(), new PeriodFacts(1, 0, false, true));
        $gone  = self::presenter()->facts(ModuleData::health(), ModuleData::storage(['destinationSource' => DestinationIdentifier::SOURCE_ENV]), new PeriodFacts(1));
        self::assertSame(['', ''], [$plain[8]['detail'], $gone[8]['detail']]);
    }

    /**
     * @param LinksInterface::VIEW_* $view
     * @param array<string,mixed>    $storage
     */
    #[DataProvider('empties')]
    public function testAnEmptyListSaysWhy(string $view, ViewQuery $query, array $storage, PeriodFacts $facts, string $expected): void
    {
        self::assertSame($expected, self::presenter()->nothing($view, $query, ModuleData::storage($storage), $facts));
    }

    /** @return iterable<string,array{string,ViewQuery,array<string,mixed>,PeriodFacts,string}> */
    public static function empties(): iterable
    {
        $facts = new PeriodFacts(1000);
        $none  = new PeriodFacts();

        yield 'nothing matches the search' => [LinksInterface::VIEW_EXTENSIONS, new ViewQuery(search: 'solr', level: 'high'), [], $facts, '[empty.search|solr]'];

        yield 'nothing matches the filters' => [LinksInterface::VIEW_PROFILES, new ViewQuery(caller: 'news'), [], $facts, '[empty.filtered]'];

        yield 'no profile' => [LinksInterface::VIEW_PROFILES, new ViewQuery(), [], $facts, '[empty.profiles]'];

        yield 'decisions without a violation' => [LinksInterface::VIEW_VIOLATIONS, new ViewQuery(), [], $facts, '[empty.violations]'];

        yield 'no decision in the period, so nothing is known about violations' => [LinksInterface::VIEW_VIOLATIONS, new ViewQuery(), ['oldest' => 400, 'newest' => 500], $none, '[empty.unknown]'];

        yield 'no decision in the period, older ones exist' => [LinksInterface::VIEW_EXTENSIONS, new ViewQuery(), ['oldest' => 400, 'newest' => 500], $none, '[empty.period|@500]'];

        yield 'never a decision' => [LinksInterface::VIEW_EXTENSIONS, new ViewQuery(), [], $none, '[empty.never]'];

        yield 'never a decision, and so no violation' => [LinksInterface::VIEW_VIOLATIONS, new ViewQuery(), [], $none, '[empty.never]'];

        yield 'never a decision because the table is missing' => [LinksInterface::VIEW_EXTENSIONS, new ViewQuery(), ['available' => false, 'table' => false], $none, '[empty.unknown]'];

        yield 'a missing table matters more than the filters' => [LinksInterface::VIEW_DESTINATIONS, new ViewQuery(search: 'solr'), ['available' => false, 'table' => false], $none, '[empty.unknown]'];

        yield 'an outdated table still holds counters' => [LinksInterface::VIEW_EXTENSIONS, new ViewQuery(), ['available' => false, 'table' => false, 'oldest' => 400, 'newest' => 500], $none, '[empty.unreadable]'];

        yield 'a query failed' => [LinksInterface::VIEW_VIOLATIONS, new ViewQuery(), ['available' => false], $none, '[empty.unreadable]'];

        yield 'a query failed, which matters more than the filters' => [LinksInterface::VIEW_EXTENSIONS, new ViewQuery(search: 'solr'), ['available' => false], $none, '[empty.unreadable]'];

        yield 'profiles are listed without the counters' => [LinksInterface::VIEW_PROFILES, new ViewQuery(), ['available' => false], $none, '[empty.profiles]'];

        yield 'never a decision because recording is off' => [LinksInterface::VIEW_EXTENSIONS, new ViewQuery(), ['newest' => null, 'enabled' => false], $none, '[empty.unknown]'];

        yield 'never a decision because the guard is off' => [LinksInterface::VIEW_DESTINATIONS, new ViewQuery(), ['newest' => 0, 'guardMode' => 'disabled'], $none, '[empty.unknown]'];
    }

    /** @param non-empty-list<string> $statuses */
    private static function profile(string $id, array $statuses, int $expiresAt = 0, string $reviewAfter = ''): ProfileReport
    {
        return new ProfileReport($id, true, new Profile(Profile::KIND_ENDPOINT, 'https://erp.test', 'Team', 'Orders', $reviewAfter, $expiresAt, ['GET'], 'none'), $statuses, new UsageFacts());
    }

    private static function presenter(): StatePresenter
    {
        $labels  = new KeyLabels();
        $wording = new Wording($labels);

        return new StatePresenter($labels, $wording, new Tables($labels, new RouteLinks(), $wording));
    }
}
