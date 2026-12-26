<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Core;

use GuzzleHttp\Exception\ConnectException;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/** Observe mode prevents no request, not even that of an extension that TYPO3 loads before HTTP Guard. */
final class ObservedStartTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard', 'typo3conf/ext/nr_http_guard/Tests/Functional/Core/Fixtures/Extensions/early_client'];

    protected array $configurationToUseInTestInstance = ['EXTCONF' => ['nr_http_guard' => ['mode' => 'observe']]];

    #[Test]
    public function aRequestWhileTypo3StartsIsSent(): void
    {
        $early = $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['early_client'] ?? null;
        self::assertIsArray($early);
        // Nothing listens on the port of the request, so only a request that was sent ends with this exception.
        self::assertSame(ConnectException::class, $early['factory']);
        self::assertSame(ConnectException::class, $early['reason']);
    }
}
