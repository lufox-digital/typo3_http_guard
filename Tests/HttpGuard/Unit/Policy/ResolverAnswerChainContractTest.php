<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\{AddressClassifier, ClockInterface, DnsAnswer, DnsPacketCodec, DnsQueryInterface, GuardConfig, NullDecisionReporter, PolicyEngine, PolicyException, PolicyRegistry, StaticThenDnsResolver, TargetNormalizer};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChainScriptClock implements ClockInterface
{
    public float $seconds = 1000;

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-24T00:00:00Z');
    }

    public function monotonic(): float
    {
        return $this->seconds;
    }
}
/** Answers from a script by name and question type. A question without an entry finds no such record. */
final class ChainScriptQuery implements DnsQueryInterface
{
    /** @var list<array{string,int}> */
    public array $calls = [];
    public float $cost  = 0;

    /** @param array<string,array<int,list<array<string,mixed>>|DnsAnswer|PolicyException>> $answers */
    public function __construct(private readonly array $answers, private readonly ChainScriptClock $clock) {}

    public function query(string $absoluteFqdn, int $qtype): DnsAnswer
    {
        $this->calls[] = [$absoluteFqdn, $qtype];
        $this->clock->seconds += $this->cost;
        // The wire backend builds every question with this codec, which checks the name once more.
        (new DnsPacketCodec())->query($absoluteFqdn, $qtype, 7);
        $answer = $this->answers[$absoluteFqdn][$qtype] ?? [];
        if ($answer instanceof PolicyException) {
            throw $answer;
        }

        return $answer instanceof DnsAnswer ? $answer : new DnsAnswer($answer, 'dns', true);
    }
}
/**
 * The resolver judges every answer on its own. Services behind a traffic manager or a content network can name another member in
 * every answer, so two answers need not agree. What has to hold is that every address of a used answer is checked.
 */
final class ResolverAnswerChainContractTest extends TestCase
{
    private const A     = 1;
    private const AAAA  = 28;
    private const CNAME = 5;

    public function testAnswersThatNameDifferentMembersOfAServiceAreUnited(): void
    {
        [$resolver, $query] = $this->resolver([
            'login.example.' => [
                self::A     => [self::alias('login.example', 'member-a.example'), self::v4('member-a.example', '203.0.115.7')],
                self::AAAA  => [self::alias('login.example', 'member-b.example'), self::v6('member-b.example', '2001:4860::8888')],
                self::CNAME => [self::alias('login.example', 'member-c.example')],
            ],
        ]);
        $resolution = $resolver->resolve('login.example');
        self::assertSame(['203.0.115.7', '2001:4860::8888'], $resolution->addresses);
        self::assertSame(['member-a.example', 'member-b.example'], $resolution->cnameChain);
        self::assertSame('dns', $resolution->source);
        self::assertSame([['login.example.', self::A], ['login.example.', self::AAAA]], $query->calls);
    }

    /** Observed for a name in the chain of Microsoft Graph: addresses for the A question, an alias for the CNAME question. */
    public function testAnAliasThatOnlyTheCnameQuestionWouldNameDoesNotRefuseTheAddresses(): void
    {
        [$resolver, $query] = $this->resolver([
            'graph.example.' => [
                self::A     => [self::v4('graph.example', '203.0.115.7')],
                self::CNAME => [self::alias('graph.example', 'member.example')],
            ],
        ]);
        $resolution = $resolver->resolve('graph.example');
        self::assertSame(['203.0.115.7'], $resolution->addresses);
        self::assertSame([], $resolution->cnameChain);
        self::assertSame([['graph.example.', self::A], ['graph.example.', self::AAAA]], $query->calls);
    }

