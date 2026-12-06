<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi;

use GuzzleHttp\Psr7\Request;
use LogicException;
use Netresearch\HttpGuard\AddressClassification;
use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\Cidr;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\NullDecisionReporter;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\Resolution;
use Netresearch\HttpGuard\ResolverInterface;
use Netresearch\HttpGuard\SystemClock;
use Netresearch\HttpGuard\TargetNormalizer;
use ReflectionClass;
use RuntimeException;

/*
 * ADR-0020 research: comparisons in which both sides return the same PHP
 * values, and the share of a guarded request's CPU time that native address
 * classification could save.
 *
 * Every variant is checked against the PHP kernel before anything is timed.
 * All variants run in the same rounds, one after the other, in an order that
 * rotates from round to round, so that a change of the machine's load hits
 * every variant alike. Each run of a variant is timed with the CPU time of
 * this process (getrusage) and with wall time.
 *
 * Usage: php measure-like-for-like.php [--library=PATH] [--report=PATH] [--rounds=N] [--baseline=PATH]
 *
 * --baseline names a report of `measure-php-baseline.php --end-to-end`. The
 * CPU time of one guarded request in it is the base of the shares; without it
 * the report has no shares.
 */

$root = dirname(__DIR__, 3);
require_once $root . '/Tests/bootstrap.php';
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/NativeKernel.php';

$options = options($argv, [
    'library'  => __DIR__ . '/target/release/libhttp_guard_native.so',
    'report'   => $root . '/.Build/reports/native-like-for-like.json',
    'rounds'   => '15',
    'baseline' => '',
]);
$library = (string) $options['library'];
$rounds  = (int) $options['rounds'];
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This research script runs on the command line only.\n");
    exit(2);
}
if (!extension_loaded('ffi')) {
    fwrite(STDERR, "The FFI extension is not loaded; nothing was measured.\n");
    exit(2);
}
if (!is_file($library)) {
    fwrite(STDERR, "Native library not found: {$library}\nBuild it first: cargo build --release --locked\n");
    exit(2);
}
if ($rounds < 3) {
    fwrite(STDERR, "At least three rounds are needed.\n");
    exit(2);
}
$guardedRequestCpu = null;
$baselineFile      = null;
if ($options['baseline'] !== '') {
    $baselineFile = (string) $options['baseline'];
    $baseline     = json_decode((string) file_get_contents($baselineFile), true, 512, JSON_THROW_ON_ERROR);
    $value        = is_array($baseline) ? ($baseline['timings']['guarded endpoint client (CPU of this process)']['median_ns'] ?? null) : null;
    if (!is_float($value) && !is_int($value)) {
        fwrite(STDERR, "The baseline report has no CPU time of a guarded request; run measure-php-baseline.php --end-to-end.\n");
        exit(2);
    }
    $guardedRequestCpu = (float) $value;
}

$loadAverage = static function (): ?string {
    $line = is_readable('/proc/loadavg') ? file_get_contents('/proc/loadavg') : false;

    return is_string($line) ? trim($line) : null;
};
$cpu = static function (): float {
    $usage = getrusage();
    if ($usage === false) {
        throw new RuntimeException('Cannot read the resource usage.');
    }

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1e9 + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) * 1e3;
};

$header      = __DIR__ . '/http_guard_native.h';
$rulesPath   = $root . '/Resources/Private/HttpGuard/data/security-corpus/address-rules.json';
$environment = environment($root) + [
    'library'          => ['bytes' => filesize($library), 'sha256' => hash_file('sha256', $library)],
    'headerSha256'     => hash_file('sha256', $header),
    'loadAverageStart' => $loadAverage(),
];
printf(
    "PHP %s (%s), opcache %s, JIT %s\n%s\n%s, /proc/loadavg %s\n\n",
    $environment['php'],
    $environment['sapi'],
    $environment['opcacheEnabled'] ? 'on' : 'off',
    $environment['jit'] ? 'on' : 'off',
    (string) $environment['os'],
    (string) ($environment['cpu'] ?? 'unknown CPU'),
    (string) $environment['loadAverageStart'],
);

$native = NativeKernel::load($library, $header);
$native->buildClassifier($rulesPath);
$classifier = new AddressClassifier();

// 64 resolved IPv6 addresses, the shape of the repository's policy benchmark.
$resolved = [];
for ($index = 1; $index <= 64; ++$index) {
    $resolved[] = '2001:4860:abcd:1::' . dechex($index);
}

