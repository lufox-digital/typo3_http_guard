<?php

declare(strict_types=1);

// Every general option with its default value. Omitting a key has the same effect.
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