    public function testOnlyTheLastAliasWithoutAddressesIsAskedAgainAndOnlyForItsOwnFamily(): void
    {
        [$resolver, $query] = $this->resolver([
            'shop.example.' => [
                self::A    => [self::v4('edge.example', '203.0.115.7'), self::alias('pool.example', 'edge.example'), self::alias('shop.example', 'pool.example')],
                self::AAAA => [self::alias('shop.example', 'pool.example'), self::alias('pool.example', 'other.example')],
            ],
            'other.example.' => [self::AAAA => [self::alias('other.example', 'last.example')]],
            'last.example.'  => [self::A => [self::v4('last.example', '203.0.115.9')], self::AAAA => [self::v6('last.example', '2001:4860::8888')]],
        ]);
        $resolution = $resolver->resolve('shop.example');
        self::assertSame(['203.0.115.7', '2001:4860::8888'], $resolution->addresses);
        self::assertSame(['pool.example', 'edge.example', 'other.example', 'last.example'], $resolution->cnameChain);
        self::assertSame(
            [
                ['shop.example.', self::A],
                ['shop.example.', self::AAAA],
                ['other.example.', self::AAAA],
                ['last.example.', self::AAAA],
            ],
            $query->calls,
        );
    }

    public function testAFamilyWithoutAnyAddressIsConfirmedForTheLastAliasAndLeavesTheOtherFamily(): void
    {
        [$resolver, $query] = $this->resolver([
            'shop.example.' => [
                self::A    => [self::alias('shop.example', 'edge.example'), self::v4('edge.example', '203.0.115.7')],
                self::AAAA => [self::alias('shop.example', 'edge.example')],
            ],
        ]);
        self::assertSame(['203.0.115.7'], $resolver->resolve('shop.example')->addresses);
        self::assertSame([['shop.example.', self::A], ['shop.example.', self::AAAA], ['edge.example.', self::AAAA]], $query->calls);
    }

    /** RFC 2181, section 11: the target of an alias may contain an underscore. Only the host of a URL must not. */
    public function testAnAliasMayLeadToANameWithAnUnderscore(): void
    {
        [$resolver, $query] = $this->resolver([
            'shop.example.' => [
                self::A    => [self::alias('shop.example', '_edge.provider.example'), self::v4('_edge.provider.example', '203.0.115.7')],
                self::AAAA => [self::alias('shop.example', '_Edge.Provider.example.')],
            ],
            '_edge.provider.example.' => [self::AAAA => [self::v6('_EDGE.provider.example', '2001:4860::8888')]],
        ]);
        $resolution = $resolver->resolve('shop.example');
        self::assertSame(['203.0.115.7', '2001:4860::8888'], $resolution->addresses);
        self::assertSame(['_edge.provider.example'], $resolution->cnameChain);
        self::assertSame([['shop.example.', self::A], ['shop.example.', self::AAAA], ['_edge.provider.example.', self::AAAA]], $query->calls);
        self::assertSame('resolution_unverified', $this->refusal($resolver, '_edge.provider.example'), 'The host of a URL keeps its rule');
        self::assertCount(3, $query->calls);
    }

    /** PHP makes an integer of an array key such as "-5". The chain still names every alias as text. */
    public function testTheChainHoldsANameThatLooksLikeANumberAsText(): void
    {
        [$resolver, $query] = $this->resolver([
            'shop.example.' => [
                self::A    => [self::alias('shop.example', '-5'), self::v4('-5', '203.0.115.7')],
                self::AAAA => [self::alias('shop.example', '-5')],
            ],
        ]);
        $resolution = $resolver->resolve('shop.example');
        self::assertSame(['-5'], $resolution->cnameChain);
        self::assertSame(['203.0.115.7'], $resolution->addresses);
        self::assertSame([['shop.example.', self::A], ['shop.example.', self::AAAA], ['-5.', self::AAAA]], $query->calls);
    }

    public function testANameWithoutAddressesInBothFamiliesIsRefused(): void
    {
        foreach ([[], [self::A => [self::alias('empty.example', 'edge.example')], self::AAAA => [self::alias('empty.example', 'edge.example')]]] as $answers) {
            [$resolver] = $this->resolver(['empty.example.' => $answers]);
            self::assertSame('resolution_unverified', $this->refusal($resolver, 'empty.example'));
        }
    }

