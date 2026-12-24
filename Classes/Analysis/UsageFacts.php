<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;

/**
 * What the recorded decisions say about one subject (an extension, a destination, a profile).
 *
 * "Blocked" decisions stopped the request. "Sent anyway" are the requests that violated the
 * policy, or could not be checked, and went out nevertheless: that happens in observe mode only.
 */
final class UsageFacts
{
    public int $total        = 0;
    public int $allowed      = 0;
    public int $blocked      = 0;
    public int $wouldDeny    = 0;
    public int $unverifiable = 0;

    /** Requests sent without TLS, and to a port other than 80 and 443. */
    public int $cleartextSent   = 0;
    public int $unusualPortSent = 0;

    /** Decisions about a known target that no endpoint profile covered. */
    public int $withoutProfile = 0;

    public int $firstSeen     = 0;
    public int $lastSeen      = 0;
    public int $lastViolation = 0;

    /** @var array<string,array{blocked:int,sent:int,classes:array<string,int>}> reason as in Reason::of() => decisions, and the address classes of a forbidden address */
    public array $reasons = [];

    /** @var array<string,int> caller label => decisions */
    public array $callers = [];

    /** @var array<string,int> Destination::key() => decisions, only destinations with a recorded host */
    public array $destinations = [];

    /** @var array<string,int> profile id => decisions */
    public array $profiles = [];

    /** @param iterable<StatisticsEntry> $entries */
    public static function fromEntries(iterable $entries): self
    {
        $facts = new self();
        foreach ($entries as $entry) {
            $facts->add($entry);
        }

        return $facts;
    }

    private function add(StatisticsEntry $entry): void
    {
        $hits = $entry->hits;
        $this->total += $hits;
        match ($entry->decision) {
            'allow'      => $this->allowed += $hits,
            'deny'       => $this->blocked += $hits,
            'would_deny' => $this->wouldDeny += $hits,
            default      => $this->unverifiable += $hits,
        };
        if ($entry->sent()) {
            if ($entry->scheme === 'http') {
                $this->cleartextSent += $hits;
            }
            if (!in_array($entry->port, [0, 80, 443], true)) {
                $this->unusualPortSent += $hits;
            }
        }
        if ($entry->scheme !== '' && $entry->profileId === '') {
            $this->withoutProfile += $hits;
        }
        if ($entry->violation()) {
            $this->lastViolation = max($this->lastViolation, $entry->lastSeen);
            $this->reason($entry);
        }
        if ($entry->caller !== '') {
            $this->callers[$entry->caller] = ($this->callers[$entry->caller] ?? 0) + $hits;
        }
        $destination = Destination::of($entry);
        if ($destination->named()) {
            $key                      = $destination->key();
            $this->destinations[$key] = ($this->destinations[$key] ?? 0) + $hits;
        }
        if ($entry->profileId !== '') {
            $this->profiles[$entry->profileId] = ($this->profiles[$entry->profileId] ?? 0) + $hits;
        }
        $this->firstSeen = $this->firstSeen === 0 ? $entry->firstSeen : min($this->firstSeen, $entry->firstSeen);
        $this->lastSeen  = max($this->lastSeen, $entry->lastSeen);
    }

    private function reason(StatisticsEntry $entry): void
    {
        $reason = Reason::of($entry);
        if ($reason === '') {
            return;
        }
        $this->reasons[$reason] ??= ['blocked' => 0, 'sent' => 0, 'classes' => []];
        $this->reasons[$reason][$entry->sent() ? 'sent' : 'blocked'] += $entry->hits;
        if (Reason::code($reason) !== $reason) {
            $class                                     = $entry->addressClass === '' ? 'unknown' : $entry->addressClass;
            $this->reasons[$reason]['classes'][$class] = ($this->reasons[$reason]['classes'][$class] ?? 0) + $entry->hits;
        }
    }

    /** Decisions after which a request was sent although it violated the policy or could not be checked. */
    public function sentAnyway(): int
    {
        return $this->wouldDeny + $this->unverifiable;
    }

    /** Decisions that found the policy violated, or could not check it, whatever became of the request. */
    public function violations(): int
    {
        return $this->blocked + $this->sentAnyway();
    }
}
