<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** @internal */
#[AsCommand('http-guard:connection-check', 'Lists the connection profiles or evaluates one of them without opening a connection.')]
final class ConnectionCheckCommand extends AbstractGuardCommand
{
    protected function configure(): void
    {
        $this->addArgument('connection', InputArgument::OPTIONAL);
        $this->addOption('no-dns', null, InputOption::VALUE_NONE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $connection = $input->getArgument('connection');
        $noDns      = $input->getOption('no-dns');
        if ($connection !== null && !is_string($connection) || !is_bool($noDns)) {
            throw new \Symfony\Component\Console\Exception\InvalidArgumentException(
                'The connection must be a string and --no-dns must be a boolean.',
            );
        }

        return $this->result($this->diagnostics->connectionCheck($connection, $noDns), $output);
    }
}
