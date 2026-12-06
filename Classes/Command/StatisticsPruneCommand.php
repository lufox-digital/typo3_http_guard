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

#[AsCommand('http-guard:statistics-prune', 'Remove decision statistics older than the retention period')]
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
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days   = $this->configuration->settings()->retentionDays;
        $option = $input->getOption('days');
        if ($option !== null) {
            if (!is_string($option) || preg_match('/^[0-9]{1,4}$/D', $option) !== 1 || (int) $option < StatisticsSettings::MIN_RETENTION_DAYS || (int) $option > StatisticsSettings::MAX_RETENTION_DAYS) {
                $output->writeln(json_encode(['status' => 'error', 'reason' => 'invalid_days'], JSON_THROW_ON_ERROR));

                return 2;
            }
            $days = (int) $option;
        }
        try {
            $removed = $this->repository->prune($this->clock->now()->getTimestamp() - $days * 86400);
        } catch (Throwable $error) {
            $output->writeln(
                json_encode(
                    ['status' => 'error', 'reason' => 'storage_unavailable', 'exception' => $error::class],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
                ),
            );

            return 3;
        }
        $output->writeln(json_encode(['status' => 'ok', 'retentionDays' => $days, 'removedCounters' => $removed], JSON_THROW_ON_ERROR));

        return 0;
    }
}
