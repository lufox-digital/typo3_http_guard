<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

/**
 * Reads the statistics settings from the extension configuration on first use.
 *
 * It reads the array instead of calling ExtensionConfiguration::get(): when an extension has no
 * stored settings, for example right after its installation, that method writes the settings of all
 * extensions to config/system/settings.php. An outbound request must not do that.
 *
 * @internal
 */
final class StatisticsConfiguration
{
    public const EXTENSION_KEY = 'nr_http_guard';

    private ?StatisticsSettings $settings = null;

    /** Fixed settings for callers that do not read the TYPO3 configuration. */
    public static function fixed(StatisticsSettings $settings): self
    {
        $instance           = new self();
        $instance->settings = $settings;

        return $instance;
    }

    public function settings(): StatisticsSettings
    {
        if (!$this->settings instanceof StatisticsSettings) {
            $configuration  = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
            $extensions     = is_array($configuration) ? ($configuration['EXTENSIONS'] ?? null) : null;
            $this->settings = StatisticsSettings::fromArray(
                is_array($extensions) ? ($extensions[self::EXTENSION_KEY] ?? null) : null,
            );
        }

        return $this->settings;
    }
}
