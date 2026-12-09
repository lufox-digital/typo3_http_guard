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
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;

/** Labels from the module language file, resolved with the language service of the backend user. */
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

        return $text !== '' ? $text : $fallback;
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

    public function time(int $timestamp): string
    {
        return $timestamp <= 0 ? '' : date('Y-m-d H:i', $timestamp);
    }

    public function manualLanguage(): string
    {
        return str_starts_with($this->language(), 'de') ? 'de' : 'en';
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
