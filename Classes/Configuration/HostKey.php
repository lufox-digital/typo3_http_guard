<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Configuration;

use Netresearch\HttpGuard\GuardConfig;

/**
 * The key that turns the hosts in the decision log into pseudonyms. The policy names an environment
 * variable, and the key itself is only there.
 *
 * @internal
 */
final class HostKey
{
    /** No host name, so that a fingerprint does not show the pseudonym of a host. */
    private const TEXT = 'nr_http_guard: fingerprint of logging.hostHmacKeyEnv';

    /** Null if hosts are logged in clear text or not at all. */
    public static function read(GuardConfig $config): ?string
    {
        $logging = $config->data['logging'];
        $key     = $logging['hostMode'] === 'hash' && $logging['hostHmacKeyEnv'] !== null ? getenv($logging['hostHmacKeyEnv'], true) : false;

        return $key === false || $key === '' ? null : $key;
    }

    /**
     * Servers with the same key have the same fingerprint. Nobody can compute the key from it. It confirms a
     * guess, as a pseudonym in the log does: only a random key is safe from that.
     */
    public static function fingerprint(GuardConfig $config): ?string
    {
        $key = self::read($config);

        return $key === null ? null : substr(hash_hmac('sha256', self::TEXT, $key), 0, 8);
    }
}
