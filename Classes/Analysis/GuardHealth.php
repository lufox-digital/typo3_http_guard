<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Analysis;

use Netresearch\NrHttpGuard\Diagnostics\DiagnosticsService;
use Throwable;

/**
 * Reads the guard state from the same diagnostic the "http-guard:doctor" command prints.
 *
 * @phpstan-import-type Health from HealthInterface
 */
final readonly class GuardHealth implements HealthInterface
{
    public function __construct(private DiagnosticsService $diagnostics) {}

    public function report(): array
    {
        try {
            $payload = $this->diagnostics->doctor()->payload;
        } catch (Throwable) {
            return self::interpret([], false);
        }

        return self::interpret($payload);
    }

    /**
     * Reads the facts the module shows from a diagnostic payload. Anything the payload does not
     * state in the expected form counts as not given: the guard is never shown as healthier
     * than the diagnostic says.
     *
     * @param array<array-key,mixed> $payload
     *
     * @return Health
     */
    public static function interpret(array $payload, bool $available = true): array
    {
        $warnings = is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [];
        $proxy    = is_array($payload['proxy'] ?? null) ? $payload['proxy'] : [];
        $reason   = self::text($payload['reasonCode'] ?? null);

        return [
            'available' => $available,
            // The clients of TYPO3 can also leave out valid handlers, or TYPO3 can create no client at all.
            'configurationValid'         => ($payload['registryValid'] ?? null) === true && $reason !== 'configuration_invalid',
            'mode'                       => self::text($payload['mode'] ?? null),
            'policyRevision'             => self::text($payload['policyRevision'] ?? null),
            'protected'                  => ($payload['protected'] ?? null) === true,
            'reasonCode'                 => $reason,
            'tlsVerificationNotRequired' => ($warnings['tlsVerificationPolicyNotRequired'] ?? null) === true,
            'proxyVariables'             => self::texts($proxy['processVariablesPresent'] ?? null),
        ];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** @return list<string> */
    private static function texts(mixed $value): array
    {
        $texts = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_string($item)) {
                $texts[] = $item;
            }
        }

        return $texts;
    }
}
