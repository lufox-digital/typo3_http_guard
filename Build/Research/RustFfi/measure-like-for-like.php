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
use Netresearch\HttpGuard\DnsPacketCodec;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\NullDecisionReporter;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\Resolution;
use Netresearch\HttpGuard\ResolverInterface;
use Netresearch\HttpGuard\StaticThenDnsResolver;
use Netresearch\HttpGuard\SystemClock;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\HttpGuard\WireDnsQuery;
use ReflectionClass;
use RuntimeException;

/*
 * ADR-0020 research: comparisons in which both sides return the same PHP
 * values, and the share of a guarded request's CPU time that native address
 * classification could save.
 *
 * Two address forms of the same text shape are measured: 2001:4860:abcd:1::n,
 * the form of the repository's policy benchmark, which the PHP kernel finds
 * in the first pass over the allocated IPv6 prefixes, and 2600:4860:abcd:1::n
 * in 2600::/12, which it finds only in the last pass, as most public IPv6
 * addresses. A third part resolves a host with 1 and with 64 AAAA records
 * through the default resolver (StaticThenDnsResolver with WireDnsQuery)
 * against dns-stub.php on loopback, and decodes the responses of one such
 * resolution with the PHP codec and with the native one.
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
 * the report has no shares. A series is too noisy when that CPU time differs
 * by more than a factor of 1.25 between the fastest and the slowest round of
 * the baseline; the report records the factor and the verdict, and the
 * script ends with status 3, so that the series is repeated.
 */

$root = dirname(__DIR__, 3);
require_once $root . '/Tests/bootstrap.php';
require_once __DIR__ . '/support.php';
require_once __DIR__ . '/inputs.php';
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
$baselineSpread    = null;
if ($options['baseline'] !== '') {
    $baselineFile = (string) $options['baseline'];
    $baseline     = json_decode((string) file_get_contents($baselineFile), true, 512, JSON_THROW_ON_ERROR);
    $value        = is_array($baseline) ? ($baseline['timings']['guarded endpoint client (CPU of this process)']['median_ns'] ?? null) : null;
    if (!is_float($value) && !is_int($value)) {
        fwrite(STDERR, "The baseline report has no CPU time of a guarded request; run measure-php-baseline.php --end-to-end.\n");
        exit(2);
    }
    $guardedRequestCpu = (float) $value;
    $extremes          = $baseline['timings']['guarded endpoint client (CPU of this process)'];
    $baselineSpread    = (float) $extremes['max_ns'] / (float) $extremes['min_ns'];
}
const NOISE_LIMIT = 1.25;

$loadAverage = static function (): ?string {
    $line = is_readable('/proc/loadavg') ? file_get_contents('/proc/loadavg') : false;

    return is_string($line) ? trim($line) : null;
};
$cpu = cpuTimeNs(...);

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

// 64 resolved IPv6 addresses, the shape of the repository's policy benchmark,
// and 64 addresses of the same shape in 2600::/12. The variants without a
// form in their name use the first form.
$forms = [
    '2001:4860:abcd:1::n' => ['prefix' => '2001:4860:abcd:1::', 'suffix' => ''],
    '2600:4860:abcd:1::n' => ['prefix' => '2600:4860:abcd:1::', 'suffix' => ' 2600::/12'],
];
foreach ($forms as $form => $definition) {
    $forms[$form]['addresses'] = [];
    for ($index = 1; $index <= 64; ++$index) {
        $forms[$form]['addresses'][] = $definition['prefix'] . dechex($index);
    }
}
$resolved = $forms['2001:4860:abcd:1::n']['addresses'];

