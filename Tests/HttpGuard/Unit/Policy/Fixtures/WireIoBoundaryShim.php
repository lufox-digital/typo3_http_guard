<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy\Fixtures;

final class WireIoBoundaryState
{
    public static string $fault      = '';
    public static int $opened        = 0;
    public static int $closed        = 0;
    public static int $writes        = 0;
    public static int $reads         = 0;
    public static bool $tcp          = false;
    public static string $query      = '';
    public static string $received   = '';
    public static int $offset        = 0;
    public static array $authorities = [];

    public static function packet(bool $truncated): string
    {
        if (self::$fault === 'record-limit') {
            $id = unpack('nid', substr(self::$query, 0, 2))['id'];

            return pack('nnnnnn', $id, 0x8180, 1, 4097, 0, 0) . substr(self::$query, 12);
        }
        $id = unpack('nid', substr(self::$query, 0, 2))['id'];

        return pack('nnnnnn', $id, $truncated ? 0x8380 : 0x8180, 1, $truncated ? 0 : 1, 0, 0) . substr(self::$query, 12) . ($truncated ? '' : pack('nnnNn', 0xC00C, 1, 1, 5, 4) . chr(203) . chr(0) . chr(115) . chr(7));
    }

    public static function warning(string $text = 'http-guard-wire-boundary-control'): false
    {
        return \file_get_contents('/definitely-nonexistent/' . $text);
    }
    public static array $blocking     = [];
    public static array $readiness    = [];
    public static array $events       = [];
    public static array $timeouts     = [];
    public static array $times        = [];
    public static ?string $idBoundary = null;
    public static int $tcpWrites      = 0;
    public static int $tcpBodyReads   = 0;
    public static bool $tcpReadReady  = false;

    /** @var list<int> flags of the opened sockets */
    public static array $flags = [];

    /** Seconds of virtual time since the start of a test; null stands for the real clock. */
    public static ?float $elapsed = null;

    /** @var list<array{float,string}> what the waits for a datagram meet, each with its virtual time */
    public static array $script = [];

    /** @var list<array{?float,string}> virtual time and content of every datagram that was sent */
    public static array $datagrams = [];

    /** Waits for a datagram in virtual time: until the next event of the script, at most for the given time. */
    public static function wait(float $limit): int|false
    {
        [$due, $event] = self::$script[0] ?? [INF, 'silence'];
        if ($due > self::$elapsed + $limit) {
            self::$elapsed += $limit;

            return 0;
        }
        array_shift(self::$script);
        self::$elapsed = max(self::$elapsed, $due);

        return match ($event) {
            'datagram'    => 1,
            'two'         => 2,
            'false'       => false,
            'warning'     => self::warning('Unable to select [9]: Bad file descriptor'),
            'interrupted' => self::warning('Unable to select [4]: Interrupted system call'),
        };
    }
}

namespace Netresearch\HttpGuard;

use Netresearch\HttpGuard\Tests\Unit\Policy\Fixtures\WireIoBoundaryState as State;

