<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use LogicException;
use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\Cidr;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionReporter;
use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\DnsPacketCodec;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\NativeOperation;
use Netresearch\HttpGuard\NullDecisionReporter;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\Resolution;
use Netresearch\HttpGuard\ResolverInterface;
use Netresearch\HttpGuard\SystemClock;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\HttpGuard\Transport\RuntimeSupport;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/*
 * ADR-0020 research: where the PHP kernel spends time today. PHP only; no
 * native code is involved.
 *
 * Usage: php measure-php-baseline.php [--report=PATH] [--end-to-end]
 *
 * --end-to-end additionally starts PHP's built-in web server on a loopback
 * port and times the same request five ways, from PHP's cURL extension called
 * directly to a guarded client that is created anew. It records wall time and
 * the CPU time of this process and counts the decision events and resolver
 * calls of one guarded request. Run it without proxy variables; the guard
 * refuses to work behind a process proxy.
 */

$root = dirname(__DIR__, 3);
require_once $root . '/Tests/bootstrap.php';
require_once __DIR__ . '/support.php';

$options = options($argv, [
    'report'     => $root . '/.Build/reports/php-baseline-research.json',
    'end-to-end' => false,
]);
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This research script runs on the command line only.\n");
    exit(2);
}
$environment = environment($root);
printf(
    "PHP %s (%s), opcache %s, JIT %s\n%s\n%s, load average %s\n\n",
    $environment['php'],
    $environment['sapi'],
    $environment['opcacheEnabled'] ? 'on' : 'off',
    $environment['jit'] ? 'on' : 'off',
    (string) $environment['os'],
    (string) ($environment['cpu'] ?? 'unknown CPU'),
    is_array($environment['loadAverage']) ? sprintf('%.2f', $environment['loadAverage'][0]) : 'unknown',
);
$timings    = [];
$perRequest = null;
$time       = static function (string $label, callable $operation, int $iterations) use (&$timings): void {
    $timings[$label] = measure(static function (int $count) use ($operation): void {
        for ($iteration = 0; $iteration < $count; ++$iteration) {
            $operation();
        }
    }, $iterations);
    printResult($label, $timings[$label]);
};

/**
 * A resolver with a fixed answer, as in the repository's policy benchmark. It
 * counts its calls.
 */
final class FixedResolver implements ResolverInterface
{
    public int $calls = 0;

    /** @param list<string> $addresses */
    public function __construct(private readonly array $addresses) {}

    public function resolve(string $canonicalHost): Resolution
    {
        ++$this->calls;

        return new Resolution($this->addresses, 'static', null, 'research');
    }
}

/**
 * Counts the decision events of the policy engine.
 */
final class CountingReporter implements DecisionReporterInterface
{
    public int $events = 0;

    public function report(DecisionEvent $event): void
    {
        ++$this->events;
    }
}

echo "Harness (every figure below includes one closure call per operation)\n";
$time('empty closure call', static fn (): null => null, 1000000);

echo "\nOnce per PHP process or web request\n";
$corpus   = $root . '/Resources/Private/HttpGuard/data/security-corpus/address-rules.json';
$json     = (string) file_get_contents($corpus);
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
$time('GuardConfig::fromArray([])', static fn (): GuardConfig => GuardConfig::fromArray([]), 2000);
$time('GuardConfig::fromArray(128 endpoints)', static fn (): GuardConfig => GuardConfig::fromArray(['endpoints' => $profiles]), 50);
$time('new AddressClassifier() (read, decode, validate, index)', static fn (): AddressClassifier => new AddressClassifier(), 500);
$time('  of which file_get_contents(address-rules.json)', static fn (): string|false => file_get_contents($corpus), 5000);
$time('  of which json_decode()', static fn (): mixed => json_decode($json, true, 512, JSON_THROW_ON_ERROR), 2000);
// The constructor parses every rule once and every allocated prefix twice
// (once to validate the corpus, once to index it).
$cidrs = [];
$data  = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
foreach (['iana_special_rules', 'supplemental_rules', 'provider_hard_denies', 'ipv6_allocated_global_prefixes', 'ipv6_allocated_global_prefixes'] as $section) {
    foreach (is_array($data) && is_array($data[$section] ?? null) ? $data[$section] : [] as $row) {
        if (is_array($row) && is_string($row['cidr'] ?? null) && !str_starts_with($row['cidr'], '::ffff:')) {
            $cidrs[] = $row['cidr'];
        }
    }
}
$time(sprintf('  of which Cidr::parse() x %d', count($cidrs)), static function () use ($cidrs): void {
    foreach ($cidrs as $cidr) {
        Cidr::parse($cidr, false);
    }
}, 500);
$time('RuntimeSupport::assertSupported()', static function (): void {
    RuntimeSupport::assertSupported();
}, 20000);

