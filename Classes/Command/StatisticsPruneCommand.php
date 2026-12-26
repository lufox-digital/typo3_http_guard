<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Command;

use Closure;
use Netresearch\HttpGuard\ClockInterface;
use Netresearch\NrHttpGuard\Statistics\StatisticsConfiguration;
use Netresearch\NrHttpGuard\Statistics\StatisticsRepository;
use Netresearch\NrHttpGuard\Statistics\StatisticsSettings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** @internal */
#[AsCommand('http-guard:statistics-prune', 'Remove decision statistics older than the retention period, or all of them')]
final class StatisticsPruneCommand extends Command
{
    public function __construct(
        private readonly StatisticsRepository $repository,
        private readonly StatisticsConfiguration $configuration,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'days',
            null,
            InputOption::VALUE_REQUIRED,
            'Keep this many days instead of the configured retention period',
        );
        $this->addOption(
            'all',
            null,
            InputOption::VALUE_NONE,
            'Remove every counter, the current hour included, for example host names recorded in clear text before a switch to hash mode',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $option = $input->getOption('days');
        if ($input->getOption('all') === true) {
            [$code, $result] = $option === null
                ? $this->remove(fn (): int => $this->repository->removeAll(), ['status' => 'ok', 'removed' => 'all'])
                : [2, ['status' => 'error', 'reason' => 'all_with_days']];
        } else {
            $days            = $option === null ? $this->configuration->settings()->retentionDays : $this->days($option);
            [$code, $result] = $days === null
                ? [2, ['status' => 'error', 'reason' => 'invalid_days']]
                : $this->remove(
                    function () use ($days): int {
                        $now = $this->clock->now()->getTimestamp();

                        return $this->repository->prune($now - $days * 86400) + $this->repository->pruneAhead($now);
                    },
                    ['status' => 'ok', 'retentionDays' => $days],
                );
        }
        $output->writeln(json_encode($result, JSON_THROW_ON_ERROR));

        return $code;
    }

    /** The number of days in the option, null unless it is a whole number within the allowed range. */
    private function days(mixed $option): ?int
    {
        $days = is_string($option) && preg_match('/^[0-9]{1,4}$/D', $option) === 1 ? (int) $option : null;

        return $days !== null && $days >= StatisticsSettings::MIN_RETENTION_DAYS && $days <= StatisticsSettings::MAX_RETENTION_DAYS ? $days : null;
    }

    /**
     * Runs one removal and words its result: exit code 0 with the number of removed counters, or
     * exit code 3 when the table cannot be reached.
     *
     * @param Closure(): int           $removal
     * @param array<string,int|string> $done
     *
     * @return array{int,array<string,int|string>}
     */
    private function remove(Closure $removal, array $done): array
    {
        try {
            return [0, [...$done, 'removedCounters' => $removal()]];
        } catch (Throwable $error) {
            return [3, ['status' => 'error', 'reason' => 'storage_unavailable', 'exception' => $error::class]];
        }
    }
}
