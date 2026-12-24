<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Statistics;

use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatisticsSettingsTest extends TestCase
{
    private mixed $originalGlobals;
    private bool $hadGlobals;

    protected function setUp(): void
    {
        $this->hadGlobals      = array_key_exists('TYPO3_CONF_VARS', $GLOBALS);
        $this->originalGlobals = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->hadGlobals) {
            $GLOBALS['TYPO3_CONF_VARS'] = $this->originalGlobals;
        } else {
            unset($GLOBALS['TYPO3_CONF_VARS']);
        }
    }

    public function testTheConfigurationTemplateGivesEveryInstallationTheDocumentedDefaults(): void
    {
        // TYPO3 writes these values into the settings of an installation: they, not the fallbacks
        // of the class, are what a new installation runs with.
        $template = file_get_contents(dirname(__DIR__, 3) . '/ext_conf_template.txt');
        self::assertIsString($template);
        preg_match_all('/^(\w+) = (.*)$/m', $template, $matches, PREG_SET_ORDER);
        $values = [];
        foreach ($matches as [, $name, $value]) {
            $values[$name] = $value;
        }
        self::assertSame(
            ['statisticsEnabled' => '0', 'statisticsRecordDestinations' => '1', 'statisticsDeriveDestinationKey' => '0', 'statisticsRetentionDays' => '30', 'statisticsMaxRowsPerHour' => '500'],
            $values,
        );
        self::assertEquals(new StatisticsSettings(), StatisticsSettings::fromArray($values));
    }

    /** @param array{bool,int,int,bool,bool} $expected */
    #[DataProvider('inputs')]
    public function testInvalidValuesFallBackAndNumbersAreClamped(mixed $raw, array $expected): void
    {
        $settings = StatisticsSettings::fromArray($raw);
        self::assertSame(
            $expected,
            [$settings->enabled, $settings->retentionDays, $settings->maxRowsPerHour, $settings->recordDestinations, $settings->deriveDestinationKey],
        );
    }

    /** @return iterable<string,array{mixed,array{bool,int,int,bool,bool}}> */
    public static function inputs(): iterable
    {
        // Nothing is recorded or derived from the encryption key unasked, and the module shows at most 30 days.
        $defaults = [false, 30, 500, true, false];
        yield 'no configuration' => [null, $defaults];
        yield 'not an array' => ['1', $defaults];
        yield 'empty array' => [[], $defaults];
        yield 'extension configuration strings' => [
            ['statisticsEnabled' => '0', 'statisticsRetentionDays' => '45', 'statisticsMaxRowsPerHour' => '250', 'statisticsRecordDestinations' => '0', 'statisticsDeriveDestinationKey' => '1'],
            [false, 45, 250, false, true],
        ];
        yield 'native types' => [
            ['statisticsEnabled' => true, 'statisticsRetentionDays' => 7, 'statisticsMaxRowsPerHour' => 5000, 'statisticsRecordDestinations' => true, 'statisticsDeriveDestinationKey' => true],
            [true, 7, 5000, true, true],
        ];
        yield 'numbers are clamped to their bounds' => [
            ['statisticsRetentionDays' => '0', 'statisticsMaxRowsPerHour' => '999999999'],
            [false, 1, 20000, true, false],
        ];
        yield 'upper retention bound and lower row bound' => [
            ['statisticsRetentionDays' => 100000, 'statisticsMaxRowsPerHour' => 1],
            [false, 730, 50, true, false],
        ];
        yield 'an unclear switch is off, an unclear number has its default' => [
            ['statisticsEnabled' => 'maybe', 'statisticsRetentionDays' => '-5', 'statisticsMaxRowsPerHour' => [1], 'statisticsRecordDestinations' => 2, 'statisticsDeriveDestinationKey' => 'maybe'],
            [false, 30, 500, false, false],
        ];
        yield 'numbers with signs, spaces or fractions are not numbers' => [
            ['statisticsRetentionDays' => ' 30', 'statisticsMaxRowsPerHour' => '2e3'],
            $defaults,
        ];
        yield 'a switch that is null has its default' => [['statisticsEnabled' => null, 'statisticsRecordDestinations' => null, 'statisticsDeriveDestinationKey' => null], $defaults];
    }

    public function testConfigurationReadsTheExtensionConfigurationOnceAndToleratesBrokenGlobals(): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = ['EXTENSIONS' => ['nr_http_guard' => ['statisticsEnabled' => '0', 'statisticsRetentionDays' => '14']]];
        $configuration              = new StatisticsConfiguration();
        self::assertFalse($configuration->settings()->enabled);
        self::assertSame(14, $configuration->settings()->retentionDays);
        $GLOBALS['TYPO3_CONF_VARS'] = ['EXTENSIONS' => ['nr_http_guard' => ['statisticsEnabled' => '1']]];
        self::assertFalse($configuration->settings()->enabled, 'settings are read once per process');

        foreach ([null, 'broken', ['EXTENSIONS' => 'broken'], ['EXTENSIONS' => ['nr_http_guard' => 'broken']]] as $globals) {
            $GLOBALS['TYPO3_CONF_VARS'] = $globals;
            self::assertEquals(new StatisticsSettings(), (new StatisticsConfiguration())->settings());
        }
        unset($GLOBALS['TYPO3_CONF_VARS']);
        self::assertEquals(new StatisticsSettings(), (new StatisticsConfiguration())->settings());

        $fixed = new StatisticsSettings(false, 3, 77, false, true);
        self::assertSame($fixed, StatisticsConfiguration::fixed($fixed)->settings());
    }

    /** A value that names no clear "on" records less instead of more, whatever the default is. */
    #[DataProvider('switches')]
    public function testOnlyAClearOnValueSwitchesOn(mixed $value, bool $expected): void
    {
        $settings = StatisticsSettings::fromArray(['statisticsEnabled' => $value, 'statisticsRecordDestinations' => $value, 'statisticsDeriveDestinationKey' => $value]);
        self::assertSame([$expected, $expected, $expected], [$settings->enabled, $settings->recordDestinations, $settings->deriveDestinationKey]);
    }

    /** @return iterable<string,array{mixed,bool}> */
    public static function switches(): iterable
    {
        foreach ([true, 1, '1', 'true', 'on', 'yes', 'TRUE', 'On', 'YES', ' 1', "yes\n"] as $on) {
            yield 'on: ' . json_encode($on) . ' (' . gettype($on) . ')' => [$on, true];
        }
        foreach ([false, 0, '0', 'false', 'off', 'no', 'FALSE', 'Off', 'No', '', ' ', 'maybe', 'disabled', 2, '2', 0.0, 1.0, '1.0', '01', [1], [true], []] as $off) {
            yield 'off: ' . json_encode($off) . ' (' . gettype($off) . ')' => [$off, false];
        }
    }

    public function testTheSwitchesOfASettingsObjectDefaultToWhatTheParserYields(): void
    {
        self::assertEquals(StatisticsSettings::fromArray([]), new StatisticsSettings());
        self::assertSame([30, 500], [StatisticsSettings::DEFAULT_RETENTION_DAYS, StatisticsSettings::DEFAULT_MAX_ROWS_PER_HOUR]);
    }

    public function testANumberFollowedByALineBreakIsNotANumber(): void
    {
        $settings = StatisticsSettings::fromArray(['statisticsRetentionDays' => "45\n", 'statisticsMaxRowsPerHour' => "250\n"]);
        self::assertSame([30, 500], [$settings->retentionDays, $settings->maxRowsPerHour]);
        $settings = StatisticsSettings::fromArray(['statisticsRetentionDays' => '0045', 'statisticsMaxRowsPerHour' => '1000000000']);
        self::assertSame([45, 500], [$settings->retentionDays, $settings->maxRowsPerHour], 'nine digits are read, ten are not');
        $settings = StatisticsSettings::fromArray(['statisticsRetentionDays' => 730, 'statisticsMaxRowsPerHour' => 50]);
        self::assertSame([730, 50], [$settings->retentionDays, $settings->maxRowsPerHour]);
        $settings = StatisticsSettings::fromArray(['statisticsRetentionDays' => 1, 'statisticsMaxRowsPerHour' => 20000]);
        self::assertSame([1, 20000], [$settings->retentionDays, $settings->maxRowsPerHour]);
        $settings = StatisticsSettings::fromArray(['statisticsRetentionDays' => 731, 'statisticsMaxRowsPerHour' => 49]);
        self::assertSame([730, 50], [$settings->retentionDays, $settings->maxRowsPerHour]);
        $settings = StatisticsSettings::fromArray(['statisticsRetentionDays' => -4, 'statisticsMaxRowsPerHour' => 20001]);
        self::assertSame([1, 20000], [$settings->retentionDays, $settings->maxRowsPerHour]);
    }
}
