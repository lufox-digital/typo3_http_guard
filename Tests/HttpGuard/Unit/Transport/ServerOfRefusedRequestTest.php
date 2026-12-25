<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\LifecyclePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Whoever reads that a request was refused has to find the code that sends it. The server is the best trace. */
final class ServerOfRefusedRequestTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/Fixtures/TransferLifecycleHarness.php';
    }

    /** @param array<string,mixed> $options */
    #[DataProvider('requests')]
    public function testTheEventNamesTheServerIfTheUrlNamesOne(string $url, array $options, string $reason, ?string $server): void
    {
        foreach (['enforce' => 'deny', 'observe' => 'would_deny'] as $mode => $decision) {
            $policy = new LifecyclePolicy(mode: $mode);
            $this->send($policy, $this->client($policy), $url, $options);
            self::assertSame([[$decision, $reason, $server]], $this->events($policy), $mode);
        }
    }

    /** @return iterable<string,array{string,array<string,mixed>,string,string|null}> */
    public static function requests(): iterable
    {
        yield 'option of the guard' => ['https://public.example/path', ['nr_http_guard_grant' => 'fixture'], 'grant_invalid', 'https://public.example:443'];
        yield 'own port' => ['http://public.example:8080/path', ['nr_http_guard_grant' => 'fixture'], 'grant_invalid', 'http://public.example:8080'];
        yield 'header of another host' => ['https://public.example/path', ['headers' => ['Host' => 'other.example']], 'authority_mismatch', 'https://public.example:443'];
        yield 'user name in the URL' => ['https://user@public.example/path', [], 'invalid_target', null];
        yield 'another scheme' => ['gopher://public.example/path', [], 'scheme_forbidden', null];
    }

    public function testTheEventOfAnExpiredProfileNamesTheServer(): void
    {
        foreach (['enforce' => 'deny', 'observe' => 'would_deny'] as $mode => $decision) {
            $policy                 = new LifecyclePolicy(expiring: true, mode: $mode);
            $client                 = $this->client($policy, 'fixture');
            $policy->clock->seconds = 5;
            $this->send($policy, $client, 'https://public.example/path');
            self::assertSame([[$decision, 'grant_invalid', 'https://public.example:443']], $this->events($policy), $mode);
        }
    }

    private function client(LifecyclePolicy $policy, ?string $endpoint = null): Client
    {
        $pair  = (new GuardedClientFactory($policy->engine, $policy->config, $policy->registry))->middlewarePair($endpoint);
        $stack = HandlerStack::create(new MockHandler([new Response(200)]));
        $stack->push($pair->boundary);
        $stack->push($pair->terminal);

        return new Client(['handler' => $stack]);
    }

    /** @param array<string,mixed> $options */
    private function send(LifecyclePolicy $policy, Client $client, string $url, array $options = []): void
    {
        $sent = false;
        try {
            $sent = $client->request('GET', $url, $options)->getStatusCode() === 200;
        } catch (PolicyException) {
        }
        self::assertSame($policy->config->mode === 'observe', $sent, 'Only observe mode sends a request that it would refuse');
    }

    /** @return list<array{string,string|null,string|null}> */
    private function events(LifecyclePolicy $policy): array
    {
        return array_map(
            static fn (DecisionEvent $event): array => [$event->decision, $event->reasonCode, $event->host === null ? null : $event->scheme . '://' . $event->host . ':' . $event->port],
            $policy->reporter->events,
        );
    }
}
