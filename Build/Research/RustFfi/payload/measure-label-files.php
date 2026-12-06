<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SimpleXMLElement;
use SplFileInfo;
use Throwable;

use function Netresearch\NrHttpGuard\Research\RustFfi\environment;
use function Netresearch\NrHttpGuard\Research\RustFfi\formatDuration;
use function Netresearch\NrHttpGuard\Research\RustFfi\options;
use function Netresearch\NrHttpGuard\Research\RustFfi\writeReport;

/*
 * ADR-0020 research: the label files of TYPO3 Core. Every installation turns
 * them into PHP arrays when the localization cache is warmed up and again
 * after each flush of that cache (CacheWarmer, LocalizationFactory,
 * XliffLoader). They are the opposite size class to the XLIFF import of the
 * payload workloads: a few hundred documents of a few kilobytes, one parse
 * each, and the result must be a PHP array.
 *
 * Implementations, all with the same result for every file:
 *
 * - php: a port of XliffLoader::parseXliffFromRoot() of TYPO3 Core main
 *   (commit 9da8f0d): SimpleXML, XLIFF 1.2 and 2.0, xml:space, approval and
 *   deprecated units. Plural forms are left out because no Core file has one.
 * - ffi: the native XML record reader of this prototype through FFI; it
 *   returns JSON text, which json_decode() turns into rows, and PHP maps the
 *   rows to labels with the same rules.
 * - extension: the same reader as a PHP extension that returns the rows as
 *   PHP arrays; the same mapping.
 * - ffi floor: one FFI call per file that copies the document and parses
 *   nothing, the least that any FFI variant pays per file.
 *
 * Beside the parse, the script times what Core does next with each result:
 * the cache "l10n" (VariableFrontend with SimpleFileBackend) serializes the
 * array and writes it to a file. The Symfony translator and the catalogue
 * building of Core are not part of the measurement.
 *
 * Usage: php measure-label-files.php --core=PATH [--library=PATH] [--report=PATH]
 *            [--series=NAME] [--rounds=N] [--skip-timings] [--wait-seconds=N]
 *
 * PATH is a checkout of TYPO3 Core (https://github.com/TYPO3/typo3). The
 * label files are all *.xlf files below typo3/sysext except tests, the
 * styleguide extension and the ISO lists; the ISO lists (country and language
 * names, translated) are a second set.
 */

$root = dirname(__DIR__, 4);
require_once $root . '/Tests/bootstrap.php';
require_once dirname(__DIR__) . '/support.php';
require_once __DIR__ . '/payload-support.php';
require_once __DIR__ . '/PayloadNative.php';

$options = options($argv, [
    'core'         => '',
    'library'      => __DIR__ . '/target/release/libhttp_guard_payload.so',
    'report'       => $root . '/.Build/reports/payload-labels.json',
    'series'       => 'adhoc',
    'rounds'       => '15',
    'wait-seconds' => '120',
    'work-dir'     => sys_get_temp_dir(),
    'skip-timings' => false,
]);
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This research script runs on the command line only.\n");
    exit(2);
}
$core    = rtrim((string) $options['core'], '/');
$library = (string) $options['library'];
$header  = __DIR__ . '/http_guard_payload.h';
if ($core === '' || !is_dir($core . '/typo3/sysext')) {
    fwrite(STDERR, "Give the path of a TYPO3 Core checkout with --core=PATH.\n");
    exit(2);
}
if (!extension_loaded('ffi') || !is_file($library)) {
    fwrite(STDERR, "FFI is not loaded or the native library is missing: {$library}\nBuild it first: cargo build --release --locked\n");
    exit(2);
}
$timed    = $options['skip-timings'] === false;
$rounds   = max(1, (int) $options['rounds']);
$hasExt   = function_exists('hgp_ext_xml_rows');
$coreHead = trim((string) shell_exec('git -C ' . escapeshellarg($core) . ' rev-parse HEAD 2>/dev/null'));
$quiet    = $timed ? waitForQuietMachine(3.0, 5, max(1, (int) $options['wait-seconds'])) : ['attempts' => 0, 'load' => null, 'quiet' => true];
$native   = PayloadNative::load($library, $header);
$cacheDir = rtrim((string) $options['work-dir'], '/') . '/hgp-l10n-' . getmypid();
if (!is_dir($cacheDir) && !mkdir($cacheDir, 0700) && !is_dir($cacheDir)) {
    throw new RuntimeException('Cannot create the cache directory.');
}

