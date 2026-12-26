<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Analysis\PeriodFacts;
use Netresearch\NrHttpGuard\Analysis\ResultPage;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\ModuleData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SimpleXMLElement;
use TYPO3\CMS\Core\Imaging\IconProvider\SvgSpriteIconProvider;

/** The shipped texts, templates and the module registration agree with each other. */
final class LanguageFilesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    /** @return iterable<string,array{0:string}> */
    public static function files(): iterable
    {
        yield 'module' => ['locallang_mod.xlf'];
        yield 'configuration' => ['locallang_conf.xlf'];
    }

    #[DataProvider('files')]
    public function testEnglishAndGermanHaveTheSameLabelsWithTheSamePlaceholders(string $file): void
    {
        $english = self::units($file);
        $german  = self::units('de.' . $file);
        self::assertNotSame([], $english);
        self::assertSame(array_keys($english), array_keys($german));
        foreach ($english as $id => $unit) {
            self::assertNotSame('', trim($unit['source']), $id);
            self::assertSame('', $unit['target'], $id . ': the English file has no targets');
            self::assertSame($unit['source'], $german[$id]['source'], $id . ': the German file repeats the English source');
            self::assertNotSame('', trim($german[$id]['target']), $id);
            self::assertSame(self::placeholders($unit['source']), self::placeholders($german[$id]['target']), $id);
        }
    }

    /** Whoever reads the German text must learn of every command and every setting that the English one names. */
    #[DataProvider('files')]
    public function testBothLanguagesNameTheSameCommandsAndSettings(string $file): void
    {
        $names = static function (string $text): array {
            preg_match_all('/http-guard:[a-z-]+(?: --?[a-z-]+)?|\$GLOBALS(?:\[\'\w+\'\])+|\b(?:[a-z]+\.)?[a-z]+(?:[A-Z][a-z]+)+\b|\b[a-z]+(?:_[a-z]+)+(?:\.php)?\b/', $text, $matches);
            $found = array_unique($matches[0]);
            sort($found);

            return $found;
        };
        $compared = 0;
        foreach (self::units('de.' . $file) as $id => $unit) {
            self::assertSame($names($unit['source']), $names($unit['target']), $id);
            $compared += count($names($unit['source']));
        }
        self::assertNotSame(0, $compared);
    }

    #[DataProvider('files')]
    public function testTheFilesDeclareTheirLanguages(string $file): void
    {
        $english = self::document($file);
        $german  = self::document('de.' . $file);
        self::assertSame(['en', ''], [(string) $english->file['source-language'], (string) $english->file['target-language']]);
        self::assertSame(['en', 'de'], [(string) $german->file['source-language'], (string) $german->file['target-language']]);
        self::assertSame('nr_http_guard', (string) $english->file['product-name']);
        self::assertSame('nr_http_guard', (string) $german->file['product-name']);
    }

    public function testNoTextPutsACountInFrontOfAPluralNoun(): void
    {
        // "1 decisions" and "1 Entscheidungen" are wrong; a label with a colon fits every count.
        foreach (['locallang_mod.xlf', 'de.locallang_mod.xlf'] as $file) {
            foreach (self::units($file) as $id => $unit) {
                foreach ([$unit['source'], $unit['target']] as $text) {
                    self::assertDoesNotMatchRegularExpression('/%(?:\d\$)?[sd] (?:decisions|destinations|days|Entscheidungen|Ziele|Tage)\b/u', $text, $file . ': ' . $id);
                }
            }
        }
    }

    public function testEveryConfigurationOptionHasALabelInBothLanguages(): void
    {
        $template = (string) file_get_contents(self::ROOT . '/ext_conf_template.txt');
        self::assertSame(5, preg_match_all('/^# cat=[^;]+; type=[^;]+; label=LLL:EXT:nr_http_guard\/Resources\/Private\/Language\/locallang_conf\.xlf:(\w+)\R(\w+) = /m', $template, $matches));
        self::assertSame($matches[1], $matches[2], 'the label of an option is named like the option');
        self::assertSame(3, preg_match_all('/^# custom(?:sub)?category=(\w+)=LLL:EXT:nr_http_guard\/Resources\/Private\/Language\/locallang_conf\.xlf:category\.(\w+)$/m', $template, $groups));
        self::assertSame($groups[1], $groups[2]);
        // The form refuses what the extension would not use: TYPO3 prints and enforces these ranges.
        self::assertStringContainsString('type=int+[' . StatisticsSettings::MIN_RETENTION_DAYS . '-' . StatisticsSettings::MAX_RETENTION_DAYS . ']; label=LLL:EXT:nr_http_guard/Resources/Private/Language/locallang_conf.xlf:statisticsRetentionDays', $template);
        self::assertStringContainsString('type=int+[' . StatisticsSettings::MIN_MAX_ROWS_PER_HOUR . '-' . StatisticsSettings::MAX_MAX_ROWS_PER_HOUR . ']; label=LLL:EXT:nr_http_guard/Resources/Private/Language/locallang_conf.xlf:statisticsMaxRowsPerHour', $template);
        self::assertSame([...array_map(static fn (string $group): string => 'category.' . $group, $groups[1]), ...$matches[1]], array_keys(self::units('locallang_conf.xlf')));
        self::assertSame(
            ['statisticsEnabled', 'statisticsRecordDestinations', 'statisticsDeriveDestinationKey', 'statisticsRetentionDays', 'statisticsMaxRowsPerHour'],
            $matches[1],
        );
    }

    public function testTheModuleRegistrationNamesExistingLabelsIconAndActions(): void
    {
        $modules = require self::ROOT . '/Configuration/Backend/Modules.php';
        self::assertSame(['system_httpguard'], array_keys($modules));
        $module = $modules['system_httpguard'];
        self::assertSame(['system', 'admin', '/module/system/http-guard', 'module-nr-http-guard'], [$module['parent'], $module['access'], $module['path'], $module['iconIdentifier']]);
        self::assertSame('LLL:EXT:nr_http_guard/Resources/Private/Language/locallang_mod.xlf', $module['labels']);
        $units = self::units('locallang_mod.xlf');
        foreach (['mlang_tabs_tab', 'mlang_labels_tabdescr', 'mlang_labels_tablabel'] as $id) {
            self::assertArrayHasKey($id, $units);
        }
        self::assertSame(['_default', 'extensions', 'destinations', 'violations', 'profiles', 'export'], array_keys($module['routes']));
        foreach ($module['routes'] as $name => $route) {
            [$class, $method] = explode('::', $route['target']);
            self::assertTrue(method_exists($class, $method), $name);
            self::assertSame($name === '_default' ? 'overviewAction' : $name . 'Action', $method);
        }
        // The export only reads: it answers GET requests and nothing else.
        self::assertSame(['GET'], $module['routes']['export']['methods']);
        // The backend keeps nothing of the visit but the period.
        self::assertSame(['period' => '24h'], $module['moduleData']);
    }

    public function testTheModuleIconIsASpriteWithAFallbackFile(): void
    {
        $icons = require self::ROOT . '/Configuration/Icons.php';
        self::assertSame(['module-nr-http-guard'], array_keys($icons));
        $icon = $icons['module-nr-http-guard'];
        self::assertSame(SvgSpriteIconProvider::class, $icon['provider']);
        [$sprite, $symbol] = explode('#', $icon['sprite']);
        foreach ([$sprite, $icon['source']] as $path) {
            self::assertStringStartsWith('EXT:nr_http_guard/Resources/Public/Icons/', $path);
            $svg = (string) file_get_contents(self::ROOT . '/' . substr($path, strlen('EXT:nr_http_guard/')));
            self::assertInstanceOf(SimpleXMLElement::class, simplexml_load_string($svg), $path);
            self::assertDoesNotMatchRegularExpression('/<script|\bon[a-z]+\s*=|href\s*=\s*["\']?(?:https?:)?\/\//i', $svg);
            // The glyph takes the text colour, so that it stays visible in every colour scheme.
            self::assertStringContainsString('fill="currentColor"', $svg, $path);
            self::assertStringContainsString($path === $sprite ? '<symbol id="' . $symbol . '" viewBox="0 0 64 64">' : 'viewBox="0 0 64 64"', $svg);
        }
    }

    public function testTemplatesUseOnlyTextsThePresenterProvidesAndNeverUnescapedOutput(): void
    {
        $view = ModuleData::presenter(new KeyLabels())->profiles(new ViewQuery(), ModuleData::storage(), ResultPage::of([], 1, 25, new PeriodFacts()), []);
        $ui   = $view['ui'];
        self::assertIsArray($ui);
        $used  = [];
        $files = self::templates();
        self::assertCount(12, $files);
        foreach ($files as $file => $template) {
            preg_match_all('/\bui\.(\w+)/', $template, $matches);
            foreach ($matches[1] as $name) {
                $used[$name] = true;
                self::assertArrayHasKey($name, $ui, $file);
            }
            // The only address outside of the installation that stands in a template is the maintainer's in the footer.
            $links = str_replace('<a class="text-decoration-underline" href="https://www.lufox.de/" target="_blank" rel="noopener">Lufox Digital GmbH</a>', '', $template, $footers);
            self::assertSame($file === 'Foot.html' ? 1 : 0, $footers, $file);
            // Recorded hosts, callers and reason codes are data from outside: nothing is printed raw,
            // nothing is executed, styled inline or loaded from another origin.
            self::assertDoesNotMatchRegularExpression(
                '/f:format\.raw|format\.htmlentitiesDecode|->\s*f:format\.raw|<script|\son[a-z]+\s*=|\sstyle\s*=|<style|javascript:|(?:src|href|action|xlink:href)\s*=\s*"(?:https?:)?\/\//i',
                $links,
                $file,
            );
            self::assertStringNotContainsString('f:translate', $template, $file . ': texts come from the presenter');
        }
        ksort($used);
        $provided = array_keys($ui);
        sort($provided);
        self::assertSame($provided, array_keys($used), 'every provided text is used by a template');
    }

    /** An unknown identifier shows a placeholder instead of the icon. */
    public function testEveryIconOfTheModuleBelongsToTheInstalledTypo3Version(): void
    {
        $core  = dirname((string) (new ReflectionClass(SvgSpriteIconProvider::class))->getFileName(), 4);
        $icons = json_decode((string) file_get_contents($core . '/Resources/Public/Icons/T3Icons/icons.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($icons);
        self::assertIsArray($icons['icons']);
        $sources = implode("\n", self::templates());
        foreach ((array) glob(self::ROOT . '/Classes/Backend/View/*.php') as $class) {
            $sources .= file_get_contents((string) $class);
        }
        // The names of the icons for the pages are put together.
        $sources = str_replace('\'actions-view-paging-\' . $name', 'actions-view-paging-first actions-view-paging-previous actions-view-paging-next actions-view-paging-last', $sources, $steps);
        self::assertSame(1, $steps);
        preg_match_all('/\bactions-[a-z-]+\b/', $sources, $matches);
        $used = array_unique($matches[0]);
        self::assertContains('actions-window-open', $used);
        self::assertIsArray($icons['aliases']);
        foreach ($used as $identifier) {
            self::assertArrayHasKey($identifier, $icons['icons'] + $icons['aliases']);
        }
    }

    public function testTheStylesheetLoadsNothingFromOutside(): void
    {
        $styles = (string) file_get_contents(self::ROOT . '/Resources/Public/Css/control-center.css');
        self::assertDoesNotMatchRegularExpression('/@import|url\s*\(|expression\s*\(|https?:/i', $styles);
    }

    /** @return array<string,string> file name => source */
    private static function templates(): array
    {
        $templates = [];
        foreach (['Templates', 'Partials'] as $directory) {
            foreach ((array) glob(self::ROOT . '/Resources/Private/' . $directory . '/ControlCenter/*.html') as $file) {
                $templates[basename((string) $file)] = (string) file_get_contents((string) $file);
            }
        }

        return $templates;
    }

    /** @return array<string,array{source:string,target:string}> */
    private static function units(string $file): array
    {
        $units = [];
        foreach (self::document($file)->file->body->{'trans-unit'} as $unit) {
            $id = (string) $unit['id'];
            self::assertArrayNotHasKey($id, $units, $file . ': duplicate label');
            $units[$id] = ['source' => (string) $unit->source, 'target' => (string) $unit->target];
        }

        return $units;
    }

    private static function document(string $file): SimpleXMLElement
    {
        $document = simplexml_load_string((string) file_get_contents(self::ROOT . '/Resources/Private/Language/' . $file));
        self::assertInstanceOf(SimpleXMLElement::class, $document, $file);

        return $document;
    }

    /** @return list<string> */
    private static function placeholders(string $text): array
    {
        preg_match_all('/%(?:\d+\$)?[sd]|%%/', $text, $matches);
        $placeholders = $matches[0];
        sort($placeholders);

        return $placeholders;
    }
}
