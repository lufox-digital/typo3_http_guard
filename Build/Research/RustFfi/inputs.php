<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi;

use RuntimeException;

/**
 * Deterministic inputs of the differential tests. The random parts use a
 * fixed Mersenne Twister seed, so every run compares the same values.
 */
const INPUT_SEED = 20261206;

/**
 * Address texts: the corpus cases, the boundaries of every corpus network,
 * hand-written syntax edge cases, random addresses in several spellings,
 * random mutations of valid spellings and texts with bytes from 0x80 up.
 *
 * @return list<string>
 */
function addressInputs(string $root, int $scale): array
{
    mt_srand(INPUT_SEED);
    $corpus = $root . '/Resources/Private/HttpGuard/data/security-corpus/';
    $inputs = [];
    foreach (rows(decodeJsonFile($corpus . 'address-cases.json'), 'cases') as $case) {
        $input = $case['input'] ?? null;
        if (is_array($input) && is_string($input['address'] ?? null)) {
            $inputs[] = $input['address'];
        }
    }
    $rules    = decodeJsonFile($corpus . 'address-rules.json');
    $networks = [];
    foreach (['iana_special_rules', 'supplemental_rules', 'provider_hard_denies', 'ipv6_allocated_global_prefixes', 'ipv6_reserved_global_prefixes'] as $section) {
        if (!isset($rules[$section])) {
            continue;
        }
        foreach (rows($rules, $section) as $rule) {
            $cidr = $rule['cidr'] ?? null;
            if (!is_string($cidr) || preg_match('~^([0-9a-fA-F:.]+)/([0-9]{1,3})$~D', $cidr, $parts) !== 1) {
                continue;
            }
            $first = inet_pton($parts[1]);
            if ($first === false) {
                continue;
            }
            $prefix     = (int) $parts[2];
            $last       = lastAddress($first, $prefix);
            $networks[] = [$first, $prefix];
            foreach ([$first, $last, step($first, -1), step($last, 1)] as $boundary) {
                if ($boundary !== null) {
                    array_push($inputs, ...spellings($boundary));
                }
            }
        }
    }
    array_push($inputs, ...addressEdgeCases());
    $valid = [];
    for ($index = 0; $index < 20000 * $scale; ++$index) {
        $packed = match (mt_rand(0, 3)) {
            0       => randomBytes(4),
            1       => randomBytes(16),
            default => randomMember($networks),
        };
        $spellings = spellings($packed);
        $valid[]   = $spellings[mt_rand(0, count($spellings) - 1)];
    }
    array_push($inputs, ...$valid);
    $alphabet = '0123456789abcdefABCDEF::::....';
    $foreign  = "gGxX%/ -+_[]\n\0";
    for ($index = 0; $index < 50000 * $scale; ++$index) {
        $text = $valid[mt_rand(0, count($valid) - 1)];
        for ($edit = mt_rand(1, 2); $edit > 0; --$edit) {
            $position  = mt_rand(0, strlen($text));
            $character = mt_rand(0, 19) === 0 ? $foreign[mt_rand(0, strlen($foreign) - 1)] : $alphabet[mt_rand(0, strlen($alphabet) - 1)];
            $text      = match (mt_rand(0, 2)) {
                0       => substr($text, 0, $position) . $character . substr($text, $position),
                1       => substr($text, 0, $position) . substr($text, $position + 1),
                default => substr($text, 0, $position) . $character . substr($text, $position + 1),
            };
        }
        $inputs[] = $text;
    }
    // Bytes from 0x80 up. PHP refuses every one of them; a native parser that
    // dropped them or read a look-alike character as ASCII would not. These
    // texts have a seed of their own, so the texts above stay what they were.
    array_push($inputs, ...nonAsciiEdgeCases());
    mt_srand(INPUT_SEED + 1);
    $lookAlikes = lookAlikes();
    $invisible  = ["\u{A0}", "\u{3000}", "\u{FEFF}", "\u{200B}", "\u{2007}"];
    for ($index = 0; $index < 5000 * $scale; ++$index) {
        $text     = $valid[mt_rand(0, count($valid) - 1)];
        $position = mt_rand(0, strlen($text) - 1);
        $inputs[] = match (mt_rand(0, 3)) {
            // One character replaced by a look-alike, when it has one.
            0 => substr($text, 0, $position) . ($lookAlikes[$text[$position]] ?? chr(mt_rand(0x80, 0xFF))) . substr($text, $position + 1),
            // One byte from 0x80 to 0xFF inserted.
            1 => substr($text, 0, $position) . chr(mt_rand(0x80, 0xFF)) . substr($text, $position),
            // A space or an invisible character at either end.
            2 => mt_rand(0, 1) === 0 ? $invisible[mt_rand(0, 4)] . $text : $text . $invisible[mt_rand(0, 4)],
            // A random two-byte UTF-8 sequence inserted.
            default => substr($text, 0, $position) . chr(mt_rand(0xC2, 0xDF)) . chr(mt_rand(0x80, 0xBF)) . substr($text, $position),
        };
    }

    return $inputs;
}

