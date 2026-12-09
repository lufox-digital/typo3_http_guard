<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Backend;

use Netresearch\NrHttpGuard\Analysis\Period;
use Netresearch\NrHttpGuard\Analysis\RiskAssessor;
use Netresearch\NrHttpGuard\Analysis\ViewQuery;
use Netresearch\NrHttpGuard\Backend\View\Presenter;
use Netresearch\NrHttpGuard\Tests\Fixtures\KeyLabels;
use Netresearch\NrHttpGuard\Tests\Fixtures\RouteLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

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
        self::assertSame($matches[1], array_keys(self::units('locallang_conf.xlf')));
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
        self::assertSame(['_default', 'extensions', 'destinations', 'denials', 'profiles', 'export'], array_keys($module['routes']));
        foreach ($module['routes'] as $name => $route) {
            [$class, $method] = explode('::', $route['target']);
            self::assertTrue(method_exists($class, $method), $name);
            self::assertSame($name === '_default' ? 'overviewAction' : $name . 'Action', $method);
        }
        // The export only reads: it answers GET requests and nothing else.
        self::assertSame(['GET'], $module['routes']['export']['methods']);

        $icons = require self::ROOT . '/Configuration/Icons.php';
        self::assertSame(['module-nr-http-guard'], array_keys($icons));
        $source = $icons['module-nr-http-guard']['source'];
        self::assertSame('EXT:nr_http_guard/Resources/Public/Icons/module-http-guard.svg', $source);
        $icon = (string) file_get_contents(self::ROOT . '/' . substr($source, strlen('EXT:nr_http_guard/')));
        self::assertStringContainsString('<svg', $icon);
        self::assertDoesNotMatchRegularExpression('/<script|\bon[a-z]+\s*=|href\s*=\s*["\']?(?:https?:)?\/\//i', $icon);
    }

    public function testTemplatesUseOnlyTextsThePresenterProvidesAndNeverUnescapedOutput(): void
    {
        $frame = (new Presenter(new KeyLabels(), new RouteLinks()))->frame('overview', new ViewQuery(), ['available' => true, 'enabled' => true, 'guardMode' => 'enforce', 'retentionDays' => 30]);
        self::assertIsArray($frame['ui']);
        $used  = [];
        $files = array_merge(
            (array) glob(self::ROOT . '/Resources/Private/Templates/ControlCenter/*.html'),
            (array) glob(self::ROOT . '/Resources/Private/Partials/ControlCenter/*.html'),
        );
        self::assertCount(6, $files);
        foreach ($files as $file) {
            $template = (string) file_get_contents((string) $file);
            preg_match_all('/\bui\.([A-Za-z_]+)/', $template, $matches);
            foreach ($matches[1] as $name) {
                $used[$name] = true;
                self::assertArrayHasKey($name, $frame['ui'], basename((string) $file));
            }
            // Recorded hosts, callers and reason codes are data from outside: nothing is printed raw,
            // nothing is executed, styled inline or loaded from another origin.
            self::assertDoesNotMatchRegularExpression(
                '/f:format\.raw|format\.htmlentitiesDecode|->\s*f:format\.raw|<script|\son[a-z]+\s*=|\sstyle\s*=|<style|javascript:|(?:src|href|action|xlink:href)\s*=\s*"(?:https?:)?\/\//i',
                $template,
                basename((string) $file),
            );
            self::assertStringNotContainsString('f:translate', $template, basename((string) $file) . ': texts come from the presenter');
        }
        ksort($used);
        $provided = array_keys($frame['ui']);
        sort($provided);
        self::assertSame($provided, array_keys($used), 'every provided text is used by a template');
    }

    public function testTheStylesheetLoadsNothingFromOutside(): void
    {
        $styles = (string) file_get_contents(self::ROOT . '/Resources/Public/Css/control-center.css');
        self::assertDoesNotMatchRegularExpression('/@import|url\s*\(|expression\s*\(|https?:/i', $styles);
    }

    public function testEveryFactorReasonLevelAndPeriodHasItsTexts(): void
    {
        $units = self::units('locallang_mod.xlf');
        foreach (array_keys(RiskAssessor::WEIGHTS) as $factor) {
            self::assertArrayHasKey('factor.' . $factor, $units);
            self::assertArrayHasKey('factor.' . $factor . '.evidence', $units);
            // The evidence names the decisions that were not blocked and, where it can happen, the blocked ones.
            $placeholders = self::placeholders($units['factor.' . $factor . '.evidence']['source']);
            self::assertContains('%2$s', $placeholders, $factor);
            self::assertSame([], array_values(array_diff($placeholders, ['%1$s', '%2$s'])), $factor);
        }
        foreach (array_keys(RiskAssessor::REASON_FACTORS) as $reason) {
            self::assertArrayHasKey('reason.' . $reason . '.trigger', $units);
            self::assertArrayHasKey('reason.' . $reason . '.next', $units);
        }
        self::assertArrayHasKey('reason.address_forbidden.trigger', $units);
        self::assertArrayHasKey('reason.address_forbidden.next', $units);
        foreach ([RiskAssessor::LEVEL_LOW, RiskAssessor::LEVEL_MEDIUM, RiskAssessor::LEVEL_HIGH, RiskAssessor::LEVEL_CRITICAL] as $level) {
            self::assertArrayHasKey('level.' . $level, $units);
        }
        foreach (Period::cases() as $period) {
            self::assertArrayHasKey('period.' . $period->value, $units);
        }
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
