<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use Netresearch\NrHttpGuard\Backend\View\LabelsInterface;
use RuntimeException;

/** Labels read from a shipped language file. A key the file does not have is recorded. */
final class FileLabels implements LabelsInterface
{
    /** @var array<string,string> */
    public array $labels = [];

    /** @var list<string> */
    public array $missing = [];

    public function __construct(private readonly string $language = 'en', string $file = 'locallang_mod.xlf')
    {
        $path     = dirname(__DIR__, 2) . '/Resources/Private/Language/' . ($language === 'en' ? '' : $language . '.') . $file;
        $document = simplexml_load_string((string) file_get_contents($path));
        if ($document === false) {
            throw new RuntimeException('Language file cannot be read: ' . $path);
        }
        foreach ($document->file->body->{'trans-unit'} as $unit) {
            $this->labels[(string) $unit['id']] = (string) ($language === 'en' ? $unit->source : $unit->target);
        }
    }

    public function get(string $key, string $fallback = ''): string
    {
        if (!isset($this->labels[$key])) {
            $this->missing[] = $key;

            return $fallback;
        }

        return strtr($this->labels[$key], ['{policyFile}' => 'config/system/additional.php', '{typo3}' => 'vendor/bin/typo3']);
    }

    public function format(string $key, array $arguments, string $fallback = ''): string
    {
        return vsprintf($this->get($key, $fallback), $arguments);
    }

    public function number(int $value): string
    {
        return number_format($value, 0, '.', $this->language === 'en' ? ',' : '.');
    }

    public function percent(float $percentage): string
    {
        return $this->language === 'en' ? round($percentage, 1) . '%' : str_replace('.', ',', (string) round($percentage, 1)) . ' %';
    }

    public function time(int $timestamp): string
    {
        return $timestamp <= 0 ? '' : gmdate('Y-m-d H:i', $timestamp);
    }

    public function date(int $timestamp): string
    {
        return $timestamp <= 0 ? '' : gmdate('Y-m-d', $timestamp);
    }

    public function slot(int $timestamp, bool $daily): string
    {
        return gmdate($daily ? 'm-d' : 'H:i', $timestamp);
    }

    public function manualLanguage(): string
    {
        return $this->language === 'de' ? 'de' : 'en';
    }

    public function manualVersion(): string
    {
        return '';
    }
}
