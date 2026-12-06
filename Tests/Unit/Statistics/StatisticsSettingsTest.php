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

    /** @param array{bool,int,int,bool} $expected */
    #[DataProvider('inputs')]
    public function testInvalidValuesFallBackAndNumbersAreClamped(mixed $raw, array $expected): void
    {
        $settings = StatisticsSettings::fromArray($raw);
        self::assertSame(
            $expected,
            [$settings->enabled, $settings->retentionDays, $settings->maxRowsPerHour, $settings->recordDestinations],
        );
    }

    /** @return iterable<string,array{mixed,array{bool,int,int,bool}}> */
    public static function inputs(): iterable
    {
        $defaults = [true, 90, 1000, true];
        yield 'no configuration' => [null, $defaults];
        yield 'not an array' => ['1', $defaults];
        yield 'empty array' => [[], $defaults];
        yield 'extension configuration strings' => [
            ['statisticsEnabled' => '0', 'statisticsRetentionDays' => '30', 'statisticsMaxRowsPerHour' => '250', 'statisticsRecordDestinations' => '0'],
            [false, 30, 250, false],
        ];
        yield 'native types' => [
            ['statisticsEnabled' => false, 'statisticsRetentionDays' => 7, 'statisticsMaxRowsPerHour' => 5000, 'statisticsRecordDestinations' => true],
            [false, 7, 5000, true],
        ];
        yield 'numbers are clamped to their bounds' => [
            ['statisticsRetentionDays' => '0', 'statisticsMaxRowsPerHour' => '999999999'],
            [true, 1, 20000, true],
        ];
        yield 'upper retention bound and lower row bound' => [
            ['statisticsRetentionDays' => 100000, 'statisticsMaxRowsPerHour' => 1],
            [true, 730, 50, true],
        ];
        yield 'garbage keeps the defaults' => [
            ['statisticsEnabled' => 'maybe', 'statisticsRetentionDays' => '-5', 'statisticsMaxRowsPerHour' => [1], 'statisticsRecordDestinations' => 2],
            $defaults,
        ];
        yield 'numbers with signs, spaces or fractions are not numbers' => [
            ['statisticsRetentionDays' => ' 30', 'statisticsMaxRowsPerHour' => '2e3'],
            $defaults,
        ];
        yield 'empty string disables nothing' => [['statisticsEnabled' => ''], $defaults];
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

        $fixed = new StatisticsSettings(false, 3, 77, false);
        self::assertSame($fixed, StatisticsConfiguration::fixed($fixed)->settings());
    }

    #[DataProvider('switches')]
    public function testOnlyAnExplicitOffValueTurnsASwitchOff(mixed $value, bool $expected): void
    {
        $settings = StatisticsSettings::fromArray(['statisticsEnabled' => $value, 'statisticsRecordDestinations' => $value]);
        self::assertSame([$expected, $expected], [$settings->enabled, $settings->recordDestinations]);
    }

    /** @return iterable<string,array{mixed,bool}> */
    public static function switches(): iterable
    {
        foreach ([false, 0, '0', 'false', 'off', 'no'] as $off) {
            yield 'off: ' . var_export($off, true) => [$off, false];
        }
        foreach ([true, 1, '1', 'true', 'on', 'yes', null, '', 'maybe', 2, 0.0, '0.0', '00', ' 0', 'FALSE', 'Off', [0], [false]] as $on) {
            yield 'on: ' . json_encode($on) . ' (' . gettype($on) . ')' => [$on, true];
        }
    }

    public function testANumberFollowedByALineBreakIsNotANumber(): void
    {
        $settings = StatisticsSettings::fromArray(['statisticsRetentionDays' => "30\n", 'statisticsMaxRowsPerHour' => "250\n"]);
        self::assertSame([90, 1000], [$settings->retentionDays, $settings->maxRowsPerHour]);
        $settings = StatisticsSettings::fromArray(['statisticsRetentionDays' => '0030', 'statisticsMaxRowsPerHour' => '1000000000']);
        self::assertSame([30, 1000], [$settings->retentionDays, $settings->maxRowsPerHour], 'nine digits are read, ten are not');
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
