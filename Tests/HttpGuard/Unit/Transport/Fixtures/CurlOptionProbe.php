<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use CurlHandle;

/**
 * Loaded only in isolated PHPUnit processes, before the guard sets a cURL option for the first time.
 * Records each option the guard sets on a native handle and can refuse one, as libcurl may.
 */
final class CurlOptionProbe
{
    /** @var list<array{CurlHandle,int,mixed}> */
    public static array $calls = [];

    /** @var list<int> */
    public static array $refused = [];
}

function curl_setopt(CurlHandle $handle, int $option, mixed $value): bool
{
    CurlOptionProbe::$calls[] = [$handle, $option, $value];
    if (in_array($option, CurlOptionProbe::$refused, true)) {
        return false;
    }

    return \curl_setopt($handle, $option, $value);
}
