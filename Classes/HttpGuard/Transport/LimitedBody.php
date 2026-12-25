<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Netresearch\HttpGuard\PublicFetchLimitException;
use Netresearch\HttpGuard\PublicFetchLimits;
use Psr\Http\Message\StreamInterface;
use Throwable;

/** @internal Receives the answer of one Public Fetch and keeps its limits. */
final class LimitedBody implements StreamInterface
{
    use StreamDecoratorTrait;

    /**
     * Far more than an answer needs. libcurl stops at 300 KiB from version 8.3.0 on. An older one takes header lines
     * without end, and Guzzle keeps all of them in memory.
     */
    private const MAX_HEADER_BYTES = 262_144;

    private StreamInterface $stream;
    private readonly float $end;
    private int $size        = 0;
    private int $headerBytes = 0;
    private bool $exceeded   = false;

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
        $this->exceeded    = false;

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
     * Takes the size of the header lines that have arrived so far.
     *
     * @throws PublicFetchLimitException if they are too large
     */
    public function headers(int $bytes): void
    {
        $this->headerBytes = $bytes;
        if ($bytes > self::MAX_HEADER_BYTES) {
            throw $this->tooManyHeaders();
        }
    }

    /** Takes nothing that exceeds the limit. libcurl ends the transfer when a sink takes less than it offers. */
    public function write(string $string): int
    {
        if (strlen($string) > $this->limits->maxBytes - $this->size) {
            $this->exceeded = true;

            return 0;
        }
        $written = $this->stream->write($string);
        $this->size += $written;

        return $written;
    }

    /** The limit that ended the fetch, null when it was none. */
    public function violation(?Throwable $failure = null): ?PublicFetchLimitException
    {
        if ($failure instanceof PublicFetchLimitException) {
            return $failure;
        }
        if ($this->headerBytes > self::MAX_HEADER_BYTES) {
            return $this->tooManyHeaders($failure);
        }
        if ($this->exceeded) {
            return new PublicFetchLimitException(sprintf('Public Fetch: the answer is larger than %d bytes', $this->limits->maxBytes), 0, $failure);
        }

        // libcurl measures the time with a clock of its own, so its timeout can come a little early.
        return $failure instanceof Throwable && $this->end - $this->now() < 0.05 ? $this->late($failure) : null;
    }

    private function tooManyHeaders(?Throwable $failure = null): PublicFetchLimitException
    {
        return new PublicFetchLimitException(sprintf('Public Fetch: the headers of the answer are larger than %d bytes', self::MAX_HEADER_BYTES), 0, $failure);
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