/**
 * Address texts with bytes from 0x80 up: spaces and invisible characters,
 * full-width digits, letters and separators, lone bytes and UTF-8 sequences.
 *
 * @return list<string>
 */
function nonAsciiEdgeCases(): array
{
    $lookAlikes = lookAlikes();
    $replaceAll = static fn (string $text): string => strtr($text, $lookAlikes);

    return [
        "93.184.216.34\u{A0}", "\u{A0}93.184.216.34", "2606:2800:220:1:248:1893:25c8:1946\u{3000}", "\u{FEFF}8.8.8.8",
        "8.8.8.8\u{200B}", $replaceAll('127.0.0.1'), $replaceAll('169.254.169.254'), $replaceAll('::1'),
        $replaceAll('2001:db8::1'), $replaceAll('fe80::1'), "\u{FF11}\u{FF12}\u{FF17}.0.0.1",
        "169\u{3002}254\u{3002}169\u{3002}254", "2001\u{FF1A}db8::1", "::\u{FF11}", "\xFF", "\x80", "10.0.0.1\xFF",
        "\xA01.2.3.4", "fe80::1\x80", "1.2.3.4\xC0\xAE", "::ffff:1.2.3.4\xE2\x80\xA8", "\xC2\xA0", "\u{FEFF}",
    ];
}

/**
 * Characters that look like the hexadecimal digits, the colon and the dot.
 *
 * @return array<string, string>
 */
function lookAlikes(): array
{
    // UTF-8 of a code point from U+0800 to U+FFFF.
    $utf8       = static fn (int $codePoint): string => chr(0xE0 | ($codePoint >> 12)) . chr(0x80 | (($codePoint >> 6) & 0x3F)) . chr(0x80 | ($codePoint & 0x3F));
    $lookAlikes = [':' => $utf8(0xFF1A), '.' => $utf8(0x3002)];
    foreach (str_split('0123456789') as $offset => $digit) {
        $lookAlikes[$digit] = $utf8(0xFF10 + $offset);
    }
    foreach (str_split('abcdef') as $offset => $letter) {
        $lookAlikes[$letter]             = $utf8(0xFF41 + $offset);
        $lookAlikes[strtoupper($letter)] = $utf8(0xFF21 + $offset);
    }

    return $lookAlikes;
}

/**
 * @return list<string>
 */
