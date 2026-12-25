<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

/** The names that the guard gives to groups of addresses, read from the shipped rules. */
final class AddressClasses
{
    /** Classes that no rule names: an answer with several classes, and everything without a rule. */
    private const BUILT_IN = ['mixed', 'unknown', 'ordinary_global_unicast', 'unallocated_or_non_global_ipv6'];

    /** @return list<string> */
    public static function all(): array
    {
        return array_values(array_unique([...self::BUILT_IN, ...array_column(self::rules(), 'class')]));
    }

    /** @return array<string,bool> class of a rule => whether a profile can allow its addresses */
    public static function exceptable(): array
    {
        $classes = [];
        foreach (self::rules() as $rule) {
            // An IPv4 address in the notation of IPv6 takes the class of the IPv4 address.
            if ($rule['class'] !== 'ipv4_mapped_normalize') {
                $classes[$rule['class']] = $rule['endpoint'] !== 'forbidden';
            }
        }

        return $classes;
    }

    /** @return list<array{class:string,endpoint:string}> */
    private static function rules(): array
    {
        $rules = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Resources/Private/HttpGuard/data/security-corpus/address-rules.json'), true, 512, JSON_THROW_ON_ERROR);

        return [...$rules['iana_special_rules'], ...$rules['supplemental_rules'], ...$rules['provider_hard_denies']];
    }
}
