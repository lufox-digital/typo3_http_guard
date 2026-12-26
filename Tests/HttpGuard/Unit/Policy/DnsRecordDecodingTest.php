<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use Netresearch\HttpGuard\DnsPacketCodec;
use Netresearch\HttpGuard\PolicyException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DnsRecordDecodingTest extends TestCase
{
    #[DataProvider('recordTypesAndTtls')]
    public function testNormalAnswerPreservesItsTypeAddressAndTtl(
        int $qtype,
        string $type,
        string $field,
        string $value,
        string $bytes,
        int $ttl,
    ): void {
        $question = "\x03api\x07example\x00" . pack('nn', $qtype, 1);
        $record   = "\xc0\f" . pack('nnNn', $qtype, 1, $ttl, strlen($bytes)) . $bytes;
        $packet   = pack('nnnnnn', 4321, 0x8180, 1, 1, 0, 0) . $question . $record;
        self::assertSame(
            [
                'records'   => [['host' => 'api.example', 'type' => $type, 'ttl' => $ttl, $field => $value]],
                'truncated' => false,
            ],
            (new DnsPacketCodec())->decode($packet, 4321, 'api.example.', $qtype),
        );
    }

    public function testAuthorityAndAdditionalAddressesAreNotReturnedAsAnswers(): void
    {
        $question   = "\x03api\x07example\x00" . pack('nn', 1, 1);
        $answer     = "\xc0\f" . pack('nnNn', 1, 1, 60, 4) . "\x08\x08\x08\x08";
        $authority  = "\xc0\f" . pack('nnNn', 1, 1, 60, 4) . "\x08\x08\x04\x04";
        $additional = "\xc0\f" . pack('nnNn', 28, 1, 60, 16) . pack('n8', 0x2001, 0x4860, 0, 0, 0, 0, 0, 0x8888);
        $packet     = pack('nnnnnn', 4321, 0x8180, 1, 1, 1, 1) . $question . $answer . $authority . $additional;
        self::assertSame(
            [
                'records'   => [['host' => 'api.example', 'type' => 'A', 'ttl' => 60, 'ip' => '8.8.8.8']],
                'truncated' => false,
            ],
            (new DnsPacketCodec())->decode($packet, 4321, 'api.example.', 1),
        );
    }

    /**
     * RFC 6672, section 3.1: a name server answers with the DNAME record and the alias that follows from it. The alias holds
     * everything that is needed.
     *
     * @param list<string> $records
     * @param list<string> $types
     */
    #[DataProvider('answersWithARedirectedZone')]
    public function testTheAliasBesideADnameRecordIsDecoded(array $records, array $types): void
    {
        $decoded = (new DnsPacketCodec())->decode(self::answer('www.old.example', $records), 4321, 'www.old.example.', 1);
        self::assertFalse($decoded['truncated']);
        self::assertSame($types, array_column($decoded['records'], 'type'));
        self::assertSame(['host' => 'www.old.example', 'type' => 'CNAME', 'ttl' => 60, 'target' => 'www.new.example'], $decoded['records'][0]);
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function answersWithARedirectedZone(): iterable
    {
        $zone    = self::record('old.example', 39, self::wireName('new.example'));
        $alias   = self::record('www.old.example', 5, self::wireName('www.new.example'));
        $address = self::record('www.new.example', 1, "\xcb\x00s\x07");
        yield 'control without the DNAME record' => [[$alias, $address], ['CNAME', 'A']];
        yield 'DNAME record first' => [[$zone, $alias, $address], ['CNAME', 'A']];
        yield 'DNAME record last' => [[$alias, $address, $zone], ['CNAME', 'A']];
        yield 'alias without an address' => [[$zone, $alias], ['CNAME']];
        yield 'two redirected zones' => [
            [$zone, $alias, self::record('new.example', 39, self::wireName('last.example')), self::record('www.new.example', 5, self::wireName('www.last.example')), self::record('www.last.example', 1, "\xcb\x00s\x07")],
            ['CNAME', 'CNAME', 'A'],
        ];
    }

    /**
     * Without its alias the answer is incomplete. It must not pass for the statement that there is no address.
     *
     * @param list<string> $records
     */
    #[DataProvider('answersWithoutTheAliasOfTheAskedName')]
    public function testADnameRecordWithoutTheAliasOfTheAskedNameIsRefused(array $records): void
    {
        $this->expectException(PolicyException::class);
        $this->expectExceptionMessage('resolution_unverified');
        (new DnsPacketCodec())->decode(self::answer('www.old.example', $records), 4321, 'www.old.example.', 1);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function answersWithoutTheAliasOfTheAskedName(): iterable
    {
        $zone = self::record('old.example', 39, self::wireName('new.example'));
        yield 'nothing else' => [[$zone]];
        yield 'alias of another name' => [[$zone, self::record('ftp.old.example', 5, self::wireName('ftp.new.example'))]];
        yield 'address of the asked name' => [[self::record('www.old.example', 1, "\xcb\x00s\x07"), $zone]];
        yield 'address of the name it leads to' => [[$zone, self::record('www.new.example', 1, "\xcb\x00s\x07")]];
    }

    /** @param list<string> $records */
    private static function answer(string $question, array $records): string
    {
        return pack('nnnnnn', 4321, 0x8180, 1, count($records), 0, 0) . self::wireName($question) . pack('nn', 1, 1) . implode('', $records);
    }

    private static function record(string $owner, int $type, string $data): string
    {
        return self::wireName($owner) . pack('nnNn', $type, 1, 60, strlen($data)) . $data;
    }

    private static function wireName(string $name): string
    {
        return implode('', array_map(static fn (string $label): string => chr(strlen($label)) . $label, explode('.', $name))) . "\x00";
    }

    /** @return iterable<string, array{int, string, string, string, string, int}> */
    public static function recordTypesAndTtls(): iterable
    {
        foreach ([0, 60, 2147483648] as $ttl) {
            yield 'A-ttl-' . $ttl => [1, 'A', 'ip', '8.8.8.8', "\x08\x08\x08\x08", $ttl];
            yield 'AAAA-ttl-' . $ttl => [28, 'AAAA', 'ipv6', '2001:4860::8888', pack('n8', 0x2001, 0x4860, 0, 0, 0, 0, 0, 0x8888), $ttl];
            yield 'CNAME-ttl-' . $ttl => [5, 'CNAME', 'target', 'alias.example', "\x05alias\x07example\x00", $ttl];
        }
    }
}