// What a precompiled table would cost instead: the classifier's two lookup
// tables exported as a PHP file. With the opcode cache the array is shared
// memory; without it PHP compiles the file on every inclusion.
$classifier = new AddressClassifier();
$tables     = [(new ReflectionProperty($classifier, 'rules'))->getValue($classifier), (new ReflectionProperty($classifier, 'allocated'))->getValue($classifier)];
$scratch    = sys_get_temp_dir() . '/nr-http-guard-research-' . bin2hex(random_bytes(8));
if (!mkdir($scratch, 0700)) {
    throw new RuntimeException('Cannot create a scratch directory.');
}
$exported = $scratch . '/tables.php';
register_shutdown_function(static function () use ($scratch, $exported): void {
    foreach ([$scratch . '/ok.txt', $exported] as $file) {
        if (is_file($file)) {
            // Deletes only the two files this script created in its own scratch directory.
            // nosemgrep: php.lang.security.unlink-use.unlink-use
            unlink($file);
        }
    }
    rmdir($scratch);
});
file_put_contents($exported, '<?php return ' . var_export($tables, true) . ';' . PHP_EOL);
// The opcode cache does not store files that changed within the last seconds.
touch($exported, time() - 60);
if ((require $exported) !== $tables) {
    throw new LogicException('The exported tables differ from the classifier.');
}
$time(
    sprintf('what-if: require precompiled tables (opcache %s)', $environment['opcacheEnabled'] ? 'on' : 'off'),
    static fn (): mixed => require $exported,
    $environment['opcacheEnabled'] ? 200000 : 2000,
);

echo "\nPer call\n";
$normalizer = new TargetNormalizer();
$codec      = new DnsPacketCodec();
$request    = new Request('GET', 'https://api.example.org/v1/items?page=2', ['Accept' => 'application/json']);
$response   = dnsResponse(0x1234, 1, [(string) inet_pton('198.51.100.7'), (string) inet_pton('198.51.100.8')]);
$key        = str_repeat('k', 32);
foreach (['IPv4 public' => '93.184.216.34', 'IPv4 private' => '10.1.2.3', 'IPv6 public' => '2606:2800:220:1:248:1893:25c8:1946', 'IPv4-mapped IPv6' => '::ffff:8.8.8.8'] as $name => $address) {
    $time('AddressClassifier::classify(' . $name . ')', static fn (): object => $classifier->classify($address), 100000);
}
$time('Cidr::address(IPv4)', static fn (): string => Cidr::address('93.184.216.34'), 200000);
$time('  inet_pton() alone', static fn (): string|false => inet_pton('93.184.216.34'), 1000000);
$time('  NativeOperation::attempt(inet_pton)', static fn (): string|false => NativeOperation::attempt(static fn (): string|false => inet_pton('93.184.216.34')), 200000);
$time('AddressClassifier::contains(cidr, address)', static fn (): bool => $classifier->contains('2001:4860:abcd:1::/64', '2001:4860:abcd:1::40'), 500000);
$time('Cidr::parse(10.0.0.0/8)', static fn (): Cidr => Cidr::parse('10.0.0.0/8'), 100000);
$time('TargetNormalizer::normalize(request)', static fn (): object => $normalizer->normalize($request), 50000);
$time('DnsPacketCodec::query()', static fn (): string => $codec->query('www.example.test.', 1, 0x1234), 100000);
$time('DnsPacketCodec::decode(CNAME + 2 A + OPT)', static fn (): array => $codec->decode($response, 0x1234, 'www.example.test.', 1), 50000);
$time("hash_hmac('sha256', host, key)", static fn (): string => hash_hmac('sha256', 'api.example.org', $key), 500000);