    /**
     * A family without a valid answer is not a family without addresses.
     *
     * @param array<string,array<int,list<array<string,mixed>>|DnsAnswer|PolicyException>> $answers
     * @param list<array{string,int}>                                                      $calls
     */
    #[DataProvider('familiesWithoutAValidAnswer')]
    public function testAFamilyWithoutAValidAnswerRefusesTheNameAlthoughTheOtherFamilyHasAnAddress(array $answers, array $calls): void
    {
        [$resolver, $query] = $this->resolver($answers);
        self::assertSame('resolution_unverified', $this->refusal($resolver, 'half.example'));
        self::assertSame($calls, $query->calls);
    }

    public static function familiesWithoutAValidAnswer(): iterable
    {
        $v4 = [self::v4('half.example', '203.0.115.7')];
        $v6 = [self::v6('half.example', '2001:4860::8888')];
        foreach ([
            'no valid answer'   => new PolicyException('resolution_unverified'),
            'too many records'  => new PolicyException('resolution_limit'),
            'incomplete answer' => new DnsAnswer([], 'dns', false),
        ] as $case => $failure) {
            yield $case . ' for A' => [
                ['half.example.' => [self::A => $failure, self::AAAA => $v6]],
                [['half.example.', self::A]],
            ];
            yield $case . ' for AAAA' => [
                ['half.example.' => [self::A => $v4, self::AAAA => $failure]],
                [['half.example.', self::A], ['half.example.', self::AAAA]],
            ];
            yield $case . ' for the last alias' => [
                ['half.example.' => [self::A => $v4, self::AAAA => [self::alias('half.example', 'edge.example')]], 'edge.example.' => [self::AAAA => $failure]],
                [['half.example.', self::A], ['half.example.', self::AAAA], ['edge.example.', self::AAAA]],
            ];
        }
    }

    /** @param array<string,array<int,list<array<string,mixed>>>> $answers */
    #[DataProvider('answersWithOneForbiddenAddress')]
    public function testOneForbiddenAddressOfAnyUsedAnswerRefusesTheRequest(array $answers): void
    {
        [$resolver, , $clock] = $this->resolver($answers);
        self::assertContains('203.0.115.7', $resolver->resolve('login.example')->addresses, 'control: a permitted address is there as well');
        $registry = new PolicyRegistry(GuardConfig::fromArray([]), $clock);
        $decision = $this->engine($resolver, $registry, $clock)->evaluate(new Request('GET', 'https://login.example/'), $registry->newContext());
        self::assertSame('deny', $decision->decision);
        self::assertSame('address_forbidden', $decision->reasonCode);
    }

    public static function answersWithOneForbiddenAddress(): iterable
    {
        $public = [self::alias('login.example', 'member-a.example'), self::v4('member-a.example', '203.0.115.7')];
        yield 'beside a permitted address' => [
            ['login.example.' => [self::A => [...$public, self::v4('member-a.example', '10.23.4.12')]]],
        ];
        yield 'at another member for the other family' => [
            ['login.example.' => [self::A => $public, self::AAAA => [self::alias('login.example', 'member-b.example'), self::v6('member-b.example', 'fd00::1')]]],
        ];
        yield 'mapped into the other family' => [
            ['login.example.' => [self::A => $public, self::AAAA => [self::v6('login.example', '::ffff:10.23.4.12')]]],
        ];
        yield 'in the answer for the last alias' => [
            ['login.example.' => [self::A => $public, self::AAAA => [self::alias('login.example', 'member-b.example')]], 'member-b.example.' => [self::AAAA => [self::v6('member-b.example', '::1')]]],
        ];
        yield 'of the family that was not asked for' => [
            ['login.example.' => [self::A => $public, self::AAAA => [self::v4('login.example', '169.254.169.254')]]],
        ];
    }

    /** The plan holds what the transport pins. An address outside the chain is neither checked nor ever contacted. */
    public function testThePlanHoldsExactlyTheAddressesAtTheEndOfTheChains(): void
    {
        [$resolver, , $clock] = $this->resolver([
            'login.example.' => [
                self::A => [
                    self::v4('other.example', '10.23.4.12'),
                    self::alias('login.example', 'member-a.example'),
                    self::alias('elsewhere.example', 'other.example'),
                    self::v4('member-a.example', '203.0.115.7'),
                    self::v4('member-a.example', '203.0.115.8'),
                ],
                self::AAAA => [self::alias('login.example', 'member-b.example'), self::v6('member-b.example', '2001:4860::8888'), self::v6('member-a.example', 'fd00::1')],
            ],
        ]);
        $registry = new PolicyRegistry(GuardConfig::fromArray([]), $clock);
        $plan     = $this->engine($resolver, $registry, $clock)->plan(new Request('GET', 'https://login.example/'), $registry->newContext());
        self::assertSame(['203.0.115.7', '203.0.115.8', '2001:4860::8888'], $plan->addresses);
    }

