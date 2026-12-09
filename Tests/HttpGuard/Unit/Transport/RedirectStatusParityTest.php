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
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\LifecyclePolicy;
use Netresearch\HttpGuard\Transport\{BoundaryMiddleware, InvocationRegistry, RuntimeSupport};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the genuine redirect middleware of the installed Guzzle major above the boundary.
 *
 * Guzzle 7 follows every 3xx response that carries Location, Guzzle 8 only 301, 302, 303, 307 and 308.
 * The boundary has to judge exactly the responses the installed major will follow.
 */
final class RedirectStatusParityTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/Fixtures/TransferLifecycleHarness.php';
    }

    /**
     * @param list<Response> $responses
     *
     * @return array{Client, MockHandler, LifecyclePolicy, InvocationRegistry}
     */
    private function client(array $responses, ?string $profile = null, bool $publicFetch = false): array
    {
        $policy      = new LifecyclePolicy($profile);
        $invocations = new InvocationRegistry();
        $boundary    = new BoundaryMiddleware(
            $policy->engine,
            $policy->config,
            $policy->registry,
            $policy->registry->newContext($profile !== null ? 'fixture' : null),
            $invocations,
            $publicFetch,
        );
        $mock  = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push($boundary, 'nr/http-guard-boundary');

        return [new Client(['handler' => $stack, 'http_errors' => false]), $mock, $policy, $invocations];
    }

    /**
     * Calibrates against the installed Guzzle: for each 3xx status, plain Guzzle shows whether it follows a
     * same-origin Location. The boundary has to refuse a forbidden target exactly for those statuses, so a
     * later release that follows more statuses or fewer fails here.
     */
    public function testTheBoundaryJudgesExactlyTheStatusesTheInstalledGuzzleFollows(): void
    {
        $followed   = [];
        $mismatches = [];
        foreach (range(300, 399) as $status) {
            $plain = new MockHandler([new Response($status, ['Location' => '/next']), new Response(200, [], 'second hop')]);
            (new Client(['handler' => HandlerStack::create($plain), 'http_errors' => false]))
                ->request('GET', 'https://public.example/path', ['allow_redirects' => true]);
            $follows = count($plain) === 0;
            if ($follows) {
                $followed[] = $status;
            }
            [$client, $mock, $policy] = $this->client([new Response($status, ['Location' => 'https://other.example/next']), new Response(200, [], 'second hop')]);
            try {
                $outcome = $client->request('GET', 'https://public.example/path', ['allow_redirects' => true])->getStatusCode();
            } catch (PolicyException $error) {
                $outcome = $error->reasonCode();
            }
            $events = array_column($policy->reporter->events, 'reasonCode');
            if ([$outcome, $events, count($mock)] !== ($follows ? ['redirect_forbidden', ['redirect_forbidden'], 1] : [$status, [], 1])) {
                $mismatches[] = $status;
            }
        }
        self::assertSame([], $mismatches);
        // What the two majors follow today, as documented.
        self::assertSame(RuntimeSupport::major() === 8 ? [301, 302, 303, 307, 308] : range(300, 399), $followed);
    }

    #[DataProvider('forbiddenTargets')]
    public function testNonStandardRedirectStatusNeverReachesAForbiddenSecondHop(
        int $status,
        string $location,
        ?string $profile,
        bool $publicFetch,
    ): void {
        [$client, $mock, $policy, $invocations] = $this->client(
            [new Response($status, ['Location' => $location]), new Response(200, [], 'second hop')],
            $profile,
            $publicFetch,
        );
        $options = ['allow_redirects' => true];
        if (!$publicFetch) {
            $options += ['headers' => ['X-Api-Key' => 'synthetic-credential'], 'body' => 'synthetic body'];
        }
        $method = $publicFetch || $profile !== null ? 'GET' : 'POST';
        try {
            $response = $client->request($method, 'https://public.example/path', $options);
            self::assertSame(8, RuntimeSupport::major(), 'Only Guzzle 8 returns this response unfollowed');
            self::assertSame($status, $response->getStatusCode());
            self::assertSame([], $policy->reporter->events);
        } catch (PolicyException $error) {
            self::assertSame(7, RuntimeSupport::major(), 'Only Guzzle 7 would follow this response');
            self::assertSame('redirect_forbidden', $error->reasonCode());
            self::assertSame(['redirect_forbidden'], array_column($policy->reporter->events, 'reasonCode'));
        }
        self::assertCount(1, $mock, 'The forbidden second hop must never be requested');
        self::assertSame(0, $invocations->activeCount());
    }

    /** @return iterable<string,array{int,string,?string,bool}> */
    public static function forbiddenTargets(): iterable
    {
        foreach ([300, 304, 305, 306, 309, 399] as $status) {
            yield $status . ' foreign origin' => [$status, 'https://other.example/next', null, false];
            yield $status . ' https downgrade' => [$status, 'http://public.example/next', null, false];
            yield $status . ' public fetch downgrade' => [$status, 'http://other.example/next', null, true];
            yield $status . ' endpoint without redirects' => [$status, '/next', 'none', false];
            yield $status . ' endpoint foreign origin' => [$status, 'https://other.example/next', 'same-origin', false];
        }
    }

    #[DataProvider('standardStatuses')]
    public function testStandardRedirectStatusToAForbiddenTargetIsRejectedOnEveryMajor(int $status): void
    {
        [$client, $mock, $policy] = $this->client(
            [new Response($status, ['Location' => 'https://other.example/next']), new Response(200, [], 'second hop')],
        );
        try {
            $client->request('POST', 'https://public.example/path', ['allow_redirects' => true, 'body' => 'synthetic body']);
            self::fail('A cross-origin redirect was followed or returned');
        } catch (PolicyException $error) {
            self::assertSame('redirect_forbidden', $error->reasonCode());
        }
        self::assertCount(1, $mock);
        self::assertSame(['redirect_forbidden'], array_column($policy->reporter->events, 'reasonCode'));
    }

    /** @return iterable<string,array{int}> */
    public static function standardStatuses(): iterable
    {
        foreach ([301, 302, 303, 307, 308] as $status) {
            yield (string) $status => [$status];
        }
    }

    public function testSameOriginNonStandardRedirectKeepsTheBehaviourOfTheInstalledMajor(): void
    {
        [$client, $mock, $policy] = $this->client(
            [new Response(300, ['Location' => '/next']), new Response(200, [], 'second hop')],
        );
        $response = $client->request('GET', 'https://public.example/path', ['allow_redirects' => true]);
        if (RuntimeSupport::major() === 7) {
            self::assertSame(200, $response->getStatusCode());
            self::assertCount(0, $mock);
            self::assertSame('https://public.example/next', (string) $mock->getLastRequest()?->getUri());
        } else {
            self::assertSame(300, $response->getStatusCode());
            self::assertCount(1, $mock);
        }
        self::assertSame([], $policy->reporter->events);
    }

    #[DataProvider('redirectStatuses')]
    public function testAMaximumOfZeroReturnsEveryRedirectResponseUnfollowedAndUnjudged(
        int $status,
        ?string $profile,
        bool $publicFetch,
    ): void {
        [$client, $mock, $policy, $invocations] = $this->client(
            [new Response($status, ['Location' => 'http://other.example/next']), new Response(200, [], 'second hop')],
            $profile,
            $publicFetch,
        );
        $response = $client->request('GET', 'https://public.example/path', ['allow_redirects' => ['max' => 0]]);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('http://other.example/next', $response->getHeaderLine('Location'));
        self::assertCount(1, $mock, 'Nothing may be followed with a maximum of zero');
        self::assertSame([], $policy->reporter->events);
        self::assertSame(0, $invocations->activeCount());
    }

    /** @return iterable<string,array{int,?string,bool}> */
    public static function redirectStatuses(): iterable
    {
        foreach ([300, 301, 302, 303, 304, 305, 307, 308, 399] as $status) {
            yield $status . ' default boundary' => [$status, null, false];
            yield $status . ' endpoint without redirects' => [$status, 'none', false];
            yield $status . ' public fetch' => [$status, null, true];
        }
    }

    public function testAMaximumOfOneStillJudgesTheFirstRedirectResponse(): void
    {
        [$client, $mock, $policy, $invocations] = $this->client(
            [new Response(302, ['Location' => 'https://other.example/next']), new Response(200, [], 'second hop')],
        );
        try {
            $client->request('GET', 'https://public.example/path', ['allow_redirects' => ['max' => 1]]);
            self::fail('A cross-origin redirect was followed or returned');
        } catch (PolicyException $error) {
            self::assertSame('redirect_forbidden', $error->reasonCode());
        }
        self::assertCount(1, $mock);
        self::assertSame(['redirect_forbidden'], array_column($policy->reporter->events, 'reasonCode'));
        self::assertSame(0, $invocations->activeCount());
    }

    #[DataProvider('statusesWithoutLocation')]
    public function testRedirectStatusWithoutLocationIsReturnedUntouched(int $status, ?string $profile): void
    {
        // Neither major follows a response without Location. A 304 to a conditional request is the common case.
        [$client, $mock, $policy, $invocations] = $this->client(
            [new Response($status, ['ETag' => '"v1"']), new Response(200, [], 'second hop')],
            $profile,
        );
        $response = $client->request('GET', 'https://public.example/path', [
            'allow_redirects' => true,
            'headers'         => ['If-None-Match' => '"v1"'],
        ]);
        self::assertSame($status, $response->getStatusCode());
        self::assertCount(1, $mock, 'A response without Location is never followed');
        self::assertSame([], $policy->reporter->events);
        self::assertSame(0, $invocations->activeCount());
    }

    /** @return iterable<string,array{int,?string}> */
    public static function statusesWithoutLocation(): iterable
    {
        foreach ([300, 301, 302, 303, 304, 307, 308] as $status) {
            yield $status . ' default boundary' => [$status, null];
            yield $status . ' endpoint without redirects' => [$status, 'none'];
        }
    }

    public function testDisabledRedirectsReturnNonStandardRedirectResponsesUntouched(): void
    {
        [$client, $mock, $policy] = $this->client(
            [new Response(300, ['Location' => 'http://other.example/next']), new Response(200, [], 'second hop')],
        );
        $response = $client->request('GET', 'https://public.example/path', ['allow_redirects' => false]);
        self::assertSame(300, $response->getStatusCode());
        self::assertCount(1, $mock);
        self::assertSame([], $policy->reporter->events);
    }
}
