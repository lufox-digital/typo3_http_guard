<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Statistics;

use Netresearch\HttpGuard\PolicyException;
use Netresearch\HttpGuard\TargetNormalizer;
use Netresearch\NrHttpGuard\Configuration\ConfigurationLoader;
use Throwable;

/**
 * Turns a destination host into the value the statistics may keep.
 *
 * `logging.hostMode = plain` keeps the canonical host. `hash` keeps only an HMAC-SHA256
 * identifier, made with the key named by `logging.hostHmacKeyEnv`; the identifier then equals
 * the one in the decision log. Without that key the decision log keeps no destination, and
 * neither do the statistics, unless the extension setting `statisticsDeriveDestinationKey`
 * asks for a key derived from the TYPO3 encryption key.
 */
final class DestinationIdentifier
{
    public const SOURCE_PLAIN   = 'plain';
    public const SOURCE_ENV     = 'env';
    public const SOURCE_DERIVED = 'derived';
    public const SOURCE_NONE    = 'none';

    /** The policy names a variable with the key, but this process does not have it: PHP-FPM hides variables that its pool does not list. */
    public const SOURCE_KEY_MISSING = 'missing';
    private const DERIVATION        = 'nr_http_guard/statistics/destination-identifier/v1';
    private ?string $source         = null;
    private ?string $key            = null;

    public function __construct(
        private readonly ConfigurationLoader $loader,
        private readonly StatisticsConfiguration $statistics,
    ) {}

    /** One of the SOURCE_* constants; SOURCE_NONE also when the guard configuration is invalid. */
    public function source(): string
    {
        if ($this->source !== null) {
            return $this->source;
        }
        try {
            $logging = $this->loader->load()->data['logging'];
        } catch (Throwable) {
            return self::SOURCE_NONE;
        }
        if ($logging['hostMode'] === 'plain') {
            return $this->source = self::SOURCE_PLAIN;
        }
        $name  = $logging['hostHmacKeyEnv'];
        $value = $name === null ? null : getenv($name, true);
        if (is_string($value) && $value !== '') {
            $this->key = $value;

            return $this->source = self::SOURCE_ENV;
        }
        $none = $name === null ? self::SOURCE_NONE : self::SOURCE_KEY_MISSING;
        if (!$this->statistics->settings()->deriveDestinationKey) {
            return $this->source = $none;
        }
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $system        = is_array($configuration) ? ($configuration['SYS'] ?? null) : null;
        $secret        = is_array($system) ? ($system['encryptionKey'] ?? null) : null;
        if (is_string($secret) && $secret !== '') {
            $this->key = hash_hmac('sha256', self::DERIVATION, $secret, true);

            return $this->source = self::SOURCE_DERIVED;
        }

        return $this->source = $none;
    }

    /**
     * @return array{0:string,1:string} the stored value and its StatisticsEntry::HOST_* mode
     */
    public function identify(?string $host): array
    {
        if ($host === null || $host === '') {
            return ['', StatisticsEntry::HOST_NONE];
        }
        try {
            $canonical = TargetNormalizer::host($host);
        } catch (PolicyException) {
            return ['', StatisticsEntry::HOST_NONE];
        }
        $source = $this->source();
        if ($source === self::SOURCE_PLAIN) {
            return [$canonical, StatisticsEntry::HOST_PLAIN];
        }
        if ($this->key === null) {
            return ['', StatisticsEntry::HOST_NONE];
        }

        return [hash_hmac('sha256', $canonical, $this->key), StatisticsEntry::HOST_HMAC];
    }

    /** @return array{source:string,keyAvailable:bool} */
    public function __debugInfo(): array
    {
        return ['source' => $this->source ?? 'unresolved', 'keyAvailable' => $this->key !== null];
    }
}
