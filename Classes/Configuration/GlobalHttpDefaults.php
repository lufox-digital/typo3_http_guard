<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Configuration;

use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\Transport\ObservedRequest;

final class GlobalHttpDefaults
{
    /** @param array<string, mixed> $http
     * @return array<string, mixed> */
    public function apply(array $http, GuardConfig $config): array
    {
        if ($config->mode === 'disabled') {
            return $http;
        }
        $current     = $http['allow_redirects'] ?? true;
        $coreDefault = ['max' => 5, 'strict' => false];
        if (!array_key_exists('allow_redirects', $http) || $current === true || $current === $coreDefault) {
            $max = min(5, $config->data['redirects']['max']);
            if ($config->mode === 'enforce') {
                $http['allow_redirects'] = $max === 0 ? false : ['max' => $max, 'strict' => false];
            } elseif ($max === 0 && (!array_key_exists('allow_redirects', $http) || $http['allow_redirects'] !== null)) {
                // Observe mode keeps following as the Core default does, where enforce mode follows no redirect.
                // Guzzle drops null, which follows no redirect either. Clients are created later, so an absent
                // setting stays without values, for Guzzle to complete.
                $http['allow_redirects'] = ObservedRequest::markUnfollowedInEnforceMode(is_array($current) ? $current : []);
            }
        }

        return $http;
    }
}
