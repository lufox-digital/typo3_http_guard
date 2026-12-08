<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

use DOMDocument;
use RuntimeException;
use Throwable;
use XMLReader;

use function Netresearch\NrHttpGuard\Research\RustFfi\options;

/*
 * ADR-0020 research: reproduces the defects of the payload prototype that
 * an automated review found after the series of 2026-12-06. They are not
 * fixed, because a fix would change the measured library; README.md,
 * "Known defects", lists them. Each case prints the input size, the time
 * and the peak resident memory of this process (VmHWM), so run one case per
 * process.
 *
 * Usage: php [-d extension=…] reproduce-defects.php --case=NAME [--library=PATH] [--size=N] [--repeat=M]
 *
 * Cases:
 *   html       <p>, N formatting elements, </p>, M paragraphs, through hgp_html_extract
 *              and DOMDocument (defaults N = M = 1000)
 *   names      one XML record with N distinct children and a CSV header of N names,
 *              native and in PHP (default N = 20000)
 *   ext-width  one XML record with N children, then M records with one child,
 *              through hgp_ext_xml_rows (needs the extension; defaults N = M = 1000)
 *   csv-file   hgp_csv_file_ndjson on a file whose only record is one quoted field
 *              of N MiB (default 100)
 *   same-path  hgp_csv_file_ndjson with the same path as source and target
 *   attr-ref   character references in attribute values that XML 1.0 forbids
 */

$root = dirname(__DIR__, 4);
require_once $root . '/Tests/bootstrap.php';
require_once dirname(__DIR__) . '/support.php';
require_once __DIR__ . '/payload-support.php';
require_once __DIR__ . '/baselines.php';
require_once __DIR__ . '/PayloadNative.php';

$options = options($argv, [
    'library'  => __DIR__ . '/target/release/libhttp_guard_payload.so',
    'case'     => '',
    'size'     => '0',
    'repeat'   => '0',
    'work-dir' => sys_get_temp_dir(),
]);
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This research script runs on the command line only.\n");
    exit(2);
}
$native = PayloadNative::load((string) $options['library'], __DIR__ . '/http_guard_payload.h');
$size   = (int) $options['size'];
$repeat = (int) $options['repeat'];

/**
 * Runs $work and prints its elapsed time and outcome.
 */
function attempt(string $label, callable $work): void
{
    $started = hrtime(true);
    try {
        $outcome = $work();
    } catch (Throwable $failure) {
        $outcome = $failure::class . ': ' . $failure->getMessage();
    }
    printf("%-44s %8.3f s  %s\n", $label, (hrtime(true) - $started) / 1e9, is_string($outcome) ? $outcome : json_encode($outcome, JSON_THROW_ON_ERROR));
}

function peak(): string
{
    return sprintf('peak resident memory of the process: %d MiB', intdiv(processMemoryKb('VmHWM') ?? 0, 1024));
}

