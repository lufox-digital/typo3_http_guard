<?php

declare(strict_types=1);

// Jede allgemeine Option mit ihrem Standardwert. Einen Schlüssel wegzulassen hat dieselbe Wirkung.
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
    'schemaVersion' => 1,
    'mode' => 'enforce',
    'deniedCidrs' => [],
    'endpoints' => [],
    'resolver' => [
        'staticHosts' => [],
        'cacheTtlSeconds' => 5,
        'cacheMaxHosts' => 32,
        'maxAddresses' => 64,
        'maxCnameHops' => 8,
    ],
    'redirects' => ['max' => 5],
    'tls' => ['requireVerification' => false],
    'logging' => [
        'allowedSampleRate' => 0,
        'hostMode' => 'hash',
        'hostHmacKeyEnv' => null,
        'denyRateLimitPerMinute' => 60,
    ],
];
