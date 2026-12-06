<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi;

use FFI;
use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\DnsPacketCodec;
use Netresearch\HttpGuard\PolicyException;
use Throwable;

/*
 * ADR-0020 research: compares the native prototype with the PHP kernel.
 *
 * 1. Differential test: every deterministic input must produce the same
 *    observable result in PHP and through FFI. Any difference is a finding
 *    and makes the script exit with status 1.
 * 2. Timings of the same operations, including the cost of crossing the
 *    boundary and of converting the results back to PHP values.
 *
 * Usage: php compare-native.php [--library=PATH] [--report=PATH] [--scale=N] [--skip-timings]
 */

$root = dirname(__DIR__, 3);
require_once $root . '/Tests/bootstrap.php';
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/inputs.php';
require_once __DIR__ . '/NativeKernel.php';

$options = options($argv, [
    'library'      => __DIR__ . '/target/release/libhttp_guard_native.so',
    'report'       => $root . '/.Build/reports/native-research.json',
    'scale'        => '1',
    'skip-timings' => false,
]);
$library = (string) $options['library'];
$scale   = max(1, (int) $options['scale']);
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This research script runs on the command line only.\n");
    exit(2);
}
if (!extension_loaded('ffi')) {
    fwrite(STDERR, "The FFI extension is not loaded; nothing was compared.\n");
    exit(2);
}
if (!is_file($library)) {
    fwrite(STDERR, "Native library not found: {$library}\nBuild it first: cargo build --release --locked\n");
    exit(2);
}
$header      = __DIR__ . '/http_guard_native.h';
$rulesPath   = $root . '/Resources/Private/HttpGuard/data/security-corpus/address-rules.json';
$environment = environment($root) + [
    'library'      => ['bytes' => filesize($library), 'sha256' => hash_file('sha256', $library)],
    'headerSha256' => hash_file('sha256', $header),
    'inputSeed'    => INPUT_SEED,
    'scale'        => $scale,
];
printf(
    "PHP %s (%s), ffi.enable=%s, opcache %s, JIT %s\n%s\n%s, load average %s\n\n",
    $environment['php'],
    $environment['sapi'],
    (string) $environment['ffiEnable'],
    $environment['opcacheEnabled'] ? 'on' : 'off',
    $environment['jit'] ? 'on' : 'off',
    (string) $environment['os'],
    (string) ($environment['cpu'] ?? 'unknown CPU'),
    is_array($environment['loadAverage']) ? sprintf('%.2f', $environment['loadAverage'][0]) : 'unknown',
);

$timings = [];
$ratios  = [];

// The cost of FFI::cdef() has to be measured while no other FFI object keeps
// the library mapped: every iteration parses the declarations, loads the
// library and unloads it again, as a web request without preloading would.
if ($options['skip-timings'] === false) {
    $declarations    = (string) file_get_contents($header);
    $timings['cdef'] = measure(static function (int $iterations) use ($declarations, $library): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            FFI::cdef($declarations, $library);
        }
    }, 200);
    $timings['cdef+abi'] = measure(static function (int $iterations) use ($library, $header): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            NativeKernel::load($library, $header);
        }
    }, 200);
}

$native = NativeKernel::load($library, $header);
$native->buildClassifier($rulesPath);
$classifier = new AddressClassifier();
$codec      = new DnsPacketCodec();

/*
 * Differential tests.
 */
$findings    = [];
$differences = 0;
$note        = static function (string $domain, string $input, mixed $php, mixed $fromNative) use (&$findings, &$differences): void {
    ++$differences;
    if (count($findings) < 25) {
        $findings[] = [
            'domain' => $domain,
            'input'  => strlen($input) > 160 ? 'hex:' . bin2hex(substr($input, 0, 80)) . '…' : addcslashes($input, "\0..\37\177..\377"),
            'php'    => $php,
            'native' => $fromNative,
        ];
    }
};
$outcome = static function (callable $operation): mixed {
    try {
        return $operation();
    } catch (PolicyException $exception) {
        return 'PolicyException:' . $exception->reasonCode();
    } catch (Throwable $exception) {
        return $exception::class . ':' . $exception->getMessage();
    }
};
$summary = [];