switch ((string) $options['case']) {
    case 'html':
        $formatting = $size > 0 ? $size : 1000;
        $paragraphs = $repeat > 0 ? $repeat : 1000;
        $html       = '<!DOCTYPE html><html><head><title>t</title></head><body><p>';
        for ($index = 0; $index < $formatting; ++$index) {
            $html .= '<b id=' . $index . '>';
        }
        $html .= '</p>' . str_repeat('<p>x</p>', $paragraphs) . '</body></html>';
        printf("input: %d bytes\n", strlen($html));
        attempt('DOMDocument::loadHTML()', static function () use ($html): string {
            $document = new DOMDocument();
            $previous = libxml_use_internal_errors(true);
            $document->loadHTML($html);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            return peak();
        });
        attempt('hgp_html_extract', static function () use ($native, $html): string {
            $native->htmlExtract($html);

            return peak();
        });

        break;

    case 'names':
        $count = $size > 0 ? $size : 20000;
        $xml   = '<root><r>';
        for ($index = 0; $index < $count; ++$index) {
            $xml .= '<c' . $index . '>v</c' . $index . '>';
        }
        $xml .= '</r></root>';
        $csv = implode(',', array_map(static fn (int $index): string => 'h' . $index, range(0, $count - 1))) . "\n" . implode(',', array_fill(0, $count, 'x')) . "\n";
        printf("XML: %d bytes, CSV: %d bytes\n", strlen($xml), strlen($csv));
        attempt('XMLReader over the XML', static function () use ($xml): int {
            $reader = XMLReader::XML($xml);
            $count  = 0;
            while ($reader->read()) {
                $count += $reader->nodeType === XMLReader::ELEMENT ? 1 : 0;
            }

            return $count;
        });
        attempt('hgp_xml_rows', static fn (): int => strlen($native->xmlRowsJson($xml, 'r')));
        attempt('fgetcsv() + array_combine()', static fn (): int => count(csvRowsFromString($csv)[0] ?? []));
        attempt('hgp_csv_json', static fn (): int => strlen($native->csvJson($csv)));

        break;

    case 'ext-width':
        if (!function_exists('hgp_ext_xml_rows')) {
            fwrite(STDERR, "Load the extension with -d extension=…\n");
            exit(2);
        }
        $children = $size > 0 ? $size : 1000;
        $records  = $repeat > 0 ? $repeat : 1000;
        $xml      = '<root><r>';
        for ($index = 0; $index < $children; ++$index) {
            $xml .= '<c' . $index . '>v</c' . $index . '>';
        }
        $xml .= '</r>' . str_repeat('<r><a>v</a></r>', $records) . '</root>';
        printf("input: %d bytes, memory_limit %s\n", strlen($xml), (string) ini_get('memory_limit'));
        $before = memory_get_usage();
        $rows   = hgp_ext_xml_rows($xml, 'r', '');
        $held   = memory_get_usage() - $before;
        $json   = json_encode($rows, JSON_THROW_ON_ERROR);
        unset($rows);
        $before  = memory_get_usage();
        $decoded = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        printf("rows from the extension hold %.1f MiB; the same rows from json_decode() %.1f MiB (%d rows)\n", $held / 1048576, (memory_get_usage() - $before) / 1048576, is_array($decoded) ? count($decoded) : 0);

        break;

    case 'csv-file':
        $directory = scratchDirectory((string) $options['work-dir'], 'defects');
        $source    = $directory . '/one-field.csv';
        $stream    = fopen($source, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Cannot create the source file.');
        }
        fwrite($stream, "id,text\n1,\"");
        $block = str_repeat('a', 1048576);
        for ($index = 0; $index < ($size > 0 ? $size : 100); ++$index) {
            fwrite($stream, $block);
        }
        fwrite($stream, "\"\n");
        fclose($stream);
        unset($block);
        printf("input: %d bytes in one record\n", (int) filesize($source));
        attempt('hgp_csv_file_ndjson', static fn (): array => $native->csvFileToNdjson($source, $directory . '/one-field.ndjson') + ['peak' => peak()]);
        removeScratchFile($source);
        removeScratchFile($directory . '/one-field.ndjson');
        removeScratchDirectory($directory);

        break;

    case 'same-path':
        $directory = scratchDirectory((string) $options['work-dir'], 'defects');
        $file      = $directory . '/same.csv';
        file_put_contents($file, "id,text\n1,a\n2,b\n");
        printf("before: %d bytes\n", (int) filesize($file));
        attempt('hgp_csv_file_ndjson(same, same)', static fn (): array => $native->csvFileToNdjson($file, $file));
        clearstatcache();
        printf("after: %d bytes\n", (int) filesize($file));
        removeScratchFile($file);
        removeScratchDirectory($directory);

        break;

    case 'attr-ref':
        foreach (['<root><r a="x&#1;y"/></root>', '<root><r a="x&#xFFFE;y"/></root>', '<root><r>x&#1;y</r></root>'] as $xml) {
            $previous = libxml_use_internal_errors(true);
            $accepted = simplexml_load_string($xml) !== false;
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            attempt($xml, static function () use ($native, $xml, $accepted): string {
                try {
                    $outcome = 'returns ' . $native->xmlRowsJson($xml, 'r');
                } catch (RuntimeException $failure) {
                    $outcome = 'refuses (' . $failure->getMessage() . ')';
                }

                return 'native ' . $outcome . '; libxml2 ' . ($accepted ? 'accepts' : 'refuses');
            });
        }

        break;

    default:
        fwrite(STDERR, "Name a case: --case=html|names|ext-width|csv-file|same-path|attr-ref\n");
        exit(2);
}
