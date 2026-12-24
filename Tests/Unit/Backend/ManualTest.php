<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Backend\View\Manual;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ManualTest extends TestCase
{
    /** @return iterable<string,array{Manual}> */
    public static function sections(): iterable
    {
        foreach (Manual::cases() as $section) {
            yield $section->name => [$section];
        }
    }

    /** A link into the manual breaks silently when its label is renamed or moved to another page. */
    #[DataProvider('sections')]
    public function testEverySectionStandsOnItsPageInBothLanguages(Manual $section): void
    {
        [$page, $anchor] = explode('#', $section->value);
        $source          = str_replace('.html', '.rst', $page);
        foreach (['en' => 'Documentation/', 'de' => 'Documentation/Localization.de_DE/'] as $language => $directory) {
            $file = dirname(__DIR__, 3) . '/' . $directory . $source;
            self::assertFileExists($file, $language);
            self::assertStringContainsString("\n.. _" . $anchor . ":\n", "\n" . file_get_contents($file), $language . ': ' . $section->value);
        }
    }

    public function testTheAddressFollowsTheLanguage(): void
    {
        self::assertSame('https://docs.typo3.org/p/netresearch/nr-http-guard/main/en-us/ControlCenter/Levels.html#control-center-risk', Manual::Levels->url('en'));
        self::assertSame('https://docs.typo3.org/p/netresearch/nr-http-guard/main/de-de/ControlCenter/Levels.html#control-center-risk', Manual::Levels->url('de'));
        self::assertStringContainsString('/en-us/', Manual::Levels->url('fr'));
    }

    /** Pages move between versions: an installed release keeps the links to its own manual. */
    #[DataProvider('versions')]
    public function testAReleaseLinksToTheManualOfItsMinorVersion(string $installed, string $manual): void
    {
        self::assertStringStartsWith('https://docs.typo3.org/p/netresearch/nr-http-guard/' . $manual . '/de-de/ControlCenter/', Manual::Setup->url('de', $installed));
    }

    /** @return iterable<string,array{string,string}> */
    public static function versions(): iterable
    {
        yield 'release' => ['0.2.0', '0.2'];

        yield 'release, as Composer names its tag' => ['v1.10.3', '1.10'];

        yield 'branch' => ['dev-main', 'main'];

        yield 'branch of a version' => ['0.2.x-dev', 'main'];

        yield 'pre-release, which has no manual' => ['0.2.0-beta1', 'main'];

        yield 'package without a version' => ['1.0.0+no-version-set', 'main'];

        yield 'unknown' => ['', 'main'];

        yield 'text before the number' => ['release-0.2.0', 'main'];

        yield 'line break after the number' => ["0.2.0\n", 'main'];
    }
}