// 1. Address text: canonical text, class and the three flags, or invalid_target.
$addresses = addressInputs($root, $scale);
$kinds     = ['accepted' => 0, 'rejected' => 0];
$packed    = [4 => [], 6 => []];
foreach ($addresses as $address) {
    $expected = $outcome(static function () use ($classifier, $address): array {
        $result = $classifier->classify($address);

        return [$result->canonicalIp, $result->addressClass, $result->public, $result->endpointExceptable, $result->hardDenied];
    });
    $actual = $outcome(static function () use ($native, $address): array {
        $result = $native->classify($address);

        return [$result->canonicalIp, $result->addressClass, $result->public, $result->endpointExceptable, $result->hardDenied];
    });
    if ($expected !== $actual) {
        $note('classify-text', $address, $expected, $actual);
    }
    if (is_array($expected)) {
        ++$kinds['accepted'];
        $bytes                                        = (string) inet_pton($expected[0]);
        $packed[strlen($bytes) === 4 ? 4 : 6][$bytes] = [$expected[1], $expected[2], $expected[3], $expected[4]];
    } else {
        ++$kinds['rejected'];
    }
}
$summary['classify-text'] = ['cases' => count($addresses), 'distinct' => count(array_unique($addresses))] + $kinds;

// 2. Packed addresses in one call per family: the same classes and flags.
$batchCases = 0;
foreach ([4 => 4, 6 => 16] as $family => $length) {
    $keys    = array_map(strval(...), array_keys($packed[$family]));
    $results = $native->classifyPacked(implode('', $keys), $length);
    foreach (array_values($packed[$family]) as $index => $expected) {
        ++$batchCases;
        $actual = $results[$index] ?? null;
        $actual = $actual === null ? null : [$actual['class'], $actual['public'], $actual['endpointExceptable'], $actual['hardDenied']];
        if ($actual !== $expected || ($results[$index]['family'] ?? null) !== $family) {
            $note('classify-packed', (string) inet_ntop($keys[$index]), $expected, $results[$index] ?? null);
        }
    }
    if (count($results) !== count($keys)) {
        $note('classify-packed', 'family ' . $family, count($keys), count($results));
    }
}
$summary['classify-packed'] = ['cases' => $batchCases];

// 3. DNS responses: the records, the truncation flag or the reason code.
$dns   = dnsInputs($scale);
$kinds = ['records' => 0, 'truncated' => 0, 'resolution_unverified' => 0, 'resolution_limit' => 0, 'other' => 0];
foreach ($dns['cases'] as $index => $case) {
    $expected = $outcome(static fn (): array => $codec->decode($case['packet'], $case['id'], $case['fqdn'], $case['qtype']));
    $actual   = $outcome(static fn (): array => $native->decodeDns($case['packet'], $case['id'], $case['fqdn'], $case['qtype']));
    if ($expected !== $actual) {
        $note('dns-decode', $case['packet'], is_array($expected) ? count($expected['records']) . ' records' : $expected, is_array($actual) ? count($actual['records']) . ' records' : $actual);
    }
    if ($index < $dns['valid'] && (!is_array($expected) || $expected['truncated'])) {
        $note('dns-inputs', $case['packet'], 'a valid base response', $expected);
    }
    $kind = match (true) {
        is_array($expected) && $expected['truncated'] => 'truncated',
        is_array($expected)                           => 'records',
        default                                       => str_replace('PolicyException:', '', (string) $expected),
    };
    ++$kinds[isset($kinds[$kind]) ? $kind : 'other'];
}
$summary['dns-decode'] = ['cases' => count($dns['cases'])] + $kinds;

// 4. Grouping of records.
$events    = eventLines(200000 * $scale);
$groupings = [...aggregationEdgeCases(), $events];
foreach ($groupings as $lines) {
    foreach ([0, 1, 20] as $top) {
        $expected = phpAggregateLines($lines, $top);
        $actual   = $outcome(static fn (): array => $native->aggregateLines($lines, $top));
        if ($expected !== $actual) {
            $note('aggregate', strlen($lines) > 100 ? 'generated events, top ' . $top : $lines, $expected['records'] . ' records', is_array($actual) ? $actual['records'] . ' records' : $actual);
        }
    }
}
$summary['aggregate'] = ['cases' => count($groupings) * 3, 'eventLines' => substr_count($events, "\n")];

// 5. Stated sizes: a count of 2^60 addresses must be answered with a status.
// The first version of the prototype reserved memory for it and ended PHP.
$expectedBoundary = [
    'unknown handle'   => ['status' => -1, 'length' => 0],
    'buffer too small' => ['status' => -5, 'length' => 1 << 62],
];
$actualBoundary = $outcome(static fn (): array => $native->hostileBatchCalls());
if ($expectedBoundary !== $actualBoundary) {
    $note('boundary', 'batch call with a stated count of 2^60', $expectedBoundary, $actualBoundary);
}
$summary['boundary'] = ['cases' => count($expectedBoundary)];