$loggingConfig = GuardConfig::fromArray(['logging' => ['allowedSampleRate' => 1, 'hostMode' => 'hash', 'hostHmacKeyEnv' => 'HTTP_GUARD_RESEARCH_KEY', 'denyRateLimitPerMinute' => 10000]]);
$rows          = 0;
$reporter      = new DecisionReporter($loggingConfig, new SystemClock(), static function (array $row) use (&$rows): void {
    ++$rows;
}, $key);
$event = new DecisionEvent(1, '2026-12-06T00:00:00.000+00:00', 'enforce', 'allow', null, null, $loggingConfig->revision, 'ordinary_global_unicast', 'https', 443, 'dns', bin2hex(random_bytes(12)), 'api.example.org');
$time('DecisionReporter::report() with hashed host and log row', static function () use ($reporter, $event): void {
    $reporter->report($event);
}, 100000);
if ($rows === 0) {
    throw new LogicException('The reporter did not emit rows.');
}

echo "\nPolicy evaluation without DNS, network or log sink\n";
$clock = new SystemClock();
$build = static function (array $endpoints, array $addresses, string $endpoint, ?DecisionReporterInterface $reporter = null) use ($clock): array {
    $config   = GuardConfig::fromArray(['endpoints' => $endpoints]);
    $registry = new PolicyRegistry($config, $clock);
    $resolver = new FixedResolver($addresses);
    $engine   = new PolicyEngine(new TargetNormalizer(), new AddressClassifier(), $resolver, $registry, $clock, $reporter ?? new NullDecisionReporter());

    return [$engine, $registry->newContext($endpoint), $config, $registry, $resolver];
};
$resolved = [];
for ($index = 1; $index <= 64; ++$index) {
    $resolved[] = '2001:4860:abcd:1::' . dechex($index);
}
foreach ([1, 4, 16, 64] as $count) {
    [$engine, $context] = $build($profiles, array_slice($resolved, 0, $count), 'benchmark-127');
    $evaluated          = new Request('GET', 'https://benchmark-127.test/measure');
    if ($engine->evaluate($evaluated, $context)->decision !== 'allow') {
        throw new LogicException('The reference workload was not allowed.');
    }
    $time(sprintf('PolicyEngine::evaluate(), %d address(es), 128 profiles', $count), static fn (): object => $engine->evaluate($evaluated, $context), $count > 4 ? 2000 : 20000);
}

echo "\nAlternatives to an in-process library\n";
if (is_executable('/bin/true')) {
    $time('start a helper process and wait for it (/bin/true)', static function (): void {
        // Fixed argument vector without a shell; nothing is taken from input.
        // nosemgrep: php.lang.security.exec-use.exec-use
        $process = proc_open(['/bin/true'], [], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new RuntimeException('Cannot run /bin/true.');
        }
    }, 300);
}

