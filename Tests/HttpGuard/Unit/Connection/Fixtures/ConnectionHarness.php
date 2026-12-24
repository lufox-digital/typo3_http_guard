<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures;

use Closure;
use DateTimeImmutable;
use LogicException;
use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\Client\GuardedConnectionFactory;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\HttpGuard\DecisionReporter;
use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\DnsAnswer;
use Netresearch\HttpGuard\DnsQueryInterface;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\ResolverInterface;
use Netresearch\HttpGuard\StaticThenDnsResolver;
use Netresearch\HttpGuard\TargetNormalizer;
use OpenSSLCertificateSigningRequest;
use RuntimeException;

/**
 * Real policy composition for connection tests. Names resolve from the static host table only: a
 * DNS query fails the test. Every decision row the reporter would log is kept in $rows.
 */
final class ConnectionHarness
{
    private const PROXY_VARIABLES = ['http_proxy', 'https_proxy', 'all_proxy', 'no_proxy', 'ftp_proxy', 'ftps_proxy'];

    public readonly GuardConfig $config;
    public readonly PolicyRegistry $registry;
    public readonly PolicyEngine $engine;
    public readonly GuardedConnectionFactory $factory;
    public readonly DecisionReporter $reporter;
    public DateTimeImmutable $now;

    /** @var list<array<string,mixed>> */
    public array $rows = [];

    /**
     * Runs after each row is kept, while the operation that reported it goes on: a test moves the
     * clock here to reach the moment between the decision and the network call.
     *
     * @var (Closure(array<string,mixed>): void)|null
     */
    public ?Closure $onRow = null;

    /** @var array<string,string> */
    private array $environment = [];

    /**
     * @param array<string,mixed>            $configuration
     * @param ResolverInterface|null         $resolver       Replaces the static host table, for answers the configuration cannot express
     * @param DecisionReporterInterface|null $engineReporter Replaces the reporter of the engine; $rows then stays empty
     */
    public function __construct(array $configuration, ?ResolverInterface $resolver = null, ?DecisionReporterInterface $engineReporter = null)
    {
        foreach (getenv(null, true) as $name => $value) {
            if (is_string($name) && in_array(strtolower($name), self::PROXY_VARIABLES, true)) {
                $this->environment[$name] = $value;
                putenv($name);
            }
        }
        $this->now    = new DateTimeImmutable('2026-10-09T12:00:00Z');
        $this->config = GuardConfig::fromArray(
            array_replace_recursive(['logging' => ['allowedSampleRate' => 1, 'hostMode' => 'plain']], $configuration),
        );
        $clock = new class (fn (): DateTimeImmutable => $this->now) implements ClockInterface {
            /** @param Closure(): DateTimeImmutable $now */
            public function __construct(private readonly Closure $now) {}

            public function now(): DateTimeImmutable
            {
                return ($this->now)();
            }

            public function monotonic(): float
            {
                return 1000.0;
            }
        };
        $this->reporter = new DecisionReporter(
            $this->config,
            $clock,
            function (array $row): void {
                $this->rows[] = $row;
                if ($this->onRow instanceof Closure) {
                    ($this->onRow)($row);
                }
            },
        );
        $this->registry = new PolicyRegistry($this->config, $clock);
        $this->engine   = new PolicyEngine(
            new TargetNormalizer(),
            new AddressClassifier(),
            $resolver ?? new StaticThenDnsResolver(
                $this->config,
                new class implements DnsQueryInterface {
                    public function query(string $absoluteFqdn, int $qtype): DnsAnswer
                    {
                        throw new LogicException('Connection tests must not perform DNS I/O');
                    }
                },
                $clock,
            ),
            $this->registry,
            $clock,
            $engineReporter ?? $this->reporter,
        );
        $this->factory = new GuardedConnectionFactory($this->engine, $this->config, $this->registry);
    }

    /** @return list<array{0:mixed,1:mixed}> Decision and reason code of every reported row */
    public function outcomes(): array
    {
        return array_map(static fn (array $row): array => [$row['decision'] ?? null, $row['reasonCode'] ?? null], $this->rows);
    }

