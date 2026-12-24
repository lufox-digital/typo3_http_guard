<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\ConnectionPolicyContext;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Resolution;
use Netresearch\HttpGuard\ResolverInterface;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\ConnectionHarness;
use Netresearch\HttpGuard\Tests\Unit\Connection\Fixtures\HostKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConnectionPolicyTest extends TestCase
{
    /** @var list<ConnectionHarness> */
    private array $harnesses = [];

    /** @var array<string,string> */
    private array $environment = [];

    private string|false $noProxy = false;

    protected function setUp(): void
    {
        // Every harness takes the proxy variables away; each test has to leave them as they were.
        $this->noProxy = getenv('no_proxy');
        putenv('no_proxy=before.example');
        $this->environment = getenv();
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->harnesses) as $harness) {
            $harness->restore();
        }
        $this->harnesses = [];
        $left            = getenv();
        putenv($this->noProxy === false ? 'no_proxy' : 'no_proxy=' . $this->noProxy);
        // A restored variable moves to the end of the environment.
        ksort($this->environment);
        ksort($left);
        self::assertSame($this->environment, $left);
    }

    private function owned(ConnectionHarness $harness): ConnectionHarness
    {
        return $this->harnesses[] = $harness;
    }

    /**
     * @param array<string,list<string>> $hosts
     * @param array<string,mixed>        $profile
     * @param array<string,mixed>        $extra
     */
    private function harness(array $hosts = [], array $profile = [], array $extra = []): ConnectionHarness
    {
        return $this->owned(new ConnectionHarness(array_replace_recursive(
            [
                'resolver'    => ['staticHosts' => $hosts],
                'connections' => [
                    'erp-files' => array_replace(
                        [
                            'target'       => 'ftps://files.erp.test',
                            'allowedCidrs' => ['10.23.5.0/24'],
                            'purpose'      => 'ERP export',
                            'owner'        => 'Integration team',
                        ],
                        $profile,
                    ),
                ],
            ],
            $extra,
        )));
    }

    private static function reason(callable $operation): ?string
    {
        try {
            $operation();
        } catch (PolicyException $error) {
            return $error->reasonCode();
        }

        return null;
    }

    public function testABoundPrivateAddressIsPlannedAndReported(): void
    {
        $harness = $this->harness(['files.erp.test' => ['10.23.5.12', '10.23.5.13']]);
        $context = $harness->registry->newConnectionContext('erp-files');
        $plan    = $harness->engine->planConnection($context);
        self::assertSame(['10.23.5.12', '10.23.5.13'], $plan->addresses);
        self::assertSame('erp-files', $plan->profile->id);
        self::assertSame('ftps://files.erp.test:990', $plan->profile->target());
        self::assertSame($harness->config->revision, $plan->policyRevision);
        $harness->engine->assertCurrentConnection($plan, $context);
        self::assertCount(1, $harness->rows);
        self::assertSame(
            ['enforce', 'allow', null, 'erp-files', 'private_ipv4', 'ftps', 990, 'static', 'files.erp.test'],
            array_map(
                static fn (string $key): mixed => $harness->rows[0][$key],
                ['mode', 'decision', 'reasonCode', 'profileId', 'addressClass', 'scheme', 'port', 'resolverSource', 'host'],
            ),
        );
        self::assertSame(
            [['labels' => ['mode' => 'enforce', 'decision' => 'allow', 'reasonCode' => null, 'profileId' => 'erp-files'], 'count' => 1]],
            $harness->reporter->metrics(),
        );
    }

    /**
     * @param array<string,list<string>> $hosts
     * @param array<string,mixed>        $profile
     * @param array<string,mixed>        $extra
     */
    #[DataProvider('refusals')]
    public function testEveryResolvedAddressMustSatisfyTheProfile(array $hosts, array $profile, array $extra, string $reason): void
    {
        $harness = $this->harness($hosts, $profile, $extra);
        $context = $harness->registry->newConnectionContext('erp-files');
        self::assertSame($reason, self::reason(static fn () => $harness->engine->planConnection($context)));
        self::assertSame([['deny', $reason]], $harness->outcomes());
        self::assertSame('erp-files', $harness->rows[0]['profileId']);
        self::assertSame('ftps', $harness->rows[0]['scheme']);
    }

    public static function refusals(): iterable
    {
        yield 'public address outside the bound network' => [['files.erp.test' => ['8.8.8.8']], [], [], 'endpoint_mismatch'];
        yield 'private address outside the bound network' => [['files.erp.test' => ['10.23.6.12']], [], [], 'endpoint_mismatch'];
        yield 'one of two addresses outside' => [['files.erp.test' => ['10.23.5.12', '10.23.6.12']], [], [], 'endpoint_mismatch'];
        yield 'rebinding to loopback' => [['files.erp.test' => ['127.0.0.1']], [], [], 'address_forbidden'];
        yield 'rebinding to the metadata address' => [['files.erp.test' => ['169.254.169.254']], [], [], 'address_forbidden'];
        yield 'metadata address even when listed' => [['files.erp.test' => ['169.254.169.254']], ['allowedCidrs' => ['169.254.169.0/24']], [], 'address_forbidden'];
        yield 'operator deny wins over the profile' => [['files.erp.test' => ['10.23.5.12']], [], ['deniedCidrs' => ['10.23.5.12/32']], 'address_forbidden'];
        yield 'literal target outside its own network' => [[], ['target' => 'ftps://10.23.6.12'], [], 'endpoint_mismatch'];
    }

    public function testAnUnresolvableBoundHostIsUnverifiedAndNeverDialled(): void
    {
        $harness = $this->harness();
        $context = $harness->registry->newConnectionContext('erp-files');
        self::assertSame('resolution_unverified', self::reason(static fn () => $harness->engine->planConnection($context)));
        self::assertSame([['deny', 'resolution_unverified']], $harness->outcomes());
        $decision = $harness->engine->evaluateConnection($context);
        self::assertSame(['enforce', 'unverifiable', 'resolution_unverified', 'erp-files'], [$decision->mode, $decision->decision, $decision->reasonCode, $decision->profileId]);
    }

    /** @param list<mixed> $addresses */
    #[DataProvider('resolverAnswers')]
    public function testAResolverAnswerTheKernelCannotVerifyIsRefused(array $addresses, string $reason): void
    {
        $resolver = new class ($addresses) implements ResolverInterface {
            /** @param list<mixed> $addresses */
            public function __construct(private readonly array $addresses) {}

            public function resolve(string $canonicalHost): Resolution
            {
                // The test hands over answers a broken resolver could return.
                return new Resolution($this->addresses, 'dns', null, 'stub');
            }
        };
        $harness = $this->owned(new ConnectionHarness(
            [
                'resolver'    => ['maxAddresses' => 2],
                'connections' => ['erp-files' => ['target' => 'ftps://files.erp.test', 'allowedCidrs' => ['10.23.5.0/24'], 'purpose' => 'ERP export', 'owner' => 'Integration team']],
            ],
            $resolver,
        ));
        $context = $harness->registry->newConnectionContext('erp-files');
        self::assertSame($reason, self::reason(static fn () => $harness->engine->planConnection($context)));
        self::assertSame([['deny', $reason]], $harness->outcomes());
    }

    public static function resolverAnswers(): iterable
    {
        yield 'more addresses than the configured limit' => [['10.23.5.12', '10.23.5.13', '10.23.5.14'], 'resolution_limit'];
        yield 'no address' => [[], 'resolution_unverified'];
        yield 'a value that is not an address' => [['files.erp.test'], 'resolution_unverified'];
        yield 'a value that is not a string' => [[167773452], 'resolution_unverified'];
    }

    public function testALiteralTargetNeedsNoResolutionAndALoopbackTargetNeedsTheSwitch(): void
    {
        $harness = $this->harness([], ['target' => 'tcp://127.0.0.1:6379', 'allowedCidrs' => ['127.0.0.1/32'], 'allowLoopback' => true]);
        $plan    = $harness->engine->planConnection($harness->registry->newConnectionContext('erp-files'));
        self::assertSame(['127.0.0.1'], $plan->addresses);
        self::assertSame('literal', $harness->rows[0]['resolverSource']);
        self::assertSame('loopback', $harness->rows[0]['addressClass']);
        self::assertSame('tcp', $harness->rows[0]['scheme']);
        self::assertSame('127.0.0.1', $plan->profile->literalIp());
    }

    public function testOnlyAConfiguredConnectionProfileYieldsAContext(): void
    {
        $harness = $this->harness(['files.erp.test' => ['10.23.5.12']], [], [
            'endpoints' => [
                'erp-api' => [
                    'origin'       => 'https://files.erp.test',
                    'allowedCidrs' => ['10.23.5.0/24'],
                    'methods'      => ['GET'],
                    'purpose'      => 'ERP API',
                    'owner'        => 'Integration team',
                ],
            ],
        ]);
        foreach (['unknown', 'erp-api', '', 'ERP-FILES'] as $identifier) {
            self::assertSame('grant_invalid', self::reason(static fn () => $harness->registry->newConnectionContext($identifier)), $identifier);
        }
        // A connection profile is not an HTTP endpoint profile either.
        self::assertSame('grant_invalid', self::reason(static fn () => $harness->registry->newContext('erp-files')));
        // The HTTP planner still refuses every scheme that is not HTTP, with or without a profile.
        $http = $harness->registry->newContext('erp-api');
        self::assertSame('scheme_forbidden', self::reason(static fn () => $harness->engine->plan(new Request('GET', 'ftps://files.erp.test:990/'), $http)));
        self::assertSame('scheme_forbidden', self::reason(static fn () => $harness->engine->plan(new Request('GET', 'ftp://files.erp.test/'), $harness->registry->newContext())));
    }

    public function testAContextIsBoundToItsRegistryItsGrantAndItsPlan(): void
    {
        $harness = $this->harness(['files.erp.test' => ['10.23.5.12']]);
        $context = $harness->registry->newConnectionContext('erp-files');
        $other   = $harness->registry->newConnectionContext('erp-files');
        $plan    = $harness->engine->planConnection($context);
        self::assertSame('grant_invalid', self::reason(static fn () => $harness->engine->assertCurrentConnection($plan, $other)));
        $forged = new ConnectionPolicyContext($context->mode, $context->policyRevision, $context->clientScope, $other->connectionGrant);
        self::assertSame('grant_invalid', self::reason(static fn () => $harness->engine->planConnection($forged)));
        self::assertSame('grant_invalid', self::reason(static fn () => $harness->registry->validateConnectionContext($forged)));
        self::assertNull($harness->registry->issuedConnectionProfile($forged));
        $stale = new ConnectionPolicyContext('observe', $context->policyRevision, $context->clientScope, $context->connectionGrant);
        self::assertSame('grant_invalid', self::reason(static fn () => $harness->engine->planConnection($stale)));
        // A second registry with the identical configuration and revision issues its own grants.
        $foreign = $this->owned(new ConnectionHarness([
            'resolver'    => ['staticHosts' => ['files.erp.test' => ['10.23.5.12']]],
            'connections' => ['erp-files' => ['target' => 'ftps://files.erp.test', 'allowedCidrs' => ['10.23.5.0/24'], 'purpose' => 'ERP export', 'owner' => 'Integration team']],
        ]));
        $foreignGrant = $foreign->registry->newConnectionContext('erp-files');
        self::assertSame($harness->config->revision, $foreign->config->revision);
        self::assertSame('grant_invalid', self::reason(static fn () => $harness->engine->planConnection($foreignGrant)));
        self::assertSame('grant_invalid', self::reason(static fn () => $harness->engine->assertCurrentConnection($plan, $foreignGrant)));
        $harness->engine->assertCurrentConnection($plan, $context);
    }

    public function testAnExpiredProfileStopsNewPlansAndPlansAlreadyIssued(): void
    {
        $harness = $this->harness(['files.erp.test' => ['10.23.5.12']], ['expiresAt' => '2026-10-09T12:00:10Z']);
        $context = $harness->registry->newConnectionContext('erp-files');
        $plan    = $harness->engine->planConnection($context);
        $harness->engine->assertCurrentConnection($plan, $context);
        $harness->now = new DateTimeImmutable('2026-10-09T12:00:10Z');
        self::assertSame('grant_invalid', self::reason(static fn () => $harness->engine->assertCurrentConnection($plan, $context)));
        self::assertSame('grant_invalid', self::reason(static fn () => $harness->engine->planConnection($context)));
        self::assertSame([['allow', null], ['deny', 'grant_invalid']], $harness->outcomes());
        // The profile stays visible in the report although its grant is no longer valid.
        self::assertSame('erp-files', $harness->rows[1]['profileId']);
        self::assertSame('grant_invalid', $harness->engine->evaluateConnection($context)->reasonCode);
    }

    public function testAnEvaluationNamesTheAddressesAPlanWouldPin(): void
    {
        $harness  = $this->harness(['files.erp.test' => ['10.23.5.13', '10.23.5.12']]);
        $approved = ['stale'];
        $decision = $harness->engine->evaluateConnection($harness->registry->newConnectionContext('erp-files'), $approved);
        self::assertSame(['allow', ['10.23.5.12', '10.23.5.13']], [$decision->decision, $approved]);
        // A refusal names none.
        $refused  = $this->harness(['files.erp.test' => ['10.23.5.12', '10.99.0.1']]);
        $approved = ['stale'];
        $decision = $refused->engine->evaluateConnection($refused->registry->newConnectionContext('erp-files'), $approved);
        self::assertSame(['deny', []], [$decision->decision, $approved]);
        self::assertSame([['allow', null], ['deny', 'endpoint_mismatch']], [...$harness->outcomes(), ...$refused->outcomes()]);
    }

    public function testObservingModeReportsWhatEnforcingModeWouldRefuse(): void
    {
        $harness  = $this->harness(['files.erp.test' => ['8.8.8.8']], [], ['mode' => 'observe']);
        $context  = $harness->registry->newConnectionContext('erp-files');
        $decision = $harness->engine->evaluateConnection($context);
        self::assertSame(['observe', 'would_deny', 'endpoint_mismatch', 'erp-files'], [$decision->mode, $decision->decision, $decision->reasonCode, $decision->profileId]);
        self::assertSame([['would_deny', 'endpoint_mismatch']], $harness->outcomes());
        self::assertSame('ordinary_global_unicast', $harness->rows[0]['addressClass']);
    }

    public function testAReporterThatFailsChangesNoConnectionDecision(): void
    {
        $reporter = new class implements DecisionReporterInterface {
            public int $calls = 0;

            public function report(DecisionEvent $event): void
            {
                ++$this->calls;

                throw new RuntimeException('The log backend is down');
            }
        };
        $configuration = [
            'resolver'    => ['staticHosts' => ['files.erp.test' => ['10.23.5.12'], 'other.erp.test' => ['10.99.0.1']]],
            'connections' => [
                'erp-files' => ['target' => 'ftps://files.erp.test', 'allowedCidrs' => ['10.23.5.0/24'], 'purpose' => 'ERP export', 'owner' => 'Integration team'],
                'erp-other' => ['target' => 'ftps://other.erp.test', 'allowedCidrs' => ['10.23.5.0/24'], 'purpose' => 'ERP export', 'owner' => 'Integration team'],
            ],
        ];
        $enforcing = $this->owned(new ConnectionHarness($configuration, null, $reporter));
        $plan      = $enforcing->engine->planConnection($enforcing->registry->newConnectionContext('erp-files'));
        self::assertSame(['10.23.5.12'], $plan->addresses);
        // A refusal keeps its own reason; the failure of the reporter does not replace it.
        self::assertSame('endpoint_mismatch', self::reason(static fn () => $enforcing->engine->planConnection($enforcing->registry->newConnectionContext('erp-other'))));
        $observing = $this->owned(new ConnectionHarness(['mode' => 'observe'] + $configuration, null, $reporter));
        $decision  = $observing->engine->evaluateConnection($observing->registry->newConnectionContext('erp-other'));
        self::assertSame(['would_deny', 'endpoint_mismatch'], [$decision->decision, $decision->reasonCode]);
        $observing->engine->reportConnectionDiagnostic($observing->registry->newConnectionContext('erp-files'), 'unverifiable', 'proxy_unsupported');
        self::assertSame(4, $reporter->calls);
    }

    public function testTheReporterLogsANonHttpSchemeOnlyForTheMatchingConnectionProfile(): void
    {
        $harness = $this->harness(['files.erp.test' => ['10.23.5.12']], ['target' => 'ssh://files.erp.test', 'hostPublicKeys' => [HostKeys::ed25519()]], [
            'endpoints' => [
                'erp-api' => [
                    'origin'       => 'https://files.erp.test',
                    'allowedCidrs' => ['10.23.5.0/24'],
                    'methods'      => ['GET'],
                    'purpose'      => 'ERP API',
                    'owner'        => 'Integration team',
                ],
            ],
        ]);
        $event = static fn (?string $profile, ?string $scheme): DecisionEvent => new DecisionEvent(
            1,
            '2026-10-09T12:00:00.000+00:00',
            'enforce',
            'deny',
            'address_forbidden',
            $profile,
            $harness->config->revision,
            'private',
            $scheme,
            22,
            'static',
            str_repeat('a', 24),
            'files.erp.test',
        );
        foreach ([
            ['erp-files', 'ssh', 'erp-files', 'ssh'],
            ['erp-files', 'sftp', 'erp-files', null],
            ['erp-files', 'ftp', 'erp-files', null],
            ['erp-files', 'https', 'erp-files', 'https'],
            ['erp-api', 'ssh', 'erp-api', null],
            ['erp-api', 'https', 'erp-api', 'https'],
            ['unknown', 'ssh', null, null],
            [null, 'ssh', null, null],
            [null, "ssh\nforged", null, null],
        ] as [$profile, $scheme, $loggedProfile, $loggedScheme]) {
            $harness->rows = [];
            $harness->reporter->report($event($profile, $scheme));
            self::assertSame([$loggedProfile, $loggedScheme], [$harness->rows[0]['profileId'], $harness->rows[0]['scheme']], json_encode([$profile, $scheme], JSON_THROW_ON_ERROR));
        }
    }
}
