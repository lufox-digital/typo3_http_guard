<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use Netresearch\NrHttpGuard\Backend\View\LabelsInterface;

/**
 * Labels that show which key and arguments were asked for: "[key]", "[key|argument|…]",
 * "#number", "%percentage" and "@timestamp". Tests can then state the exact request for every text.
 */
final class KeyLabels implements LabelsInterface
{
    /** @var array<string,true> */
    public array $requested = [];

    public function __construct(private readonly string $manual = 'en', private readonly string $version = '') {}

    public function get(string $key, string $fallback = ''): string
    {
        $this->requested[$key] = true;

        return '[' . $key . ']';
    }

    public function format(string $key, array $arguments, string $fallback = ''): string
    {
        $this->requested[$key] = true;

        return '[' . $key . '|' . implode('|', array_map(strval(...), $arguments)) . ']';
    }

    public function number(int $value): string
    {
        return '#' . $value;
    }

    public function percent(float $percentage): string
    {
        return '%' . round($percentage, 1);
    }

    public function time(int $timestamp): string
    {
        return $timestamp <= 0 ? '' : '@' . $timestamp;
    }

    public function date(int $timestamp): string
    {
        return $timestamp <= 0 ? '' : '@day' . $timestamp;
    }

    public function slot(int $timestamp, bool $daily): string
    {
        return ($daily ? '@slot' : '@clock') . $timestamp;
    }

    public function manualLanguage(): string
    {
        return $this->manual;
    }

    public function manualVersion(): string
    {
        return $this->version;
    }
}
