<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);
// Name server on the loopback address. Each argument says what happens to one datagram, in the order of their arrival:
// "silence"       no answer, as if it were lost
// "answer"        the answer 203.0.115.7
// "other-port"    the forged answer 10.0.0.1 with the right transaction ID, sent from another port
// "other-address" the same, sent from the right port of another address
// "signal"        the answer, and shortly before it the signal SIGUSR1 to the parent process
$udp = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (!is_resource($udp)) {
    exit(10);
}
$name = (string) stream_socket_get_name($udp, false);
$port = (int) substr($name, strrpos($name, ':') + 1);
echo json_encode(['status' => 'ready', 'port' => $port], JSON_THROW_ON_ERROR) . "\n";
flush();
$datagrams = $peers = [];
foreach (array_slice($argv, 1) as $reply) {
    $read  = [$udp];
    $write = $except = [];
    if (stream_select($read, $write, $except, 3) !== 1) {
        exit(11);
    }
    $query = stream_socket_recvfrom($udp, 65535, 0, $peer);
    if (!is_string($query) || strlen($query) < 12 || !is_string($peer)) {
        exit(12);
    }
    $datagrams[$query] = $peers[$peer] = true;
    if ($reply === 'silence') {
        continue;
    }
    if ($reply === 'signal') {
        usleep(50000);
        posix_kill(posix_getppid(), SIGUSR1);
        usleep(50000);
        $reply = 'answer';
    }
    $socket = $reply === 'answer' ? $udp : stream_socket_server(
        $reply === 'other-port' ? 'udp://127.0.0.1:0' : 'udp://127.0.0.2:' . $port,
        $errno,
        $error,
        STREAM_SERVER_BIND,
    );
    if (!is_resource($socket)) {
        exit(13);
    }
    $answer = substr($query, 0, 2) . pack('nnnnn', 0x8180, 1, 1, 0, 0) . substr($query, 12)
        . pack('nnnNn', 0xC00C, 1, 1, 60, 4) . inet_pton($reply === 'answer' ? '203.0.115.7' : '10.0.0.1');
    if (stream_socket_sendto($socket, $answer, 0, $peer) !== strlen($answer)) {
        exit(14);
    }
}
echo json_encode(
    ['status' => 'complete', 'differentDatagrams' => count($datagrams), 'differentPeers' => count($peers)],
    JSON_THROW_ON_ERROR,
) . "\n";
exit(0);
