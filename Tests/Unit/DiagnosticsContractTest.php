<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit;

use Composer\InstalledVersions;
use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\NullDecisionReporter;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Resolution;
use Netresearch\HttpGuard\ResolverInterface;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticsService;
use Netresearch\NrHttpGuard\Diagnostics\LegacyConfigurationInventory;
use Netresearch\NrHttpGuard\Tests\Fixtures\AdapterRuntimeFixture;
use Netresearch\NrHttpGuard\Tests\Fixtures\KnownStatistics;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Http\Client\GuzzleClientFactory;
use TYPO3\CMS\Core\Information\Typo3Version;

final class DiagnosticsContractTest extends TestCase
{
    /** The exit code of policy-check for each reason, and the decision in enforce mode. */
    private const OUTCOMES = [
        'invalid_target'        => [2, 'deny'],
        'scheme_forbidden'      => [2, 'deny'],
        'authority_mismatch'    => [2, 'deny'],
        'address_forbidden'     => [2, 'deny'],
        'resolution_unverified' => [4, 'unverifiable'],
        'resolution_limit'      => [2, 'deny'],
        'endpoint_mismatch'     => [2, 'deny'],
        'grant_invalid'         => [2, 'deny'],
        'transport_unsupported' => [3, 'unverifiable'],
        'proxy_unsupported'     => [3, 'deny'],
        'option_forbidden'      => [2, 'deny'],
        'redirect_forbidden'    => [2, 'deny'],
        'configuration_invalid' => [3, 'deny'],
    ];

