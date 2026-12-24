<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use Closure;
use LogicException;
use Netresearch\HttpGuard\Client\GuardedConnectionFactory;
use Netresearch\HttpGuard\ConnectionClientFactoryInterface;
use Netresearch\HttpGuard\FileTransferClientInterface;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use Netresearch\HttpGuard\TransferCredentials;
use Netresearch\HttpGuard\Transport\NativeProbe;
use Netresearch\HttpGuard\Transport\RuntimeCapabilityProbe;
use Netresearch\NrHttpGuard\Client\ConnectionClientFactory;
use Netresearch\NrHttpGuard\Command\AbstractGuardCommand;
use Netresearch\NrHttpGuard\Command\ConnectionCheckCommand;
use Netresearch\NrHttpGuard\EventListener\RegisterGuardListener;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\Core\Core\Event\BootCompletedEvent;

/**
 * Adapter wiring of the non-HTTP clients. No test in this class opens a connection: the one test
 * that calls the clients runs in a process whose transport cannot dial.
 */
final class ConnectionAdapterContractTest extends TestCase
{
    private const FTP_PROXY_VARIABLES = ['ftp_proxy', 'ftps_proxy'];

    private ?AdapterRuntimeFixture $fixture = null;

    /** @var array<string,string> */
    private array $environment = [];

    protected function setUp(): void
    {
        // The adapter fixture clears the HTTP proxy variables; the FTP ones are cleared here.
        foreach (getenv(null, true) as $name => $value) {
            if (is_string($name) && in_array(strtolower($name), self::FTP_PROXY_VARIABLES, true)) {
                $this->environment[$name] = $value;
                putenv($name);
            }
        }
    }

    protected function tearDown(): void
    {
        $this->fixture?->restore();
        foreach (getenv(null, true) as $name => $value) {
            if (is_string($name) && in_array(strtolower($name), self::FTP_PROXY_VARIABLES, true)) {
                putenv($name);
            }
        }
        foreach ($this->environment as $name => $value) {
            putenv($name . '=' . $value);
        }
    }

    /**
     * The fixture resolves erp.test to 10.23.5.12 from its static host table.
     *
     * @param array<string,mixed> $extension
     */
    private function fixture(array $extension = []): AdapterRuntimeFixture
    {
        return $this->fixture = new AdapterRuntimeFixture(array_replace_recursive(
            [
                'endpoints'   => ['erp' => AdapterRuntimeFixture::endpoint()],
                'connections' => [
                    'erp-files' => self::profile('ftps://erp.test', ['10.23.5.0/24']),
                    'erp-other' => self::profile('ftp://erp.test:2121', ['10.23.6.0/24'], ['dataPorts' => [50000, 50010], 'reviewAfter' => '2026-10-08']),
                    'erp-shell' => self::profile('sftp://erp.test', ['10.23.5.12/32'], ['hostPublicKeys' => [HostKeys::ed25519('a')]]),
                    'erp-queue' => self::profile('tls://queue.erp.test:5671', ['10.23.5.0/24'], ['reviewAfter' => '2026-10-09']),
                ],
            ],
            $extension,
        ));
    }

    /**
     * @param list<string>        $allowedCidrs
     * @param array<string,mixed> $overrides
     *
     * @return array<string,mixed>
     */
    private static function profile(string $target, array $allowedCidrs, array $overrides = []): array
    {
        return ['target' => $target, 'allowedCidrs' => $allowedCidrs, 'purpose' => 'Offline contract fixture', 'owner' => 'Test maintainers'] + $overrides;
    }

    /** Reason code of a refusal, "offline" when the transport was reached and could not dial, else null. */
    private static function reason(Closure $operation): ?string
    {
        try {
            $operation();
        } catch (PolicyException $error) {
            return $error->reasonCode();
        } catch (LogicException $error) {
            return str_starts_with($error->getMessage(), 'An offline test reached ') ? 'offline' : throw $error;
        }

        return null;
    }