function stream_socket_client(
    string $address,
    ?int &$errno = null,
    ?string &$error = null,
    ?float $timeout = null,
    int $flags = STREAM_CLIENT_CONNECT,
) {
    State::$tcpReadReady = false;
    State::$timeouts[]   = $timeout;
    ++State::$opened;
    State::$authorities[] = $address;
    State::$flags[]       = $flags;
    if (State::$fault === 'socket-warning') {
        return State::warning();
    }
    if (State::$fault === 'socket' || State::$fault === 'first-socket' && State::$opened === 1) {
        return false;
    }
    State::$tcp      = str_starts_with($address, 'tcp:');
    State::$query    = '';
    State::$received = '';
    State::$offset   = 0;

    return \fopen('php://temp', 'w+b');
}
function stream_set_blocking($stream, bool $enable): bool
{
    State::$blocking[] = $enable;

    return State::$fault !== 'nonblocking';
}
function stream_select(
    ?array &$read,
    ?array &$write,
    ?array &$except,
    ?int $seconds,
    ?int $microseconds = null,
): int|false {
    if (State::$tcp && State::$fault === 'tcp-delayed-fragments' && $read !== []) {
        State::$tcpReadReady = true;
    }
    State::$readiness[] = [$seconds, $microseconds];
    State::$events[]    = $read !== [] ? 'ready-read' : 'ready-write';
    if (State::$elapsed !== null && !State::$tcp && $read !== []) {
        return State::wait($seconds + $microseconds / 1000000);
    }
    if (State::$fault === 'tcp-interrupted' && count(State::$readiness) % 2 === 1) {
        return State::warning('Unable to select [4]: Interrupted system call');
    }

    return match (State::$fault) {
        'select-false'   => false,
        'select-zero'    => 0,
        'select-two'     => 2,
        'select-warning' => State::warning(),
        default          => 1,
    };
}
function fwrite($stream, string $data, ?int $length = null): int|false
{
    if (State::$tcp && in_array(State::$fault, ['tcp-write-false', 'tcp-write-zero'], true)) {
        if (++State::$tcpWrites > 1) {
            throw new \RuntimeException('TCP write repeated after native failure');
        }

        return State::$fault === 'tcp-write-false' ? false : 0;
    }
    State::$events[] = 'write';
    ++State::$writes;
    if (!State::$tcp) {
        State::$datagrams[] = [State::$elapsed, $data];
    }
    if (State::$fault === 'write-warning') {
        return State::warning();
    }
    if (State::$fault === 'write-false' || State::$fault === 'second-write-false' && State::$writes === 2) {
        return false;
    }
    if (State::$fault === 'write-zero') {
        return 0;
    }
    $count        = State::$fault === 'write-partial' || State::$tcp && State::$fault === 'tcp-fragments' ? 1 : strlen($data);
    State::$query = State::$tcp ? State::$query . substr($data, 0, $count) : $data;

    return $count;
}
function fread($stream, int $length): string|false
{
    if (State::$tcp && State::$fault === 'tcp-delayed-fragments' && !State::$tcpReadReady) {
        return '';
    }
    if (State::$tcp && State::$offset >= 2 && in_array(State::$fault, ['tcp-read-false', 'tcp-read-empty'], true)) {
        if (++State::$tcpBodyReads > 1) {
            throw new \RuntimeException('TCP read repeated after native failure');
        }

        return State::$fault === 'tcp-read-false' ? false : '';
    }
    State::$events[] = 'read';
    ++State::$reads;
    if (State::$fault === 'read-warning') {
        return State::warning();
    }
    if (State::$fault === 'read-false') {
        return false;
    }
    if (State::$fault === 'read-empty') {
        return '';
    }
    if (!State::$tcp) {
        $packet = State::packet(str_starts_with(State::$fault, 'tcp-'));
        if (State::$fault === 'foreign-id') {
            $packet[1] = chr(ord($packet[1]) ^ 1);
        }
        if (State::$fault === 'server-failure') {
            $packet[3] = chr(0x82);
        }

        return $packet;
    }
    if (State::$received === '') {
        State::$query    = substr(State::$query, 2);
        $packet          = State::packet(State::$fault === 'tcp-still-truncated');
        State::$received = match (State::$fault) {
            'tcp-prefix-short' => chr(0),
            'tcp-length-small' => pack('n', 11) . str_repeat('x', 11),
            'tcp-body-short'   => pack('n', strlen($packet)) . substr($packet, 0, -1),
            default            => pack('n', strlen($packet)) . $packet,
        };
    }
    $count  = in_array(State::$fault, ['tcp-fragments', 'tcp-delayed-fragments'], true) ? min(1, $length) : $length;
    $result = substr(State::$received, State::$offset, $count);
    State::$offset += strlen($result);
    if (State::$fault === 'tcp-delayed-fragments' && $result !== '') {
        State::$tcpReadReady = false;
    }

    return $result;
}
function fclose($stream): bool
{
    ++State::$closed;

    return \fclose($stream);
}
function hrtime(bool $asNumber = false): array|int|float|false
{
    if (State::$fault === 'tcp-delayed-fragments') {
        return $asNumber ? 1000000000 : [1, 0];
    }
    if (State::$elapsed !== null) {
        return (int) round((64 + State::$elapsed) * 1000000000);
    }

    return State::$times === [] ? \hrtime($asNumber) : array_shift(State::$times);
}
function random_int(int $min, int $max): int
{
    return match (State::$idBoundary) {
        'min'   => $min,
        'max'   => $max,
        default => \random_int($min, $max),
    };
}