// In which pass over the allocated IPv6 prefixes, longest first, the PHP
// kernel finds the address.
$allocated = (new ReflectionClass(AddressClassifier::class))->getProperty('allocated')->getValue($classifier);
foreach ($forms as $form => $definition) {
    $packed = (string) inet_pton($definition['addresses'][0]);
    $pass   = 0;
    foreach ($allocated as $length => $networks) {
        ++$pass;
        if (isset($networks[Cidr::networkBits($packed, $length)])) {
            $forms[$form] += ['allocatedPrefix' => inet_ntop(Cidr::networkBits($packed, $length)) . '/' . $length, 'pass' => $pass, 'passes' => count($allocated)];
            break;
        }
    }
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
$profiles = static function (string $cidr, string $evaluatedHost): array {
    $profiles = [];
    for ($index = 0; $index < 128; ++$index) {
        $profiles['benchmark-' . $index] = [
            'origin'       => 'https://' . ($index === 127 ? $evaluatedHost : 'benchmark-' . $index . '.test'),
            'allowedCidrs' => [$cidr],
            'methods'      => ['GET'],
            'purpose'      => 'ADR-0020 research measurement',
            'owner'        => 'HTTP Guard maintainers',
        ];
    }

    return $profiles;
};
$engine = static function (array $profiles, ?array $addresses, ?int $dnsPort, string $host) use ($clock): array {
    $config   = GuardConfig::fromArray(['endpoints' => $profiles]);
    $registry = new PolicyRegistry($config, $clock);
    $resolver = $addresses === null
        ? new StaticThenDnsResolver($config, new WireDnsQuery(['127.0.0.1'], (int) $dnsPort, 1.0), $clock)
        : new class ($addresses) implements ResolverInterface {
            /** @param list<string> $addresses */
            public function __construct(private readonly array $addresses) {}

            public function resolve(string $canonicalHost): Resolution
            {
                return new Resolution($this->addresses, 'static', null, 'research');
            }
        };
    $engine    = new PolicyEngine(new TargetNormalizer(), new AddressClassifier(), $resolver, $registry, $clock, new NullDecisionReporter());
    $context   = $registry->newContext('benchmark-127');
    $evaluated = new Request('GET', 'https://' . $host . '/measure');
    if ($engine->evaluate($evaluated, $context)->decision !== 'allow') {
        throw new LogicException('The reference workload was not allowed.');
    }

    return [$engine, $context, $evaluated];
};
$engines = [];
foreach ($forms as $form => $definition) {
    foreach ([1, 4, 16, 64] as $count) {
        $engines['evaluate/' . $count . $definition['suffix']] = $engine(
            $profiles($definition['prefix'] . '/64', 'benchmark-127.test'),
            array_slice($definition['addresses'], 0, $count),
            null,
            'benchmark-127.test',
        );
    }
}

/*
 * A host resolved by DNS with 1 and with 64 AAAA records of the second form,
 * TTL 0, so that nothing is cached: dns-stub.php answers on loopback, the A
 * and CNAME queries without records, and the AAAA query of the host with 64
 * records over UDP with the truncation flag, so that the resolver repeats it
 * over TCP.
 */
$dnsForm  = '2600:4860:abcd:1::n';
$dnsHosts = [1 => 'dns1.benchmark.test', 64 => 'dns64.benchmark.test'];
// Fixed argument vector without a shell: this PHP binary, a script of this
// directory and host names and a prefix that this script sets.
// nosemgrep: php.lang.security.exec-use.exec-use
$stub = proc_open(
    [PHP_BINARY, __DIR__ . '/dns-stub.php', '--hosts=' . $dnsHosts[1] . '=1,' . $dnsHosts[64] . '=64', '--prefix=' . $forms[$dnsForm]['prefix']],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
    $stubPipes,
);
$dnsPort = is_resource($stub) ? (int) fgets($stubPipes[1]) : 0;
if ($dnsPort === 0) {
    throw new RuntimeException('The DNS server on loopback did not start.');
}
foreach ($dnsHosts as $count => $host) {
    $engines['evaluate-dns/' . $count] = $engine($profiles($forms[$dnsForm]['prefix'] . '/64', $host), null, $dnsPort, $host);
}

// The responses that one resolution of each host decodes, with the arguments
// of the decoder: A, AAAA (for 64 records first the truncated UDP answer,
// then the TCP answer) and CNAME.
$codec     = new DnsPacketCodec();
$responses = [];
foreach ($dnsHosts as $count => $host) {
    $responses[$count] = [];
    foreach ([1, 28, 5] as $qtype) {
        $query     = $codec->query($host . '.', $qtype, 4660 + $qtype);
        $transfers = $qtype === 28 && $count === 64 ? [false, true] : [false];
        foreach ($transfers as $tcp) {
            $responses[$count][] = [(string) dnsStubAnswer($query, $tcp, [$host => $count], $forms[$dnsForm]['prefix']), 4660 + $qtype, $host . '.', $qtype];
        }
    }
}

/*
 * Every variant must return what the PHP kernel returns before it is timed.
 */
$fields = static fn (AddressClassification $result): array => [$result->canonicalIp, $result->addressClass, $result->public, $result->endpointExceptable, $result->hardDenied];
foreach ($forms as $form => $definition) {
    $reference = array_map(static fn (string $address): array => $fields($classifier->classify($address)), $definition['addresses']);
    if (array_map(static fn (string $address): array => $fields($native->classify($address)), $definition['addresses']) !== $reference) {
        throw new LogicException('One native call per address does not return what the PHP kernel returns for ' . $form . '.');
    }
    if ($reference[0][1] !== 'ordinary_global_unicast') {
        throw new LogicException('The addresses of ' . $form . ' are not ordinary public addresses.');
    }
}
foreach ($responses as $count => $set) {
    foreach ($set as [$packet, $id, $fqdn, $qtype]) {
        if ($codec->decode($packet, $id, $fqdn, $qtype) !== $native->decodeDns($packet, $id, $fqdn, $qtype)) {
            throw new LogicException('The native codec does not decode a response for ' . $count . ' record(s) as the PHP codec does.');
        }
    }
}
$reference = array_map(static fn (string $address): array => $fields($classifier->classify($address)), $resolved);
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
    'batch64/php 2600::/12' => [400, static function (int $iterations) use ($classifier, $forms): void {
        $addresses = $forms['2600:4860:abcd:1::n']['addresses'];
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            foreach ($addresses as $address) {
                $classifier->classify($address);
            }
        }
    }],
    'batch64/native-per-address 2600::/12' => [400, static function (int $iterations) use ($native, $forms): void {
        $addresses = $forms['2600:4860:abcd:1::n']['addresses'];
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            foreach ($addresses as $address) {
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
foreach ($engines as $name => [$policyEngine, $context, $evaluated]) {
    $count           = (int) substr($name, (int) strpos($name, '/') + 1);
    $variants[$name] = [str_starts_with($name, 'evaluate-dns/') ? 150 : [1 => 4000, 4 => 2000, 16 => 600, 64 => 150][$count], static function (int $iterations) use ($policyEngine, $context, $evaluated): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            $policyEngine->evaluate($evaluated, $context);
        }
    }];
}
foreach ($responses as $count => $set) {
    $variants['decode/' . $count . '/php'] = [$count === 1 ? 2000 : 400, static function (int $iterations) use ($codec, $set): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            foreach ($set as [$packet, $id, $fqdn, $qtype]) {
                $codec->decode($packet, $id, $fqdn, $qtype);
            }
        }
    }];
    $variants['decode/' . $count . '/native-drop-in'] = [$count === 1 ? 2000 : 400, static function (int $iterations) use ($native, $set): void {
        for ($iteration = 0; $iteration < $iterations; ++$iteration) {
            foreach ($set as [$packet, $id, $fqdn, $qtype]) {
                $native->decodeDns($packet, $id, $fqdn, $qtype);
            }
        }
    }];
}

