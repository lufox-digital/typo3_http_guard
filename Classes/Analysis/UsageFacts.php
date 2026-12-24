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
 * A file transfer or a socket through a connection profile counts as a request too.
 *
 * @internal
 */
final readonly class UsageFacts
{
    /** Protocols that encrypt nothing. */
    private const UNENCRYPTED = ['http', 'ftp', 'tcp'];

    public int $total;
    public int $allowed;
    public int $blocked;
    public int $wouldDeny;
    public int $unverifiable;

    /** Requests sent without encryption, and HTTP requests sent to a port other than 80 and 443. */
    public int $cleartextSent;
    public int $unusualPortSent;

    /** Decisions about a known target that no profile covered. Only HTTP requests can go without one. */
    public int $withoutProfile;

    public int $firstSeen;
    public int $lastSeen;
    public int $lastViolation;

    /** @var array<string,array{blocked:int,sent:int}> reason as in Reason::of() => decisions */
    public array $reasons;

    /** @var array<string,int> caller label => decisions */
    public array $callers;

    /** @var array<string,int> Destination::key() => decisions, only destinations with a recorded host */
    public array $destinations;

    /** @var array<string,int> profile id => decisions */
    public array $profiles;

    /** @param iterable<StatisticsEntry> $entries */
    public function __construct(iterable $entries = [])
    {
        $decisions = ['allow' => 0, 'deny' => 0, 'would_deny' => 0, 'unverifiable' => 0];
        $cleartext = $unusualPort = $withoutProfile = $firstSeen = $lastSeen = $lastViolation = 0;
        $reasons   = $callers = $destinations = $profiles = [];
        foreach ($entries as $entry) {
            $hits = $entry->hits;
            $decisions[array_key_exists($entry->decision, $decisions) ? $entry->decision : 'unverifiable'] += $hits;
            if ($entry->sent()) {
                $cleartext += in_array($entry->scheme, self::UNENCRYPTED, true) ? $hits : 0;
                // The port of a connection stands in its profile, so it is no surprise.
                $unusualPort += in_array($entry->port, [0, 80, 443], true) || Destination::of($entry)->connection() ? 0 : $hits;
            }
            $withoutProfile += $entry->scheme !== '' && $entry->profileId === '' ? $hits : 0;
            if ($entry->violation()) {
                $lastViolation = max($lastViolation, $entry->lastSeen);
                $reason        = Reason::of($entry);
                if ($reason !== '') {
                    $reasons[$reason] ??= ['blocked' => 0, 'sent' => 0];
                    $reasons[$reason][$entry->sent() ? 'sent' : 'blocked'] += $hits;
                }
            }
            if ($entry->caller !== '') {
                $callers[$entry->caller] = ($callers[$entry->caller] ?? 0) + $hits;
            }
            $destination = Destination::of($entry);
            if ($destination->named()) {
                $destinations[$destination->key()] = ($destinations[$destination->key()] ?? 0) + $hits;
            }
            if ($entry->profileId !== '') {
                $profiles[$entry->profileId] = ($profiles[$entry->profileId] ?? 0) + $hits;
            }
            $firstSeen = $firstSeen === 0 ? $entry->firstSeen : min($firstSeen, $entry->firstSeen);
            $lastSeen  = max($lastSeen, $entry->lastSeen);
        }
        $this->total           = array_sum($decisions);
        $this->allowed         = $decisions['allow'];
        $this->blocked         = $decisions['deny'];
        $this->wouldDeny       = $decisions['would_deny'];
        $this->unverifiable    = $decisions['unverifiable'];
        $this->cleartextSent   = $cleartext;
        $this->unusualPortSent = $unusualPort;
        $this->withoutProfile  = $withoutProfile;
        $this->firstSeen       = $firstSeen;
        $this->lastSeen        = $lastSeen;
        $this->lastViolation   = $lastViolation;
        $this->reasons         = $reasons;
        $this->callers         = $callers;
        $this->destinations    = $destinations;
        $this->profiles        = $profiles;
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
