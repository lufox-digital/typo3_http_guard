<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

/**
 * Loaded only in isolated PHPUnit processes. Lists the variables of a request next to the environment
 * of the process, as PHP-FPM does, without putting them into that environment.
 */
final class RequestEnvironmentProbe
{
    /** @var array<string,string> What the SAPI lists for the request; such an entry replaces a process variable of the same name in the list */
    public static array $requestVariables = [];

    /** @var list<string> Process variables that the list leaves out */
    public static array $unlisted = [];

    /** Looks names of the process up regardless of letter case, as Windows does */
    public static bool $windows = false;
}

/** @return string|array<array-key,string>|false */
function getenv(?string $name = null, bool $local_only = false): string|array|false
{
    if ($name === null) {
        return array_diff_key(RequestEnvironmentProbe::$requestVariables + \getenv(null, $local_only), array_flip(RequestEnvironmentProbe::$unlisted));
    }
    // PHP answers a lookup that is not local from the request first, except for a name that is a prefix
    // of HTTP_PROXY in any letter case, such as http_proxy (sapi_getenv() in main/SAPI.c of php-src).
    if (!$local_only && strncasecmp($name, 'HTTP_PROXY', strlen($name)) !== 0 && array_key_exists($name, RequestEnvironmentProbe::$requestVariables)) {
        return RequestEnvironmentProbe::$requestVariables[$name];
    }

    if (RequestEnvironmentProbe::$windows) {
        foreach (\getenv(null, $local_only) as $stored => $value) {
            if (strcasecmp((string) $stored, $name) === 0) {
                return $value;
            }
        }

        return false;
    }

    return \getenv($name, $local_only);
}
