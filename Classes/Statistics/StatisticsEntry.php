<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

/**
 * One aggregated counter: all policy decisions of one hour that share the same caller,
 * destination identifier, scheme, port, mode, decision, reason, profile and address class.
 * Empty strings and port 0 mean "not known for this decision".
 *
 * @internal
 */
final readonly class StatisticsEntry
{
    public const HOST_PLAIN  = 'plain';
    public const HOST_HMAC   = 'hmac';
    public const HOST_NONE   = 'none';
    public const HOST_FOLDED = 'folded';

    /** Decisions on requests that failed a check and were sent all the same, as observe mode does. */
    public const SENT_ANYWAY = ['would_deny', 'unverifiable'];

    public function __construct(
        public int $bucket,
        public string $caller,
        public string $host,
        public string $hostMode,
        public string $scheme,
        public int $port,
        public string $guardMode,
        public string $decision,
        public string $reasonCode,
        public string $profileId,
        public string $addressClass,
        public int $hits,
        public int $firstSeen,
        public int $lastSeen,
    ) {}

    /** Identifies the counter inside its hour bucket. */
    public function key(): string
    {
        return hash(
            'sha256',
            implode(
                "\x1f",
                [
                    $this->caller,
                    $this->host,
                    $this->hostMode,
                    $this->scheme,
                    $this->port,
                    $this->guardMode,
                    $this->decision,
                    $this->reasonCode,
                    $this->profileId,
                    $this->addressClass,
                ],
            ),
        );
    }

    /** The hour bucket that a time belongs to: the start of its hour in UTC. */
    public static function hour(int $time): int
    {
        return $time - $time % 3600;
    }

    /**
     * The same decision without its destination and port. Destination and port are the only
     * dimensions a request URL controls, so folding them bounds the number of counters.
     */
    public function folded(): self
    {
        return new self(
            $this->bucket,
            $this->caller,
            '',
            self::HOST_FOLDED,
            $this->scheme,
            0,
            $this->guardMode,
            $this->decision,
            $this->reasonCode,
            $this->profileId,
            $this->addressClass,
            $this->hits,
            $this->firstSeen,
            $this->lastSeen,
        );
    }

    public function merged(self $other): self
    {
        return new self(
            $this->bucket,
            $this->caller,
            $this->host,
            $this->hostMode,
            $this->scheme,
            $this->port,
            $this->guardMode,
            $this->decision,
            $this->reasonCode,
            $this->profileId,
            $this->addressClass,
            $this->hits + $other->hits,
            min($this->firstSeen, $other->firstSeen),
            max($this->lastSeen, $other->lastSeen),
        );
    }

    /** True when the request was not stopped: allowed, or only observed in observe mode. */
    public function sent(): bool
    {
        return $this->decision !== 'deny';
    }

    /** The same counter with another recorded form of its host. */
    public function withHost(string $host, string $hostMode): self
    {
        return new self(
            $this->bucket,
            $this->caller,
            $host,
            $hostMode,
            $this->scheme,
            $this->port,
            $this->guardMode,
            $this->decision,
            $this->reasonCode,
            $this->profileId,
            $this->addressClass,
            $this->hits,
            $this->firstSeen,
            $this->lastSeen,
        );
    }

    /** True while the counter is tied to a destination: it names a host or a port and was not folded. */
    public function specific(): bool
    {
        return $this->hostMode !== self::HOST_FOLDED && ($this->host !== '' || $this->port !== 0);
    }

    /** True for every decision that is not a plain allow. */
    public function violation(): bool
    {
        return $this->decision !== 'allow';
    }
}
