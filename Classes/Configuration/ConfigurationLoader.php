<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Configuration;

use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyException;

final class ConfigurationLoader
{
    /** An exception names this many problems. The command http-guard:config-check lists all of them. */
    private const NAMED_PROBLEMS = 3;

    private ?GuardConfig $loaded = null;

    public function load(): GuardConfig
    {
        if ($this->loaded instanceof GuardConfig) {
            return $this->loaded;
        }
        $policy = $this->policy();
        if (is_array($policy)) {
            try {
                return $this->loaded = GuardConfig::fromArray($policy);
            } catch (PolicyException $exception) {
                if (GuardConfig::problems($policy) === []) {
                    // The policy is valid. Something else is wrong, and the exception already names it.
                    throw $exception;
                }
            }
        }

        throw new PolicyException('configuration_invalid', $this->explanation($this->problems()));
    }

    /**
     * What is wrong with the deployed policy: one entry for each refused option, with its path and
     * what is expected there, never with a configured value.
     *
     * @return list<string> empty if the policy itself is valid
     */
    public function problems(): array
    {
        $policy = $this->policy();

        return is_array($policy) ? GuardConfig::problems($policy) : ['policy must be an array'];
    }

    /** @param list<string> $problems */
    private function explanation(array $problems): string
    {
        $further = count($problems) - self::NAMED_PROBLEMS;

        return 'The policy of HTTP Guard is invalid: ' . implode('; ', array_slice($problems, 0, self::NAMED_PROBLEMS))
            . ($further > 0 ? sprintf('; further problems: %d, all of them are listed by the command http-guard:config-check', $further) : '')
            . ". The policy is in \$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'], usually in config/system/additional.php.";
    }

    private function policy(): mixed
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? [];
        $extensions    = is_array($configuration) ? $configuration['EXTCONF'] ?? [] : $configuration;

        return is_array($extensions) ? $extensions['nr_http_guard'] ?? [] : $extensions;
    }
}