function addressEdgeCases(): array
{
    return [
        '', '.', ':', '::', ':::', '::::', '1', '1.2', '1.2.3', '1.2.3.4', '1.2.3.4.', '.1.2.3.4', '1..2.3', '1.2.3.4.5',
        '01.2.3.4', '1.2.3.04', '0.0.0.0', '00.0.0.0', '255.255.255.255', '256.1.1.1', '1.2.3.256', '1.2.3.999',
        '1.2.3.1000', '0x1.2.3.4', '1.2.3.4a', 'a.b.c.d', '1e1.2.3.4', '127.1', '2130706433', '017700000001',
        '::1', '::1.2.3.4', '::1.2.3', '::1.2.3.4.5', '::01.2.3.4', '::1.2.3.256', '::ffff:1.2.3.4', '::FFFF:1.2.3.4',
        '::ffff:01.2.3.4', '::ffff:1.2.3.4:5', '::ffff:1.2.3', '0:0:0:0:0:ffff:1.2.3.4', '0:0:0:0:0:ffff:102:304',
        '::ffff:0:1.2.3.4', '64:ff9b::1.2.3.4', '1.2.3.4::', '1.2.3.4::1', '1:2:3:4:5:6:1.2.3.4', '1:2:3:4:5:6:7:1.2.3.4',
        '1:2:3:4:5:1.2.3.4', '1:2:3:4:5::1.2.3.4', '1:2:3:4:5:6::1.2.3.4', '::1:2:3:4:5:1.2.3.4', '::1:2:3:4:5:6:1.2.3.4',
        '1:2:3:4:5:6:7:8', '1:2:3:4:5:6:7', '1:2:3:4:5:6:7:8:9', '1:2:3:4:5:6:7::', '::2:3:4:5:6:7:8', '1::3:4:5:6:7:8',
        '1:2:3:4:5:6:7:8::', '::1:2:3:4:5:6:7:8', '1::2:3:4:5:6:7:8', '1::2::3', '1:::2', ':1::2', '1::2:',
        ':1:2:3:4:5:6:7:8', '1:2:3:4:5:6:7:8:', '1:2:3:4:5:6:7:', ':1', '1:', '12345::', '::12345', '0::0', '0:0::0:0',
        '00000::', '0000::', '::0000', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', 'FFFF::', 'fe80::1', 'fe80::1%eth0',
        'fe80::1%25eth0', "::1\n", "::1\0", ' ::1', '::1 ', '[::1]', '::1/128', '10.0.0.0/8', '::g', '::-1', '+1.2.3.4',
        '1.2.3.-4', '::0.0.0.2', '::0.0.0.1', '::0.1.0.0', '::1:0', '0:0:0:0:0:0:0:1', '0:0:0:0:0:0:0:0', '1:0:0:0:0:0:0:0',
        '1:0:0:2:0:0:0:3', '1:0:0:0:2:0:0:3', '1:0:2:0:3:0:4:0', '0:1:0:0:1:0:0:1', '2001:db8::', '2001:DB8::',
        '2001:db8:0:0:1:0:0:1', '2002:0a00:0001::', '64:ff9b::a00:1', '64:ff9b:1::a00:1', '100::', '100:0:0:1::',
        '2620:4f:8000::', 'a', 'A', 'abcd', 'dead:beef', '.::', '::.', '1.2.3.4:80', '1.2.3:4::', '::ffff:256.1.1.1',
        '::ffff:1.2.3.4.', '::ffff:.1.2.3', '::1.', '1::1.2.3.4', '1:2::1.2.3.4', 'ffff:1.2.3.4', '::ffff:ffff:1.2.3.4',
        '0000:0000:0000:0000:0000:0000:0000:0000', '0000:0000:0000:0000:0000:ffff:192.168.100.100',
        '00000:0000:0000:0000:0000:0000:0000:0000', '0000:0000:0000:0000:0000:0000:255.255.255.255',
        '::0.0.0.0', '::00.0.0.0', '::255.255.255.255', '::ffff:0.0.0.0', '::ffff:255.255.255.255', '::1.2.3.', '::1..2.3',
        '1:2:3:4:5:6:7.8.9.10', 'a.1.2.3', '::a.1.2.3', '::1.2.3.0004', '::1.2.3.4.', '0:0:0:0:0:0:1.2.3.4', '0:0:0:0:0:1.2.3.4',
        '::ffff:1.2.3.4::', '::ffff::1.2.3.4', 'ffff::1.2.3.4', '1:2:3:4:5:6:7:8.9', '::.1.2.3.4', '::1.2.3.4:', '::ffff:1.2.3.4 ',
        str_repeat('1', 300), str_repeat(':', 300), str_repeat('1.', 200), str_repeat('0:', 7) . '0', str_repeat('0:', 8) . '0',
    ];
}

/**
 * Valid spellings of one packed address.
 *
 * @return list<string>
 */
function spellings(string $packed): array
{
    $canonical = inet_ntop($packed);
    if ($canonical === false) {
        throw new RuntimeException('Unexpected packed address.');
    }
    if (strlen($packed) === 4) {
        $hex = bin2hex($packed);

        return [
            $canonical,
            '::ffff:' . $canonical,
            '::FFFF:' . substr($hex, 0, 4) . ':' . substr($hex, 4),
            '0:0:0:0:0:ffff:' . $canonical,
            '64:ff9b::' . $canonical,
        ];
    }
    $words = array_values((array) unpack('n8', $packed));
    $plain = implode(':', array_map(static fn (mixed $word): string => dechex((int) $word), $words));
    $tail  = implode(':', array_map(static fn (mixed $word): string => dechex((int) $word), array_slice($words, 0, 6)))
        . ':' . implode('.', array_map(static fn (int $byte): string => (string) $byte, array_values((array) unpack('C4', substr($packed, 12)))));
    $padded = implode(':', array_map(static fn (mixed $word): string => str_pad(dechex((int) $word), mt_rand(1, 4), '0', STR_PAD_LEFT), $words));
    $result = [$canonical, strtoupper($canonical), $plain, $tail, $padded, implode(':', str_split(bin2hex($packed), 4))];
    // "::" in place of one random run of zero groups, not necessarily the longest.
    $start = mt_rand(0, 7);
    if ($words[$start] === 0) {
        $end = $start;
        while ($end < 7 && $words[$end + 1] === 0 && mt_rand(0, 3) !== 0) {
            ++$end;
        }
        $head     = array_map(static fn (mixed $word): string => dechex((int) $word), array_slice($words, 0, $start));
        $rest     = array_map(static fn (mixed $word): string => dechex((int) $word), array_slice($words, $end + 1));
        $result[] = implode(':', $head) . '::' . implode(':', $rest);
    }

    return $result;
}

