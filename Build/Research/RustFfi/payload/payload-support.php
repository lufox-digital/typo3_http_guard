<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi\Payload;

use FFI;
use FFI\Exception as FfiException;
use RuntimeException;
use XMLParser;

/**
 * Helpers of the payload measurements; the conventions follow
 * `../support.php`.
 */

/**
 * Times several implementations of one task round by round: in every round
 * each implementation runs once, so a disturbance of the machine hits all of
 * them and not one. Every callable receives the iteration count and runs
 * the loop itself.
 *
 * The iteration count is the same for all implementations. It is chosen so
 * that the fastest one runs for about 20 ms per round, but never so high
 * that the slowest one needs more than about half a second.
 *
 * Every sample is taken twice: as elapsed time and as CPU time of the
 * process. CPU time leaves out the time in which the process waits for a
 * core, so it is the steadier figure on a machine that other jobs share;
 * elapsed time also holds waits for the disk.
 *
 * @param array<string, callable(int): void> $loops
 *
 * @return array<string, array{median_ns: float, min_ns: float, max_ns: float, cpu_median_ns: float, cpu_min_ns: float, cpu_max_ns: float, iterations: int, rounds: int}>
 */
function measureInterleaved(array $loops, int $rounds): array
{
    if ($loops === [] || $rounds < 1) {
        throw new RuntimeException('Measurements need at least one implementation and one round.');
    }
    $single = [];
    foreach ($loops as $name => $loop) {
        settleMemory();
        $started = hrtime(true);
        $loop(1);
        $single[$name] = max(1, hrtime(true) - $started);
    }
    $iterations = (int) max(1, min(ceil(2.0e7 / min($single)), floor(5.0e8 / max($single)), 200000));
    $samples    = [];
    $cpuSamples = [];
    for ($round = 0; $round < $rounds; ++$round) {
        foreach ($loops as $name => $loop) {
            settleMemory();
            $cpu     = cpuTimeNs();
            $started = hrtime(true);
            $loop($iterations);
            $elapsed             = hrtime(true) - $started;
            $cpuSamples[$name][] = (cpuTimeNs() - $cpu) / $iterations;
            $samples[$name][]    = $elapsed / $iterations;
        }
    }
    $results = [];
    foreach ($samples as $name => $values) {
        $cpuValues = $cpuSamples[$name];
        sort($values, SORT_NUMERIC);
        sort($cpuValues, SORT_NUMERIC);
        $results[$name] = [
            'median_ns'     => $values[intdiv($rounds, 2)],
            'min_ns'        => $values[0],
            'max_ns'        => $values[$rounds - 1],
            'cpu_median_ns' => $cpuValues[intdiv($rounds, 2)],
            'cpu_min_ns'    => $cpuValues[0],
            'cpu_max_ns'    => $cpuValues[$rounds - 1],
            'iterations'    => $iterations,
            'rounds'        => $rounds,
        ];
    }

    return $results;
}

/**
 * CPU time of this process, user and system time together, in nanoseconds
 * (resolution one microsecond). On Linux the sum follows the scheduler's
 * exact run time of the process.
 */
function cpuTimeNs(): int
{
    $usage = getrusage();

    return 1000 * (
        1_000_000 * ((int) $usage['ru_utime.tv_sec'] + (int) $usage['ru_stime.tv_sec'])
        + (int) $usage['ru_utime.tv_usec'] + (int) $usage['ru_stime.tv_usec']
    );
}

/**
 * Waits until the one-minute load average is at most `$limit`.
 *
 * @return array{attempts: int, load: float|null, quiet: bool}
 */
function waitForQuietMachine(float $limit, int $attempts, int $seconds): array
{
    $load = null;
    for ($attempt = 0; $attempt <= $attempts; ++$attempt) {
        $average = sys_getloadavg();
        $load    = is_array($average) ? (float) $average[0] : null;
        if ($load === null || $load <= $limit) {
            return ['attempts' => $attempt, 'load' => $load, 'quiet' => true];
        }
        if ($attempt < $attempts) {
            fprintf(STDERR, "Load average %.2f is above %.1f; waiting %d s (attempt %d of %d).\n", $load, $limit, $seconds, $attempt + 1, $attempts);
            sleep($seconds);
        }
    }

    return ['attempts' => $attempts, 'load' => $load, 'quiet' => false];
}

/**
 * A field of /proc/self/status in kB: VmHWM is the peak, VmRSS the current
 * resident set size of the process, whoever allocated the memory.
 */
function processMemoryKb(string $field): ?int
{
    $status = @file_get_contents('/proc/self/status');
    if (!is_string($status) || preg_match('/^' . preg_quote($field, '/') . ':\s+(\d+) kB$/m', $status, $match) !== 1) {
        return null;
    }

    return (int) $match[1];
}

/** Resets the peak resident set size of this process to its current size (Linux). */
function resetPeakResidentSize(): bool
{
    return @file_put_contents('/proc/self/clear_refs', '5') !== false;
}

/**
 * Where two values differ first, as a short text; null when they are equal.
 */
function firstDifference(mixed $expected, mixed $actual, string $path = '$'): ?string
{
    if ($expected === $actual) {
        return null;
    }
    if (is_array($expected) && is_array($actual)) {
        if (array_keys($expected) !== array_keys($actual)) {
            $missing = array_slice(array_diff(array_keys($expected), array_keys($actual)), 0, 3);
            $extra   = array_slice(array_diff(array_keys($actual), array_keys($expected)), 0, 3);

            return sprintf(
                '%s: keys differ (%d against %d; missing %s; extra %s%s)',
                $path,
                count($expected),
                count($actual),
                json_encode($missing, JSON_INVALID_UTF8_SUBSTITUTE),
                json_encode($extra, JSON_INVALID_UTF8_SUBSTITUTE),
                $missing === [] && $extra === [] ? '; same keys in another order' : '',
            );
        }
        foreach ($expected as $key => $value) {
            $difference = firstDifference($value, $actual[$key], $path . '[' . $key . ']');
            if ($difference !== null) {
                return $difference;
            }
        }
    }

    return sprintf('%s: %s against %s', $path, shorten($expected), shorten($actual));
}

