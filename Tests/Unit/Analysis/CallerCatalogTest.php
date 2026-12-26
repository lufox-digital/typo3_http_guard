<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\NrHttpGuard\Analysis\CallerCatalog;
use Netresearch\NrHttpGuard\Analysis\SubjectReport;
use Netresearch\NrHttpGuard\Statistics\CallerResolver;
use Netresearch\NrHttpGuard\Tests\Fixtures\PackageStubs;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TYPO3\CMS\Core\Package\PackageManager;

final class CallerCatalogTest extends TestCase
{
    use PackageStubs;

    public function testLabelsAreDescribedByTheKindOfCodeTheyStandFor(): void
    {
        $catalog = new CallerCatalog(
            $this->packageManager(
                [
                    'news' => ['path' => '/app/ext/news', 'title' => 'News <b>system</b>'],
                    'core' => ['path' => '/app/core', 'title' => 'TYPO3 Core', 'framework' => true],
                    'bare' => ['path' => '/app/ext/bare'],
                ],
            ),
        );
        self::assertSame([SubjectReport::KIND_EXTENSION, 'News <b>system</b>'], $catalog->describe('news'));
        self::assertSame([SubjectReport::KIND_CORE, 'TYPO3 Core'], $catalog->describe('core'));
        self::assertSame([SubjectReport::KIND_EXTENSION, ''], $catalog->describe('bare'));
        // A package that was recorded earlier and has been removed since.
        self::assertSame([SubjectReport::KIND_EXTENSION, ''], $catalog->describe('removed_extension'));
        self::assertSame([SubjectReport::KIND_LIBRARY, ''], $catalog->describe('vendor/library'));
        self::assertSame([SubjectReport::KIND_PROJECT, ''], $catalog->describe(CallerResolver::PROJECT));
        self::assertSame([SubjectReport::KIND_UNKNOWN, ''], $catalog->describe(CallerResolver::UNKNOWN));
        self::assertSame([SubjectReport::KIND_UNKNOWN, ''], $catalog->describe(''));
    }

    public function testAPackageManagerFailureLeavesTheLabelUndescribedAndIsAskedOnce(): void
    {
        $calls   = 0;
        $manager = $this->createStub(PackageManager::class);
        $manager->method('isPackageActive')->willReturnCallback(static function () use (&$calls): bool {
            ++$calls;
            throw new RuntimeException('package states unavailable');
        });
        $catalog = new CallerCatalog($manager);
        self::assertSame([SubjectReport::KIND_EXTENSION, ''], $catalog->describe('news'));
        self::assertSame([SubjectReport::KIND_EXTENSION, ''], $catalog->describe('news'));
        self::assertSame(1, $calls);
    }
}