/*
 * One native call for all addresses, returning what the kernel returns: an
 * AddressClassification with the canonical text for every address. The
 * canonical text follows Cidr::address(): an IPv4-mapped address becomes its
 * IPv4 text, and an IPv6 text with a dotted part is written in hexadecimal.
 *
 * @param list<string> $addresses IPv6 addresses
 *
 * @return list<AddressClassification>
 */
$oneCall = static function (array $addresses) use ($native): array {
    $packed = [];
    foreach ($addresses as $address) {
        $bytes = inet_pton($address);
        if ($bytes === false || strlen($bytes) !== 16) {
            throw new RuntimeException('The batch takes IPv6 addresses only.');
        }
        $packed[] = $bytes;
    }
    $objects = [];
    foreach ($native->classifyPacked(implode('', $packed), 16) as $index => $result) {
        if ($result['family'] === 4) {
            $canonical = (string) inet_ntop(substr($packed[$index], 12));
        } else {
            $canonical = (string) inet_ntop($packed[$index]);
            if (str_contains($canonical, '.')) {
                $canonical = Cidr::address($canonical);
            }
        }
        $objects[] = new AddressClassification($canonical, $result['class'], $result['public'], $result['endpointExceptable'], $result['hardDenied']);
    }

    return $objects;
};
// The variant that compare-native.php times as `batch64/native-batch-from-text`:
// arrays without the canonical text.
$oneCallAsPublished = static function (array $addresses) use ($native): array {
    $bytes = '';
    foreach ($addresses as $address) {
        $bytes .= inet_pton($address);
    }

    return $native->classifyPacked($bytes, 16);
};

// The native table build after the validation of the PHP constructor:
// AddressClassifier::loadRules() reads and checks the corpus, the adapter
// parses the rules with Cidr and pushes them through the C ABI.
$classifierClass = new ReflectionClass(AddressClassifier::class);
$loadRules       = $classifierClass->getMethod('loadRules');
$unbuilt         = $classifierClass->newInstanceWithoutConstructor();
$publishedBuild  = NativeKernel::load($library, $header);
$validatedBuild  = NativeKernel::load($library, $header);

// Policy evaluation with n resolved addresses and 128 endpoint profiles, as
// in measure-php-baseline.php.
$clock    = new SystemClock();
$profiles = [];
for ($index = 0; $index < 128; ++$index) {
    $profiles['benchmark-' . $index] = [
        'origin'       => 'https://benchmark-' . $index . '.test',
        'allowedCidrs' => ['2001:4860:abcd:1::/64'],
        'methods'      => ['GET'],
        'purpose'      => 'ADR-0020 research measurement',
        'owner'        => 'HTTP Guard maintainers',
    ];
}
$evaluated = new Request('GET', 'https://benchmark-127.test/measure');
$engines   = [];
foreach ([1, 4, 16, 64] as $count) {
    $config   = GuardConfig::fromArray(['endpoints' => $profiles]);
    $registry = new PolicyRegistry($config, $clock);
    $resolver = new class (array_slice($resolved, 0, $count)) implements ResolverInterface {
        /** @param list<string> $addresses */
        public function __construct(private readonly array $addresses) {}

        public function resolve(string $canonicalHost): Resolution
        {
            return new Resolution($this->addresses, 'static', null, 'research');
        }
    };
    $engine  = new PolicyEngine(new TargetNormalizer(), new AddressClassifier(), $resolver, $registry, $clock, new NullDecisionReporter());
    $context = $registry->newContext('benchmark-127');
    if ($engine->evaluate($evaluated, $context)->decision !== 'allow') {
        throw new LogicException('The reference workload was not allowed.');
    }
    $engines[$count] = [$engine, $context];
}

/*
 * Every variant must return what the PHP kernel returns before it is timed.
 */
