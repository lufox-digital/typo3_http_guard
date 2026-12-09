<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use CurlHandle;
use LogicException;
use ValueError;

/**
 * Loaded only in isolated PHPUnit processes. It replaces native functions inside the transport
 * namespace, so that a test reaches states no loopback server and no command-line process produce
 * on their own: a peer address that differs from the connected one, a libcurl handle that cannot
 * be created or configured, an inconsistent transfer result, and the variables a FastCGI request
 * adds to the list of environment names. It also takes the network away from a test that must
 * not dial, and records the crypto method of a TLS handshake.
 */
final class NativeProbe
{
    /** Makes the two calls that open a connection raise an error instead: the test cannot dial. */
    public static bool $offline = false;

    /** Peer name a connected socket reports, for example "10.99.0.1:21". */
    public static ?string $socketPeer = null;

    /** Primary IP a finished libcurl transfer reports. */
    public static ?string $transferPeer = null;

    /** Makes curl_init() fail. */
    public static bool $initFails = false;

    /** Makes curl_setopt_array() fail: "false" returns false, "throw" raises an error that quotes an option value. */
    public static ?string $setupFailure = null;

    /** Result curl_exec() reports for a transfer that really ran. */
    public static ?bool $transferResult = null;

    /** Error number curl_errno() reports for a transfer that really ran. */
    public static ?int $transferErrno = null;

    /**
     * Variables of a request. PHP-FPM 8.2 from 8.2.17, 8.3 from 8.3.4 and every release from 8.4 on
     * list them among the environment names although they are not in the environment of the process.
     *
     * @var array<string,string>
     */
    public static array $requestVariables = [];

    /**
     * Names a server API leaves out of the list, because it copied the list before a putenv().
     *
     * @var list<string>
     */
    public static array $unlistedNames = [];

    /**
     * Crypto method of every TLS handshake the transport started.
     *
     * @var list<int|null>
     */
    public static array $cryptoMethods = [];
}

/**
 * @param resource      $stream
 * @param resource|null $session_stream
 */
function stream_socket_enable_crypto($stream, bool $enable, ?int $crypto_method = null, $session_stream = null): int|bool
{
    NativeProbe::$cryptoMethods[] = $crypto_method;

    return \stream_socket_enable_crypto($stream, $enable, $crypto_method, $session_stream);
}

/** @param resource $socket */
function stream_socket_get_name($socket, bool $remote): string|false
{
    return $remote && NativeProbe::$socketPeer !== null ? NativeProbe::$socketPeer : \stream_socket_get_name($socket, $remote);
}

function curl_getinfo(CurlHandle $handle, ?int $option = null): mixed
{
    return $option === CURLINFO_PRIMARY_IP && NativeProbe::$transferPeer !== null ? NativeProbe::$transferPeer : \curl_getinfo($handle, $option);
}

function curl_init(): CurlHandle|false
{
    return NativeProbe::$initFails ? false : \curl_init();
}

/** @param array<int,mixed> $options */
function curl_setopt_array(CurlHandle $handle, array $options): bool
{
    if (NativeProbe::$setupFailure === 'throw') {
        throw new ValueError('curl_setopt_array(): option value ' . json_encode($options[CURLOPT_PASSWORD] ?? null) . ' was refused');
    }

    return NativeProbe::$setupFailure === null && \curl_setopt_array($handle, $options);
}

function curl_exec(CurlHandle $handle): string|bool
{
    if (NativeProbe::$offline) {
        throw new LogicException('An offline test reached curl_exec().');
    }
    $result = \curl_exec($handle);

    return NativeProbe::$transferResult ?? $result;
}

function curl_errno(CurlHandle $handle): int
{
    return NativeProbe::$transferErrno ?? \curl_errno($handle);
}

/**
 * @param resource|null $context
 *
 * @return resource|false
 */
function stream_socket_client(string $address, mixed &$error_code = null, mixed &$error_message = null, ?float $timeout = null, int $flags = STREAM_CLIENT_CONNECT, $context = null)
{
    if (NativeProbe::$offline) {
        throw new LogicException('An offline test reached stream_socket_client().');
    }

    return \stream_socket_client($address, $error_code, $error_message, $timeout, $flags, $context);
}

/** @return string|array<array-key,string>|false */
function getenv(?string $name = null, bool $local_only = false): string|array|false
{
    if ($name === null) {
        // An entry of the request replaces a process variable of the same name in the list.
        return array_diff_key(NativeProbe::$requestVariables + \getenv(null, $local_only), array_flip(NativeProbe::$unlistedNames));
    }
    // PHP answers a lookup that is not local from the request first, except for a name that is a prefix
    // of HTTP_PROXY in any letter case, such as http_proxy (sapi_getenv() in main/SAPI.c of php-src).
    if (!$local_only && strncasecmp($name, 'HTTP_PROXY', strlen($name)) !== 0 && array_key_exists($name, NativeProbe::$requestVariables)) {
        return NativeProbe::$requestVariables[$name];
    }

    return \getenv($name, $local_only);
}
