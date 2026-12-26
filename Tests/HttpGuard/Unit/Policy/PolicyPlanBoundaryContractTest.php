<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\{AddressClassifier, ClockInterface, DecisionEvent, DecisionReporterInterface, GuardConfig, PolicyEngine, PolicyException, PolicyRegistry, Resolution, ResolverInterface, TargetNormalizer};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PolicyBoundaryClock implements ClockInterface
{
    public int $seconds = 0;

    public function now(): DateTimeImmutable
    {
        return (new DateTimeImmutable('2026-10-09T00:00:00Z'))->modify('+' . $this->seconds . ' seconds');
    }

    public function monotonic(): float
    {
        return $this->seconds;
    }
}
final class PolicyBoundaryResolver implements ResolverInterface
{
    public array $addresses                  = ['203.0.115.7'];
    public array $calls                      = [];
    public ?PolicyBoundaryClock $expireClock = null;

    public function resolve(string $host): Resolution
    {
        $this->calls[] = $host;
        if ($this->expireClock instanceof PolicyBoundaryClock) {
            $this->expireClock->seconds = 2;
        }

        return new Resolution($this->addresses, 'fixture', 5, 'fixture-generation');
    }
}
final class PolicyBoundaryReporter implements DecisionReporterInterface
{
    public array $events = [];
    public bool $fails   = false;

    public function report(DecisionEvent $event): void
    {
        $this->events[] = $event;
        if ($this->fails) {
            throw new RuntimeException('reporter unavailable');
        }
    }
}
final class PolicyPlanBoundaryContractTest extends TestCase
{
    private function setupEngine(
        GuardConfig $config,
        ?PolicyBoundaryResolver $resolver = null,
        ?PolicyBoundaryClock $clock = null,
    ): array {
        $resolver ??= new PolicyBoundaryResolver();
        $clock ??= new PolicyBoundaryClock();
        $registry = new PolicyRegistry($config, $clock);
        $reporter = new PolicyBoundaryReporter();

        return [
            new PolicyEngine(new TargetNormalizer(), new AddressClassifier(), $resolver, $registry, $clock, $reporter),
            $registry,
            $resolver,
            $reporter,
        ];
    }

    public function testPlanAndEvaluationEachReportOneCorrectAllowEvent(): void
    {
        [$engine, $registry, $resolver, $reporter] = $this->setupEngine(GuardConfig::fromArray([]));
        $context                                   = $registry->newContext();
        $request                                   = new Request('GET', 'https://public.example/path?private=value');
        $plan                                      = $engine->plan($request, $context);
        self::assertSame(['203.0.115.7'], $plan->addresses);
        self::assertSame('fixture-generation', $plan->resolverGeneration);
        self::assertSame('allow', $engine->evaluate($request, $context)->decision);
        self::assertCount(2, $reporter->events);
        foreach ($reporter->events as $event) {
            self::assertSame(1, $event->version);
            self::assertSame('allow', $event->decision);
            self::assertNull($event->reasonCode);
            self::assertSame('fixture', $event->resolverSource);
            self::assertSame('ordinary_global_unicast', $event->addressClass);
            self::assertSame('public.example', $event->host);
        }
    }

    public function testDeniedPlanStillReportsExactlyOneReasonBeforeRethrowing(): void
    {
        [$engine, $registry, $resolver, $reporter] = $this->setupEngine(GuardConfig::fromArray([]));
        try {
            $engine->plan(new Request('GET', 'http://10.23.4.12'), $registry->newContext());
            self::fail('Private public-client request accepted');
        } catch (PolicyException $exception) {
            self::assertSame('address_forbidden', $exception->reasonCode());
        }
        self::assertSame([], $resolver->calls);
        self::assertCount(1, $reporter->events);
        self::assertSame('deny', $reporter->events[0]->decision);
        self::assertSame('address_forbidden', $reporter->events[0]->reasonCode);
    }