    /** @param array<string,mixed> $foreign */
    #[DataProvider('malformedForeignRecords')]
    public function testAMalformedRecordOfAnotherNameStillRefusesTheAnswer(array $foreign): void
    {
        [$resolver] = $this->resolver(['api.example.' => [self::A => [self::v4('api.example', '203.0.115.7'), $foreign]]]);
        self::assertSame('resolution_unverified', $this->refusal($resolver, 'api.example'));
    }

    public static function malformedForeignRecords(): iterable
    {
        yield 'address' => [self::v4('other.example', '203.0.115.999')];
        yield 'alias' => [self::alias('other.example', '127.0.0.1')];
        yield 'type' => [['host' => 'other.example', 'type' => 'DNAME', 'ttl' => 60, 'target' => 'api.example']];
    }

    public function testTwoAliasesOfAnotherNameStillRefuseTheAnswer(): void
    {
        [$resolver] = $this->resolver([
            'api.example.' => [self::A => [self::v4('api.example', '203.0.115.7'), self::alias('other.example', 'one.example'), self::alias('other.example', 'two.example')]],
        ]);
        self::assertSame('resolution_unverified', $this->refusal($resolver, 'api.example'));
    }

    public function testALaterNameOfTheChainWithAliasAndAddressIsRefused(): void
    {
        [$resolver, $query] = $this->resolver([
            'api.example.' => [
                self::A => [
                    self::alias('api.example', 'pool.example'),
                    self::alias('pool.example', 'edge.example'),
                    self::v4('pool.example', '203.0.115.7'),
                    self::v4('edge.example', '203.0.115.8'),
                ],
            ],
        ]);
        self::assertSame('resolution_unverified', $this->refusal($resolver, 'api.example'));
        self::assertSame([['api.example.', self::A]], $query->calls);
    }

    /**
     * @param array<string,array<int,list<array<string,mixed>>>> $answers
     * @param list<array{string,int}>                            $calls
     */
    #[DataProvider('loops')]
    public function testALoopEndsTheResolutionInsideAnAnswerAndAcrossAnswers(array $answers, array $calls): void
    {
        [$resolver, $query] = $this->resolver($answers);
        self::assertSame('resolution_limit', $this->refusal($resolver, 'loop.example'));
        self::assertSame($calls, $query->calls);
    }

    public static function loops(): iterable
    {
        yield 'alias of itself' => [
            ['loop.example.' => [self::A => [self::alias('loop.example', 'loop.example')]]],
            [['loop.example.', self::A]],
        ];
        yield 'inside one answer' => [
            ['loop.example.' => [self::A => [self::alias('loop.example', 'one.example'), self::alias('one.example', 'two.example'), self::alias('two.example', 'one.example')]]],
            [['loop.example.', self::A]],
        ];
        yield 'across two answers' => [
            [
                'loop.example.' => [self::A => [self::alias('loop.example', 'one.example'), self::alias('one.example', 'two.example')]],
                'two.example.'  => [self::A => [self::alias('two.example', 'one.example'), self::v4('one.example', '203.0.115.7')]],
            ],
            [['loop.example.', self::A], ['two.example.', self::A]],
        ];
        yield 'only for the other family' => [
            ['loop.example.' => [self::A => [self::v4('loop.example', '203.0.115.7')], self::AAAA => [self::alias('loop.example', 'one.example'), self::alias('one.example', 'loop.example')]]],
            [['loop.example.', self::A], ['loop.example.', self::AAAA]],
        ];
    }

