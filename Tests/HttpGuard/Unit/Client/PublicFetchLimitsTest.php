<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Client;

use Closure;
use CurlHandle;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use Netresearch\HttpGuard\Client\ClientStackConfiguration;
use Netresearch\HttpGuard\Client\ClientStackProviderInterface;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PublicFetchClientInterface;
use Netresearch\HttpGuard\PublicFetchLimitException;
use Netresearch\HttpGuard\PublicFetchLimits;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\LifecyclePolicy;
use Netresearch\HttpGuard\Tests\Unit\Transport\Fixtures\OfflineCurlMultiHandler;
use Netresearch\HttpGuard\Transport\BoundaryMiddleware;
use Netresearch\HttpGuard\Transport\LimitedBody;
use Netresearch\HttpGuard\Transport\TerminalGuardMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/** Somebody else chooses the server of a Public Fetch. Its answer must not take any amount of memory, disk or time. */
final class PublicFetchLimitsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Transport/Fixtures/TransferLifecycleHarness.php';
    }

    public function testTheDefaultsLimitEveryFetch(): void
    {
        $limits = new PublicFetchLimits();
        self::assertSame([10_485_760, 30.0, 10.0], [$limits->maxBytes, $limits->seconds, $limits->connectSeconds]);
    }

    public function testCodeThatCatchesAnUnreachableServerCatchesALimit(): void
    {
        $interfaces = class_implements(PublicFetchLimitException::class);
        self::assertContains(GuzzleException::class, $interfaces);
        self::assertContains(ClientExceptionInterface::class, $interfaces);
    }

    /** @param array<string,int|float> $values */
    #[DataProvider('limitsThatLimitNothing')]
    public function testALimitHasToLimitSomething(array $values): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The limits of a Public Fetch must be finite: at least 1 byte and 0.001 seconds');
        new PublicFetchLimits(...$values);
    }

    /** @return iterable<string,array{array<string,int|float>}> */
    public static function limitsThatLimitNothing(): iterable
    {
        yield 'no byte' => [['maxBytes' => 0]];
        foreach (['seconds', 'connectSeconds'] as $name) {
            yield $name . ' zero' => [[$name => 0.0]];
            yield $name . ' negative' => [[$name => -1.0]];
            // Guzzle 7 makes 0 of it, which means no limit. Guzzle 8 refuses it with an exception of its own.
            yield $name . ' below a millisecond' => [[$name => 0.0009]];
            yield $name . ' infinite' => [[$name => INF]];
            yield $name . ' not a number' => [[$name => NAN]];
        }
    }

    public function testTheSmallestLimitsAreAccepted(): void
    {
        $limits = new PublicFetchLimits(1, 0.001, 0.001);
        self::assertSame(1, $limits->maxBytes);
    }

    /** @param array<string,mixed> $options */
    #[DataProvider('timeLimits')]
    public function testTheShorterTimeOfClientAndLimitsApplies(array $options, float|int|string $timeout, float|int|string $connectTimeout): void
    {
        $prepared = (new LimitedBody(new PublicFetchLimits(seconds: 20.0, connectSeconds: 5.0)))->next($options + ['version' => 1.1]);
        self::assertSame(1.1, $prepared['version']);
        self::assertSame($connectTimeout, $prepared['connect_timeout']);
        if ($timeout === 20.0) {
            self::assertIsFloat($prepared['timeout']);
            self::assertGreaterThan(19.0, $prepared['timeout']);
            self::assertLessThanOrEqual(20.0, $prepared['timeout']);
        } else {
            self::assertSame($timeout, $prepared['timeout']);
        }
    }

    /** @return iterable<string,array{array<string,mixed>,float|int|string,float|int|string}> */
    public static function timeLimits(): iterable
    {
        yield 'nothing set' => [[], 20.0, 5.0];
        yield 'zero means no limit' => [['timeout' => 0, 'connect_timeout' => 0.0], 20.0, 5.0];
        yield 'longer times' => [['timeout' => 60, 'connect_timeout' => 30.0], 20.0, 5.0];
        yield 'shorter times' => [['timeout' => 3, 'connect_timeout' => 1.5], 3, 1.5];
        // The option check refuses these. A limit in their place would hide the mistake.
        yield 'no numbers' => [['timeout' => '3', 'connect_timeout' => -1], '3', 5.0];
    }

    public function testTheTimeToConnectIsNeverLongerThanTheTimeThatIsLeft(): void
    {
        $prepared = (new LimitedBody(new PublicFetchLimits(seconds: 2.0, connectSeconds: 5.0)))->next([]);
        self::assertSame($prepared['timeout'], $prepared['connect_timeout']);
    }

    /** The option says how long a handler lets a request wait that it repeats. Often the server chose that time. */
    #[DataProvider('waits')]
    public function testAWaitBeforeARequestBelongsToTheFetch(int|float|string $delay, float $left): void
    {
        $prepared = (new LimitedBody(new PublicFetchLimits(seconds: 60.0)))->next(['delay' => $delay]);
        self::assertSame($delay, $prepared['delay']);
        self::assertGreaterThan($left - 5.0, $prepared['timeout']);
        self::assertLessThanOrEqual($left, $prepared['timeout']);
    }

    /** @return iterable<string,array{int|float|string,float}> */
    public static function waits(): iterable
    {
        yield 'none' => [0, 60.0];
        yield 'whole milliseconds' => [20_000, 40.0];
        yield 'parts of a millisecond' => [20_000.5, 39.9995];
        yield 'text, which Guzzle 7 takes for a number' => ['20000', 40.0];
        // The option check refuses these.
        yield 'negative' => [-20_000, 60.0];
        yield 'no number' => ['soon', 60.0];
    }

    public function testAWaitThatEndsAfterTheTimeIsNotStarted(): void
    {
        $this->expectExceptionObject(new PublicFetchLimitException('Public Fetch takes longer than 2.5 seconds'));
        (new LimitedBody(new PublicFetchLimits(seconds: 2.5)))->next(['delay' => 2500]);
    }

    /** @param list<string> $lines the header lines that are accepted together, before the last one breaks the limit */
    #[DataProvider('headersAtTheirLimit')]
    public function testHeadersHaveLimitsOfTheirOwn(array $lines, string $last, string $message): void
    {
        $body    = new LimitedBody(new PublicFetchLimits());
        $taken   = [];
        $handle  = curl_init();
        $receive = $body->countHeaders(static function (CurlHandle $native, string $line) use (&$taken, $handle): int {
            self::assertSame($handle, $native);
            $taken[] = $line;

            return strlen($line);
        });
        foreach ([1, 2] as $answer) {
            $taken = [];
            foreach ($lines as $line) {
                self::assertSame(strlen($line), $receive($handle, $line));
            }
            self::assertNull($body->violation());
            // libcurl ends the transfer when the function does not take the whole line.
            self::assertSame(-1, $receive($handle, $last));
            self::assertSame(-1, $receive($handle, ''));
            self::assertSame($lines, $taken, 'Guzzle got a line above the limit');
            $failure = new RuntimeException('fixture');
            self::assertSame($message, $body->violation($failure)?->getMessage());
            self::assertSame($failure, $body->violation($failure)?->getPrevious());
            // Each answer has headers of its own.
            $body->next([]);
            self::assertNull($body->violation());
        }
    }

    /** @return iterable<string,array{list<string>,string,string}> */
    public static function headersAtTheirLimit(): iterable
    {
        yield 'size' => [[str_repeat('x', 262_143), "\n"], "\n", 'Public Fetch: the headers of the answer are larger than 262144 bytes'];
        yield 'number' => [array_fill(0, 2_000, "a:\r\n"), "\r\n", 'Public Fetch: the answer has more than 2000 header lines'];
        yield 'size and number' => [array_fill(0, 2_000, "a:\r\n"), str_repeat('x', 262_144), 'Public Fetch: the headers of the answer are larger than 262144 bytes'];
    }

    public function testGuzzleCanEndTheTransferAsWell(): void
    {
        $body = new LimitedBody(new PublicFetchLimits());
        self::assertSame(-1, $body->countHeaders(static fn (): int => -1)(curl_init(), "a: b\r\n"));
        self::assertNull($body->violation(), 'The failure of Guzzle is no limit');
    }

    /**
     * libcurl unpacks what each line names. Guzzle can leave lines out of the response, and a server can send the name
     * under which Guzzle keeps the line of an answer that it has unpacked.
     *
     * @param list<string> $lines
     * @param int|null     $refused the line that ends the transfer
     */
    #[DataProvider('linesWithCodings')]
    public function testTheHeaderLinesNameOneCodingAtMost(array $lines, ?int $refused): void
    {
        $body    = new LimitedBody(new PublicFetchLimits());
        $handle  = curl_init();
        $taken   = 0;
        $receive = $body->countHeaders(static function (CurlHandle $native, string $line) use (&$taken): int {
            ++$taken;

            return strlen($line);
        });
        foreach ([1, 2] as $answer) {
            $taken = 0;
            foreach ($lines as $number => $line) {
                self::assertSame($refused === null || $number < $refused ? strlen($line) : -1, $receive($handle, $line), $line);
            }
            self::assertSame($refused ?? count($lines), $taken);
            // Guzzle asks with the response that it has made of these lines, or of some of them.
            $body->assertOneCoding(new Response(200, ['x-encoded-content-encoding' => ['gzip', 'gzip']]));
            self::assertSame($refused === null ? null : 'Public Fetch: the answer is compressed more than once', $body->violation()?->getMessage());
            // Each answer has codings of its own.
            $body->next([]);
        }
    }

    /** @return iterable<string,array{list<string>,int|null}> */
    public static function linesWithCodings(): iterable
    {
        $start = "HTTP/1.1 200 OK\r\n";
        yield 'none' => [[$start, "Content-Length: 4\r\n", "\r\n"], null];
        yield 'one' => [[$start, "Content-Encoding: gzip\r\n", "Transfer-Encoding: Chunked\r\n", "\r\n"], null];
        yield 'one and names that change nothing' => [[$start, "content-encoding: Identity, gzip\r\n", "Content-Encoding: ,\r\n", "\r\n"], null];
        yield 'other headers with such names' => [[$start, "Content-Encoding: gzip\r\n", "X-Encoded-Content-Encoding: gzip\r\n", "Content-Encoding-Hint: a, b\r\n", "\r\n"], null];
        yield 'two in one line' => [[$start, "Content-Encoding: gzip, gzip\r\n", "\r\n"], 1];
        yield 'two lines' => [[$start, "Content-Encoding: gzip\r\n", "CONTENT-ENCODING:\tdeflate\r\n", "\r\n"], 2];
        yield 'before a line that looks like the first one of an answer' => [[$start, "Content-Encoding: gzip, gzip\r\n", "HTTP/1.1 200 a:b\r\n", "\r\n"], 1];
        yield 'around such a line' => [[$start, "Content-Encoding: gzip\r\n", "HTTP/1.1 200 a:b\r\n", "Content-Encoding: gzip\r\n", "\r\n"], 3];
        yield 'one of the transfer and one of the content' => [[$start, "Transfer-Encoding: gzip, chunked\r\n", "Content-Encoding: gzip\r\n", "\r\n"], 2];
        // An old libcurl could add the coding of an interim answer to those of the final one.
        yield 'one of an interim answer and one of the final answer' => [["HTTP/1.1 103 Early Hints\r\n", "Content-Encoding: gzip\r\n", "\r\n", $start, "Content-Encoding: gzip\r\n", "\r\n"], 4];
    }

    /** Without the lines, as with a handler of a project, only the response says how often an answer is compressed. */
    /** @param array<string,string|list<string>> $headers */
    #[DataProvider('codings')]
    public function testAnAnswerIsCompressedOnceAtMost(array $headers, bool $accepted): void
    {
        $body   = new LimitedBody(new PublicFetchLimits());
        $answer = new Response(200, $headers);
        if ($accepted) {
            $body->assertOneCoding($answer);
            self::assertNull($body->violation());

            return;
        }
        $message = 'Public Fetch: the answer is compressed more than once';
        $this->assertLimit($message, static fn () => $body->assertOneCoding($answer));
        // Guzzle passes an exception of its own on.
        self::assertSame($message, $body->violation(new RuntimeException('fixture'))?->getMessage());
        $body->next([]);
        self::assertNull($body->violation());
    }

    /** @return iterable<string,array{array<string,string|list<string>>,bool}> */
    public static function codings(): iterable
    {
        yield 'none' => [[], true];
        yield 'one' => [['x-encoded-content-encoding' => 'gzip'], true];
        yield 'one that Guzzle does not unpack' => [['Content-Encoding' => 'br'], true];
        yield 'one, sent in pieces' => [['x-encoded-content-encoding' => 'gzip', 'Transfer-Encoding' => 'Chunked'], true];
        yield 'one and names that change nothing' => [['x-encoded-content-encoding' => ['Identity, gzip', ' ,']], true];
        yield 'two in one line' => [['x-encoded-content-encoding' => 'gzip,gzip'], false];
        yield 'two different ones' => [['x-encoded-content-encoding' => 'deflate, br'], false];
        yield 'two lines' => [['x-encoded-content-encoding' => ['gzip', 'gzip']], false];
        yield 'two spellings of the name on Guzzle 7' => [['x-encoded-content-encoding' => 'gzip', 'content-encoding' => 'gzip'], false];
        yield 'one of the transfer and one of the content' => [['x-encoded-content-encoding' => 'gzip', 'Transfer-Encoding' => 'gzip, chunked'], false];
        yield 'two of the transfer' => [['Transfer-Encoding' => 'gzip, gzip, chunked'], false];
    }

    public function testABodyTakesTheLimitAndNotOneByteMore(): void
    {
        $body = new LimitedBody(new PublicFetchLimits(10));
        self::assertSame(6, $body->write('123456'));
        self::assertSame(4, $body->write('7890'));
        self::assertNull($body->violation());
        self::assertSame(0, $body->write('x'));
        self::assertSame('1234567890', (string) $body);
        self::assertSame('Public Fetch: the answer is larger than 10 bytes', $body->violation()?->getMessage());
        // The answer of the next request starts with an empty body and the whole limit.
        $body->next([]);
        self::assertNull($body->violation());
        self::assertSame('', (string) $body);
        self::assertSame(10, $body->write('abcdefghij'));
        self::assertSame('abcdefghij', (string) $body);
    }

    public function testAFailureAtTheEndOfTheTimeAndAnAnswerAfterItAreTimeViolations(): void
    {
        $failure = new RuntimeException('fixture');
        $body    = new LimitedBody(new PublicFetchLimits(seconds: 0.25));
        self::assertNull($body->violation($failure));
        // libcurl may stop a little before the clock of PHP reaches the end.
        usleep(215_000);
        self::assertSame($failure, $body->violation($failure)?->getPrevious());
        self::assertNull($body->violation(), 'The answer arrived in time');
        usleep(40_000);
        self::assertSame('Public Fetch takes longer than 0.25 seconds', $body->violation()?->getMessage());
        try {
            $body->next([]);
            self::fail('A request was prepared after the time was over');
        } catch (PublicFetchLimitException $late) {
            self::assertSame('Public Fetch takes longer than 0.25 seconds', $late->getMessage());
            self::assertSame($late, $body->violation($late));
        }
    }

    /**
     * @param Closure(RequestInterface,array<string,mixed>):PromiseInterface|MockHandler $leaf
     * @param array<string,mixed>                                                        $defaults
     */
    private function client(string $mode, Closure|MockHandler $leaf, ?Closure $between = null, array $defaults = [], ?Closure $lookup = null): PublicFetchClientInterface
    {
        return $this->factory($mode, $leaf, $between, $defaults, $lookup)->publicFetch();
    }

    /**
     * @param Closure(RequestInterface,array<string,mixed>):PromiseInterface|MockHandler $leaf
     * @param array<string,mixed>                                                        $defaults
     */
    private function factory(string $mode, Closure|MockHandler $leaf, ?Closure $between = null, array $defaults = [], ?Closure $lookup = null): GuardedClientFactory
    {
        $policy                          = new LifecyclePolicy(mode: $mode);
        $policy->resolver->duringResolve = $lookup;
        $provider                        = new class ($leaf, $between, $defaults) implements ClientStackProviderInterface {
            /** @param array<string,mixed> $defaults */
            public function __construct(private readonly Closure|MockHandler $leaf, private readonly ?Closure $between, private readonly array $defaults) {}

            public function create(BoundaryMiddleware $boundary, TerminalGuardMiddleware $terminal): ClientStackConfiguration
            {
                $stack = HandlerStack::create($this->leaf);
                $stack->push($boundary);
                if ($this->between instanceof Closure) {
                    $stack->push($this->between);
                }
                $stack->push($terminal);

                return new ClientStackConfiguration($stack, $this->defaults + ['timeout' => 0, 'connect_timeout' => 10]);
            }
        };

        return new GuardedClientFactory($policy->engine, $policy->config, $policy->registry, $provider);
    }

    /** @return iterable<string,array{string}> */
    public static function modesWithoutTransportOfTheGuard(): iterable
    {
        yield 'observe' => ['observe'];
        yield 'disabled' => ['disabled'];
    }

    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testARedirectGetsAnEmptyBodyAndTheTimeThatIsLeft(string $mode): void
    {
        $times = [];
        $leaf  = static function (RequestInterface $request, array $options) use (&$times): PromiseInterface {
            $times[] = $options['timeout'];
            $first   = $request->getUri()->getPath() === '/first';
            $options['sink']->write($first ? 'the long text of a redirect' : 'document');
            usleep(20_000);

            return Create::promiseFor(new Response($first ? 302 : 200, $first ? ['Location' => '/second'] : [], $options['sink']));
        };
        $client = $this->client($mode, $leaf);
        self::assertSame('document', (string) $client->fetch(new Uri('https://public.example/first'), limits: new PublicFetchLimits(30, 5.0))->getBody());
        self::assertCount(2, $times);
        self::assertGreaterThan(4.0, $times[0]);
        self::assertLessThan($times[0] - 0.015, $times[1]);
        // The time counts for the whole fetch: the second request does not start any more.
        $times = [];
        $this->assertLimit('Public Fetch takes longer than 0.015 seconds', static fn (): ResponseInterface => $client->fetch(new Uri('https://public.example/first'), limits: new PublicFetchLimits(30, 0.015)));
        self::assertCount(1, $times);
    }

    /** A middleware between the two handlers of the guard may repeat a request. */
    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testARepeatedRequestStartsWithAnEmptyBody(string $mode): void
    {
        $leaf  = new MockHandler([new Response(503, [], 'try again later'), new Response(200, [], 'document')]);
        $retry = Middleware::retry(
            static fn (int $retries, RequestInterface $request, ?ResponseInterface $response): bool => $response?->getStatusCode() === 503,
            static fn (): int => 0,
        );
        self::assertSame('document', (string) $this->client($mode, $leaf, $retry)->fetch(new Uri('https://public.example/'), limits: new PublicFetchLimits(20))->getBody());
    }

    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testAServerCannotLetTheFetchWait(string $mode): void
    {
        $asked = 0;
        $leaf  = static function (RequestInterface $request, array $options) use (&$asked): PromiseInterface {
            ++$asked;

            return Create::promiseFor(new Response(503, ['Retry-After' => '3600']));
        };
        $this->assertLimit('Public Fetch takes longer than 30 seconds', fn (): ResponseInterface => $this->client($mode, $leaf, $this->retryAfter())->fetch(new Uri('https://public.example/')));
        self::assertSame(1, $asked);
    }

    /** A handler of a project that waits as long as the server asks for. */
    private function retryAfter(): Closure
    {
        return Middleware::retry(
            static fn (int $retries, RequestInterface $request, ?ResponseInterface $response): bool => $response?->getStatusCode() === 503,
            static fn (int $retries, ResponseInterface $response): int => 1000 * (int) $response->getHeaderLine('Retry-After'),
        );
    }

    /** Observe mode looks the name up as enforce mode does. The caller waits for that as well. */
    public function testANameLookupInObserveModeCounts(): void
    {
        $times = [];
        $leaf  = static function (RequestInterface $request, array $options) use (&$times): PromiseInterface {
            $times[] = $options['timeout'];

            return Create::promiseFor(new Response(200, [], $options['sink']));
        };
        $client = $this->client('observe', $leaf, lookup: static fn () => usleep(30_000));
        self::assertSame(200, $client->fetch(new Uri('https://public.example/'), limits: new PublicFetchLimits(seconds: 5.0))->getStatusCode());
        self::assertLessThan(4.971, $times[0]);
        $this->assertLimit('Public Fetch takes longer than 0.02 seconds', static fn (): ResponseInterface => $client->fetch(new Uri('https://public.example/'), limits: new PublicFetchLimits(seconds: 0.02)));
        self::assertCount(1, $times);
    }

    /** The setting HTTP.stream of TYPO3 lets Guzzle return an answer that nobody has read yet, so nothing would count it. */
    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testTheSettingForStreamsDoesNotSwitchTheLimitsOff(string $mode): void
    {
        $settings = [];
        $leaf     = static function (RequestInterface $request, array $options) use (&$settings): PromiseInterface {
            $settings[] = $options['stream'];

            return Create::promiseFor(new Response(200, [], $options['sink']));
        };
        self::assertSame(200, $this->client($mode, $leaf, defaults: ['stream' => true])->fetch(new Uri('https://public.example/'))->getStatusCode());
        self::assertSame([false], $settings);
    }

    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testAnAnswerAboveTheLimitIsRefusedAlsoWhenTheHandlerReportsNoError(string $mode): void
    {
        // Guzzle's own test handler ignores how much the sink took.
        $client = $this->client($mode, new MockHandler([new Response(200, [], str_repeat('x', 21)), new Response(200, [], str_repeat('x', 20))]));
        $fetch  = static fn (): ResponseInterface => $client->fetch(new Uri('https://public.example/'), limits: new PublicFetchLimits(20));
        $this->assertLimit('Public Fetch: the answer is larger than 20 bytes', $fetch);
        self::assertSame(200, $fetch()->getStatusCode());
    }

    /** libcurl does not look at the clock while it unpacks an answer. */
    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testAnAnswerThatIsCompleteAfterTheTimeIsRefused(string $mode): void
    {
        $leaf = static function (RequestInterface $request, array $options): PromiseInterface {
            usleep(30_000);

            return Create::promiseFor(new Response(200, [], $options['sink']));
        };
        $this->assertLimit('Public Fetch takes longer than 0.02 seconds', fn (): ResponseInterface => $this->client($mode, $leaf)->fetch(new Uri('https://public.example/'), limits: new PublicFetchLimits(seconds: 0.02)));
    }

    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testAnAnswerThatIsCompressedTwiceIsRefusedBeforeItIsUnpacked(string $mode): void
    {
        $client = $this->client($mode, new MockHandler([new Response(200, ['Content-Encoding' => 'gzip, gzip'], 'packed'), new Response(200, ['Content-Encoding' => 'gzip'], 'packed')]));
        $fetch  = static fn (): ResponseInterface => $client->fetch(new Uri('https://public.example/'));
        $this->assertLimit('Public Fetch: the answer is compressed more than once', $fetch);
        self::assertSame(200, $fetch()->getStatusCode());
    }

    /** Guzzle repeats a request itself when the server broke off its answer. Each attempt would have the whole time again. */
    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testGuzzleDoesNotRepeatAPublicFetchOnItsOwn(string $mode): void
    {
        $counters = [];
        $leaf     = static function (RequestInterface $request, array $options) use (&$counters): PromiseInterface {
            $counters[] = $options['_curl_retries'] ?? null;

            return Create::promiseFor(new Response(200, [], $options['sink'] ?? 'answer'));
        };
        $factory = $this->factory($mode, $leaf);
        self::assertSame(200, $factory->publicFetch()->fetch(new Uri('https://public.example/'))->getStatusCode());
        // Guzzle gives up at this number. Other requests keep the behaviour of Guzzle.
        self::assertSame(200, $factory->createTransport()->client->request('GET', 'https://public.example/')->getStatusCode());
        self::assertSame([2, null], $counters);
    }

    /** Guzzle 7 lets the exception of its URL object through, which is no exception of a client. */
    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testARedirectToAnInvalidUrlIsAFailureOfTheClient(string $mode): void
    {
        foreach (['http:///x', 'http://a:99999/'] as $location) {
            try {
                $this->client($mode, new MockHandler([new Response(302, ['Location' => $location])]))->fetch(new Uri('https://public.example/'));
                self::fail('The redirect to ' . $location . ' was accepted');
            } catch (GuzzleException $failure) {
                self::assertNotInstanceOf(PublicFetchLimitException::class, $failure);
                self::assertNotSame('', $failure->getMessage());
                self::assertInstanceOf(InvalidArgumentException::class, $failure->getPrevious());
                self::assertStringContainsString($failure instanceof BadResponseException ? $location : $failure->getPrevious()->getMessage(), $failure->getMessage());
            }
        }
    }

    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testAnInvalidArgumentIsAFailureOfTheClientOrOfALimit(string $mode): void
    {
        $wrong = new InvalidArgumentException('Wrong value');
        $late  = false;
        $leaf  = static function () use ($wrong, &$late): never {
            usleep($late ? 30_000 : 0);

            throw $wrong;
        };
        $fetch = fn (): ResponseInterface => $this->client($mode, $leaf)->fetch(new Uri('https://public.example/'), limits: new PublicFetchLimits(seconds: 0.08));
        try {
            $fetch();
            self::fail('The failure was lost');
        } catch (GuzzleException $failure) {
            self::assertSame('Public Fetch: Wrong value', $failure->getMessage());
            self::assertSame($wrong, $failure->getPrevious());
        }
        $late = true;
        self::assertSame($wrong, $this->assertLimit('Public Fetch takes longer than 0.08 seconds', $fetch)->getPrevious());
    }

    /** Guzzle 7 passes on that the answer cannot be stored, for example because the disk is full. That is no exception of a client. */
    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testAnAnswerThatCannotBeStoredIsAFailureOfTheClientOrOfALimit(string $mode): void
    {
        $full = new RuntimeException('Unable to write to stream');
        $late = false;
        $leaf = static function () use ($full, &$late): never {
            usleep($late ? 30_000 : 0);

            throw $full;
        };
        $fetch = fn (): ResponseInterface => $this->client($mode, $leaf)->fetch(new Uri('https://public.example/file'), limits: new PublicFetchLimits(seconds: 0.08));
        try {
            $fetch();
            self::fail('The failure was lost');
        } catch (RequestException $failure) {
            self::assertSame('Public Fetch: Unable to write to stream', $failure->getMessage());
            self::assertSame($full, $failure->getPrevious());
            self::assertSame('/file', $failure->getRequest()->getUri()->getPath());
        }
        $late = true;
        self::assertSame($full, $this->assertLimit('Public Fetch takes longer than 0.08 seconds', $fetch)->getPrevious());
    }

    /** In the other modes the client looks the name up itself, as it does without the guard. */
    public function testAHostNameWithoutAnAddressIsARefusalInEnforceModeOnly(): void
    {
        foreach (['enforce', 'observe', 'disabled'] as $mode) {
            $unknown = null;
            $leaf    = static function (RequestInterface $request) use (&$unknown): PromiseInterface {
                return Create::rejectionFor($unknown = new ConnectException('cURL error 6: Could not resolve host', $request));
            };
            $client = $this->client($mode, $leaf, lookup: static fn (): never => throw new PolicyException('resolution_unverified'));
            try {
                $client->fetch(new Uri('https://typing-error.example/'));
                self::fail('A host name without an address was fetched');
            } catch (ConnectException $failure) {
                self::assertNotSame('enforce', $mode);
                self::assertSame($unknown, $failure);
            } catch (PolicyException $refusal) {
                self::assertSame('enforce', $mode);
                self::assertSame('resolution_unverified', $refusal->reasonCode());
                self::assertNull($unknown);
            }
        }
    }

    #[DataProvider('modesWithoutTransportOfTheGuard')]
    public function testAnotherFailureKeepsItsException(string $mode): void
    {
        $refused = null;
        $client  = $this->client($mode, static function (RequestInterface $request) use (&$refused): PromiseInterface {
            return Create::rejectionFor($refused ??= new ConnectException('Connection refused', $request));
        });
        try {
            $client->fetch(new Uri('https://public.example/'));
            self::fail('The failure was lost');
        } catch (ConnectException $error) {
            self::assertSame($refused, $error);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEnforceModeAppliesTheLimitsToTheNativeTransfer(): void
    {
        self::assertTrue(class_alias(OfflineCurlMultiHandler::class, CurlMultiHandler::class));
        $sizes                                 = [8, 9];
        $leaves                                = [];
        OfflineCurlMultiHandler::$duringInvoke = static function (OfflineCurlMultiHandler $handler) use (&$sizes, &$leaves): void {
            $leaves[] = $handler->leaf;
            $size     = (int) array_shift($sizes);
            $taken    = $handler->leaf['sink']->write(str_repeat('x', $size));
            // libcurl ends a transfer whose sink takes less than it was given.
            $taken === $size
                ? $handler->response = new Response(200, [], $handler->leaf['sink'])
                : $handler->inner?->reject(new ConnectException('cURL error 23: Failed writing received data', $handler->request));
        };
        $policy = new LifecyclePolicy();
        $client = (new GuardedClientFactory($policy->engine, $policy->config, $policy->registry))->publicFetch();
        $fetch  = static fn (PublicFetchLimits $limits): ResponseInterface => $client->fetch(new Uri('https://public.example/'), limits: $limits);
        self::assertSame('xxxxxxxx', (string) $fetch(new PublicFetchLimits(8, 4.0, 3.0))->getBody());
        self::assertSame(3.0, $leaves[0]['connect_timeout']);
        self::assertGreaterThan(3.0, $leaves[0]['timeout']);
        self::assertLessThanOrEqual(4.0, $leaves[0]['timeout']);
        $failure = $this->assertLimit('Public Fetch: the answer is larger than 8 bytes', static fn (): ResponseInterface => $fetch(new PublicFetchLimits(8)));
        self::assertInstanceOf(ConnectException::class, $failure->getPrevious());
        // A refusal by the policy stays what it is, whatever the time says.
        $policy->resolver->addresses = ['10.1.2.3'];
        try {
            $fetch(new PublicFetchLimits(8, 0.04));
            self::fail('An internal address was accepted');
        } catch (PolicyException $refusal) {
            self::assertSame('address_forbidden', $refusal->reasonCode());
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEnforceModeCountsLookupsAndWaits(): void
    {
        self::assertTrue(class_alias(OfflineCurlMultiHandler::class, CurlMultiHandler::class));
        $times                                 = [];
        $status                                = 200;
        OfflineCurlMultiHandler::$duringInvoke = static function (OfflineCurlMultiHandler $handler) use (&$times, &$status): void {
            $times[]           = $handler->leaf['timeout'];
            $handler->response = new Response($status, ['Retry-After' => '3600'], $handler->leaf['sink']);
        };
        // The setting HTTP.stream of TYPO3 made enforce mode refuse every fetch.
        $client = $this->client('enforce', new MockHandler(), $this->retryAfter(), ['stream' => true], static fn () => usleep(30_000));
        $fetch  = static fn (PublicFetchLimits $limits): ResponseInterface => $client->fetch(new Uri('https://public.example/'), limits: $limits);
        self::assertSame(200, $fetch(new PublicFetchLimits(seconds: 5.0))->getStatusCode());
        self::assertGreaterThan(3.0, $times[0]);
        self::assertLessThan(4.971, $times[0]);
        $this->assertLimit('Public Fetch takes longer than 0.02 seconds', static fn (): ResponseInterface => $fetch(new PublicFetchLimits(seconds: 0.02)));
        self::assertCount(1, $times, 'A request was sent after the time was over');
        $status = 503;
        $this->assertLimit('Public Fetch takes longer than 30 seconds', static fn (): ResponseInterface => $fetch(new PublicFetchLimits()));
        self::assertCount(2, $times);
    }

    /** @param Closure():mixed $fetch */
    private function assertLimit(string $message, Closure $fetch): PublicFetchLimitException
    {
        try {
            $fetch();
        } catch (PublicFetchLimitException $exceeded) {
            self::assertSame($message, $exceeded->getMessage());

            return $exceeded;
        }
        self::fail('The limit was exceeded without an exception');
    }
}