    private ?AdapterRuntimeFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->restore();
    }

    #[DataProvider('modes')]
    public function testDoctorReportsRealVersionsAndExactProtectionScope(
        string $mode,
        int $exit,
        bool $protected,
    ): void {
        $this->fixture = new AdapterRuntimeFixture(['mode' => $mode, 'tls' => ['requireVerification' => true]]);
        $doctor        = $this->fixture->diagnostics->doctor();
        self::assertSame($exit, $doctor->exitCode);
        self::assertSame(
            [
                'eventVersion' => 1,
                'versions'     => [
                    'php'                 => PHP_VERSION,
                    'curl'                => curl_version()['version'],
                    'guzzlehttp/guzzle'   => InstalledVersions::getPrettyVersion('guzzlehttp/guzzle'),
                    'guzzlehttp/promises' => InstalledVersions::getPrettyVersion('guzzlehttp/promises'),
                    'guzzlehttp/psr7'     => InstalledVersions::getPrettyVersion('guzzlehttp/psr7'),
                    'typo3/cms-core'      => (new Typo3Version())->getVersion(),
                ],
                'proxy'    => ['processVariablesPresent' => [], 'serverHttpProxyPresent' => false, 'valuesRedacted' => true],
                'coverage' => [
                    'coreRequestFactoryAfterRegistration' => true,
                    'incomingPsr15'                       => false,
                    'vaultAutomaticallyCovered'           => false,
                    'rawGuzzleAutomaticallyCovered'       => false,
                    'requestHandlerOverrideCovered'       => false,
                    'proxySupported'                      => false,
                    'streamHandlerSupported'              => false,
                    'earlyBootstrapCallsCovered'          => false,
                ],
                'statistics'     => ['enabled' => true, 'tableAvailable' => true],
                'mode'           => $mode,
                'policyRevision' => $this->fixture->config->revision,
                'registryValid'  => true,
                'warnings'       => [
                    'overdueEndpointReviews'           => [],
                    'overdueConnectionReviews'         => [],
                    'tlsVerificationPolicyNotRequired' => false,
                    'expiredEndpoints'                 => [],
                    'expiredConnections'               => [],
                    'expiringEndpoints'                => [],
                    'expiringConnections'              => [],
                    'ineffectiveEndpoints'             => [],
                    'ineffectiveConnections'           => [],
                    'misplacedPolicies'                => [],
                    'refusedHttpSettings'              => [],
                ],
                'protected'  => $protected,
                'reasonCode' => null,
            ],
            $doctor->payload,
        );
    }

    /** @return iterable<string,array{string,int,bool}> */
    public static function modes(): iterable
    {
        yield 'enforce protects' => ['enforce', 0, true];
        yield 'observe is diagnostic' => ['observe', 2, false];
        yield 'disabled delegates' => ['disabled', 2, false];
    }

    #[DataProvider('httpProxyValues')]
    public function testDoctorDistinguishesNeutralAndPresentCoreProxyValues(mixed $proxy, int $exit): void
    {
        $this->fixture = new AdapterRuntimeFixture([], ['proxy' => $proxy]);
        $result        = $this->fixture->diagnostics->doctor();
        self::assertSame($exit, $result->exitCode);
        self::assertSame($exit === 0, $result->payload['protected']);
        self::assertSame($exit === 0 ? null : 'proxy_unsupported', $result->payload['reasonCode']);
        self::assertStringNotContainsString(
            'synthetic-proxy-private',
            json_encode($result->payload, JSON_THROW_ON_ERROR),
        );
    }

    /** @return iterable<string,array{mixed,int}> */
    public static function httpProxyValues(): iterable
    {
        yield 'absent null' => [null, 0];
        yield 'empty string' => ['', 0];
        yield 'false, which Guzzle 8 or HTTP Guard refuses for every request' => [false, 3];
        yield 'empty map' => [[], 0];
        yield 'zero is not false' => [0, 3];
        yield 'true' => [true, 3];
        yield 'configured url' => ['http://synthetic-proxy-private.invalid', 3];
    }

    public function testServerProxyPresenceIsReportedWithoutTreatingAnIncomingHeaderAsProcessProxy(): void
    {
        // The empty setting of the Core keeps Guzzle from using the variable, which it trusts on the command line.
        $this->fixture         = new AdapterRuntimeFixture([], ['proxy' => null]);
        $_SERVER['HTTP_PROXY'] = 'incoming-secret-header';
        $result                = $this->fixture->diagnostics->doctor();
        self::assertSame(0, $result->exitCode);
        self::assertSame([], $result->payload['proxy']['processVariablesPresent']);
        self::assertTrue($result->payload['proxy']['serverHttpProxyPresent']);
        self::assertTrue($result->payload['proxy']['valuesRedacted']);
        self::assertStringNotContainsString(
            'incoming-secret-header',
            json_encode($result->payload, JSON_THROW_ON_ERROR),
        );
    }

    public function testMissingRegisteredMiddlewareProducesConfigurationFailure(): void
    {
        $this->fixture = new AdapterRuntimeFixture(register: false);
        $result        = $this->fixture->diagnostics->doctor();
        self::assertSame(3, $result->exitCode);
        self::assertFalse($result->payload['registryValid']);
        self::assertFalse($result->payload['protected']);
        self::assertSame('configuration_invalid', $result->payload['reasonCode']);
        self::assertSame([], $result->payload['problems'], 'The policy itself is valid.');
        self::assertStringStartsWith("\$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler'] does not contain the handlers of HTTP Guard.", $result->payload['message']);
    }

    public function testAllProblemsOfAnInvalidPolicyAreListedWithoutTheirValues(): void
    {
        $this->fixture                                          = new AdapterRuntimeFixture();
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
            'mode'      => 'private-mode',
            'tls'       => ['requireVerification' => 'private-verification'],
            'logging'   => ['hostMode' => 'private-host-mode'],
            'endpoints' => ['erp' => ['origin' => 'https://private-host.invalid/path'] + AdapterRuntimeFixture::endpoint()],
        ];
        $diagnostics = new DiagnosticsService(
            new ConfigurationLoader(),
            $this->fixture->boot,
            new LegacyConfigurationInventory(),
            fn () => $this->fixture->middleware,
            fn () => $this->fixture->engine,
            fn () => $this->fixture->policy,
            $this->fixture->clock,
            new GuzzleClientFactory(),
            static fn (): KnownStatistics => new KnownStatistics(),
            AdapterRuntimeFixture::currentContainer(),
        );
        foreach ([$diagnostics->configCheck(), $diagnostics->doctor(), $diagnostics->policyCheck('https://api.example/', null, true)] as $result) {
            self::assertSame(3, $result->exitCode);
            self::assertSame('configuration_invalid', $result->payload['reasonCode']);
            self::assertStringContainsString('further problems: 1, all of them are listed by the command http-guard:config-check', $result->payload['message']);
            self::assertSame(
                ['mode', 'endpoints.erp.origin', 'tls.requireVerification', 'logging.hostMode'],
                array_map(static fn (string $problem): string => explode(' ', $problem)[0], $result->payload['problems']),
            );
            self::assertStringNotContainsString('private-', json_encode($result->payload, JSON_THROW_ON_ERROR));
        }
    }

    public function testOnlyAnInvalidConfigurationHasProblems(): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        foreach (['no failure', 'transport_unsupported'] as $reason) {
            if ($reason !== 'no failure') {
                $this->fixture->boot->recordAndBlock($reason);
            }
            foreach ([$this->fixture->diagnostics->configCheck(), $this->fixture->diagnostics->doctor(), $this->fixture->diagnostics->legacyReport()] as $result) {
                self::assertArrayNotHasKey('problems', $result->payload);
                self::assertArrayNotHasKey('message', $result->payload);
            }
        }
    }

    public function testConfigCheckKeepsTodayReviewBoundaryAndTlsWarning(): void
    {
        $this->fixture = new AdapterRuntimeFixture(
            [
                'tls'       => ['requireVerification' => false],
                'endpoints' => [
                    'past'        => AdapterRuntimeFixture::endpoint('2026-10-08'),
                    'today'       => AdapterRuntimeFixture::endpoint('2026-10-09'),
                    'future'      => AdapterRuntimeFixture::endpoint('2026-10-10'),
                    'unscheduled' => AdapterRuntimeFixture::endpoint(),
                ],
                'connections' => array_map(
                    static fn (?string $review): array => ['target' => 'tls://erp.test:636', 'allowedCidrs' => ['10.23.5.12/32'], 'purpose' => 'Synthetic fixture', 'owner' => 'Test maintainers', 'reviewAfter' => $review],
                    ['past-connection' => '2026-10-08', 'today-connection' => '2026-10-09', 'future-connection' => '2026-10-10', 'unscheduled-connection' => null],
                ),
            ],
        );
        $result = $this->fixture->diagnostics->configCheck();
        self::assertSame(0, $result->exitCode);
        self::assertSame(
            [
                'schemaVersion'      => 1,
                'mode'               => 'enforce',
                'policySource'       => 'EXTCONF.nr_http_guard',
                'policyRevision'     => $this->fixture->config->revision,
                'hostKeyFingerprint' => null,
                'endpointCount'      => 4,
                'connectionCount'    => 4,
                'warnings'           => [
                    'overdueEndpointReviews'           => ['past'],
                    'overdueConnectionReviews'         => ['past-connection'],
                    'tlsVerificationPolicyNotRequired' => true,
                    'expiredEndpoints'                 => [],
                    'expiredConnections'               => [],
                    'expiringEndpoints'                => [],
                    'expiringConnections'              => [],
                    'ineffectiveEndpoints'             => [],
                    'ineffectiveConnections'           => [],
                    'misplacedPolicies'                => [],
                ],
                'httpSent' => false,
            ],
            $result->payload,
        );
    }

    #[DataProvider('policyCases')]
    public function testPolicyCheckUsesRealOfflineRegistryAndMapsDiagnosticExitCodes(
        string $url,
        ?string $endpoint,
        int $exit,
        string $decision,
        ?string $reason,
        ?string $profile,
    ): void {
        $this->fixture = new AdapterRuntimeFixture(['endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]]);
        $result        = $this->fixture->diagnostics->policyCheck($url, $endpoint, true);
        self::assertSame($exit, $result->exitCode);
        self::assertSame($decision, $result->payload['decision']);
        self::assertSame($reason, $result->payload['reasonCode']);
        self::assertFalse($result->payload['httpSent']);
        self::assertTrue($result->payload['diagnosticOnly']);
        self::assertSame($profile, $result->payload['profileId']);
        self::assertSame('enforce', $result->payload['mode']);
        self::assertSame($this->fixture->config->revision, $result->payload['policyRevision']);
        self::assertStringNotContainsString(
            'synthetic-private-query',
            json_encode($result->payload, JSON_THROW_ON_ERROR),
        );
        self::assertSame(0, $this->fixture->dnsQueries);
    }

    /** @return iterable<string,array{string,?string,int,string,?string,?string}> */
    public static function policyCases(): iterable
    {
        yield 'public literal allowed' => ['https://8.8.8.8/?synthetic-private-query', null, 0, 'allow', null, null];
        yield 'private literal denied' => ['https://127.0.0.1/', null, 2, 'deny', 'address_forbidden', null];
        yield 'mapped public without DNS' => ['https://api.example/', null, 0, 'allow', null, null];
        yield 'mapped public with an anchor' => ['https://api.example/page#prices', null, 0, 'allow', null, null];
        yield 'unmapped name no DNS' => ['https://never-resolve.invalid/', null, 4, 'unverifiable', 'resolution_unverified', null];
        yield 'configured endpoint allows private address' => ['https://erp.test/', 'erp', 0, 'allow', null, 'erp'];
        yield 'configured endpoint origin mismatch' => ['https://api.example/', 'erp', 2, 'deny', 'endpoint_mismatch', 'erp'];
        yield 'unknown endpoint cannot grant' => ['https://erp.test/', 'missing', 2, 'deny', 'grant_invalid', null];
    }

    #[DataProvider('refusals')]
    public function testEveryRefusalHasTheDecisionOfItsMode(string $mode, string $url, ?string $endpoint, int $exit, string $decision, string $reason): void
    {
        $this->fixture = new AdapterRuntimeFixture(['mode' => $mode, 'endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]]);
        $result        = $this->fixture->diagnostics->policyCheck($url, $endpoint, true);
        self::assertSame($exit, $result->exitCode);
        self::assertSame(
            [
                'mode'           => $mode,
                'decision'       => $decision,
                'reasonCode'     => $reason,
                'profileId'      => $endpoint === 'erp' ? 'erp' : null,
                'policyRevision' => $this->fixture->config->revision,
                'httpSent'       => false,
                'diagnosticOnly' => true,
            ],
            $result->payload,
        );
        self::assertSame(0, $this->fixture->dnsQueries);
    }

    #[DataProvider('expiredProfiles')]
    public function testAnExpiredProfileIsNamedAndNobodyLooksUpTheHost(string $mode, string $url, bool $noDns, string $decision): void
    {
        $this->fixture = new AdapterRuntimeFixture(['mode' => $mode, 'endpoints' => ['erp' => ['expiresAt' => '2026-10-09T12:00:00Z'] + AdapterRuntimeFixture::endpoint()]]);
        $result        = $this->fixture->diagnostics->policyCheck($url, 'erp', $noDns);
        self::assertSame(2, $result->exitCode);
        self::assertSame(
            [$decision, 'grant_invalid', 'erp', 'The endpoint profile erp has expired.'],
            [$result->payload['decision'], $result->payload['reasonCode'], $result->payload['profileId'], $result->payload['message']],
        );
        self::assertSame(0, $this->fixture->dnsQueries);
    }

    /** @return iterable<string,array{string,string,bool,string}> */
    public static function expiredProfiles(): iterable
    {
        foreach (['enforce' => 'deny', 'observe' => 'would_deny', 'disabled' => 'deny'] as $mode => $decision) {
            foreach (['the host of the profile' => 'https://erp.test/', 'a name for DNS' => 'https://never-resolve.invalid/', 'an address' => 'https://8.8.8.8/'] as $case => $url) {
                yield $case . ' in mode ' . $mode => [$mode, $url, false, $decision];
                yield $case . ' without DNS in mode ' . $mode => [$mode, $url, true, $decision];
            }
        }
    }

    /** @return iterable<string,array{string,string,?string,int,string,string}> */
    public static function refusals(): iterable
    {
        foreach (['enforce' => 'deny', 'observe' => 'would_deny', 'disabled' => 'deny'] as $mode => $decision) {
            // Refused before the policy is asked.
            yield 'backslash in mode ' . $mode => [$mode, 'https://8.8.8.8\\path', 'erp', 2, $decision, 'invalid_target'];
            yield 'credentials in mode ' . $mode => [$mode, 'https://user:secret@8.8.8.8/', null, 2, $decision, 'invalid_target'];
            yield 'scheme in mode ' . $mode => [$mode, 'ftp://8.8.8.8/', 'erp', 2, $decision, 'scheme_forbidden'];
            yield 'name without DNS in mode ' . $mode => [$mode, 'https://never-resolve.invalid/', 'erp', 4, 'unverifiable', 'resolution_unverified'];
            // Refused by the policy.
            yield 'address in mode ' . $mode => [$mode, 'https://127.0.0.1/', null, 2, $decision, 'address_forbidden'];
            yield 'origin in mode ' . $mode => [$mode, 'https://api.example/', 'erp', 2, $decision, 'endpoint_mismatch'];
        }
    }

    /** No mode creates a client for such a profile, so nothing would be sent in observe mode either. */
    #[DataProvider('missingProfiles')]
    public function testAMissingProfileIsRefusedInEveryMode(string $mode, string $url, string $endpoint, string $reason, ?string $message): void
    {
        $this->fixture = new AdapterRuntimeFixture(['mode' => $mode, 'endpoints' => ['erp' => AdapterRuntimeFixture::endpoint()]]);
        $result        = $this->fixture->diagnostics->policyCheck($url, $endpoint, true);
        self::assertSame(2, $result->exitCode);
        self::assertSame(
            [
                'mode'           => $mode,
                'decision'       => 'deny',
                'reasonCode'     => $reason,
                'profileId'      => null,
                'policyRevision' => $this->fixture->config->revision,
                'httpSent'       => false,
                'diagnosticOnly' => true,
            ] + ($message === null ? [] : ['message' => $message]),
            $result->payload,
        );
        self::assertSame(0, $this->fixture->dnsQueries);
        $this->expectExceptionMessage('grant_invalid');
        (new GuardedClientFactory($this->fixture->engine, $this->fixture->config, $this->fixture->policy))->forEndpoint($endpoint);
    }

    /** @return iterable<string,array{string,string,string,string,?string}> */
    public static function missingProfiles(): iterable
    {
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            yield 'public address in mode ' . $mode => [$mode, 'https://8.8.8.8/', 'missing', 'grant_invalid', 'The policy has no endpoint profile missing.'];
            yield 'name without DNS in mode ' . $mode => [$mode, 'https://never-resolve.invalid/', 'missing', 'grant_invalid', 'The policy has no endpoint profile missing.'];
            yield 'ID that is none in mode ' . $mode => [$mode, 'https://8.8.8.8/', 'a private value', 'grant_invalid', 'The policy has no endpoint profile with the requested ID.'];
            yield 'invalid target in mode ' . $mode => [$mode, 'https://user:secret@8.8.8.8/', 'missing', 'invalid_target', null];
        }
    }

    #[DataProvider('bootFailures')]
    public function testBootFailureKeepsConfigAndLegacyResultsDiagnosticOnly(string $reason, int $exit): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        $this->fixture->boot->recordAndBlock($reason);
        $result = $this->fixture->diagnostics->configCheck();
        self::assertSame($exit, $result->exitCode);
        self::assertSame(
            ['decision' => 'deny', 'reasonCode' => $reason, 'httpSent' => false, 'diagnosticOnly' => true]
                + ($reason === 'configuration_invalid' ? ['problems' => []] : []),
            $result->payload,
        );
        $legacy = $this->fixture->diagnostics->legacyReport();
        self::assertSame(3, $legacy->exitCode);
        self::assertSame($reason, $legacy->payload['reasonCode']);
        self::assertFalse($legacy->payload['httpSent']);
        self::assertFalse($legacy->payload['policyChanged']);
        self::assertSame(0, $legacy->payload['automaticGrantsCreated']);
    }

    /** @return iterable<string,array{string,int}> */
    public static function bootFailures(): iterable
    {
        yield 'configuration' => ['configuration_invalid', 3];
        yield 'unsupported transport' => ['transport_unsupported', 3];
        yield 'unsupported proxy' => ['proxy_unsupported', 3];
        yield 'unverified DNS' => ['resolution_unverified', 4];
        yield 'target denied' => ['address_forbidden', 2];
    }

    public function testDefaultPolicyCheckMayResolveButTheInjectedIoBoundaryRemainsOffline(): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        $result        = $this->fixture->diagnostics->policyCheck('https://never-resolve.invalid/');
        self::assertSame(1, $this->fixture->dnsQueries);
        self::assertSame(4, $result->exitCode);
        self::assertSame('unverifiable', $result->payload['decision']);
        self::assertSame('resolution_unverified', $result->payload['reasonCode']);
        self::assertArrayHasKey('profileId', $result->payload);
        self::assertNull($result->payload['profileId']);
        self::assertFalse($result->payload['httpSent']);
    }

    #[DataProvider('decisionFailures')]
    public function testEngineDecisionReasonsRetainOperationalExitMapping(
        string $reason,
        int $exit,
        string $decision,
    ): void {
        $this->fixture = new AdapterRuntimeFixture();
        $resolver      = new class ($reason) implements ResolverInterface {
            public function __construct(private readonly string $reason) {}

            public function resolve(string $canonicalHost): Resolution
            {
                throw new PolicyException($this->reason);
            }
        };
        $engine = $this->fixture->library->engine(
            $resolver,
            $this->fixture->policy,
            $this->fixture->clock,
            new NullDecisionReporter(),
        );
        $diagnostics = new DiagnosticsService(
            $this->fixture->loader,
            $this->fixture->boot,
            new LegacyConfigurationInventory(),
            fn () => $this->fixture->middleware,
            static fn () => $engine,
            fn () => $this->fixture->policy,
            $this->fixture->clock,
            new GuzzleClientFactory(),
            static fn (): KnownStatistics => new KnownStatistics(),
            AdapterRuntimeFixture::currentContainer(),
        );
        $result = $diagnostics->policyCheck('https://api.example/', null, true);
        self::assertSame($exit, $result->exitCode);
        self::assertSame($reason, $result->payload['reasonCode']);
        self::assertSame($decision, $result->payload['decision']);
        self::assertNull($result->payload['profileId']);
        self::assertFalse($result->payload['httpSent']);
        self::assertTrue($result->payload['diagnosticOnly']);
    }

    /** TYPO3 applies this setting to every request, so an address of the other family permits nothing. */
    public function testPolicyCheckAppliesTheAddressFamilyOfTheHttpSettings(): void
    {
        foreach ([[null, 0, 'allow', null], ['v4', 0, 'allow', null], ['v6', 4, 'unverifiable', 'resolution_unverified']] as [$family, $exit, $decision, $reason]) {
            $this->fixture?->restore();
            $this->fixture = new AdapterRuntimeFixture([], $family === null ? [] : ['force_ip_resolve' => $family]);
            $result        = $this->fixture->diagnostics->policyCheck('https://api.example/', null, true);
            self::assertSame([$exit, $decision, $reason], [$result->exitCode, $result->payload['decision'], $result->payload['reasonCode']]);
        }
        $this->expectExceptionMessage('resolution_unverified');
        $this->fixture->guarded->request('https://api.example/');
    }

    /** Damaged rules for addresses only show when the policy is asked. That is an error of the installation and no refusal. */
    public function testPolicyCheckNamesTheCauseWhenItCannotAskThePolicy(): void
    {
        $this->fixture = new AdapterRuntimeFixture();
        $diagnostics   = new DiagnosticsService(
            $this->fixture->loader,
            $this->fixture->boot,
            new LegacyConfigurationInventory(),
            fn () => $this->fixture->middleware,
            static fn () => throw new PolicyException('configuration_invalid', AddressClassifier::RULES_DAMAGED),
            fn () => $this->fixture->policy,
            $this->fixture->clock,
            new GuzzleClientFactory(),
            static fn (): KnownStatistics => new KnownStatistics(),
            AdapterRuntimeFixture::currentContainer(),
        );
        $result = $diagnostics->policyCheck('https://api.example/');
        self::assertSame(3, $result->exitCode);
        self::assertSame(
            [
                'decision'       => 'deny',
                'reasonCode'     => 'configuration_invalid',
                'httpSent'       => false,
                'diagnosticOnly' => true,
                'message'        => AddressClassifier::RULES_DAMAGED,
                'problems'       => [],
            ],
            $result->payload,
        );
    }

    /** @return iterable<string,array{string,int,string}> */
    public static function decisionFailures(): iterable
    {
        foreach (self::OUTCOMES as $reason => [$exit, $decision]) {
            yield $reason => [$reason, $exit, $decision];
        }
    }

    /** Whoever adds a reason has to decide what a script and an administrator learn from it. */
    public function testEveryReasonHasADecisionAndAnExitCode(): void
    {
        self::assertSame(PolicyException::REASONS, array_keys(self::OUTCOMES));
    }

    #[DataProvider('legacyShapes')]
    public function testLegacyReportInventoriesCountsAndMissingAuthorityWithoutChanges(
        mixed $allowed,
        int $flat,
        int $contexts,
        int $hosts,
        int $invalid,
    ): void {
        $this->fixture = new AdapterRuntimeFixture([], ['allowed_hosts' => $allowed]);
        $before        = $GLOBALS['TYPO3_CONF_VARS'];
        $result        = $this->fixture->diagnostics->legacyReport();
        self::assertSame(0, $result->exitCode);
        self::assertSame(
            [
                'automaticGrantsCreated' => 0,
                'sources'                => [
                    ['location' => 'HTTP.allowed_hosts', 'semantics' => 'flat Vault legacy entries', 'entries' => $flat],
                    [
                        'location'  => 'HTTP.allowed_hosts[context]',
                        'semantics' => 'Core context lists',
                        'contexts'  => $contexts,
                        'entries'   => $hosts,
                    ],
                ],
                'invalidEntries'         => $invalid,
                'requiredEndpointFields' => ['origin', 'allowedCidrs', 'methods', 'purpose', 'owner'],
                'missingLegacyFields'    => ['scheme', 'port', 'addressRanges', 'methods', 'purpose', 'owner'],
                'policyChanged'          => false,
                'httpSent'               => false,
                'reasonCode'             => null,
            ],
            $result->payload,
        );
        self::assertSame($before, $GLOBALS['TYPO3_CONF_VARS']);
    }

    /** @return iterable<string,array{mixed,int,int,int,int}> */
    public static function legacyShapes(): iterable
    {
        yield 'mixed flat and contextual inventory' => [
            [
                'flat-one',
                'flat-two',
                'good'  => ['nested-one', 'nested-two'],
                'mixed' => ['nested-three', false],
                null,
                7,
            ],
            2,
            2,
            3,
            3,
        ];
        yield 'null is absent' => [null, 0, 0, 0, 0];
        yield 'invalid scalar' => ['not-a-list', 0, 0, 0, 1];
        yield 'empty context' => [['context' => []], 0, 1, 0, 0];
    }

    #[TestWith(['enforce'])]
    #[TestWith(['observe'])]
    #[TestWith(['disabled'])]
    public function testProcessProxyPresenceIsReportedWithItsValueRedacted(string $mode): void
    {
        $this->fixture = new AdapterRuntimeFixture(['mode' => $mode]);
        $name          = 'HTTPS_PROXY';
        try {
            putenv($name . '=http://private-process-value.invalid');
            $result = $this->fixture->diagnostics->doctor();
            self::assertSame(3, $result->exitCode);
            self::assertSame('proxy_unsupported', $result->payload['reasonCode']);
            self::assertFalse($result->payload['protected']);
            self::assertSame([$name], $result->payload['proxy']['processVariablesPresent']);
            self::assertNull($result->payload['warnings']['refusedHttpSettings']);
            self::assertStringContainsString($name, $result->payload['message']);
            self::assertStringNotContainsString(
                'private-process-value',
                json_encode($result->payload, JSON_THROW_ON_ERROR),
            );
        } finally {
            putenv($name);
        }
    }

    public function testDiagnosticBlockingPreservesOtherGlobalAndHttpConfiguration(): void
    {
        $this->fixture = new AdapterRuntimeFixture([], ['custom-http-option' => ['keep' => true]]);
        $before        = $GLOBALS['TYPO3_CONF_VARS'];
        $this->fixture->boot->recordAndBlock('configuration_invalid');
        self::assertSame('configuration_invalid', $this->fixture->boot->failureReason);
        self::assertSame($before['EXTCONF'], $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']);
        self::assertSame($before['SYS'], $GLOBALS['TYPO3_CONF_VARS']['SYS']);
        self::assertSame($before['LOG'], $GLOBALS['TYPO3_CONF_VARS']['LOG']);
        $afterHttp = $GLOBALS['TYPO3_CONF_VARS']['HTTP'];
        unset($before['HTTP']['handler'], $afterHttp['handler']);
        self::assertSame($before['HTTP'], $afterHttp);
    }
}
