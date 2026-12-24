<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Transport;

use DateTimeImmutable;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Psr7\Request;
use LogicException;
use Netresearch\HttpGuard\ConnectionPlan;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\HttpGuard\Transport\TransferLease;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The address pin and the comparison of the connected address are the last address checks of an
 * attempt. They are exercised directly because a native transfer cannot produce these inputs offline.
 */
final class TransferLeaseAddressContractTest extends TestCase
{
    /** @param list<string> $approved */
    #[DataProvider('connectedAddresses')]
    public function testConnectedAddressIsAcceptedOnlyWhenItEqualsAnApprovedAddress(
        string $connected,
        array $approved,
        bool $accepted,
    ): void {
        $same = new ReflectionMethod(TransferLease::class, 'sameAddressIn');
        self::assertSame($accepted, $same->invoke(null, $connected, $approved));
    }

    /** @return iterable<string,array{string,list<string>,bool}> */
    public static function connectedAddresses(): iterable
    {
        yield 'same IPv4 address' => ['203.0.113.10', ['203.0.113.10'], true];
        yield 'IPv4-mapped connected address of an approved IPv4 address' => ['::ffff:203.0.113.10', ['203.0.113.10'], true];
        yield 'connected IPv4 address of an approved IPv4-mapped address' => ['203.0.113.10', ['::ffff:203.0.113.10'], true];
        yield 'IPv4-mapped address in two spellings' => ['::ffff:203.0.113.10', ['0:0:0:0:0:ffff:cb00:710a'], true];
        yield 'same IPv6 address in two spellings' => ['2001:db8::1', ['2001:0db8:0000:0000:0000:0000:0000:0001'], true];
        yield 'later approved address' => ['203.0.113.11', ['203.0.113.10', '::ffff:203.0.113.11'], true];
        yield 'approved address after a malformed entry' => ['203.0.113.10', ['not-an-address', '203.0.113.10'], true];
        yield 'other IPv4 address' => ['203.0.113.11', ['203.0.113.10'], false];
        yield 'other IPv4-mapped address' => ['203.0.113.11', ['::ffff:203.0.113.10'], false];
        yield 'other IPv6 address' => ['2001:db8::2', ['2001:db8::1'], false];
        yield 'approved IPv6 address that only ends in the IPv4 bytes' => ['203.0.113.10', ['2001:db8::cb00:710a'], false];
        yield 'connected IPv6 address that only ends in the IPv4 bytes' => ['2001:db8::cb00:710a', ['203.0.113.10'], false];
        yield 'IPv4-compatible address is not IPv4-mapped' => ['203.0.113.10', ['::203.0.113.10'], false];
        yield 'NAT64 address is not IPv4-mapped' => ['203.0.113.10', ['64:ff9b::203.0.113.10'], false];
        yield 'mapping marker with one cleared bit' => ['203.0.113.10', ['::fffe:203.0.113.10'], false];
        yield 'mapping marker behind a nonzero prefix' => ['203.0.113.10', ['1::ffff:203.0.113.10'], false];
        yield 'malformed connected address' => ['not-an-address', ['203.0.113.10'], false];
        yield 'malformed connected and approved address' => ['not-an-address', ['not-an-address'], false];
        yield 'only a malformed approved entry' => ['203.0.113.10', ['not-an-address'], false];
        yield 'no approved address' => ['203.0.113.10', [], false];
    }

    /** @param list<string> $addresses */
    #[DataProvider('pins')]
    public function testPinNamesTheCanonicalAuthorityAndEveryApprovedAddress(array $addresses, string $pin): void
    {
        self::assertSame($pin, (new ReflectionMethod(TransferLease::class, 'pin'))->invoke(null, self::plan($addresses)));
    }

    /** @return iterable<string,array{list<string>,string}> */
    public static function pins(): iterable
    {
        yield 'one IPv4 address' => [['203.0.113.10'], 'api.example:8443:203.0.113.10'];
        yield 'IPv6 addresses are bracketed' => [['2001:db8::1', '203.0.113.10'], 'api.example:8443:[2001:db8::1],203.0.113.10'];
    }

    /** @param list<string> $addresses */
    #[DataProvider('unverifiedPins')]
    public function testPinWithoutVerifiedAddressesIsRejected(array $addresses): void
    {
        $pin = new ReflectionMethod(TransferLease::class, 'pin');
        try {
            $pin->invoke(null, self::plan($addresses));
            self::fail('A pin without verified addresses was built');
        } catch (PolicyException $error) {
            self::assertSame('resolution_unverified', $error->reasonCode());
        }
    }

    /** @return iterable<string,array{list<string>}> */
    public static function unverifiedPins(): iterable
    {
        yield 'no address' => [[]];
        yield 'malformed address' => [['not-an-address']];
        yield 'malformed address after a valid one' => [['203.0.113.10', '203.0.113.10,198.51.100.7']];
    }

    public function testNativeCleanupRequiresACallableHandlerMethod(): void
    {
        $cleanup = new ReflectionMethod(TransferLease::class, 'nativeCleanupCallback');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unsupported native cleanup');
        $cleanup->invoke(null, new CurlMultiHandler(), 'missingNativeCleanup');
    }

    /** @param list<string> $addresses */
    private static function plan(array $addresses): ConnectionPlan
    {
        return new ConnectionPlan(
            (new TargetNormalizer())->normalize(new Request('GET', 'https://API.example:8443/path')),
            'GET',
            $addresses,
            null,
            'synthetic-revision',
            'synthetic-generation',
            new DateTimeImmutable('2026-10-08T00:00:00Z'),
        );
    }
}