echo "Differential test (PHP kernel is the reference)\n";
foreach ($summary as $domain => $numbers) {
    $parts = [];
    foreach ($numbers as $name => $number) {
        $parts[] = $name . ' ' . number_format($number);
    }
    printf("  %-18s %s\n", $domain, implode(', ', $parts));
}
printf("  differences: %d\n", $differences);
foreach ($findings as $finding) {
    printf("    [%s] input %s\n      PHP:    %s\n      native: %s\n", $finding['domain'], $finding['input'], json_encode($finding['php'], JSON_PARTIAL_OUTPUT_ON_ERROR), json_encode($finding['native'], JSON_PARTIAL_OUTPUT_ON_ERROR));
}

/*
 * Timings.
 */
if ($options['skip-timings'] === false) {
    $ffi    = $native->ffi;
    $handle = $native->handle();

    // The boundary itself.
    $identity        = static fn (int $value): int => $value;
    $timings['loop'] = measure(static function (int $iterations): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
        }
    }, 2000000);
    $timings['php-call'] = measure(static function (int $iterations) use ($identity): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $identity($iteration);
        }
    }, 2000000);
    $timings['php-builtin'] = measure(static function (int $iterations): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            abs($iteration);
        }
    }, 2000000);
    $timings['ffi-noop'] = measure(static function (int $iterations) use ($ffi): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $ffi->hg_noop($iteration);
        }
    }, 2000000);

    // One address per call.
    foreach (['v4-public' => '93.184.216.34', 'v4-private' => '10.1.2.3', 'v6-public' => '2606:2800:220:1:248:1893:25c8:1946', 'v6-mapped' => '::ffff:8.8.8.8'] as $name => $address) {
        $timings['classify/' . $name . '/php'] = measure(static function (int $iterations) use ($classifier, $address): void {
            for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                $classifier->classify($address);
            }
        }, 100000);
        $timings['classify/' . $name . '/native-call'] = measure(static function (int $iterations) use ($native, $address): void {
            for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                $native->classifyStatus($address);
            }
        }, 100000);
        $timings['classify/' . $name . '/native-drop-in'] = measure(static function (int $iterations) use ($native, $address): void {
            for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                $native->classify($address);
            }
        }, 100000);
    }

    // 64 resolved IPv6 addresses, the shape of the repository's policy benchmark.
    $resolved = [];
    for ($index = 1; $index <= 64; ++$index) {
        $resolved[] = '2001:4860:abcd:1::' . dechex($index);
    }
    $resolvedPacked         = implode('', array_map(static fn (string $address): string => (string) inet_pton($address), $resolved));
    $timings['batch64/php'] = measure(static function (int $iterations) use ($classifier, $resolved): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            foreach ($resolved as $address) {
                $classifier->classify($address);
            }
        }
    }, 2000);
    $timings['batch64/native-per-address'] = measure(static function (int $iterations) use ($native, $resolved): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            foreach ($resolved as $address) {
                $native->classify($address);
            }
        }
    }, 2000);
    $timings['batch64/native-batch-from-text'] = measure(static function (int $iterations) use ($native, $resolved): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $bytes = '';
            foreach ($resolved as $address) {
                $bytes .= inet_pton($address);
            }
            $native->classifyPacked($bytes, 16);
        }
    }, 2000);
    $timings['batch64/native-batch-call'] = measure(static function (int $iterations) use ($native, $resolvedPacked): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $native->classifyPackedRaw($resolvedPacked, 16);
        }
    }, 2000);

    // 10,000 packed IPv4 addresses, as in an offline analysis.
    mt_srand(INPUT_SEED);
    $bulk     = [];
    $bulkText = [];
    for ($index = 0; $index < 10000; ++$index) {
        $bytes      = randomBytes(4);
        $bulk[]     = $bytes;
        $bulkText[] = (string) inet_ntop($bytes);
    }
    $bulkPacked             = implode('', $bulk);
    $timings['bulk10k/php'] = measure(static function (int $iterations) use ($classifier, $bulkText): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            foreach ($bulkText as $address) {
                $classifier->classify($address);
            }
        }
    }, 5);
    $timings['bulk10k/native-batch'] = measure(static function (int $iterations) use ($native, $bulkPacked): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $native->classifyPacked($bulkPacked, 4);
        }
    }, 5);
    $timings['bulk10k/native-batch-call'] = measure(static function (int $iterations) use ($native, $bulkPacked): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $native->classifyPackedRaw($bulkPacked, 4);
        }
    }, 5);

    // DNS responses.
    $responses = [
        'cname+2a' => [dnsResponse(0x1234, 1, [(string) inet_pton('198.51.100.7'), (string) inet_pton('198.51.100.8')]), 1],
        '64aaaa'   => [dnsResponse(0x1234, 28, array_map(static fn (string $address): string => (string) inet_pton($address), $resolved)), 28],
    ];
    foreach ($responses as $name => [$packet, $queryType]) {
        $timings['dns/' . $name . '/php'] = measure(static function (int $iterations) use ($codec, $packet, $queryType): void {
            for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                $codec->decode($packet, 0x1234, 'www.example.test.', $queryType);
            }
        }, 20000);
        $timings['dns/' . $name . '/native-call'] = measure(static function (int $iterations) use ($native, $packet, $queryType): void {
            for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                $native->decodeDnsRaw($packet, 0x1234, 'www.example.test.', $queryType);
            }
        }, 20000);
        $timings['dns/' . $name . '/native-drop-in'] = measure(static function (int $iterations) use ($native, $packet, $queryType): void {
            for ($iteration = 0; $iteration < $iterations; ++$iteration) {
                $native->decodeDns($packet, 0x1234, 'www.example.test.', $queryType);
            }
        }, 20000);
    }

    // Grouping of 200,000 records.
    $lines                    = eventLines(200000);
    $timings['aggregate/php'] = measure(static function (int $iterations) use ($lines): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            phpAggregateLines($lines, 20);
        }
    }, 3);
    $timings['aggregate/native'] = measure(static function (int $iterations) use ($native, $lines): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $native->aggregateLines($lines, 20);
        }
    }, 3);

    // Building the rule tables once per process.
    $timings['tables/php'] = measure(static function (int $iterations): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            new AddressClassifier();
        }
    }, 300);
    $builder                  = NativeKernel::load($library, $header);
    $timings['tables/native'] = measure(static function (int $iterations) use ($builder, $rulesPath): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $builder->buildClassifier($rulesPath);
        }
    }, 300);

    echo "\nTimings (median of 7 rounds per operation)\n";
    $labels = [
        'cdef'        => 'FFI::cdef(): parse declarations, load, unload',
        'cdef+abi'    => 'the same plus ABI check and buffer allocation',
        'loop'        => 'empty loop iteration',
        'php-call'    => 'PHP closure call',
        'php-builtin' => 'PHP built-in call (abs)',
        'ffi-noop'    => 'FFI call of hg_noop()',
    ];
    foreach ($timings as $name => $result) {
        printResult($labels[$name] ?? $name, $result);
    }
    echo "\nRatios (PHP time divided by native time; above 1 the native path is faster)\n";
    $pairs = [
        'classify/v4-public'  => ['classify/v4-public/php', 'classify/v4-public/native-drop-in'],
        'classify/v4-private' => ['classify/v4-private/php', 'classify/v4-private/native-drop-in'],
        'classify/v6-public'  => ['classify/v6-public/php', 'classify/v6-public/native-drop-in'],
        'classify/v6-mapped'  => ['classify/v6-mapped/php', 'classify/v6-mapped/native-drop-in'],
        'batch64 per address' => ['batch64/php', 'batch64/native-per-address'],
        'batch64 one call'    => ['batch64/php', 'batch64/native-batch-from-text'],
        'bulk10k one call'    => ['bulk10k/php', 'bulk10k/native-batch'],
        'dns/cname+2a'        => ['dns/cname+2a/php', 'dns/cname+2a/native-drop-in'],
        'dns/64aaaa'          => ['dns/64aaaa/php', 'dns/64aaaa/native-drop-in'],
        'aggregate'           => ['aggregate/php', 'aggregate/native'],
        'tables'              => ['tables/php', 'tables/native'],
    ];
    foreach ($pairs as $name => [$reference, $candidate]) {
        $ratios[$name] = $timings[$reference]['median_ns'] / $timings[$candidate]['median_ns'];
        printf(
            "  %-22s %6.2fx   saves %s per operation\n",
            $name,
            $ratios[$name],
            formatDuration($timings[$reference]['median_ns'] - $timings[$candidate]['median_ns']),
        );
    }
}

writeReport((string) $options['report'], [
    'schemaVersion' => 1,
    'purpose'       => 'ADR-0020 research: native prototype compared with the PHP kernel; local exploratory run',
    'environment'   => $environment,
    'differential'  => ['differences' => $differences, 'domains' => $summary, 'findings' => $findings],
    'timings'       => $timings,
    'ratios'        => $ratios,
]);
if ($differences !== 0) {
    fwrite(STDERR, "\nThe native prototype differs from the PHP kernel.\n");
    exit(1);
}
echo "No difference between the PHP kernel and the native prototype.\n";