    /** The limit applies to the chain of each family, whether one answer holds it or every alias needs a question of its own. */
    #[DataProvider('chainLimits')]
    public function testTheChainLimitCountsAliasesOfAllAnswersOfAFamily(int $limit, int $aliases, bool $oneAnswer, bool $accepted): void
    {
        $answers = $records = [];
        foreach ([self::A, self::AAAA] as $family) {
            for ($n = 0; $n < $aliases; ++$n) {
                $owner                            = $n === 0 ? 'n0.example' : 'n' . $n . '-' . $family . '.example';
                $records[$family][$owner . '.'][] = self::alias($owner, 'n' . ($n + 1) . '-' . $family . '.example');
            }
            $end                            = $aliases === 0 ? 'n0.example' : 'n' . $aliases . '-' . $family . '.example';
            $records[$family][$end . '.'][] = $family === self::A ? self::v4($end, '203.0.115.7') : self::v6($end, '2001:4860::8888');
            if ($oneAnswer) {
                $answers['n0.example.'][$family] = array_merge(...array_values($records[$family]));
            } else {
                foreach ($records[$family] as $name => $rows) {
                    $answers[$name][$family] = $rows;
                }
            }
        }
        [$resolver, $query] = $this->resolver($answers, ['maxCnameHops' => $limit]);
        if (!$accepted) {
            self::assertSame('resolution_limit', $this->refusal($resolver, 'n0.example'));

            return;
        }
        $resolution = $resolver->resolve('n0.example');
        self::assertSame(['203.0.115.7', '2001:4860::8888'], $resolution->addresses);
        self::assertCount(2 * $aliases, $resolution->cnameChain);
        self::assertCount($oneAnswer ? 2 : 2 * ($aliases + 1), $query->calls);
    }

    public static function chainLimits(): iterable
    {
        foreach ([true, false] as $oneAnswer) {
            $form = $oneAnswer ? 'one answer' : 'one answer per alias';
            yield 'eight aliases, ' . $form => [8, 8, $oneAnswer, true];
            yield 'nine aliases, ' . $form => [8, 9, $oneAnswer, false];
            yield 'no alias permitted and none there, ' . $form => [0, 0, $oneAnswer, true];
            yield 'no alias permitted but one there, ' . $form => [0, 1, $oneAnswer, false];
        }
    }

    public function testTheAddressLimitCountsBothFamiliesAndNoAddressTwice(): void
    {
        $answers = [
            'api.example.' => [
                self::A    => [self::v4('api.example', '203.0.115.7'), self::v4('api.example', '203.0.115.7'), self::v4('api.example', '203.0.115.8')],
                self::AAAA => [self::v6('api.example', '2001:4860::8888'), self::v4('api.example', '203.0.115.8')],
            ],
        ];
        [$resolver] = $this->resolver($answers, ['maxAddresses' => 3]);
        self::assertSame(['203.0.115.7', '203.0.115.8', '2001:4860::8888'], $resolver->resolve('api.example')->addresses);
        [$resolver] = $this->resolver($answers, ['maxAddresses' => 2]);
        self::assertSame('resolution_limit', $this->refusal($resolver, 'api.example'));
    }

    /** @param array<string,int> $ttl */
    #[DataProvider('lifetimes')]
    public function testTheShortestRecordOfBothFamiliesLimitsLifetimeAndCache(array $ttl, int $expected): void
    {
        $ttl += ['alias4' => 60, 'v4' => 60, 'alias6' => 60, 'v6' => 60];
        [$resolver, $query, $clock] = $this->resolver([
            'api.example.' => [
                self::A    => [self::alias('api.example', 'four.example', $ttl['alias4']), self::v4('four.example', '203.0.115.7', $ttl['v4'])],
                self::AAAA => [self::alias('api.example', 'six.example', $ttl['alias6'])],
            ],
            'six.example.' => [self::AAAA => [self::v6('six.example', '2001:4860::8888', $ttl['v6'])]],
        ]);
        $first = $resolver->resolve('api.example');
        self::assertSame($expected, $first->ttlSeconds);
        $clock->seconds = 1000 + $expected - 0.001;
        self::assertSame($first, $resolver->resolve('api.example'));
        self::assertCount(3, $query->calls);
        $clock->seconds = 1000 + $expected;
        self::assertNotSame($first, $resolver->resolve('api.example'));
        self::assertCount(6, $query->calls);
    }

