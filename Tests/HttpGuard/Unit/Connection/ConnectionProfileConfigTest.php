<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection;

use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConnectionProfileConfigTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function profile(array $overrides = []): array
    {
        return array_replace(
            [
                'target'       => 'ftps://files.example.org',
                'allowedCidrs' => ['203.0.113.0/24'],
                'purpose'      => 'Nightly export',
                'owner'        => 'Integration team',
            ],
            $overrides,
        );
    }

    public function testAnInstallationWithoutConnectionsKeepsTheHttpOnlyDocumentAndRevision(): void
    {
        $plain = GuardConfig::fromArray([]);
        $empty = GuardConfig::fromArray(['connections' => []]);
        self::assertSame([], $plain->connections);
        // The revision of the default policy without connection profiles, as a release without them computes it.
        self::assertSame('9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988', $plain->revision);
        self::assertSame($plain->revision, $empty->revision);
        self::assertSame($plain->data, $empty->data);
        self::assertArrayNotHasKey('connections', $plain->data);
    }

    public function testConnectionsArePartOfThePolicyRevisionButNotOfTheHttpDocument(): void
    {
        $plain  = GuardConfig::fromArray([]);
        $first  = GuardConfig::fromArray(['connections' => ['export' => self::profile()]]);
        $second = GuardConfig::fromArray(['connections' => ['export' => self::profile(['owner' => 'Another team'])]]);
        self::assertSame($plain->data, $first->data);
        self::assertNotSame($plain->revision, $first->revision);
        self::assertNotSame($first->revision, $second->revision);
        self::assertSame($first->revision, GuardConfig::fromArray(['connections' => ['export' => self::profile()]])->revision);
    }

    public function testAProfileIsStoredInCanonicalFormWithItsDefaults(): void
    {
        $config = GuardConfig::fromArray(['connections' => ['export' => self::profile(['target' => 'FTPS://Files.Example.ORG.'])]]);
        self::assertSame(
            [
                'export' => [
                    'scheme'         => 'ftps',
                    'host'           => 'files.example.org',
                    'port'           => 990,
                    'target'         => 'ftps://files.example.org:990',
                    'allowedCidrs'   => ['203.0.113.0/24'],
                    'allowLoopback'  => false,
                    'hostPublicKeys' => [],
                    'caFile'         => null,
                    'dataPorts'      => null,
                    'purpose'        => 'Nightly export',
                    'owner'          => 'Integration team',
                    'reviewAfter'    => null,
                    'expiresAt'      => null,
                ],
            ],
            $config->connections,
        );
    }

    #[DataProvider('targets')]
    public function testTargetsAreNormalizedPerScheme(string $target, array $extra, string $scheme, string $host, int $port, string $canonical): void
    {
        $profile = GuardConfig::fromArray(['connections' => ['c' => self::profile(['target' => $target] + $extra)]])->connections['c'];
        self::assertSame([$scheme, $host, $port, $canonical], [$profile['scheme'], $profile['host'], $profile['port'], $profile['target']]);
    }

    public static function targets(): iterable
    {
        $keys = ['hostPublicKeys' => [HostKeys::ed25519()]];
        yield 'ftp default port' => ['ftp://legacy.example.org', [], 'ftp', 'legacy.example.org', 21, 'ftp://legacy.example.org:21'];
        yield 'explicit TLS default port' => ['ftpes://legacy.example.org', [], 'ftpes', 'legacy.example.org', 21, 'ftpes://legacy.example.org:21'];
        yield 'implicit TLS default port' => ['ftps://legacy.example.org', [], 'ftps', 'legacy.example.org', 990, 'ftps://legacy.example.org:990'];
        yield 'explicit port' => ['ftp://legacy.example.org:2121', [], 'ftp', 'legacy.example.org', 2121, 'ftp://legacy.example.org:2121'];
        yield 'sftp default port' => ['sftp://files.example.org', $keys, 'sftp', 'files.example.org', 22, 'sftp://files.example.org:22'];
        yield 'ssh explicit port' => ['ssh://files.example.org:2222', $keys, 'ssh', 'files.example.org', 2222, 'ssh://files.example.org:2222'];
        yield 'tcp' => ['tcp://queue.example.org:6379', [], 'tcp', 'queue.example.org', 6379, 'tcp://queue.example.org:6379'];
        yield 'tls' => ['tls://mail.example.org:465', [], 'tls', 'mail.example.org', 465, 'tls://mail.example.org:465'];
        yield 'IPv4 literal' => ['ftp://203.0.113.7', [], 'ftp', '203.0.113.7', 21, 'ftp://203.0.113.7:21'];
        yield 'IPv6 literal' => ['tls://[2001:DB8::7]:8443', ['allowedCidrs' => ['2001:db8::/64']], 'tls', '2001:db8::7', 8443, 'tls://[2001:db8::7]:8443'];
        yield 'highest port' => ['tcp://queue.example.org:65535', [], 'tcp', 'queue.example.org', 65535, 'tcp://queue.example.org:65535'];
    }

    public function testHostKeysAndTrustFileAreKeptForTheSchemesThatUseThem(): void
    {
        $ed25519 = HostKeys::ed25519();
        $rsa     = HostKeys::rsa();
        $config  = GuardConfig::fromArray([
            'connections' => [
                'shell'  => self::profile(['target' => 'ssh://files.example.org', 'hostPublicKeys' => [$rsa, $ed25519, $rsa]]),
                'upload' => self::profile(['target' => 'ftpes://files.example.org', 'caFile' => '/etc/ssl/private-ca.pem']),
                'queue'  => self::profile(['target' => 'tls://files.example.org:5671', 'caFile' => 'C:\\certs\\ca.pem']),
                'events' => self::profile(['target' => 'ftps://files.example.org', 'caFile' => '/etc/ssl/München/ca.pem']),
            ],
        ]);
        self::assertSame(['events', 'queue', 'shell', 'upload'], array_keys($config->connections));
        self::assertSame('/etc/ssl/München/ca.pem', $config->connections['events']['caFile']);
        $sorted = [$ed25519, $rsa];
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $config->connections['shell']['hostPublicKeys']);
        self::assertSame('/etc/ssl/private-ca.pem', $config->connections['upload']['caFile']);
        self::assertSame('C:\\certs\\ca.pem', $config->connections['queue']['caFile']);
    }

    public function testLoopbackNeedsTheExplicitSwitchAndASingleAddress(): void
    {
        $loopback = self::profile(['target' => 'ftp://127.0.0.1:2121', 'allowedCidrs' => ['127.0.0.1/32'], 'allowLoopback' => true]);
        self::assertTrue(GuardConfig::fromArray(['connections' => ['c' => $loopback]])->connections['c']['allowLoopback']);
        foreach ([['allowLoopback' => false], ['allowedCidrs' => ['127.0.0.0/24']]] as $change) {
            try {
                GuardConfig::fromArray(['connections' => ['c' => array_replace($loopback, $change)]]);
                self::fail('A wide or unrequested loopback exception must be rejected');
            } catch (PolicyException $error) {
                self::assertSame('configuration_invalid', $error->reasonCode());
            }
        }
    }

    public function testEndpointAndConnectionIdentifiersAreDisjoint(): void
    {
        $endpoint = [
            'origin'       => 'https://files.example.org',
            'allowedCidrs' => ['203.0.113.0/24'],
            'methods'      => ['GET'],
            'purpose'      => 'API',
            'owner'        => 'Integration team',
        ];
        $config = GuardConfig::fromArray(['endpoints' => ['api' => $endpoint], 'connections' => ['export' => self::profile()]]);
        self::assertSame(['api'], array_keys($config->data['endpoints']));
        self::assertSame(['export'], array_keys($config->connections));
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('configuration_invalid');
        GuardConfig::fromArray(['endpoints' => ['shared' => $endpoint], 'connections' => ['shared' => self::profile()]]);
    }

    #[DataProvider('invalidConnections')]
    public function testInvalidConnectionConfigurationFailsClosed(mixed $connections): void
    {
        try {
            GuardConfig::fromArray(['connections' => $connections]);
            self::fail('The configuration must be rejected');
        } catch (PolicyException $error) {
            self::assertSame('configuration_invalid', $error->reasonCode());
        }
    }

    public static function invalidConnections(): iterable
    {
        $one = static fn (array $overrides, array $without = []): array => ['c' => array_diff_key(self::profile($overrides), array_flip($without))];
        yield 'not an array' => ['ftp://files.example.org'];
        yield 'null' => [null];
        yield 'list instead of map' => [[self::profile()]];
        yield 'profile not an array' => [['c' => 'ftp://files.example.org']];
        yield 'identifier with a space' => [['bad id' => self::profile()]];
        yield 'identifier too long' => [[str_repeat('a', 65) => self::profile()]];
        yield 'more than 128 profiles' => [array_fill_keys(array_map(static fn (int $i): string => 'c' . $i, range(1, 129)), self::profile())];
        yield 'unknown key' => [$one(['methods' => ['GET']])];
        yield 'origin instead of target' => [$one(['origin' => 'https://files.example.org'])];
        foreach (['target', 'allowedCidrs', 'purpose', 'owner'] as $required) {
            yield 'missing ' . $required => [$one([], [$required])];
        }
        foreach ([
            'http scheme'            => 'http://files.example.org',
            'https scheme'           => 'https://files.example.org',
            'scp scheme'             => 'scp://files.example.org',
            'ldap scheme'            => 'ldap://files.example.org',
            'file scheme'            => 'file://files.example.org',
            'gopher scheme'          => 'gopher://files.example.org',
            'no scheme'              => 'files.example.org:21',
            'tcp without a port'     => 'tcp://files.example.org',
            'tls without a port'     => 'tls://files.example.org',
            'port zero'              => 'ftp://files.example.org:0',
            'port above range'       => 'ftp://files.example.org:65536',
            'port with leading zero' => 'ftp://files.example.org:021',
            'user information'       => 'ftp://user@files.example.org',
            'password'               => 'ftp://user:secret@files.example.org',
            'path'                   => 'ftp://files.example.org/export',
            'trailing slash'         => 'ftp://files.example.org/',
            'query'                  => 'ftp://files.example.org?x=1',
            'fragment'               => 'ftp://files.example.org#x',
            'space'                  => 'ftp://files.example .org',
            'line break'             => "ftp://files.example.org\n",
            'underscore label'       => 'ftp://files_export.example.org',
            'non-canonical IPv4'     => 'ftp://0x7f.0.0.1',
            'unbracketed IPv6'       => 'ftp://2001:db8::7',
            'empty host'             => 'ftp://:21',
        ] as $name => $target) {
            yield $name => [$one(['target' => $target])];
        }
        yield 'target not a string' => [$one(['target' => ['ftp://files.example.org']])];
        yield 'allowLoopback not boolean' => [$one(['allowLoopback' => 1])];
        yield 'empty allowedCidrs' => [$one(['allowedCidrs' => []])];
        yield 'allowedCidrs too wide' => [$one(['allowedCidrs' => ['203.0.0.0/16']])];
        yield 'allowedCidrs not canonical' => [$one(['allowedCidrs' => ['203.0.113.7/24']])];
        yield 'allowedCidrs not a list' => [$one(['allowedCidrs' => '203.0.113.0/24'])];
        yield 'empty purpose' => [$one(['purpose' => ' '])];
        yield 'owner with control character' => [$one(['owner' => "Team\nA"])];
        yield 'reviewAfter not a date' => [$one(['reviewAfter' => '2027-02-30'])];
        yield 'expiresAt without zone' => [$one(['expiresAt' => '2027-01-01T00:00:00'])];
        yield 'ssh without host keys' => [$one(['target' => 'ssh://files.example.org'])];
        yield 'sftp with empty host keys' => [$one(['target' => 'sftp://files.example.org', 'hostPublicKeys' => []])];
        yield 'host keys on ftp' => [$one(['target' => 'ftp://files.example.org', 'hostPublicKeys' => [HostKeys::ed25519()]])];
        yield 'host keys on tls' => [$one(['target' => 'tls://files.example.org:443', 'hostPublicKeys' => [HostKeys::ed25519()]])];
        yield 'host keys not a list' => [$one(['target' => 'ssh://files.example.org', 'hostPublicKeys' => ['a' => HostKeys::ed25519()]])];
        yield 'host key not a string' => [$one(['target' => 'ssh://files.example.org', 'hostPublicKeys' => [42]])];
        yield 'host key with comment' => [$one(['target' => 'ssh://files.example.org', 'hostPublicKeys' => [HostKeys::ed25519() . ' root@files']])];
        yield 'host key without label' => [$one(['target' => 'ssh://files.example.org', 'hostPublicKeys' => [explode(' ', HostKeys::ed25519())[1]]])];
        yield 'host key with signature label' => [$one(['target' => 'ssh://files.example.org', 'hostPublicKeys' => [HostKeys::rsa(3072, 'r', 'rsa-sha2-512')]])];
        yield 'weak RSA host key' => [$one(['target' => 'ssh://files.example.org', 'hostPublicKeys' => [HostKeys::rsa(1024)]])];
        yield 'fingerprint instead of key' => [$one(['target' => 'ssh://files.example.org', 'hostPublicKeys' => ['SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU']])];
        yield 'more than eight host keys' => [$one(['target' => 'ssh://files.example.org', 'hostPublicKeys' => array_map(HostKeys::ed25519(...), str_split('abcdefghi'))])];
        foreach ([
            'one port'         => [50000],
            'three ports'      => [50000, 50001, 50002],
            'reversed'         => [50001, 50000],
            'port zero'        => [0, 50000],
            'port above range' => [50000, 65536],
            'text'             => ['50000', '50001'],
            'names'            => ['first' => 50000, 'last' => 50001],
            'not a list'       => '50000-50001',
        ] as $label => $ports) {
            yield 'data ports: ' . $label => [$one(['target' => 'ftp://files.example.org', 'dataPorts' => $ports])];
        }
        yield 'data ports on tls' => [$one(['target' => 'tls://files.example.org:443', 'dataPorts' => [50000, 50001]])];
        yield 'data ports on sftp' => [$one(['target' => 'sftp://files.example.org', 'hostPublicKeys' => [HostKeys::ed25519()], 'dataPorts' => [50000, 50001]])];
        yield 'caFile on cleartext ftp' => [$one(['target' => 'ftp://files.example.org', 'caFile' => '/etc/ssl/ca.pem'])];
        yield 'caFile on ssh' => [$one(['target' => 'ssh://files.example.org', 'hostPublicKeys' => [HostKeys::ed25519()], 'caFile' => '/etc/ssl/ca.pem'])];
        yield 'relative caFile' => [$one(['caFile' => 'ca.pem'])];
        yield 'caFile with control character' => [$one(['caFile' => "/etc/ssl/ca.pem\n"])];
        yield 'caFile not a string' => [$one(['caFile' => true])];
        // The revision of the configuration is computed from JSON, which takes UTF-8 only.
        yield 'caFile that is not UTF-8' => [$one(['caFile' => "/etc/ssl/M\xfcnchen/ca.pem"])];
        yield 'caFile with a lone continuation byte' => [$one(['caFile' => "/etc/ssl/\x80.pem"])];
    }

    public function testAnInvalidConnectionAlsoInvalidatesAnOtherwiseValidHttpConfiguration(): void
    {
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('configuration_invalid');
        GuardConfig::fromArray(['mode' => 'observe', 'connections' => ['c' => self::profile(['target' => 'http://files.example.org'])]]);
    }
}
