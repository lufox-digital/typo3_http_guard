<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

use NumberFormatter;
use Throwable;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

/**
 * Labels from the module language file, resolved with the language service of the backend user.
 *
 * A label names the policy file as {policyFile} and the command line tool as {typo3}: both paths
 * differ between installations with and without Composer.
 *
 * @internal
 */
final class Labels implements LabelsInterface
{
    public const FILE = 'LLL:EXT:nr_http_guard/Resources/Private/Language/locallang_mod.xlf:';

    private ?LanguageService $service   = null;
    private ?NumberFormatter $formatter = null;
    private ?string $language           = null;

    public function __construct(private readonly LanguageServiceFactory $factory) {}

    public function get(string $key, string $fallback = ''): string
    {
        try {
            $text = $this->service()->sL(self::FILE . $key);
        } catch (Throwable) {
            $text = '';
        }

        return $text !== '' ? strtr($text, $this->paths()) : $fallback;
    }

    public function format(string $key, array $arguments, string $fallback = ''): string
    {
        $pattern = $this->get($key, $fallback);
        try {
            return vsprintf($pattern, $arguments);
        } catch (Throwable) {
            // A translation with a broken placeholder must not break the page.
            return $pattern;
        }
    }

    public function number(int $value): string
    {
        if (!$this->formatter instanceof NumberFormatter) {
            try {
                $this->formatter = new NumberFormatter($this->language(), NumberFormatter::DECIMAL);
            } catch (Throwable) {
                return (string) $value;
            }
        }
        $formatted = $this->formatter->format($value);

        return is_string($formatted) ? $formatted : (string) $value;
    }

    public function percent(float $percentage): string
    {
        $value = round($percentage, 1);
        try {
            $formatter = new NumberFormatter($this->language(), NumberFormatter::PERCENT);
            $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 1);
            $formatted = $formatter->format($value / 100);
        } catch (Throwable) {
            $formatted = false;
        }

        return is_string($formatted) ? $formatted : $value . '%';
    }

    public function time(int $timestamp): string
    {
        return $timestamp <= 0 ? '' : date($this->pattern('ddmmyy', 'Y-m-d') . ' ' . $this->pattern('hhmm', 'H:i'), $timestamp);
    }

    public function date(int $timestamp): string
    {
        return $timestamp <= 0 ? '' : date($this->pattern('ddmmyy', 'Y-m-d'), $timestamp);
    }

    public function slot(int $timestamp, bool $daily): string
    {
        if (!$daily) {
            return date($this->pattern('hhmm', 'H:i'), $timestamp);
        }
        // The charts cover a month at most: the year is left out, with the separator next to it.
        $day = trim(str_replace(['Y', 'y', 'o'], '', $this->pattern('ddmmyy', 'Y-m-d')), '-/ ,');

        return date($day !== '' ? $day : 'm-d', $timestamp);
    }

    public function manualLanguage(): string
    {
        return str_starts_with($this->language(), 'de') ? 'de' : 'en';
    }

    public function manualVersion(): string
    {
        try {
            return ExtensionManagementUtility::getExtensionVersion('nr_http_guard');
        } catch (Throwable) {
            return '';
        }
    }

    /** @return array<string,string> placeholder => path on this installation */
    private function paths(): array
    {
        try {
            $project  = Environment::getProjectPath() . '/';
            $settings = Environment::getConfigPath() . '/system/additional.php';
            $composer = Environment::isComposerMode();
        } catch (Throwable) {
            // Outside of a started TYPO3 the usual paths of a Composer installation are named.
            [$project, $settings, $composer] = ['', 'config/system/additional.php', true];
        }

        return [
            '{policyFile}' => $project !== '' && str_starts_with($settings, $project) ? substr($settings, strlen($project)) : $settings,
            '{typo3}'      => $composer ? 'vendor/bin/typo3' : 'typo3/sysext/core/bin/typo3',
        ];
    }

    /** The date or time format that the installation has set for the whole backend. */
    private function pattern(string $setting, string $default): string
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $system        = is_array($configuration) ? $configuration['SYS'] ?? null : null;
        $pattern       = is_array($system) ? $system[$setting] ?? null : null;

        return is_string($pattern) && $pattern !== '' ? $pattern : $default;
    }

    private function language(): string
    {
        if ($this->language === null) {
            try {
                $locale = (string) $this->service()->getLocale();
            } catch (Throwable) {
                $locale = '';
            }
            $locale         = str_replace('-', '_', $locale);
            $this->language = preg_match('/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8})*$/D', $locale) === 1 ? $locale : 'en';
        }

        return $this->language;
    }

    private function service(): LanguageService
    {
        if (!$this->service instanceof LanguageService) {
            $global        = $GLOBALS['LANG'] ?? null;
            $user          = $GLOBALS['BE_USER'] ?? null;
            $preferences   = $user instanceof BackendUserAuthentication ? $user : null;
            $this->service = $global instanceof LanguageService ? $global : $this->factory->createFromUserPreferences($preferences);
        }

        return $this->service;
    }
}