function lastAddress(string $packed, int $prefix): string
{
    $bits = strlen($packed) * 8;
    for ($bit = $prefix; $bit < $bits; ++$bit) {
        $byte          = intdiv($bit, 8);
        $packed[$byte] = chr(ord($packed[$byte]) | 0x80 >> $bit % 8);
    }

    return $packed;
}

/**
 * The address one before or one after; null at the ends of the family.
 */
function step(string $packed, int $direction): ?string
{
    for ($byte = strlen($packed) - 1; $byte >= 0; --$byte) {
        $value = ord($packed[$byte]) + $direction;
        if ($value >= 0 && $value <= 255) {
            $packed[$byte] = chr($value);

            return $packed;
        }
        $packed[$byte] = chr($direction > 0 ? 0 : 255);
    }

    return null;
}

function randomBytes(int $length): string
{
    $bytes = '';
    for ($index = 0; $index < $length; ++$index) {
        $bytes .= chr(mt_rand(0, 255));
    }

    return $bytes;
}

/**
 * A random address inside a random corpus network.
 *
 * @param list<array{string, int}> $networks
 */
function randomMember(array $networks): string
{
    [$network, $prefix] = $networks[mt_rand(0, count($networks) - 1)];
    $random             = randomBytes(strlen($network));
    for ($bit = 0; $bit < $prefix; ++$bit) {
        $byte          = intdiv($bit, 8);
        $mask          = 0x80 >> $bit % 8;
        $random[$byte] = chr(ord($random[$byte]) & ~$mask & 0xFF | ord($network[$byte]) & $mask);
    }

    return $random;
}

/**
 * Wire-format name without compression.
 */
function dnsName(string $host): string
{
    $name = '';
    foreach ($host === '' ? [] : explode('.', $host) as $label) {
        $name .= chr(strlen($label)) . $label;
    }

    return $name . "\x00";
}

/**
 * @param array{string, int, int, int, string} $record owner, type, class, TTL, data
 */
function dnsRecord(array $record): string
{
    return $record[0] . pack('nnNn', $record[1], $record[2], $record[3], strlen($record[4])) . $record[4];
}

/**
 * @param list<array{string, int, int, int, string}> $answers
 * @param list<array{string, int, int, int, string}> $authorities
 * @param list<array{string, int, int, int, string}> $additionals
 * @param array{int, int, int, int}|null             $counts      header counts, if they shall differ from the content
 */
function dnsPacket(
    int $id,
    int $flags,
    string $question,
    int $queryType,
    int $queryClass,
    array $answers = [],
    array $authorities = [],
    array $additionals = [],
    ?array $counts = null,
): string {
    $counts ??= [1, count($answers), count($authorities), count($additionals)];
    $packet = pack('nnnnnn', $id & 0xFFFF, $flags, ...$counts) . $question . pack('nn', $queryType, $queryClass);
    foreach ([...$answers, ...$authorities, ...$additionals] as $record) {
        $packet .= dnsRecord($record);
    }

    return $packet;
}

/**
 * The answer of the loopback DNS server of `dns-stub.php` to one query. A
 * name in `$hosts` has the number of AAAA records given there, the addresses
 * `$prefix` followed by 1, 2, ... in hexadecimal, owner names compressed to
 * the question and the TTL 0; it has no A and no CNAME record. Every other
 * name is answered with NXDOMAIN. Over UDP an answer of more than 512 bytes
 * becomes an empty answer with the truncation flag, as a server without EDNS
 * sends it; over TCP it is sent whole. A query that cannot be read gets no
 * answer (null).
 *
 * @param array<string, int> $hosts
 */
