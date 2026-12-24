<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\{AddressClassifier, DecisionEvent, DecisionReporterInterface, GuardConfig, PolicyEngine, PolicyRegistry, Resolution, ResolverInterface, SystemClock, TargetNormalizer};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Name servers rotate the addresses of a name. Neither the decision nor its report may depend on that. */
final class AddressOrderTest extends TestCase
{
    /** @param list<string> $addresses */
    #[DataProvider('answers')]
    public function testDecisionReasonAndClassAreTheSameInEveryOrder(array $addresses, ?string $endpoint, ?string $reason, string $class): void
    {
        foreach (self::orders($addresses) as $order) {
            $event = $this->decide($order, $endpoint);
            self::assertSame([$reason, $class], [$event->reasonCode, $event->addressClass], implode(', ', $order));
        }
    }

    /** @return iterable<string, array{list<string>, ?string, ?string, string}> */
    public static function answers(): iterable
    {
        yield 'two public addresses' => [['8.8.8.8', '1.1.1.1'], null, null, 'ordinary_global_unicast'];
        yield 'public addresses of both families' => [['8.8.8.8', '2001:4860:4860::8888'], null, null, 'ordinary_global_unicast'];
        yield 'one private address' => [['10.23.4.12', '10.23.4.13'], null, 'address_forbidden', 'private_ipv4'];
        yield 'public and private' => [['8.8.8.8', '10.23.4.12'], null, 'address_forbidden', 'mixed'];
        yield 'private and metadata' => [['10.23.4.12', '169.254.169.254'], null, 'address_forbidden', 'mixed'];
        yield 'three classes' => [['8.8.8.8', '10.23.4.12', '169.254.169.254'], null, 'address_forbidden', 'mixed'];
        yield 'address that the profile does not name' => [['10.23.4.12', '10.23.5.12'], 'internal', 'endpoint_mismatch', 'private_ipv4'];
        yield 'a forbidden address outweighs one that the profile does not name' => [['10.23.5.12', '169.254.169.254'], 'internal', 'address_forbidden', 'mixed'];
        yield 'an address that the operator denies outweighs one that the profile does not name' => [['10.23.5.12', '10.23.4.99'], 'internal', 'address_forbidden', 'private_ipv4'];
        yield 'loopback without permission outweighs one that the profile does not name' => [['127.0.0.1', '10.23.5.12'], 'internal', 'address_forbidden', 'mixed'];
    }

    /** @param list<string> $addresses */
    private function decide(array $addresses, ?string $endpoint): DecisionEvent
    {
        $config = GuardConfig::fromArray([
            'deniedCidrs' => ['10.23.4.99/32'],
            'endpoints'   => ['internal' => [
                'origin'       => 'https://service.example',
                'allowedCidrs' => ['10.23.4.0/24'],
                'methods'      => ['GET'],
                'purpose'      => 'Order of the addresses',
                'owner'        => 'tests',
            ]],
        ]);
        $clock    = new SystemClock();
        $registry = new PolicyRegistry($config, $clock);
        $resolver = new class ($addresses) implements ResolverInterface {
            /** @param list<string> $addresses */
            public function __construct(private readonly array $addresses) {}

            public function resolve(string $host): Resolution
            {
                return new Resolution($this->addresses, 'dns', 0, 'synthetic');
            }
        };
        $reporter = new class implements DecisionReporterInterface {
            /** @var list<DecisionEvent> */
            public array $events = [];

            public function report(DecisionEvent $event): void
            {
                $this->events[] = $event;
            }
        };
        $engine   = new PolicyEngine(new TargetNormalizer(), new AddressClassifier(), $resolver, $registry, $clock, $reporter);
        $decision = $engine->evaluate(new Request('GET', 'https://service.example/'), $registry->newContext($endpoint));
        self::assertCount(1, $reporter->events);
        self::assertSame($reporter->events[0]->reasonCode, $decision->reasonCode);

        return $reporter->events[0];
    }

    /**
     * @param list<string> $items
     *
     * @return iterable<list<string>>
     */
    private static function orders(array $items): iterable
    {
        if (count($items) < 2) {
            yield $items;

            return;
        }
        foreach (array_keys($items) as $index) {
            $rest  = $items;
            $first = array_splice($rest, $index, 1);
            foreach (self::orders($rest) as $order) {
                yield [...$first, ...$order];
            }
        }
    }
}
