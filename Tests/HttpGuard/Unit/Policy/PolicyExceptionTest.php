<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\TransferException;
use InvalidArgumentException;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\Transport\RuntimeSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;

final class PolicyExceptionTest extends TestCase
{
    #[DataProvider('reasons')]
    public function testARefusalIsHandledLikeAServerThatCannotBeReached(string $reason): void
    {
        $refusal = new PolicyException($reason);

        // What the TYPO3 Core and extensions catch around a request.
        self::assertInstanceOf(TransferException::class, $refusal);
        self::assertInstanceOf(GuzzleException::class, $refusal);
        self::assertInstanceOf(ClientExceptionInterface::class, $refusal);
        // Retry middleware commonly repeats a request that ended with this one.
        self::assertNotInstanceOf(ConnectException::class, $refusal);
        // What tells a refusal from a failed transfer.
        self::assertInstanceOf(OutboundPolicyExceptionInterface::class, $refusal);
        self::assertSame($reason, $refusal->reasonCode());
        self::assertSame('Outbound HTTP policy: ' . $reason, $refusal->getMessage());
        self::assertSame(0, $refusal->getCode());
        self::assertNull($refusal->getPrevious());
    }

    /** @return iterable<string,array{string}> */
    public static function reasons(): iterable
    {
        foreach (PolicyException::REASONS as $reason) {
            yield $reason => [$reason];
        }
    }

    public function testNoRequestIsKept(): void
    {
        $refusal = new PolicyException('address_forbidden');
        if (RuntimeSupport::major() === 7) {
            self::assertFalse(method_exists($refusal, 'getRequest'));

            return;
        }
        $request = $refusal->getRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('', (string) $request->getUri());
        self::assertSame([], $request->getHeaders());
        self::assertSame('', (string) $request->getBody());
    }

    public function testAnUnknownReasonIsAProgrammingError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown policy reason');
        new PolicyException('address_forbidden ');
    }
}
