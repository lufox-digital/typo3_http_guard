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

    private StreamInterface $stream;
    private readonly float $end;
    private int $size      = 0;
    private bool $exceeded = false;

    public function __construct(private readonly PublicFetchLimits $limits)
    {
        $this->end    = $this->now() + $limits->seconds;
        $this->stream = $this->storage();
    }

    /**
     * Prepares the options for the next answer. Every redirect and every repeated request brings an answer of its
     * own: the body of the one before is dropped, and only the time that is left counts. A shorter time in the
     * options stays.
     *
     * @param array<array-key,mixed> $options
     *
     * @return array<array-key,mixed>
     */
    public function next(array $options): array
    {
        $left = $this->end - $this->now();
        if ($left < 0.001) {
            // Less than a millisecond would become 0 below, which means no limit.
            throw $this->late();
        }
        $this->stream   = $this->storage();
        $this->size     = 0;
        $this->exceeded = false;
        foreach (['timeout' => $left, 'connect_timeout' => min($left, $this->limits->connectSeconds)] as $name => $limit) {
            $value = $options[$name] ?? 0;
            // 0 means no limit. The option check judges a value that is no number.
            if (is_int($value) || is_float($value)) {
                $options[$name] = $value > 0 ? min($value, $limit) : $limit;
            }
        }

        return $options;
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
        if ($this->exceeded) {
            return new PublicFetchLimitException(sprintf('Public Fetch: the answer is larger than %d bytes', $this->limits->maxBytes), 0, $failure);
        }

        // libcurl measures the time with a clock of its own, so its timeout can come a little early.
        return $failure instanceof Throwable && $this->end - $this->now() < 0.05 ? $this->late($failure) : null;
    }

    private function late(?Throwable $failure = null): PublicFetchLimitException
    {
        return new PublicFetchLimitException(sprintf('Public Fetch: the answer took longer than %s seconds', $this->limits->seconds), 0, $failure);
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
