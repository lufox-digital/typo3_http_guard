<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

/**
 * Writes RFC 4180 CSV that a spreadsheet opens as data only.
 *
 * Every field is quoted. A field whose first character, after leading white space, would
 * start a formula (= + - @) or that starts with a tab, carriage return or line feed is
 * prefixed with an apostrophe, so a spreadsheet shows it as text instead of evaluating it.
 *
 * @internal
 */
final class CsvExporter
{
    /** Marks a file as UTF-8 for spreadsheet programs that would otherwise guess the encoding. */
    private const BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    /**
     * @param list<string>               $header
     * @param iterable<list<int|string>> $rows
     * @param bool                       $spreadsheet for opening in a spreadsheet program with a double click:
     *                                                semicolons, which Excel expects where the comma is the
     *                                                decimal sign, and a byte order mark
     */
    public function render(array $header, iterable $rows, bool $spreadsheet = false): string
    {
        $separator = $spreadsheet ? ';' : ',';
        $lines     = [$this->line($header, $separator)];
        foreach ($rows as $row) {
            $lines[] = $this->line($row, $separator);
        }

        return ($spreadsheet ? self::BYTE_ORDER_MARK : '') . implode("\r\n", $lines) . "\r\n";
    }

    public static function cell(int|string $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        $value = str_replace("\0", '', $value);
        $first = ltrim($value, " \t\r\n")[0] ?? '';
        if (in_array($first, ['=', '+', '-', '@'], true) || in_array($value[0] ?? '', ["\t", "\r", "\n"], true)) {
            $value = "'" . $value;
        }

        return $value;
    }

    /** @param list<int|string> $row */
    private function line(array $row, string $separator): string
    {
        return implode(
            $separator,
            array_map(static fn (int|string $value): string => '"' . str_replace('"', '""', self::cell($value)) . '"', $row),
        );
    }
}