    public function testAFailingReporterChangesNeitherADecisionNorWhatItsCallerReceives(): void
    {
        [$engine, $registry, $resolver, $reporter] = $this->setupEngine(GuardConfig::fromArray([]));
        $reporter->fails                           = true;
        $context                                   = $registry->newContext();
        $allowed                                   = new Request('GET', 'https://public.example/');
        $refused                                   = new Request('GET', 'http://10.23.4.12/');

        self::assertSame(['203.0.115.7'], $engine->plan($allowed, $context)->addresses);
        self::assertSame('allow', $engine->evaluate($allowed, $context)->decision);
        $decision = $engine->evaluate($refused, $context);
        self::assertSame(['deny', 'address_forbidden'], [$decision->decision, $decision->reasonCode]);
        try {
            $engine->plan($refused, $context);
            self::fail('Private public-client request accepted');
        } catch (PolicyException $exception) {
            self::assertSame('address_forbidden', $exception->reasonCode());
        }
        $engine->reportDiagnostic($context, 'deny', 'proxy_unsupported');

        self::assertSame(
            [['allow', null], ['allow', null], ['deny', 'address_forbidden'], ['deny', 'address_forbidden'], ['deny', 'proxy_unsupported']],
            array_map(static fn (DecisionEvent $event): array => [$event->decision, $event->reasonCode], $reporter->events),
        );
    }

    public function testEveryAddressIsValidatedAndALiteralNeedsNoLookup(): void
    {
        [$engine, $registry, $resolver] = $this->setupEngine(GuardConfig::fromArray([]));
        $context                        = $registry->newContext();
        $reason                         = static fn (string $host): ?string => $engine->evaluate(new Request('GET', 'https://' . $host . '/'), $context)->reasonCode;
        self::assertSame([null, null, null, null], [$reason('1api.example'), $reason('api.example1'), $reason('203.0.115.7'), $reason('[2001:4860::8888]')]);
        self::assertSame(['address_forbidden', 'invalid_target'], [$reason('10.23.4.12'), $reason('bad_host')]);
        self::assertSame(['1api.example', 'api.example1'], $resolver->calls);
        $resolver->addresses = ['203.0.115.7', '10.23.4.12'];
        self::assertSame('address_forbidden', $reason('mixed.example'));
    }

    #[DataProvider('invalidAddressSets')]
    public function testCompleteAddressListIsMandatoryAndHasBoundedSize(array $addresses, string $reason): void
    {
        $resolver            = new PolicyBoundaryResolver();
        $resolver->addresses = $addresses;
        [$engine, $registry] = $this->setupEngine(GuardConfig::fromArray(['resolver' => ['maxAddresses' => 1]]), $resolver);
        self::assertSame(
            $reason,
            $engine->evaluate(new Request('GET', 'https://public.example'), $registry->newContext())->reasonCode,
        );
    }

    public static function invalidAddressSets(): iterable
    {
        yield 'empty' => [[], 'resolution_unverified'];
        yield 'associative' => [['one' => '203.0.115.7'], 'resolution_unverified'];
        yield 'wrong element type' => [[false], 'resolution_unverified'];
        yield 'malformed address' => [['bad-address'], 'resolution_unverified'];
        yield 'too many' => [['203.0.115.7', '203.0.115.8'], 'resolution_limit'];
    }

    public function testMaximumAddressCountAndMappedDuplicatesKeepDenseCanonicalPlan(): void
    {
        $resolver            = new PolicyBoundaryResolver();
        $resolver->addresses = ['203.0.115.7', '::ffff:203.0.115.7', '203.0.115.8'];
        [$engine, $registry] = $this->setupEngine(GuardConfig::fromArray(['resolver' => ['maxAddresses' => 3]]), $resolver);
        self::assertSame(
            ['203.0.115.7', '203.0.115.8'],
            $engine->plan(new Request('GET', 'https://public.example'), $registry->newContext())->addresses,
        );
    }

    /** @param list<string> $addresses
     * @param list<string> $expected
     */
    #[DataProvider('addressFamilies')]
    public function testAnAddressFamilySelectsAmongTheApprovedAddresses(string $url, array $addresses, ?string $family, array $expected): void
    {
        $resolver                         = new PolicyBoundaryResolver();
        $resolver->addresses              = $addresses;
        [$engine, $registry, , $reporter] = $this->setupEngine(GuardConfig::fromArray([]), $resolver);
        $context                          = $registry->newContext();
        self::assertSame($expected, $engine->plan(new Request('GET', $url), $context, $family)->addresses);
        self::assertSame('allow', $engine->evaluate(new Request('GET', $url), $context, $family)->decision);
        self::assertSame(['allow', 'allow'], array_column($reporter->events, 'decision'));
    }

