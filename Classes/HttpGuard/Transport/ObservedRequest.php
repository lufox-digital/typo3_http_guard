<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use Closure;

/**
 * Observe mode only. The boundary passes it down with a request; the terminal records there that the
 * policy refuses the request, which enforce mode would not have sent. The terminal has reported that
 * refusal, and the boundary does not judge the response of the request.
 */
final class ObservedRequest
{
    public const OPTION = 'nr_http_guard_observation';

    public bool $refused = false;

    /** @var (Closure(mixed...): void)|null */
    private static ?Closure $unfollowed = null;

    /**
     * The redirect setting that observe mode installs where enforce mode installs one that follows no
     * redirect: for an endpoint profile without redirects or with redirects.max 0. Guzzle completes it
     * with its defaults and follows as it does without a setting; the hook, which does nothing, marks it.
     * Neither the boundary nor the terminal judges it as a setting of the caller.
     *
     * @return array{on_redirect: Closure(mixed...): void}
     */
    public static function redirectsUnfollowedInEnforceMode(): array
    {
        return ['on_redirect' => self::$unfollowed ??= static function (): void {
            // Intentionally empty: the identity of this closure is the marker. Guzzle passes arguments, which PHP ignores.
        }];
    }

    /** Whether a redirect setting is the one above, which enforce mode would not have followed. */
    public static function unfollowedInEnforceMode(mixed $setting): bool
    {
        return is_array($setting) && isset($setting['on_redirect']) && $setting['on_redirect'] === self::$unfollowed;
    }
}
