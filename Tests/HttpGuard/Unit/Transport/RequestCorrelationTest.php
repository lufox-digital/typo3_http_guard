<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\LifecyclePolicy;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\OfflineCurlMultiHandler;
use Netresearch\HttpGuard\Transport\ObservedRequest;
use Netresearch\HttpGuard\Transport\RequestEnvelope;
use PHPUnit\Framework\Attributes\DataProvider;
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
                ['https://public.example:443', 'allow:-', 'deny:redirect_forbidden'],
                ['https://public.example:443', 'allow:-', 'deny:redirect_forbidden'],
                ['https://public.example:443', 'allow:-', 'deny:transport_unsupported'],
                ['https://public.example:443', 'deny:address_forbidden'],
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
        self::assertSame([$seen->correlationId], array_column($policy->reporter->events, 'correlationId'));
        // The server is the one to which the request would have gone.
        self::assertSame([['https://other.example:443', 'deny:authority_mismatch']], $this->byIdentifier($policy));
    }

    /**
     * A handler of the project between those of the guard may repeat what has failed. A refused request stays refused
     * for the same reason, and the decision log names it once.
     *
     * @param array<string,mixed> $options
     * @param list<string>        $events
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('refusals')]
    public function testARefusalKeepsItsReasonWhenAHandlerRepeatsTheRequest(string $resolved, string $connected, array $options, string $reason, array $events): void
    {
        self::assertTrue(class_alias(OfflineCurlMultiHandler::class, CurlMultiHandler::class));
        $policy                             = new LifecyclePolicy();
        $policy->resolver->addresses        = [$resolved];
        OfflineCurlMultiHandler::$primaryIp = $connected;
        $attempts                           = 0;
        $repeat                             = Middleware::retry(
            static function (int $retries, RequestInterface $request, mixed $response, mixed $error) use (&$attempts): bool {
                ++$attempts;

                return $retries < 2 && $error instanceof GuzzleException;
            },
            static fn (): int => 0,
        );
        self::assertSame($reason, $this->refusal($this->client($policy, $repeat, new MockHandler()), $options));
        self::assertSame(3, $attempts);
        self::assertSame([['https://public.example:443', ...$events]], $this->byIdentifier($policy));
    }

    /** @return iterable<string,array{string,string,array<string,mixed>,string,list<string>}> */
    public static function refusals(): iterable
    {
        yield 'by an option, before the lookup' => ['8.8.8.8', '8.8.8.8', ['debug' => true], 'option_forbidden', ['deny:option_forbidden']];
        yield 'by the resolved address, before the transfer' => ['10.1.2.3', '10.1.2.3', [], 'address_forbidden', ['deny:address_forbidden']];
        yield 'by the connected address, after the answer' => ['8.8.8.8', '8.8.4.4', [], 'transport_unsupported', ['allow:-', 'deny:transport_unsupported']];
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
                ['https://public.example:443', 'allow:-', 'unverifiable:option_forbidden', 'would_deny:redirect_forbidden'],
                ['https://other.example:443', 'allow:-', 'unverifiable:option_forbidden'],
                ['https://public.example:443', 'would_deny:grant_invalid', 'unverifiable:option_forbidden'],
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
        self::assertSame([['https://public.example:443', 'would_deny:grant_invalid', 'unverifiable:proxy_unsupported']], $this->byIdentifier($policy));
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

    /** @param array<string,mixed> $options */
    private function refusal(Client $client, array $options = []): string
    {
        try {
            $client->request('GET', 'https://public.example/path', $options);
        } catch (PolicyException $error) {
            return $error->reasonCode();
        }

        return 'sent';
    }

    /** @return list<list<string>> the server and the events of each identifier, in the order in which the identifiers first appear */
    private function byIdentifier(LifecyclePolicy $policy): array
    {
        $events = [];
        foreach ($policy->reporter->events as $event) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{24}$/D', $event->correlationId);
            $server = $event->scheme . '://' . $event->host . ':' . $event->port;
            $events[$event->correlationId] ??= [$server];
            self::assertSame($events[$event->correlationId][0], $server, 'All events of a request name the same server');
            $events[$event->correlationId][] = $event->decision . ':' . ($event->reasonCode ?? '-');
        }

        return array_values($events);
    }
}