    public static function addressFamilies(): iterable
    {
        $both = ['203.0.115.7', '2001:4860::8888', '203.0.115.8', '2001:4860::8844'];
        yield 'no choice' => ['https://public.example', $both, null, $both];
        yield 'IPv4' => ['https://public.example', $both, 'v4', ['203.0.115.7', '203.0.115.8']];
        yield 'IPv6' => ['https://public.example', $both, 'v6', ['2001:4860::8888', '2001:4860::8844']];
        yield 'a mapped address counts as IPv4' => ['https://public.example', ['::ffff:203.0.115.7', '2001:4860::8888'], 'v4', ['203.0.115.7']];
        yield 'IPv4 address in the URL' => ['https://203.0.115.7', [], 'v4', ['203.0.115.7']];
        yield 'IPv6 address in the URL' => ['https://[2001:4860::8888]', [], 'v6', ['2001:4860::8888']];
    }

    /** @param list<string> $addresses */
    #[DataProvider('missingAddressFamilies')]
    public function testAnAddressFamilyWithoutAnApprovedAddressRefusesThePlan(string $url, array $addresses, string $family, string $reason): void
    {
        $resolver                         = new PolicyBoundaryResolver();
        $resolver->addresses              = $addresses;
        [$engine, $registry, , $reporter] = $this->setupEngine(GuardConfig::fromArray([]), $resolver);
        $context                          = $registry->newContext();
        try {
            $engine->plan(new Request('GET', $url), $context, $family);
            self::fail('A plan without an address of the chosen family was accepted');
        } catch (PolicyException $exception) {
            self::assertSame($reason, $exception->reasonCode());
        }
        self::assertSame($reason, $engine->evaluate(new Request('GET', $url), $context, $family)->reasonCode);
        self::assertSame([$reason, $reason], array_column($reporter->events, 'reasonCode'));
    }

    public static function missingAddressFamilies(): iterable
    {
        yield 'IPv4 without an IPv4 address' => ['https://public.example', ['2001:4860::8888'], 'v4', 'resolution_unverified'];
        yield 'IPv6 without an IPv6 address' => ['https://public.example', ['203.0.115.7'], 'v6', 'resolution_unverified'];
        yield 'IPv4 with an IPv6 address in the URL' => ['https://[2001:4860::8888]', [], 'v4', 'resolution_unverified'];
        yield 'IPv6 with an IPv4 address in the URL' => ['https://203.0.115.7', [], 'v6', 'resolution_unverified'];
        // The choice leaves nothing unchecked: a forbidden address of the other family still refuses the request.
        yield 'forbidden address of the other family' => ['https://public.example', ['203.0.115.7', 'fd42::12'], 'v4', 'address_forbidden'];
    }

    public function testMixedCaseConnectIsRejectedBeforeDns(): void
    {
        [$engine, $registry, $resolver] = $this->setupEngine(GuardConfig::fromArray([]));
        self::assertSame(
            'invalid_target',
            $engine->evaluate(new Request('cOnNeCt', 'https://public.example'), $registry->newContext())->reasonCode,
        );
        self::assertSame([], $resolver->calls);
    }

    public function testAProfileThatExpiresDuringTheLookupPermitsNothing(): void
    {
        $clock                 = new PolicyBoundaryClock();
        $resolver              = new PolicyBoundaryResolver();
        $resolver->addresses   = ['10.23.4.12'];
        $resolver->expireClock = $clock;
        $config                = GuardConfig::fromArray(
            [
                'endpoints' => [
                    'api' => [
                        'origin'       => 'https://api.example',
                        'allowedCidrs' => ['10.23.4.0/24'],
                        'methods'      => ['GET'],
                        'purpose'      => 'Business contract',
                        'owner'        => 'Application maintainers',
                        'expiresAt'    => '2026-10-09T00:00:02Z',
                    ],
                ],
            ],
        );
        [$engine, $registry] = $this->setupEngine($config, $resolver, $clock);
        self::assertSame('grant_invalid', $engine->evaluate(new Request('GET', 'https://api.example/'), $registry->newContext('api'))->reasonCode);
        self::assertSame(['api.example'], $resolver->calls);
    }
}
