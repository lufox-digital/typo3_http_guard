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
 * A policy under the key that the releases 0.1.x and 0.2.x of the extension read. Nobody reads it there any more: a rule
 * of the project that stands only there would be lost, and nobody would notice.
 *
 * @internal
 */
final readonly class FormerPolicy
{
    public const KEY = 'nr_http_guard';

    private const EVERYTHING = 'the whole policy';

    private const STATIC_HOSTS = 'resolver.staticHosts';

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
                $complete = $this->contains($other, $value) && ($this->mayBeLonger($path, $former) || $this->contains($value, $other));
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
     * @param array<array-key,mixed> $list
     * @param array<array-key,mixed> $entries
     */
    private function contains(array $list, array $entries): bool
    {
        return array_filter($entries, static fn (mixed $entry): bool => !in_array($entry, $list, true)) === [];
    }

    /**
     * Whether the present list may have more entries than the former one. In most lists a further entry permits more, and
     * the project may have removed it in a file that still knows only the former key. More denied networks are stricter,
     * though, and an ext_localconf.php may add only its own part to a profile, which is all that the former key still
     * holds once the policy itself has moved.
     *
     * @param array<array-key,mixed> $section the options beside the list, under the former key
     */
    private function mayBeLonger(string $path, array $section): bool
    {
        return $path === '' || $path !== self::STATIC_HOSTS && !isset($section['origin']) && !isset($section['target']);
    }

    /**
     * The path of an option as GuardConfig names it: a static host and a key that is more than a plain name could hold a value, so the position stands for it.
     */
    private function option(string $path, int|string $key, int $position): string
    {
        $name = in_array($path, ['endpoints', 'connections'], true) ? GuardConfig::PROFILE_ID : '/^[A-Za-z][A-Za-z0-9_-]{0,29}$/D';
        if (is_int($key) || $path === self::STATIC_HOSTS || preg_match($name, $key) !== 1) {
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
