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
}
