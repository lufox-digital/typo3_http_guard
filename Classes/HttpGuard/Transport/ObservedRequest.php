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
 *
 * @internal
 */
final class ObservedRequest
{
    public const OPTION = 'nr_http_guard_observation';

    public bool $refused;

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
     * Key inside a redirect setting, with the maximum of enforce mode and the values the setting stands for.
     * Guzzle ignores a key it does not know there and keeps it when it completes the setting. A request or a
     * client that sets its own redirects replaces the setting and the key with it.
     */
    private const REPLACED = 'nr_http_guard_replaced';

    /**
     * Marks a default redirect setting that observe mode keeps where enforce mode installs one that follows
     * fewer redirects: with redirects.max below the default of five, or none for an endpoint profile without
     * redirects. The values of the setting stay as they are, and Guzzle completes it with its defaults as it
     * does without the mark. Neither the boundary nor the terminal judges it as a setting of the caller.
     *
     * @param int                         $max     how many redirects enforce mode follows
     * @param array<array-key,mixed>|null $setting null when there is no setting: a client then copies the
     *                                             defaults of Guzzle at the moment it is created
     *
     * @return array<array-key,mixed>
     */
    public static function markDefaultRedirects(int $max, ?array $setting = null): array
    {
        $setting ??= self::guzzleDefaults();

        return [self::REPLACED => [$max, $setting]] + $setting;
    }

    /**
     * What enforce mode has in place of a marked redirect setting, completed by Guzzle or not. Null for any
     * other setting: one that a caller derived from a marked one by changing a value is its own.
     *
     * @return array{max:int}|null and the values that both have in common
     */
    public static function redirectsInEnforceMode(mixed $setting): ?array
    {
        $mark = is_array($setting) ? $setting[self::REPLACED] ?? null : null;
        if (!is_array($setting) || !is_array($mark) || !is_int($mark[0] ?? null) || !is_array($mark[1] ?? null)) {
            return null;
        }
        $defaults = $mark[1] + self::guzzleDefaults();
        unset($setting[self::REPLACED]);
        foreach ($setting as $key => $value) {
            if (!array_key_exists($key, $defaults) || $defaults[$key] !== $value) {
                return null;
            }
        }

        return ['max' => $mark[0]] + $setting;
    }

    /** @return array<array-key,mixed> The defaults of Guzzle 7, which an application can change, or the constant ones of Guzzle 8 */
    private static function guzzleDefaults(): array
    {
        $middleware = new ReflectionClass(RedirectMiddleware::class);
        $defaults   = $middleware->hasProperty('defaultSettings') ? $middleware->getStaticPropertyValue('defaultSettings') : $middleware->getConstant('DEFAULT_SETTINGS');

        return is_array($defaults) ? $defaults : [];
    }
}