function dnsStubAnswer(string $query, bool $tcp, array $hosts, string $prefix): ?string
{
    $end = strpos($query, "\0", 12);
    if (strlen($query) < 17 || $end === false || strlen($query) < $end + 5) {
        return null;
    }
    $id       = unpack('n', $query)[1];
    $question = substr($query, 12, $end - 11);
    $type     = unpack('ntype/nclass', substr($query, $end + 1, 4));
    $labels   = [];
    for ($offset = 0; $offset < strlen($question) - 1; $offset += 1 + ord($question[$offset])) {
        $labels[] = strtolower(substr($question, $offset + 1, ord($question[$offset])));
    }
    $count = $hosts[implode('.', $labels)] ?? null;
    if ($count === null) {
        return dnsPacket($id, 0x8183, $question, $type['type'], $type['class']);
    }
    $answers = [];
    for ($index = 1; $type['type'] === 28 && $index <= $count; ++$index) {
        $answers[] = ["\xC0\x0C", 28, 1, 0, (string) inet_pton($prefix . dechex($index))];
    }
    $packet = dnsPacket($id, 0x8180, $question, $type['type'], $type['class'], $answers);

    return !$tcp && strlen($packet) > 512 ? dnsPacket($id, 0x8380, $question, $type['type'], $type['class']) : $packet;
}

/**
 * Responses with the arguments they are decoded with: hand-built valid and
 * malformed packets, every prefix and systematic byte changes of the valid
 * ones, and random mutations. The first `valid` entries are well-formed
 * responses to their question.
 *
 * @return array{valid: int, cases: list<array{packet: string, id: int, fqdn: string, qtype: int}>}
 */
