<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

/** @internal Trusted DNS source, independent of search/NSS/HTTP transport. */
final class WireDnsQuery implements DnsQueryInterface
{
    /**
     * A question goes out at the start, after a quarter and after three quarters of its time. The numbers are the shares of the
     * time that are left when the waits after these datagrams end.
     */
    private const SHARES_LEFT = [0.75, 0.25, 0.0];

    /** @var list<string>|null */
    private ?array $nameservers;
    private readonly DnsPacketCodec $codec;

    /** @param array<array-key,mixed>|null $nameservers */
    public function __construct(
        ?array $nameservers = null,
        private readonly int $port = 53,
        private readonly float $queryTimeoutSeconds = 1.0,
        private readonly string $resolvConfPath = '/etc/resolv.conf',
    ) {
        if ($port < 1 || $port > 65535 || !is_finite($queryTimeoutSeconds) || $queryTimeoutSeconds <= 0 || $queryTimeoutSeconds > 10) {
            throw new PolicyException('configuration_invalid');
        }
        $this->nameservers = $nameservers === null ? null : $this->validateNameservers($nameservers);
        $this->codec       = new DnsPacketCodec();
    }

    public function query(string $absoluteFqdn, int $qtype): DnsAnswer
    {
        $id    = random_int(0, 65535);
        $query = $this->codec->query($absoluteFqdn, $qtype, $id);
        foreach ($this->nameservers() as $server) {
            $deadline = hrtime(true) / 1000000000.0 + $this->queryTimeoutSeconds;
            try {
                $packet = $this->exchange($server, $query, $deadline, false);
                $answer = $this->codec->decode($packet, $id, $absoluteFqdn, $qtype);
                if ($answer['truncated']) {
                    $packet = $this->exchange($server, $query, $deadline, true);
                    $answer = $this->codec->decode($packet, $id, $absoluteFqdn, $qtype);
                    if ($answer['truncated']) {
                        throw new PolicyException('resolution_unverified');
                    }
                }

                return new DnsAnswer($answer['records'], 'dns', true);
            } catch (PolicyException $e) {
                if ($e->reasonCode() === 'resolution_limit') {
                    throw $e;
                }
            }
        }
        throw new PolicyException('resolution_unverified');
    }

    private function exchange(string $server, string $query, float $deadline, bool $tcp): string
    {
        $remaining = $deadline - hrtime(true) / 1000000000.0;
        if ($remaining <= 0) {
            $this->fail();
        }
        $authority = str_contains($server, ':') ? '[' . $server . ']' : $server;
        $socket    = NativeOperation::attempt(
            function () use ($tcp, $authority, $remaining) {
                $errno = 0;
                $error = '';

                // The TCP connection is not awaited here, where a signal would end the wait, but in wait().
                return stream_socket_client(
                    ($tcp ? 'tcp' : 'udp') . '://' . $authority . ':' . $this->port,
                    $errno,
                    $error,
                    $remaining,
                    $tcp ? STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT : STREAM_CLIENT_CONNECT,
                );
            },
        );
        if ($socket === false) {
            $this->fail();
        }
        try {
            if (!stream_set_blocking($socket, false)) {
                $this->fail();
            }
            if (!$tcp) {
                return $this->datagram($socket, $query, $deadline);
            }
            $payload = pack('n', strlen($query)) . $query;
            $written = 0;
            while ($written < strlen($payload)) {
                $this->ready($socket, $deadline, false);
                $count = NativeOperation::attempt(static fn () => fwrite($socket, substr($payload, $written)));
                if ($count === false || $count === 0) {
                    $this->fail();
                }
                $written += $count;
            }
            $prefix = $this->read($socket, 2, $deadline);
            $size   = $this->packetLength($prefix);
            if ($size < 12) {
                $this->fail();
            }

            return $this->read($socket, $size, $deadline);
        } finally {
            fclose($socket);
        }
    }

