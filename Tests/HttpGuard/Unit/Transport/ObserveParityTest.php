<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\LifecyclePolicy;
use Netresearch\HttpGuard\Transport\ObservedRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Observe mode has to report a request for the reason for which enforce mode refuses it, and still send it.
 * Whoever switches to enforce mode after a quiet time in observe mode must not lose a request to a check
 * that observe mode did not make.
 */
final class ObserveParityTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/Fixtures/TransferLifecycleHarness.php';
    }

    /**
     * @param Closure(callable):callable|null    $between a middleware between the two handlers of the guard
     * @param array<string,mixed>                $options
     * @param Closure(LifecyclePolicy):void|null $prepare
     */
    #[DataProvider('refusedRequests')]
    public function testObserveModeReportsARequestForTheReasonForWhichEnforceModeRefusesIt(
        string $reason,
        ?Closure $between = null,
        bool $publicFetch = false,
        string $url = 'https://public.example/path',
        array $options = [],
        ?string $profile = null,
        ?Closure $prepare = null,
    ): void {
        [$enforced, , $enforcedMock] = $this->send('enforce', $between, $publicFetch, $url, $options, $profile, $prepare);
        self::assertSame(['error:' . $reason, ['deny:' . $reason]], $enforced);
        self::assertCount(1, $enforcedMock, 'Enforce mode must not send the request');
        [$observed, $policy, $mock] = $this->send('observe', $between, $publicFetch, $url, $options, $profile, $prepare);
        self::assertSame(['200 sent', ['would_deny:' . $reason]], [$observed[0], $this->decisions($policy)]);
        self::assertCount(0, $mock, 'Observe mode has to send the request');
        self::assertArrayNotHasKey(ObservedRequest::OPTION, $mock->getLastOptions(), 'The record must not reach the handler');
    }

    /** @return iterable<string,array<string,mixed>> */
    public static function refusedRequests(): iterable
    {
        $uri = static fn (string $uri): Closure => Middleware::mapRequest(static fn (RequestInterface $request): RequestInterface => $request->withUri(new Uri($uri)));
        yield 'middleware changes the host' => ['reason' => 'authority_mismatch', 'between' => $uri('https://gateway.example/path')];
        yield 'middleware changes the port' => ['reason' => 'authority_mismatch', 'between' => $uri('https://public.example:8443/path')];
        yield 'middleware changes HTTPS to HTTP' => ['reason' => 'authority_mismatch', 'between' => $uri('http://public.example/path')];
        yield 'middleware builds a target that is not valid' => ['reason' => 'invalid_target', 'between' => $uri('https://user@public.example/path')];
        yield 'middleware adds a header to a Public Fetch request' => ['reason' => 'option_forbidden', 'between' => Middleware::mapRequest(static fn (RequestInterface $request): RequestInterface => $request->withHeader('Authorization', 'Basic fixture')), 'publicFetch' => true];
        yield 'middleware adds a body to a Public Fetch request' => ['reason' => 'option_forbidden', 'between' => Middleware::mapRequest(static fn (RequestInterface $request): RequestInterface => $request->withBody(Utils::streamFor('body'))), 'publicFetch' => true];
        yield 'middleware changes the method of a Public Fetch request' => ['reason' => 'option_forbidden', 'between' => Middleware::mapRequest(static fn (RequestInterface $request): RequestInterface => $request->withMethod('DELETE')), 'publicFetch' => true];
        yield 'middleware replaces the options' => ['reason' => 'grant_invalid', 'between' => static fn (callable $next): callable => static fn (RequestInterface $request, array $options): mixed => $next($request, ['timeout' => 3])];
        foreach (['grant', 'context', 'envelope', 'invocation'] as $reserved) {
            yield 'middleware sets the option ' . $reserved . ' of the guard' => ['reason' => 'grant_invalid', 'between' => static fn (callable $next): callable => static fn (RequestInterface $request, array $options): mixed => $next($request, ['nr_http_guard_' . $reserved => true] + $options)];
            yield 'caller sets the option ' . $reserved . ' of the guard' => ['reason' => 'grant_invalid', 'options' => ['nr_http_guard_' . $reserved => 'fixture']];
        }
        yield 'target that is not valid' => ['reason' => 'invalid_target', 'url' => 'https://user@public.example/path'];
        yield 'target that is not valid and a middleware that changes the host' => ['reason' => 'invalid_target', 'between' => $uri('https://gateway.example/path'), 'url' => 'https://user@public.example/path'];
        yield 'expired endpoint' => ['reason' => 'grant_invalid', 'profile' => 'expiring', 'prepare' => static function (LifecyclePolicy $policy): void {
            $policy->clock->seconds = 1;
        }];
        yield 'other origin than the endpoint' => ['reason' => 'endpoint_mismatch', 'url' => 'https://other.example/path', 'profile' => 'same-origin'];
        yield 'forbidden address' => ['reason' => 'address_forbidden', 'prepare' => static function (LifecyclePolicy $policy): void {
            $policy->resolver->addresses = ['10.1.2.3'];
        }];
    }

    /** A middleware between the two handlers may do what does not change the target. */
    public function testObserveModeReportsNothingForAMiddlewareThatEnforceModeAccepts(): void
    {
        $log     = [];
        $between = static function (callable $next) use (&$log): callable {
            return static function (RequestInterface $request, array $options) use ($next, &$log): mixed {
                $log[] = $request->getMethod();

                return $next($request->withHeader('X-Trace', 'fixture')->withUri($request->getUri()->withQuery('signature=fixture')), ['timeout' => 3] + $options);
            };
        };
        [$observed, $policy, $mock] = $this->send('observe', $between);
        self::assertSame('200 sent', $observed[0]);
        self::assertSame(['allow:-'], $this->decisions($policy));
        self::assertSame(['GET'], $log);
        self::assertSame('signature=fixture', $mock->getLastRequest()?->getUri()->getQuery());
    }

    /**
     * Public Fetch accepts only a handler stack of its own. A stack that a middleware exchanges is reported with
     * the options, as enforce mode refuses it when it checks them.
     */
    public function testObserveModeReportsAnExchangedHandlerStack(): void
    {
        $between                    = static fn (callable $next): callable => static fn (RequestInterface $request, array $options): mixed => $next($request, ['handler' => new HandlerStack()] + $options);
        [$enforced]                 = $this->send('enforce', $between);
        [$observed, $policy, $mock] = $this->send('observe', $between);
        self::assertSame(['error:option_forbidden', ['deny:option_forbidden']], $enforced);
        self::assertSame(['200 sent', ['allow:-', 'unverifiable:option_forbidden']], [$observed[0], $this->decisions($policy)]);
        self::assertCount(0, $mock);
    }

    /** Enforce mode never receives the redirect of a request that it refuses. Observe mode reports the request alone. */
    public function testTheRedirectOfARequestThatAMiddlewareChangesIsNotJudged(): void
    {
        $between = Middleware::mapRequest(static fn (RequestInterface $request): RequestInterface => $request->getUri()->getPath() === '/path'
            ? $request->withUri(new Uri('https://gateway.example/path'))
            : $request);
        $responses                  = [new Response(302, ['Location' => 'https://other.example/next']), new Response(200, [], 'second hop')];
        [$observed, $policy, $mock] = $this->send('observe', $between, options: ['allow_redirects' => true], responses: $responses);
        self::assertSame('200 second hop', $observed[0]);
        self::assertSame(['would_deny:authority_mismatch', 'allow:-'], $this->decisions($policy));
        self::assertCount(0, $mock);
    }

    /**
     * @param Closure(callable):callable|null    $between
     * @param array<string,mixed>                $options
     * @param Closure(LifecyclePolicy):void|null $prepare
     * @param list<Response>|null                $responses null for one response with the body "sent"
     *
     * @return array{array{string,list<string>},LifecyclePolicy,MockHandler}
     */
    private function send(
        string $mode,
        ?Closure $between = null,
        bool $publicFetch = false,
        string $url = 'https://public.example/path',
        array $options = [],
        ?string $profile = null,
        ?Closure $prepare = null,
        ?array $responses = null,
    ): array {
        $policy = new LifecyclePolicy($profile === 'expiring' ? 'same-origin' : $profile, $profile === 'expiring', $mode);
        $pair   = (new GuardedClientFactory($policy->engine, $policy->config, $policy->registry))->middlewarePair($profile !== null ? 'fixture' : null, $publicFetch);
        if ($mode === 'enforce') {
            // A request that a check lets through by mistake ends here and never in the network.
            $policy->resolver->addresses = [];
        }
        if ($prepare instanceof Closure) {
            $prepare($policy);
        }
        $mock  = new MockHandler($responses ?? [new Response(200, [], 'sent')]);
        $stack = HandlerStack::create($mock);
        $stack->push($pair->boundary, 'nr/http-guard-boundary');
        if ($between instanceof Closure) {
            $stack->push($between, 'fixture');
        }
        $stack->push($pair->terminal, 'nr/http-guard-terminal');
        $client = new Client(['handler' => $stack, 'http_errors' => false, 'allow_redirects' => false]);
        try {
            $response = $client->send(new Request('GET', $url, ['User-Agent' => 'fixture']), $options);
            $outcome  = $response->getStatusCode() . ' ' . $response->getBody();
        } catch (PolicyException $error) {
            $outcome = 'error:' . $error->reasonCode();
        }

        return [[$outcome, $this->decisions($policy)], $policy, $mock];
    }

    /** @return list<string> */
    private function decisions(LifecyclePolicy $policy): array
    {
        return array_map(static fn (DecisionEvent $event): string => $event->decision . ':' . ($event->reasonCode ?? '-'), $policy->reporter->events);
    }
}
