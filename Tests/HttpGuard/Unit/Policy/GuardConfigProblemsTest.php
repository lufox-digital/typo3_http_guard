<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GuardConfigProblemsTest extends TestCase
{
    private const PROFILE = [
        'origin'       => 'https://erp.intern.example',
        'allowedCidrs' => ['10.20.30.0/24'],
        'methods'      => ['GET', 'POST'],
        'purpose'      => 'Orders',
        'owner'        => 'Team',
    ];

    private const CONNECTION = [
        'target'       => 'ftps://files.intern.example',
        'allowedCidrs' => ['10.20.30.0/24'],
        'purpose'      => 'Orders',
        'owner'        => 'Team',
    ];

    private const NETWORK = ' must be a network in short notation without host bits, such as 10.23.4.0/24 or fd00:1234::/64';

    private const TARGET = ' must be a scheme (ftp, ftpes, ftps, sftp, ssh, tcp, tls), a host and a port, such as sftp://files.example.com:22, without path, trailing slash or user name';

    private const HOST_KEY = ' must be a public key of the server: its type and its Base64 data, such as ssh-ed25519 AAAA..., without a comment';

    private const OPTIONS = ' is not an option (possible here: schemaVersion, mode, deniedCidrs, endpoints, connections, resolver, redirects, tls, logging)';

    private const CONNECTION_OPTIONS = ' is not an option (possible here: target, allowedCidrs, allowLoopback, hostPublicKeys, caFile, dataPorts, purpose, owner, reviewAfter, expiresAt)';

    private const PROFILE_OPTIONS = ' is not an option (possible here: origin, allowedCidrs, methods, redirects, allowLoopback, purpose, owner, reviewAfter, expiresAt)';

    public function testAValidPolicyHasNoProblem(): void
    {
        self::assertSame([], GuardConfig::problems([]));
        self::assertSame(
            [],
            GuardConfig::problems([
                'mode'        => 'observe',
                'deniedCidrs' => ['203.0.113.0/24'],
                'resolver'    => ['staticHosts' => ['erp.intern.example' => ['10.20.30.40']]],
                'endpoints'   => [
                    'erp'   => self::PROFILE,
                    'local' => ['origin' => 'http://127.0.0.1:8080', 'allowedCidrs' => ['127.0.0.1/32', '::1/128'], 'allowLoopback' => true] + self::PROFILE,
                ],
                'connections' => [
                    'files'   => ['caFile' => '/etc/ssl/files.pem', 'dataPorts' => [50000, 50100]] + self::CONNECTION,
                    'archive' => ['target' => 'sftp://files.intern.example', 'hostPublicKeys' => [HostKeys::ed25519()]] + self::CONNECTION,
                    'queue'   => ['target' => 'tcp://127.0.0.1:6379', 'allowedCidrs' => ['127.0.0.1/32'], 'allowLoopback' => true] + self::CONNECTION,
                ],
            ]),
        );
    }

    /**
     * @param array<array-key,mixed> $policy
     * @param list<string>           $expected
     */
    #[DataProvider('invalidPolicies')]
    public function testEveryRefusedOptionIsNamedWithWhatIsExpected(array $policy, array $expected): void
    {
        self::assertSame($expected, GuardConfig::problems($policy));
        try {
            GuardConfig::fromArray($policy);
            self::fail('The policy of this case has to be invalid.');
        } catch (PolicyException $exception) {
            self::assertSame('configuration_invalid', $exception->reasonCode());
            self::assertSame('The policy is invalid: ' . $expected[0] . '.', $exception->explanation);
        }
    }

    public static function invalidPolicies(): iterable
    {
        yield 'schema version' => [['schemaVersion' => '1'], ['schemaVersion must be the integer 1']];
        foreach (['observ', true, null] as $n => $mode) {
            yield 'mode ' . $n => [['mode' => $mode], ['mode must be enforce, observe or disabled']];
        }
        yield 'unknown options' => [
            ['allowPrivate' => true, 'mode' => 'observe', 'allowedHosts' => ['erp.intern.example']],
            [
                'allowPrivate' . self::OPTIONS,
                'allowedHosts' . self::OPTIONS,
            ],
        ];
        yield 'every refused option of a policy' => [
            ['mode' => 'off', 'tls' => ['requireVerification' => 1], 'deniedCidrs' => ['203.0.113.0/24'], 'redirects' => ['max' => 11], 'schemaVersion' => 2],
            ['schemaVersion must be the integer 1', 'mode must be enforce, observe or disabled', 'redirects.max must be an integer from 0 to 10', 'tls.requireVerification must be true or false'],
        ];
        foreach (['resolver', 'redirects', 'tls', 'logging'] as $section) {
            yield $section . ' that is no array' => [[$section => 'plain'], [$section . ' must be an array']];
            yield $section . ' that is null' => [[$section => null], [$section . ' must be an array']];
        }
        yield 'unknown option of the resolver' => [['resolver' => ['ttl' => 5]], ['resolver.ttl is not an option (possible here: staticHosts, cacheTtlSeconds, cacheMaxHosts, maxAddresses, maxCnameHops)']];
        yield 'unknown option of the redirects' => [['redirects' => ['maximum' => 5]], ['redirects.maximum is not an option (possible here: max)']];
        yield 'unknown option of the logging' => [
            ['logging' => ['host' => 'plain', 'hostMode' => 'clear']],
            [
                'logging.host is not an option (possible here: allowedSampleRate, hostMode, hostHmacKeyEnv, denyRateLimitPerMinute)',
                'logging.hostMode must be hash or plain',
            ],
        ];
        yield 'resolver bounds' => [
            ['resolver' => ['cacheTtlSeconds' => 6, 'cacheMaxHosts' => 0, 'maxAddresses' => 65, 'maxCnameHops' => '8']],
            [
                'resolver.maxAddresses must be an integer from 1 to 64',
                'resolver.cacheTtlSeconds must be an integer from 0 to 5',
                'resolver.cacheMaxHosts must be an integer from 1 to 1024',
                'resolver.maxCnameHops must be an integer from 0 to 8',
            ],
        ];
        yield 'logging bounds' => [
            ['logging' => ['allowedSampleRate' => 1.5, 'hostHmacKeyEnv' => 'a secret-key', 'denyRateLimitPerMinute' => 0]],
            [
                'logging.allowedSampleRate must be a number from 0 to 1',
                'logging.hostHmacKeyEnv must be null or the name of an environment variable, not the key itself',
                'logging.denyRateLimitPerMinute must be an integer from 1 to 10000',
            ],
        ];
        yield 'static hosts that are no array' => [['resolver' => ['staticHosts' => 'erp.intern.example']], ['resolver.staticHosts must be an array with host names as keys']];
        yield 'static hosts by position' => [
            ['resolver' => ['staticHosts' => [
                'erp.intern.example'        => ['10.20.30.40'],
                'pay.intern.example'        => [],
                'http://dam.intern.example' => ['10.20.30.41'],
                'ERP.intern.example.'       => ['10.20.30.42'],
                'Pay.intern.example'        => ['10.20.30.43'],
                '10.20.30.44'               => ['10.20.30.44'],
                '[fd00::1]'                 => ['fd00::1'],
                7                           => ['10.20.30.45'],
                'dam.intern.example'        => ['10.20.30.41', '10.20.30.0/24'],
            ]]],
            [
                'resolver.staticHosts#2 must be a list of at least one and at most resolver.maxAddresses IP addresses',
                'resolver.staticHosts#3 must have a complete host name as its key: no scheme, no port, no wildcard and no IP address',
                'resolver.staticHosts#4 must not repeat the host of an entry before it',
                'resolver.staticHosts#5 must not repeat the host of an entry before it',
                'resolver.staticHosts#6 must have a complete host name as its key: no scheme, no port, no wildcard and no IP address',
                'resolver.staticHosts#7 must have a complete host name as its key: no scheme, no port, no wildcard and no IP address',
                'resolver.staticHosts#8 must have a complete host name as its key: no scheme, no port, no wildcard and no IP address',
                'resolver.staticHosts#9 must be a list of at least one and at most resolver.maxAddresses IP addresses',
            ],
        ];
        yield 'more static addresses than the policy permits' => [
            ['resolver' => ['maxAddresses' => 1, 'staticHosts' => ['erp.intern.example' => ['10.20.30.40', '10.20.30.41']]]],
            ['resolver.staticHosts#1 must be a list of at least one and at most resolver.maxAddresses IP addresses'],
        ];
        yield 'a refused limit is no second problem of the static hosts' => [
            ['resolver' => ['maxAddresses' => 0, 'staticHosts' => ['erp.intern.example' => ['10.20.30.40', '10.20.30.41']]]],
            ['resolver.maxAddresses must be an integer from 1 to 64'],
        ];
        yield 'denied networks by position' => [
            ['deniedCidrs' => ['203.0.113.0/24', '10.0.0.1/8', 'intern', 7, '::ffff:10.0.0.0/104', 'FD00::/8', '10.20.30.40']],
            array_map(static fn (int $position): string => 'deniedCidrs#' . $position . self::NETWORK, range(2, 7)),
        ];
        foreach ([['office' => '203.0.113.0/24'], '203.0.113.0/24'] as $n => $networks) {
            yield 'denied networks that are no list ' . $n => [['deniedCidrs' => $networks], ['deniedCidrs must be a list of networks']];
        }
        yield 'endpoints that are no array' => [['endpoints' => 'erp'], ['endpoints must be an array of at most 128 profiles']];
        yield 'too many profiles' => [['endpoints' => self::profiles(129)], ['endpoints must be an array of at most 128 profiles']];
        yield 'profiles without an ID' => [
            ['endpoints' => [self::PROFILE, 'erp intern' => self::PROFILE, 'erp' => self::PROFILE, '2027' => self::PROFILE]],
            array_map(static fn (int $position): string => 'endpoints#' . $position . ' must have an ID as its key: a letter or digit, then at most 63 letters, digits, dots, hyphens or underscores, and not digits only', [1, 2, 4]),
        ];
        yield 'profiles that are no array' => [
            ['endpoints' => ['erp' => 'https://erp.intern.example', 'dam' => null]],
            [
                'endpoints.erp must be an array with at least origin, allowedCidrs, methods, purpose and owner',
                'endpoints.dam must be an array with at least origin, allowedCidrs, methods, purpose and owner',
            ],
        ];
        yield 'missing fields' => [
            ['endpoints' => ['erp' => []]],
            [
                'endpoints.erp.origin is missing and must be an origin such as https://erp.example.com or http://erp.example.com:8080, without path, trailing slash or user name',
                'endpoints.erp.allowedCidrs is missing and must be a list with at least one network',
                'endpoints.erp.methods is missing and must be a list with at least one HTTP method',
                'endpoints.erp.purpose is missing and must be a text of 1 to 200 characters in UTF-8 without line breaks or other control characters',
                'endpoints.erp.owner is missing and must be a text of 1 to 120 characters in UTF-8 without line breaks or other control characters',
            ],
        ];
        yield 'fields that are null are not missing' => [
            ['endpoints' => ['erp' => ['origin' => null, 'owner' => null] + self::PROFILE]],
            [
                'endpoints.erp.origin must be an origin such as https://erp.example.com or http://erp.example.com:8080, without path, trailing slash or user name',
                'endpoints.erp.owner must be a text of 1 to 120 characters in UTF-8 without line breaks or other control characters',
            ],
        ];
        yield 'several profiles' => [
            ['endpoints' => [
                'erp'     => ['origin' => 'https://erp.intern.example/api'] + self::PROFILE,
                'payment' => self::PROFILE,
                'dam.eu'  => ['allowedCidrs' => ['10.20.30.0/24', '10.20.0.0/16', 'fd00::/48', '127.0.0.1/32', '::1/128'], 'methods' => ['GET', 'CONNECT', 'P OST'], 'expires' => '2027-01-01'] + self::PROFILE,
            ]],
            [
                'endpoints.erp.origin must be an origin such as https://erp.example.com or http://erp.example.com:8080, without path, trailing slash or user name',
                'endpoints.dam.eu.expires' . self::PROFILE_OPTIONS,
                'endpoints.dam.eu.allowedCidrs#2 must be /24 or narrower for IPv4 and /64 or narrower for IPv6',
                'endpoints.dam.eu.allowedCidrs#3 must be /24 or narrower for IPv4 and /64 or narrower for IPv6',
                'endpoints.dam.eu.allowedCidrs#4 must not be a loopback network, except for a single address (/32 or /128) with allowLoopback set to true',
                'endpoints.dam.eu.allowedCidrs#5 must not be a loopback network, except for a single address (/32 or /128) with allowLoopback set to true',
                'endpoints.dam.eu.methods#2 must be an HTTP method such as GET, other than CONNECT',
                'endpoints.dam.eu.methods#3 must be an HTTP method such as GET, other than CONNECT',
            ],
        ];
        yield 'loopback network with the consent of the profile' => [
            ['endpoints' => ['local' => ['allowedCidrs' => ['127.0.0.1/32', '127.0.0.0/24'], 'allowLoopback' => true] + self::PROFILE]],
            ['endpoints.local.allowedCidrs#2 must not be a loopback network, except for a single address (/32 or /128) with allowLoopback set to true'],
        ];
        yield 'choices of a profile' => [
            ['endpoints' => ['erp' => ['redirects' => 'all', 'allowLoopback' => 'no'] + self::PROFILE]],
            ['endpoints.erp.redirects must be none or same-origin', 'endpoints.erp.allowLoopback must be true or false'],
        ];
        yield 'port of an origin' => [
            ['endpoints' => ['erp' => ['origin' => 'https://erp.intern.example:65536'] + self::PROFILE]],
            ['endpoints.erp.origin must be an origin such as https://erp.example.com or http://erp.example.com:8080, without path, trailing slash or user name'],
        ];
        yield 'dates' => [
            ['endpoints' => ['erp' => ['reviewAfter' => '24.12.2026', 'expiresAt' => '2026-12-24'] + self::PROFILE]],
            [
                'endpoints.erp.reviewAfter must be null or a date such as 2027-06-30',
                'endpoints.erp.expiresAt must be null or a date and time with a time zone, such as 2027-06-30T12:00:00Z',
            ],
        ];
    }

    /**
     * @param array<array-key,mixed> $connections
     * @param list<string>           $expected
     */
    #[DataProvider('invalidConnections')]
    public function testEveryRefusedOptionOfAConnectionProfileIsNamed(mixed $connections, array $expected): void
    {
        self::assertSame($expected, GuardConfig::problems(['connections' => $connections]));
    }

    public static function invalidConnections(): iterable
    {
        $files = static fn (array $options): array => ['files' => $options + self::CONNECTION];
        $ssh   = ['target' => 'ssh://files.intern.example', 'hostPublicKeys' => [HostKeys::ed25519()]];
        yield 'connections that are no array' => ['files', ['connections must be an array of at most 128 profiles']];
        yield 'too many profiles' => [array_fill_keys(array_keys(self::profiles(129)), self::CONNECTION), ['connections must be an array of at most 128 profiles']];
        yield 'profiles without an ID' => [
            [self::CONNECTION, 'files intern' => self::CONNECTION, 'files' => self::CONNECTION],
            array_map(static fn (int $position): string => 'connections#' . $position . ' must have an ID as its key: a letter or digit, then at most 63 letters, digits, dots, hyphens or underscores, and not digits only', [1, 2]),
        ];
        yield 'profiles that are no array' => [['files' => 'ftps://files.intern.example'], ['connections.files must be an array with at least target, allowedCidrs, purpose and owner']];
        yield 'missing fields' => [
            ['files' => []],
            [
                'connections.files.target is missing and' . self::TARGET,
                'connections.files.allowedCidrs is missing and must be a list with at least one network',
                'connections.files.purpose is missing and must be a text of 1 to 200 characters in UTF-8 without line breaks or other control characters',
                'connections.files.owner is missing and must be a text of 1 to 120 characters in UTF-8 without line breaks or other control characters',
            ],
        ];
        yield 'fields that are null are not missing' => [
            $files(['target' => null, 'owner' => null]),
            ['connections.files.target' . self::TARGET, 'connections.files.owner must be a text of 1 to 120 characters in UTF-8 without line breaks or other control characters'],
        ];
        yield 'options of an endpoint profile' => [
            $files(['origin' => 'https://files.intern.example', 'methods' => ['GET'], 'redirects' => 'none']),
            ['connections.files.origin' . self::CONNECTION_OPTIONS, 'connections.files.methods' . self::CONNECTION_OPTIONS, 'connections.files.redirects' . self::CONNECTION_OPTIONS],
        ];
        foreach ([
            'another scheme'       => 'https://files.intern.example',
            'no scheme'            => 'files.intern.example:990',
            'trailing slash'       => 'ftps://files.intern.example/',
            'user name'            => 'ftps://user@files.intern.example',
            'port above the range' => 'ftps://files.intern.example:65536',
            'host that is none'    => 'ftps://files..intern.example',
            'address as a number'  => 'tcp://0x7f000001:6379',
            'list'                 => ['ftps://files.intern.example'],
        ] as $case => $target) {
            yield 'target: ' . $case => [$files(['target' => $target]), ['connections.files.target' . self::TARGET]];
        }
        foreach (['tcp', 'TLS'] as $scheme) {
            yield 'no port for ' . $scheme => [$files(['target' => $scheme . '://files.intern.example']), ['connections.files.target must name a port, because tcp and tls have no default one']];
        }
        yield 'networks' => [
            $files(['allowedCidrs' => ['10.20.30.0/24', '10.20.0.0/16', '10.20.30.40/24', '127.0.0.1/32']]),
            [
                'connections.files.allowedCidrs#2 must be /24 or narrower for IPv4 and /64 or narrower for IPv6',
                'connections.files.allowedCidrs#3' . self::NETWORK,
                'connections.files.allowedCidrs#4 must not be a loopback network, except for a single address (/32 or /128) with allowLoopback set to true',
            ],
        ];
        yield 'loopback network with the consent of the profile' => [
            $files(['allowLoopback' => true, 'allowedCidrs' => ['127.0.0.1/32', '127.0.0.0/24']]),
            ['connections.files.allowedCidrs#2 must not be a loopback network, except for a single address (/32 or /128) with allowLoopback set to true'],
        ];
        yield 'consent that is no switch' => [$files(['allowLoopback' => 1]), ['connections.files.allowLoopback must be true or false']];
        foreach (['sftp', 'ssh'] as $scheme) {
            yield 'no host key for ' . $scheme => [
                $files(['target' => $scheme . '://files.intern.example']),
                ['connections.files.hostPublicKeys must contain at least one public key of the server, because the target is an SSH server'],
            ];
        }
        foreach (['ftp', 'ftpes', 'ftps', 'tcp', 'tls'] as $scheme) {
            yield 'host key for ' . $scheme => [
                $files(['target' => $scheme . '://files.intern.example:990', 'hostPublicKeys' => [HostKeys::ed25519()]]),
                ['connections.files.hostPublicKeys must be empty, because only sftp and ssh have host keys'],
            ];
        }
        foreach (['a text' => HostKeys::ed25519(), 'null' => null, 'an array with names' => ['a' => HostKeys::ed25519()], 'nine keys' => array_map(HostKeys::ed25519(...), str_split('abcdefghi'))] as $case => $keys) {
            yield 'host keys: ' . $case => [$files(['hostPublicKeys' => $keys] + $ssh), ['connections.files.hostPublicKeys must be a list of at most 8 public keys']];
        }
        yield 'host keys by position' => [
            $files(['hostPublicKeys' => [HostKeys::ed25519(), HostKeys::ed25519('b') . ' root@files', HostKeys::rsa(3072), HostKeys::rsa(1024), 42, 'SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU']] + $ssh),
            array_map(static fn (int $position): string => 'connections.files.hostPublicKeys#' . $position . self::HOST_KEY, [2, 4, 5, 6]),
        ];
        foreach (['relative' => 'files.pem', 'empty' => '', 'two lines' => "/etc/ssl/files.pem\n", 'not UTF-8' => "/etc/ssl/M\xfcnchen.pem", 'too long' => '/' . str_repeat('a', 4096), 'a switch' => true] as $case => $path) {
            yield 'certificate authorities: ' . $case => [$files(['caFile' => $path]), ['connections.files.caFile must be null or the absolute path of a PEM file with certificate authorities']];
        }
        foreach (['ftp' => [], 'tcp' => [], 'ssh' => $ssh] as $scheme => $options) {
            yield 'certificate authorities for ' . $scheme => [
                $files(['target' => $scheme . '://files.intern.example:2222', 'caFile' => '/etc/ssl/files.pem'] + $options),
                ['connections.files.caFile must be null, because only ftpes, ftps and tls verify a certificate'],
            ];
        }
        foreach (['a text' => '50000-50100', 'one port' => [50000], 'three ports' => [50000, 50050, 50100], 'wrong order' => [50100, 50000], 'port 0' => [0, 50100], 'port 65536' => [50000, 65536], 'texts' => ['50000', '50100'], 'names' => ['first' => 50000, 'last' => 50100]] as $case => $ports) {
            yield 'data ports: ' . $case => [$files(['dataPorts' => $ports]), ['connections.files.dataPorts must be null or a list of the first and the last port, such as [50000, 50100]']];
        }
        foreach (['tls' => [], 'tcp' => [], 'ssh' => $ssh] as $scheme => $options) {
            yield 'data ports for ' . $scheme => [
                $files(['target' => $scheme . '://files.intern.example:2222', 'dataPorts' => [50000, 50100]] + $options),
                ['connections.files.dataPorts must be null, because only ftp, ftpes and ftps have a data connection'],
            ];
        }
        yield 'dates' => [
            $files(['reviewAfter' => '24.12.2026', 'expiresAt' => '2026-12-24']),
            [
                'connections.files.reviewAfter must be null or a date such as 2027-06-30',
                'connections.files.expiresAt must be null or a date and time with a time zone, such as 2027-06-30T12:00:00Z',
            ],
        ];
        // Without a scheme, nobody can say which of the other options belong to the profile.
        yield 'a refused target is no second problem of the other options' => [
            $files(['target' => 'files.intern.example', 'hostPublicKeys' => [HostKeys::ed25519()], 'caFile' => '/etc/ssl/files.pem', 'dataPorts' => [50000, 50100]]),
            ['connections.files.target' . self::TARGET],
        ];
        yield 'mistakes that no scheme explains, beside a refused target' => [
            $files(['target' => 'files.intern.example', 'hostPublicKeys' => ['key'], 'caFile' => 'files.pem', 'dataPorts' => [1]]),
            [
                'connections.files.target' . self::TARGET,
                'connections.files.hostPublicKeys#1' . self::HOST_KEY,
                'connections.files.caFile must be null or the absolute path of a PEM file with certificate authorities',
                'connections.files.dataPorts must be null or a list of the first and the last port, such as [50000, 50100]',
            ],
        ];
        yield 'several profiles' => [
            ['queue' => ['target' => 'tls://queue.intern.example'] + self::CONNECTION, 'files' => self::CONNECTION, 'archive.eu' => ['purpose' => ' '] + self::CONNECTION],
            [
                'connections.queue.target must name a port, because tcp and tls have no default one',
                'connections.archive.eu.purpose must be a text of 1 to 200 characters in UTF-8 without line breaks or other control characters',
            ],
        ];
    }

    /** An event names the profile by its ID only, so an ID must not stand for two of them. */
    public function testAProfileOfEachKindMustNotShareAnId(): void
    {
        $problem = 'connections.erp must not have the ID of an endpoint profile';
        self::assertSame([$problem], GuardConfig::problems(['endpoints' => ['erp' => self::PROFILE], 'connections' => ['erp' => self::CONNECTION, 'files' => self::CONNECTION]]));
        // The ID is taken as well by an endpoint profile that has mistakes of its own.
        self::assertSame(
            ['endpoints.erp must be an array with at least origin, allowedCidrs, methods, purpose and owner', $problem, 'connections.erp.dataPorts must be null or a list of the first and the last port, such as [50000, 50100]'],
            GuardConfig::problems(['connections' => ['erp' => ['dataPorts' => 21] + self::CONNECTION], 'endpoints' => ['erp' => true]]),
        );
        self::assertSame(['endpoints must be an array of at most 128 profiles'], GuardConfig::problems(['endpoints' => 'erp', 'connections' => ['erp' => self::CONNECTION]]));
    }

    /** Someone can take a key for the place of a value. Only plain names are repeated, others are counted. */
    public function testAKeyThatCouldHoldAValueIsNamedByItsPosition(): void
    {
        $options = self::OPTIONS;
        self::assertSame(['policy#2' . $options], GuardConfig::problems(['mode' => 'observe', 'https://user:secret@erp.intern.example' => true]));
        self::assertSame(['policy#1' . $options, 'policy#2' . $options], GuardConfig::problems(["mode\n" => 'observe', 4 => true]));
        // A key for hosts in hexadecimal notation has at least 32 characters.
        self::assertSame([str_repeat('a', 30) . $options, 'policy#2' . $options], GuardConfig::problems([str_repeat('a', 30) => true, str_repeat('a', 31) => true]));
        self::assertSame(['tls#1 is not an option (possible here: requireVerification)'], GuardConfig::problems(['tls' => ['erp.intern.example' => true]]));
        self::assertSame(['endpoints.erp#6' . self::PROFILE_OPTIONS], GuardConfig::problems(['endpoints' => ['erp' => self::PROFILE + ['10.20.30.40' => true]]]));
        self::assertSame(['connections.files#5' . self::CONNECTION_OPTIONS], GuardConfig::problems(['connections' => ['files' => self::CONNECTION + ['10.20.30.40' => true]]]));
    }

    /** @return array<string,array<string,mixed>> */
    private static function profiles(int $count): array
    {
        $profiles = [];
        for ($index = 1; $index <= $count; ++$index) {
            $profiles['erp-' . $index] = self::PROFILE;
        }

        return $profiles;
    }
}