function dnsInputs(int $scale): array
{
    mt_srand(INPUT_SEED);
    $id       = 0x1234;
    $fqdn     = 'www.example.test.';
    $question = dnsName('www.example.test');
    // Offsets inside every packet built with this question: 12 "www.example.test",
    // 16 "example.test", 24 "test"; the first record starts at 34.
    $self  = "\xC0\x0C";
    $zone  = "\xC0\x10";
    $opt   = ["\x00", 41, 1232, 0, ''];
    $soa   = [$zone, 6, 1, 300, "\x02ns" . $zone . "\x0Ahostmaster" . $zone . pack('NNNNN', 1, 7200, 900, 1209600, 300)];
    $ipv4  = static fn (string $owner, string $address, int $class = 1, int $ttl = 60): array => [$owner, 1, $class, $ttl, (string) inet_pton($address)];
    $ipv6  = static fn (string $owner, string $address, int $class = 1, int $ttl = 60): array => [$owner, 28, $class, $ttl, (string) inet_pton($address)];
    $alias = static fn (string $owner, string $target, int $class = 1): array => [$owner, 5, $class, 300, $target];
    $case  = static fn (string $packet, int $queryType = 1, int $queryId = 0x1234, string $name = 'www.example.test.'): array => ['packet' => $packet, 'id' => $queryId, 'fqdn' => $name, 'qtype' => $queryType];
    $ok    = 0x8180;

    $valid = [
        $case(dnsPacket($id, $ok, $question, 1, 1, [$ipv4($self, '192.0.2.1'), $ipv4($self, '192.0.2.2', 1, 0)])),
        $case(dnsPacket($id, $ok, $question, 28, 1, [$ipv6($self, '2001:db8::1'), $ipv6($self, '::ffff:192.0.2.1', 1, 0xFFFFFFFF)], [], [$opt]), 28),
        $case(dnsResponse($id, 1, [(string) inet_pton('198.51.100.7'), (string) inet_pton('198.51.100.8')])),
        $case(dnsResponse($id, 28, [(string) inet_pton('2001:db8::7')]), 28),
        $case(dnsPacket($id, $ok, $question, 5, 1, [$alias($self, "\x04edge" . $zone)]), 5),
        $case(dnsPacket($id, $ok | 0x0400, $question, 1, 1, [], [$soa], [$opt])),
        $case(dnsPacket($id, $ok, dnsName('WwW.Example.TEST'), 1, 1, [$ipv4("\x03WWW\x07EXAMPLE\x04test\x00", '192.0.2.3', 1, 0x80000000)])),
        $case(dnsPacket($id, $ok, $question, 1, 1, [$alias($self, "\x03_x1\x05a-b_c" . $zone), $ipv4("\xC0\x2E", '192.0.2.4')], [[$zone, 2, 1, 60, "\x02ns" . $zone]], [$ipv4("\xC0\x56", '192.0.2.53'), $opt])),
    ];
    $inputs = $valid;

    // Arguments that do not belong to the response.
    foreach ($valid as $entry) {
        foreach ([$entry['id'] + 1, -1, 0, 65536 + $entry['id'], PHP_INT_MAX, PHP_INT_MIN] as $other) {
            $inputs[] = ['id' => $other] + $entry;
        }
        foreach ([1, 28, 5, 255, 0, -1, 65537, 65536 + $entry['qtype']] as $other) {
            $inputs[] = ['qtype' => $other] + $entry;
        }
        foreach (['www.example.test', 'WWW.EXAMPLE.TEST.', 'www.example.test..', 'example.test.', '', '.', "www.example.test\x00", 'www.example.test,'] as $other) {
            $inputs[] = ['fqdn' => $other] + $entry;
        }
    }

    // Header variations.
    foreach ([0x0180, 0x8980, 0xF980, 0x8181, 0x8183, 0x818F, 0x8380, 0x8780, 0x81A0, 0x8190, 0x81C0, 0x8000, 0xFFFF, 0x0000] as $flags) {
        $inputs[] = $case(dnsPacket($id, $flags, $question, 1, 1, [$ipv4($self, '192.0.2.1')]));
        $inputs[] = $case(dnsPacket($id, $flags, $question, 1, 1, [], [], [], [1, 5000, 0, 0]) . 'trailing bytes');
    }
    foreach ([[0, 1, 0, 0], [2, 1, 0, 0], [1, 2, 0, 0], [1, 0, 1, 0], [1, 0, 0, 1], [1, 0, 0, 0], [1, 4096, 0, 0], [1, 4097, 0, 0], [1, 0, 4097, 0], [1, 2000, 2000, 97], [1, 2000, 2000, 96], [1, 65535, 65535, 65535]] as $counts) {
        $inputs[] = $case(dnsPacket($id, $ok, $question, 1, 1, [$ipv4($self, '192.0.2.1')], [], [], $counts));
    }
    foreach ([[1, 3], [1, 255], [1, 0], [28, 1], [5, 1], [255, 1]] as [$queryType, $queryClass]) {
        $inputs[] = $case(dnsPacket($id, $ok, $question, $queryType, $queryClass, [$ipv4($self, '192.0.2.1')]));
    }

    // Question names.
    $longLabel = str_repeat('a', 63);
    $names     = [
        [dnsName($longLabel . '.test'), $longLabel . '.test.'],
        ["\x40" . str_repeat('a', 64) . "\x04test\x00", str_repeat('a', 64) . '.test.'],
        [dnsName(implode('.', [$longLabel, $longLabel, $longLabel, str_repeat('b', 61)])), implode('.', [$longLabel, $longLabel, $longLabel, str_repeat('b', 61)]) . '.'],
        [dnsName(implode('.', [$longLabel, $longLabel, $longLabel, str_repeat('b', 62)])), implode('.', [$longLabel, $longLabel, $longLabel, str_repeat('b', 62)]) . '.'],
        ["\x00", '.'],
        ["\x00", ''],
        [dnsName('a_b-c.0.test'), 'a_b-c.0.test.'],
        [dnsName('a b.test'), 'a b.test.'],
        ["\x03a.b\x04test\x00", 'a.b.test.'],
        [dnsName('a*.test'), 'a*.test.'],
        [dnsName("a\x00.test"), "a\x00.test."],
        [dnsName("\xC3\xA4.test"), "\xC3\xA4.test."],
        ["\xC0\x0C", 'www.example.test.'],
        ["\xC0\x00", 'www.example.test.'],
        ["\xC0\x0B", 'www.example.test.'],
        ["\xC0\x20", 'www.example.test.'],
        ["\x03www\xC0\x0C", 'www.example.test.'],
        ["\x03www\x80\x0C", 'www.example.test.'],
        ["\x03www\x40", 'www.example.test.'],
        ["\x03www\xC0", 'www.example.test.'],
        ["\x05www", 'www.example.test.'],
    ];
    foreach ($names as [$name, $expected]) {
        $inputs[] = $case(dnsPacket($id, $ok, $name, 1, 1), 1, $id, $expected);
        $inputs[] = $case(dnsPacket($id, $ok, $name, 1, 1, [$ipv4("\xC0\x0C", '192.0.2.9')]), 1, $id, $expected);
    }

    // Records.
    $records = [
        [$ipv4($self, '192.0.2.1', 3)], [$ipv4($self, '192.0.2.1', 255)], [$ipv6($self, '2001:db8::1', 4)], [$alias($self, "\x04edge" . $zone, 3)],
        [[$self, 1, 1, 60, '']], [[$self, 1, 1, 60, "\x01\x02\x03"]], [[$self, 1, 1, 60, "\x01\x02\x03\x04\x05"]], [[$self, 1, 1, 60, str_repeat("\x01", 16)]],
        [[$self, 28, 1, 60, "\x01\x02\x03\x04"]], [[$self, 28, 1, 60, str_repeat("\x01", 15)]], [[$self, 28, 1, 60, str_repeat("\x01", 17)]],
        [$alias($self, "\x04edge" . $zone . "\x00")], [$alias($self, "\x04edge")], [$alias($self, '')], [$alias($self, "\x04ed e" . $zone)], [$alias($self, "\xC0\x22")],
        [$alias($self, "\xC0\x2E")], [$alias($self, "\x04edge\xC0\x0B")], [$alias($self, $self)], [$alias($self, "\x00")],
        [[$self, 39, 1, 60, "\x04edge" . $zone]], [[$self, 39, 3, 60, '']], [[$self, 16, 3, 60, "\x04text"]], [[$self, 46, 1, 60, str_repeat("\xFF", 40)]],
        [[$self, 65535, 65535, 0xFFFFFFFF, '']], [[$self, 0, 0, 0, '']], [["\x03bad\x80", 16, 1, 60, '']], [["\x01*" . $zone, 16, 1, 60, '']],
    ];
    foreach ($records as $section) {
        $inputs[] = $case(dnsPacket($id, $ok, $question, 1, 1, $section));
        $inputs[] = $case(dnsPacket($id, $ok, $question, 1, 1, [$ipv4($self, '192.0.2.1')], $section));
        $inputs[] = $case(dnsPacket($id, $ok, $question, 1, 1, [$ipv4($self, '192.0.2.1')], [], $section));
    }
    $base     = dnsPacket($id, $ok, $question, 1, 1, [$ipv4($self, '192.0.2.1')]);
    $inputs[] = $case($base . "\x00");
    $inputs[] = $case(substr($base, 0, -6) . pack('n', 5) . "\xC0\x00\x02\x01");
    $inputs[] = $case(substr($base, 0, -6) . pack('n', 0xFFFF) . "\xC0\x00\x02\x01");

    // Chains of compression pointers around the limit of visited positions.
    foreach ([1, 2, 100, 124, 125, 126, 127, 128, 129, 130, 200] as $links) {
        // The text record starts at 34; its data begins at 34 + 2 + 10 = 46.
        $data = "\x01a\x00";
        for ($link = 0; $link < $links; ++$link) {
            $target = $link === 0 ? 46 : 46 + 3 + ($link - 1) * 2;
            $data .= pack('n', 0xC000 | $target);
        }
        $last     = 46 + 3 + ($links - 1) * 2;
        $inputs[] = $case(dnsPacket($id, $ok, $question, 1, 1, [[$self, 16, 1, 60, $data], $alias($self, pack('n', 0xC000 | $last))]));
        $inputs[] = $case(dnsPacket($id, $ok, $question, 1, 1, [[$self, 16, 1, 60, $data], [pack('n', 0xC000 | $last), 1, 1, 60, "\xC0\x00\x02\x01"]]));
    }

    // Sizes: the largest accepted packet, one byte more, many records.
    $filler   = 65535 - strlen(dnsPacket($id, $ok, $question, 1, 1)) - 11;
    $inputs[] = $case(dnsPacket($id, $ok, $question, 1, 1, [], [], [["\x00", 16, 1, 0, str_repeat('x', $filler)]]));
    $inputs[] = $case(dnsPacket($id, $ok, $question, 1, 1, [], [], [["\x00", 16, 1, 0, str_repeat('x', $filler)]]) . "\x00");
    $inputs[] = $case(str_repeat("\x00", 65536));
    $inputs[] = $case(dnsPacket($id, $ok, $question, 1, 1, array_fill(0, 4000, $ipv4($self, '192.0.2.1'))));
    $inputs[] = $case(dnsPacket($id, $ok, $question, 28, 1, array_fill(0, 64, $ipv6($self, '2001:db8::1'))), 28);
    $inputs[] = $case(dnsPacket($id, $ok, $question, 5, 1, array_fill(0, 4000, $alias($self, $self))), 5);

    // Every prefix and systematic single-byte changes of the valid responses.
    foreach ($valid as $entry) {
        $packet = $entry['packet'];
        for ($length = 0; $length < strlen($packet); ++$length) {
            $inputs[] = ['packet' => substr($packet, 0, $length)] + $entry;
        }
        for ($position = 0; $position < strlen($packet); ++$position) {
            foreach ([0x01, 0x20, 0x40, 0x80, 0xC0, 0xFF] as $mask) {
                $changed            = $packet;
                $changed[$position] = chr(ord($packet[$position]) ^ $mask);
                $inputs[]           = ['packet' => $changed] + $entry;
            }
        }
    }

    // Random mutations: changed, inserted and removed bytes.
    for ($index = 0; $index < 60000 * $scale; ++$index) {
        $entry  = $valid[mt_rand(0, count($valid) - 1)];
        $packet = $entry['packet'];
        for ($edit = mt_rand(1, 3); $edit > 0; --$edit) {
            $position = mt_rand(0, strlen($packet) - 1);
            $byte     = chr(mt_rand(0, 255));
            $packet   = match (mt_rand(0, 5)) {
                0       => substr($packet, 0, $position) . $byte . substr($packet, $position),
                1       => substr($packet, 0, $position) . substr($packet, $position + 1),
                default => substr($packet, 0, $position) . $byte . substr($packet, $position + 1),
            };
        }
        $inputs[] = ['packet' => $packet] + $entry;
    }

    return ['valid' => count($valid), 'cases' => $inputs];
}

