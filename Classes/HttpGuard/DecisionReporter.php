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
    private int $loggerFailures = 0;

    /** @var array<string,true> the decisions that the logger writes at this moment */
    private array $writing = [];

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

    /**
     * The decisions that the logger writes at this moment. A request that starts now is one of the log writer, but the
     * guard may decide about it only when the writer has returned. This list then belongs to its decision.
     *
     * @return array<string,true>
     */
    public function writing(): array
    {
        return $this->writing;
    }

    /** @param array<string,true>|null $writing the list of writing() at the start of the request, null for the current one */
    public function report(DecisionEvent $event, ?array $writing = null): void
    {
        $writing ??= $this->writing;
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
        // A log writer may send each record with a guarded request. The decision about that request is a record as well,
        // but not once more for the request that sends this second record: they would never end.
        $record = serialize([$key, $event->scheme, $event->host, $event->port]);
        if (isset($writing[$record])) {
            return;
        }
        $logging = $this->config->data['logging'];
        if ($decision === 'allow') {
            $rate = $logging['allowedSampleRate'];
            if ($rate <= 0 || $rate < 1 && random_int(0, 1000000) / 1000000 > $rate) {
                return;
            }
        } else {
            $now = $this->clock->monotonic();
            if ($this->windowStart < 0 || $now - $this->windowStart >= 60) {
                $this->windowStart = $now;
                $this->windowCount = 0;
            }
            if ($this->windowCount >= $logging['denyRateLimitPerMinute']) {
                return;
            }
            ++$this->windowCount;
        }
        if (!$this->logger instanceof Closure) {
            return;
        }
        $row = [
            'version'        => 1,
            'time'           => $this->clock->now()->format(DateTimeInterface::RFC3339_EXTENDED),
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
        [$outer, $this->writing] = [$this->writing, $writing + [$record => true]];
        try {
            ($this->logger)($row);
        } catch (Throwable) {
            ++$this->loggerFailures;
        } finally {
            $this->writing = $outer;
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
