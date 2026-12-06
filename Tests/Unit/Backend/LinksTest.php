<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Backend\View\Links;
use Netresearch\NrHttpGuard\Backend\View\LinksInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Http\Uri;

final class LinksTest extends TestCase
{
    /** @return iterable<string,array{0:string,1:string}> */
    public static function views(): iterable
    {
        yield 'overview is the module itself' => [LinksInterface::VIEW_OVERVIEW, 'system_httpguard'];
        yield 'extensions' => [LinksInterface::VIEW_EXTENSIONS, 'system_httpguard.extensions'];
        yield 'destinations' => [LinksInterface::VIEW_DESTINATIONS, 'system_httpguard.destinations'];
        yield 'denials' => [LinksInterface::VIEW_DENIALS, 'system_httpguard.denials'];
        yield 'profiles' => [LinksInterface::VIEW_PROFILES, 'system_httpguard.profiles'];
        yield 'export' => [LinksInterface::VIEW_EXPORT, 'system_httpguard.export'];
    }

    #[DataProvider('views')]
    public function testEveryViewIsARouteOfTheModule(string $view, string $route): void
    {
        $arguments = ['period' => '7d', 'search' => 'a b&c'];
        $builder   = $this->createMock(UriBuilder::class);
        $builder->expects(self::once())
            ->method('buildUriFromRoute')
            ->with($route, $arguments)
            ->willReturn(new Uri('/typo3/module/system/http-guard?token=abc&period=7d'));

        self::assertSame('/typo3/module/system/http-guard?token=abc&period=7d', (new Links($builder))->to($view, $arguments));
    }

    public function testALinkWithoutArgumentsPassesNone(): void
    {
        $builder = $this->createMock(UriBuilder::class);
        $builder->expects(self::once())->method('buildUriFromRoute')->with('system_httpguard', [])->willReturn(new Uri('/module'));

        self::assertSame('/module', (new Links($builder))->to(LinksInterface::VIEW_OVERVIEW));
    }

    public function testTheListViewsAreTheFourReports(): void
    {
        self::assertSame(['extensions', 'destinations', 'denials', 'profiles'], LinksInterface::LISTS);
        self::assertSame(
            ['overview', 'extensions', 'destinations', 'denials', 'profiles', 'export'],
            [LinksInterface::VIEW_OVERVIEW, LinksInterface::VIEW_EXTENSIONS, LinksInterface::VIEW_DESTINATIONS, LinksInterface::VIEW_DENIALS, LinksInterface::VIEW_PROFILES, LinksInterface::VIEW_EXPORT],
        );
    }
}
