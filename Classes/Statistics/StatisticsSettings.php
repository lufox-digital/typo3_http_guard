<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

/**
 * Extension settings of the decision statistics. They live in the TYPO3 extension
 * configuration, not in the strictly validated guard policy: an invalid value falls
 * back to its default and never affects a policy decision.
 */
final readonly class StatisticsSettings
{
    /** The longest period the module shows; older hours only add rows. */
    public const DEFAULT_RETENTION_DAYS    = 30;
    public const MIN_RETENTION_DAYS        = 1;
    public const MAX_RETENTION_DAYS        = 730;
    public const DEFAULT_MAX_ROWS_PER_HOUR = 500;
    public const MIN_MAX_ROWS_PER_HOUR     = 50;
    public const MAX_MAX_ROWS_PER_HOUR     = 20000;

    public function __construct(
        public bool $enabled = true,
        public int $retentionDays = self::DEFAULT_RETENTION_DAYS,
        public int $maxRowsPerHour = self::DEFAULT_MAX_ROWS_PER_HOUR,
        public bool $recordDestinations = true,
        public bool $deriveDestinationKey = false,
    ) {}

    public static function fromArray(mixed $raw): self
    {
        $raw = is_array($raw) ? $raw : [];

        return new self(
            self::enabled($raw['statisticsEnabled'] ?? null),
            self::integer(
                $raw['statisticsRetentionDays'] ?? null,
                self::DEFAULT_RETENTION_DAYS,
                self::MIN_RETENTION_DAYS,
                self::MAX_RETENTION_DAYS,
            ),
            self::integer(
                $raw['statisticsMaxRowsPerHour'] ?? null,
                self::DEFAULT_MAX_ROWS_PER_HOUR,
                self::MIN_MAX_ROWS_PER_HOUR,
                self::MAX_MAX_ROWS_PER_HOUR,
            ),
            self::enabled($raw['statisticsRecordDestinations'] ?? null),
            self::requested($raw['statisticsDeriveDestinationKey'] ?? null),
        );
    }

    /** These switches default to on: only an explicit "off" value turns one off. */
    private static function enabled(mixed $value): bool
    {
        return !in_array($value, [false, 0, '0', 'false', 'off', 'no'], true);
    }

    /** This switch defaults to off: only an explicit "on" value turns it on. */
    private static function requested(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }

    private static function integer(mixed $value, int $default, int $min, int $max): int
    {
        if (is_string($value) && preg_match('/^[0-9]{1,9}$/D', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value)) {
            return $default;
        }

        return max($min, min($max, $value));
    }
}
