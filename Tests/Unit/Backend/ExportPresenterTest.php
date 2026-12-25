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
use Netresearch\NrHttpGuard\Backend\View\ExportPresenter;
use Netresearch\NrHttpGuard\Backend\View\LinksInterface;
use Netresearch\NrHttpGuard\Backend\View\Wording;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportPresenterTest extends TestCase
{
    /** 2026-10-09T12:20:00Z and one day earlier. */
    private const CONTEXT = ['site' => 'Städtische Bühnen – Köln', 'from' => 1_791_462_000, 'until' => 1_791_548_400, 'mode' => 'enforce', 'revision' => 'abc123'];

    private const PSEUDONYM = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private const LAST_COLUMNS = ['analysis_complete', 'site', 'exported_at_utc', 'period_start_utc', 'period_end_utc', 'filter', 'guard_mode_now', 'policy_revision_now'];

    public function testEveryRowSaysWhereItComesFrom(): void
    {
        $row   = self::subject('news', new UsageFacts([Entries::entry()]));
        $query = new ViewQuery(Period::Week, caller: 'news', decision: 'sent_anyway', search: 'erp', sort: 'total', page: 4);
        $file  = self::presenter()->file(LinksInterface::VIEW_EXTENSIONS, $query, self::page([$row], true), self::CONTEXT);
        self::assertSame(self::LAST_COLUMNS, array_slice($file['header'], -8));
        self::assertSame(
            // Sorting and page do not select rows, so that they are no part of the filter.
            ['no', 'Städtische Bühnen – Köln', '2026-10-09T12:20:00Z', '2026-10-08T12:20:00Z', '2026-10-09T12:20:00Z', 'caller=news decision=sent_anyway search=erp', 'enforce', 'abc123'],
            array_slice($file['rows'][0], -8),
        );
        // The selection of one destination is written in full, like the destination itself.
        $exact = self::presenter()->file(LinksInterface::VIEW_EXTENSIONS, new ViewQuery(profile: 'erp', destination: 'https://' . self::PSEUDONYM), self::page([$row]), self::CONTEXT);
        self::assertSame('profile=erp destination=https://' . self::PSEUDONYM, $exact['rows'][0][count($exact['header']) - 3]);
        $complete = self::presenter()->file(LinksInterface::VIEW_EXTENSIONS, new ViewQuery(), self::page([$row]), self::CONTEXT);
        self::assertSame(['yes', ''], [$complete['rows'][0][count($complete['header']) - 8], $complete['rows'][0][count($complete['header']) - 3]]);
        // Counters that begin late in the period make the file incomplete as well.
        $late = self::presenter()->file(LinksInterface::VIEW_EXTENSIONS, new ViewQuery(), ResultPage::of([$row], 1, 1000, new PeriodFacts(2000, covered: false, firstHour: 1800)), self::CONTEXT);
        self::assertSame('no', $late['rows'][0][count($late['header']) - 8]);
        self::assertStringEndsWith('-incomplete.csv', $late['name']);
    }

    /** @param LinksInterface::VIEW_* $view */
    #[DataProvider('names')]
    public function testTheFileNameTellsFilesOfSeveralInstallationsAndDaysApart(string $site, string $view, Period $period, bool $truncated, string $name): void
    {
        self::assertSame($name, self::presenter()->file($view, new ViewQuery($period), self::page([], $truncated), ['site' => $site] + self::CONTEXT)['name']);
    }

    public function testTheNameOfAFilteredFileSaysSo(): void
    {
        $name = static fn (ViewQuery $query, bool $truncated = false): string => self::presenter()->file(LinksInterface::VIEW_EXTENSIONS, $query, self::page([], $truncated), ['site' => 'Shop'] + self::CONTEXT)['name'];
        foreach ([new ViewQuery(caller: 'news'), new ViewQuery(profile: 'erp'), new ViewQuery(destination: 'https://erp.test'), new ViewQuery(decision: 'deny'), new ViewQuery(level: 'high'), new ViewQuery(binding: 'with'), new ViewQuery(search: 'x')] as $query) {
            self::assertSame('http-guard-shop-extensions-24h-2026-10-09-filtered.csv', $name($query));
        }
        self::assertSame('http-guard-shop-extensions-24h-2026-10-09-filtered-incomplete.csv', $name(new ViewQuery(search: 'x'), true));
        // Sorting leaves out nothing.
        self::assertSame('http-guard-shop-extensions-24h-2026-10-09.csv', $name(new ViewQuery(sort: 'total')));
    }

    /** @return iterable<string,array{string,string,Period,bool,string}> */
    public static function names(): iterable
    {
        yield 'umlauts and punctuation' => ['Städtische Bühnen – Köln', LinksInterface::VIEW_VIOLATIONS, Period::Month, false, 'http-guard-staedtische-buehnen-koeln-violations-30d-2026-10-09.csv'];

        yield 'incomplete analysis' => ['Shop', LinksInterface::VIEW_PROFILES, Period::Day, true, 'http-guard-shop-profiles-24h-2026-10-09-incomplete.csv'];

        yield 'no site name' => ['', LinksInterface::VIEW_EXTENSIONS, Period::Day, false, 'http-guard-extensions-24h-2026-10-09.csv'];

        yield 'a name that would leave the header of the response' => ["x\"; evil=\"\r\nSet-Cookie: a", LinksInterface::VIEW_EXTENSIONS, Period::Day, false, 'http-guard-x-evil-set-cookie-a-extensions-24h-2026-10-09.csv'];

        yield 'a capital umlaut' => ['Öffentlicher Dienst', LinksInterface::VIEW_EXTENSIONS, Period::Day, false, 'http-guard-oeffentlicher-dienst-extensions-24h-2026-10-09.csv'];

        yield 'punctuation around the name' => ['(Shop)', LinksInterface::VIEW_EXTENSIONS, Period::Day, false, 'http-guard-shop-extensions-24h-2026-10-09.csv'];

        yield 'a long name keeps 40 characters' => [str_repeat('a', 45), LinksInterface::VIEW_EXTENSIONS, Period::Day, false, 'http-guard-' . str_repeat('a', 40) . '-extensions-24h-2026-10-09.csv'];

        yield 'a long name is cut without a trailing hyphen' => [str_repeat('a', 39) . ' bcd', LinksInterface::VIEW_EXTENSIONS, Period::Day, false, 'http-guard-' . str_repeat('a', 39) . '-extensions-24h-2026-10-09.csv'];
    }

    public function testViolationsAreExportedWithCodesAndUnshortenedDestinations(): void
    {
        $row = new ViolationReport('news', SubjectReport::KIND_EXTENSION, 'News', new Destination(StatisticsEntry::HOST_HMAC, self::PSEUDONYM, 'https', 8443), Reason::ADDRESS_INTERNAL, 'private_ipv4', 'erp', 'high', 5, 2, 1, 1000, 2000);
        self::assertSame(
            [
                'level'               => 'high',
                'reason_code'         => 'address_forbidden',
                'reason'              => '[reason.address_forbidden.internal.name]',
                'address_class'       => 'private_ipv4',
                'extension'           => 'news',
                'extension_kind'      => 'extension',
                'extension_title'     => 'News',
                'destination'         => 'https://' . self::PSEUDONYM . ':8443',
                'destination_kind'    => 'hmac',
                'scheme'              => 'https',
                'port'                => 8443,
                'profile'             => 'erp',
                'violations'          => 8,
                'blocked'             => 5,
                'sent_anyway'         => 3,
                'sent_rule_violated'  => 2,
                'sent_not_checkable'  => 1,
                'first_violation_utc' => '1970-01-01T00:16:40Z',
                'last_violation_utc'  => '1970-01-01T00:33:20Z',
            ],
            self::row(LinksInterface::VIEW_VIOLATIONS, $row),
        );
        // A request that was refused before its target was read has neither a destination nor a port.
        $none = self::row(LinksInterface::VIEW_VIOLATIONS, new ViolationReport('news', SubjectReport::KIND_EXTENSION, '', new Destination(StatisticsEntry::HOST_NONE, '', '', 0), 'option_forbidden', '', '', 'low', 1, 0, 0, 1000, 2000));
        self::assertSame(['', 'none', '', ''], [$none['destination'], $none['destination_kind'], $none['scheme'], $none['port']]);
    }

    public function testExtensionsAndDestinationsAreExportedWithTheirFigures(): void
    {
        $facts = new UsageFacts(
            [
                Entries::entry(['scheme' => 'http', 'port' => 80, 'hits' => 5, 'firstSeen' => 1000, 'lastSeen' => 5000]),
                Entries::violation('endpoint_mismatch', true, 'unknown', 3),
                Entries::violation('endpoint_mismatch', false, 'unknown', 2),
                Entries::entry(['caller' => 'shop', 'decision' => 'unverifiable', 'guardMode' => 'observe', 'reasonCode' => 'resolution_unverified', 'profileId' => 'erp']),
            ],
        );
        $figures = [
            'decisions'          => 11,
            'allowed'            => 5,
            'blocked'            => 3,
            'sent_anyway'        => 3,
            'sent_rule_violated' => 2,
            'sent_not_checkable' => 1,
            'sent_unencrypted'   => 5,
            'without_profile'    => 10,
            'first_decision_utc' => '1970-01-01T00:16:40Z',
            'last_decision_utc'  => '1970-01-01T01:23:20Z',
            'last_violation_utc' => '1970-01-01T00:33:20Z',
        ];
        self::assertSame(
            ['extension' => 'news', 'extension_kind' => 'extension', 'extension_title' => 'News', 'level' => 'medium', 'level_reasons' => 'endpoint_mismatch resolution_unverified cleartext', 'destinations' => 2] + $figures,
            self::row(LinksInterface::VIEW_EXTENSIONS, self::subject('news', $facts)),
        );
        $destination = new Destination(StatisticsEntry::HOST_PLAIN, 'erp.test', 'https', 443);
        self::assertSame(
            ['destination' => 'https://erp.test', 'destination_kind' => 'plain', 'scheme' => 'https', 'port' => 443, 'profiles' => 'erp erp-write', 'level' => 'medium', 'level_reasons' => 'endpoint_mismatch resolution_unverified cleartext', 'extensions' => 'news:10 shop:1'] + $figures,
            self::row(LinksInterface::VIEW_DESTINATIONS, new SubjectReport($destination->key(), 'plain', '', $facts, (new RiskAssessor())->assess($facts), $destination, ['erp', 'erp-write'])),
        );
        // The complete pseudonym, so that files of several days can be compared.
        $hidden = new Destination(StatisticsEntry::HOST_HMAC, self::PSEUDONYM, 'https', 443);
        self::assertSame('https://' . self::PSEUDONYM, self::row(LinksInterface::VIEW_DESTINATIONS, new SubjectReport($hidden->key(), 'hmac', '', $facts, (new RiskAssessor())->assess($facts), $hidden))['destination']);
        // A point in time that does not exist is an empty field.
        $calm = self::row(LinksInterface::VIEW_EXTENSIONS, self::subject('news', new UsageFacts([Entries::entry()])));
        self::assertSame(['none', '', ''], [$calm['level'], $calm['level_reasons'], $calm['last_violation_utc']]);
    }

    public function testAnExpiredProfileWithoutADecisionIsExportedWithEmptyFigures(): void
    {
        $facts = new UsageFacts([Entries::entry(['profileId' => 'erp', 'hits' => 9])]);
        $used  = self::row(LinksInterface::VIEW_PROFILES, new ProfileReport('erp', true, new Profile(Profile::KIND_ENDPOINT, 'https://erp.test', 'Team', 'Orders', '2026-11-01', 5000, ['GET', 'POST'], 'none'), [ProfileReport::STATUS_EXPIRES_SOON, ProfileReport::STATUS_REVIEW_DUE], $facts));
        self::assertSame(
            [
                'profile'        => 'erp',
                'profile_kind'   => 'endpoint',
                'configured'     => 'yes',
                'status'         => 'expires_soon review_due',
                'address'        => 'https://erp.test',
                'owner'          => 'Team',
                'purpose'        => 'Orders',
                'methods'        => 'GET POST',
                'redirects'      => 'none',
                'data_ports'     => '',
                'review_after'   => '2026-11-01',
                'expires_at_utc' => '1970-01-01T01:23:20Z',
                'extensions'     => 'news:9',
                'decisions'      => 9,
            ],
            array_slice($used, 0, 14),
        );
        $expired = self::row(LinksInterface::VIEW_PROFILES, new ProfileReport('gone', true, new Profile(Profile::KIND_ENDPOINT, 'https://erp.test', 'Team', 'Orders', '', 100, ['GET'], 'none'), [ProfileReport::STATUS_EXPIRED], new UsageFacts(), false));
        self::assertSame([''], array_values(array_unique(array_slice($expired, 13))));
        // A profile that is in force and was not used has figures: zeros.
        $unused = self::row(LinksInterface::VIEW_PROFILES, new ProfileReport('idle', true, new Profile(Profile::KIND_ENDPOINT, 'https://erp.test', 'Team', 'Orders', '', 0, ['GET'], 'none'), [ProfileReport::STATUS_UNUSED], new UsageFacts()));
        self::assertSame(['unused', 0, 0, 0], [$unused['status'], $unused['decisions'], $unused['allowed'], $unused['blocked']]);
        // What was counted before the expiry is exported.
        $before = self::row(LinksInterface::VIEW_PROFILES, new ProfileReport('gone', true, new Profile(Profile::KIND_ENDPOINT, 'https://erp.test', 'Team', 'Orders', '', 100, ['GET'], 'none'), [ProfileReport::STATUS_EXPIRED], $facts, false));
        self::assertSame(['expired', 9, 9, 0], [$before['status'], $before['decisions'], $before['allowed'], $before['blocked']]);
        self::assertSame('no', self::row(LinksInterface::VIEW_PROFILES, new ProfileReport('removed', false, new Profile(Profile::KIND_ENDPOINT), [ProfileReport::STATUS_NOT_CONFIGURED], $facts))['configured']);
    }

    public function testConnectionProfilesAreExportedWithTheirPortsAndTheirUseAfterTheExpiry(): void
    {
        $facts   = new UsageFacts([Entries::entry(['profileId' => 'files', 'scheme' => 'ftpes', 'port' => 21, 'decision' => 'deny', 'reasonCode' => 'grant_invalid', 'hits' => 4])]);
        $expired = self::row(LinksInterface::VIEW_PROFILES, new ProfileReport('files', true, new Profile(Profile::KIND_CONNECTION, 'ftpes://files.test:21', 'Team', 'Orders', '', 100, dataPorts: [50000, 50100]), [ProfileReport::STATUS_EXPIRED], $facts));
        self::assertSame(
            ['files', 'connection', 'expired', 'ftpes://files.test:21', '', '', '50000-50100', 'news:4', 4, 0, 4],
            array_map(static fn (string $column): int|string => $expired[$column], ['profile', 'profile_kind', 'status', 'address', 'methods', 'redirects', 'data_ports', 'extensions', 'decisions', 'allowed', 'blocked']),
        );
    }

    /**
     * The one row of a file, by column, without the constant columns at its end.
     *
     * @param LinksInterface::VIEW_* $view
     *
     * @return array<string,int|string>
     */
    private static function row(string $view, SubjectReport|ViolationReport|ProfileReport $row): array
    {
        $page = match (true) {
            $row instanceof SubjectReport   => self::page([$row]),
            $row instanceof ViolationReport => self::page([$row]),
            default                         => self::page([$row]),
        };
        $file = self::presenter()->file($view, new ViewQuery(), $page, self::CONTEXT);
        self::assertCount(count($file['header']), $file['rows'][0]);

        return array_slice(array_combine($file['header'], $file['rows'][0]), 0, -8);
    }

    private static function subject(string $caller, UsageFacts $facts): SubjectReport
    {
        return new SubjectReport($caller, SubjectReport::KIND_EXTENSION, 'News', $facts, (new RiskAssessor())->assess($facts));
    }

    /**
     * @template R
     *
     * @param list<R> $rows
     *
     * @return ResultPage<R>
     */
    private static function page(array $rows, bool $truncated = false): ResultPage
    {
        return ResultPage::of($rows, 1, 1000, new PeriodFacts(2000, 0, $truncated));
    }

    private static function presenter(): ExportPresenter
    {
        return new ExportPresenter(new Wording(new KeyLabels()));
    }
}