$sets     = ['labels' => [], 'iso' => []];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($core . '/typo3/sysext', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    /** @var SplFileInfo $file */
    $path = $file->getPathname();
    if ($file->getExtension() !== 'xlf' || str_contains($path, '/Tests/') || str_contains($path, '/styleguide/')) {
        continue;
    }
    $set                   = str_contains($path, '/Resources/Private/Language/Iso/') ? 'iso' : 'labels';
    $relative              = substr($path, strlen($core) + 1);
    $sets[$set][$relative] = (string) file_get_contents($path);
}
foreach ($sets as $name => $files) {
    ksort($files, SORT_STRING);
    $sets[$name] = $files;
}

$environment = environment($root) + [
    'library'           => ['bytes' => filesize($library), 'sha256' => hash_file('sha256', $library)],
    'series'            => (string) $options['series'],
    'libxml'            => LIBXML_DOTTED_VERSION,
    'payloadExtension'  => $hasExt,
    'core'              => ['commit' => $coreHead !== '' ? $coreHead : null],
    'quietBeforeSeries' => $quiet,
    'mallocTrim'        => settleMemory(true),
];
printf(
    "PHP %s, libxml2 %s, Core %s, series %s, load average %s\n\n",
    $environment['php'],
    LIBXML_DOTTED_VERSION,
    $coreHead !== '' ? substr($coreHead, 0, 7) : 'unknown',
    (string) $options['series'],
    is_array($environment['loadAverage']) ? sprintf('%.2f', $environment['loadAverage'][0]) : 'unknown',
);

/** @var array<string, callable(string): array<string, string>> $implementations */
$implementations = [
    'php: SimpleXML (port of Core XliffLoader)' => static fn (string $xml): array => coreLabels($xml),
    'ffi: rows as JSON, json_decode(), mapping' => static function (string $xml) use ($native): array {
        [$record, $inherit, $version2] = recordOf($xml);

        return labelsFromRows($native->xmlRows($xml, $record, $inherit), $version2);
    },
];
if ($hasExt) {
    $implementations['extension: rows as arrays, mapping'] = static function (string $xml): array {
        [$record, $inherit, $version2] = recordOf($xml);

        /** @var list<array<string, string>> $rows */
        $rows = hgp_ext_xml_rows($xml, $record, $inherit);

        return labelsFromRows($rows, $version2);
    };
}

