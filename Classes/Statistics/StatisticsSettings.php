<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

/**
 * Extension settings of the decision statistics. They live in the TYPO3 extension
 * configuration, not in the strictly validated guard policy: an invalid number falls back
 * to its default, an unclear switch counts as off, and neither affects a policy decision.
 *
 * @internal
 */
final readonly class StatisticsSettings
{
    /** Recording is a decision of the operator: an installation or an update stores nothing by itself. */
    public const DEFAULT_ENABLED = false;

    /** The longest period the module shows; older hours only add rows. */
    public const DEFAULT_RETENTION_DAYS    = 30;
    public const MIN_RETENTION_DAYS        = 1;
    public const MAX_RETENTION_DAYS        = 730;
    public const DEFAULT_MAX_ROWS_PER_HOUR = 500;
    public const MIN_MAX_ROWS_PER_HOUR     = 50;
    public const MAX_MAX_ROWS_PER_HOUR     = 20000;

    public function __construct(
        public bool $enabled = self::DEFAULT_ENABLED,
        public int $retentionDays = self::DEFAULT_RETENTION_DAYS,
        public int $maxRowsPerHour = self::DEFAULT_MAX_ROWS_PER_HOUR,
        public bool $recordDestinations = true,
        public bool $deriveDestinationKey = false,
    ) {}

    public static function fromArray(mixed $raw): self
    {
        $raw = is_array($raw) ? $raw : [];

        return new self(
            self::switched($raw['statisticsEnabled'] ?? null, self::DEFAULT_ENABLED),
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
            self::switched($raw['statisticsRecordDestinations'] ?? null, true),
            self::switched($raw['statisticsDeriveDestinationKey'] ?? null, false),
        );
    }

    /**
     * Only a missing value has a default. Of all others, "1", "true", "on" and "yes" switch on,
     * in any case; everything else, a typing error included, records less instead of more.
     */
    private static function switched(mixed $value, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }

        return in_array(is_string($value) ? strtolower(trim($value)) : $value, [true, 1, '1', 'true', 'on', 'yes'], true);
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
