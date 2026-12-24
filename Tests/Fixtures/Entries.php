<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;

/** Builds statistics counters for tests from the few fields a case cares about. */
final class Entries
{
    /** @param array<string,int|string> $overrides */
    public static function entry(array $overrides = []): StatisticsEntry
    {
        $values = $overrides + [
            'bucket'       => 0,
            'caller'       => 'news',
            'host'         => 'api.example',
            'hostMode'     => StatisticsEntry::HOST_PLAIN,
            'scheme'       => 'https',
            'port'         => 443,
            'guardMode'    => 'enforce',
            'decision'     => 'allow',
            'reasonCode'   => '',
            'profileId'    => '',
            'addressClass' => 'ordinary_global_unicast',
            'hits'         => 1,
            'firstSeen'    => 1000,
            'lastSeen'     => 2000,
        ];

        return new StatisticsEntry(...$values);
    }

    /** A decision that failed the policy; blocked in enforce mode, sent in observe mode. */
    public static function violation(string $reason, bool $blocked = true, string $addressClass = 'unknown', int $hits = 1, string $host = 'api.example'): StatisticsEntry
    {
        return self::entry(
            [
                'decision'     => $blocked ? 'deny' : 'would_deny',
                'guardMode'    => $blocked ? 'enforce' : 'observe',
                'reasonCode'   => $reason,
                'addressClass' => $addressClass,
                'hits'         => $hits,
                'host'         => $host,
            ],
        );
    }
}