$report = ['environment' => $environment, 'sets' => [], 'files' => []];
$failed = 0;
foreach ($sets as $setName => $files) {
    $labelCount  = 0;
    $bytes       = 0;
    $versions    = ['1.2' => 0, '2.0' => 0];
    $differences = [];
    foreach ($files as $relative => $xml) {
        $bytes += strlen($xml);
        $expected = coreLabels($xml);
        $labelCount += count($expected);
        ++$versions[recordOf($xml)[2] ? '2.0' : '1.2'];
        foreach ($implementations as $name => $implementation) {
            if (str_starts_with($name, 'php:')) {
                continue;
            }
            try {
                $actual     = $implementation($xml);
                $difference = firstDifference($expected, $actual);
            } catch (Throwable $error) {
                $difference = 'error: ' . $error::class . ': ' . $error->getMessage();
            }
            if ($difference !== null) {
                $differences[] = ['file' => $relative, 'implementation' => $name, 'difference' => $difference];
            }
        }
    }
    $sizes = array_map('strlen', $files);
    sort($sizes, SORT_NUMERIC);
    $entry = [
        'files'       => count($files),
        'bytes'       => $bytes,
        'medianBytes' => $sizes[intdiv(count($sizes), 2)] ?? 0,
        'maxBytes'    => $sizes === [] ? 0 : $sizes[count($sizes) - 1],
        'labels'      => $labelCount,
        'versions'    => $versions,
        'differences' => $differences,
    ];
    $failed += count($differences);
    printf(
        "%s: %d files, %s bytes (median %s, largest %s), %d labels, XLIFF 1.2: %d, 2.0: %d, differences: %d\n",
        $setName,
        $entry['files'],
        number_format($bytes),
        number_format($entry['medianBytes']),
        number_format($entry['maxBytes']),
        $labelCount,
        $versions['1.2'],
        $versions['2.0'],
        count($differences),
    );
    foreach (array_slice($differences, 0, 10) as $difference) {
        printf("  %s, %s: %s\n", $difference['file'], $difference['implementation'], shorten($difference['difference']));
    }

    if ($timed && $differences === []) {
        $loops = [];
        foreach ($implementations as $name => $implementation) {
            $loops[$name] = static function (int $iterations) use ($files, $implementation): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    foreach ($files as $xml) {
                        $implementation($xml);
                    }
                }
            };
        }
        $loops['ffi floor: copy each document, parse nothing'] = static function (int $iterations) use ($files, $native): void {
            for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                foreach ($files as $xml) {
                    $native->echo($xml);
                }
            }
        };
        $results                                                       = array_map(static fn (string $xml): array => coreLabels($xml), $files);
        $counter                                                       = 0;
        $loops['rest: serialize() and file write, as cache l10n does'] = static function (int $iterations) use ($results, $cacheDir, &$counter): void {
            for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                foreach ($results as $labels) {
                    file_put_contents($cacheDir . '/entry' . ($counter++ % 512), serialize($labels));
                }
            }
        };
        $load             = ['start' => sys_getloadavg()];
        $entry['timings'] = measureInterleaved($loops, $rounds);
        $load['end']      = sys_getloadavg();
        $entry['load']    = $load;
        foreach ($entry['timings'] as $name => $timing) {
            printf(
                "  %-56s CPU %10s per set (%s per file), elapsed %s\n",
                $name,
                formatDuration($timing['cpu_median_ns']),
                formatDuration($timing['cpu_median_ns'] / max(1, count($files))),
                formatDuration($timing['median_ns']),
            );
        }
    }
    $report['sets'][$setName] = $entry;
}

/*
 * Single files of the label set: the smallest, the median and the largest,
 * because the per-call cost of FFI weighs most on the small ones.
 */
if ($timed && $report['sets']['labels']['differences'] === []) {
    $bySize = $sets['labels'];
    uasort($bySize, static fn (string $a, string $b): int => strlen($a) <=> strlen($b));
    $names = array_keys($bySize);
    $picks = [
        'smallest' => $names[0],
        'median'   => $names[intdiv(count($names), 2)],
        'largest'  => $names[count($names) - 1],
    ];
    foreach ($picks as $label => $relative) {
        $xml   = $bySize[$relative];
        $loops = [];
        foreach ($implementations as $name => $implementation) {
            $loops[$name] = static function (int $iterations) use ($xml, $implementation): void {
                for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                    $implementation($xml);
                }
            };
        }
        $load                    = ['start' => sys_getloadavg()];
        $timings                 = measureInterleaved($loops, $rounds);
        $load['end']             = sys_getloadavg();
        $report['files'][$label] = ['file' => $relative, 'bytes' => strlen($xml), 'labels' => count(coreLabels($xml)), 'timings' => $timings, 'load' => $load];
        printf("%s file %s (%s bytes)\n", $label, $relative, number_format(strlen($xml)));
        foreach ($timings as $name => $timing) {
            printf("  %-56s CPU %10s, elapsed %s\n", $name, formatDuration($timing['cpu_median_ns']), formatDuration($timing['median_ns']));
        }
    }
}

