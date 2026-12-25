<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use ArrayObject;
use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\{ConnectException, TooManyRedirectsException};
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\{Create, FulfilledPromise, PromiseInterface, Utils};
use GuzzleHttp\Psr7\{Request, Response};
use GuzzleHttp\RedirectMiddleware;
use Netresearch\HttpGuard\Client\{ClientStackConfiguration, ClientStackProviderInterface, GuardedClientFactory};
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\LifecyclePolicy;
use Netresearch\HttpGuard\Transport\{BoundaryMiddleware, InvocationRegistry, ObservedRequest, RuntimeSupport, TerminalGuardMiddleware};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;
use WeakReference;

/**
 * Observe mode has to report every redirect response that enforce mode refuses, without changing what
 * the caller receives. The genuine redirect middleware of the installed Guzzle major runs above the
 * guard, as in production.
 */
final class ObserveRedirectTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/Fixtures/TransferLifecycleHarness.php';
    }

    /** @param string $secondHop event of the terminal for the request that follows the redirect */
    #[DataProvider('refusedRedirects')]
    public function testObserveModeReportsARefusedRedirectAndStillFollowsIt(
        string $location,
        ?string $profile,
        bool $publicFetch,
        string $secondHop,
    ): void {
        $responses                = static fn (): array => [new Response(302, ['Location' => $location]), new Response(200, [], 'second hop')];
        [$client, $mock, $policy] = $this->observedClient($responses(), $profile, $publicFetch);
        $response                 = $client->request('GET', 'https://public.example/path', ['allow_redirects' => true]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('second hop', (string) $response->getBody());
        self::assertCount(0, $mock, 'Observe mode has to follow the redirect');
        self::assertSame($this->plainOutcome($responses(), ['allow_redirects' => true]), ['200 second hop', 0]);
        self::assertSame(['allow:-', 'would_deny:redirect_forbidden', $secondHop], $this->events($policy));
    }

    /** @return iterable<string,array{string,?string,bool,string}> */
    public static function refusedRedirects(): iterable
    {
        yield 'other origin' => ['https://other.example/next', null, false, 'allow:-'];
        yield 'HTTPS to HTTP on the same host' => ['http://public.example/next', null, false, 'allow:-'];
        yield 'endpoint without redirects' => ['/next', 'none', false, 'allow:-'];
        yield 'endpoint with same-origin redirects leaving the origin' => ['https://other.example/next', 'same-origin', false, 'would_deny:endpoint_mismatch'];
        yield 'Public Fetch from HTTPS to HTTP' => ['http://other.example/next', null, true, 'allow:-'];
        yield 'backslash in Location' => ['/next\part', null, false, 'allow:-'];
    }

    /**
     * @param int|null $requests null: Guzzle 8 refuses the option before sending, Guzzle 7 sends one request
     */
    #[DataProvider('acceptedResponses')]
    public function testObserveModeReportsNothingForResponsesEnforceModeAccepts(
        int $status,
        string $location,
        mixed $redirects,
        bool $publicFetch,
        ?int $requests,
    ): void {
        $requests ??= RuntimeSupport::major() === 8 ? 0 : 1;
        $responses                = static fn (): array => [new Response($status, ['Location' => $location]), new Response(200, [], 'second hop')];
        [$client, $mock, $policy] = $this->observedClient($responses(), null, $publicFetch);
        $outcome                  = $this->outcome(static fn () => $client->request('GET', 'https://public.example/path', ['allow_redirects' => $redirects]));
        self::assertSame($this->plainOutcome($responses(), ['allow_redirects' => $redirects]), [$outcome, count($mock)]);
        self::assertCount(2 - $requests, $mock);
        self::assertSame(array_fill(0, $requests, 'allow:-'), $this->events($policy));
    }

    /** @return iterable<string,array{int,string,mixed,bool,?int}> */
    public static function acceptedResponses(): iterable
    {
        yield 'same-origin redirect' => [302, '/next', true, false, 2];
        yield 'same-origin redirect to an anchor' => [302, '/next#part', true, false, 2];
        yield 'Public Fetch to another HTTPS origin' => [302, 'https://other.example/next', true, true, 2];
        yield 'redirects switched off' => [302, 'https://other.example/next', false, false, 1];
        yield 'maximum of zero' => [302, 'https://other.example/next', ['max' => 0], false, 1];
        yield 'maximum of null' => [302, 'https://other.example/next', ['max' => null], false, null];
        yield 'ordinary response with Location' => [200, 'https://other.example/next', true, false, 1];
    }

    /**
     * The native handler returns a settled promise for a synchronous request. A callback of the guard on that
     * promise would wait in Guzzle's queue, which these calls never run, and would keep the request and the
     * response until the process ends. MockHandler runs the queue itself and cannot show this.
     *
     * @param Closure(Client,HandlerStack): ResponseInterface $send
     */
    #[DataProvider('callsThatFollowNoRedirect')]
    public function testACallThatFollowsNoRedirectLeavesNothingInTheQueue(Closure $send): void
    {
        $policy   = new LifecyclePolicy(null, false, 'observe');
        $stack    = $this->settledRedirect($policy);
        $response = $send(new Client(['handler' => $stack]), $stack);
        self::assertSame(302, $response->getStatusCode());
        self::assertTrue(Utils::queue()->isEmpty());
        $kept = WeakReference::create($response);
        unset($response);
        self::assertNull($kept->get(), 'Observe mode keeps the response of a finished call');
        self::assertSame(['allow:-'], $this->events($policy));
    }

    /** @return iterable<string,array{Closure(Client,HandlerStack): ResponseInterface}> */
    public static function callsThatFollowNoRedirect(): iterable
    {
        yield 'PSR-18' => [static fn (Client $client): ResponseInterface => $client->sendRequest(new Request('GET', 'https://public.example/path'))];
        yield 'Guzzle without redirects' => [static fn (Client $client): ResponseInterface => $client->request('GET', 'https://public.example/path', ['allow_redirects' => false, 'http_errors' => false])];
        yield 'Guzzle with a maximum of zero' => [static fn (Client $client): ResponseInterface => $client->request('GET', 'https://public.example/path', ['allow_redirects' => ['max' => 0], 'http_errors' => false])];
        yield 'handler stack without a client, which sets no option' => [static fn (Client $client, HandlerStack $stack): ResponseInterface => $stack(new Request('GET', 'https://public.example/path'), [])->wait()];
    }

    /**
     * Guzzle runs its queue only for a promise that is still pending. After a synchronous request that failed there is none.
     *
     * @param array<string,mixed> $options
     */
    #[DataProvider('redirectSettingsOfAFailedCall')]
    public function testACallThatFailsAtOnceLeavesNothingInTheQueue(array $options): void
    {
        $policy  = new LifecyclePolicy(null, false, 'observe');
        $request = new Request('GET', 'https://public.example/path');
        $failure = new ConnectException('No connection', $request);
        $client  = new Client(['handler' => $this->settledStack($policy, static fn (): PromiseInterface => Create::rejectionFor($failure))]);
        try {
            $client->send($request, $options);
            self::fail('The failure was lost');
        } catch (ConnectException $received) {
            self::assertSame($failure, $received);
        }
        self::assertTrue(Utils::queue()->isEmpty());
        self::assertSame(['allow:-'], $this->events($policy));
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function redirectSettingsOfAFailedCall(): iterable
    {
        yield 'defaults of Guzzle' => [[]];
        yield 'defaults of TYPO3' => [['allow_redirects' => ['max' => 5, 'strict' => false, 'referer' => false, 'protocols' => ['http', 'https']]]];
        yield 'no redirects' => [['allow_redirects' => false]];
    }

    /** Enforce mode refuses these settings. Guzzle 7 follows no redirect with them, and Guzzle 8 sends no request. */
    #[DataProvider('emptyRedirectSettings')]
    public function testAnEmptyRedirectSettingLeavesNothingInTheQueue(mixed $setting): void
    {
        $policy  = new LifecyclePolicy(null, false, 'observe');
        $client  = new Client(['handler' => $this->settledRedirect($policy)]);
        $outcome = $this->outcome(static fn () => $client->request('GET', 'https://public.example/path', ['allow_redirects' => $setting, 'http_errors' => false]));
        // Before the plain request, which runs the queue. The error middleware of Guzzle would run it, too.
        self::assertTrue(Utils::queue()->isEmpty());
        self::assertSame($this->plainOutcome([new Response(302, ['Location' => 'https://other.example/next'])], ['allow_redirects' => $setting])[0], $outcome);
        // The option check of enforce mode refuses the setting itself. No redirect is reported.
        self::assertSame(RuntimeSupport::major() === 8 ? [] : ['allow:-', 'unverifiable:redirect_forbidden'], $this->events($policy));
    }

    /** @return iterable<string,array{mixed}> */
    public static function emptyRedirectSettings(): iterable
    {
        yield 'zero' => [0];
        yield 'an empty string' => [''];
        yield 'a maximum of "0"' => [['max' => '0']];
        yield 'a maximum of false' => [['max' => false]];
        yield 'an empty string as maximum' => [['max' => '']];
    }

    private function settledRedirect(LifecyclePolicy $policy): HandlerStack
    {
        return $this->settledStack($policy, static fn (): PromiseInterface => new FulfilledPromise(new Response(302, ['Location' => 'https://other.example/next'])));
    }

    /**
     * The guard above a handler that answers at once, like the native handler for a synchronous request.
     *
     * @param Closure(): PromiseInterface $handler
     */
    private function settledStack(LifecyclePolicy $policy, Closure $handler): HandlerStack
    {
        $pair  = (new GuardedClientFactory($policy->engine, $policy->config, $policy->registry))->middlewarePair(null, false);
        $stack = HandlerStack::create($handler);
        $stack->push($pair->boundary, 'nr/http-guard-boundary');
        $stack->push($pair->terminal, 'nr/http-guard-terminal');
        Utils::queue()->run();

        return $stack;
    }

    public function testStatus300IsReportedOnlyWhereTheInstalledGuzzleFollowsIt(): void
    {
        $responses                = static fn (): array => [new Response(300, ['Location' => 'https://other.example/next']), new Response(200, [], 'second hop')];
        [$client, $mock, $policy] = $this->observedClient($responses());
        $response                 = $client->request('GET', 'https://public.example/path', ['allow_redirects' => true]);
        self::assertSame(
            $this->plainOutcome($responses(), ['allow_redirects' => true]),
            [$response->getStatusCode() . ' ' . $response->getBody(), count($mock)],
        );
        if (RuntimeSupport::major() === 8) {
            self::assertSame(300, $response->getStatusCode());
            self::assertSame(['allow:-'], $this->events($policy));
        } else {
            self::assertSame(200, $response->getStatusCode());
            self::assertSame(['allow:-', 'would_deny:redirect_forbidden', 'allow:-'], $this->events($policy));
        }
    }

    public function testASecondRedirectThatLeavesTheOriginIsReportedAfterTheSecondRequest(): void
    {
        [$client, $mock, $policy] = $this->observedClient([
            new Response(302, ['Location' => '/next']),
            new Response(302, ['Location' => 'https://other.example/last']),
            new Response(200, [], 'third hop'),
        ]);
        $response = $client->request('GET', 'https://public.example/path', ['allow_redirects' => true]);
        self::assertSame('third hop', (string) $response->getBody());
        self::assertCount(0, $mock);
        self::assertSame(['allow:-', 'allow:-', 'would_deny:redirect_forbidden', 'allow:-'], $this->events($policy));
    }

    public function testAFailingReporterDoesNotChangeWhatTheCallerReceives(): void
    {
        [$client, $mock, $policy]       = $this->observedClient([new Response(302, ['Location' => 'https://other.example/next']), new Response(200, [], 'second hop')]);
        $policy->reporter->duringReport = static function (DecisionEvent $event): void {
            if ($event->decision === 'would_deny') {
                throw new RuntimeException('reporter failure');
            }
        };
        $response = $client->request('GET', 'https://public.example/path', ['allow_redirects' => true]);
        self::assertSame('second hop', (string) $response->getBody());
        self::assertCount(0, $mock);
        self::assertSame(['allow:-', 'would_deny:redirect_forbidden', 'allow:-'], $this->events($policy));
    }

    public function testAnUnusableLocationFailsAsWithoutTheGuard(): void
    {
        $responses                = static fn (): array => [new Response(302, ['Location' => 'https://other.example:99999/next']), new Response(200, [], 'second hop')];
        [$client, $mock, $policy] = $this->observedClient($responses());
        $outcome                  = $this->outcome(static fn () => $client->request('GET', 'https://public.example/path', ['allow_redirects' => true]));
        self::assertSame($this->plainOutcome($responses(), ['allow_redirects' => true]), [$outcome, count($mock)]);
        self::assertSame(['allow:-', 'would_deny:redirect_forbidden'], $this->events($policy));
    }

    /**
     * Enforce mode refuses a request that the normalizer refuses before it is sent. In observe mode the
     * terminal reports that refusal, and the boundary does not judge the redirect of that request again.
     */
    public function testARequestTheNormalizerRefusesIsReportedOnceAndItsRedirectIsNotJudged(): void
    {
        $responses                = static fn (): array => [new Response(302, ['Location' => 'https://other.example/next']), new Response(200, [], 'second hop')];
        [$client, $mock, $policy] = $this->observedClient($responses());
        $response                 = $client->request('GET', 'https://user@public.example/path', ['allow_redirects' => true]);
        self::assertSame('second hop', (string) $response->getBody());
        self::assertCount(0, $mock, 'Observe mode has to follow the redirect');
        self::assertSame($this->plainOutcome($responses(), ['allow_redirects' => true]), ['200 second hop', 0]);
        self::assertSame(['would_deny:invalid_target', 'allow:-'], $this->events($policy));
        self::assertSame(['deny:invalid_target'], $this->boundaryEvents('enforce', $responses(), null, false, ['allow_redirects' => true], 'https://user@public.example/path')[0]);
    }

    /**
     * A failure of the check other than a refusal, here a response whose Location header the check
     * cannot read, ends the check on its branch of the handler's promise. Nothing reaches the caller,
     * who receives what plain Guzzle returns, and nothing is reported for the redirect.
     */
    public function testAFailureOfTheCheckOtherThanARefusalChangesNothingForTheCaller(): void
    {
        $reads     = new ArrayObject();
        $responses = static fn (): array => [
            new class (302, ['Location' => 'https://other.example/next'], $reads) extends Response {
                /** @param array<string,string> $headers */
                public function __construct(int $status, array $headers, private readonly ArrayObject $reads)
                {
                    parent::__construct($status, $headers);
                }

                /** The boundary reads the header list; Guzzle's redirect middleware reads the header line. */
                public function getHeader($header): array
                {
                    if (strtolower($header) === 'location') {
                        $this->reads->append($header);
                        throw new RuntimeException('The Location header cannot be read');
                    }

                    return parent::getHeader($header);
                }

                public function getHeaderLine($header): string
                {
                    return implode(', ', parent::getHeader($header));
                }
            },
            new Response(200, [], 'second hop'),
        ];
        [$client, $mock, $policy] = $this->observedClient($responses());
        $response                 = $client->request('GET', 'https://public.example/path', ['allow_redirects' => true]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('second hop', (string) $response->getBody());
        self::assertCount(0, $mock, 'Observe mode has to follow the redirect');
        self::assertCount(1, $reads, 'The check has to fail on the Location header');
        self::assertSame(['allow:-', 'allow:-'], $this->events($policy));
        self::assertSame($this->plainOutcome($responses(), ['allow_redirects' => true]), ['200 second hop', 0]);
        self::assertCount(1, $reads, 'Plain Guzzle reads only the header line');
    }

    public function testDisabledModeNeitherJudgesNorReportsRedirects(): void
    {
        [$client, $mock, $policy] = $this->observedClient(
            [new Response(302, ['Location' => 'http://other.example/next']), new Response(200, [], 'second hop')],
            null,
            false,
            'disabled',
        );
        $response = $client->request('GET', 'https://public.example/path', ['allow_redirects' => true]);
        self::assertSame('second hop', (string) $response->getBody());
        self::assertCount(0, $mock);
        self::assertSame([], $this->events($policy));
    }

    /**
     * Observe mode predicts enforce mode: for every combination the boundary reports in observe mode
     * the refusals it raises in enforce mode, and the caller receives what plain Guzzle returns.
     */
    public function testObserveModeReportsExactlyTheRedirectRefusalsOfEnforceMode(): void
    {
        $mismatches = [];
        $cases      = 0;
        foreach ([300, 301, 302, 303, 304, 305, 307, 308, 399] as $status) {
            foreach (['/next', 'https://other.example/next', 'http://public.example/next', 'http://other.example/next', '/next#part', ['/one', '/two']] as $location) {
                foreach ([[null, false], ['none', false], ['same-origin', false], [null, true]] as [$profile, $publicFetch]) {
                    foreach ([true, false, ['max' => 0], ['max' => 1], ['max' => null], ['strict' => true]] as $redirects) {
                        ++$cases;
                        $responses = static fn (): array => [new Response($status, ['Location' => $location]), new Response(200, [], 'second hop')];
                        $options   = ['allow_redirects' => $redirects];
                        $enforced  = $this->boundaryEvents('enforce', $responses(), $profile, $publicFetch, $options);
                        $observed  = $this->boundaryEvents('observe', $responses(), $profile, $publicFetch, $options);
                        $plain     = $this->plainOutcome($responses(), $options);
                        $expected  = array_map(static fn (string $event): string => str_replace('deny:', 'would_deny:', $event), $enforced[0]);
                        if ($observed[0] !== $expected || [$observed[1], $observed[2]] !== $plain) {
                            $mismatches[] = json_encode([$status, $location, $profile, $publicFetch, $redirects, $enforced[0], $observed, $plain]);
                        }
                    }
                }
            }
        }
        self::assertSame(1296, $cases);
        self::assertSame([], $mismatches);
    }

    /**
     * Enforce mode switches redirects off by default for a client of an endpoint whose profile forbids them,
     * and returns a redirect response unfollowed without refusing anything. Observe mode follows as Guzzle
     * does by default and reports nothing for it. A setting of the client or of the request is judged.
     *
     * @param array<string,mixed> $clientOptions
     * @param array<string,mixed> $requestOptions
     * @param list<string>        $events
     */
    #[DataProvider('redirectSettingsOfAnEndpointWithoutRedirects')]
    public function testObserveModeReportsARedirectOfAnEndpointWithoutRedirectsOnlyWhereEnforceModeRefusesIt(
        array $clientOptions,
        array $requestOptions,
        array $events,
    ): void {
        $policy = new LifecyclePolicy('none', false, 'observe');
        $mock   = new MockHandler([new Response(302, ['Location' => '/next']), new Response(200, [], 'second hop')]);
        $client = $this->factoryClient($policy, $mock, $clientOptions);
        self::assertSame('200 second hop', $this->outcome(static fn () => $client->request('GET', 'https://public.example/path', $requestOptions)));
        self::assertCount(0, $mock, 'Observe mode has to follow the redirect');
        self::assertSame($events, $this->events($policy));
    }

    /** @return iterable<string,array{array<string,mixed>,array<string,mixed>,list<string>}> */
    public static function redirectSettingsOfAnEndpointWithoutRedirects(): iterable
    {
        yield 'default of the client' => [[], [], ['allow:-', 'allow:-']];
        yield 'set by the request' => [[], ['allow_redirects' => true], ['allow:-', 'would_deny:redirect_forbidden', 'allow:-']];
        yield 'maximum set by the request' => [[], ['allow_redirects' => ['max' => 2]], ['allow:-', 'would_deny:redirect_forbidden', 'allow:-']];
        yield 'set by the client' => [['allow_redirects' => true], [], ['allow:-', 'would_deny:redirect_forbidden', 'allow:-']];
    }

    /** @param int|null $enforced the maximum of enforce mode, null when both modes have the same or no guard judges it */
    #[DataProvider('clientsWithoutRedirectSetting')]
    public function testOnlyAClientThatEnforceModeLetsFollowLessGetsTheObservedDefault(?string $profile, string $mode, int $maximum, ?int $enforced): void
    {
        $policy = new LifecyclePolicy($profile, false, $mode, $maximum);
        $mock   = new MockHandler([new Response(200), new Response(200)]);
        $client = $this->factoryClient($policy, $mock, [], $profile !== null);
        $client->request('GET', 'https://public.example/path');
        $setting = $mock->getLastOptions()['allow_redirects'] ?? null;
        self::assertSame($enforced, ObservedRequest::redirectsInEnforceMode($setting)['max'] ?? null);
        // Guzzle completes the setting as it completes its own default.
        self::assertSame(5, $setting['max'] ?? null);
        $client->request('GET', 'https://public.example/path', ['allow_redirects' => ['max' => 1]]);
        self::assertNull(ObservedRequest::redirectsInEnforceMode($mock->getLastOptions()['allow_redirects']));
    }

    /** @return iterable<string,array{?string,string,int,?int}> */
    public static function clientsWithoutRedirectSetting(): iterable
    {
        yield 'endpoint without redirects' => ['none', 'observe', 5, 0];
        yield 'endpoint without redirects, lower maximum' => ['none', 'observe', 3, 0];
        yield 'endpoint with redirects' => ['same-origin', 'observe', 5, null];
        yield 'endpoint with redirects, maximum of zero' => ['same-origin', 'observe', 0, 0];
        yield 'endpoint with redirects, lower maximum' => ['same-origin', 'observe', 4, 4];
        yield 'default maximum' => [null, 'observe', 5, null];
        yield 'higher maximum' => [null, 'observe', 6, null];
        yield 'lower maximum' => [null, 'observe', 1, 1];
        yield 'maximum of zero' => [null, 'observe', 0, 0];
        yield 'endpoint without redirects, disabled' => ['none', 'disabled', 5, null];
        yield 'maximum of zero, disabled' => [null, 'disabled', 0, null];
    }

    public function testAClientThatSetsItsOwnRedirectsKeepsThem(): void
    {
        $policy = new LifecyclePolicy('none', false, 'observe', 0);
        $mock   = new MockHandler([new Response(200)]);
        $this->factoryClient($policy, $mock, ['allow_redirects' => ['max' => 3]])->request('GET', 'https://public.example/path');
        self::assertSame(3, $mock->getLastOptions()['allow_redirects']['max']);
        self::assertNull(ObservedRequest::redirectsInEnforceMode($mock->getLastOptions()['allow_redirects']));
    }

    /**
     * Guzzle 7 lets an application change its redirect defaults for the whole process. A client that sets no
     * redirects follows them in observe mode as it does without the guard, also where the guard marks that
     * default. A client keeps the defaults of the moment it is created. Guzzle 8 has constant defaults, which
     * the comparison covers as well.
     *
     * @param array<string,mixed> $defaults
     */
    #[DataProvider('redirectDefaultsOfTheApplication')]
    public function testTheMarkedDefaultKeepsTheRedirectDefaultsOfTheApplication(array $defaults, bool $throws, bool $late = false): void
    {
        $changeable = property_exists(RedirectMiddleware::class, 'defaultSettings');
        $saved      = $changeable ? RedirectMiddleware::$defaultSettings : null;
        $run        = function (bool $guarded) use ($defaults, $throws, $late, $changeable, $saved): array {
            $calls   = 0;
            $changed = [];
            if ($changeable) {
                $changed = $defaults + ['on_redirect' => static function () use (&$calls, $throws): void {
                    ++$calls;
                    if ($throws) {
                        throw new RuntimeException('stopped by the application');
                    }
                }] + $saved;
                RedirectMiddleware::$defaultSettings = $late ? $saved : $changed;
            }
            $mock   = new MockHandler([new Response(302, ['Location' => '/one']), new Response(302, ['Location' => '/two']), new Response(200, [], 'last hop')]);
            $client = $guarded ? $this->factoryClient(new LifecyclePolicy('none', false, 'observe', 0), $mock, []) : new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);
            if ($changeable) {
                RedirectMiddleware::$defaultSettings = $changed;
            }
            $result = $this->outcome(static fn () => $client->request('POST', 'https://public.example/path'));

            return [$result, $mock->getLastRequest()?->getMethod(), count($mock), $calls];
        };
        try {
            $plain = $run(false);
            self::assertSame($plain, $run(true));
            self::assertSame($changeable ? ($throws || !$late && isset($defaults['max']) ? 1 : 2) : 0, $plain[3]);
        } finally {
            if ($changeable) {
                RedirectMiddleware::$defaultSettings = $saved;
            }
        }
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:bool,2?:bool}> */
    public static function redirectDefaultsOfTheApplication(): iterable
    {
        yield 'callback' => [[], false];
        yield 'callback that stops the redirect' => [[], true];
        yield 'maximum of one' => [['max' => 1], false];
        yield 'method kept' => [['strict' => true], false];
        yield 'changed after the client was created' => [['strict' => true, 'max' => 1], false, true];
    }

    /**
     * A caller may build its setting from the default of the client. It is judged like any other setting of
     * a caller as soon as one value differs.
     *
     * @param array<string,mixed> $own
     */
    #[DataProvider('derivedSettings')]
    public function testASettingDerivedFromTheMarkedDefaultIsJudged(array $own, bool $reported): void
    {
        $policy  = new LifecyclePolicy(null, false, 'observe', 0);
        $mock    = new MockHandler([new Response(302, ['Location' => 'https://other.example/next']), new Response(200, [], 'second hop')]);
        $client  = $this->factoryClient($policy, $mock, [], false);
        $default = $client->getConfig('allow_redirects');
        self::assertIsArray($default);
        self::assertSame('200 second hop', $this->outcome(static fn () => $client->request('GET', 'https://public.example/path', ['allow_redirects' => array_merge($default, $own)])));
        self::assertSame(
            $reported ? ['allow:-', 'unverifiable:redirect_forbidden', 'would_deny:redirect_forbidden', 'allow:-', 'unverifiable:redirect_forbidden'] : ['allow:-', 'allow:-'],
            $this->events($policy),
        );
    }

    /** @return iterable<string,array{array<string,mixed>,bool}> */
    public static function derivedSettings(): iterable
    {
        yield 'unchanged' => [[], false];
        yield 'other maximum' => [['max' => 2], true];
        yield 'own callback' => [['on_redirect' => static function (): void {}], true];
        yield 'method kept' => [['strict' => true], true];
    }

    /** The boundary judges the response before Guzzle decides whether to follow it. */
    public function testARedirectIsReportedAlsoWhenGuzzleStopsAtTheMaximumOfTheCaller(): void
    {
        $responses                = static fn (): array => [new Response(302, ['Location' => '/one']), new Response(302, ['Location' => 'https://other.example/next']), new Response(200, [], 'last hop')];
        $options                  = ['allow_redirects' => ['max' => 1]];
        [$client, $mock, $policy] = $this->observedClient($responses());
        $outcome                  = $this->outcome(static fn () => $client->request('GET', 'https://public.example/path', $options));
        self::assertSame(['error:' . TooManyRedirectsException::class, 1], [$outcome, count($mock)]);
        self::assertSame($this->plainOutcome($responses(), $options), [$outcome, count($mock)]);
        self::assertSame(['allow:-', 'allow:-', 'would_deny:redirect_forbidden'], $this->events($policy));
    }

    /**
     * Enforce mode refuses these requests before sending them, so it never receives their redirect. The
     * terminal reports the refusal in observe mode, and the boundary does not judge the redirect again.
     *
     * @param list<string> $events
     */
    #[DataProvider('requestsEnforceModeRefusesBeforeSending')]
    public function testTheRedirectOfARequestThatEnforceModeRefusesBeforeSendingIsNotJudged(string $case, array $events): void
    {
        $policy  = new LifecyclePolicy($case === 'expired endpoint' ? 'same-origin' : null, $case === 'expired endpoint', 'observe');
        $options = ['allow_redirects' => true];
        if ($case === 'expired endpoint') {
            $policy->clock->seconds = 1;
        } else {
            $policy->resolver->addresses = ['10.1.2.3'];
        }
        $responses                = static fn (): array => [new Response(302, ['Location' => 'https://other.example/next']), new Response(200, [], 'second hop')];
        [$client, $mock, $policy] = $this->observedClient($responses(), $case === 'expired endpoint' ? 'same-origin' : null, false, 'observe', $policy);
        self::assertSame('200 second hop', $this->outcome(static fn () => $client->request('GET', 'https://public.example/path', $options)));
        self::assertCount(0, $mock, 'Observe mode has to follow the redirect');
        self::assertArrayNotHasKey(ObservedRequest::OPTION, $mock->getLastOptions(), 'The terminal removes the record');
        self::assertSame($events, $this->events($policy));
    }

    /** @return iterable<string,array{string,list<string>}> */
    public static function requestsEnforceModeRefusesBeforeSending(): iterable
    {
        yield 'expired endpoint' => ['expired endpoint', ['would_deny:grant_invalid', 'would_deny:grant_invalid']];
        yield 'forbidden address' => ['forbidden address', ['would_deny:address_forbidden', 'would_deny:address_forbidden']];
    }

    /**
     * With redirects.max set to 0, enforce mode switches redirects off by default and returns a redirect
     * response unfollowed. Observe mode follows as Guzzle does by default and reports neither the redirect
     * nor its default setting. A setting of the request that follows is one that enforce mode refuses
     * before sending: the terminal reports it, and the boundary judges the redirect that is followed.
     *
     * @param array<string,mixed> $options
     * @param list<string>        $events
     */
    #[DataProvider('settingsWithAMaximumOfZero')]
    public function testWithAMaximumOfZeroObserveModeReportsOnlyARedirectSettingOfTheCaller(array $options, array $events): void
    {
        $policy = new LifecyclePolicy(null, false, 'observe', 0);
        $mock   = new MockHandler([new Response(302, ['Location' => 'https://other.example/next']), new Response(200, [], 'second hop')]);
        $client = $this->factoryClient($policy, $mock, [], false);
        self::assertSame('200 second hop', $this->outcome(static fn () => $client->request('GET', 'https://public.example/path', $options)));
        self::assertCount(0, $mock);
        self::assertSame($events, $this->events($policy));
    }

    /** @return iterable<string,array{array<string,mixed>,list<string>}> */
    public static function settingsWithAMaximumOfZero(): iterable
    {
        yield 'default of the client' => [[], ['allow:-', 'allow:-']];
        yield 'set by the request' => [
            ['allow_redirects' => true],
            ['allow:-', 'unverifiable:redirect_forbidden', 'would_deny:redirect_forbidden', 'allow:-', 'unverifiable:redirect_forbidden'],
        ];
    }

    public function testAMarkedSettingKeepsItsOtherValuesAndAnUnreadableMarkCountsForNothing(): void
    {
        $marked = ObservedRequest::markDefaultRedirects(2, ['max' => 5, 'strict' => false]);
        self::assertSame(['max' => 2, 'strict' => false], ObservedRequest::redirectsInEnforceMode($marked));
        foreach ([null, 2, [], [2], ['2', ['max' => 5, 'strict' => false]], [2, 'max']] as $mark) {
            self::assertNull(ObservedRequest::redirectsInEnforceMode([array_key_first($marked) => $mark] + $marked));
        }
    }

    /**
     * With redirects.max from 1 to 4, enforce mode lowers the default maximum. Observe mode keeps following
     * as Guzzle does by default. Up to the maximum of enforce mode it reports only what enforce mode refuses,
     * then each request beyond it, but not where the response of such a request leads.
     *
     * @param list<string>        $locations
     * @param array<string,mixed> $options
     * @param list<string>        $events
     */
    #[DataProvider('chainsWithALowerMaximum')]
    public function testWithALowerMaximumObserveModeReportsOnlyTheRequestsBeyondIt(int $maximum, array $locations, array $options, array $events): void
    {
        $policy    = new LifecyclePolicy(null, false, 'observe', $maximum);
        $responses = array_map(static fn (string $location): Response => new Response(302, ['Location' => $location]), $locations);
        $mock      = new MockHandler([...$responses, new Response(200, [], 'last hop')]);
        $client    = $this->factoryClient($policy, $mock, [], false);
        self::assertSame('200 last hop', $this->outcome(static fn () => $client->request('GET', 'https://public.example/path', $options)));
        self::assertCount(0, $mock, 'Observe mode has to follow every redirect');
        self::assertSame($events, $this->events($policy));
    }

    /** @return iterable<string,array{int,list<string>,array<string,mixed>,list<string>}> */
    public static function chainsWithALowerMaximum(): iterable
    {
        $beyond = ['allow:-', 'unverifiable:redirect_forbidden'];
        yield 'no redirect' => [3, [], [], ['allow:-']];
        yield 'as many as permitted' => [2, ['/one', '/two'], [], ['allow:-', 'allow:-', 'allow:-']];
        yield 'one more than permitted' => [2, ['/one', '/two', '/three'], [], ['allow:-', 'allow:-', 'allow:-', ...$beyond]];
        yield 'as many as Guzzle follows' => [4, ['/one', '/two', '/three', '/four', '/five'], [], ['allow:-', 'allow:-', 'allow:-', 'allow:-', 'allow:-', ...$beyond]];
        yield 'last permitted redirect leaves the origin' => [1, ['https://other.example/one'], [], ['allow:-', 'would_deny:redirect_forbidden', 'allow:-']];
        yield 'first redirect beyond the maximum leaves the origin' => [1, ['/one', 'https://other.example/two'], [], ['allow:-', 'allow:-', 'would_deny:redirect_forbidden', ...$beyond]];
        yield 'response beyond the maximum leaves the origin' => [1, ['/one', '/two', 'https://other.example/three'], [], ['allow:-', 'allow:-', ...$beyond, ...$beyond]];
        yield 'set by the request' => [2, ['/one'], ['allow_redirects' => ['max' => 3]], [...$beyond, ...$beyond]];
        yield 'permitted setting of the request' => [2, ['/one'], ['allow_redirects' => ['max' => 2]], ['allow:-', 'allow:-']];
    }

    /** @param array<string,mixed> $clientOptions */
    private function factoryClient(LifecyclePolicy $policy, MockHandler $mock, array $clientOptions, bool $endpoint = true): Client
    {
        $provider = new class ($mock) implements ClientStackProviderInterface {
            public function __construct(private readonly MockHandler $mock) {}

            public function create(BoundaryMiddleware $boundary, TerminalGuardMiddleware $terminal): ClientStackConfiguration
            {
                $stack = HandlerStack::create($this->mock);
                $stack->push($boundary, 'nr/http-guard-boundary');
                $stack->push($terminal, 'nr/http-guard-terminal');

                return new ClientStackConfiguration($stack);
            }
        };

        return (new GuardedClientFactory($policy->engine, $policy->config, $policy->registry, $provider))
            ->createTransport(['http_errors' => false] + $clientOptions, $endpoint ? 'fixture' : null)
            ->client;
    }

    /**
     * @param list<Response> $responses
     *
     * @return array{Client, MockHandler, LifecyclePolicy}
     */
    private function observedClient(array $responses, ?string $profile = null, bool $publicFetch = false, string $mode = 'observe', ?LifecyclePolicy $policy = null): array
    {
        $policy ??= new LifecyclePolicy($profile, false, $mode);
        $pair = (new GuardedClientFactory($policy->engine, $policy->config, $policy->registry))->middlewarePair(
            $profile !== null ? 'fixture' : null,
            $publicFetch,
        );
        $mock  = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push($pair->boundary, 'nr/http-guard-boundary');
        $stack->push($pair->terminal, 'nr/http-guard-terminal');

        return [new Client(['handler' => $stack, 'http_errors' => false]), $mock, $policy];
    }

    /**
     * The boundary alone above the handler, so every reported event is one of the boundary.
     *
     * @param list<Response>      $responses
     * @param array<string,mixed> $options
     *
     * @return array{list<string>, string, int}
     */
    private function boundaryEvents(string $mode, array $responses, ?string $profile, bool $publicFetch, array $options, string $url = 'https://public.example/path'): array
    {
        $policy   = new LifecyclePolicy($profile, false, $mode);
        $boundary = new BoundaryMiddleware(
            $policy->engine,
            $policy->config,
            $policy->registry,
            $policy->registry->newContext($profile !== null ? 'fixture' : null),
            new InvocationRegistry(),
            $publicFetch,
        );
        $mock  = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push($boundary, 'nr/http-guard-boundary');
        $client  = new Client(['handler' => $stack, 'http_errors' => false]);
        $outcome = $this->outcome(static fn () => $client->request('GET', $url, $options));

        return [$this->events($policy), $outcome, count($mock)];
    }

    /**
     * @param list<Response>      $responses
     * @param array<string,mixed> $options
     *
     * @return array{string, int}
     */
    private function plainOutcome(array $responses, array $options): array
    {
        $mock   = new MockHandler($responses);
        $client = new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);

        return [$this->outcome(static fn () => $client->request('GET', 'https://public.example/path', $options)), count($mock)];
    }

    /** @param callable(): ResponseInterface $request */
    private function outcome(callable $request): string
    {
        try {
            $response = $request();

            return $response->getStatusCode() . ' ' . $response->getBody();
        } catch (PolicyException $error) {
            return 'policy:' . $error->reasonCode();
        } catch (Throwable $error) {
            return 'error:' . $error::class;
        }
    }

    /** @return list<string> */
    private function events(LifecyclePolicy $policy): array
    {
        return array_map(
            static fn (DecisionEvent $event): string => $event->decision . ':' . ($event->reasonCode ?? '-'),
            $policy->reporter->events,
        );
    }
}
