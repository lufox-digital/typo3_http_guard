<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Unit\Analysis;

use Netresearch\NrHttpGuard\Analysis\Destination;
use Netresearch\NrHttpGuard\Statistics\StatisticsEntry;
use Netresearch\NrHttpGuard\Tests\Fixtures\Entries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DestinationTest extends TestCase
{
    private const PSEUDONYM = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    /** @param array<string,int|string> $entry */
    #[DataProvider('addresses')]
    public function testTheAddressNamesWhatWasRecorded(array $entry, string $address, string $complete, bool $named): void
    {
        $destination = Destination::of(Entries::entry($entry));
        self::assertSame($address, $destination->address());
        self::assertSame($complete, $destination->address(true));
        self::assertSame($named, $destination->named());
        // A filter holds the complete address. The module shows it like the destination itself.
        self::assertSame($address, Destination::shorten($complete));
    }

    /** @return iterable<string,array{array<string,int|string>,string,string,bool}> */
    public static function addresses(): iterable
    {
        yield 'HTTPS on its default port' => [['host' => 'api.example'], 'https://api.example', 'https://api.example', true];

        yield 'HTTP on its default port' => [['host' => 'api.example', 'scheme' => 'http', 'port' => 80], 'http://api.example', 'http://api.example', true];

        yield 'another port' => [['host' => 'api.example', 'port' => 8443], 'https://api.example:8443', 'https://api.example:8443', true];

        yield 'the default port of the other scheme' => [['host' => 'api.example', 'scheme' => 'http', 'port' => 443], 'http://api.example:443', 'http://api.example:443', true];

        yield 'a scheme without a default port' => [['host' => 'files.example', 'scheme' => 'ftp', 'port' => 21], 'ftp://files.example:21', 'ftp://files.example:21', true];

        yield 'no scheme and no port' => [['host' => 'api.example', 'scheme' => '', 'port' => 0], 'api.example', 'api.example', true];

        yield 'an IPv6 address gets brackets' => [['host' => 'fd00::1', 'port' => 8080], 'https://[fd00::1]:8080', 'https://[fd00::1]:8080', true];

        yield 'an IPv6 address in brackets keeps them' => [['host' => '[fd00::1]'], 'https://[fd00::1]', 'https://[fd00::1]', true];

        yield 'a pseudonym is shortened for display' => [
            ['host' => self::PSEUDONYM, 'hostMode' => StatisticsEntry::HOST_HMAC], 'https://0123456789ab', 'https://' . self::PSEUDONYM, true,
        ];

        yield 'a pseudonym on another port' => [
            ['host' => self::PSEUDONYM, 'hostMode' => StatisticsEntry::HOST_HMAC, 'port' => 8443], 'https://0123456789ab:8443', 'https://' . self::PSEUDONYM . ':8443', true,
        ];

        yield 'a pseudonym without scheme and port' => [
            ['host' => self::PSEUDONYM, 'hostMode' => StatisticsEntry::HOST_HMAC, 'scheme' => '', 'port' => 0], '0123456789ab', self::PSEUDONYM, true,
        ];

        yield 'a host name that begins like a pseudonym' => [['host' => self::PSEUDONYM . '.example'], 'https://' . self::PSEUDONYM . '.example', 'https://' . self::PSEUDONYM . '.example', true];

        yield 'a summed-up destination' => [['host' => '', 'hostMode' => StatisticsEntry::HOST_FOLDED], '', '', false];

        yield 'a host that was not recorded' => [['host' => '', 'hostMode' => StatisticsEntry::HOST_NONE], '', '', false];

        yield 'a host in a counter that says it recorded none' => [['host' => 'api.example', 'hostMode' => StatisticsEntry::HOST_FOLDED], '', '', false];
    }

    public function testKeysTellDestinationsApart(): void
    {
        self::assertSame('plain https 443 api.example', Destination::of(Entries::entry())->key());
        self::assertSame('folded https 443 ', Destination::of(Entries::entry(['hostMode' => StatisticsEntry::HOST_FOLDED]))->key());
        // An unknown form of recording is treated like none, so that its text is never shown.
        self::assertEquals(new Destination(StatisticsEntry::HOST_NONE, '', 'https', 443), Destination::of(Entries::entry(['hostMode' => 'new'])));
        self::assertSame([80, 443, 0], [Destination::defaultPort('http'), Destination::defaultPort('https'), Destination::defaultPort('ftp')]);
    }

    public function testOnlyTheSchemesOfConnectionProfilesAreConnections(): void
    {
        $connections = array_filter(
            ['http', 'https', 'ftp', 'ftpes', 'ftps', 'sftp', 'ssh', 'tcp', 'tls', 'ldap', ''],
            static fn (string $scheme): bool => (new Destination(StatisticsEntry::HOST_PLAIN, 'files.test', $scheme, 0))->connection(),
        );
        self::assertSame(['ftp', 'ftpes', 'ftps', 'sftp', 'ssh', 'tcp', 'tls'], array_values($connections));
    }
}
