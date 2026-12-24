<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Functional\Core;

use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Tests\Functional\Core\Fixtures\OwnRequestFactory;
use Netresearch\NrHttpGuard\Tests\Functional\Core\Fixtures\RequestAfterTheBoot;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/** An extension that loads after HTTP Guard and changes the services both of them use. */
final class OtherExtensionTest extends FunctionalTestCase
{
    use RefusedRequests;

    protected array $testExtensionsToLoad = ['netresearch/nr-http-guard', 'typo3conf/ext/nr_http_guard/Tests/Functional/Core/Fixtures/Extensions/other_extension'];

    protected function setUp(): void
    {
        RequestAfterTheBoot::$reasons = [];
        parent::setUp();
    }

    /** TYPO3 starts, and every path stays guarded, although the PSR-17 factory is not the one of the guard. */
    #[Test]
    public function anotherPsr17FactoryDoesNotStopTheSite(): void
    {
        $factory = $this->get(RequestFactoryInterface::class);
        self::assertInstanceOf(OwnRequestFactory::class, $factory);

        self::assertSame(PolicyException::ADDRESS_FORBIDDEN, self::refusal(fn () => $this->get(RequestFactory::class)->request(self::REFUSED)));
        self::assertSame(PolicyException::ADDRESS_FORBIDDEN, self::refusal(fn () => $this->get(ClientInterface::class)->sendRequest($factory->createRequest('GET', self::REFUSED))));
    }

    /** The manual names the identifier to run after. Without the guard the address would not be judged. */
    #[Test]
    public function aListenerThatRunsAfterTheGuardMaySendRequests(): void
    {
        self::assertSame([PolicyException::ADDRESS_FORBIDDEN], RequestAfterTheBoot::$reasons);
    }
}
