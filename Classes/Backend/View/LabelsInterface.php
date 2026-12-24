<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Backend\View;

/** @internal Texts of the control center in the language of the backend user. */
interface LabelsInterface
{
    /** The label for a key of the module language file, or the fallback when there is none. */
    public function get(string $key, string $fallback = ''): string;

    /**
     * A label with numbered placeholders (%1$s, %2$d) filled in.
     *
     * @param list<int|string> $arguments
     */
    public function format(string $key, array $arguments, string $fallback = ''): string;

    /** A whole number with the grouping of the user's language. */
    public function number(int $value): string;

    /** A percentage with at most one decimal, with the decimal and percent sign of the user's language. */
    public function percent(float $percentage): string;

    /** A point in time in the server time zone and the format of the installation, or an empty string for "never". */
    public function time(int $timestamp): string;

    /** The day of a point in time, or an empty string for "never". */
    public function date(int $timestamp): string;

    /** Short label of a chart column: the time of an hour, or the day without its year. */
    public function slot(int $timestamp, bool $daily): string;

    /** Language code for links into the manual: "de" or "en". */
    public function manualLanguage(): string;

    /** Version of the installed extension for links into the manual, or an empty string when it is not known. */
    public function manualVersion(): string;
}