$fields    = static fn (AddressClassification $result): array => [$result->canonicalIp, $result->addressClass, $result->public, $result->endpointExceptable, $result->hardDenied];
$reference = array_map(static fn (string $address): array => $fields($classifier->classify($address)), $resolved);
if (array_map(static fn (string $address): array => $fields($native->classify($address)), $resolved) !== $reference) {
    throw new LogicException('One native call per address does not return what the PHP kernel returns.');
}
if (array_map($fields, $oneCall($resolved)) !== $reference) {
    throw new LogicException('One native call for all addresses does not return what the PHP kernel returns.');
}
foreach ($oneCallAsPublished($resolved) as $index => $result) {
    if ([$result['class'], $result['public'], $result['endpointExceptable'], $result['hardDenied']] !== array_slice($reference[$index], 1)) {
        throw new LogicException('The published batch variant does not classify as the PHP kernel does.');
    }
}
$publishedBuild->buildClassifier($rulesPath);
$validatedBuild->buildClassifierFromRules($loadRules->invoke($unbuilt));
$probes = [...$resolved, '93.184.216.34', '10.1.2.3', '127.0.0.1', '169.254.169.254', '100.64.0.1', '::1', 'fc00::1', 'fe80::1', '2606:2800:220:1:248:1893:25c8:1946', '::ffff:8.8.8.8', '64:ff9b::808:808', '2002:c000:0204::1', '3fff::1'];
foreach ($probes as $probe) {
    $expected = $fields($classifier->classify($probe));
    if ($fields($publishedBuild->classify($probe)) !== $expected || $fields($validatedBuild->classify($probe)) !== $expected) {
        throw new LogicException('A native table build does not classify ' . $probe . ' as the PHP kernel does.');
    }
}

/** @var array<string, array{0: int, 1: callable(int): void}> $variants */
$variants = [
    'batch64/php' => [400, static function (int $iterations) use ($classifier, $resolved): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            foreach ($resolved as $address) {
                $classifier->classify($address);
            }
        }
    }],
    'batch64/native-per-address' => [400, static function (int $iterations) use ($native, $resolved): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            foreach ($resolved as $address) {
                $native->classify($address);
            }
        }
    }],
    'batch64/native-one-call' => [400, static function (int $iterations) use ($oneCall, $resolved): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $oneCall($resolved);
        }
    }],
    'batch64/native-one-call-as-published' => [400, static function (int $iterations) use ($oneCallAsPublished, $resolved): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $oneCallAsPublished($resolved);
        }
    }],
    'tables/php' => [100, static function (int $iterations): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            new AddressClassifier();
        }
    }],
    'tables/native-as-published' => [100, static function (int $iterations) use ($publishedBuild, $rulesPath): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $publishedBuild->buildClassifier($rulesPath);
        }
    }],
    'tables/native-after-validation' => [100, static function (int $iterations) use ($validatedBuild, $loadRules, $unbuilt): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $validatedBuild->buildClassifierFromRules($loadRules->invoke($unbuilt));
        }
    }],
];
foreach ([1 => 4000, 4 => 2000, 16 => 600, 64 => 150] as $count => $iterations) {
    [$engine, $context]             = $engines[$count];
    $variants['evaluate/' . $count] = [$iterations, static function (int $iterations) use ($engine, $context, $evaluated): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $engine->evaluate($evaluated, $context);
        }
    }];
}

/*
 * Rounds: every variant once per round, the first variant of a round moves
 * on by one from round to round.
 */
$names = array_keys($variants);
foreach ($variants as [$iterations, $loop]) {
    $loop(max(1, intdiv($iterations, 10)));
}
$samples = array_fill_keys($names, ['cpu' => [], 'wall' => []]);
for ($round = 0; $round < $rounds; ++$round) {
    for ($offset = 0, $variantCount = count($names); $offset < $variantCount; ++$offset) {
        $name                = $names[($round + $offset) % $variantCount];
        [$iterations, $loop] = $variants[$name];
        $startedCpu          = $cpu();
        $startedWall         = hrtime(true);
        $loop($iterations);
        $wall                     = hrtime(true) - $startedWall;
        $samples[$name]['cpu'][]  = ($cpu() - $startedCpu) / $iterations;
        $samples[$name]['wall'][] = $wall / $iterations;
    }
}
$environment['loadAverageEnd'] = $loadAverage();

/**
 * @param list<float> $values
 *
 * @return array{median_ns: float, p25_ns: float, p75_ns: float, min_ns: float, max_ns: float}
 */
$summarize = static function (array $values): array {
    sort($values, SORT_NUMERIC);
    $last = count($values) - 1;

    return [
        'median_ns' => $values[intdiv($last, 2)],
        'p25_ns'    => $values[intdiv($last, 4)],
        'p75_ns'    => $values[intdiv(3 * $last + 3, 4)],
        'min_ns'    => $values[0],
        'max_ns'    => $values[$last],
    ];
};
$timings = [];
foreach ($names as $name) {
    $timings[$name] = [
        'iterations' => $variants[$name][0],
        'rounds'     => $rounds,
        'cpu'        => $summarize($samples[$name]['cpu']),
        'wall'       => $summarize($samples[$name]['wall']),
    ];
}
$median = static fn (string $name, string $clock = 'cpu'): float => $timings[$name][$clock]['median_ns'];

