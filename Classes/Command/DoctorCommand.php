<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** @internal */
#[AsCommand('http-guard:doctor', 'Reports HTTP Guard integration without connecting to targets.')]
final class DoctorCommand extends AbstractGuardCommand
{
    protected function configure(): void
    {
        $this->addWarningOption();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->resultWithWarnings($this->diagnostics->doctor(), $input, $output);
    }
}