function shorten(mixed $value, int $length = 160): string
{
    $text = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $text = (string) preg_replace_callback('/[\x00-\x1F\x7F-\xFF]/', static fn (array $match): string => sprintf('\\x%02X', ord($match[0])), $text);
    if (is_string($value)) {
        $text = '"' . $text . '"';
    }

    return strlen($text) > $length ? substr($text, 0, $length) . '… (' . strlen($text) . ' bytes)' : $text;
}

/**
 * The rows of an XML document written by one of the rows-to-XML
 * implementations: one array of strings per record element.
 *
 * @return list<array<string, string>>
 */
function xmlDocumentRows(string $xml): array
{
    $rows = [];
    foreach (loadSimpleXml($xml)->children() as $record) {
        $row = [];
        foreach ($record->children() as $field) {
            $row[$field->getName()] = (string) $field;
        }
        $rows[] = $row;
    }

    return $rows;
}

/**
 * @return list<int>
 */
function sizeList(string $option): array
{
    $sizes = [];
    foreach (explode(',', $option) as $part) {
        if ($part !== '' && ctype_digit($part)) {
            $sizes[] = (int) $part;
        }
    }

    return $sizes;
}

/**
 * Feeds a document to an ext/xml parser in chunks, as code that reads from
 * a stream does (TYPO3 Core reads the extension index 4096 bytes at a
 * time), and frees the parser.
 *
 * One xml_parse() call with the whole document fails once the document is
 * longer than 10,000,000 bytes: after each call, libxml2's push parser
 * (2.9.14 here) checks whether its input buffer holds more than
 * XML_MAX_LOOKUP_LIMIT (10,000,000) bytes before or after the parse
 * position, and then stops with "Huge input lookup", unless XML_PARSE_HUGE
 * is set. ext/xml offers that option only from PHP 8.4 on
 * (XML_OPTION_PARSE_HUGE), and PHP's compatibility layer names libxml2's
 * error code 1 "No memory". The handlers have seen the whole document by
 * then; xml_parse() returns 0 all the same.
 */
function feedXmlParser(XMLParser $parser, string $xml, int $chunk = 8192): void
{
    $length = strlen($xml);
    $offset = 0;
    do {
        $parsed = xml_parse($parser, substr($xml, $offset, $chunk), $offset + $chunk >= $length);
        $offset += $chunk;
    } while ($parsed === 1 && $offset < $length);
    $error = $parsed === 1 ? '' : xml_error_string(xml_get_error_code($parser)) . ' in line ' . xml_get_current_line_number($parser);
    xml_parser_free($parser);
    if ($parsed !== 1) {
        throw new RuntimeException('XML error: ' . $error);
    }
}

/**
 * Returns the cached memory of PHP's allocator and of the C allocator to
 * the system. The timing loops call it before every implementation, so that
 * none inherits warm memory from the one that ran before it; with large
 * inputs that inheritance moved medians by tens of percent, depending on
 * the order. `settleMemory(false)` switches it off for the process.
 *
 * @return bool whether the C allocator could be trimmed
 */
function settleMemory(?bool $enable = null): bool
{
    /** @var array{enabled: bool, libc: FFI|false|null} $state */
    static $state = ['enabled' => true, 'libc' => false];
    if ($enable !== null) {
        $state['enabled'] = $enable;
    }
    if (!$state['enabled']) {
        return false;
    }
    if ($state['libc'] === false) {
        try {
            $state['libc'] = FFI::cdef('int malloc_trim(size_t pad);', 'libc.so.6');
        } catch (FfiException) {
            $state['libc'] = null;
        }
    }
    gc_collect_cycles();
    gc_mem_caches();
    $state['libc']?->malloc_trim(0);

    return $state['libc'] !== null;
}

/**
 * Makes the directory for the files of one run under $parent: a new name
 * with a random part, readable only by this user. mkdir() fails when the
 * name exists, so a run never writes into, or empties, a directory it did
 * not make.
 */
function scratchDirectory(string $parent, string $purpose): string
{
    $directory = rtrim($parent, '/') . '/hgp-' . $purpose . '-' . bin2hex(random_bytes(8));
    if (!mkdir($directory, 0700, true)) {
        throw new RuntimeException('Cannot create the work directory ' . $directory . '.');
    }

    return $directory;
}

/**
 * Deletes a file that a run wrote directly into its directory from
 * scratchDirectory(). Any other path is refused; a missing file is no error.
 */
function removeScratchFile(string $file): void
{
    if (preg_match('/^hgp-[a-z0-9]+-[0-9a-f]{16}$/', basename(dirname($file))) !== 1) {
        throw new RuntimeException('Refusing to delete a file outside a scratch directory: ' . $file);
    }
    if (is_file($file) || is_link($file)) {
        // The path lies directly in a directory that this run made under a random name.
        // nosemgrep: php.lang.security.unlink-use.unlink-use
        unlink($file);
    }
}

/** Deletes a directory from scratchDirectory() with the files a run wrote into it. */
function removeScratchDirectory(string $directory): void
{
    foreach (glob($directory . '/*') ?: [] as $file) {
        removeScratchFile($file);
    }
    rmdir($directory);
}