/**
 * Newline-separated records shaped like aggregated decision events: hour,
 * decision, reason, endpoint profile and a host hash, with a skewed
 * distribution of hosts.
 */
function eventLines(int $count): string
{
    mt_srand(INPUT_SEED);
    $decisions = [['allow', '-'], ['allow', '-'], ['allow', '-'], ['deny', 'address_forbidden'], ['deny', 'endpoint_mismatch'], ['unverifiable', 'resolution_unverified'], ['would_deny', 'address_forbidden']];
    $hosts     = [];
    for ($index = 0; $index < 5000; ++$index) {
        $hosts[] = hash('sha256', 'host-' . $index);
    }
    $lines = [];
    for ($index = 0; $index < $count; ++$index) {
        [$decision, $reason] = $decisions[mt_rand(0, count($decisions) - 1)];
        $host                = $hosts[(int) (count($hosts) * (mt_rand() / mt_getrandmax()) ** 3) % count($hosts)];
        $lines[]             = sprintf("2026-12-06T%02d\t%s\t%s\tendpoint-%d\t%s", mt_rand(0, 23), $decision, $reason, mt_rand(0, 15), $host);
    }

    return implode("\n", $lines) . "\n";
}

/**
 * Inputs that exercise the edges of the grouping: empty input, missing final
 * newline, empty lines, NUL bytes and lines that PHP turns into integer keys.
 *
 * @return list<string>
 */
