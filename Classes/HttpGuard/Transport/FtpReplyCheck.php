<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Transport;

use SensitiveParameter;

/**
 * Checks the replies of an FTP server on the control connection before libcurl acts on them.
 *
 * libcurl hands each reply line to its header callback first. When the callback fails, the
 * transfer ends there, so a refused passive reply is followed by no data connection.
 *
 * Releases of libcurl differ in when they know the address of the control connection: some at the
 * greeting, some only after the login. A reply before that moment is accepted without the address;
 * a passive reply never is.
 *
 * @internal
 */
final class FtpReplyCheck
{
    /** Ports of the data connection when the profile names none: every port that is not reserved for system services. */
    public const DEFAULT_DATA_PORTS = [1024, 65535];

    /** Reason code of the first reply the policy does not accept. */
    private ?string $refusal = null;

    /**
     * @param list<string>|null $approved  Addresses the control connection may have reached, or null when the mode does not pin
     * @param array{int,int}    $dataPorts First and last port a passive reply may name
     */
    public function __construct(private readonly ?array $approved, private readonly array $dataPorts) {}

    /**
     * @param string $chunk Reply text as libcurl delivers it
     * @param string $peer  Address of the control connection, or an empty string while libcurl does not know it
     *
     * @return bool False when a reply so far is not acceptable
     */
    public function accepts(#[SensitiveParameter] string $chunk, string $peer): bool
    {
        if ($peer !== '' && $this->approved !== null && !ConnectionRuntime::addressIn($peer, $this->approved)) {
            $this->refusal ??= 'transport_unsupported';
        }
        foreach (explode("\n", str_replace("\r", "\n", $chunk)) as $line) {
            if (preg_match('/^22[79] /', $line) !== 1) {
                continue;
            }
            if ($peer === '') {
                $this->refusal ??= 'transport_unsupported';
            } elseif (!$this->passive($line, $peer)) {
                $this->refusal ??= 'endpoint_mismatch';
            }
        }

        return $this->refusal === null;
    }

    public function refusal(): ?string
    {
        return $this->refusal;
    }

    /**
     * Both patterns are stricter than the parser of libcurl, so that the port judged here is the
     * port libcurl connects to; any other notation is refused.
     */
    private function passive(#[SensitiveParameter] string $line, string $peer): bool
    {
        // RFC 959: 227 text (h1,h2,h3,h4,p1,p2)
        if (preg_match('/^227 [^0-9]*([0-9]{1,3}),([0-9]{1,3}),([0-9]{1,3}),([0-9]{1,3}),([0-9]{1,3}),([0-9]{1,3})(?![0-9])/', $line, $parts) === 1) {
            $numbers = array_map(intval(...), array_slice($parts, 1));

            return max($numbers) <= 255
                && ConnectionRuntime::addressIn(implode('.', array_slice($numbers, 0, 4)), [$peer])
                && $this->port($numbers[4] * 256 + $numbers[5]);
        }
        // RFC 2428: 229 text (|||port|). The address fields are empty, any printable delimiter is allowed.
        if (preg_match('~^229 [^(]*\(([!-/:-\~])\1\1([0-9]{1,5})\1\)~', $line, $parts) === 1) {
            return $this->port((int) $parts[2]);
        }

        return false;
    }

    private function port(int $port): bool
    {
        return $port >= $this->dataPorts[0] && $port <= $this->dataPorts[1];
    }
}
