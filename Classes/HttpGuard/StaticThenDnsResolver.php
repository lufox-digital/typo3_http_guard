<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use Throwable;

final class StaticThenDnsResolver implements ResolverInterface
{
    /**
     * @var array<string,array{expires:float,resolution:Resolution}>
     */
    private array $cache = [];

    public function __construct(
        private readonly GuardConfig $config,
        private readonly DnsQueryInterface $query,
        private readonly ClockInterface $clock,
    ) {}

    public function resolve(string $canonicalHost): Resolution
    {
        try {
            $host = TargetNormalizer::host($canonicalHost);
        } catch (PolicyException) {
            throw new PolicyException('resolution_unverified');
        }
        if (str_contains($host, ':') || preg_match('/^[0-9.]+$/D', $host) === 1) {
            throw new PolicyException('resolution_unverified');
        }
        $settings = $this->config->data['resolver'];
        if (isset($settings['staticHosts'][$host])) {
            return new Resolution(
                $settings['staticHosts'][$host],
                'static',
                null,
                hash('sha256', $this->config->revision . ':' . $host),
            );
        }
        if (isset($this->cache[$host])) {
            if ($this->clock->monotonic() < $this->cache[$host]['expires']) {
                return $this->cache[$host]['resolution'];
            }
            unset($this->cache[$host]);
        }
        // A service behind a traffic manager or a content network can name another member in every answer, so the
        // answers of the two families need not agree. What counts is that every address of both is returned here:
        // exactly these addresses are checked and pinned.
        $addresses = $chain = $sources = [];
        $expiry    = INF;
        foreach ([1, 28] as $qtype) {
            $family = $this->follow($host, $qtype);
            $addresses += $family['addresses'];
            $chain += $family['chain'];
            $sources += $family['sources'];
            $expiry = min($expiry, $family['expiry']);
        }
        if ($addresses === []) {
            throw new PolicyException('resolution_unverified');
        }
        if (count($addresses) > $settings['maxAddresses']) {
            throw new PolicyException('resolution_limit');
        }
        $resolution = new Resolution(
            array_keys($addresses),
            implode('+', array_keys($sources)),
            (int) floor(max(0, $expiry - $this->clock->monotonic())),
            bin2hex(random_bytes(12)),
            array_keys($chain),
        );
        $cacheTtl = min($settings['cacheTtlSeconds'], $resolution->ttlSeconds ?? 0);
        if ($cacheTtl > 0) {
            while (count($this->cache) >= $settings['cacheMaxHosts']) {
                $this->evictOldest();
            }
            $this->cache[$host] = ['expires' => $this->clock->monotonic() + $cacheTtl, 'resolution' => $resolution];
        }

        return $resolution;
    }

    /**
     * Follows the aliases of one address family from the host to its addresses.
     *
     * An answer usually holds the whole chain and the addresses at its end. Only if it ends in an alias without
     * addresses, this last alias is asked for. Every further question needs a new alias, so the limit of the chain
     * also limits the questions. Addresses of names outside the chain are not returned and therefore never contacted.
     *
     * @return array{addresses:array<string,int>,chain:array<string,true>,sources:array<string,true>,expiry:float}
     */
    private function follow(string $host, int $qtype): array
    {
        $chain  = $sources = [];
        $expiry = INF;
        $name   = $host;
        do {
            $asked = $name;
            try {
                [$started, $answer] = [$this->clock->monotonic(), $this->query->query($asked . '.', $qtype)];
            } catch (Throwable) {
                throw new PolicyException('resolution_unverified');
            }
            [$aliases, $addresses]    = $this->records($answer);
            $sources[$answer->source] = true;
            while (isset($aliases[$name])) {
                if (isset($addresses[$name])) {
                    throw new PolicyException('resolution_unverified');
                }
                $expiry = min($expiry, $started + $aliases[$name]['ttl']);
                $name   = $aliases[$name]['target'];
                if ($name === $host || isset($chain[$name]) || count($chain) >= $this->config->data['resolver']['maxCnameHops']) {
                    throw new PolicyException('resolution_limit');
                }
                $chain[$name] = true;
            }
        } while ($name !== $asked && !isset($addresses[$name]));
        $found = $addresses[$name] ?? [];
        foreach ($found as $ttl) {
            $expiry = min($expiry, $started + $ttl);
        }

        return ['addresses' => $found, 'chain' => $chain, 'sources' => $sources, 'expiry' => $expiry];
    }

    /**
     * Validates every record of an answer, also those of names outside the chain, and sorts them by owner. If a record
     * occurs more than once, its shortest lifetime counts.
     *
     * @return array{array<string,array{target:string,ttl:int}>,array<string,array<string,int>>} aliases and addresses
     */
    private function records(DnsAnswer $answer): array
    {
        if (!$answer->complete || !array_is_list($answer->records)) {
            throw new PolicyException('resolution_unverified');
        }
        $aliases = $addresses = [];
        foreach ($answer->records as $record) {
            if (!is_array($record) || !isset($record['host'], $record['type'], $record['ttl']) || !is_string($record['host']) || !is_string($record['type']) || !is_int($record['ttl']) || $record['ttl'] < 0 || !in_array($record['type'], ['A', 'AAAA', 'CNAME'], true)) {
                throw new PolicyException('resolution_unverified');
            }
            try {
                $owner = TargetNormalizer::host($record['host']);
            } catch (PolicyException) {
                throw new PolicyException('resolution_unverified');
            }
            if ($record['type'] === 'CNAME') {
                if (!isset($record['target']) || !is_string($record['target'])) {
                    throw new PolicyException('resolution_unverified');
                }
                try {
                    $target = TargetNormalizer::host($record['target']);
                } catch (PolicyException) {
                    throw new PolicyException('resolution_unverified');
                }
                if (str_contains($target, ':') || preg_match('/^[0-9.]+$/D', $target) === 1) {
                    throw new PolicyException('resolution_unverified');
                }
                if (isset($aliases[$owner]) && $aliases[$owner]['target'] !== $target) {
                    throw new PolicyException('resolution_unverified');
                }
                $aliases[$owner] = ['target' => $target, 'ttl' => min($record['ttl'], $aliases[$owner]['ttl'] ?? $record['ttl'])];
                continue;
            }
            $field = $record['type'] === 'A' ? 'ip' : 'ipv6';
            if (!isset($record[$field]) || !is_string($record[$field]) || str_contains($record[$field], "\x00")) {
                throw new PolicyException('resolution_unverified');
            }
            $packed = NativeOperation::attempt(static fn () => inet_pton($record[$field]));
            if ($packed === false || strlen($packed) !== ($record['type'] === 'A' ? 4 : 16)) {
                throw new PolicyException('resolution_unverified');
            }
            try {
                $ip = Cidr::address($record[$field]);
            } catch (PolicyException) {
                throw new PolicyException('resolution_unverified');
            }
            $addresses[$owner][$ip] = min($record['ttl'], $addresses[$owner][$ip] ?? $record['ttl']);
        }

        return [$aliases, $addresses];
    }

    private function evictOldest(): void
    {
        $oldest = array_key_first($this->cache);
        if ($oldest !== null) {
            unset($this->cache[$oldest]);
        }
    }
}
