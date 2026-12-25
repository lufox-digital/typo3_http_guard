<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Lufox\LfHttpGuard\Configuration;

use Lufox\HttpGuard\GuardConfig;
use Lufox\HttpGuard\PolicyException;

/**
 * A policy under the key that the releases 0.1.x of the extension read. Nobody reads it there any more: a rule of the
 * project that stands only there would be lost, and nobody would notice.
 *
 * @internal
 */
final readonly class FormerPolicy
{
    public const KEY = 'nr_http_guard';

    private const EVERYTHING = 'the whole policy';

    public function __construct(private mixed $policy) {}

    /**
     * What the policy under the present key lacks or sets differently: the path of each option, never its value.
     * The order of a list does not count, and neither does an option that repeats its default.
     *
     * @return list<string>
     */
    public function missingIn(mixed $present): array
    {
        if (!is_array($this->policy)) {
            return $this->policy === null ? [] : [self::EVERYTHING];
        }
        $present = is_array($present) ? $present : [];
        $options = $this->differences($this->policy, $present, $this->withDefaults($present));

        return $present === [] && $options !== [] ? [self::EVERYTHING] : $options;
    }

    /**
     * @param array<array-key,mixed> $former
     * @param array<array-key,mixed> $present
     * @param array<array-key,mixed> $defaults
     *
     * @return list<string>
     */
    private function differences(array $former, array $present, array $defaults, string $path = ''): array
    {
        $options  = [];
        $position = 0;
        foreach ($former as $key => $value) {
            $option  = $this->option($path, $key, ++$position);
            $default = $defaults[$key] ?? null;
            $other   = $present[$key] ?? $default;
            if (!is_array($value) || !is_array($other)) {
                $complete = $value === $other;
            } elseif (array_is_list($value)) {
                $complete = array_filter($value, static fn (mixed $entry): bool => !in_array($entry, $other, true)) === [];
            } else {
                $options  = [...$options, ...$this->differences($value, $other, is_array($default) ? $default : [], $option)];
                $complete = true;
            }
            if (!$complete) {
                $options[] = $option;
            }
        }

        return $options;
    }

    /**
     * The path of an option as GuardConfig names it: a key that is more than a plain name could hold a value, so its position stands for it.
     */
    private function option(string $path, int|string $key, int $position): string
    {
        $name = in_array($path, ['endpoints', 'connections'], true) ? GuardConfig::PROFILE_ID : '/^[A-Za-z][A-Za-z0-9_-]{0,29}$/D';
        if (is_int($key) || preg_match($name, $key) !== 1) {
            return ($path === '' ? 'policy' : $path) . '#' . $position;
        }

        return $path === '' ? $key : $path . '.' . $key;
    }

    /**
     * @param array<array-key,mixed> $policy
     *
     * @return array<string,mixed> the policy with all defaults; those of the empty policy if it is invalid
     */
    private function withDefaults(array $policy): array
    {
        foreach ([$policy, []] as $candidate) {
            try {
                $config = GuardConfig::fromArray($candidate);

                return $config->data + ['connections' => $config->connections];
            } catch (PolicyException) {
                continue;
            }
        }

        return [];
    }
}
