<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyException;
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

    private const NETWORK = ' must be a network in short notation without host bits, such as 10.23.4.0/24 or fd00:1234::/64';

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
                'allowPrivate is not an option (possible here: schemaVersion, mode, deniedCidrs, endpoints, resolver, redirects, tls, logging)',
                'allowedHosts is not an option (possible here: schemaVersion, mode, deniedCidrs, endpoints, resolver, redirects, tls, logging)',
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

    /** Someone can take a key for the place of a value. Only plain names are repeated, others are counted. */
    public function testAKeyThatCouldHoldAValueIsNamedByItsPosition(): void
    {
        $options = ' is not an option (possible here: schemaVersion, mode, deniedCidrs, endpoints, resolver, redirects, tls, logging)';
        self::assertSame(['policy#2' . $options], GuardConfig::problems(['mode' => 'observe', 'https://user:secret@erp.intern.example' => true]));
        self::assertSame(['policy#1' . $options, 'policy#2' . $options], GuardConfig::problems(["mode\n" => 'observe', 4 => true]));
        // A key for hosts in hexadecimal notation has at least 32 characters.
        self::assertSame([str_repeat('a', 30) . $options, 'policy#2' . $options], GuardConfig::problems([str_repeat('a', 30) => true, str_repeat('a', 31) => true]));
        self::assertSame(['tls#1 is not an option (possible here: requireVerification)'], GuardConfig::problems(['tls' => ['erp.intern.example' => true]]));
        self::assertSame(['endpoints.erp#6' . self::PROFILE_OPTIONS], GuardConfig::problems(['endpoints' => ['erp' => self::PROFILE + ['10.20.30.40' => true]]]));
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