foreach (glob($cacheDir . '/entry*') ?: [] as $entryFile) {
    unlink($entryFile);
}
rmdir($cacheDir);

$report['environment']['loadAverageEnd'] = sys_getloadavg();
$report['failures']                      = $failed;
writeReport((string) $options['report'], $report);
if ($failed > 0) {
    fwrite(STDERR, "Implementations disagree on {$failed} file(s); those sets were not timed.\n");
    exit(1);
}

/**
 * The record element and the inherited values with which the native reader
 * yields one row per label, and whether the file is XLIFF 2. The version is
 * read from the root element only, as Core reads it from the namespaces and
 * the version attribute of the root.
 *
 * @return array{0: string, 1: string, 2: bool}
 */
function recordOf(string $xml): array
{
    $start = strpos($xml, '<xliff');
    $end   = $start === false ? false : strpos($xml, '>', $start);
    $tag   = $start === false || $end === false ? '' : substr($xml, $start, $end - $start);
    if (str_contains($tag, 'urn:oasis:names:tc:xliff:document:2.') || preg_match('/\sversion\s*=\s*["\']2\./', $tag) === 1) {
        return ['segment', 'unit@id,xliff@trgLang', true];
    }

    return ['trans-unit', 'file@target-language,group@restype', false];
}

/**
 * Labels from the rows of the native reader, with the rules of
 * XliffLoader: the source in a file without target language, else the
 * target of an approved unit; whitespace collapsed unless xml:space is
 * "preserve"; ".x-unused" appended to deprecated units.
 *
 * @param list<array<string, string>> $rows
 *
 * @return array<string, string>
 */
function labelsFromRows(array $rows, bool $version2): array
{
    $labels = [];
    if ($version2) {
        $segments = [];
        foreach ($rows as $row) {
            $segments[$row['unit@id'] ?? ''][] = $row;
        }
        foreach ($segments as $unitId => $unitRows) {
            if (count($unitRows) !== 1) {
                throw new RuntimeException('Plural units are not part of this measurement.');
            }
            $row        = $unitRows[0];
            $deprecated = ($row['@subState'] ?? '') === 'deprecated';
            if (!isset($row['xliff@trgLang'])) {
                $labels[$unitId . ($deprecated ? '.x-unused' : '')] = rowText($row['source'] ?? '', $row);

                continue;
            }
            $state = $row['@state'] ?? null;
            if (($state === null || ($state !== 'initial' && $state !== 'translated')) && isset($row['target'])) {
                $labels[$unitId . ($deprecated ? '.x-unused' : '')] = rowText($row['target'], $row);
            }
        }

        return $labels;
    }
    foreach ($rows as $row) {
        if (isset($row['group@restype'])) {
            throw new RuntimeException('Units inside groups are not part of this measurement.');
        }
        if (isset($row['@restype'])) {
            continue;
        }
        $id         = $row['@id'] ?? '';
        $deprecated = isset($row['@x-unused-since']);
        if (!isset($row['file@target-language'])) {
            $labels[$id . ($deprecated ? '.x-unused' : '')] = rowText($row['source'] ?? '', $row);
        } elseif (($row['@approved'] ?? 'yes') === 'yes') {
            $labels[$id . ($deprecated ? '.x-unused' : '')] = rowText($row['target'] ?? '', $row);
        }
    }

    return $labels;
}

/**
 * @param array<string, string> $row
 */
function rowText(string $text, array $row): string
{
    if (($row['@xml:space'] ?? 'default') === 'preserve') {
        return $text;
    }

    return trim((string) preg_replace('/\s+/', ' ', $text));
}

/**
 * Port of TYPO3 Core's XliffLoader (main, commit 9da8f0d,
 * typo3/sysext/core/Classes/Localization/Loader/XliffLoader.php): the
 * messages of one file as an array, with the default of
 * $GLOBALS['TYPO3_CONF_VARS']['LANG']['requireApprovedLocalizations'] (true).
 *
 * @return array<string, string>
 */
