<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Backend\View\HeaderButtons;
use Netresearch\NrHttpGuard\Backend\View\ViewHeader;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\RecordingButtonBar;
use PHPUnit\Framework\TestCase;
use stdClass;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Backend\Template\Components\Buttons\Action\ShortcutButton;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDown\DropDownItem;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDownButton;
use TYPO3\CMS\Backend\Template\Components\Buttons\LinkButton;
use TYPO3\CMS\Core\Imaging\Icon;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\SingletonInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** Both document headers are tested with both versions of TYPO3: which one is there decides nothing else. */
final class HeaderButtonsTest extends TestCase
{
    /** @var array<class-string,SingletonInterface> */
    private array $singletons = [];

    protected function setUp(): void
    {
        $this->singletons = GeneralUtility::getSingletonInstances();
    }

    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        GeneralUtility::resetSingletonInstances($this->singletons);
    }

    public function testTypo3FourteenLearnsWhatABookmarkOpensAndDrawsTheButtonsItself(): void
    {
        $component = new class {
            /** @var list<array{string,string,array<string,string>}> */
            public array $contexts = [];

            /** @param array<string,string> $arguments */
            public function setShortcutContext(string $routeIdentifier, string $displayName, array $arguments = []): void
            {
                $this->contexts[] = [$routeIdentifier, $displayName, $arguments];
            }
        };
        $bar = new RecordingButtonBar();
        $this->buttons()->add($bar, $component, self::header());
        self::assertSame([['system_httpguard.violations', 'HTTP Guard: Violations', ['period' => '7d']]], $component->contexts);
        self::assertSame([], $bar->all());
    }

    public function testInTypo3ThirteenAViewBringsItsButtonsForReloadAndBookmark(): void
    {
        $this->routes('system_httpguard.violations');
        $bar = new RecordingButtonBar();
        $this->buttons()->add($bar, new stdClass(), self::header());
        $right = array_merge(...array_values($bar->all()['right'] ?? []));
        self::assertSame(['right'], array_keys($bar->all()));
        self::assertCount(2, $right);
        [$reload, $bookmark] = $right;
        self::assertInstanceOf(LinkButton::class, $reload);
        self::assertSame(
            ['/typo3/module/system/http-guard/violations?period=7d', '[button.reload]', 'actions-refresh small'],
            [$reload->getHref(), $reload->getTitle(), self::icon($reload->getIcon())],
        );
        self::assertInstanceOf(ShortcutButton::class, $bookmark);
        self::assertSame(['system_httpguard.violations', 'HTTP Guard: Violations'], [$bookmark->getRouteIdentifier(), $bookmark->getDisplayName()]);
        self::assertSame(['period' => '7d'], (fn (): array => $this->arguments)->call($bookmark));
    }

    public function testEveryFormatOfTheExportIsALinkInOneMenuOnTheLeft(): void
    {
        $component = new class {
            public function setShortcutContext(string $routeIdentifier, string $displayName, array $arguments = []): void {}
        };
        $bar = new RecordingButtonBar();
        $this->buttons()->add($bar, $component, self::header(['CSV' => '/export?format=csv', 'JSON' => '/export?format=json']));
        self::assertSame(['left'], array_keys($bar->all()));
        self::assertSame([1], array_keys($bar->all()['left']));
        self::assertCount(1, $bar->all()['left'][1]);
        $menu = $bar->all()['left'][1][0];
        self::assertInstanceOf(DropDownButton::class, $menu);
        self::assertSame(['[export.button]', 'All rows of the list', 'actions-download small', true], [$menu->getLabel(), $menu->getTitle(), self::icon($menu->getIcon()), $menu->getShowLabelText()]);
        self::assertSame(
            [['a', '/export?format=csv', 'CSV', 'actions-file-csv-download small'], ['a', '/export?format=json', 'JSON', 'actions-file-csv-download small']],
            array_map(
                static fn (DropDownItem $item): array => [$item->getTag(), $item->getHref(), $item->getLabel(), self::icon($item->getIcon())],
                array_values($menu->getItems()),
            ),
        );
    }

    /** @param array<string,string> $exports */
    private static function header(array $exports = []): ViewHeader
    {
        return new ViewHeader('HTTP Guard', 'Violations', '/typo3/module/system/http-guard/violations?period=7d', 'system_httpguard.violations', ['period' => '7d'], $exports, 'All rows of the list');
    }

    private static function icon(?Icon $icon): string
    {
        return $icon === null ? '' : $icon->getIdentifier() . ' ' . $icon->getSize();
    }

    private function buttons(): HeaderButtons
    {
        $icons = $this->createStub(IconFactory::class);
        $icons->method('getIcon')->willReturnCallback(static function (string $identifier, IconSize $size): Icon {
            $icon = new Icon();
            $icon->setIdentifier($identifier);
            $icon->setSize($size);

            return $icon;
        });

        return new HeaderButtons($icons, new KeyLabels());
    }

    /** TYPO3 takes only a bookmark of a route that it knows. */
    private function routes(string $name): void
    {
        $router = $this->createStub(Router::class);
        $router->method('hasRoute')->willReturnCallback(static fn (string $route): bool => $route === $name);
        $router instanceof SingletonInterface ? GeneralUtility::setSingletonInstance(Router::class, $router) : GeneralUtility::addInstance(Router::class, $router);
    }
}
