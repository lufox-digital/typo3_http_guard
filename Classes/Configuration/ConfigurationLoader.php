<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Configuration;

use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyException;

/** @internal */
final class ConfigurationLoader
{
    /** An exception names this many problems. The command http-guard:config-check lists all of them. */
    private const NAMED_PROBLEMS = 3;

    private ?GuardConfig $loaded = null;

    /** What load() has read, to notice a later change without checking the whole policy again */
    private mixed $deployed = null;

    public function load(): GuardConfig
    {
        if ($this->loaded instanceof GuardConfig) {
            return $this->loaded;
        }
        $this->deployed = $this->policy();
        $policy         = $this->deployed ?? [];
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

    /** Whether the configuration of TYPO3 still holds the policy that load() returns. */
    public function isCurrent(): bool
    {
        $config = $this->load();

        return $this->policy() === $this->deployed || (new self())->load()->revision === $config->revision;
    }

    /**
     * What is wrong with the deployed policy: one entry for each refused option, with its path and
     * what is expected there, never with a configured value.
     *
     * @return list<string> empty if the policy itself is valid
     */
    public function problems(): array
    {
        $policy = $this->policy() ?? [];

        return is_array($policy) ? GuardConfig::problems($policy) : ['policy must be an array'];
    }

    /** Where the policy comes from: its place in the configuration of TYPO3, or "default" if there is none. */
    public function source(): string
    {
        return $this->policy() === null ? 'default' : 'EXTCONF.nr_http_guard';
    }

    /**
     * Places in the configuration of TYPO3 with options of a policy that nobody reads, because the policy
     * belongs in another section or its key has a typing error.
     *
     * @return list<string>
     */
    public function misplacedPolicies(): array
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? [];
        $places        = [];
        $position      = 0;
        foreach (is_array($configuration) ? $configuration : [] as $section => $settings) {
            ++$position;
            if (!is_array($settings)) {
                continue;
            }
            $place = $this->place($section, $position);
            if ($this->resemblesPolicy($section, $settings)) {
                $places[] = $place;
            }
            $inner = 0;
            foreach ($settings as $key => $value) {
                ++$inner;
                if ([$section, $key] !== ['EXTCONF', 'nr_http_guard'] && $this->resemblesPolicy($key, $value)) {
                    $key      = $this->place($key, $inner);
                    $places[] = $place . (str_starts_with($key, '#') ? $key : '.' . $key);
                }
            }
        }

        return $places;
    }

    private function resemblesPolicy(int|string $key, mixed $value): bool
    {
        $name = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $key));

        return (str_contains($name, 'httpguard') || levenshtein($name, 'nrhttpguard') <= 2)
            && is_array($value)
            && array_intersect_key($value, GuardConfig::fromArray([])->data + ['connections' => []]) !== [];
    }

    /** A key that is more than a plain name could hold a value: its position stands for it, as for the options. */
    private function place(int|string $key, int $position): string
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', (string) $key) === 1 ? (string) $key : '#' . $position;
    }

    /** @param list<string> $problems */
    private function explanation(array $problems): string
    {
        $further = count($problems) - self::NAMED_PROBLEMS;

        return 'The policy of HTTP Guard is invalid: ' . implode('; ', array_slice($problems, 0, self::NAMED_PROBLEMS))
            . ($further > 0 ? sprintf('; further problems: %d, all of them are listed by the command http-guard:config-check', $further) : '')
            . ". The policy is in \$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'], usually in config/system/additional.php.";
    }

    /** The deployed policy, or null if there is none. */
    private function policy(): mixed
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? [];
        $extensions    = is_array($configuration) ? $configuration['EXTCONF'] ?? [] : $configuration;

        return is_array($extensions) ? $extensions['nr_http_guard'] ?? null : $extensions;
    }
}
