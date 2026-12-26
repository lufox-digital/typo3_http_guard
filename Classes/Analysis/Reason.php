<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;

/**
 * The rule that a decision found violated: its reason code. The code "address_forbidden" covers
 * very different cases, from the metadata service of a cloud provider to a reserved range, so
 * the recorded address class tells them apart: "address_forbidden.metadata".
 *
 * @internal
 */
final class Reason
{
    public const ADDRESS_METADATA = 'address_forbidden.metadata';
    public const ADDRESS_MIXED    = 'address_forbidden.mixed';
    public const ADDRESS_LOCAL    = 'address_forbidden.local';
    public const ADDRESS_INTERNAL = 'address_forbidden.internal';
    public const ADDRESS_OTHER    = 'address_forbidden.other';

    /** Every reason the guard states, the most serious first. */
    public const ALL = [
        self::ADDRESS_METADATA,
        self::ADDRESS_MIXED,
        self::ADDRESS_LOCAL,
        self::ADDRESS_INTERNAL,
        'redirect_forbidden',
        'endpoint_mismatch',
        self::ADDRESS_OTHER,
        'grant_invalid',
        'authority_mismatch',
        'invalid_target',
        'scheme_forbidden',
        'option_forbidden',
        'proxy_unsupported',
        'transport_unsupported',
        'resolution_unverified',
        'resolution_limit',
        'configuration_invalid',
    ];

    /** The one code whose reasons the address class tells apart. */
    public const CODE_ADDRESS = 'address_forbidden';

    private const ADDRESSES = [
        'metadata_hard_deny' => self::ADDRESS_METADATA,
        'platform_hard_deny' => self::ADDRESS_METADATA,
        // The guard records only that a DNS answer held addresses of several classes. One of
        // them can be a metadata address, so such an answer is not ranked below one.
        'mixed'    => self::ADDRESS_MIXED,
        'loopback' => self::ADDRESS_LOCAL,
        // 0.0.0.0 and :: (the unspecified address) reach services of the local host.
        'unspecified_or_this_network' => self::ADDRESS_LOCAL,
        'link_local'                  => self::ADDRESS_INTERNAL,
        'private_ipv4'                => self::ADDRESS_INTERNAL,
        'unique_local_ipv6'           => self::ADDRESS_INTERNAL,
        'shared_cgnat'                => self::ADDRESS_INTERNAL,
    ];

    /** The reason of a decision, an empty string for an allowed one. */
    public static function of(StatisticsEntry $entry): string
    {
        return $entry->reasonCode === self::CODE_ADDRESS ? self::ADDRESSES[$entry->addressClass] ?? self::ADDRESS_OTHER : $entry->reasonCode;
    }

    /** The reason code as the decision log and the manual write it. */
    public static function code(string $reason): string
    {
        return str_starts_with($reason, self::CODE_ADDRESS . '.') ? self::CODE_ADDRESS : $reason;
    }
}
