<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Research\RustFfi;

use RuntimeException;

/*
 * ADR-0020 research: a DNS server on loopback for measure-like-for-like.php.
 * It listens on UDP and TCP of the same port of 127.0.0.1, writes the port as
 * the first line to standard output and answers with dnsStubAnswer() until
 * standard input is closed. It is a measurement aid, not a DNS server.
 *
 * Usage: php dns-stub.php --hosts=NAME=COUNT[,NAME=COUNT...] --prefix=IPV6
 */

require_once __DIR__ . '/support.php';
require_once __DIR__ . '/inputs.php';

$options = options($argv, ['hosts' => '', 'prefix' => '']);
$hosts   = [];
foreach (explode(',', (string) $options['hosts']) as $entry) {
    [$name, $count] = explode('=', $entry, 2) + [1 => ''];
    if (preg_match('/^[a-z0-9.-]+$/D', $name) !== 1 || preg_match('/^[1-9][0-9]?$/D', $count) !== 1) {
        fwrite(STDERR, "--hosts takes NAME=COUNT pairs with a count from 1 to 99.\n");
        exit(2);
    }
    $hosts[$name] = (int) $count;
}
$prefix = (string) $options['prefix'];
if (!str_ends_with($prefix, '::') || inet_pton($prefix) === false) {
    fwrite(STDERR, "--prefix takes an IPv6 prefix that ends with ::.\n");
    exit(2);
}

// UDP and TCP need the same port: the resolver sends the TCP retry to the
// port of the UDP query.
for ($attempt = 0;; ++$attempt) {
    $tcp = stream_socket_server('tcp://127.0.0.1:0');
    if ($tcp === false) {
        throw new RuntimeException('Cannot listen on a loopback TCP port.');
    }
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($tcp, false), ':'), 1);
    $udp  = @stream_socket_server('udp://127.0.0.1:' . $port, $errorCode, $errorMessage, STREAM_SERVER_BIND);
    if ($udp !== false) {
        break;
    }
    fclose($tcp);
    if ($attempt === 20) {
        throw new RuntimeException('Cannot listen on UDP and TCP of the same loopback port.');
    }
}
fwrite(STDOUT, $port . "\n");
fflush(STDOUT);

while (true) {
    $read   = [$udp, $tcp, STDIN];
    $write  = null;
    $except = null;
    if (stream_select($read, $write, $except, null) === false) {
        throw new RuntimeException('Cannot wait for a query.');
    }
    foreach ($read as $stream) {
        if ($stream === STDIN) {
            if (fread(STDIN, 1) === '' && feof(STDIN)) {
                exit(0);
            }
        } elseif ($stream === $udp) {
            $query  = stream_socket_recvfrom($udp, 512, 0, $peer);
            $answer = is_string($query) ? dnsStubAnswer($query, false, $hosts, $prefix) : null;
            if ($answer !== null) {
                stream_socket_sendto($udp, $answer, 0, $peer);
            }
        } else {
            $connection = stream_socket_accept($tcp, 1);
            if ($connection === false) {
                continue;
            }
            stream_set_timeout($connection, 1);
            $length = fread($connection, 2);
            $query  = is_string($length) && strlen($length) === 2 ? (string) fread($connection, unpack('n', $length)[1]) : '';
            $answer = dnsStubAnswer($query, true, $hosts, $prefix);
            if ($answer !== null) {
                fwrite($connection, pack('n', strlen($answer)) . $answer);
            }
            fclose($connection);
        }
    }
}
