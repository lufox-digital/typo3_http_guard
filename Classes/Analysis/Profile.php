<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

use DateTimeImmutable;
use Netresearch\HttpGuard\ConnectionProfile;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\Transport\FtpReplyCheck;

/** @internal What the policy says about a profile: an endpoint profile for HTTP, or a connection profile for file transfers and sockets. */
final readonly class Profile
{
    public const KIND_ENDPOINT   = 'endpoint';
    public const KIND_CONNECTION = 'connection';

    /**
     * @param self::KIND_*        $kind
     * @param string              $address     origin of an endpoint profile, target of a connection profile
     * @param string              $reviewAfter date as configured, or an empty string
     * @param int                 $expiresAt   time of the expiry, 0 without one
     * @param list<string>        $methods     HTTP methods, only of an endpoint profile
     * @param string              $redirects   rule for redirects, only of an endpoint profile
     * @param array{int,int}|null $dataPorts   first and last port for the data connection of a file transfer
     */
    public function __construct(
        public string $kind,
        public string $address = '',
        public string $owner = '',
        public string $purpose = '',
        public string $reviewAfter = '',
        public int $expiresAt = 0,
        public array $methods = [],
        public string $redirects = '',
        public ?array $dataPorts = null,
    ) {}

    /** @return array<string,self> all profiles of the policy; an identifier belongs to one of the two kinds only */
    public static function ofPolicy(GuardConfig $policy): array
    {
        $profiles = [];
        foreach ($policy->data['endpoints'] as $id => $endpoint) {
            $profiles[$id] = new self(
                self::KIND_ENDPOINT,
                $endpoint['origin'],
                $endpoint['owner'],
                $endpoint['purpose'],
                $endpoint['reviewAfter'] ?? '',
                self::instant($endpoint['expiresAt']),
                methods: $endpoint['methods'],
                redirects: $endpoint['redirects'],
            );
        }
        foreach ($policy->connections as $id => $connection) {
            $profiles[$id] = new self(
                self::KIND_CONNECTION,
                $connection['target'],
                $connection['owner'],
                $connection['purpose'],
                $connection['reviewAfter'] ?? '',
                self::instant($connection['expiresAt']),
                dataPorts: in_array($connection['scheme'], ConnectionProfile::FILE_TRANSFER_SCHEMES, true) ? $connection['dataPorts'] ?? FtpReplyCheck::DEFAULT_DATA_PORTS : null,
            );
        }

        return $profiles;
    }

    /** Whether the review date has passed. A profile without one is never due. */
    public function overdue(DateTimeImmutable $now): bool
    {
        return $this->reviewAfter !== '' && $this->reviewAfter < $now->format('Y-m-d');
    }

    /** Whether the profile has expired at this time. One without an expiry never does. */
    public function expired(DateTimeImmutable $now): bool
    {
        return $this->expiresAt > 0 && $now->getTimestamp() >= $this->expiresAt;
    }

    private static function instant(?string $date): int
    {
        return $date === null ? 0 : (new DateTimeImmutable($date))->getTimestamp();
    }
}
