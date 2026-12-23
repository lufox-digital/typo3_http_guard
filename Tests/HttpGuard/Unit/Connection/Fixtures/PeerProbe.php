<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use CurlHandle;

/**
 * Loaded only in isolated PHPUnit processes. It lets a test report a peer address that differs
 * from the connected one, which no loopback server can do on its own.
 */
final class PeerProbe
{
    /** Peer name a connected socket reports, for example "10.99.0.1:21". */
    public static ?string $socketPeer = null;

    /** Primary IP a finished libcurl transfer reports. */
    public static ?string $transferPeer = null;
}

/** @param resource $socket */
function stream_socket_get_name($socket, bool $remote): string|false
{
    return $remote && PeerProbe::$socketPeer !== null ? PeerProbe::$socketPeer : \stream_socket_get_name($socket, $remote);
}

function curl_getinfo(CurlHandle $handle, ?int $option = null): mixed
{
    return $option === CURLINFO_PRIMARY_IP && PeerProbe::$transferPeer !== null ? PeerProbe::$transferPeer : \curl_getinfo($handle, $option);
}
