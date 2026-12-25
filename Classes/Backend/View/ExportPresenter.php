<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use Netresearch\NrHttpGuard\Analysis\Destination;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\Reason;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\RiskFactor;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Analysis\UsageFacts;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Analysis\ViolationReport;

/**
 * The rows of a list for a CSV file. The file can be read without the module: column names are
 * English and stable, times are in UTC, and every row states the site, the period, the filter
 * and the policy that the figures belong to.
 *
 * @internal
 *
 * @phpstan-type Context array{site:string,from:int,until:int,mode:string,revision:string}
 * @phpstan-type File array{name:string,header:list<string>,rows:list<list<int|string>>}
 */
final readonly class ExportPresenter
{
    private const FIGURES = ['decisions', 'allowed', 'blocked', 'sent_anyway', 'sent_rule_violated', 'sent_not_checkable', 'sent_unencrypted', 'without_profile', 'first_decision_utc', 'last_decision_utc', 'last_violation_utc'];

    private const CONTEXT = ['analysis_complete', 'site', 'exported_at_utc', 'period_start_utc', 'period_end_utc', 'filter', 'guard_mode_now', 'policy_revision_now'];

    /** Arguments of a view that order its rows instead of selecting them. */
    private const ORDER = ['period', 'sort', 'direction', 'page'];

    public function __construct(private Wording $wording) {}

    /**
     * @param ResultPage<SubjectReport>|ResultPage<ViolationReport>|ResultPage<ProfileReport> $page
     * @param Context                                                                         $context
     *
     * @return File
     */
    public function file(string $view, ViewQuery $query, ResultPage $page, array $context): array
    {
        $header = match ($view) {
            LinksInterface::VIEW_EXTENSIONS   => ['extension', 'extension_kind', 'extension_title', 'level', 'level_reasons', 'destinations', ...self::FIGURES],
            LinksInterface::VIEW_DESTINATIONS => ['destination', 'destination_kind', 'scheme', 'port', 'profiles', 'level', 'level_reasons', 'extensions', ...self::FIGURES],
            LinksInterface::VIEW_PROFILES     => ['profile', 'profile_kind', 'configured', 'status', 'address', 'owner', 'purpose', 'methods', 'redirects', 'data_ports', 'review_after', 'expires_at_utc', 'extensions', ...self::FIGURES],
            default                           => ['level', 'reason_code', 'reason', 'address_class', 'extension', 'extension_kind', 'extension_title', 'destination', 'destination_kind', 'scheme', 'port', 'profile', 'violations', 'blocked', 'sent_anyway', 'sent_rule_violated', 'sent_not_checkable', 'first_violation_utc', 'last_violation_utc'],
        };
        $complete = !$page->facts->truncated && $page->facts->covered;
        $constant = [
            $complete ? 'yes' : 'no',
            $context['site'],
            $this->instant($context['until']),
            $this->instant($context['from']),
            $this->instant($context['until']),
            $this->filter($query),
            $context['mode'],
            $context['revision'],
        ];
        $rows = [];
        foreach ($page->rows as $row) {
            $rows[] = [...match (true) {
                $row instanceof ViolationReport => $this->violation($row),
                $row instanceof ProfileReport   => $this->profile($row),
                default                         => $this->subject($row),
            }, ...$constant];
        }

        return ['name' => $this->name($view, $query, !$complete, $context), 'header' => [...$header, ...self::CONTEXT], 'rows' => $rows];
    }

    /** @return list<int|string> */
    private function violation(ViolationReport $row): array
    {
        return [
            $row->level,
            Reason::code($row->reason),
            $this->wording->reason($row->reason),
            $row->addressClass,
            $row->caller,
            $row->kind,
            $row->title,
            $row->destination->address(true),
            $row->destination->mode,
            $row->destination->scheme,
            $this->port($row->destination),
            $row->profile,
            $row->total(),
            $row->blocked,
            $row->sentAnyway(),
            $row->wouldDeny,
            $row->unverifiable,
            $this->instant($row->firstSeen),
            $this->instant($row->lastSeen),
        ];
    }

    /** @return list<int|string> */
    private function subject(SubjectReport $row): array
    {
        $reasons = implode(' ', array_map(static fn (RiskFactor $factor): string => $factor->id, $row->assessment->factors));
        $subject = $row->destination instanceof Destination ? [
            $row->destination->address(true),
            $row->destination->mode,
            $row->destination->scheme,
            $this->port($row->destination),
            implode(' ', $row->profiles),
            $row->assessment->level,
            $reasons,
            $this->counts($row->facts->callers),
        ] : [
            $row->key,
            $row->kind,
            $row->title,
            $row->assessment->level,
            $reasons,
            count($row->facts->destinations),
        ];

        return [...$subject, ...$this->figures($row->facts)];
    }

    /** @return list<int|string> */
    private function profile(ProfileReport $row): array
    {
        return [
            $row->id,
            $row->profile->kind,
            $row->configured ? 'yes' : 'no',
            implode(' ', $row->statuses),
            $row->profile->address,
            $row->profile->owner,
            $row->profile->purpose,
            implode(' ', $row->profile->methods),
            $row->profile->redirects,
            implode('-', $row->profile->dataPorts ?? []),
            $row->profile->reviewAfter,
            $this->instant($row->profile->expiresAt),
            $this->counts($row->facts->callers),
            // An expired endpoint profile without a decision in the period: an empty field says that nobody can tell, a zero would not.
            ...($row->counted() ? $this->figures($row->facts) : array_fill(0, count(self::FIGURES), '')),
        ];
    }

    /** @return list<int|string> */
    private function figures(UsageFacts $facts): array
    {
        return [
            $facts->total,
            $facts->allowed,
            $facts->blocked,
            $facts->sentAnyway(),
            $facts->wouldDeny,
            $facts->unverifiable,
            $facts->cleartextSent,
            $facts->withoutProfile,
            $this->instant($facts->firstSeen),
            $this->instant($facts->lastSeen),
            $this->instant($facts->lastViolation),
        ];
    }

    private function port(Destination $destination): int|string
    {
        return $destination->port === 0 ? '' : $destination->port;
    }

    /** @param array<string,int> $counts */
    private function counts(array $counts): string
    {
        $pairs = [];
        foreach ($counts as $name => $count) {
            $pairs[] = $name . ':' . $count;
        }

        return implode(' ', $pairs);
    }

    /** The filters of the list, such as "caller=cart decision=sent_anyway". */
    private function filter(ViewQuery $query): string
    {
        $filters = [];
        foreach (array_diff_key($query->arguments(), array_flip(self::ORDER)) as $name => $value) {
            $filters[] = $name . '=' . $value;
        }

        return implode(' ', $filters);
    }

    /** @param Context $context */
    private function name(string $view, ViewQuery $query, bool $incomplete, array $context): string
    {
        $site = strtr(mb_strtolower($context['site'], 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $site = trim((string) preg_replace('/[^a-z0-9]+/', '-', $site), '-');

        $parts = [
            'http-guard',
            rtrim(substr($site, 0, 40), '-'),
            $view,
            $query->period->value,
            gmdate('Y-m-d', $context['until']),
            $query->filtered() ? 'filtered' : '',
            $incomplete ? 'incomplete' : '',
        ];

        return implode('-', array_filter($parts, static fn (string $part): bool => $part !== '')) . '.csv';
    }

    private function instant(int $timestamp): string
    {
        return $timestamp <= 0 ? '' : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