if ($options['end-to-end'] === true) {
    echo "\nEnd to end over loopback (PHP built-in server, new connection per request)\n";
    file_put_contents($scratch . '/ok.txt', "ok\n");
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    if ($probe === false) {
        throw new RuntimeException('Cannot reserve a loopback port.');
    }
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    // Argument vector without a shell: this PHP binary, a loopback port the
    // script reserved itself and its own scratch directory.
    // nosemgrep: php.lang.security.exec-use.exec-use
    $server = proc_open(
        [PHP_BINARY, '-n', '-S', '127.0.0.1:' . $port, '-t', $scratch],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    if (!is_resource($server)) {
        throw new RuntimeException('Cannot start the loopback server.');
    }
    try {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errorNumber, $errorText, 0.2);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(20000);
        } while (hrtime(true) < $deadline);
        if ($socket === false) {
            throw new RuntimeException('The loopback server did not start.');
        }
        $endpoints = ['loopback' => [
            'origin'        => 'http://research.test:' . $port,
            'allowedCidrs'  => ['127.0.0.1/32'],
            'allowLoopback' => true,
            'methods'       => ['GET'],
            'purpose'       => 'ADR-0020 research measurement',
            'owner'         => 'HTTP Guard maintainers',
        ]];
        [$engine, $context, $config, $registry] = $build($endpoints, ['127.0.0.1'], 'loopback');
        $factory                                = new GuardedClientFactory($engine, $config, $registry);
        $guarded                                = $factory->forEndpoint('loopback');
        $guardedRequest                         = new Request('GET', 'http://research.test:' . $port . '/ok.txt');
        $plain                                  = new Client(['http_errors' => false, 'curl' => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true]]);
        $plainUri                               = 'http://127.0.0.1:' . $port . '/ok.txt';
        $cpu                                    = static function (): float {
            $usage = getrusage();
            if ($usage === false) {
                throw new RuntimeException('Cannot read the resource usage.');
            }

            return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1e9 + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) * 1e3;
        };
        // The first variant is the floor: PHP's cURL extension without any
        // PHP client code. The guard gives every transfer its own multi
        // handler; the third variant shows what that costs in an unguarded
        // client that is rebuilt for every request.
        $freshOptions = ['http_errors' => false, 'curl' => [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true]];
        $direct       = static function () use ($plainUri): int {
            $handle = curl_init($plainUri);
            if ($handle === false) {
                throw new RuntimeException('Cannot create a cURL handle.');
            }
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true]);
            if (curl_exec($handle) === false) {
                throw new RuntimeException('The direct cURL request failed.');
            }

            return (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        };
        $requests = [
            'ext-curl directly, new handle'          => $direct,
            'plain Guzzle client'                    => static fn (): int => $plain->get($plainUri)->getStatusCode(),
            'plain Guzzle client, new multi handler' => static fn (): int => (new Client(['handler' => HandlerStack::create(new CurlMultiHandler())] + $freshOptions))->get($plainUri)->getStatusCode(),
            'guarded endpoint client'                => static fn (): int => $guarded->sendRequest($guardedRequest)->getStatusCode(),
            'guarded endpoint client, new client'    => static fn (): int => $factory->forEndpoint('loopback')->sendRequest($guardedRequest)->getStatusCode(),
        ];
        foreach ($requests as $label => $send) {
            try {
                if ($send() !== 200) {
                    throw new RuntimeException('Unexpected response status.');
                }
            } catch (Throwable $failure) {
                throw new RuntimeException($label . ' failed (' . $failure->getMessage() . '). Run this mode without proxy variables.', 0, $failure);
            }
            $cpuSamples = [];
            $loop       = static function (int $count) use ($send, $cpu, &$cpuSamples): void {
                $started = $cpu();
                for ($iteration = 0; $iteration < $count; ++$iteration) {
                    $send();
                }
                $cpuSamples[] = ($cpu() - $started) / $count;
            };
            $timings[$label . ' (wall)'] = measure($loop, 300);
            // The first entry is the shorter warm-up run of measure().
            $cpuSamples = array_slice($cpuSamples, 1);
            sort($cpuSamples, SORT_NUMERIC);
            $timings[$label . ' (CPU of this process)'] = [
                'median_ns'  => $cpuSamples[intdiv(count($cpuSamples), 2)],
                'min_ns'     => $cpuSamples[0],
                'max_ns'     => $cpuSamples[count($cpuSamples) - 1],
                'iterations' => 300,
                'rounds'     => count($cpuSamples),
            ];
            printResult($label . ' (wall)', $timings[$label . ' (wall)']);
            printResult($label . ' (CPU of this process)', $timings[$label . ' (CPU of this process)']);
        }
        $time('PolicyEngine::evaluate() for the same request', static fn (): object => $engine->evaluate($guardedRequest, $context), 20000);

        // How often one guarded request runs the policy.
        $reporter                                                              = new CountingReporter();
        [$countedEngine, , $countedConfig, $countedRegistry, $countedResolver] = $build($endpoints, ['127.0.0.1'], 'loopback', $reporter);
        $counted                                                               = (new GuardedClientFactory($countedEngine, $countedConfig, $countedRegistry))->forEndpoint('loopback');
        $counted->sendRequest($guardedRequest);
        [$reporter->events, $countedResolver->calls] = [0, 0];
        $counted->sendRequest($guardedRequest);
        $perRequest = ['decisionEvents' => $reporter->events, 'resolverCalls' => $countedResolver->calls];
        printf("  one guarded request: %d decision event(s), %d resolver call(s)\n", $perRequest['decisionEvents'], $perRequest['resolverCalls']);
    } finally {
        proc_terminate($server);
        proc_close($server);
    }
}
writeReport((string) $options['report'], [
    'schemaVersion' => 1,
    'purpose'       => 'ADR-0020 research: PHP kernel hot paths; local exploratory run',
    'environment'   => $environment,
    'timings'       => $timings,
    'perRequest'    => $perRequest,
]);
