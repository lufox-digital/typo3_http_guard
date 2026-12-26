<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * The answer to a Public Fetch is larger or takes longer than its limits allow, or it is compressed more than once. Code
 * that catches the exceptions of Guzzle or of PSR-18 for an unreachable server catches this one as well.
 *
 * @api
 */
final class PublicFetchLimitException extends RuntimeException implements GuzzleException {}
