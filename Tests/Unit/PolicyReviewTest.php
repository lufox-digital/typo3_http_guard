<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\NrHttpGuard\Diagnostics\PolicyReview;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The warnings about a valid policy. The clock of the tests stands at 2026-10-09T12:00:00Z. */
final class PolicyReviewTest extends TestCase
{
    private const CONNECTION = ['target' => 'ftps://erp.test', 'allowedCidrs' => ['10.23.5.12/32'], 'purpose' => 'Synthetic fixture', 'owner' => 'Test maintainers'];

    private const REFUSED = 'endpoints.erp.allowedCidrs contains only networks that deniedCidrs or HTTP Guard itself refuses';

    private ?AdapterRuntimeFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->restore();
    }

    /**
     * @param list<string> $expired
     * @param list<string> $expiring
     */
    #[DataProvider('expiries')]
    public function testTheEndOfAProfileIsAnnounced(?string $expiresAt, array $expired, array $expiring): void
    {
        $warnings = self::review(['endpoints' => ['erp' => ['expiresAt' => $expiresAt] + AdapterRuntimeFixture::endpoint()]]);
        self::assertSame($expired, $warnings['expiredEndpoints']);
        self::assertSame($expiring, $warnings['expiringEndpoints']);
        self::assertSame([], $warnings['ineffectiveEndpoints']);
        self::assertSame([], $warnings['expiredConnections'] + $warnings['expiringConnections'] + $warnings['ineffectiveConnections']);
        $warnings = self::review(['connections' => ['erp' => ['expiresAt' => $expiresAt] + self::CONNECTION]]);
        self::assertSame($expired, $warnings['expiredConnections']);
        self::assertSame($expiring, $warnings['expiringConnections']);
        self::assertSame([], $warnings['ineffectiveConnections']);
        self::assertSame([], $warnings['expiredEndpoints'] + $warnings['expiringEndpoints'] + $warnings['ineffectiveEndpoints']);
    }

    /** @return iterable<string,array{?string,list<string>,list<string>}> */
    public static function expiries(): iterable
    {
        yield 'never' => [null, [], []];
        yield 'long ago' => ['2020-01-01T00:00:00Z', ['erp'], []];
        yield 'now, in another time zone' => ['2026-10-09T14:00:00+02:00', ['erp'], []];
        yield 'in a second' => ['2026-10-09T12:00:01Z', [], ['erp']];
        yield 'in exactly 30 days' => ['2026-11-08T12:00:00Z', [], ['erp']];
        yield 'one second later' => ['2026-11-08T12:00:01Z', [], []];
    }

    /** The day itself still belongs to the time before the warning. */
    public function testAReviewIsOverdueWithTheStartOfTheNextDay(): void
    {
        $policy = ['endpoints' => ['erp' => ['reviewAfter' => '2026-10-09'] + AdapterRuntimeFixture::endpoint()]];
        self::assertSame([], self::review($policy, '2026-10-09T23:59:59Z')['overdueEndpointReviews']);
        self::assertSame(['erp'], self::review($policy, '2026-10-10T00:00:00Z')['overdueEndpointReviews']);
        self::assertSame([], self::review($policy, '2026-10-10T00:00:00Z')['overdueConnectionReviews']);
        $policy = ['connections' => ['erp' => ['reviewAfter' => '2026-10-09'] + self::CONNECTION]];
        self::assertSame([], self::review($policy, '2026-10-09T23:59:59Z')['overdueConnectionReviews']);
        self::assertSame(['erp'], self::review($policy, '2026-10-10T00:00:00Z')['overdueConnectionReviews']);
        self::assertSame([], self::review($policy, '2026-10-10T00:00:00Z')['overdueEndpointReviews']);
    }

    public function testEveryProfileIsJudgedOnItsOwn(): void
    {
        $dates = [
            'b-expired'  => ['expiresAt' => '2026-10-01T00:00:00Z'],
            'a-expired'  => ['expiresAt' => '2026-10-02T00:00:00Z', 'reviewAfter' => '2026-09-01'],
            'soon'       => ['expiresAt' => '2026-10-20T00:00:00Z', 'reviewAfter' => '2026-10-10'],
            'unaffected' => ['expiresAt' => '2027-10-20T00:00:00Z', 'reviewAfter' => '2027-09-20'],
        ];
        $profiles = static function (string $kind, array $profile) use ($dates): array {
            $profiles = [];
            foreach ($dates as $id => $options) {
                $profiles[$kind . $id] = $options + $profile;
            }

            return $profiles;
        };
        self::assertSame(
            [
                'overdueEndpointReviews'           => ['e-a-expired'],
                'overdueConnectionReviews'         => ['c-a-expired'],
                'tlsVerificationPolicyNotRequired' => true,
                'expiredEndpoints'                 => ['e-a-expired', 'e-b-expired'],
                'expiredConnections'               => ['c-a-expired', 'c-b-expired'],
                'expiringEndpoints'                => ['e-soon'],
                'expiringConnections'              => ['c-soon'],
                'ineffectiveEndpoints'             => [],
                'ineffectiveConnections'           => [],
            ],
            self::review(['endpoints' => $profiles('e-', AdapterRuntimeFixture::endpoint()), 'connections' => $profiles('c-', self::CONNECTION)]),
        );
    }

    /**
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $policy
     * @param list<string>        $expected
     */
    #[DataProvider('contradictions')]
    public function testAProfileWithoutEffectIsNamedWithTheReason(array $profile, array $policy, array $expected): void
    {
        $data     = ['endpoints' => ['erp' => $profile + AdapterRuntimeFixture::endpoint()]] + $policy;
        $warnings = self::review($data);
        self::assertSame($expected, $warnings['ineffectiveEndpoints']);
        self::assertSame([], $warnings['ineffectiveConnections']);
    }

    /** @return iterable<string,array{array<string,mixed>,array<string,mixed>,list<string>}> */
    public static function contradictions(): iterable
    {
        $static = static fn (string ...$addresses): array => ['resolver' => ['staticHosts' => ['erp.test' => $addresses]]];
        yield 'host that DNS resolves' => [[], [], []];
        yield 'static host in the network' => [[], $static('10.23.5.12'), []];
        yield 'static host of another profile' => [[], ['resolver' => ['staticHosts' => ['other.test' => ['10.99.0.1']]]], []];
        yield 'static host outside the network' => [[], $static('10.99.0.1'), ['endpoints.erp.allowedCidrs does not contain every address that resolver.staticHosts names for the host in origin']];
        yield 'one of two static addresses outside' => [[], $static('10.23.5.12', '10.99.0.1'), ['endpoints.erp.allowedCidrs does not contain every address that resolver.staticHosts names for the host in origin']];
        yield 'two networks for two static addresses' => [['allowedCidrs' => ['10.23.5.12/32', '10.99.0.0/24']], $static('10.23.5.12', '10.99.0.1'), []];
        yield 'address in the network' => [['origin' => 'https://10.23.5.12'], [], []];
        yield 'address outside the network' => [['origin' => 'https://10.23.5.13:8443'], [], ['endpoints.erp.allowedCidrs does not contain the address in origin']];
        yield 'IPv6 address in the network' => [['origin' => 'https://[fd00:1234::5]', 'allowedCidrs' => ['fd00:1234::/64']], [], []];
        yield 'IPv6 address outside the network' => [['origin' => 'https://[fd00:1235::5]', 'allowedCidrs' => ['fd00:1234::/64']], [], ['endpoints.erp.allowedCidrs does not contain the address in origin']];
        yield 'denied networks cover the profile' => [[], ['deniedCidrs' => ['10.0.0.0/8']], [self::REFUSED]];
        yield 'the same network is denied' => [[], ['deniedCidrs' => ['10.23.5.12/32']], [self::REFUSED]];
        yield 'another network is denied' => [[], ['deniedCidrs' => ['10.23.5.13/32', '192.168.0.0/16', 'fd00::/8']], []];
        yield 'one of two networks is denied' => [['allowedCidrs' => ['10.23.5.12/32', '10.99.0.0/24']], ['deniedCidrs' => ['10.99.0.0/16']], []];
        yield 'a part of the network is denied' => [['allowedCidrs' => ['10.23.5.0/24']], ['deniedCidrs' => ['10.23.5.0/25']], []];
        yield 'the static address is denied' => [['allowedCidrs' => ['10.23.5.0/24']], ['deniedCidrs' => ['10.23.5.12/32']] + $static('10.23.5.12'), ['endpoints.erp.origin leads to an address that deniedCidrs or HTTP Guard itself refuses']];
        yield 'the address in origin is denied' => [['origin' => 'https://10.23.5.12', 'allowedCidrs' => ['10.23.5.0/24']], ['deniedCidrs' => ['10.23.5.12/32']], ['endpoints.erp.origin leads to an address that deniedCidrs or HTTP Guard itself refuses']];
        yield 'metadata address' => [['origin' => 'http://169.254.169.254', 'allowedCidrs' => ['169.254.169.254/32']], [], [self::REFUSED]];
        yield 'metadata address for a name' => [['allowedCidrs' => ['169.254.169.254/32']], [], [self::REFUSED]];
        yield 'network that is refused as a whole' => [['allowedCidrs' => ['224.0.0.0/24']], [], [self::REFUSED]];
        yield 'network that contains a metadata address' => [['allowedCidrs' => ['100.100.100.0/24']], [], []];
        yield 'network that starts with a refused address' => [['allowedCidrs' => ['168.63.129.16/28']], [], []];
        yield 'metadata address of a static host' => [['allowedCidrs' => ['100.100.100.0/24']], $static('100.100.100.200'), ['endpoints.erp.origin leads to an address that deniedCidrs or HTTP Guard itself refuses']];
        yield 'public address' => [['allowedCidrs' => ['8.8.8.0/24']], $static('8.8.8.8'), []];
        yield 'loopback' => [['origin' => 'http://127.0.0.1:8080', 'allowedCidrs' => ['127.0.0.1/32'], 'allowLoopback' => true], [], []];
        yield 'loopback that is not permitted' => [['origin' => 'http://127.0.0.1:8080'], [], ['endpoints.erp.allowedCidrs does not contain the address in origin']];
        yield 'review before the end' => [['reviewAfter' => '2027-06-29', 'expiresAt' => '2027-06-30T12:00:00Z'], [], []];
        yield 'review on the last day' => [['reviewAfter' => '2027-06-30', 'expiresAt' => '2027-06-30T12:00:00Z'], [], ['endpoints.erp.reviewAfter is too late: the profile expires before the warning about the review']];
        yield 'review after the end' => [['reviewAfter' => '2030-01-01', 'expiresAt' => '2027-06-30T12:00:00Z'], [], ['endpoints.erp.reviewAfter is too late: the profile expires before the warning about the review']];
        yield 'the end in another time zone' => [['reviewAfter' => '2027-06-30', 'expiresAt' => '2027-07-01T01:00:00+02:00'], [], ['endpoints.erp.reviewAfter is too late: the profile expires before the warning about the review']];
        yield 'the end at the start of the warning' => [['reviewAfter' => '2027-06-30', 'expiresAt' => '2027-07-01T00:00:00Z'], [], ['endpoints.erp.reviewAfter is too late: the profile expires before the warning about the review']];
        yield 'one second for the warning' => [['reviewAfter' => '2027-06-30', 'expiresAt' => '2027-07-01T00:00:01Z'], [], []];
        yield 'two reasons' => [['reviewAfter' => '2030-01-01', 'expiresAt' => '2027-06-30T12:00:00Z'], $static('10.99.0.1'), [
            'endpoints.erp.allowedCidrs does not contain every address that resolver.staticHosts names for the host in origin',
            'endpoints.erp.reviewAfter is too late: the profile expires before the warning about the review',
        ]];
    }

    /**
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $policy
     * @param list<string>        $expected
     */
    #[DataProvider('contradictionsOfConnections')]
    public function testAConnectionProfileWithoutEffectIsNamedWithTheReason(array $profile, array $policy, array $expected): void
    {
        $warnings = self::review(['connections' => ['files' => $profile + self::CONNECTION]] + $policy);
        self::assertSame($expected, $warnings['ineffectiveConnections']);
        self::assertSame([], $warnings['ineffectiveEndpoints']);
    }

    /** @return iterable<string,array{array<string,mixed>,array<string,mixed>,list<string>}> */
    public static function contradictionsOfConnections(): iterable
    {
        $static  = static fn (string ...$addresses): array => ['resolver' => ['staticHosts' => ['erp.test' => $addresses]]];
        $refused = 'connections.files.allowedCidrs contains only networks that deniedCidrs or HTTP Guard itself refuses';
        yield 'host that DNS resolves' => [[], [], []];
        yield 'static host in the network' => [[], $static('10.23.5.12'), []];
        yield 'static host outside the network' => [[], $static('10.23.5.12', '10.99.0.1'), ['connections.files.allowedCidrs does not contain every address that resolver.staticHosts names for the host in target']];
        yield 'static host that is written in another way' => [['target' => 'FTPS://ERP.test.:990'], $static('10.99.0.1'), ['connections.files.allowedCidrs does not contain every address that resolver.staticHosts names for the host in target']];
        yield 'address in the network' => [['target' => 'tcp://10.23.5.12:6379'], [], []];
        yield 'address outside the network' => [['target' => 'tcp://10.23.5.13:6379'], [], ['connections.files.allowedCidrs does not contain the address in target']];
        yield 'IPv6 address in the network' => [['target' => 'tls://[fd00:1234::5]:636', 'allowedCidrs' => ['fd00:1234::/64']], [], []];
        yield 'IPv6 address outside the network' => [['target' => 'tls://[fd00:1235::5]:636', 'allowedCidrs' => ['fd00:1234::/64']], [], ['connections.files.allowedCidrs does not contain the address in target']];
        yield 'denied networks cover the profile' => [[], ['deniedCidrs' => ['10.0.0.0/8']], [$refused]];
        yield 'metadata address' => [['target' => 'tcp://169.254.169.254:80', 'allowedCidrs' => ['169.254.169.254/32']], [], [$refused]];
        yield 'the static address is denied' => [['allowedCidrs' => ['10.23.5.0/24']], ['deniedCidrs' => ['10.23.5.12/32']] + $static('10.23.5.12'), ['connections.files.target leads to an address that deniedCidrs or HTTP Guard itself refuses']];
        yield 'loopback' => [['target' => 'tcp://127.0.0.1:6379', 'allowedCidrs' => ['127.0.0.1/32'], 'allowLoopback' => true], [], []];
        yield 'review after the end, beside another reason' => [['reviewAfter' => '2027-06-30', 'expiresAt' => '2027-06-30T12:00:00Z'], $static('10.99.0.1'), [
            'connections.files.allowedCidrs does not contain every address that resolver.staticHosts names for the host in target',
            'connections.files.reviewAfter is too late: the profile expires before the warning about the review',
        ]];
    }

    /** The warning and the policy must not disagree: a profile whose address is known has the warning exactly if nothing passes. */
    public function testTheWarningAgreesWithThePolicyForKnownAddresses(): void
    {
        $addresses = ['10.23.5.12', '10.99.0.1', '8.8.8.8', '127.0.0.1', '127.0.0.2', '169.254.169.254', '100.100.100.200', '100.100.100.7', '168.63.129.16', '224.0.0.1', '192.0.2.1', 'fd00:1234::5', 'fd00:ec2::254', '2001:db8::1', '2606:4700:4700::1111', '::1'];
        $permitted = [['10.23.5.12/32'], ['10.23.5.0/24', '10.99.0.0/24'], ['100.100.100.0/24', '169.254.169.254/32'], ['8.8.8.0/24', '127.0.0.1/32', '224.0.0.0/24'], ['fd00:1234::/64', 'fd00:ec2::/64', '2606:4700:4700::/64', '::1/128']];
        $results   = [];
        foreach ($addresses as $address) {
            foreach ($permitted as $allowed) {
                foreach ([[], ['10.99.0.0/16', '8.8.8.8/32', 'fd00:1234::/80']] as $denied) {
                    $networks = ['allowedCidrs' => $allowed, 'allowLoopback' => true];
                    $data     = [
                        'deniedCidrs' => $denied,
                        'resolver'    => ['staticHosts' => ['erp.test' => [$address]]],
                        'endpoints'   => ['erp' => $networks + AdapterRuntimeFixture::endpoint()],
                        'connections' => ['files' => $networks + self::CONNECTION],
                    ];
                    $this->fixture = new AdapterRuntimeFixture($data);
                    $refused       = $this->fixture->engine->evaluate(new Request('GET', 'https://erp.test/'), $this->fixture->policy->newContext('erp'))->decision !== 'allow';
                    $connection    = $this->fixture->engine->evaluateConnection($this->fixture->policy->newConnectionContext('files'))->decision !== 'allow';
                    $this->fixture->restore();
                    $warnings = self::review($data);
                    self::assertSame($refused, $warnings['ineffectiveEndpoints'] !== [], json_encode($data, JSON_THROW_ON_ERROR));
                    self::assertSame($connection, $warnings['ineffectiveConnections'] !== [], json_encode($data, JSON_THROW_ON_ERROR));
                    $results[$refused ? 'refused' : 'allowed'] = $results[$connection ? 'connection refused' : 'connection allowed'] = true;
                }
            }
        }
        self::assertCount(4, $results);
    }

    /**
     * @param array<string,mixed> $policy
     *
     * @return array<string,mixed>
     */
    private static function review(array $policy, string $now = '2026-10-09T12:00:00Z'): array
    {
        return (new PolicyReview(GuardConfig::fromArray($policy), new AddressClassifier(), new DateTimeImmutable($now)))->warnings();
    }
}
