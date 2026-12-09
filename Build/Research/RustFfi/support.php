<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi;

use Composer\InstalledVersions;
use RuntimeException;

/**
 * Shared helpers of the ADR-0020 research scripts. Nothing here is loaded by
 * the extension.
 */

/**
 * The CPU time of this process so far, user and system, in nanoseconds, from
 * getrusage() with a resolution of one microsecond.
 */
function cpuTimeNs(): float
{
    $usage = getrusage();
    if ($usage === false) {
        throw new RuntimeException('Cannot read the resource usage.');
    }

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1e9 + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) * 1e3;
}

/**
 * Times a loop in several rounds and reports nanoseconds per iteration.
 *
 * The callable receives the iteration count and runs the loop itself, so that
 * no closure call is added to every iteration. The figures still include the
 * loop control; the scripts report an empty loop for comparison.
 *
 * @param callable(int): void $loop
 *
 * @return array{median_ns: float, min_ns: float, max_ns: float, iterations: int, rounds: int}
 */
function measure(callable $loop, int $iterations, int $rounds = 7): array
{
    if ($iterations < 1 || $rounds < 1) {
        throw new RuntimeException('Measurements need at least one iteration and one round.');
    }
    $loop(max(1, intdiv($iterations, 10)));
    $samples = [];
    for ($round = 0; $round < $rounds; ++$round) {
        $started = hrtime(true);
        $loop($iterations);
        $samples[] = (hrtime(true) - $started) / $iterations;
    }
    sort($samples, SORT_NUMERIC);

    return [
        'median_ns'  => $samples[intdiv($rounds, 2)],
        'min_ns'     => $samples[0],
        'max_ns'     => $samples[$rounds - 1],
        'iterations' => $iterations,
        'rounds'     => $rounds,
    ];
}

function formatDuration(float $nanoseconds): string
{
    $sign      = $nanoseconds < 0 ? '-' : '';
    $magnitude = abs($nanoseconds);
    if ($magnitude >= 1_000_000) {
        return sprintf('%s%.2f ms', $sign, $magnitude / 1_000_000);
    }
    if ($magnitude >= 1_000) {
        return sprintf('%s%.2f µs', $sign, $magnitude / 1_000);
    }

    return sprintf('%s%.0f ns', $sign, $magnitude);
}

/**
 * @param array{median_ns: float, min_ns: float, max_ns: float, iterations: int, rounds: int} $result
 */
function printResult(string $label, array $result): void
{
    printf(
        "  %-58s %12s  (min %s, max %s)\n",
        $label,
        formatDuration($result['median_ns']),
        formatDuration($result['min_ns']),
        formatDuration($result['max_ns']),
    );
}

/**
 * Facts that qualify every number in a report.
 *
 * @return array<string, mixed>
 */
function environment(string $root): array
{
    $cpu = null;
    if (is_readable('/proc/cpuinfo')) {
        $cpuInfo = file_get_contents('/proc/cpuinfo');
        if (is_string($cpuInfo) && preg_match('/^model name\s*:\s*(.+)$/m', $cpuInfo, $matches) === 1) {
            $cpu = trim($matches[1]);
        }
    }
    $graph = [];
    foreach (['typo3/cms-core', 'guzzlehttp/guzzle', 'guzzlehttp/promises', 'guzzlehttp/psr7'] as $package) {
        $graph[$package] = InstalledVersions::isInstalled($package) ? InstalledVersions::getPrettyVersion($package) : null;
    }
    $production = [];
    foreach (['Classes/HttpGuard/AddressClassifier.php', 'Classes/HttpGuard/Cidr.php', 'Classes/HttpGuard/DnsPacketCodec.php', 'Resources/Private/HttpGuard/data/security-corpus/address-rules.json'] as $file) {
        $hash              = hash_file('sha256', $root . '/' . $file);
        $production[$file] = is_string($hash) ? $hash : null;
    }
    $opcache = function_exists('opcache_get_status') ? opcache_get_status(false) : false;

    return [
        'timestamp'      => gmdate('c'),
        'php'            => PHP_VERSION,
        'sapi'           => PHP_SAPI,
        'threadSafe'     => PHP_ZTS === 1,
        'os'             => php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
        'cpu'            => $cpu,
        'loadAverage'    => sys_getloadavg(),
        'opcacheEnabled' => is_array($opcache) && ($opcache['opcache_enabled'] ?? false) === true,
        'jit'            => is_array($opcache) && (($opcache['jit']['on'] ?? false) === true),
        'ffiLoaded'      => extension_loaded('ffi'),
        'ffiEnable'      => ini_get('ffi.enable'),
        'xdebugMode'     => getenv('XDEBUG_MODE') ?: ini_get('xdebug.mode'),
        'graph'          => $graph,
        'sources'        => $production,
    ];
}

/**
 * @param array<string, mixed> $report
 */
function writeReport(string $destination, array $report): void
{
    $directory = dirname($destination);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create the report directory.');
    }
    $json = json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (file_put_contents($destination, $json . PHP_EOL) === false) {
        throw new RuntimeException('Cannot save the report.');
    }
    printf("\nReport: %s\n", $destination);
}

/**
 * Reads `--name=value` and `--flag` arguments; unknown arguments are errors.
 *
 * @param list<string>               $arguments
 * @param array<string, string|bool> $defaults
 *
 * @return array<string, string|bool>
 */
function options(array $arguments, array $defaults): array
{
    $options = $defaults;
    foreach (array_slice($arguments, 1) as $argument) {
        if (preg_match('/^--([a-z-]+)(?:=(.*))?$/sD', $argument, $parts) !== 1 || !array_key_exists($parts[1], $defaults)) {
            fwrite(STDERR, 'Unknown argument: ' . $argument . PHP_EOL);
            exit(2);
        }
        if (is_bool($defaults[$parts[1]])) {
            if (isset($parts[2])) {
                fwrite(STDERR, 'This option takes no value: --' . $parts[1] . PHP_EOL);
                exit(2);
            }
            $options[$parts[1]] = true;
        } else {
            if (!isset($parts[2]) || $parts[2] === '') {
                fwrite(STDERR, 'This option needs a value: --' . $parts[1] . PHP_EOL);
                exit(2);
            }
            $options[$parts[1]] = $parts[2];
        }
    }

    return $options;
}

/**
 * A DNS response as the PHP codec and the prototype receive it: `www.example.test`
 * is an alias of `edge.example.test`, which has the given addresses.
 *
 * @param list<string> $addresses packed addresses, all 4 or all 16 bytes
 */
function dnsResponse(int $id, int $queryType, array $addresses, int $flags = 0x8180): string
{
    $question = "\x03www\x07example\x04test\x00";
    $packet   = pack('nnnnnn', $id, $flags, 1, count($addresses) + 1, 0, 1) . $question . pack('nn', $queryType, 1);
    // Offsets: 12 is the question name, 16 its "example.test" suffix.
    $aliasData = "\x04edge\xC0\x10";
    $packet .= "\xC0\x0C" . pack('nnNn', 5, 1, 300, strlen($aliasData)) . $aliasData;
    $aliasOffset = strlen($packet) - strlen($aliasData);
    foreach ($addresses as $address) {
        $packet .= pack('n', 0xC000 | $aliasOffset) . pack('nnNn', strlen($address) === 4 ? 1 : 28, 1, 60, strlen($address)) . $address;
    }

    // EDNS0 OPT pseudo-record in the additional section.
    return $packet . "\x00" . pack('nnNn', 41, 1232, 0, 0);
}
