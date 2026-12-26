<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Diagnostics;

use GuzzleHttp\Promise\PromiseInterface;
use Netresearch\HttpGuard\PolicyException;
use Netresearch\NrHttpGuard\Http\RegistrationMessage;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Console\Input\ArgvInput;

/** @internal */
final class DiagnosticBootState
{
    /**
     * The commands that start although HTTP Guard cannot register: those that say why, and the one an
     * administrator needs to put the correction into effect. Every outbound request and connection is refused there.
     */
    private const COMMANDS = [
        'http-guard:doctor',
        'http-guard:config-check',
        'http-guard:policy-check',
        'http-guard:connection-check',
        'http-guard:legacy-report',
        'cache:flush',
    ];

    /** Whether the guard is registered. Its policy then stays until the process ends. */
    public bool $registered = false;

    public ?string $failureReason = null;

    /** What is wrong and what is expected, without a configured value; empty if the reason code has to do. */
    public string $failureExplanation = '';

    /**
     * Whether the console runs one of these commands, or shows its help. It completes each part of a
     * name between colons, so that "cache:fl" is "cache:flush". If other commands match as well, it runs none.
     *
     * @param array<array-key, mixed> $argv
     */
    public function isDiagnosticInvocation(array $argv): bool
    {
        if (PHP_SAPI !== 'cli' || !array_is_list($argv)) {
            return false;
        }
        foreach ($argv as $argument) {
            if (!is_string($argument)) {
                return false;
            }
        }
        $command = (new ArgvInput($argv))->getFirstArgument();
        if ($command === 'help') {
            $command = (new ArgvInput(array_slice($argv, (int) array_search('help', $argv, true))))->getFirstArgument();
        }
        if ($command === null) {
            return false;
        }
        $pattern = '{^' . implode('[^:]*:', array_map(preg_quote(...), explode(':', $command))) . '[^:]*$}i';
        foreach (self::COMMANDS as $name) {
            if (preg_match($pattern, $name) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The services of the guard keep the policy and the log writers until the process ends. TYPO3 may still load a file
     * that sets one or the other, so a call that needs the registered guard is refused before it creates them.
     */
    public function assertRegistered(): void
    {
        if (!$this->registered) {
            throw $this->failureReason === null
                ? new PolicyException('configuration_invalid', RegistrationMessage::EARLY_CLIENT)
                : new PolicyException($this->failureReason, $this->failureExplanation);
        }
    }

    public function recordAndBlock(string $reason, string $explanation = ''): void
    {
        $this->failureReason      = $reason;
        $this->failureExplanation = $explanation;
        $configuration            = $GLOBALS['TYPO3_CONF_VARS'] ?? [];
        if (!is_array($configuration)) {
            $configuration = [];
        }
        $http = $configuration['HTTP'] ?? [];
        if (!is_array($http)) {
            $http = [];
        }
        $http['handler'] = [
            'nr/http-guard-diagnostic-denial' => static fn (
                callable $next,
            ): callable => static function (RequestInterface $request, array $options) use ($reason, $explanation): PromiseInterface {
                throw new PolicyException($reason, $explanation);
            },
        ];
        $configuration['HTTP']      = $http;
        $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
    }
}
