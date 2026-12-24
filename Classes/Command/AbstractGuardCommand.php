<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Command;

use Netresearch\NrHttpGuard\Diagnostics\DiagnosticResult;
use Netresearch\NrHttpGuard\Diagnostics\DiagnosticsService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** @internal */
abstract class AbstractGuardCommand extends Command
{
    public function __construct(protected readonly DiagnosticsService $diagnostics)
    {
        parent::__construct();
    }

    protected function addWarningOption(): void
    {
        $this->addOption(
            'fail-on-warning',
            null,
            InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY,
            'End with exit code 5 if there is a warning, or with the name of a warning only if there is this one.',
        );
    }

    /** A warning only replaces the exit code 0: every other one says that something is wrong already. */
    protected function resultWithWarnings(DiagnosticResult $result, InputInterface $input, OutputInterface $output): int
    {
        $warnings = $result->payload['warnings'] ?? null;
        if (!is_array($warnings)) {
            return $this->result($result, $output);
        }
        $given = $input->getOption('fail-on-warning');
        $given = is_array($given) ? $given : [$given];
        // The option without a value means every warning. The scheduler of TYPO3 passes an empty text for that.
        $names = array_filter($given, static fn (mixed $name): bool => !in_array($name, [null, '', true], true));
        foreach ($names as $name) {
            if (!is_string($name) || !array_key_exists($name, $warnings)) {
                throw new InvalidOptionException('The option --fail-on-warning takes no value or one of these: ' . implode(', ', array_keys($warnings)) . '.');
            }
        }
        $applying = array_keys(array_filter($warnings, static fn (mixed $warning): bool => !in_array($warning, [null, false, []], true)));
        $fails    = $names === $given ? array_intersect($names, $applying) !== [] : $applying !== [];
        $exitCode = $this->result($result, $output);

        return $exitCode === 0 && $fails ? 5 : $exitCode;
    }

    protected function result(DiagnosticResult $result, OutputInterface $output): int
    {
        $output->writeln(json_encode($result->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $result->exitCode;
    }
}
