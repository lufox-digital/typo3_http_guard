<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\LifecyclePolicy;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\OfflineCurlMultiHandler;
use Netresearch\HttpGuard\Transport\ObservedRequest;
use Netresearch\HttpGuard\Transport\RequestEnvelope;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/** One request can cause several events. A reader of the log finds them by their common identifier. */
final class RequestCorrelationTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/Fixtures/TransferLifecycleHarness.php';
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheEventsOfARequestInEnforceModeShareAnIdentifier(): void
    {
        self::assertTrue(class_alias(OfflineCurlMultiHandler::class, CurlMultiHandler::class));
        $policy = new LifecyclePolicy();
        $client = (new GuardedClientFactory($policy->engine, $policy->config, $policy->registry))->createTransport()->client;
        // The answer leads to another host, which only the boundary finds out.
        OfflineCurlMultiHandler::$duringInvoke = static function (OfflineCurlMultiHandler $handler): void {
            $handler->response = new Response(302, ['Location' => 'https://other.example/']);
        };
        self::assertSame(['redirect_forbidden', 'redirect_forbidden'], [$this->refusal($client), $this->refusal($client)]);
        // The connected address is checked while the transfer runs.
        OfflineCurlMultiHandler::$primaryIp = '8.8.4.4';
        self::assertSame('transport_unsupported', $this->refusal($client));
        // The lookup of the address fails before the transfer starts.
        $policy->resolver->addresses = ['10.1.2.3'];
        self::assertSame('address_forbidden', $this->refusal($client));
        self::assertSame(
            [
                ['allow:-', 'deny:redirect_forbidden'],
                ['allow:-', 'deny:redirect_forbidden'],
                ['allow:-', 'deny:transport_unsupported'],
                ['deny:address_forbidden'],
            ],
            $this->byIdentifier($policy),
        );
    }

    public function testARequestThatTheTerminalRefusesKeepsTheIdentifierOfTheBoundary(): void
    {
        $policy  = new LifecyclePolicy();
        $seen    = null;
        $between = static function (callable $next) use (&$seen): callable {
            return static function (RequestInterface $request, array $options) use ($next, &$seen): mixed {
                $seen = $options['nr_http_guard_envelope'];

                return $next($request->withUri(new Uri('https://other.example/')), $options);
            };
        };
        self::assertSame('authority_mismatch', $this->refusal($this->client($policy, $between, new MockHandler())));
        self::assertInstanceOf(RequestEnvelope::class, $seen);
        self::assertMatchesRegularExpression('/^[0-9a-f]{24}$/D', (string) $seen->correlationId);
        self::assertSame([[$seen->correlationId, 'deny']], array_map(static fn (DecisionEvent $event): array => [$event->correlationId, $event->decision], $policy->reporter->events));
    }

    /** A redirect that is followed is a request of its own. */
    public function testTheEventsOfARequestInObserveModeShareAnIdentifier(): void
    {
        $policy   = new LifecyclePolicy(mode: 'observe');
        $exchange = static fn (callable $next): callable => static fn (RequestInterface $request, array $options): mixed => $next($request, ['handler' => new HandlerStack()] + $options);
        $client   = $this->client($policy, $exchange, new MockHandler([new Response(302, ['Location' => 'https://other.example/']), new Response(200), new Response(200)]));
        $client->request('GET', 'https://public.example/path');
        // The boundary refuses this one in enforce mode; the terminal still checks its options.
        $client->request('GET', 'https://public.example/path', ['nr_http_guard_grant' => 'fixture']);
        self::assertSame(
            [
                ['allow:-', 'unverifiable:option_forbidden', 'would_deny:redirect_forbidden'],
                ['allow:-', 'unverifiable:option_forbidden'],
                ['would_deny:grant_invalid', 'unverifiable:option_forbidden'],
            ],
            $this->byIdentifier($policy),
        );
    }

    /** A middleware that drops the options of the guard also drops the identifier. The terminal then uses one of its own. */
    public function testTheEventsOfARequestWhoseOptionsAreLostShareAnIdentifier(): void
    {
        $policy = new LifecyclePolicy(mode: 'observe');
        $lose   = static fn (callable $next): callable => static fn (RequestInterface $request, array $options): mixed => $next($request, ['proxy' => 'http://proxy.example'] + array_diff_key($options, [ObservedRequest::OPTION => true]));
        $this->client($policy, $lose, new MockHandler([new Response(200)]))->request('GET', 'https://public.example/path');
        self::assertSame([['would_deny:grant_invalid', 'unverifiable:proxy_unsupported']], $this->byIdentifier($policy));
    }

    private function client(LifecyclePolicy $policy, callable $between, MockHandler $mock): Client
    {
        $pair  = (new GuardedClientFactory($policy->engine, $policy->config, $policy->registry))->middlewarePair();
        $stack = HandlerStack::create($mock);
        $stack->push($pair->boundary);
        $stack->push($between);
        $stack->push($pair->terminal);

        return new Client(['handler' => $stack]);
    }

    private function refusal(Client $client): string
    {
        try {
            $client->request('GET', 'https://public.example/path');
        } catch (PolicyException $error) {
            return $error->reasonCode();
        }

        return 'sent';
    }

    /** @return list<list<string>> the events of each identifier, in the order in which the identifiers first appear */
    private function byIdentifier(LifecyclePolicy $policy): array
    {
        $events = [];
        foreach ($policy->reporter->events as $event) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{24}$/D', $event->correlationId);
            $events[$event->correlationId][] = $event->decision . ':' . ($event->reasonCode ?? '-');
        }

        return array_values($events);
    }
}
