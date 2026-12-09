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
 * "Blocked" decisions were denied in enforce mode. "Not blocked" decisions failed the policy
 * but the request was sent anyway, which only happens in observe mode.
 */
final class UsageFacts
{
    public const ADDRESS_METADATA  = 'metadata';
    public const ADDRESS_MIXED     = 'mixed';
    public const ADDRESS_INTERNAL  = 'internal';
    public const ADDRESS_FORBIDDEN = 'forbidden';

    private const METADATA_CLASSES = ['metadata_hard_deny', 'platform_hard_deny'];

    /** 0.0.0.0 and :: (the unspecified address) reach services of the local host. */
    private const INTERNAL_CLASSES = ['loopback', 'unspecified_or_this_network', 'link_local', 'private_ipv4', 'unique_local_ipv6', 'shared_cgnat'];

    public int $total           = 0;
    public int $allowed         = 0;
    public int $blocked         = 0;
    public int $wouldDeny       = 0;
    public int $unverifiable    = 0;
    public int $cleartextSent   = 0;
    public int $unboundSent     = 0;
    public int $unusualPortSent = 0;
    public int $folded          = 0;
    public int $firstSeen       = 0;
    public int $lastSeen        = 0;

    /** @var array<string,array{blocked:int,notBlocked:int}> reason code => decisions */
    public array $reasons = [];

    /** @var array<string,array{blocked:int,notBlocked:int,classes:array<string,int>}> address category => decisions */
    public array $addresses = [];

    /** @var array<string,int> caller label => decisions */
    public array $callers = [];

    /** @var array<string,int> "mode:identifier" => decisions */
    public array $destinations = [];

    /** @var array<string,int> profile id => decisions */
    public array $profiles = [];

    /** @var array<string,int> scheme => decisions */
    public array $schemes = [];

    /** @var array<int,int> port => decisions */
    public array $ports = [];

    /**
     * @param iterable<StatisticsEntry> $entries
     * @param array<string,string>      $aliases destination key => key under which it counts, for a host recorded with two values
     */
    public static function fromEntries(iterable $entries, array $aliases = []): self
    {
        $facts = new self();
        foreach ($entries as $entry) {
            $facts->add($entry, $aliases);
        }

        return $facts;
    }

    /** @param array<string,string> $aliases */
    private function add(StatisticsEntry $entry, array $aliases): void
    {
        $hits = $entry->hits;
        $this->total += $hits;
        match ($entry->decision) {
            'allow'      => $this->allowed += $hits,
            'deny'       => $this->blocked += $hits,
            'would_deny' => $this->wouldDeny += $hits,
            default      => $this->unverifiable += $hits,
        };
        $sent = $entry->sent();
        if ($sent && $entry->scheme === 'http') {
            $this->cleartextSent += $hits;
        }
        if ($sent && $entry->scheme !== '' && $entry->profileId === '') {
            $this->unboundSent += $hits;
        }
        if ($sent && $entry->port !== 0 && $entry->port !== 80 && $entry->port !== 443) {
            $this->unusualPortSent += $hits;
        }
        if ($entry->hostMode === StatisticsEntry::HOST_FOLDED) {
            $this->folded += $hits;
        }
        if ($entry->violation() && $entry->reasonCode !== '') {
            $side = $sent ? 'notBlocked' : 'blocked';
            $this->reasons[$entry->reasonCode] ??= ['blocked' => 0, 'notBlocked' => 0];
            $this->reasons[$entry->reasonCode][$side] += $hits;
            if ($entry->reasonCode === 'address_forbidden') {
                $category = self::addressCategory($entry->addressClass);
                $this->addresses[$category] ??= ['blocked' => 0, 'notBlocked' => 0, 'classes' => []];
                $this->addresses[$category][$side] += $hits;
                $class                                         = $entry->addressClass === '' ? 'unknown' : $entry->addressClass;
                $this->addresses[$category]['classes'][$class] = ($this->addresses[$category]['classes'][$class] ?? 0) + $hits;
            }
        }
        if ($entry->caller !== '') {
            $this->callers[$entry->caller] = ($this->callers[$entry->caller] ?? 0) + $hits;
        }
        if ($entry->host !== '' && in_array($entry->hostMode, [StatisticsEntry::HOST_PLAIN, StatisticsEntry::HOST_HMAC], true)) {
            $key                      = $entry->hostMode . ':' . $entry->host;
            $key                      = $aliases[$key] ?? $key;
            $this->destinations[$key] = ($this->destinations[$key] ?? 0) + $hits;
        }
        if ($entry->profileId !== '') {
            $this->profiles[$entry->profileId] = ($this->profiles[$entry->profileId] ?? 0) + $hits;
        }
        if ($entry->scheme !== '') {
            $this->schemes[$entry->scheme] = ($this->schemes[$entry->scheme] ?? 0) + $hits;
        }
        if ($entry->port !== 0) {
            $this->ports[$entry->port] = ($this->ports[$entry->port] ?? 0) + $hits;
        }
        $this->firstSeen = $this->firstSeen === 0 ? $entry->firstSeen : min($this->firstSeen, $entry->firstSeen);
        $this->lastSeen  = max($this->lastSeen, $entry->lastSeen);
    }

    /** Decisions that failed the policy without being blocked. */
    public function notBlocked(): int
    {
        return $this->wouldDeny + $this->unverifiable;
    }

    /** Decisions after which the request was sent. */
    public function sent(): int
    {
        return $this->allowed + $this->wouldDeny + $this->unverifiable;
    }

    public static function addressCategory(string $addressClass): string
    {
        return match (true) {
            in_array($addressClass, self::METADATA_CLASSES, true) => self::ADDRESS_METADATA,
            // The guard records only that a DNS answer held addresses of several classes. One of
            // them can be a metadata address, so such an answer is not ranked below one.
            $addressClass === 'mixed'                             => self::ADDRESS_MIXED,
            in_array($addressClass, self::INTERNAL_CLASSES, true) => self::ADDRESS_INTERNAL,
            default                                               => self::ADDRESS_FORBIDDEN,
        };
    }
}
