<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use Closure;
use CurlHandle;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Netresearch\HttpGuard\PublicFetchLimitException;
use Netresearch\HttpGuard\PublicFetchLimits;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Throwable;

/** @internal Receives the answer of one Public Fetch and keeps its limits. */
final class LimitedBody implements StreamInterface
{
    use StreamDecoratorTrait;

    /**
     * Far more than an answer needs. libcurl has a limit of its own only from version 8.3.0 on, and none for the lines
     * that a server sends after the body. libcurl or Guzzle keeps all of them in memory.
     */
    private const MAX_HEADER_BYTES = 262_144;

    /** Guzzle 8 copies the response for each header name, so 40,000 short ones keep it busy for half a minute. */
    private const MAX_HEADER_LINES = 2_000;
    private const NESTED           = 'Public Fetch: the answer is compressed more than once';

    private StreamInterface $stream;
    private readonly float $end;
    private int $size        = 0;
    private int $headerBytes = 0;
    private int $headerLines = 0;

    /** @var list<string> the compressions that the header lines name */
    private array $codings = [];

    /** What is wrong with the answer, null as long as it keeps the limits. */
    private ?string $excess = null;

    public function __construct(private readonly PublicFetchLimits $limits)
    {
        $this->end    = $this->now() + $limits->seconds;
        $this->stream = $this->storage();
    }

    /**
     * Prepares the options for the next answer. Every redirect and every repeated request brings an answer of its
     * own: the body of the one before is dropped, and only the time that is left counts.
     *
     * @param array<array-key,mixed> $options
     *
     * @return array<array-key,mixed>
     */
    public function next(array $options): array
    {
        $this->stream      = $this->storage();
        $this->size        = 0;
        $this->headerBytes = 0;
        $this->headerLines = 0;
        $this->codings     = [];
        $this->excess      = null;

        return $this->shorten($options);
    }

    /**
     * Limits the timeouts to the time that is left. A shorter one in the options stays. libcurl measures its time from the
     * start of a transfer, so this has to happen again after a name lookup, which can take long.
     *
     * @param array<array-key,mixed> $options
     *
     * @return array<array-key,mixed>
     *
     * @throws PublicFetchLimitException if no time is left
     */
    public function shorten(array $options): array
    {
        // A handler that repeats a request can let it wait first, for as long as the server asks for.
        $delay = $options['delay'] ?? 0;
        $left  = $this->end - $this->now() - (is_numeric($delay) ? max(0.0, (float) $delay) / 1000 : 0.0);
        if ($left < 0.001) {
            // Less than a millisecond would become 0 below, which means no limit.
            throw $this->late();
        }
        foreach (['timeout' => $left, 'connect_timeout' => min($left, $this->limits->connectSeconds)] as $name => $limit) {
            $value = $options[$name] ?? 0;
            // 0 means no limit. The option check judges a value that is no number.
            if (is_int($value) || is_float($value)) {
                $options[$name] = $value > 0 ? min($value, $limit) : $limit;
            }
        }

        return $options;
    }

    /**
     * Counts each header line before Guzzle takes it. libcurl offers the lines after the body here as well, and no other
     * place knows their size.
     *
     * @param callable(CurlHandle, string): int $next
     *
     * @return Closure(CurlHandle, string): int
     */
    public function countHeaders(callable $next): Closure
    {
        return function (CurlHandle $handle, string $line) use ($next): int {
            $this->headerBytes += strlen($line);
            ++$this->headerLines;
            if ($this->headerBytes > self::MAX_HEADER_BYTES) {
                $this->excess ??= sprintf('Public Fetch: the headers of the answer are larger than %d bytes', self::MAX_HEADER_BYTES);
            } elseif ($this->headerLines > self::MAX_HEADER_LINES) {
                $this->excess ??= sprintf('Public Fetch: the answer has more than %d header lines', self::MAX_HEADER_LINES);
            }
            $this->countCodings($line);

            // libcurl ends the transfer when it gets another number than the length of the line.
            return $this->excess === null ? $next($handle, $line) : -1;
        };
    }

    /**
     * Refuses an answer that is compressed more than once. libcurl unpacks all layers of the bytes that it has received
     * before it looks at the clock again, so a few kilobytes can take minutes. Where the transport of the guard sends the
     * request, the header lines have already been judged one by one. Otherwise only this response tells: a server can hide
     * a line there from Guzzle before 7.17.4 and 8.6.4, and it can send the header of Guzzle itself.
     *
     * @throws PublicFetchLimitException
     */
    public function assertOneCoding(ResponseInterface $response): void
    {
        if ($this->headerLines > 0) {
            return;
        }
        $names = [];
        // Guzzle renames Content-Encoding. Guzzle 7 leaves a second line there whose name is written in another way.
        foreach (['x-encoded-content-encoding', 'Content-Encoding', 'Transfer-Encoding'] as $header) {
            $names = [...$names, ...$response->getHeader($header)];
        }
        if (count($this->compressions(implode(',', $names))) > 1) {
            $this->excess = self::NESTED;

            throw new PublicFetchLimitException($this->excess);
        }
    }

    /** libcurl unpacks what each of these lines names. Before 8.1.0 it does so for Transfer-Encoding too, and a very old one for interim answers. */
    private function countCodings(string $line): void
    {
        if (preg_match('/^(?:content|transfer)-encoding\s*:(.*)/is', $line, $header) === 1) {
            $this->codings = [...$this->codings, ...$this->compressions($header[1])];
            if (count($this->codings) > 1) {
                $this->excess ??= self::NESTED;
            }
        }
    }

    /** @return list<string> what a header names, without the names that stand for no compression */
    private function compressions(string $names): array
    {
        return array_values(array_diff(array_map(trim(...), explode(',', strtolower($names))), ['', 'chunked', 'identity']));
    }

    /** Takes nothing that exceeds the limit. libcurl ends the transfer when a sink takes less than it offers. */
    public function write(string $string): int
    {
        if (strlen($string) > $this->limits->maxBytes - $this->size) {
            $this->excess ??= sprintf('Public Fetch: the answer is larger than %d bytes', $this->limits->maxBytes);

            return 0;
        }
        $written = $this->stream->write($string);
        $this->size += $written;

        return $written;
    }

    /** The limit that the fetch exceeds, null when it keeps all of them. */
    public function violation(?Throwable $failure = null): ?PublicFetchLimitException
    {
        if ($failure instanceof PublicFetchLimitException) {
            return $failure;
        }
        if ($this->excess !== null) {
            return new PublicFetchLimitException($this->excess, 0, $failure);
        }

        // libcurl measures the time with a clock of its own, so its timeout can come a little early.
        return $this->end - $this->now() < ($failure instanceof Throwable ? 0.05 : 0.0) ? $this->late($failure) : null;
    }

    private function late(?Throwable $failure = null): PublicFetchLimitException
    {
        return new PublicFetchLimitException(sprintf('Public Fetch takes longer than %s seconds', $this->limits->seconds), 0, $failure);
    }

    private function storage(): StreamInterface
    {
        return Utils::streamFor(Utils::tryFopen('php://temp', 'w+'));
    }

    private function now(): float
    {
        return hrtime(true) / 1000000000.0;
    }
}
