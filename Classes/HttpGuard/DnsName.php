<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

/**
 * @internal Names inside DNS records and in the questions that follow from them. RFC 2181, section 11, permits more in them
 *           than in the host of a URL; the underscore is in use. For the host of a URL TargetNormalizer::host() applies.
 */
final class DnsName
{
    /** Returns the name in lower case and without the final dot. */
    public static function canonical(string $name): string
    {
        $name = strtolower($name);
        if (str_ends_with($name, '.')) {
            $name = substr($name, 0, -1);
        }
        if (strlen($name) > 253 || preg_match('/^[a-z0-9_-]{1,63}(?:\.[a-z0-9_-]{1,63})*$/D', $name) !== 1) {
            throw new PolicyException('resolution_unverified');
        }
        // A name of numbers only could be taken for an address.
        if (preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*$/D', $name) === 1) {
            throw new PolicyException('resolution_unverified');
        }

        return $name;
    }
}
