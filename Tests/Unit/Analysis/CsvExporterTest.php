<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\NrHttpGuard\Analysis\CsvExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CsvExporterTest extends TestCase
{
    public function testEveryFieldIsQuotedAndLinesEndWithCarriageReturnLineFeed(): void
    {
        $csv = (new CsvExporter())->render(
            ['Extension', 'Decisions', 'Note'],
            [['news', 12, 'plain'], ['shop "beta"', 0, "line one\nline two, with comma"]],
        );
        self::assertSame(
            "\"Extension\",\"Decisions\",\"Note\"\r\n"
            . "\"news\",\"12\",\"plain\"\r\n"
            . "\"shop \"\"beta\"\"\",\"0\",\"line one\nline two, with comma\"\r\n",
            $csv,
        );
        self::assertSame("\"Only\",\"header\"\r\n", (new CsvExporter())->render(['Only', 'header'], []));
    }

    public function testAFileForASpreadsheetHasSemicolonsAndAByteOrderMark(): void
    {
        self::assertSame(
            "\xEF\xBB\xBF\"Extension\";\"Note\"\r\n\"news\";\"one; two, \"\"three\"\"\"\r\n\"'=1+1\";\"4\"\r\n",
            (new CsvExporter())->render(['Extension', 'Note'], [['news', 'one; two, "three"'], ['=1+1', 4]], true),
        );
    }

    #[DataProvider('cells')]
    public function testCellsThatASpreadsheetWouldEvaluateAreMadeText(int|string $value, string $expected): void
    {
        self::assertSame($expected, CsvExporter::cell($value));
    }

    /** @return iterable<string,array{int|string,string}> */
    public static function cells(): iterable
    {
        yield 'equals sign' => ['=HYPERLINK("https://evil.example","x")', "'=HYPERLINK(\"https://evil.example\",\"x\")"];
        yield 'plus sign' => ['+1+1', "'+1+1"];
        yield 'minus sign' => ['-2+3', "'-2+3"];
        yield 'at sign' => ['@SUM(A1)', "'@SUM(A1)"];
        yield 'formula after leading spaces' => ['   =1+1', "'   =1+1"];
        yield 'formula after a line break' => ["\n=cmd|' /C calc'!A0", "'\n=cmd|' /C calc'!A0"];
        yield 'leading tab' => ["\tvalue", "'\tvalue"];
        yield 'leading carriage return' => ["\rvalue", "'\rvalue"];
        yield 'leading line feed' => ["\nvalue", "'\nvalue"];
        yield 'line feed inside the value' => ["line one\nline two", "line one\nline two"];
        yield 'tab before a formula' => ["\t=1+1", "'\t=1+1"];
        yield 'null bytes are removed before the check' => ["\0=1+1", "'=1+1"];
        yield 'null byte inside' => ["a\0b", 'ab'];
        yield 'caller label of unattributed code' => ['.unknown', '.unknown'];
        yield 'host name' => ['api.example', 'api.example'];
        yield 'operator inside the value' => ['a=b+c-d@e', 'a=b+c-d@e'];
        yield 'empty value' => ['', ''];
        yield 'only white space' => ['   ', '   '];
        yield 'integer' => [42, '42'];
        yield 'negative integer stays a number' => [-7, '-7'];
        yield 'negative number as text is made text' => ['-7', "'-7"];
    }

    public function testADangerousCellStaysOneQuotedField(): void
    {
        $csv = (new CsvExporter())->render(['h'], [['=1+1";=2+2']]);
        self::assertSame("\"h\"\r\n\"'=1+1\"\";=2+2\"\r\n", $csv);
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, $csv);
        rewind($stream);
        self::assertSame(['h'], fgetcsv($stream, null, ',', '"', ''));
        self::assertSame(["'=1+1\";=2+2"], fgetcsv($stream, null, ',', '"', ''));
        fclose($stream);
    }
}
