<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use Closure;
use DateTimeInterface;
use SensitiveParameter;
use Throwable;

final class DecisionReporter implements DecisionReporterInterface
{
    /**
     * @var array<string,array{labels:array{mode:string,decision:string,reasonCode:?string,profileId:?string},count:int}>
     */
    private array $counts       = [];
    private float $windowStart  = -1;
    private int $windowCount    = 0;
    private bool $windowNested  = false;
    private int $loggerFailures = 0;
    private bool $logging       = false;

    /** @var array<string,true> the refusals whose origin the guard cannot tell and that have a record in this window */
    private array $windowUnclear = [];

    /** @var array<string,mixed>|null the record about a refused request of the log writer itself, until the writer has returned */
    private ?array $nestedRecord = null;

    /** @param (Closure(array<string,mixed>): void)|null $logger */
    public function __construct(
        private readonly GuardConfig $config,
        private readonly ClockInterface $clock,
        private readonly ?Closure $logger = null,
        #[SensitiveParameter]
        private ?string $hostHmacKey = null,
    ) {
        if ($config->data['logging']['hostMode'] !== 'hash' || $config->data['logging']['hostHmacKeyEnv'] === null) {
            $this->clearHostHmacKey();
        }
    }

    public function report(DecisionEvent $event): void
    {
        $mode     = in_array($event->mode, ['enforce', 'observe', 'disabled'], true) ? $event->mode : 'enforce';
        $decision = in_array($event->decision, ['allow', 'deny', 'would_deny', 'unverifiable'], true) ? $event->decision : 'unverifiable';
        $reason   = $event->reasonCode === null ? null : (in_array($event->reasonCode, PolicyException::REASONS, true) ? $event->reasonCode : 'configuration_invalid');
        // Endpoint and connection identifiers are disjoint, so the label set stays bounded by the configuration.
        $connection = $event->profileId !== null ? ($this->config->connections[$event->profileId] ?? null) : null;
        $profile    = $event->profileId !== null && ($connection !== null || isset($this->config->data['endpoints'][$event->profileId])) ? $event->profileId : null;
        $labels     = ['mode' => $mode, 'decision' => $decision, 'reasonCode' => $reason, 'profileId' => $profile];
        $key        = json_encode($labels, JSON_THROW_ON_ERROR);
        $this->counts[$key] ??= ['labels' => $labels, 'count' => 0];
        ++$this->counts[$key]['count'];
        if ($event->nested ? $decision === 'allow' : $this->logging) {
            // The log writer itself sends a request, for example to a central log system. Its permission is only counted,
            // because each record would cause the next one.
            return;
        }
        $logging = $this->config->data['logging'];
        $unclear = null;
        if ($decision === 'allow') {
            $rate = $logging['allowedSampleRate'];
            if ($rate <= 0 || $rate < 1 && random_int(0, 1000000) / 1000000 > $rate) {
                return;
            }
        } else {
            $now = $this->clock->monotonic();
            if ($this->windowStart < 0 || $now - $this->windowStart >= 60) {
                $this->windowStart   = $now;
                $this->windowCount   = 0;
                $this->windowNested  = false;
                $this->windowUnclear = [];
            }
            // The log writer can have sent this request. One record in this time then names the server that it did not reach.
            $unclear = DecisionEventQueue::isUnclear($event->correlationId) ? implode(' ', [$reason, $event->scheme, $event->host, $event->port]) : null;
            if ($unclear !== null && isset($this->windowUnclear[$unclear])) {
                return;
            }
            // One record in this time says that the policy refuses the log system. A further one would cause the next.
            if ($this->windowCount >= $logging['denyRateLimitPerMinute'] || $event->nested && $this->windowNested) {
                return;
            }
            ++$this->windowCount;
            $this->windowNested = $this->windowNested || $event->nested;
            if ($unclear !== null) {
                $this->windowUnclear[$unclear] = true;
            }
        }
        if (!$this->logger instanceof Closure) {
            return;
        }
        $row = [
            'version' => DecisionEvent::VERSION,
            // An event of another request may have waited until the log writer had returned.
            'time'           => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}[+-]\d\d:\d\d$/D', $event->time) === 1 ? $event->time : $this->clock->now()->format(DateTimeInterface::RFC3339_EXTENDED),
            'mode'           => $mode,
            'decision'       => $decision,
            'reasonCode'     => $reason,
            'profileId'      => $profile,
            'policyRevision' => $this->config->revision,
            'addressClass'   => $this->safe($event->addressClass),
            // A non-HTTP scheme is logged only as the configured scheme of the reported connection profile.
            'scheme'         => in_array($event->scheme, ['http', 'https'], true) || $connection !== null && $connection['scheme'] === $event->scheme ? $event->scheme : null,
            'port'           => $event->port !== null && $event->port >= 1 && $event->port <= 65535 ? $event->port : null,
            'resolverSource' => $this->safe($event->resolverSource),
            'correlationId'  => preg_match('/^[0-9a-f]{24,64}$/D', $event->correlationId) === 1 ? $event->correlationId : null,
        ];
        if ($event->host !== null) {
            try {
                $host = TargetNormalizer::host($event->host);
            } catch (PolicyException) {
                $host = null;
            }
            if ($host !== null) {
                if ($logging['hostMode'] === 'plain') {
                    $row['host'] = $host;
                } elseif ($logging['hostHmacKeyEnv'] !== null && $this->hostHmacKey !== null && $this->hostHmacKey !== '') {
                    $row['host'] = hash_hmac('sha256', $host, $this->hostHmacKey);
                }
            }
        }
        if ($this->logging) {
            $this->nestedRecord = $row;

            return;
        }
        $this->write($this->logger, $row);
        if ($this->nestedRecord !== null) {
            [$row, $this->nestedRecord] = [$this->nestedRecord, null];
            $this->write($this->logger, $row);
        }
    }

    /**
     * @param Closure(array<string,mixed>): void $logger
     * @param array<string,mixed>                $record
     */
    private function write(Closure $logger, array $record): void
    {
        $this->logging = true;
        try {
            $logger($record);
        } catch (Throwable) {
            ++$this->loggerFailures;
        } finally {
            $this->logging = false;
        }
    }

    /**
     * @return list<array{labels:array{mode:string,decision:string,reasonCode:?string,profileId:?string},count:int}>
     */
    public function metrics(): array
    {
        return array_values($this->counts);
    }

    public function loggerFailureCount(): int
    {
        return $this->loggerFailures;
    }

    private function safe(?string $value): ?string
    {
        return $value !== null && preg_match('/^[a-zA-Z0-9_+-]{1,64}$/D', $value) === 1 ? $value : null;
    }

    /** Releases this reporter's key only; environment values and external PHP copies remain caller-owned. */
    public function clearHostHmacKey(): void
    {
        if ($this->hostHmacKey !== null && function_exists('sodium_memzero')) {
            sodium_memzero($this->hostHmacKey);
        }
        $this->hostHmacKey = null;
    }

    public function __destruct()
    {
        $this->clearHostHmacKey();
    }

    /** @return array{metrics: list<array{labels: array{mode: string, decision: string, reasonCode: ?string, profileId: ?string}, count: int}>, loggerFailures: int, hostHmacKeyConfigured: bool} */
    public function __debugInfo(): array
    {
        return [
            'metrics'               => $this->metrics(),
            'loggerFailures'        => $this->loggerFailures,
            'hostHmacKeyConfigured' => $this->hostHmacKey !== null && $this->hostHmacKey !== '',
        ];
    }
}