    public function testTheServiceDefinitionExposesTheFactoryAndItsKernelInterface(): void
    {
        $services = Yaml::parseFile(dirname(__DIR__, 2) . '/Configuration/Services.yaml', Yaml::PARSE_CUSTOM_TAGS)['services'];
        self::assertEquals(
            ['public' => true, 'arguments' => ['$factory' => new TaggedValue('service_closure', '@nr_http_guard.connection_factory')]],
            $services[ConnectionClientFactory::class],
        );
        self::assertSame(['alias' => ConnectionClientFactory::class, 'public' => true], $services[ConnectionClientFactoryInterface::class]);
        self::assertSame(
            [
                'class'     => GuardedConnectionFactory::class,
                'factory'   => ['@Netresearch\NrHttpGuard\Service\LibraryServiceFactory', 'connectionFactory'],
                'arguments' => [
                    '$engine'   => '@Netresearch\HttpGuard\PolicyEngine',
                    '$config'   => '@Netresearch\HttpGuard\GuardConfig',
                    '$registry' => '@Netresearch\HttpGuard\PolicyRegistry',
                ],
            ],
            $services['nr_http_guard.connection_factory'],
        );
        // The kernel factory stays private: extensions receive the adapter service or the interface.
        self::assertArrayNotHasKey('public', $services['nr_http_guard.connection_factory']);
        self::assertFalse($services['_defaults']['public']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheAdapterFactoryIsBoundToTheSharedPolicyAndToConnectionProfilesOnly(): void
    {
        // From here on curl_exec() and stream_socket_client() of the transport raise an error.
        require_once dirname(__DIR__) . '/HttpGuard/Unit/Connection/Fixtures/NativeProbe.php';
        NativeProbe::$offline = true;
        $fixture              = $this->fixture(['connections' => ['erp-literal' => self::profile('tcp://10.23.5.12:6379', ['10.23.5.12/32'])]]);
        $factory              = new ConnectionClientFactory(static fn () => $fixture->library->connectionFactory($fixture->engine, $fixture->config, $fixture->policy), $fixture->boot);
        self::assertInstanceOf(ConnectionClientFactoryInterface::class, $factory);
        $credentials = new TransferCredentials('transfer', 'fixture pass 9');
        $exchanges   = 0;
        $keyExchange = static function () use (&$exchanges): string {
            ++$exchanges;

            return HostKeys::ed25519('a');
        };

        $client = $factory->fileTransfer('erp-other', $credentials);
        self::assertInstanceOf(FileTransferClientInterface::class, $client);
        // erp.test resolves outside the network of this profile: refused before any connection.
        self::assertSame('endpoint_mismatch', self::reason(static fn () => $client->download('/export/report.csv', 10)));
        self::assertSame('invalid_target', self::reason(static fn () => $client->download("/export/report.csv\r\nDELE /a", 10)));

        foreach (['missing', 'erp', 'ERP-FILES', ''] as $identifier) {
            self::assertSame('grant_invalid', self::reason(static fn () => $factory->fileTransfer($identifier, $credentials)), $identifier);
            self::assertSame('grant_invalid', self::reason(static fn () => $factory->openSocket($identifier)), $identifier);
            self::assertSame('grant_invalid', self::reason(static fn () => $factory->openSshSocket($identifier, $keyExchange)), $identifier);
        }
        // Each profile is served by the one method for its scheme.
        self::assertSame('endpoint_mismatch', self::reason(static fn () => $factory->fileTransfer('erp-shell', $credentials)));
        self::assertSame('endpoint_mismatch', self::reason(static fn () => $factory->openSocket('erp-files')));
        self::assertSame('endpoint_mismatch', self::reason(static fn () => $factory->openSocket('erp-shell')));
        self::assertSame('endpoint_mismatch', self::reason(static fn () => $factory->openSshSocket('erp-files', $keyExchange)));
        self::assertSame('endpoint_mismatch', self::reason(static fn () => $factory->openSshSocket('erp-literal', $keyExchange)));
        // The name of this profile is not in the static host table and the fixture forbids DNS I/O.
        self::assertSame('resolution_unverified', self::reason(static fn () => $factory->openSocket('erp-queue')));
        self::assertGreaterThan(0, $fixture->dnsQueries);

        // Control: a permitted destination passes the policy and reaches the transport of its
        // method. Only the missing network of this process stops the connection there.
        self::assertSame('offline', self::reason(static fn () => $factory->fileTransfer('erp-files', $credentials)->download('/export/report.csv', 10)));
        self::assertSame('offline', self::reason(static fn () => $factory->openSocket('erp-literal')));
        self::assertSame('offline', self::reason(static fn () => $factory->openSshSocket('erp-shell', $keyExchange)));
        self::assertSame(0, $exchanges);

        $foreign = GuardConfig::fromArray(['connections' => ['erp-files' => self::profile('ftps://erp.test', ['10.23.5.0/24'])]]);
        self::assertSame('configuration_invalid', self::reason(static fn () => $fixture->library->connectionFactory($fixture->engine, $foreign, $fixture->policy)));
    }

    public function testTheInventoryListsEveryProfileWithoutSecretsAndWithoutAConnection(): void
    {
        $fixture = $this->fixture();
        $result  = $fixture->diagnostics->connectionCheck();
        self::assertSame(0, $result->exitCode);
        self::assertSame(
            [
                'mode'            => 'enforce',
                'policyRevision'  => $fixture->config->revision,
                'connectionCount' => 4,
                'connections'     => [
                    ['id' => 'erp-files', 'target' => 'ftps://erp.test:990', 'client' => 'fileTransfer', 'transportSecurity' => 'tls', 'dataPorts' => [1024, 65535], 'hostKeyFingerprints' => [], 'reviewOverdue' => false, 'expired' => false],
                    ['id' => 'erp-other', 'target' => 'ftp://erp.test:2121', 'client' => 'fileTransfer', 'transportSecurity' => 'none', 'dataPorts' => [50000, 50010], 'hostKeyFingerprints' => [], 'reviewOverdue' => true, 'expired' => false],
                    ['id' => 'erp-queue', 'target' => 'tls://queue.erp.test:5671', 'client' => 'socket', 'transportSecurity' => 'tls', 'dataPorts' => null, 'hostKeyFingerprints' => [], 'reviewOverdue' => false, 'expired' => false],
                    [
                        'id'                  => 'erp-shell',
                        'target'              => 'sftp://erp.test:22',
                        'client'              => 'sshSocket',
                        'transportSecurity'   => 'ssh',
                        'dataPorts'           => null,
                        'hostKeyFingerprints' => ['SHA256:' . rtrim(base64_encode(hash('sha256', (string) base64_decode(explode(' ', HostKeys::ed25519('a'))[1], true), true)), '=')],
                        'reviewOverdue'       => false,
                        'expired'             => false,
                    ],
                ],
                'connectionOpened' => false,
                'diagnosticOnly'   => true,
            ],
            $result->payload,
        );
        self::assertSame(0, $fixture->dnsQueries);

        $fixture->restore();
        $this->fixture = new AdapterRuntimeFixture();
        $empty         = $this->fixture->diagnostics->connectionCheck();
        self::assertSame([0, 0, []], [$empty->exitCode, $empty->payload['connectionCount'], $empty->payload['connections']]);
    }

    /**
     * @param array<string,mixed> $extension
     * @param array<string,mixed> $expected
     */
    #[DataProvider('decisions')]
    public function testOneProfileIsEvaluatedWithTheDecisionAndExitCodeOfThePolicy(array $extension, string $identifier, bool $noDns, int $exit, array $expected): void
    {
        $fixture = $this->fixture($extension);
        $result  = $fixture->diagnostics->connectionCheck($identifier, $noDns);
        self::assertSame($exit, $result->exitCode);
        self::assertSame($expected, array_intersect_key($result->payload, $expected));
        self::assertFalse($result->payload['connectionOpened']);
        self::assertTrue($result->payload['diagnosticOnly']);
        self::assertArrayNotHasKey('httpSent', $result->payload);
        if ($noDns) {
            self::assertSame(0, $fixture->dnsQueries);
        }
    }

    public static function decisions(): iterable
    {
        $allowed = ['mode' => 'enforce', 'decision' => 'allow', 'reasonCode' => null, 'profileId' => 'erp-files', 'target' => 'ftps://erp.test:990', 'client' => 'fileTransfer', 'transportSecurity' => 'tls', 'expired' => false];
        yield 'allowed static host' => [[], 'erp-files', false, 0, $allowed];
        yield 'allowed static host without DNS' => [[], 'erp-files', true, 0, $allowed];
        yield 'address outside the bound network' => [[], 'erp-other', true, 2, ['decision' => 'deny', 'reasonCode' => 'endpoint_mismatch', 'profileId' => 'erp-other', 'reviewOverdue' => true]];
        yield 'observing mode' => [['mode' => 'observe'], 'erp-other', true, 2, ['mode' => 'observe', 'decision' => 'would_deny', 'reasonCode' => 'endpoint_mismatch']];
        yield 'operator deny' => [['deniedCidrs' => ['10.23.5.12/32']], 'erp-files', true, 2, ['decision' => 'deny', 'reasonCode' => 'address_forbidden']];
        yield 'name that needs DNS, DNS disabled' => [[], 'erp-queue', true, 4, ['mode' => 'enforce', 'decision' => 'unverifiable', 'reasonCode' => 'resolution_unverified', 'profileId' => 'erp-queue', 'target' => 'tls://queue.erp.test:5671']];
        yield 'name that needs DNS, DNS unavailable' => [[], 'erp-queue', false, 4, ['decision' => 'unverifiable', 'reasonCode' => 'resolution_unverified', 'profileId' => 'erp-queue']];
        yield 'SSH profile' => [[], 'erp-shell', true, 0, ['decision' => 'allow', 'client' => 'sshSocket', 'transportSecurity' => 'ssh']];
        yield 'expired profile' => [
            ['connections' => ['erp-files' => ['expiresAt' => '2026-10-09T12:00:00Z']]],
            'erp-files',
            true,
            2,
            ['decision' => 'deny', 'reasonCode' => 'grant_invalid', 'profileId' => 'erp-files', 'expired' => true],
        ];
        yield 'expired profile that needs DNS, DNS disabled' => [
            ['connections' => ['erp-queue' => ['expiresAt' => '2026-10-09T12:00:00Z']]],
            'erp-queue',
            true,
            2,
            ['decision' => 'deny', 'reasonCode' => 'grant_invalid', 'profileId' => 'erp-queue', 'expired' => true],
        ];
        yield 'literal target' => [
            ['connections' => ['erp-literal' => self::profile('tcp://10.23.5.12:6379', ['10.23.5.12/32'])]],
            'erp-literal',
            true,
            0,
            ['decision' => 'allow', 'profileId' => 'erp-literal', 'target' => 'tcp://10.23.5.12:6379', 'transportSecurity' => 'none'],
        ];
        foreach (['missing', 'erp', 'ERP-FILES', ''] as $identifier) {
            yield 'identifier ' . json_encode($identifier) => [[], $identifier, true, 2, ['decision' => 'deny', 'reasonCode' => 'grant_invalid']];
        }
    }

    public function testAnAllowedDestinationIsUnverifiableWhileAProcessProxyIsSet(): void
    {
        $fixture = $this->fixture();
        putenv('FTP_PROXY=http://user:fixture-secret@proxy.invalid:3128');
        $result = $fixture->diagnostics->connectionCheck('erp-files', true);
        putenv('FTP_PROXY');
        self::assertSame(3, $result->exitCode);
        self::assertSame(['unverifiable', 'proxy_unsupported'], [$result->payload['decision'], $result->payload['reasonCode']]);
        self::assertStringNotContainsString('fixture-secret', json_encode($result->payload, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('proxy.invalid', json_encode($result->payload, JSON_THROW_ON_ERROR));
        // A refusal of the policy stays the more specific answer.
        putenv('ALL_PROXY=socks5://proxy.invalid:1080');
        $denied = $fixture->diagnostics->connectionCheck('erp-other', true);
        putenv('ALL_PROXY');
        self::assertSame([2, 'deny', 'endpoint_mismatch'], [$denied->exitCode, $denied->payload['decision'], $denied->payload['reasonCode']]);
    }

    public function testARecordedBootFailureIsReportedInsteadOfAnEvaluation(): void
    {
        $fixture = $this->fixture();
        $argv    = $_SERVER['argv'];
        try {
            foreach ([null, 'erp-files'] as $identifier) {
                // The listener sees the invalid configuration during the boot of the command itself.
                $_SERVER['argv'] = array_merge(['typo3', 'http-guard:connection-check'], $identifier === null ? [] : [$identifier, '--no-dns']);
                $listener        = new RegisterGuardListener(
                    static function (): never {
                        throw new PolicyException('configuration_invalid');
                    },
                    $fixture->boot,
                );
                $listener(new BootCompletedEvent(false));
                $result = $fixture->diagnostics->connectionCheck($identifier, true);
                self::assertSame(3, $result->exitCode);
                self::assertSame(['decision' => 'deny', 'reasonCode' => 'configuration_invalid', 'diagnosticOnly' => true, 'problems' => [], 'connectionOpened' => false], $result->payload);
            }
        } finally {
            $_SERVER['argv'] = $argv;
        }
    }

    /** @param array<string,mixed> $overrides */
    #[DataProvider('missingCapabilities')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnAllowedDestinationIsUnverifiableOnARuntimeThatCannotEnforceIt(string $identifier, array $overrides, int $exit, string $decision, ?string $reason): void
    {
        require_once dirname(__DIR__) . '/HttpGuard/Unit/Transport/Fixtures/RuntimeCapabilities.php';
        $fixture = $this->fixture([
            'resolver'    => ['staticHosts' => ['erp6.test' => ['fd12:3456:789a:1::10'], 'erp46.test' => ['10.23.5.12', 'fd12:3456:789a:1::10']]],
            'connections' => [
                'erp-explicit' => self::profile('ftpes://erp.test', ['10.23.5.0/24']),
                'erp-v6'       => self::profile('ftps://erp6.test', ['fd12:3456:789a:1::/64']),
                'erp-dual'     => self::profile('ftp://erp46.test', ['10.23.5.0/24', 'fd12:3456:789a:1::/64']),
                'erp-v6-shell' => self::profile('tcp://erp6.test:4000', ['fd12:3456:789a:1::/64']),
                'erp-v6-ip'    => self::profile('ftp://[fd12:3456:789a:1::10]', ['fd12:3456:789a:1::/64']),
            ],
        ]);
        RuntimeCapabilityProbe::$overrides = $overrides;
        $result                            = $fixture->diagnostics->connectionCheck($identifier, true);
        self::assertSame([$exit, $decision, $reason], [$result->exitCode, $result->payload['decision'], $result->payload['reasonCode']]);
    }

    public static function missingCapabilities(): iterable
    {
        $old = ['curl_version' => ['version_number' => 0x074E00, 'protocols' => ['ftp', 'ftps'], 'features' => CURL_VERSION_SSL]];
        yield 'file transfer without the curl extension' => ['erp-files', ['extension:curl' => false], 3, 'unverifiable', 'transport_unsupported'];
        yield 'explicit TLS below its libcurl floor' => ['erp-explicit', $old, 3, 'unverifiable', 'transport_unsupported'];
        yield 'implicit TLS on the same libcurl' => ['erp-files', $old, 0, 'allow', null];
        yield 'socket without the stream functions' => ['erp-shell', ['function:stream_socket_client' => false], 3, 'unverifiable', 'transport_unsupported'];
        yield 'socket does not need the curl extension' => ['erp-shell', ['extension:curl' => false], 0, 'allow', null];
        // A file transfer pins the approved addresses; one of them is IPv6 here.
        $noIpv6 = ['curl_version' => ['version_number' => 0x080500, 'protocols' => ['ftp', 'ftps'], 'features' => CURL_VERSION_SSL]];
        $ipv6   = ['curl_version' => ['version_number' => 0x080500, 'protocols' => ['ftp', 'ftps'], 'features' => CURL_VERSION_SSL | CURL_VERSION_IPV6]];
        yield 'IPv6 pin on a libcurl without IPv6' => ['erp-v6', $noIpv6, 3, 'unverifiable', 'transport_unsupported'];
        yield 'IPv6 literal on a libcurl without IPv6' => ['erp-v6-ip', $noIpv6, 3, 'unverifiable', 'transport_unsupported'];
        yield 'IPv6 literal on a libcurl with IPv6' => ['erp-v6-ip', $ipv6, 0, 'allow', null];
        yield 'dual-stack pin on a libcurl without IPv6' => ['erp-dual', $noIpv6, 3, 'unverifiable', 'transport_unsupported'];
        yield 'IPv6 pin on a libcurl with IPv6' => ['erp-v6', $ipv6, 0, 'allow', null];
        yield 'IPv4 pin on a libcurl without IPv6' => ['erp-files', $noIpv6, 0, 'allow', null];
        yield 'IPv6 socket does not use libcurl' => ['erp-v6-shell', $noIpv6, 0, 'allow', null];
    }

    /** @param list<string> $arguments */
    #[DataProvider('invocations')]
    public function testTheCommandPrintsTheServicePayloadAndReturnsItsExitCode(array $arguments, ?string $identifier, bool $noDns): void
    {
        $fixture = $this->fixture();
        $command = new ConnectionCheckCommand($fixture->diagnostics);
        self::assertInstanceOf(AbstractGuardCommand::class, $command);
        self::assertSame('http-guard:connection-check', $command->getName());
        $expected = $fixture->diagnostics->connectionCheck($identifier, $noDns);
        $tester   = new CommandTester($command);
        self::assertSame($expected->exitCode, $tester->execute($arguments));
        self::assertSame(json_encode($expected->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL, $tester->getDisplay());
    }

    public static function invocations(): iterable
    {
        yield 'inventory' => [[], null, false];
        yield 'allowed profile' => [['connection' => 'erp-files', '--no-dns' => true], 'erp-files', true];
        yield 'refused profile' => [['connection' => 'erp-other'], 'erp-other', false];
        yield 'unverifiable profile' => [['connection' => 'erp-queue', '--no-dns' => true], 'erp-queue', true];
        yield 'unknown profile' => [['connection' => 'missing'], 'missing', false];
    }
}