function coreLabels(string $xml): array
{
    $root = @simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NOWARNING);
    if ($root === false) {
        throw new RuntimeException('Not a well-formed XML document.');
    }
    $version = '1.2';
    foreach ($root->getNamespaces(true) as $namespace) {
        if (str_starts_with($namespace, 'urn:oasis:names:tc:xliff:document:2.')) {
            $version = '2.0';
        }
    }
    if (str_starts_with((string) $root['version'], '2.')) {
        $version = '2.0';
    }

    return $version === '2.0' ? coreLabelsXliff2($root) : coreLabelsXliff1($root);
}

/**
 * @return array<string, string>
 */
function coreLabelsXliff1(SimpleXMLElement $root): array
{
    $labels            = [];
    $isDefaultLanguage = !isset($root->file['target-language']);
    $body              = $root->file->body;
    if (!$body instanceof SimpleXMLElement) {
        return $labels;
    }
    foreach ($body->children() as $unit) {
        if ($unit->getName() === 'trans-unit' && !isset($unit['restype'])) {
            $id         = (string) $unit['id'];
            $deprecated = isset($unit['x-unused-since']);
            if ($isDefaultLanguage) {
                $labels[$id . ($deprecated ? '.x-unused' : '')] = coreText($unit->source, $unit);
            } elseif ((string) ($unit['approved'] ?? 'yes') === 'yes') {
                $labels[$id . ($deprecated ? '.x-unused' : '')] = coreText($unit->target, $unit);
            }
        } elseif ($unit->getName() === 'group' && (string) ($unit['restype'] ?? '') === 'x-gettext-plurals') {
            throw new RuntimeException('Plural forms are not part of this measurement.');
        }
    }

    return $labels;
}

/**
 * @return array<string, string>
 */
function coreLabelsXliff2(SimpleXMLElement $root): array
{
    $labels            = [];
    $isDefaultLanguage = !isset($root['trgLang']);
    $namespaces        = $root->getDocNamespaces();
    $namespace         = reset($namespaces) ?: 'urn:oasis:names:tc:xliff:document:2.0';
    $root->registerXPathNamespace('xliff', $namespace);
    foreach ($root->xpath('//xliff:file') ?: [] as $file) {
        $file->registerXPathNamespace('xliff', $namespace);
        foreach ($file->xpath('.//xliff:unit') ?: [] as $unit) {
            $unit->registerXPathNamespace('xliff', $namespace);
            $unitId   = (string) $unit['id'];
            $segments = $unit->xpath('.//xliff:segment') ?: [];
            if (count($segments) !== 1) {
                throw new RuntimeException('Plural units are not part of this measurement.');
            }
            $segment = $segments[0];
            $segment->registerXPathNamespace('xliff', $namespace);
            $source     = $segment->xpath('.//xliff:source');
            $target     = $segment->xpath('.//xliff:target');
            $deprecated = (string) ($segment['subState'] ?? '') === 'deprecated';
            if ($isDefaultLanguage) {
                $labels[$unitId . ($deprecated ? '.x-unused' : '')] = coreText($source[0], $segment);

                continue;
            }
            $approved = true;
            if (isset($segment['state'])) {
                $state    = (string) $segment['state'];
                $approved = $state !== 'initial' && $state !== 'translated';
            }
            if ($approved && $target !== false && isset($target[0])) {
                $labels[$unitId . ($deprecated ? '.x-unused' : '')] = coreText($target[0], $segment);
            }
        }
    }

    return $labels;
}

function coreText(SimpleXMLElement $element, ?SimpleXMLElement $parent): string
{
    $text  = (string) $element;
    $space = 'default';
    $own   = $element->attributes('xml', true);
    if (isset($own['space'])) {
        $space = (string) $own['space'];
    } elseif ($parent !== null) {
        $inherited = $parent->attributes('xml', true);
        if (isset($inherited['space'])) {
            $space = (string) $inherited['space'];
        }
    }
    if ($space !== 'preserve') {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
    }

    return $text;
}