    /** @return list<int> For every reported row the number of the operation it belongs to: rows with one correlation ID share a number */
    public function operations(): array
    {
        $identifiers = array_column($this->rows, 'correlationId');
        $numbers     = array_flip(array_values(array_unique($identifiers)));

        return array_map(static fn (string $identifier): int => $numbers[$identifier], $identifiers);
    }

    public function restore(): void
    {
        foreach (getenv(null, true) as $name => $value) {
            if (is_string($name) && in_array(strtolower($name), self::PROXY_VARIABLES, true)) {
                putenv($name);
            }
        }
        foreach ($this->environment as $name => $value) {
            putenv($name . '=' . $value);
        }
    }

    /**
     * A loopback profile. The static host table maps the fixture name to 127.0.0.1.
     *
     * @param array<string,mixed> $overrides
     *
     * @return array<string,mixed>
     */
    public static function profile(string $target, array $overrides = []): array
    {
        return array_replace(
            [
                'target'        => $target,
                'allowedCidrs'  => ['127.0.0.1/32'],
                'allowLoopback' => true,
                'purpose'       => 'Loopback wire fixture',
                'owner'         => 'Test maintainers',
            ],
            $overrides,
        );
    }

    /**
     * Writes a fresh self-signed certificate for one DNS name. No key material is committed.
     *
     * @param string      $subject          Common name of the subject when it has to differ from the DNS name, so that
     *                                      one CA file can hold two of these certificates for a name under two subjects
     * @param string|null $alternativeNames Subject alternative names in OpenSSL notation, such as "IP:127.0.0.1", in
     *                                      place of the DNS name; an empty string writes none
     *
     * @return array{directory:string, server:string, authority:string}
     */
    public static function certificate(string $name, string $subject = '', ?string $alternativeNames = null): array
    {
        $directory = sys_get_temp_dir() . '/nr-http-guard-tls-' . bin2hex(random_bytes(6));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('Cannot create the certificate directory');
        }
        $configuration = $directory . '/openssl.cnf';
        file_put_contents(
            $configuration,
            "[req]\ndefault_bits = 2048\ndistinguished_name = dn\n[dn]\n[v3]\n"
            . ($alternativeNames === '' ? "subjectKeyIdentifier = hash\n" : 'subjectAltName = ' . ($alternativeNames ?? 'DNS:' . $name) . "\n"),
        );
        $options = ['config' => $configuration, 'digest_alg' => 'sha256'];
        $key     = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + $options);
        if ($key === false) {
            throw new RuntimeException('Cannot create the fixture key');
        }
        $request = openssl_csr_new(['commonName' => $subject === '' ? $name : $subject], $key, $options);
        if (!$request instanceof OpenSSLCertificateSigningRequest) {
            throw new RuntimeException('Cannot create the fixture certificate request');
        }
        $certificate = openssl_csr_sign($request, null, $key, 1, $options + ['x509_extensions' => 'v3']);
        if ($certificate === false || !openssl_x509_export($certificate, $certificatePem) || !openssl_pkey_export($key, $keyPem, null, $options)) {
            throw new RuntimeException('Cannot sign the fixture certificate');
        }
        while (openssl_error_string() !== false) {
        }
        file_put_contents($directory . '/server.pem', $certificatePem . $keyPem);
        file_put_contents($directory . '/authority.pem', $certificatePem);

        return ['directory' => $directory, 'server' => $directory . '/server.pem', 'authority' => $directory . '/authority.pem'];
    }

    public static function removeCertificate(string $directory): void
    {
        foreach (['openssl.cnf', 'server.pem', 'authority.pem'] as $file) {
            if (is_file($directory . '/' . $file)) {
                // One of three fixed names in a directory that certificate() created; no request-controlled path.
                // nosemgrep: php.lang.security.unlink-use.unlink-use
                unlink($directory . '/' . $file);
            }
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}
