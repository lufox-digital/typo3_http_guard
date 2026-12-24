<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use DateTimeImmutable;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use Netresearch\NrHttpGuard\Analysis\Profile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfileTest extends TestCase
{
    private const COMMON = ['allowedCidrs' => ['10.23.5.0/24'], 'purpose' => 'Stock levels', 'owner' => 'Warehouse'];

    public function testBothKindsOfProfilesAreReadFromThePolicy(): void
    {
        $dates    = ['reviewAfter' => '2026-11-01', 'expiresAt' => '2026-10-09T14:20:00+02:00'];
        $profiles = Profile::ofPolicy(GuardConfig::fromArray([
            'endpoints' => [
                'erp' => ['origin' => 'https://erp.test:8443', 'methods' => ['GET', 'POST'], 'redirects' => 'same-origin'] + $dates + self::COMMON,
                'crm' => ['origin' => 'https://crm.test', 'methods' => ['GET']] + self::COMMON,
            ],
            'connections' => [
                'files'  => ['target' => 'ftpes://files.test'] + $dates + self::COMMON,
                'legacy' => ['target' => 'ftp://files.test', 'dataPorts' => [50000, 50100]] + self::COMMON,
                'backup' => ['target' => 'ssh://backup.test:2222', 'hostPublicKeys' => [HostKeys::ed25519()]] + self::COMMON,
                'queue'  => ['target' => 'tls://queue.test:5671'] + self::COMMON,
            ],
        ]));
        self::assertEquals(
            [
                'erp' => new Profile('endpoint', 'https://erp.test:8443', 'Warehouse', 'Stock levels', '2026-11-01', 1_791_548_400, ['GET', 'POST'], 'same-origin'),
                'crm' => new Profile('endpoint', 'https://crm.test', 'Warehouse', 'Stock levels', '', 0, ['GET'], 'none'),
                // The guard permits every port from 1024 for the data connection unless the profile names a range.
                'files'  => new Profile('connection', 'ftpes://files.test:21', 'Warehouse', 'Stock levels', '2026-11-01', 1_791_548_400, dataPorts: [1024, 65535]),
                'legacy' => new Profile('connection', 'ftp://files.test:21', 'Warehouse', 'Stock levels', dataPorts: [50000, 50100]),
                'backup' => new Profile('connection', 'ssh://backup.test:2222', 'Warehouse', 'Stock levels'),
                'queue'  => new Profile('connection', 'tls://queue.test:5671', 'Warehouse', 'Stock levels'),
            ],
            $profiles,
        );
        self::assertSame([], Profile::ofPolicy(GuardConfig::fromArray([])));
    }

    #[DataProvider('reviews')]
    public function testAReviewIsOverdueFromTheDayAfterItsDate(string $reviewAfter, string $now, bool $overdue): void
    {
        self::assertSame($overdue, (new Profile(Profile::KIND_ENDPOINT, reviewAfter: $reviewAfter))->overdue(new DateTimeImmutable($now)));
    }

    /** @return iterable<string,array{string,string,bool}> */
    public static function reviews(): iterable
    {
        yield 'no date' => ['', '2026-10-09T12:00:00Z', false];

        yield 'on the day itself' => ['2026-10-09', '2026-10-09T23:59:59Z', false];

        yield 'on the day after' => ['2026-10-09', '2026-10-10T00:00:00Z', true];

        yield 'before the day' => ['2026-10-09', '2026-10-08T12:00:00Z', false];
    }
}
