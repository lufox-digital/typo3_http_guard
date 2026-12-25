<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

use Netresearch\HttpGuard\GuardConfig;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;

/**
 * Where a request went or was meant to go: the recorded form of the host, scheme and port.
 *
 * Decisions without a recorded host share one destination per scheme and port, and so do the
 * decisions whose destination was summed up because their hour was full.
 *
 * @internal
 */
final readonly class Destination
{
    /** Characters shown of a pseudonym, which has 64. */
    public const PSEUDONYM_LENGTH = 12;

    private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    /** @param string $mode StatisticsEntry::HOST_* value */
    public function __construct(
        public string $mode,
        public string $host,
        public string $scheme,
        public int $port,
    ) {}

    public static function of(StatisticsEntry $entry): self
    {
        $mode = match ($entry->hostMode) {
            StatisticsEntry::HOST_PLAIN, StatisticsEntry::HOST_HMAC, StatisticsEntry::HOST_FOLDED => $entry->hostMode,
            default                                                                               => StatisticsEntry::HOST_NONE,
        };

        return new self($mode, in_array($mode, [StatisticsEntry::HOST_PLAIN, StatisticsEntry::HOST_HMAC], true) ? $entry->host : '', $entry->scheme, $entry->port);
    }

    /** The port that is meant when an address of the scheme names none, 0 for other schemes. */
    public static function defaultPort(string $scheme): int
    {
        return self::DEFAULT_PORTS[$scheme] ?? 0;
    }

    /** True when the counters name the host, in clear text or as a pseudonym. */
    public function named(): bool
    {
        return $this->host !== '';
    }

    /** True for the destination of a connection profile: a protocol other than HTTP was recorded. */
    public function connection(): bool
    {
        return in_array($this->scheme, GuardConfig::CONNECTION_SCHEMES, true);
    }

    /** Tells destinations apart; not meant for display. */
    public function key(): string
    {
        return implode(' ', [$this->mode, $this->scheme, $this->port, $this->host]);
    }

    /**
     * The destination as an address without a path, such as "http://intranet.example:8080".
     * The default port of the scheme is left out, a pseudonym is shortened unless the complete
     * one is asked for. An empty string when the counters do not name the host.
     */
    public function address(bool $complete = false): string
    {
        if (!$this->named()) {
            return '';
        }
        $host = $this->mode === StatisticsEntry::HOST_HMAC && !$complete ? substr($this->host, 0, self::PSEUDONYM_LENGTH) : $this->host;
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        return ($this->scheme === '' ? '' : $this->scheme . '://') . $host . ($this->port === 0 || $this->port === self::defaultPort($this->scheme) ? '' : ':' . $this->port);
    }

    /** A complete address as address() shows it: only a pseudonym in it is shortened. */
    public static function shorten(string $address): string
    {
        return (string) preg_replace('~^((?:[a-z]+://)?[0-9a-f]{' . self::PSEUDONYM_LENGTH . '})[0-9a-f]{' . (64 - self::PSEUDONYM_LENGTH) . '}(?=:|$)~D', '$1', $address);
    }
}
