<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Configuration;

use Lufox\HttpGuard\GuardConfig;
use Lufox\HttpGuard\PolicyException;

/** @internal */
final class ConfigurationLoader
{
    /** An exception names this many problems. The command http-guard:config-check lists all of them. */
    private const NAMED_PROBLEMS = 3;

    private const KEY = 'lf_http_guard';

    private ?GuardConfig $loaded = null;

    /** What load() has read, to notice a later change without checking the whole policy again */
    private mixed $deployed = null;

    public function load(): GuardConfig
    {
        if ($this->loaded instanceof GuardConfig) {
            return $this->loaded;
        }
        $this->deployed = $this->deployed();
        $policy         = $this->policy();
        $lost           = (new FormerPolicy($this->former()))->missingIn($policy);
        if ($lost !== []) {
            throw new PolicyException('configuration_invalid', $this->warning($lost));
        }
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

        return $this->deployed() === $this->deployed || (new self())->load()->revision === $config->revision;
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
        $lost   = array_map(
            static fn (string $option): string => $option . ' must be the same under EXTCONF.' . self::KEY . ', or no longer under EXTCONF.' . FormerPolicy::KEY,
            (new FormerPolicy($this->former()))->missingIn($policy),
        );
        if (is_array($policy)) {
            return [...$lost, ...GuardConfig::problems($policy)];
        }

        return [...$lost, $policy === null ? 'policy has no value and must be an array' : 'policy must be an array'];
    }

    /** Where the policy comes from: its place in the configuration of TYPO3, or "default" if there is none. */
    public function source(): string
    {
        $extensions = $this->extensions();

        return is_array($extensions) && !array_key_exists(self::KEY, $extensions) ? 'default' : 'EXTCONF.' . self::KEY;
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
                if ([$section, $key] !== ['EXTCONF', self::KEY] && $this->resemblesPolicy($key, $value)) {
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

        return (str_contains($name, 'httpguard') || levenshtein($name, 'lfhttpguard') <= 2)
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
            . ". The policy is in \$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['" . self::KEY . "'], usually in config/system/additional.php.";
    }

    /** @param list<string> $lost options that only the former key holds */
    private function warning(array $lost): string
    {
        return "HTTP Guard does not read a policy under its former name. \$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['" . FormerPolicy::KEY . "'] holds options that ['" . self::KEY
            . "'] lacks or sets differently: " . implode(', ', array_slice($lost, 0, self::NAMED_PROBLEMS)) . (count($lost) > self::NAMED_PROBLEMS ? ' and others' : '')
            . '. Store them under the new key in the file that sets them: config/system/additional.php or the ext_localconf.php of an extension.'
            . ' Remove the former key if the policy under the new key is already complete.';
    }

    /** The deployed policy: empty if there is none, and no array if its key exists without a value. */
    private function policy(): mixed
    {
        $extensions = $this->extensions();
        if (!is_array($extensions)) {
            return $extensions;
        }

        return array_key_exists(self::KEY, $extensions) ? $extensions[self::KEY] : [];
    }

    private function former(): mixed
    {
        $extensions = $this->extensions();

        return is_array($extensions) ? $extensions[FormerPolicy::KEY] ?? null : null;
    }

    /** @return list<mixed> everything that decides about the result of load() */
    private function deployed(): array
    {
        return [$this->policy(), $this->former()];
    }

    private function extensions(): mixed
    {
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? [];

        return is_array($configuration) ? $configuration['EXTCONF'] ?? [] : $configuration;
    }
}
