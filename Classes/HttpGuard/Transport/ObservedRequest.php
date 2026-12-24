<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use GuzzleHttp\RedirectMiddleware;
use ReflectionClass;

/**
 * Observe mode only. The boundary passes down with a request what it was when it passed there; the
 * terminal compares it, as enforce mode does with its envelope. Whoever of the two finds that enforce
 * mode would not have sent the request reports that and records it here. The boundary then does not
 * judge the response of the request.
 */
final class ObservedRequest
{
    public const OPTION = 'nr_http_guard_observation';

    public bool $refused = false;

    /**
     * @param string|null $origin        the origin at the boundary; null when enforce mode refuses the request there
     * @param mixed       $handler       the handler option at the boundary
     * @param string|null $correlationId the identifier that the events of this request share
     */
    public function __construct(
        public readonly ?string $origin,
        public readonly bool $publicFetch = false,
        public readonly mixed $handler = null,
        public readonly ?string $correlationId = null,
    ) {
        $this->refused = $origin === null;
    }

    /**
     * Key inside a redirect setting, with the values it stands for. Guzzle ignores a key it does not know there
     * and keeps it when it completes the setting. A request or a client that sets its own redirects replaces
     * the setting and the key with it.
     */
    private const UNFOLLOWED = 'nr_http_guard_unfollowed';

    /**
     * Marks a default redirect setting that observe mode follows where enforce mode installs one that follows
     * no redirect: for an endpoint profile without redirects or with redirects.max 0. The values of the
     * setting stay as they are, and Guzzle completes it with its defaults as it does without the mark.
     * Neither the boundary nor the terminal judges it as a setting of the caller.
     *
     * @param array<array-key,mixed>|null $setting null when there is no setting: a client then copies the
     *                                             defaults of Guzzle at the moment it is created
     *
     * @return array<array-key,mixed>
     */
    public static function markUnfollowedInEnforceMode(?array $setting = null): array
    {
        $setting ??= self::guzzleDefaults();

        return [self::UNFOLLOWED => $setting] + $setting;
    }

    /**
     * Whether a redirect setting is a marked one, completed by Guzzle or not: enforce mode would not have
     * followed it. A setting that a caller derived from a marked one by changing a value is its own.
     */
    public static function unfollowedInEnforceMode(mixed $setting): bool
    {
        if (!is_array($setting) || !is_array($setting[self::UNFOLLOWED] ?? null)) {
            return false;
        }
        $defaults = $setting[self::UNFOLLOWED] + self::guzzleDefaults();
        unset($setting[self::UNFOLLOWED]);
        foreach ($setting as $key => $value) {
            if (!array_key_exists($key, $defaults) || $defaults[$key] !== $value) {
                return false;
            }
        }

        return true;
    }

    /** @return array<array-key,mixed> The defaults of Guzzle 7, which an application can change, or the constant ones of Guzzle 8 */
    private static function guzzleDefaults(): array
    {
        $middleware = new ReflectionClass(RedirectMiddleware::class);
        $defaults   = $middleware->hasProperty('defaultSettings') ? $middleware->getStaticPropertyValue('defaultSettings') : $middleware->getConstant('DEFAULT_SETTINGS');

        return is_array($defaults) ? $defaults : [];
    }
}
