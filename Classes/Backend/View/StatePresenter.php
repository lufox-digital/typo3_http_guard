<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use Netresearch\NrHttpGuard\Analysis\CounterReader;
use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\PeriodFacts;
use Netresearch\NrHttpGuard\Analysis\ProfileReport;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;

/**
 * What the guard does at the moment, what needs an action, and what limits the figures: the
 * line at the top of the overview, the open points, the notices and the state of the recording.
 *
 * @internal
 *
 * @phpstan-import-type Health from \Netresearch\NrHttpGuard\Analysis\HealthInterface
 * @phpstan-import-type Storage from \Netresearch\NrHttpGuard\Analysis\CounterReader
 * @phpstan-import-type Totals from \Netresearch\NrHttpGuard\Analysis\ControlCenter
 * @phpstan-import-type Link from Tables
 *
 * @phpstan-type State array{state:int,title:string,texts:list<string>,cause:string,link:Link|null}
 * @phpstan-type Point array{priority:string,label:string,text:string,link:Link|null}
 * @phpstan-type Notice array{state:int,title:string,text:string,link:Link|null}
 * @phpstan-type Fact array{label:string,value:string,code:bool,detail:string,copy:string}
 */
final readonly class StatePresenter
{
    /** States of an info box, as f:be.infobox takes them in TYPO3 13 and 14. */
    private const INFO    = -1;
    private const OK      = 0;
    private const WARNING = 1;
    private const ERROR   = 2;

    /** Characters shown of the policy revision, which has 64; the complete one can be copied. */
    private const REVISION_LENGTH = 12;

    /** Without a key and without the permission to store names there is no destination to record. */
    private const UNRECORDED = [DestinationIdentifier::SOURCE_NONE, DestinationIdentifier::SOURCE_KEY_MISSING];

    public function __construct(private LabelsInterface $labels, private Wording $wording, private Tables $tables) {}

    /**
     * What the guard does now and what it found, in one or two sentences.
     *
     * @param Health               $health
     * @param array<string,Totals> $totals
     * @param Storage              $storage
     *
     * @return State
     */
    public function state(array $health, array $totals, array $storage): array
    {
        $doctor = [$this->labels->get('state.doctor')];
        if (!$health['available']) {
            return $this->line(self::ERROR, 'unavailable', $doctor);
        }
        // A guard that is switched off does nothing, whatever else is wrong. The mode is only known with a valid registration.
        if (!$health['configurationValid'] && $health['mode'] !== 'disabled') {
            // With an invalid policy TYPO3 does not start: handlers or a factory were changed, TYPO3 can create no client or its container is outdated.
            // A command does not see what only a web request changes, so the cause stands here.
            return ['cause' => $health['cause']] + $this->line(self::ERROR, 'invalid', [$this->labels->get('state.invalid.text'), ...($health['cause'] === '' ? $doctor : [])]);
        }
        if ($health['mode'] === 'disabled') {
            return $this->line(self::ERROR, 'disabled', [$this->labels->get('state.disabled.text')]);
        }
        if ($health['mode'] === 'enforce' && $health['refusedHttpSettings'] !== []) {
            return $this->line(self::ERROR, 'settings', [$this->labels->format('state.settings.text', [implode(', ', $health['refusedHttpSettings'])])]);
        }
        $obstacle = $health['reasonCode'] === '' ? [] : [$this->wording->happened($health['reasonCode']), $this->wording->advice($health['reasonCode'])];
        if ($obstacle !== [] && $health['mode'] === 'enforce') {
            return $this->line(self::ERROR, 'unsupported', $obstacle);
        }
        $findings = $this->findings($health['mode'], $totals, $storage);
        if ($health['mode'] === 'observe') {
            // Observe mode sends the requests all the same: what stands in the way concerns the switch to enforce mode.
            $findings = $obstacle === [] ? $findings : [...$findings, $this->labels->get('state.obstacle'), ...$obstacle];
            $month    = $totals[Period::Month->value] ?? ['wouldDeny' => 0, 'unverifiable' => 0];
            $query    = new ViewQuery(Period::Month, decision: ViewQuery::DECISION_SENT_ANYWAY);
            $link     = $month['wouldDeny'] + $month['unverifiable'] > 0 ? $this->tables->link($this->labels->get('state.wouldBlock'), LinksInterface::VIEW_VIOLATIONS, $query->arguments()) : null;

            return ['link' => $link] + $this->line(self::WARNING, 'observe', $findings);
        }

        return $health['protected'] ? $this->line(self::OK, 'enforce', $findings) : $this->line(self::WARNING, 'unprotected', [...$doctor, ...$findings]);
    }

    /**
     * Everything that needs an action or a decision, the most urgent first.
     *
     * @param Health              $health
     * @param Storage             $storage
     * @param list<ProfileReport> $profiles
     *
     * @return list<Point>
     */
    public function points(array $health, array $storage, array $profiles): array
    {
        $points = [];
        $open   = $this->tables->link($this->labels->get('open.profiles'), LinksInterface::VIEW_PROFILES, []);
        foreach ([
            ProfileReport::STATUS_EXPIRED        => ['danger', 'open.expired'],
            ProfileReport::STATUS_EXPIRES_SOON   => ['warning', 'open.expiresSoon'],
            ProfileReport::STATUS_REVIEW_OVERDUE => ['warning', 'open.reviewOverdue'],
            ProfileReport::STATUS_REVIEW_DUE     => ['info', 'open.reviewDue'],
        ] as $status => [$priority, $label]) {
            $names = [];
            foreach ($profiles as $profile) {
                if (in_array($status, $profile->statuses, true)) {
                    $expiry  = in_array($status, [ProfileReport::STATUS_EXPIRED, ProfileReport::STATUS_EXPIRES_SOON], true);
                    $names[] = $this->labels->format('open.item', [$profile->id, $expiry ? $this->labels->time($profile->profile->expiresAt) : $profile->profile->reviewAfter]);
                }
            }
            if ($names !== []) {
                $points[] = $this->point($priority, $this->labels->format($label, [implode(', ', $names)]), $open);
            }
        }
        // Enforce mode refuses every request with them: there the state says it, here is the time to change them.
        if ($health['mode'] === 'observe' && $health['refusedHttpSettings'] !== []) {
            $points[] = $this->point('warning', $this->labels->format('open.settings', [implode(', ', $health['refusedHttpSettings'])]), $this->tables->manual('open.settings.link', Manual::Doctor));
        }
        if ($health['proxyVariables'] !== []) {
            $points[] = $this->point('warning', $this->labels->format('open.proxy', [implode(', ', $health['proxyVariables'])]), $this->tables->manual('open.proxy.link', Manual::Reasons));
        }
        if ($health['tlsVerificationNotRequired']) {
            $points[] = $this->point('info', $this->labels->get('open.tls'), $this->tables->manual('open.tls.link', Manual::Tls));
        }
        if ($storage['enabled'] && in_array($storage['destinationSource'], self::UNRECORDED, true)) {
            // Not to record them is a choice, a key that does not arrive is a fault.
            $priority = $storage['destinationSource'] === DestinationIdentifier::SOURCE_KEY_MISSING ? 'warning' : 'info';
            $points[] = $this->point($priority, $this->unrecorded($storage), $this->tables->manual('open.destinations.link', Manual::Destinations));
        }
        $rank = ['danger' => 0, 'warning' => 1, 'info' => 2];
        usort($points, static fn (array $left, array $right): int => $rank[$left['priority']] <=> $rank[$right['priority']]);

        return $points;
    }

    /**
     * What a reader has to know about the figures of a view.
     *
     * @param LinksInterface::VIEW_* $view
     * @param Storage                $storage
     *
     * @return list<Notice>
     */
    public function notices(string $view, Period $period, array $storage, PeriodFacts $facts): array
    {
        // Without recording the table is not needed, so its absence is no fault.
        if (!$storage['available'] && ($storage['enabled'] || $storage['table'])) {
            return [$this->notice(self::ERROR, $storage['table'] ? 'readFailed' : 'storageUnavailable')];
        }
        $notices = [];
        if ($storage['guardMode'] === 'disabled' && $view !== LinksInterface::VIEW_OVERVIEW) {
            $notices[] = $this->notice(self::ERROR, 'guardDisabled');
        }
        if (!$storage['enabled']) {
            // Off is the default, no fault. Figures from before are out of date, though.
            $notices[] = [
                'state' => $storage['oldest'] === null ? self::INFO : self::WARNING,
                'title' => $this->labels->get('notice.recordingDisabled.title'),
                'text'  => $this->labels->get($storage['oldest'] === null ? 'notice.recordingDisabled.text' : 'notice.recordingDisabled.outdated'),
                'link'  => $this->tables->manual('open.recording.link', Manual::Setup),
            ];
        }
        if ($facts->truncated) {
            // A shorter period would hold fewer counters, but there is none below a day.
            $notices[] = $this->notice(self::WARNING, 'truncated', [$this->labels->number(CounterReader::LIMIT)], $period === Period::Day ? 'shortest' : 'text');
        }
        if ($storage['enabled'] && !$facts->covered && $facts->firstHour > 0) {
            $notices[] = $this->notice(self::INFO, 'startsLate', [$this->labels->time($facts->firstHour)]);
        }
        if ($facts->sentUntil > 0 && $storage['guardMode'] === 'enforce') {
            $notices[] = $this->notice(self::INFO, 'observeBefore', [$this->labels->time($facts->sentUntil)]);
        }
        if ($period->hours() > $storage['retentionDays'] * 24) {
            $notices[] = $this->notice(self::INFO, 'beyondRetention', [$this->labels->number($storage['retentionDays'])]);
        }
        $unrecorded = in_array($storage['destinationSource'], self::UNRECORDED, true);
        if ($view === LinksInterface::VIEW_DESTINATIONS && $storage['enabled'] && $unrecorded) {
            $notices[] = [
                'state' => $storage['destinationSource'] === DestinationIdentifier::SOURCE_KEY_MISSING ? self::WARNING : self::INFO,
                'title' => $this->labels->get('notice.destinationsNotRecorded.title'),
                'text'  => $this->unrecorded($storage),
                'link'  => $this->tables->manual('open.destinations.link', Manual::Destinations),
            ];
        }
        // Names in clear text where the setting no longer allows them. Without a key the lists show
        // them, with one they show the pseudonym and only the table still holds the name.
        if ($facts->plainHosts && $storage['destinationSource'] !== DestinationIdentifier::SOURCE_PLAIN && in_array($view, [LinksInterface::VIEW_DESTINATIONS, LinksInterface::VIEW_VIOLATIONS], true)) {
            $notices[] = $this->notice(self::INFO, 'destinationsPlainKept', text: $unrecorded ? 'text' : 'hidden');
        }

        return $notices;
    }

    /**
     * Mode, policy revision and recording, for the section at the end of the overview.
     *
     * @param Health  $health
     * @param Storage $storage
     *
     * @return list<Fact>
     */
    public function facts(array $health, array $storage, PeriodFacts $period): array
    {
        $never = $this->labels->get('storage.never');
        $time  = fn (?int $timestamp): string => $timestamp === null || $timestamp <= 0 ? $never : $this->labels->time($timestamp);
        $facts = [];
        if ($health['mode'] !== '') {
            $facts[] = $this->fact('status.mode', $health['mode'], $this->labels->get('mode.' . $health['mode']), code: true);
        }
        if ($health['policyRevision'] !== '') {
            $facts[] = $this->fact('status.revision', substr($health['policyRevision'], 0, self::REVISION_LENGTH), $this->labels->get('status.revision.detail'), code: true, copy: $health['policyRevision']);
        }
        $facts[] = $this->fact('storage.recording', $this->labels->get(match (true) {
            !$storage['enabled']                 => 'storage.off',
            $storage['guardMode'] === 'disabled' => 'storage.paused',
            default                              => 'storage.on',
        }));
        if ($storage['available']) {
            $facts[] = $this->fact('storage.rows', $this->labels->number($storage['rows']));
            $facts[] = $this->fact('storage.oldest', $time($storage['oldest']));
            $facts[] = $this->fact('storage.newest', $time($storage['newest']));
        }
        $facts[] = $this->fact('storage.retention', $this->labels->number($storage['retentionDays']));
        $facts[] = $this->fact('storage.limit', $this->labels->format('storage.limit.value', [$this->labels->number($storage['maxRowsPerHour'])]));
        $kept    = $period->plainHosts && $storage['destinationSource'] !== DestinationIdentifier::SOURCE_PLAIN;
        $facts[] = $this->fact('storage.destinations', $this->labels->get('storage.source.' . $storage['destinationSource']), $kept ? $this->labels->get('storage.plainKept') : '');

        return $facts;
    }

    /**
     * Why a list shows no row.
     *
     * @param LinksInterface::VIEW_* $view
     * @param Storage                $storage
     */
    public function nothing(string $view, ViewQuery $query, array $storage, PeriodFacts $facts): string
    {
        $recording = $storage['enabled'] && $storage['available'] && $storage['guardMode'] !== 'disabled';

        return match (true) {
            // An outdated table can still hold counters, a missing one cannot.
            $view !== LinksInterface::VIEW_PROFILES && !$storage['available'] => $this->labels->get($storage['table'] || $storage['oldest'] !== null ? 'empty.unreadable' : 'empty.unknown'),
            $query->search !== ''                                             => $this->labels->format('empty.search', [$query->search]),
            $query->filtered()                                                => $this->labels->get('empty.filtered'),
            $view === LinksInterface::VIEW_PROFILES                           => $this->labels->get('empty.profiles'),
            $facts->lastDecision > 0                                          => $this->labels->get('empty.violations'),
            $recording && $storage['oldest'] === null                         => $this->labels->get('empty.never'),
            $view === LinksInterface::VIEW_VIOLATIONS                         => $this->labels->get('empty.unknown'),
            $storage['newest'] !== null && $storage['newest'] > 0             => $this->labels->format('empty.period', [$this->labels->time($storage['newest'])]),
            default                                                           => $this->labels->get('empty.unknown'),
        };
    }

    /**
     * The violations of the last day and week. A request was blocked in one mode and sent in the
     * other: a period with both states both numbers instead of adding them up.
     *
     * @param array<string,Totals> $totals
     * @param Storage              $storage
     *
     * @return list<string>
     */
    private function findings(string $mode, array $totals, array $storage): array
    {
        if (!$storage['available'] || !$storage['enabled']) {
            return [$this->labels->get(!$storage['available'] && $storage['table'] ? 'state.unreadable' : 'state.unknown')];
        }
        $none  = ['allowed' => 0, 'blocked' => 0, 'wouldDeny' => 0, 'unverifiable' => 0, 'total' => 0];
        $day   = $totals[Period::Day->value] ?? $none;
        $week  = $totals[Period::Week->value] ?? $none;
        $span  = $this->labels->get(Period::Week->hours() > $storage['retentionDays'] * 24 ? 'state.kept' : 'state.week');
        $count = fn (int $value): string => $this->labels->number($value);
        $sent  = $week['wouldDeny'] + $week['unverifiable'];
        if ($week['total'] === 0) {
            return [$this->labels->format('state.nothing', [$span])];
        }
        if ($week['blocked'] + $sent === 0) {
            $texts = [$this->labels->format('state.none', [$span, $count($day['total'])])];

            // "No violation" holds for the time that was recorded, which can be shorter than the span.
            foreach (['state.last' => $storage['newest'], 'state.since' => $storage['oldest']] as $key => $time) {
                if ($time !== null) {
                    $texts[] = $this->labels->format($key, [$this->labels->time($time)]);
                }
            }

            return $texts;
        }
        $texts = [];
        if ($mode === 'observe') {
            if ($sent > 0) {
                $texts[] = $this->labels->format('state.sent', [$count($day['wouldDeny'] + $day['unverifiable']), $count($sent), $span]);
            }
            if ($week['blocked'] > 0) {
                $texts[] = $this->labels->format('state.blockedBefore', [$count($week['blocked']), $span]);
            }

            return $texts;
        }
        $texts[] = $this->labels->format('state.blocked', [$count($day['blocked']), $count($week['blocked']), $span]);
        if ($sent > 0) {
            $texts[] = $this->labels->format('state.sentBefore', [$count($sent), $span]);
        }

        return $texts;
    }

    /** @param Storage $storage */
    private function unrecorded(array $storage): string
    {
        return match (true) {
            !$storage['recordDestinations']                                             => $this->labels->get('notice.destinationsOff.text'),
            $storage['destinationSource'] === DestinationIdentifier::SOURCE_KEY_MISSING => $this->labels->format('notice.destinationsNotRecorded.key', [$storage['destinationKey']]),
            default                                                                     => $this->labels->get('notice.destinationsNotRecorded.text'),
        };
    }

    /**
     * @param list<string> $texts
     *
     * @return State
     */
    private function line(int $state, string $key, array $texts): array
    {
        return ['state' => $state, 'title' => $this->labels->get('state.' . $key . '.title'), 'texts' => $texts, 'cause' => '', 'link' => null];
    }

    /**
     * @param Link $link
     *
     * @return Point
     */
    private function point(string $priority, string $text, array $link): array
    {
        return ['priority' => $priority, 'label' => $this->labels->get('priority.' . $priority), 'text' => $text, 'link' => $link];
    }

    /**
     * @param list<int|string> $arguments
     * @param string           $text      which text of the notice, for one that has several
     *
     * @return Notice
     */
    private function notice(int $state, string $key, array $arguments = [], string $text = 'text'): array
    {
        return [
            'state' => $state,
            'title' => $this->labels->get('notice.' . $key . '.title'),
            'text'  => $this->labels->format('notice.' . $key . '.' . $text, $arguments),
            'link'  => null,
        ];
    }

    /** @return Fact */
    private function fact(string $label, string $value, string $detail = '', bool $code = false, string $copy = ''): array
    {
        return ['label' => $this->labels->get($label), 'value' => $value, 'code' => $code, 'detail' => $detail, 'copy' => $copy];
    }
}
