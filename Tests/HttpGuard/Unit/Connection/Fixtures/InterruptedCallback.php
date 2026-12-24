<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use RuntimeException;
use SensitiveParameter;

/**
 * Loaded only in isolated PHPUnit processes. Throws where the client measures received data, as a
 * signal handler with a time budget does inside a callback of libcurl.
 */
function strlen(#[SensitiveParameter] string $value): int
{
    if (str_contains($value, 'downloaded-probe')) {
        throw new RuntimeException('interrupted');
    }

    return \strlen($value);
}
