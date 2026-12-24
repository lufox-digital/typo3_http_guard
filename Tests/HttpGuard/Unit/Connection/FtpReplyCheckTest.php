<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Connection;

use Netresearch\HttpGuard\Transport\FtpReplyCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FtpReplyCheckTest extends TestCase
{
    #[DataProvider('replies')]
    public function testAPassiveReplyMustNameThePeerAndAnAcceptedPort(string $reply, ?string $refusal): void
    {
        $check = new FtpReplyCheck(['203.0.113.7'], [50000, 50100]);
        self::assertTrue($check->accepts("220 ready\r\n", '203.0.113.7'));
        self::assertSame($refusal === null, $check->accepts($reply, '203.0.113.7'));
        self::assertSame($refusal, $check->refusal());
    }

    public static function replies(): iterable
    {
        // 195 * 256 + 80 = 50000, 195 * 256 + 180 = 50100
        yield 'PASV first port' => ["227 Entering Passive Mode (203,0,113,7,195,80)\r\n", null];
        yield 'PASV last port' => ["227 Entering Passive Mode (203,0,113,7,195,180).\r\n", null];
        yield 'PASV without parentheses' => ["227 =203,0,113,7,195,80\r\n", null];
        yield 'PASV port below' => ["227 Entering Passive Mode (203,0,113,7,195,79)\r\n", 'endpoint_mismatch'];
        yield 'PASV port above' => ["227 Entering Passive Mode (203,0,113,7,195,181)\r\n", 'endpoint_mismatch'];
        yield 'PASV other address' => ["227 Entering Passive Mode (203,0,113,8,195,80)\r\n", 'endpoint_mismatch'];
        yield 'PASV private address behind NAT' => ["227 Entering Passive Mode (10,0,0,7,195,80)\r\n", 'endpoint_mismatch'];
        // A release of libcurl that keeps the low 16 bits would connect to port 80.
        yield 'PASV port number that overflows' => ["227 Entering Passive Mode (203,0,113,7,256,80)\r\n", 'endpoint_mismatch'];
        // 194 * 256 + 336 is 50000 as well.
        yield 'PASV second number that overflows' => ["227 Entering Passive Mode (203,0,113,7,194,336)\r\n", 'endpoint_mismatch'];
        // libcurl takes the first six numbers it finds.
        yield 'PASV with an earlier number' => ["227 mode 1 (203,0,113,7,195,80)\r\n", 'endpoint_mismatch'];
        yield 'PASV with seven numbers' => ["227 Entering Passive Mode (9,203,0,113,7,195,80)\r\n", 'endpoint_mismatch'];
        yield 'PASV with blanks' => ["227 Entering Passive Mode (203, 0, 113, 7, 195, 80)\r\n", 'endpoint_mismatch'];
        yield 'PASV without numbers' => ["227 Entering Passive Mode\r\n", 'endpoint_mismatch'];
        yield 'EPSV first port' => ["229 Entering Extended Passive Mode (|||50000|)\r\n", null];
        yield 'EPSV last port' => ["229 Entering Extended Passive Mode (|||50100|)\r\n", null];
        yield 'EPSV other delimiter' => ["229 Entering Extended Passive Mode (!!!50000!)\r\n", null];
        yield 'EPSV port below' => ["229 Entering Extended Passive Mode (|||49999|)\r\n", 'endpoint_mismatch'];
        yield 'EPSV port above' => ["229 Entering Extended Passive Mode (|||50101|)\r\n", 'endpoint_mismatch'];
        yield 'EPSV with an address' => ["229 Entering Extended Passive Mode (|1|203.0.113.8|50000|)\r\n", 'endpoint_mismatch'];
        yield 'EPSV with a digit as delimiter' => ["229 Entering Extended Passive Mode (111500001)\r\n", 'endpoint_mismatch'];
        yield 'EPSV with an earlier parenthesis' => ["229 mode (|||6379|) (|||50000|)\r\n", 'endpoint_mismatch'];
        yield 'EPSV without a port' => ["229 Entering Extended Passive Mode (||||)\r\n", 'endpoint_mismatch'];
        yield 'both lines in one chunk' => ["200 ok\r\n229 Entering Extended Passive Mode (|||6379|)\r\n", 'endpoint_mismatch'];
        yield 'line without an end' => ['229 Entering Extended Passive Mode (|||6379|)', 'endpoint_mismatch'];
        yield 'text line of a longer reply' => ["227-this is no address\r\n", null];
        yield 'other reply with numbers' => ["150 opening (203,0,113,8,0,22)\r\n", null];
    }

    public function testTheFirstReplyFromAnotherPeerIsRefused(): void
    {
        $check = new FtpReplyCheck(['203.0.113.7'], FtpReplyCheck::DEFAULT_DATA_PORTS);
        self::assertFalse($check->accepts("220 ready\r\n", '203.0.113.8'));
        self::assertSame('transport_unsupported', $check->refusal());
    }

    /** libcurl 8.24.0 reports the address of the control connection after the login only. */
    public function testAPassiveReplyNeedsAKnownPeerAndEarlierRepliesDoNot(): void
    {
        foreach (["227 Entering Passive Mode (203,0,113,7,195,80)\r\n", "229 Entering Extended Passive Mode (|||50000|)\r\n"] as $reply) {
            $check = new FtpReplyCheck(['203.0.113.7'], [50000, 50100]);
            self::assertTrue($check->accepts("220 ready\r\n", ''));
            self::assertTrue($check->accepts("230 logged in\r\n", ''));
            self::assertFalse($check->accepts($reply, ''));
            self::assertSame('transport_unsupported', $check->refusal());
        }
    }

    public function testAModeWithoutAPinJudgesTheReplyAgainstTheConnectedPeer(): void
    {
        $check = new FtpReplyCheck(null, FtpReplyCheck::DEFAULT_DATA_PORTS);
        self::assertTrue($check->accepts("220 ready\r\n", '203.0.113.8'));
        self::assertTrue($check->accepts("227 Entering Passive Mode (203,0,113,8,4,0)\r\n", '203.0.113.8'));
        self::assertFalse($check->accepts("227 Entering Passive Mode (203,0,113,8,3,255)\r\n", '203.0.113.8'));
    }

    public function testARefusalStays(): void
    {
        $check = new FtpReplyCheck(['203.0.113.7'], [50000, 50100]);
        self::assertFalse($check->accepts("229 Entering Extended Passive Mode (|||6379|)\r\n", '203.0.113.7'));
        self::assertFalse($check->accepts("229 Entering Extended Passive Mode (|||50000|)\r\n", '203.0.113.7'));
        self::assertSame('endpoint_mismatch', $check->refusal());
    }
}
