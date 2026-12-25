<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Core;

use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\PolicyException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * TYPO3 keeps one HTTP client in its container for the whole process. An extension that takes it while TYPO3
 * starts must not leave a client without the guard to all others.
 */
final class EarlyClientTest extends FunctionalTestCase
{
    use RefusedRequests;

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard', 'typo3conf/ext/nr_http_guard/Tests/Functional/Core/Fixtures/Extensions/early_client'];

    #[Test]
    public function aRequestWhileTypo3StartsIsRefused(): void
    {
        self::assertSame(PolicyException::CONFIGURATION_INVALID, $this->early()['factory']);
        self::assertSame(PolicyException::CONFIGURATION_INVALID, $this->early()['reason']);
    }

    #[Test]
    public function theClientOfTheContainerIsGuardedAfterTheStart(): void
    {
        $early = $this->early()['client'];
        self::assertInstanceOf(ClientInterface::class, $early);
        foreach ([$early, $this->get(ClientInterface::class), $this->get(GuzzleClientInterface::class)] as $client) {
            self::assertSame(PolicyException::ADDRESS_FORBIDDEN, self::refusal(static fn () => $client->sendRequest(new Request('GET', self::REFUSED))));
        }
    }

    /** @return array<array-key,mixed> what the extension kept */
    private function early(): array
    {
        $early = $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['early_client'] ?? null;
        self::assertIsArray($early);

        return $early;
    }
}
