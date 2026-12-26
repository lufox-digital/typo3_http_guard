<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Analysis\Destination;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\PeriodFacts;
use Netresearch\NrHttpGuard\Analysis\Profile;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\Reason;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Analysis\UsageFacts;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Analysis\ViolationReport;
use Netresearch\NrHttpGuard\Backend\View\ListPresenter;
use Netresearch\NrHttpGuard\Backend\View\Manual;
use Netresearch\NrHttpGuard\Backend\View\Tables;
use Netresearch\NrHttpGuard\Backend\View\Wording;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\RouteLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListPresenterTest extends TestCase
{
    public function testExtensionsShowLevelFiguresAndTheLastViolation(): void
    {
        $facts = new UsageFacts(
            [
                Entries::entry(['scheme' => 'http', 'port' => 80, 'hits' => 5, 'firstSeen' => 100, 'lastSeen' => 900]),
                Entries::entry(['hits' => 40, 'profileId' => 'erp', 'host' => 'erp.test', 'firstSeen' => 300, 'lastSeen' => 800]),
                Entries::entry(['decision' => 'deny', 'reasonCode' => 'address_forbidden', 'addressClass' => 'private_ipv4', 'host' => 'intranet.test', 'hits' => 3, 'firstSeen' => 200, 'lastSeen' => 700]),
                Entries::entry(['decision' => 'unverifiable', 'guardMode' => 'observe', 'reasonCode' => 'resolution_unverified', 'hits' => 2, 'firstSeen' => 200, 'lastSeen' => 600]),
            ],
        );
        $row   = new SubjectReport('news', SubjectReport::KIND_EXTENSION, 'News', $facts, (new RiskAssessor())->assess($facts));
        $calm  = new UsageFacts([Entries::entry(['host' => '', 'hostMode' => StatisticsEntry::HOST_NONE, 'profileId' => 'erp'])]);
        $quiet = new SubjectReport('.unknown', SubjectReport::KIND_UNKNOWN, '', $calm, (new RiskAssessor())->assess($calm));
        $table = self::presenter()->extensions(new ViewQuery(Period::Week, search: 'n', sort: 'total'), self::page([$row, $quiet]));

        self::assertSame(['hg-extension', '[tab.extensions]', true], [$table['id'], $table['caption'], $table['details']]);
        self::assertSame(['[column.extension]', '[column.level]', '[column.blocked]', '[column.sent]', '[column.total]', '[column.lastViolation]'], array_column($table['columns'], 'label'));
        self::assertSame([false, false, true, true, true, false], array_column($table['columns'], 'numeric'));
        self::assertSame('/extensions?period=7d&search=n&sort=label&direction=asc', $table['columns'][0]['sortUrl']);
        self::assertSame('descending', $table['columns'][4]['sorted']);
        [$name, $level, $blocked, $sent, $total, $last] = $table['rows'][0]['cells'];
        self::assertSame(['news', 'News', true], [$name['name'], $name['detail'], $name['header']]);
        self::assertSame(['medium', '[reason.address_forbidden.internal.name]'], [$level['level'], $level['detail']]);
        self::assertSame(['#3', '#2', '#50', '@day700'], [$blocked['text'], $sent['text'], $total['text'], $last['text']]);
        self::assertSame('[details.toggle|news]', $table['rows'][0]['name']);
        self::assertSame(
            [
                'blocks' => [
                    [
                        'title' => '[details.factors]',
                        'texts' => ['[details.factors.note]'],
                        'facts' => ['[factor.reason|[reason.address_forbidden.internal.name]|#3|#0]', '[factor.reason|[reason.resolution_unverified.name]|#0|#2]', '[factor.hint|[hint.cleartext]|#5]'],
                    ],
                    [
                        'title' => '[details.figures]',
                        'texts' => [],
                        'facts' => ['[fact.destinations|#4]', '[fact.cleartext|#5]', '[fact.withoutProfile|#10]', '[fact.unverifiable|#2]', '[fact.profiles|[list.item|erp|#40]]', '[fact.first|@100]', '[fact.last|@900]'],
                    ],
                ],
                'links' => [
                    ['url' => '/destinations?period=7d&caller=news', 'label' => '[link.destinationsOf|news]', 'external' => false],
                    ['url' => '/violations?period=7d&caller=news', 'label' => '[link.violationsOf|news]', 'external' => false],
                ],
            ],
            $table['rows'][0]['details'],
        );

        [$name, $level, , , , $last] = $table['rows'][1]['cells'];
        self::assertSame(['[caller.unknown]', 'none', '', '[violation.none]'], [$name['name'], $level['level'], $level['detail'], $last['text']]);
        // Nothing to check, no destination recorded and no violation to link to.
        $details = $table['rows'][1]['details'];
        self::assertNotNull($details);
        self::assertSame([['[details.factors.none]'], []], [$details['blocks'][0]['texts'], $details['blocks'][0]['facts']]);
        self::assertSame(['[fact.profiles|[list.item|erp|#1]]', '[fact.first|@1000]', '[fact.last|@2000]'], $details['blocks'][1]['facts']);
        self::assertSame(['/destinations?period=7d&caller=.unknown'], array_column($details['links'], 'url'));
    }

    public function testASingleFactorNeedsNoNoteAboutTheOrder(): void
    {
        $facts = new UsageFacts([Entries::violation('endpoint_mismatch')]);
        $row   = new SubjectReport('news', SubjectReport::KIND_EXTENSION, 'News', $facts, (new RiskAssessor())->assess($facts));
        self::assertSame([], self::presenter()->extensions(new ViewQuery(), self::page([$row]))['rows'][0]['details']['blocks'][0]['texts'] ?? null);
    }

    public function testDestinationsShowWhoContactedThemAndTheirProfiles(): void
    {
        $facts = new UsageFacts(
            [
                Entries::entry(['host' => 'erp.test', 'hits' => 9]),
                Entries::entry(['host' => 'erp.test', 'caller' => '.unknown', 'hits' => 2]),
                Entries::entry(['host' => 'erp.test', 'caller' => '.project', 'hits' => 1, 'decision' => 'deny', 'reasonCode' => 'endpoint_mismatch', 'lastSeen' => 700]),
            ],
        );
        $erp    = new Destination(StatisticsEntry::HOST_PLAIN, 'erp.test', 'https', 443);
        $folded = new UsageFacts([Entries::entry(['decision' => 'deny', 'reasonCode' => 'endpoint_mismatch'])]);
        // A report without a destination cannot stand in this list.
        $caller = new SubjectReport('news', SubjectReport::KIND_EXTENSION, 'News', $facts, (new RiskAssessor())->assess($facts));
        $table  = self::presenter()->destinations(
            new ViewQuery(caller: 'news'),
            self::page(
                [
                    $caller,
                    new SubjectReport($erp->key(), $erp->mode, '', $facts, (new RiskAssessor())->assess($facts), $erp, ['erp', 'erp-write']),
                    new SubjectReport('folded', StatisticsEntry::HOST_FOLDED, '', $folded, (new RiskAssessor())->assess($folded), new Destination(StatisticsEntry::HOST_FOLDED, '', 'https', 0)),
                ],
            ),
        );
        self::assertSame(['hg-destination', 2], [$table['id'], count($table['rows'])]);
        self::assertSame(['[column.destination]', '[column.level]', '[column.extensions]', '[column.blocked]', '[column.sent]', '[column.total]', '[column.lastViolation]'], array_column($table['columns'], 'label'));
        self::assertSame(['none'], array_values(array_unique([$table['columns'][2]['sorted']])));
        [$name, $level, $callers, $blocked, $sent, $total, $last] = $table['rows'][0]['cells'];
        self::assertSame(['https://erp.test', true, 'low'], [$name['name'], $name['header'], $level['level']]);
        self::assertSame(['names', '[list.item|news|#9], [list.item|[caller.unknown]|#2], [list.item|[caller.project]|#1]'], [$callers['type'], $callers['text']]);
        self::assertSame(['#1', '#0', '#12', '@day700'], [$blocked['text'], $sent['text'], $total['text'], $last['text']]);
        $details = $table['rows'][0]['details'];
        self::assertNotNull($details);
        self::assertSame('[fact.bound|erp, erp-write]', $details['blocks'][1]['facts'][0]);
        // The row counts only the requests of the selected extension, and so does the list of its violations.
        self::assertSame(['/violations?period=24h&caller=news&destination=https%3A%2F%2Ferp.test', '/profiles?period=24h&profile=erp', '/profiles?period=24h&profile=erp-write'], array_column($details['links'], 'url'));
        // A summed-up destination cannot be searched for.
        self::assertSame(['[destination.folded]', []], [$table['rows'][1]['cells'][0]['name'], $table['rows'][1]['details']['links'] ?? null]);
    }

    public function testViolationsExplainTheRuleAndWhatToDo(): void
    {
        $row = new ViolationReport(
            'news',
            SubjectReport::KIND_EXTENSION,
            'News',
            new Destination(StatisticsEntry::HOST_PLAIN, 'intranet.test', 'https', 443),
            Reason::ADDRESS_INTERNAL,
            'private_ipv4',
            'erp',
            'high',
            5,
            2,
            1,
            10000,
            20000,
            20000,
            10000,
            11000,
        );
        $table = self::presenter()->violations(new ViewQuery(Period::Week, decision: 'deny', sort: 'lastViolation'), self::page([$row], 7200));
        self::assertSame(
            ['[column.level]', '[column.reason]', '[column.extension]', '[column.destination]', '[column.blocked]', '[column.sent]', '[column.firstViolation]', '[column.lastViolation]'],
            array_column($table['columns'], 'label'),
        );
        self::assertSame(['', '/violations?period=7d&decision=deny&sort=destination&direction=asc'], [$table['columns'][1]['sortUrl'], $table['columns'][3]['sortUrl']]);
        [$level, $reason, $caller, $destination, $blocked, $sent, $first, $last] = $table['rows'][0]['cells'];
        self::assertSame(['high', '[reason.address_forbidden.internal.name]', 'address_forbidden', true], [$level['level'], $reason['name'], $reason['detail'], $reason['header']]);
        // The title of the extension stands in the details, not in the narrow column.
        self::assertSame(['news', '', 'https://intranet.test', ''], [$caller['name'], $caller['detail'], $destination['name'], $destination['detail']]);
        self::assertSame(['#5', '#3', '@day10000', '[violation.earlier]', '@day20000'], [$blocked['text'], $sent['text'], $first['text'], $first['detail'], $last['text']]);
        self::assertSame('[details.toggle|[reason.address_forbidden.internal.name], news, https://intranet.test]', $table['rows'][0]['name']);
        self::assertSame(
            [
                'blocks' => [
                    [
                        'title' => '[details.what]',
                        'texts' => ['[reason.address_forbidden.internal.what]'],
                        'facts' => [
                            '[fact.sentThenBlocked|@11000|#3|@20000|#5]',
                            '[fact.unverifiable|#1]',
                            '[fact.profile|erp]',
                            '[fact.class|private_ipv4]',
                            '[fact.named|[column.extension]|news|News]',
                        ],
                    ],
                    ['title' => '[details.next]', 'texts' => ['[reason.address_forbidden.internal.bound.next]'], 'facts' => []],
                    ['title' => '[details.where]', 'texts' => ['[reason.where]', '[reason.test]'], 'facts' => []],
                ],
                'links' => [
                    ['url' => '/destinations?period=7d&caller=news', 'label' => '[link.requestsOf|news]', 'external' => false],
                    ['url' => '/profiles?period=7d&profile=erp', 'label' => '[link.profile|erp]', 'external' => false],
                    ['url' => Manual::Reasons->url('en'), 'label' => '[link.reason]', 'external' => true],
                ],
            ],
            $table['rows'][0]['details'],
        );
    }

    /** @param list<string> $texts what happened, what to do next and how to test it */
    #[DataProvider('explanations')]
    public function testAViolationIsExplainedForItsKindOfConnection(string $scheme, int $port, string $reason, string $profile, array $texts, Manual $manual, string $addressClass = ''): void
    {
        $row     = new ViolationReport('news', SubjectReport::KIND_EXTENSION, 'News', new Destination(StatisticsEntry::HOST_PLAIN, 'files.test', $scheme, $port), $reason, $addressClass, $profile, 'medium', 1, 0, 0, 10, 20, 20);
        $details = self::presenter()->violations(new ViewQuery(), self::page([$row]))['rows'][0]['details'] ?? ['blocks' => [], 'links' => []];
        self::assertSame($texts, [$details['blocks'][0]['texts'][0] ?? '', $details['blocks'][1]['texts'][0] ?? '', $details['blocks'][2]['texts'][1] ?? '']);
        self::assertContains($manual->url('en'), array_column($details['links'], 'url'));
    }

    /** @return iterable<string,array{0:string,1:int,2:string,3:string,4:list<string>,5:Manual,6?:string}> */
    public static function explanations(): iterable
    {
        yield 'request without a profile' => ['https', 443, Reason::ADDRESS_LOCAL, '', ['[reason.address_forbidden.local.what]', '[reason.address_forbidden.local.next]', '[reason.test]'], Manual::Reasons];

        yield 'request with a profile' => ['https', 443, Reason::ADDRESS_LOCAL, 'erp', ['[reason.address_forbidden.local.what]', '[reason.address_forbidden.local.bound.next]', '[reason.test]'], Manual::Reasons];

        yield 'request that does not fit its profile' => ['https', 443, 'endpoint_mismatch', 'erp', ['[reason.endpoint_mismatch.what]', '[reason.endpoint_mismatch.next]', '[reason.test]'], Manual::Reasons];

        yield 'connection that does not fit its profile' => ['sftp', 22, 'endpoint_mismatch', 'files', ['[reason.endpoint_mismatch.connection.what]', '[reason.endpoint_mismatch.connection.next]', '[profile.test|files]'], Manual::ConnectionReasons];

        yield 'connection to a forbidden address' => ['tcp', 5672, Reason::ADDRESS_INTERNAL, 'files', ['[reason.address_forbidden.internal.what]', '[reason.address_forbidden.internal.bound.next]', '[profile.test|files]'], Manual::ConnectionReasons];

        yield 'request to an address that no profile can allow' => ['https', 443, Reason::ADDRESS_LOCAL, '', ['[reason.address_forbidden.local.what]', '[reason.address_forbidden.local.never.next]', '[reason.test]'], Manual::Reasons, 'unspecified_or_this_network'];

        yield 'connection through an expired profile' => ['ftps', 990, 'grant_invalid', 'files', ['[reason.grant_invalid.connection.what]', '[reason.grant_invalid.connection.next]', '[profile.test|files]'], Manual::ConnectionReasons];
    }

    public function testAnUnknownCallerAndDestinationAreExplainedInTheDetails(): void
    {
        $row                                    = new ViolationReport('.unknown', SubjectReport::KIND_UNKNOWN, '', new Destination(StatisticsEntry::HOST_NONE, '', '', 0), 'option_forbidden', '', '', 'low', 1, 0, 0, 10, 20, 20);
        $table                                  = self::presenter()->violations(new ViewQuery(), self::page([$row]));
        [, , $caller, $destination, , , $first] = $table['rows'][0]['cells'];
        self::assertSame(['[caller.unknown]', '', '[destination.unknown]', '', ''], [$caller['name'], $caller['detail'], $destination['name'], $destination['detail'], $first['detail']]);
        self::assertSame(
            [
                '[fact.blocked|#1|@20]',
                '[fact.named|[column.extension]|[caller.unknown]|[caller.unknown.detail]]',
                '[fact.named|[column.destination]|[destination.unknown]|[destination.unknown.detail]]',
            ],
            $table['rows'][0]['details']['blocks'][0]['facts'] ?? null,
        );
        self::assertSame(['[link.requestsOf|[caller.unknown]]', '[link.reason]'], array_column($table['rows'][0]['details']['links'] ?? [], 'label'));
    }

    #[DataProvider('courses')]
    public function testTheCourseTellsWhetherTheRequestsAreStillSent(int $blocked, int $sent, int $blockedUntil, int $sentSince, int $sentUntil, string $expected): void
    {
        $row   = new ViolationReport('news', SubjectReport::KIND_EXTENSION, '', new Destination(StatisticsEntry::HOST_PLAIN, 'a.test', 'https', 443), 'endpoint_mismatch', '', '', 'low', $blocked, $sent, 0, 100, 900, $blockedUntil, $sentSince, $sentUntil);
        $table = self::presenter()->violations(new ViewQuery(), self::page([$row]));
        self::assertSame($expected, $table['rows'][0]['details']['blocks'][0]['facts'][0] ?? null);
    }

    /** @return iterable<string,array{int,int,int,int,int,string}> */
    public static function courses(): iterable
    {
        yield 'only blocked' => [4, 0, 900, 0, 0, '[fact.blocked|#4|@900]'];

        yield 'only sent' => [0, 4, 0, 100, 900, '[fact.sent|#4|@100]'];

        yield 'blocked, then sent after a switch to observe mode' => [4, 2, 500, 600, 900, '[fact.blockedThenSent|@500|#4|@600|#2]'];

        yield 'sent, then blocked after the switch to enforce mode' => [4, 2, 900, 100, 500, '[fact.sentThenBlocked|@500|#2|@900|#4]'];

        yield 'blocked and sent in the same second' => [4, 2, 500, 500, 900, '[fact.blockedThenSent|@500|#4|@500|#2]'];
    }

    public function testRequestsThatCouldNotBeCheckedAreNamedBesideViolationsOfARule(): void
    {
        $facts = static function (int $wouldDeny, int $unverifiable): array {
            $row = new ViolationReport('news', SubjectReport::KIND_EXTENSION, '', new Destination(StatisticsEntry::HOST_PLAIN, 'a.test', 'https', 443), 'endpoint_mismatch', '', '', 'low', 0, $wouldDeny, $unverifiable, 100, 900, 0, 100, 900);

            return self::presenter()->violations(new ViewQuery(), self::page([$row]))['rows'][0]['details']['blocks'][0]['facts'] ?? [];
        };
        self::assertContains('[fact.unverifiable|#3]', $facts(2, 3));
        // Alone they are what "Sent anyway" counts: the line would repeat the figure.
        self::assertNotContains('[fact.unverifiable|#3]', $facts(0, 3));
        self::assertSame([], array_filter($facts(2, 0), static fn (string $fact): bool => str_starts_with($fact, '[fact.unverifiable')));
    }

    public function testColumnsWithFiguresAreAlignedAsFigures(): void
    {
        $numeric = static fn (array $table): array => array_keys(array_filter(array_column($table['columns'], 'numeric', 'label')));
        $figures = ['[column.blocked]', '[column.sent]'];
        self::assertSame($figures, $numeric(self::presenter()->violations(new ViewQuery(), self::page([]))));
        self::assertSame($figures, $numeric(self::presenter()->violations(new ViewQuery(), self::page([]), short: true)));
        $figures[] = '[column.total]';
        self::assertSame($figures, $numeric(self::presenter()->extensions(new ViewQuery(), self::page([]))));
        self::assertSame($figures, $numeric(self::presenter()->destinations(new ViewQuery(), self::page([]))));
        self::assertSame($figures, $numeric(self::presenter()->profiles(new ViewQuery(), self::page([]))));
    }

    public function testADestinationWithoutViolationsHasNoLinkToThem(): void
    {
        $facts = new UsageFacts([Entries::entry(['host' => 'erp.test', 'firstSeen' => 0])]);
        $erp   = new Destination(StatisticsEntry::HOST_PLAIN, 'erp.test', 'https', 443);
        $table = self::presenter()->destinations(new ViewQuery(), self::page([new SubjectReport($erp->key(), $erp->mode, '', $facts, (new RiskAssessor())->assess($facts), $erp)]));
        self::assertSame([], $table['rows'][0]['details']['links'] ?? null);
        // An unknown time is left out instead of being shown as 1970.
        self::assertSame(['[fact.withoutProfile|#1]', '[fact.last|@2000]'], $table['rows'][0]['details']['blocks'][1]['facts'] ?? null);
    }

    /** What goes on in the first hour of a period often went on before it. */
    public function testWhatFallsIntoTheFirstHourWithCountersMayHaveBegunBefore(): void
    {
        $destination = new Destination(StatisticsEntry::HOST_PLAIN, 'a.test', 'https', 443);
        $texts       = static function (int $firstSeen, int $firstHour) use ($destination): array {
            $sent    = new ViolationReport('news', SubjectReport::KIND_EXTENSION, '', $destination, 'endpoint_mismatch', '', '', 'low', 0, 1, 0, $firstSeen, 20000, 0, $firstSeen, 20000);
            $row     = self::presenter()->violations(new ViewQuery(), self::page([$sent], $firstHour))['rows'][0];
            $facts   = new UsageFacts([Entries::entry(['host' => 'a.test', 'profileId' => 'erp', 'firstSeen' => $firstSeen, 'lastSeen' => 20000])]);
            $risk    = (new RiskAssessor())->assess($facts);
            $figures = [
                self::presenter()->extensions(new ViewQuery(), self::page([new SubjectReport('news', SubjectReport::KIND_EXTENSION, '', $facts, $risk)], $firstHour)),
                self::presenter()->destinations(new ViewQuery(), self::page([new SubjectReport($destination->key(), $destination->mode, '', $facts, $risk, $destination)], $firstHour)),
                self::presenter()->profiles(new ViewQuery(), self::page([new ProfileReport('erp', true, new Profile(Profile::KIND_ENDPOINT, 'https://a.test'), [ProfileReport::STATUS_OK], $facts)], $firstHour)),
            ];

            return [
                $row['cells'][6]['detail'],
                $row['details']['blocks'][0]['facts'][0] ?? null,
                ...array_map(static fn (array $table): array => array_values(preg_grep('/^\[fact\.(first|last)\|/', array_merge(...array_column($table['rows'][0]['details']['blocks'] ?? [], 'facts'))) ?: []), $figures),
            ];
        };
        $figures = static fn (string $first): array => array_fill(0, 3, ['[fact.first|' . $first . ']', '[fact.last|@20000]']);
        self::assertSame(['[violation.earlier]', '[fact.sent|#1|@10799 [violation.earlier]]', ...$figures('@10799 [violation.earlier]')], $texts(10799, 7200));
        self::assertSame(['', '[fact.sent|#1|@10800]', ...$figures('@10800')], $texts(10800, 7200));
        // Without a stored hour nothing is known about the time before.
        self::assertSame(['', '[fact.sent|#1|@10799]', ...$figures('@10799')], $texts(10799, 0));
    }

    /** The advice for an internal address is to create a profile. The row tells when there is one that the extension does not use. */
    public function testAViolationWithoutAProfileNamesTheProfilesOfItsDestination(): void
    {
        $details = static function (string $profile, array $profiles): array {
            $row = new ViolationReport('news', SubjectReport::KIND_EXTENSION, '', new Destination(StatisticsEntry::HOST_PLAIN, 'intranet.test', 'https', 443), Reason::ADDRESS_INTERNAL, '', $profile, 'low', 1, 0, 0, 10, 20, 20, profiles: $profiles);

            return self::presenter()->violations(new ViewQuery(caller: 'news'), self::page([$row]))['rows'][0]['details'] ?? ['blocks' => [], 'links' => []];
        };
        $unused = $details('', ['intranet', 'intranet-write']);
        self::assertSame(['[fact.blocked|#1|@20]', '[fact.unused|intranet, intranet-write]'], $unused['blocks'][0]['facts'] ?? null);
        self::assertSame(['/destinations?period=24h&caller=news', '/profiles?period=24h&profile=intranet', '/profiles?period=24h&profile=intranet-write', Manual::Reasons->url('en')], array_column($unused['links'], 'url'));
        $used = $details('intranet', []);
        self::assertSame(['[fact.blocked|#1|@20]', '[fact.profile|intranet]'], $used['blocks'][0]['facts'] ?? null);
        self::assertSame(['/destinations?period=24h&caller=news', '/profiles?period=24h&profile=intranet', Manual::Reasons->url('en')], array_column($used['links'], 'url'));
    }

    public function testTheOverviewShowsAShortTableWithoutSorting(): void
    {
        $row   = new ViolationReport('news', SubjectReport::KIND_EXTENSION, 'News', new Destination(StatisticsEntry::HOST_PLAIN, 'a.test', 'https', 443), 'endpoint_mismatch', '', '', 'low', 1, 0, 0, 10, 20, 20);
        $table = self::presenter()->violations(new ViewQuery(), self::page([$row]), short: true);
        self::assertSame(['[column.level]', '[column.reason]', '[column.extension]', '[column.destination]', '[column.blocked]', '[column.sent]', '[column.lastViolation]'], array_column($table['columns'], 'label'));
        self::assertSame([''], array_values(array_unique(array_column($table['columns'], 'sortUrl'))));
        self::assertCount(7, $table['rows'][0]['cells']);
        self::assertSame('@day20', $table['rows'][0]['cells'][6]['text']);
    }

    public function testProfilesShowTheirStateOwnerAndObservedUse(): void
    {
        $facts = new UsageFacts(
            [
                Entries::entry(['profileId' => 'erp', 'hits' => 9]),
                Entries::entry(['profileId' => 'erp', 'decision' => 'deny', 'reasonCode' => 'redirect_forbidden', 'hits' => 2]),
            ],
        );
        $table = self::presenter()->profiles(
            new ViewQuery(Period::Week, caller: 'news'),
            self::page(
                [
                    new ProfileReport('erp', true, new Profile(Profile::KIND_ENDPOINT, 'https://erp.test', 'Team', 'Orders', '2026-11-01', 5000, ['GET', 'POST'], 'none'), [ProfileReport::STATUS_EXPIRES_SOON, ProfileReport::STATUS_REVIEW_DUE], $facts),
                    new ProfileReport('gone', true, new Profile(Profile::KIND_ENDPOINT, 'https://old.test', 'Team', 'Old', '', 100, ['GET'], 'same-origin'), [ProfileReport::STATUS_EXPIRED], new UsageFacts(), false),
                    new ProfileReport('removed', false, new Profile(Profile::KIND_ENDPOINT), [ProfileReport::STATUS_NOT_CONFIGURED], new UsageFacts([Entries::entry(['profileId' => 'removed'])])),
                    new ProfileReport('past', true, new Profile(Profile::KIND_ENDPOINT, 'https://old.test', 'Team', 'Old', '', 100, ['GET'], 'same-origin'), [ProfileReport::STATUS_EXPIRED], $facts, false),
                ],
            ),
        );
        self::assertSame(['[column.profile]', '[column.status]', '[column.owner]', '[column.reviewAfter]', '[column.expiresAt]', '[column.blocked]', '[column.sent]', '[column.total]'], array_column($table['columns'], 'label'));
        [$name, $status, $owner, $review, $expires, $blocked, $sent, $total] = $table['rows'][0]['cells'];
        self::assertSame(['erp', 'https://erp.test', true, 'Team', 'Orders'], [$name['name'], $name['detail'], $name['header'], $owner['text'], $owner['detail']]);
        self::assertSame([['class' => 'warning', 'label' => '[status.expires_soon]'], ['class' => 'info', 'label' => '[status.review_due]']], $status['badges']);
        self::assertSame(['2026-11-01', '@day5000', '#2', '#0', '#11'], [$review['text'], $expires['text'], $blocked['text'], $sent['text'], $total['text']]);
        self::assertSame(['time', 'time'], [$review['type'], $expires['type']]);
        $details = $table['rows'][0]['details'];
        self::assertNotNull($details);
        self::assertSame(['[status.expires_soon.next]', '[status.review_due.next]'], $details['blocks'][0]['texts']);
        self::assertSame(['title' => '[details.profile]', 'texts' => [], 'facts' => ['[fact.kind.endpoint]', '[fact.methods|GET, POST]', '[fact.redirects|none]']], $details['blocks'][1]);
        // A profile lists no profile, but the extensions that used it.
        self::assertSame(['[fact.extensions|[list.item|news|#11]]', '[fact.first|@1000]', '[fact.last|@2000]'], $details['blocks'][2]['facts']);
        self::assertSame(['/violations?period=7d&caller=news&profile=erp', Manual::Endpoints->url('en')], array_column($details['links'], 'url'));

        // Without a decision from before the expiry nobody can tell the use of a profile: no zeros, and no section with figures.
        self::assertSame(['[profile.noDate]', '[profile.notCountable]', '[profile.notCountable]', '[profile.notCountable]'], [$table['rows'][1]['cells'][3]['text'], ...array_column(array_slice($table['rows'][1]['cells'], 5), 'text')]);
        self::assertCount(2, $table['rows'][1]['details']['blocks'] ?? []);
        self::assertSame(['[status.expired.next]'], $table['rows'][1]['details']['blocks'][0]['texts'] ?? null);
        // What was counted before the expiry, or from an older client, stays visible, and the text says what it cannot tell.
        self::assertSame(['#2', '#0', '#11'], array_column(array_slice($table['rows'][3]['cells'], 5), 'text'));
        self::assertSame(['[status.expired.next]'], $table['rows'][3]['details']['blocks'][0]['texts'] ?? null);
        self::assertSame(['[fact.extensions|[list.item|news|#11]]', '[fact.first|@1000]', '[fact.last|@2000]'], $table['rows'][3]['details']['blocks'][2]['facts'] ?? null);
        // Of a profile that is no longer configured only its use is known.
        self::assertSame([['[status.not_configured.next]'], []], [$table['rows'][2]['details']['blocks'][0]['texts'] ?? null, $table['rows'][2]['details']['blocks'][1]['texts'] ?? null]);
        self::assertSame('[profile.noDate]', $table['rows'][2]['cells'][4]['text']);
        self::assertSame([Manual::Endpoints->url('en')], array_column($table['rows'][2]['details']['links'] ?? [], 'url'));
    }

    /** "Nothing to do" would hide that the profile no longer works. */
    public function testAProfileWithoutADueDateStillPointsToItsViolations(): void
    {
        $next = static fn (string $decision, string $status = ProfileReport::STATUS_OK): mixed => self::presenter()->profiles(
            new ViewQuery(),
            self::page([new ProfileReport('erp', true, new Profile(Profile::KIND_ENDPOINT, 'https://erp.test'), [$status], new UsageFacts([Entries::entry(['profileId' => 'erp', 'decision' => $decision])]))]),
        )['rows'][0]['details']['blocks'][0]['texts'] ?? null;
        self::assertSame(['[status.ok.next]'], $next('allow'));
        foreach (['deny', 'would_deny', 'unverifiable'] as $decision) {
            self::assertSame(['[status.ok.violations.next]'], $next($decision), $decision);
        }
        self::assertSame(['[status.review_due.next]'], $next('deny', ProfileReport::STATUS_REVIEW_DUE));
    }

    public function testConnectionProfilesShowTheirPortsTheirTestAndTheirUseAfterTheExpiry(): void
    {
        $use   = static fn (string $scheme, int $port): UsageFacts => new UsageFacts([Entries::entry(['scheme' => $scheme, 'port' => $port, 'profileId' => 'files', 'decision' => 'deny', 'reasonCode' => 'grant_invalid', 'hits' => 3])]);
        $table = self::presenter()->profiles(
            new ViewQuery(),
            self::page(
                [
                    new ProfileReport('files', true, new Profile(Profile::KIND_CONNECTION, 'ftpes://files.test:21', 'Team', 'Orders', '', 100, dataPorts: [50000, 50100]), [ProfileReport::STATUS_EXPIRED, ProfileReport::STATUS_UNUSED], $use('ftpes', 21)),
                    new ProfileReport('queue', true, new Profile(Profile::KIND_CONNECTION, 'tcp://queue.test:5672'), [ProfileReport::STATUS_OK], new UsageFacts()),
                    new ProfileReport('removed', false, new Profile(Profile::KIND_CONNECTION), [ProfileReport::STATUS_NOT_CONFIGURED], $use('sftp', 22)),
                ],
            ),
        );
        self::assertSame(['files', 'ftpes://files.test:21'], [$table['rows'][0]['cells'][0]['name'], $table['rows'][0]['cells'][0]['detail']]);
        // The use of a connection profile is counted after its expiry too, so its figures stay.
        self::assertSame(['#3', '#0', '#3'], array_column(array_slice($table['rows'][0]['cells'], 5), 'text'));
        $blocks = $table['rows'][0]['details']['blocks'] ?? [];
        self::assertSame(['[status.expired.counted.next]', '[status.unused.next]'], $blocks[0]['texts']);
        self::assertSame(['title' => '[details.profile]', 'texts' => ['[profile.test|files]'], 'facts' => ['[fact.kind.connection]', '[fact.dataPorts|50000|50100]']], $blocks[1]);
        self::assertSame('[details.figures]', $blocks[2]['title']);
        self::assertSame(['[fact.kind.connection]'], $table['rows'][1]['details']['blocks'][1]['facts'] ?? null);
        // A profile that is in force and was not used shows zeros, not "not countable".
        self::assertSame(['#0', '#0', '#0'], array_column(array_slice($table['rows'][1]['cells'], 5), 'text'));
        self::assertSame(['/violations?period=24h&profile=files', Manual::Connections->url('en')], array_column($table['rows'][0]['details']['links'] ?? [], 'url'));
        self::assertSame([Manual::Connections->url('en')], array_column($table['rows'][1]['details']['links'] ?? [], 'url'));
        // Of a removed profile its counters tell the kind.
        self::assertSame([['[status.not_configured.next]'], '[details.figures]'], [$table['rows'][2]['details']['blocks'][0]['texts'] ?? null, $table['rows'][2]['details']['blocks'][1]['title'] ?? null]);
        self::assertContains(Manual::Connections->url('en'), array_column($table['rows'][2]['details']['links'] ?? [], 'url'));
    }

    /**
     * @template R
     *
     * @param list<R> $rows
     *
     * @return ResultPage<R>
     */
    private static function page(array $rows, int $firstHour = 0): ResultPage
    {
        return ResultPage::of($rows, 1, 25, new PeriodFacts(2000, firstHour: $firstHour));
    }

    private static function presenter(): ListPresenter
    {
        $labels  = new KeyLabels();
        $wording = new Wording($labels);

        return new ListPresenter($labels, $wording, new Tables($labels, new RouteLinks(), $wording));
    }
}
