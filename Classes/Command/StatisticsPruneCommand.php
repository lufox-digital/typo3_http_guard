<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Command;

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
        $days   = $this->configuration->settings()->retentionDays;
        $option = $input->getOption('days');
        if ($input->getOption('all') === true) {
            return $this->removeAll($option, $output);
        }
        if ($option !== null) {
            $days = is_string($option) && preg_match('/^[0-9]{1,4}$/D', $option) === 1 ? (int) $option : null;
            if ($days === null || $days < StatisticsSettings::MIN_RETENTION_DAYS || $days > StatisticsSettings::MAX_RETENTION_DAYS) {
                $output->writeln(json_encode(['status' => 'error', 'reason' => 'invalid_days'], JSON_THROW_ON_ERROR));

                return 2;
            }
        }
        try {
            $removed = $this->repository->prune($this->clock->now()->getTimestamp() - $days * 86400);
        } catch (Throwable $error) {
            $output->writeln(
                json_encode(['status' => 'error', 'reason' => 'storage_unavailable', 'exception' => $error::class], JSON_THROW_ON_ERROR),
            );

            return 3;
        }
        $output->writeln(json_encode(['status' => 'ok', 'retentionDays' => $days, 'removedCounters' => $removed], JSON_THROW_ON_ERROR));

        return 0;
    }

    private function removeAll(mixed $days, OutputInterface $output): int
    {
        if ($days !== null) {
            $output->writeln(json_encode(['status' => 'error', 'reason' => 'all_with_days'], JSON_THROW_ON_ERROR));

            return 2;
        }
        try {
            $removed = $this->repository->removeAll();
        } catch (Throwable $error) {
            $output->writeln(
                json_encode(['status' => 'error', 'reason' => 'storage_unavailable', 'exception' => $error::class], JSON_THROW_ON_ERROR),
            );

            return 3;
        }
        $output->writeln(json_encode(['status' => 'ok', 'removed' => 'all', 'removedCounters' => $removed], JSON_THROW_ON_ERROR));

        return 0;
    }
}