/*
 * Loading the library in a process that has not loaded it: once per round,
 * ffi-first-load.php in a new process measures its first load and the median
 * of 200 further loads and reports them; the time of starting the process is
 * not part of them.
 */
$firstLoad = static function () use ($library): array {
    // Fixed argument vector without a shell: this PHP binary, a script of this
    // directory and the library path of this run.
    // nosemgrep: php.lang.security.exec-use.exec-use
    $child = proc_open([PHP_BINARY, __DIR__ . '/ffi-first-load.php', '--library=' . $library], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $childPipes);
    if (!is_resource($child)) {
        throw new RuntimeException('Cannot start ffi-first-load.php.');
    }
    $output = (string) stream_get_contents($childPipes[1]);
    fclose($childPipes[1]);
    if (proc_close($child) !== 0) {
        throw new RuntimeException('ffi-first-load.php failed.');
    }

    return json_decode($output, true, 4, JSON_THROW_ON_ERROR);
};

/*
 * Rounds: every variant once per round, the first variant of a round moves
 * on by one from round to round. The first load in a new process takes its
 * turn among them.
 */
$names = array_keys($variants);
foreach ($variants as [$iterations, $loop]) {
    $loop(max(1, intdiv($iterations, 10)));
}
$samples   = array_fill_keys($names, ['cpu' => [], 'wall' => []]);
$names[]   = 'ffi/first-load';
$loadTimes = [];
for ($round = 0; $round < $rounds; ++$round) {
    for ($offset = 0, $variantCount = count($names); $offset < $variantCount; ++$offset) {
        $name = $names[($round + $offset) % $variantCount];
        if ($name === 'ffi/first-load') {
            $loadTimes[] = $firstLoad();
            continue;
        }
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
fclose($stubPipes[0]);
proc_close($stub);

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
foreach (array_keys($variants) as $name) {
    $timings[$name] = [
        'iterations' => $variants[$name][0],
        'rounds'     => $rounds,
        'cpu'        => $summarize($samples[$name]['cpu']),
        'wall'       => $summarize($samples[$name]['wall']),
    ];
}
$timings['ffi/first-load in a new process'] = [
    'iterations' => 1,
    'rounds'     => $rounds,
    'cpu'        => $summarize(array_column($loadTimes, 'firstCpuNs')),
    'wall'       => $summarize(array_column($loadTimes, 'firstWallNs')),
];
$timings['ffi/further loads in that process'] = [
    'iterations' => 200,
    'rounds'     => $rounds,
    'cpu'        => $summarize(array_column($loadTimes, 'repeatedCpuNs')),
    'wall'       => $summarize(array_column($loadTimes, 'repeatedWallNs')),
];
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

// Per address, from the CPU time of 64 addresses, for each form.
foreach ($forms as $form => $definition) {
    $forms[$form]['perAddress'] = [
        'phpNs'          => $median('batch64/php' . $definition['suffix']) / 64,
        'savingDropInNs' => ($median('batch64/php' . $definition['suffix']) - $median('batch64/native-per-address' . $definition['suffix'])) / 64,
    ];
    printf(
        "\nPer address of the form %s (%s, pass %d of %d): PHP %s, saved by one call per address %s\n",
        $form,
        $definition['allocatedPrefix'],
        $definition['pass'],
        $definition['passes'],
        formatDuration($forms[$form]['perAddress']['phpNs']),
        formatDuration($forms[$form]['perAddress']['savingDropInNs']),
    );
}
$forms['2001:4860:abcd:1::n']['perAddress']['savingOneCallNs'] = ($median('batch64/php') - $median('batch64/native-one-call')) / 64;

// How many addresses the first load of the library in a process costs as
// much as the native classifier saves on them.
$firstLoadCpu = $median('ffi/first-load in a new process');
printf(
    "\nFirst load of the library in a new process: %s CPU, further loads %s; as much as the saving on %.0f addresses of the first form and %.0f of the second\n",
    formatDuration($firstLoadCpu),
    formatDuration($median('ffi/further loads in that process')),
    $firstLoadCpu / $forms['2001:4860:abcd:1::n']['perAddress']['savingDropInNs'],
    $firstLoadCpu / $forms['2600:4860:abcd:1::n']['perAddress']['savingDropInNs'],
);
foreach ($forms as $form => $definition) {
    $forms[$form]['perAddress']['addressesPayingTheFirstLoad'] = $firstLoadCpu / $forms[$form]['perAddress']['savingDropInNs'];
}

// The DNS part: the CPU time that resolution adds to evaluate(), and what the
// native codec saves on the responses of one resolution.
$dns = ['form' => $dnsForm, 'hosts' => $dnsHosts, 'responses' => array_map('count', $responses)];
foreach ($dnsHosts as $count => $host) {
    $dns['resolutionCpuNs'][$count] = $median('evaluate-dns/' . $count) - $median('evaluate/' . $count . ' 2600::/12');
    $dns['decode'][$count]          = [
        'phpNs'    => $median('decode/' . $count . '/php'),
        'nativeNs' => $median('decode/' . $count . '/native-drop-in'),
        'savingNs' => $median('decode/' . $count . '/php') - $median('decode/' . $count . '/native-drop-in'),
    ];
    printf(
        "DNS, %2d record(s): resolution adds %s to evaluate(); decoding its %d responses %s in PHP, saved by the native codec %s\n",
        $count,
        formatDuration($dns['resolutionCpuNs'][$count]),
        count($responses[$count]),
        formatDuration($dns['decode'][$count]['phpNs']),
        formatDuration($dns['decode'][$count]['savingNs']),
    );
}

/*
 * Shares of a guarded request whose host resolves to n addresses. Its CPU
 * time is estimated as G + E(n) - E(1): G is the CPU time of one guarded
 * request over loopback with one address (from the baseline report), E(n)
 * the CPU time of PolicyEngine::evaluate() with n addresses of the form, with
 * a resolver that does no DNS. For the host resolved by DNS, E(n) is the
 * evaluation with the default resolver against dns-stub.php, and the saving
 * adds what the native codec saves on the responses of one resolution.
 */
$noise = null;
if ($guardedRequestCpu !== null) {
    $noise = ['baselineSpread' => $baselineSpread, 'limit' => NOISE_LIMIT, 'tooNoisy' => $baselineSpread > NOISE_LIMIT];
    foreach ($forms as $form => $definition) {
        printf("\nShare of a guarded request's CPU time, form %s (G + E(n) - E(1), G from the baseline report)\n", $form);
        foreach ([1, 4, 16, 64] as $count) {
            $request                        = $guardedRequestCpu + $median('evaluate/' . $count . $definition['suffix']) - $median('evaluate/1' . $definition['suffix']);
            $forms[$form]['shares'][$count] = [
                'requestCpuNs'   => $request,
                'classification' => $count * $forms[$form]['perAddress']['phpNs'] / $request,
                'savingDropIn'   => $count * $forms[$form]['perAddress']['savingDropInNs'] / $request,
            ];
            printf(
                "  %2d address(es): request %s, classification %4.1f %%, saved %4.1f %%\n",
                $count,
                formatDuration($request),
                100 * $forms[$form]['shares'][$count]['classification'],
                100 * $forms[$form]['shares'][$count]['savingDropIn'],
            );
        }
    }
    echo "\nShare of a guarded request's CPU time, host resolved by DNS (G + E_dns(n) - E(1), form 2600:4860:abcd:1::n)\n";
    foreach ($dnsHosts as $count => $host) {
        $request               = $guardedRequestCpu + $median('evaluate-dns/' . $count) - $median('evaluate/1 2600::/12');
        $classificationSaving  = $count * $forms[$dnsForm]['perAddress']['savingDropInNs'];
        $dns['shares'][$count] = [
            'requestCpuNs'         => $request,
            'resolution'           => $dns['resolutionCpuNs'][$count] / $request,
            'classification'       => $count * $forms[$dnsForm]['perAddress']['phpNs'] / $request,
            'decoding'             => $dns['decode'][$count]['phpNs'] / $request,
            'savingClassification' => $classificationSaving / $request,
            'savingDecoding'       => $dns['decode'][$count]['savingNs'] / $request,
            'savingBoth'           => ($classificationSaving + $dns['decode'][$count]['savingNs']) / $request,
        ];
        printf(
            "  %2d record(s): request %s, resolution %4.1f %%, classification %4.1f %%, decoding %4.1f %%; saved: classifier %4.1f %%, codec %4.1f %%, both %4.1f %%\n",
            $count,
            formatDuration($request),
            100 * $dns['shares'][$count]['resolution'],
            100 * $dns['shares'][$count]['classification'],
            100 * $dns['shares'][$count]['decoding'],
            100 * $dns['shares'][$count]['savingClassification'],
            100 * $dns['shares'][$count]['savingDecoding'],
            100 * $dns['shares'][$count]['savingBoth'],
        );
    }
    printf(
        "\nGuarded request in the baseline report: slowest round %.2f times the fastest (limit %.2f)%s\n",
        $baselineSpread,
        NOISE_LIMIT,
        $noise['tooNoisy'] ? '; TOO NOISY, repeat this series' : '',
    );
}
printf("\n/proc/loadavg at the start %s, at the end %s\n", (string) $environment['loadAverageStart'], (string) $environment['loadAverageEnd']);

foreach ($forms as $form => $definition) {
    unset($forms[$form]['addresses']);
}
writeReport((string) $options['report'], [
    'schemaVersion'       => 2,
    'purpose'             => 'ADR-0020 research: like-for-like comparisons and shares of a guarded request; local exploratory run',
    'environment'         => $environment,
    'baselineReport'      => $baselineFile !== null ? basename($baselineFile) : null,
    'guardedRequestCpuNs' => $guardedRequestCpu,
    'timings'             => $timings,
    'ratios'              => $ratios,
    'noise'               => $noise,
    'forms'               => $forms,
    'dns'                 => $dns,
]);
if ($noise !== null && $noise['tooNoisy']) {
    exit(3);
}
