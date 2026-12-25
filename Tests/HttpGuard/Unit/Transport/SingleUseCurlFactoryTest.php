<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use Closure;
use CurlHandle;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlFactoryInterface;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\EasyHandle;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\PublicFetchLimits;
use Netresearch\HttpGuard\Transport\CurlOptionProbe;
use Netresearch\HttpGuard\Transport\LimitedBody;
use Netresearch\HttpGuard\Transport\SingleUseCurlFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/** Counts calls before the delegate can allocate a native handle. */
final class CountingCurlFactory implements CurlFactoryInterface
{
    public int $creates           = 0;
    public int $releases          = 0;
    public ?Closure $duringCreate = null;

    public function __construct(private ?CurlFactoryInterface $native = null) {}

    public function create(RequestInterface $request, array $options): EasyHandle
    {
        ++$this->creates;
        ($this->duringCreate ?? static function (): void {})();
        if ($this->native !== null) {
            return $this->native->create($request, $options);
        }
        $easy          = new EasyHandle();
        $easy->request = $request;
        $easy->handle  = \curl_init();

        return $easy;
    }

    public function release(EasyHandle $easy): void
    {
        ++$this->releases;
        $this->native?->release($easy);
    }
}

final class SingleUseCurlFactoryTest extends TestCase
{
    /**
     * PHP 8.2 and 8.3 without thread safety switch on the process-wide DNS cache of libcurl for each handle.
     * libcurl 7.59.x and 7.60.x then keep an address cached there instead of the pin, so the guard switches
     * the cache off on the handle that Guzzle has configured, before Guzzle adds it to its multi handle.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEveryNativeHandleLeavesTheProcessWideDnsCacheOfLibcurl(): void
    {
        require_once __DIR__ . '/Fixtures/CurlOptionProbe.php';
        $delegate = new CountingCurlFactory(new CurlFactory(0));
        $easy     = (new SingleUseCurlFactory($delegate))->create(new Request('GET', 'http://127.0.0.1:1/global-dns-cache'), ['proxy' => '']);
        self::assertInstanceOf(CurlHandle::class, $easy->handle);
        self::assertSame([[$easy->handle, CURLOPT_DNS_USE_GLOBAL_CACHE, false]], CurlOptionProbe::$calls);
        self::assertSame(0, $delegate->releases);
        $delegate->release($easy);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAHandleThatKeepsTheProcessWideDnsCacheIsReleasedAndRefused(): void
    {
        require_once __DIR__ . '/Fixtures/CurlOptionProbe.php';
        CurlOptionProbe::$refused = [CURLOPT_DNS_USE_GLOBAL_CACHE];
        $delegate                 = new CountingCurlFactory(new CurlFactory(0));
        $factory                  = new SingleUseCurlFactory($delegate);
        try {
            $factory->create(new Request('GET', 'http://127.0.0.1:1/global-dns-cache'), ['proxy' => '']);
            self::fail('A handle that keeps the process-wide DNS cache was returned');
        } catch (PolicyException $error) {
            self::assertSame('transport_unsupported', $error->reasonCode());
        }
        self::assertSame([1, 1], [$delegate->creates, $delegate->releases]);
        self::assertCount(1, CurlOptionProbe::$calls);
    }

    public function testAHandleThatIsNotANativeCurlHandleIsReleasedAndRefused(): void
    {
        $delegate               = new CountingCurlFactory();
        $delegate->duringCreate = null;
        $factory                = new SingleUseCurlFactory(new class ($delegate) implements CurlFactoryInterface {
            public function __construct(private readonly CountingCurlFactory $counting) {}

            public function create(RequestInterface $request, array $options): EasyHandle
            {
                $easy         = $this->counting->create($request, $options);
                $easy->handle = null;

                return $easy;
            }

            public function release(EasyHandle $easy): void
            {
                $this->counting->release($easy);
            }
        });
        try {
            $factory->create(new Request('GET', 'http://127.0.0.1:1/global-dns-cache'), []);
            self::fail('A handle without a native cURL handle was returned');
        } catch (PolicyException $error) {
            self::assertSame('transport_unsupported', $error->reasonCode());
        }
        self::assertSame([1, 1], [$delegate->creates, $delegate->releases]);
    }

    public function testNormalCreateAndReleasePreserveThePublicFactoryContract(): void
    {
        $delegate = new CountingCurlFactory();
        $factory  = new SingleUseCurlFactory($delegate);
        $request  = new Request('GET', 'http://127.0.0.1:1/single-attempt-witness');
        $easy     = $factory->create($request, ['proxy' => '']);
        self::assertSame($request, $easy->request);
        $factory->release($easy);
        self::assertSame(1, $delegate->creates);
        self::assertSame(1, $delegate->releases);
        try {
            $factory->create($request, []);
            self::fail('A released lease admitted a second native attempt');
        } catch (PolicyException $error) {
            self::assertSame('transport_unsupported', $error->reasonCode());
        }
        self::assertSame(1, $delegate->creates);
    }

    public function testFailedPreparationCannotCreateAnotherHandle(): void
    {
        $delegate               = new CountingCurlFactory();
        $delegate->duringCreate = static function (): void {
            throw new RuntimeException('Synthetic preparation failure');
        };
        $factory = new SingleUseCurlFactory($delegate);
        $request = new Request('GET', 'http://127.0.0.1:1/single-attempt-witness');
        try {
            $factory->create($request, []);
            self::fail('Synthetic preparation unexpectedly succeeded');
        } catch (RuntimeException $error) {
            self::assertSame('Synthetic preparation failure', $error->getMessage());
        }
        try {
            $factory->create($request, []);
            self::fail('Failed preparation reopened the lease');
        } catch (PolicyException $error) {
            self::assertSame('transport_unsupported', $error->reasonCode());
        }
        self::assertSame(1, $delegate->creates);
    }

    public function testBodyPreparationReentryIsRejectedBeforeTheDelegate(): void
    {
        $delegate               = new CountingCurlFactory();
        $factory                = new SingleUseCurlFactory($delegate);
        $request                = new Request('GET', 'http://127.0.0.1:1/single-attempt-witness');
        $delegate->duringCreate = static function () use ($factory, $request): void {
            $factory->create($request, []);
        };
        try {
            $factory->create($request, []);
            self::fail('Reentrant preparation admitted another handle');
        } catch (PolicyException $error) {
            self::assertSame('transport_unsupported', $error->reasonCode());
        }
        self::assertSame(1, $delegate->creates);
    }

    public function testRealNativeHiddenRetryControlAdmitsAnotherHandleWithoutTheFence(): void
    {
        $this->nativeHiddenRetry(false);
    }

    public function testRealNativeHiddenRetryIsRejectedBeforeAnotherHandleWithoutPrivateCounters(): void
    {
        $this->nativeHiddenRetry(true);
    }

    /** The lines after the body are no part of any size that libcurl reports. */
    #[DataProvider('linesAfterTheBody')]
    public function testAPublicFetchLimitsTheHeaderLinesBeforeAndAfterTheBodyTogether(int $lines, ?string $exceeded): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $limited = new LimitedBody(new PublicFetchLimits());
        $handler = new CurlMultiHandler(['handle_factory' => new SingleUseCurlFactory(new CurlFactory(0), $limited), 'transport_sharing' => 'none', 'select_timeout' => 0.01]);
        $promise = $handler(new Request('GET', 'http://' . stream_socket_get_name($server, false) . '/'), ['proxy' => '']);
        $line    = 'X-Filler: ' . str_repeat('x', 1000) . "\r\n";
        $wire    = "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n" . $line . "\r\n4\r\nbody\r\n0\r\n" . str_repeat($line, $lines) . "\r\n";
        $peer    = false;
        for ($i = 0; $i < 1000 && $promise->getState() === PromiseInterface::PENDING; ++$i) {
            $handler->tick();
            $waiting = [$server];
            $none    = null;
            if ($peer === false && stream_select($waiting, $none, $none, 0) === 1) {
                $peer = stream_socket_accept($server);
                self::assertIsResource($peer);
                stream_set_blocking($peer, false);
            }
            if ($peer !== false && $wire !== '') {
                $wire = substr($wire, (int) @fwrite($peer, $wire));
            }
        }
        try {
            $answer = $promise->wait();
            self::assertInstanceOf(ResponseInterface::class, $answer);
            self::assertSame(['chunked', 1000, 'body'], [$answer->getHeaderLine('Transfer-Encoding'), strlen($answer->getHeaderLine('X-Filler')), (string) $answer->getBody()]);
        } catch (GuzzleException $failure) {
            self::assertNotNull($exceeded, $failure->getMessage());
        }
        self::assertSame($exceeded, $limited->violation()?->getMessage());
    }

    /** @return iterable<string,array{int,?string}> */
    public static function linesAfterTheBody(): iterable
    {
        // The lines before the body have 1059 bytes, each of the others 1012.
        yield 'below the limit' => [257, null];
        yield 'above it only together' => [259, 'Public Fetch: the headers of the answer are larger than 262144 bytes'];
    }

    /** Only a Public Fetch needs the function with which Guzzle takes the header lines. */
    public function testAGuzzleThatDoesNotHandOutItsHeaderFunctionSendsNoPublicFetch(): void
    {
        $request = new Request('GET', 'http://127.0.0.1:1/no-header-function');
        $limited = new LimitedBody(new PublicFetchLimits());
        foreach ([new CountingCurlFactory(), new class implements CurlFactoryInterface {
            public int $releases = 0;

            public function create(RequestInterface $request, array $options): EasyHandle
            {
                $easy         = new EasyHandle();
                $easy->handle = \curl_init();

                return $easy;
            }

            public function release(EasyHandle $easy): void
            {
                ++$this->releases;
            }

            /** Another version could give this name to something else. */
            private function createHeaderFn(): string
            {
                return 'no function';
            }
        }] as $delegate) {
            try {
                (new SingleUseCurlFactory($delegate, $limited))->create($request, []);
                self::fail('A Public Fetch without a limit for its headers was prepared');
            } catch (PolicyException $error) {
                self::assertSame('transport_unsupported', $error->reasonCode());
                self::assertSame('Public Fetch cannot limit the headers of an answer with this version of Guzzle.', $error->explanation);
            }
            self::assertSame(1, $delegate->releases);
            self::assertInstanceOf(CurlHandle::class, (new SingleUseCurlFactory($delegate))->create($request, [])->handle);
        }
    }

    /** With this option of its own, which the lease sets, Guzzle reports the failure of the server instead of asking for a second handle. */
    public function testGuzzleGivesUpAtTheNumberThatTheLeaseSets(): void
    {
        $delegate = new CountingCurlFactory(new CurlFactory(0));
        $asked    = 0;
        $handler  = static function () use (&$asked): never {
            ++$asked;

            throw new RuntimeException('Guzzle repeats the request');
        };
        // Without an error and without a response, as after an answer that ended within a header line. 65: libcurl cannot send the body again.
        foreach ([0, 65] as $number => $errno) {
            $factory     = new SingleUseCurlFactory($delegate);
            $easy        = $factory->create(new Request('POST', 'http://127.0.0.1:1/', [], 'order'), ['proxy' => '', '_curl_retries' => 2]);
            $easy->errno = $errno;
            $failure     = CurlFactory::finish($handler, $easy, $factory);
            self::assertSame(PromiseInterface::REJECTED, $failure->getState());
            try {
                $failure->wait();
                self::fail('The failure was lost');
            } catch (GuzzleException $error) {
                self::assertNotInstanceOf(PolicyException::class, $error);
            }
            self::assertSame([0, $number + 1, $number + 1], [$asked, $delegate->creates, $delegate->releases]);
        }
    }

    private function nativeHiddenRetry(bool $guarded): void
    {
        $delegate = new CountingCurlFactory(new CurlFactory(0));
        $factory  = $guarded ? new SingleUseCurlFactory($delegate) : $delegate;
        $handler  = new CurlMultiHandler(['handle_factory' => $factory, 'transport_sharing' => 'none']);
        $request  = new Request('POST', 'http://127.0.0.1:1/single-attempt-witness');
        // No private retry counter and no handler tick: native handles never perform I/O.
        $easy = $factory->create($request, ['proxy' => '']);
        self::assertSame(1, $delegate->creates);
        $retry = null;
        try {
            // A real handle with no response and errno zero exercises Guzzle's public error finish path.
            $retry = CurlFactory::finish($handler, $easy, $factory);
            self::assertFalse($guarded, 'The hidden native retry passed the single-attempt fence');
            self::assertSame(2, $delegate->creates);
        } catch (PolicyException $error) {
            self::assertTrue($guarded);
            self::assertSame('transport_unsupported', $error->reasonCode());
            self::assertSame(1, $delegate->creates);
        } finally {
            $retry?->cancel();
            if (is_callable([$handler, 'close'])) {
                $handler->close();
            } else {
                $handler->__destruct();
            }
        }
        self::assertFalse(isset($easy->handle));
        self::assertGreaterThanOrEqual(1, $delegate->releases);
    }
}