    public static function lifetimes(): iterable
    {
        foreach (['alias4', 'v4', 'alias6', 'v6'] as $record) {
            yield $record => [[$record => 3], 3];
        }
    }

    #[DataProvider('repeatedRecords')]
    public function testOfARecordThatOccursTwiceTheShortestLifetimeCounts(int $first, int $second, bool $alias): void
    {
        $address    = static fn (int $ttl): array => self::v4('edge.example', '203.0.115.7', $ttl);
        $link       = static fn (int $ttl): array => self::alias('api.example', 'edge.example', $ttl);
        [$resolver] = $this->resolver([
            'api.example.' => [self::A => $alias ? [$link($first), $link($second), $address(60)] : [$link(60), $address($first), $address($second)]],
        ]);
        $resolution = $resolver->resolve('api.example');
        self::assertSame(3, $resolution->ttlSeconds);
        self::assertSame(['203.0.115.7'], $resolution->addresses);
        self::assertSame(['edge.example'], $resolution->cnameChain);
    }

    public static function repeatedRecords(): iterable
    {
        foreach (['alias' => true, 'address' => false] as $kind => $alias) {
            yield 'shorter ' . $kind . ' first' => [3, 40, $alias];
            yield 'shorter ' . $kind . ' last' => [40, 3, $alias];
        }
    }

    #[DataProvider('slowAnswers')]
    public function testTheLifetimeRunsFromTheQuestionWhoseAnswerHoldsTheRecord(int $v4, int $v6, float $cost, int $expected): void
    {
        [$resolver, $query] = $this->resolver([
            'api.example.' => [self::A => [self::v4('api.example', '203.0.115.7', $v4)], self::AAAA => [self::v6('api.example', '2001:4860::8888', $v6)]],
        ]);
        $query->cost = $cost;
        self::assertSame($expected, $resolver->resolve('api.example')->ttlSeconds);
    }

    public static function slowAnswers(): iterable
    {
        yield 'the first answer ends first, 4 - 2 * 1.5 seconds' => [4, 4, 1.5, 1];
        yield 'the second answer ends first, 3 - 0.75 seconds' => [5, 3, 0.75, 2];
        yield 'the first answer has ended before the second arrives' => [1, 60, 0.75, 0];
    }

    /**
     * @param array<string,array<int,list<array<string,mixed>>|DnsAnswer|PolicyException>> $answers
     * @param array<string,int>                                                            $settings
     *
     * @return array{StaticThenDnsResolver,ChainScriptQuery,ChainScriptClock}
     */
    private function resolver(array $answers, array $settings = []): array
    {
        $clock = new ChainScriptClock();
        $query = new ChainScriptQuery($answers, $clock);

        return [new StaticThenDnsResolver(GuardConfig::fromArray(['resolver' => $settings]), $query, $clock), $query, $clock];
    }

    private function engine(StaticThenDnsResolver $resolver, PolicyRegistry $registry, ChainScriptClock $clock): PolicyEngine
    {
        return new PolicyEngine(new TargetNormalizer(), new AddressClassifier(), $resolver, $registry, $clock, new NullDecisionReporter());
    }

    private function refusal(StaticThenDnsResolver $resolver, string $host): string
    {
        try {
            $resolver->resolve($host);
        } catch (PolicyException $error) {
            return $error->reasonCode();
        }
        self::fail('The name was resolved');
    }

    /** @return array<string,int|string> */
    private static function alias(string $host, string $target, int $ttl = 60): array
    {
        return ['host' => $host, 'type' => 'CNAME', 'ttl' => $ttl, 'target' => $target];
    }

    /** @return array<string,int|string> */
    private static function v4(string $host, string $address, int $ttl = 60): array
    {
        return ['host' => $host, 'type' => 'A', 'ttl' => $ttl, 'ip' => $address];
    }

    /** @return array<string,int|string> */
    private static function v6(string $host, string $address, int $ttl = 60): array
    {
        return ['host' => $host, 'type' => 'AAAA', 'ttl' => $ttl, 'ipv6' => $address];
    }
}