    /**
     * Datagrams can be lost (RFC 1035, section 4.2.1), so the same one is sent again on the same socket. The first datagram that
     * arrives decides, whatever it holds.
     *
     * @param resource $socket
     */
    private function datagram($socket, string $query, float $deadline): string
    {
        foreach (self::SHARES_LEFT as $share) {
            $this->ready($socket, $deadline, false);
            if (NativeOperation::attempt(static fn () => fwrite($socket, $query)) !== strlen($query)) {
                $this->fail();
            }
            if ($this->wait($socket, $deadline - $share * $this->queryTimeoutSeconds, true)) {
                $packet = NativeOperation::attempt(static fn () => fread($socket, 65535));
                if ($packet === false || $packet === '') {
                    $this->fail();
                }

                return $packet;
            }
        }
        $this->fail();
    }

    /** @param resource $socket */
    private function read($socket, int $length, float $deadline): string
    {
        $data      = '';
        $remaining = $length;
        while ($remaining > 0) {
            $this->ready($socket, $deadline, true);
            $chunk = NativeOperation::attempt(static fn () => fread($socket, $remaining));
            if ($chunk === false || $chunk === '') {
                $this->fail();
            }
            $data .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $data;
    }

    /**
     * @param resource $socket
     */
    private function ready($socket, float $deadline, bool $reading): void
    {
        if (!$this->wait($socket, $deadline, $reading)) {
            $this->fail();
        }
    }

    /**
     * Returns whether the socket became ready before the given time. A signal that the process handles ends stream_select(), but
     * not the wait. Any other failure refuses.
     *
     * @param resource $socket
     */
    private function wait($socket, float $until, bool $reading): bool
    {
        do {
            $remaining = $until - hrtime(true) / 1000000000.0;
            if ($remaining <= 0) {
                return false;
            }
            $seconds     = (int) $remaining;
            $micros      = (int) (($remaining - $seconds) * 1000000);
            $read        = $reading ? [$socket] : [];
            $write       = $reading ? [] : [$socket];
            $except      = [];
            $interrupted = false;
            $ready       = NativeOperation::attempt(
                static fn () => stream_select($read, $write, $except, $seconds, $micros),
                $interrupted,
            );
        } while ($interrupted);
        if ($ready !== 0 && $ready !== 1) {
            $this->fail();
        }

        return $ready === 1;
    }

    /** @return list<string> */
    private function systemNameservers(string $path): array
    {
        $text = NativeOperation::attempt(static fn () => file_get_contents($path, false, null, 0, 65537));
        if ($text === false || strlen($text) > 65536) {
            throw new PolicyException('configuration_invalid');
        }
        $servers = [];
        foreach (explode(chr(10), $text) as $line) {
            $line = trim(substr($line, 0, strcspn($line, '#;')));
            if ($line === '') {
                continue;
            }
            $fields = preg_split('/\s+/', $line);
            if ($fields === false) {
                throw new PolicyException('configuration_invalid');
            }
            if ($fields[0] === 'nameserver') {
                if (count($fields) !== 2) {
                    throw new PolicyException('configuration_invalid');
                }
                $servers[] = $fields[1];
            } elseif (!in_array($fields[0], ['search', 'domain', 'options', 'sortlist'], true)) {
                throw new PolicyException('configuration_invalid');
            }
        }

        return array_values(array_unique($servers));
    }

    private function fail(): never
    {
        throw new PolicyException('resolution_unverified');
    }

    private function packetLength(string $prefix): int
    {
        $parts = unpack('nlength', $prefix);
        if ($parts === false || !is_int($parts['length'] ?? null)) {
            $this->fail();
        }

        return $parts['length'];
    }

    /**
     * @param array<array-key,mixed> $servers
     *
     * @return list<string>
     */
    private function validateNameservers(array $servers): array
    {
        if (!array_is_list($servers) || $servers === [] || count($servers) > 3) {
            throw new PolicyException('configuration_invalid');
        }
        $valid = [];
        foreach ($servers as $server) {
            if (!is_string($server)) {
                throw new PolicyException('configuration_invalid');
            }
            try {
                $valid[] = Cidr::address($server);
            } catch (PolicyException) {
                throw new PolicyException('configuration_invalid');
            }
        }

        return array_values(array_unique($valid));
    }

    /** @return list<string> */
    private function nameservers(): array
    {
        return $this->nameservers ??= $this->validateNameservers($this->systemNameservers($this->resolvConfPath));
    }
}