function aggregationEdgeCases(): array
{
    return [
        '', "\n", "\n\n\n", 'a', "a\n", "a\nb\na", "b\na\nb\na\n", "1\n2\n1\n02\n-1\n-1\n9223372036854775808\n", "a\x00b\na\x00b\na\n", "\r\n\r\n", "z\ny\nx\nw\n",
    ];
}

/**
 * The PHP reference of the grouping: counts of identical non-empty lines,
 * ordered by descending count and then ascending bytes.
 *
 * @return array{records: int, distinct: int, top: list<array{count: int, line: string}>}
 */
function phpAggregateLines(string $lines, int $top): array
{
    $counts = array_count_values(explode("\n", $lines));
    unset($counts['']);
    $keys   = array_map(strval(...), array_keys($counts));
    $values = array_values($counts);
    array_multisort($values, SORT_DESC, SORT_NUMERIC, $keys, SORT_ASC, SORT_STRING);
    $entries = [];
    foreach (array_slice($keys, 0, $top) as $index => $line) {
        $entries[] = ['count' => $values[$index], 'line' => $line];
    }

    return ['records' => array_sum($values), 'distinct' => count($values), 'top' => $entries];
}

/**
 * @return array<array-key, mixed>
 */
function decodeJsonFile(string $path): array
{
    $json = file_get_contents($path);
    if ($json === false) {
        throw new RuntimeException('Cannot read ' . $path);
    }
    $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException('Unexpected content in ' . $path);
    }

    return $data;
}

/**
 * @param array<array-key, mixed> $data
 *
 * @return list<array<array-key, mixed>>
 */
function rows(array $data, string $key): array
{
    $rows   = $data[$key] ?? null;
    $result = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        if (is_array($row)) {
            $result[] = $row;
        }
    }

    return $result;
}