echo "Medians per operation: CPU time of this process, wall time in brackets\n";
foreach ($timings as $name => $timing) {
    printf(
        "  %-38s %10s  [%s]  (CPU p25 %s, p75 %s)\n",
        $name,
        formatDuration($timing['cpu']['median_ns']),
        formatDuration($timing['wall']['median_ns']),
        formatDuration($timing['cpu']['p25_ns']),
        formatDuration($timing['cpu']['p75_ns']),
    );
}

$pairs = [
    'batch64 per address'                       => ['batch64/php', 'batch64/native-per-address'],
    'batch64 one call'                          => ['batch64/php', 'batch64/native-one-call'],
    'batch64 one call as published'             => ['batch64/php', 'batch64/native-one-call-as-published'],
    'tables as published'                       => ['tables/php', 'tables/native-as-published'],
    'tables after the validation of the corpus' => ['tables/php', 'tables/native-after-validation'],
];
$ratios = ['cpu' => [], 'wall' => []];
echo "\nRatios (PHP divided by native; above 1 the native path is faster)\n";
foreach ($pairs as $label => [$reference, $candidate]) {
    $ratios['cpu'][$label]  = $median($reference) / $median($candidate);
    $ratios['wall'][$label] = $median($reference, 'wall') / $median($candidate, 'wall');
    printf("  %-42s %5.2fx CPU  %5.2fx wall\n", $label, $ratios['cpu'][$label], $ratios['wall'][$label]);
}

// Per address, from the CPU time of 64 addresses.
$perAddress = [
    'phpNs'           => $median('batch64/php') / 64,
    'savingDropInNs'  => ($median('batch64/php') - $median('batch64/native-per-address')) / 64,
    'savingOneCallNs' => ($median('batch64/php') - $median('batch64/native-one-call')) / 64,
];
printf(
    "\nPer address: PHP %s, saved by one call per address %s, by one call for all %s\n",
    formatDuration($perAddress['phpNs']),
    formatDuration($perAddress['savingDropInNs']),
    formatDuration($perAddress['savingOneCallNs']),
);

/*
 * Shares of a guarded request whose host resolves to n addresses. Its CPU
 * time is estimated as G + E(n) - E(1): G is the CPU time of one guarded
 * request over loopback with one address (from the baseline report), E(n)
 * the CPU time of PolicyEngine::evaluate() with n addresses.
 */
$shares = null;
if ($guardedRequestCpu !== null) {
    $shares = [];
    echo "\nShare of a guarded request's CPU time (G + E(n) - E(1), G from the baseline report)\n";
    foreach ([1, 4, 16, 64] as $count) {
        $request        = $guardedRequestCpu + $median('evaluate/' . $count) - $median('evaluate/1');
        $shares[$count] = [
            'requestCpuNs'   => $request,
            'classification' => $count * $perAddress['phpNs'] / $request,
            'savingDropIn'   => $count * $perAddress['savingDropInNs'] / $request,
            'savingOneCall'  => $count * $perAddress['savingOneCallNs'] / $request,
        ];
        printf(
            "  %2d address(es): request %s, classification %4.1f %%, saved per address %4.1f %%, in one call %4.1f %%\n",
            $count,
            formatDuration($request),
            100 * $shares[$count]['classification'],
            100 * $shares[$count]['savingDropIn'],
            100 * $shares[$count]['savingOneCall'],
        );
    }
}
printf("\n/proc/loadavg at the start %s, at the end %s\n", (string) $environment['loadAverageStart'], (string) $environment['loadAverageEnd']);

writeReport((string) $options['report'], [
    'schemaVersion'       => 1,
    'purpose'             => 'ADR-0020 research: like-for-like comparisons and shares of a guarded request; local exploratory run',
    'environment'         => $environment,
    'baselineReport'      => $baselineFile !== null ? basename($baselineFile) : null,
    'guardedRequestCpuNs' => $guardedRequestCpu,
    'timings'             => $timings,
    'ratios'              => $ratios,
    'perAddress'          => $perAddress,
    'shares'              => $shares,
]);
