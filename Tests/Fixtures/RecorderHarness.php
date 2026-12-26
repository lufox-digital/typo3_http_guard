<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use Closure;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Netresearch\NrHttpGuard\Statistics\CallerResolverInterface;
use Netresearch\NrHttpGuard\Statistics\DecisionRecorder;
use Netresearch\NrHttpGuard\Statistics\DestinationIdentifier;
use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Log\LogManagerInterface;

/**
 * A decision recorder on the in-memory statistics database with a controllable clock, a
 * captured shutdown hook and a recording logger. Create it after the guard configuration
 * has been placed in $GLOBALS['TYPO3_CONF_VARS']; close() restores the database settings.
 */
final class RecorderHarness
{
    public readonly StatisticsDatabase $database;
    public readonly StatisticsRepository $repository;
    public readonly DecisionRecorder $recorder;
    public readonly ConfigurationLoader $loader;
    public readonly DestinationIdentifier $destinations;

    /** @var list<callable():void> flush callbacks handed to the shutdown hook */
    public array $scheduled = [];

    /** @var list<array{level:mixed,message:string,context:array<array-key,mixed>}> */
    public array $logs      = [];
    public int $now         = 1_791_547_200;
    public bool $logFailure = false;

    /** @var list<string> the loggers that the recorder asked TYPO3 for */
    public array $loggers = [];

    /** TYPO3 cannot create the writers of the logger, for example because their file cannot be opened. */
    public bool $loggerFailure = false;

    /** Called for every log entry, for example to send it with a guarded request. */
    public ?Closure $onLog = null;

    public function __construct(CallerResolverInterface $callers, ?StatisticsSettings $settings = null, ?ConfigurationLoader $loader = null)
    {
        $this->database     = StatisticsDatabase::create();
        $this->repository   = new StatisticsRepository(fn (): ConnectionPool => $this->database);
        $this->loader       = $loader ?? new ConfigurationLoader();
        $configuration      = StatisticsConfiguration::fixed($settings ?? new StatisticsSettings(enabled: true));
        $this->destinations = new DestinationIdentifier($this->loader, $configuration);
        $harness            = $this;
        $logger             = new class ($harness) extends AbstractLogger {
            public function __construct(private readonly RecorderHarness $harness) {}

            /** @param array<array-key,mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($this->harness->logFailure) {
                    throw new RuntimeException('log writer unavailable');
                }
                $this->harness->logs[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
                if ($this->harness->onLog !== null) {
                    ($this->harness->onLog)();
                }
            }
        };
        $logs = new class ($harness, $logger) implements LogManagerInterface {
            public function __construct(private readonly RecorderHarness $harness, private readonly LoggerInterface $logger) {}

            public function getLogger(string $name = ''): LoggerInterface
            {
                $this->harness->loggers[] = $name;
                if ($this->harness->loggerFailure) {
                    throw new RuntimeException('Could not open log file', 1321804422);
                }

                return $this->logger;
            }
        };
        $this->recorder = new DecisionRecorder(
            $configuration,
            $this->loader,
            $callers,
            $this->destinations,
            $this->repository,
            $logs,
            function (callable $flush): void {
                $this->scheduled[] = $flush;
            },
            fn (): int => $this->now,
        );
    }

    /** Runs what PHP would run when the process ends. */
    public function shutdown(): void
    {
        foreach ($this->scheduled as $flush) {
            $flush();
        }
    }

    /** @return list<array<string,mixed>> */
    public function rows(): array
    {
        return $this->database->rows();
    }

    public function close(): void
    {
        $this->database->close();
    }

    public static function event(
        string $decision = 'allow',
        ?string $host = 'api.example',
        ?string $reason = null,
        string $mode = 'enforce',
        ?string $scheme = 'https',
        ?int $port = 443,
        ?string $profile = null,
        ?string $addressClass = 'ordinary_global_unicast',
        string $time = '2026-10-09T12:00:10.000+00:00',
    ): DecisionEvent {
        return new DecisionEvent(1, $time, $mode, $decision, $reason, $profile, 'revision', $addressClass, $scheme, $port, 'dns', str_repeat('a', 24), $host);
    }
}
