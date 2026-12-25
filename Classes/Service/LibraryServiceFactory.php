<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Service;

use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\Client\GuardedClientFactory;
use Netresearch\HttpGuard\Client\GuardedConnectionFactory;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\HttpGuard\DecisionReporter;
use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\ResolverInterface;
use Netresearch\HttpGuard\StaticThenDnsResolver;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\HttpGuard\WireDnsQuery;
use Netresearch\NrHttpGuard\Http\CoreStackProvider;
use TYPO3\CMS\Core\Log\LogManager;

final readonly class LibraryServiceFactory
{
    public function __construct(private LogManager $logManager) {}

    /** The same factory with loggers of its own: the ones of TYPO3 are still created with the settings of a later moment. */
    public function withOwnLoggers(): self
    {
        return new self(clone $this->logManager);
    }

    public function reporter(GuardConfig $config, ClockInterface $clock): DecisionReporterInterface
    {
        $logs = $this->logManager;
        $env  = $config->data['logging']['hostHmacKeyEnv'];
        $key  = $env === null ? false : getenv($env, true);
        /** @var int $depth */
        $depth = 0;

        return new DecisionReporter(
            $config,
            $clock,
            static function (array $event) use ($logs, &$depth): void {
                // A log writer may send each entry with a guarded request. The decision about that request is an entry
                // as well, but not the decision about the request for this second entry: they would never end.
                if ($depth === 2) {
                    return;
                }
                ++$depth;
                try {
                    // TYPO3 creates the log writers with the logger, so the logger has to wait for the first event: the
                    // guard is not registered yet now, and a writer may take an HTTP client when it is created.
                    $logs->getLogger('Netresearch.HttpGuard')->log(
                        ($event['decision'] ?? null) === 'allow' ? 'info' : 'warning',
                        'Outbound HTTP policy decision',
                        $event,
                    );
                } finally {
                    --$depth;
                }
            },
            is_string($key) && $key !== '' ? $key : null,
        );
    }

    public function resolver(GuardConfig $config, ClockInterface $clock): ResolverInterface
    {
        return new StaticThenDnsResolver($config, new WireDnsQuery(), $clock);
    }

    public function registry(GuardConfig $config, ClockInterface $clock): PolicyRegistry
    {
        return new PolicyRegistry($config, $clock);
    }

    public function engine(
        ResolverInterface $resolver,
        PolicyRegistry $registry,
        ClockInterface $clock,
        DecisionReporterInterface $reporter,
    ): PolicyEngine {
        return new PolicyEngine(new TargetNormalizer(), new AddressClassifier(), $resolver, $registry, $clock, $reporter);
    }

    public function globalFactory(
        PolicyEngine $engine,
        GuardConfig $config,
        PolicyRegistry $registry,
    ): GuardedClientFactory {
        return new GuardedClientFactory($engine, $config, $registry);
    }

    public function connectionFactory(
        PolicyEngine $engine,
        GuardConfig $config,
        PolicyRegistry $registry,
    ): GuardedConnectionFactory {
        return new GuardedConnectionFactory($engine, $config, $registry);
    }

    public function contextFactory(
        PolicyEngine $engine,
        GuardConfig $config,
        PolicyRegistry $registry,
        CoreStackProvider $provider,
    ): GuardedClientFactory {
        return new GuardedClientFactory($engine, $config, $registry, $provider);
    }
}
