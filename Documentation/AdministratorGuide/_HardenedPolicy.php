<?php

declare(strict_types=1);

// Example of a reviewed production policy. Replace every synthetic value.
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
    'schemaVersion' => 1,
    'mode' => 'enforce',
    // Never reachable, not even through an endpoint profile.
    'deniedCidrs' => ['10.99.0.0/16', 'fd12:3456:789a::/48'],
    'resolver' => [
        // Optional: pin an internal name instead of trusting DNS for it.
        'staticHosts' => ['erp.internal.example' => ['10.23.4.12']],
    ],
    // Below 5, calls with allow_redirects true or without 'max' fail; test them first.
    'redirects' => ['max' => 3],
    // Callers may not switch off TLS certificate verification.
    'tls' => ['requireVerification' => true],
    'logging' => [
        'allowedSampleRate' => 0.01,
        'hostMode' => 'hash',
        'hostHmacKeyEnv' => 'HTTP_GUARD_LOG_HMAC_KEY',
        'denyRateLimitPerMinute' => 120,
    ],
    'endpoints' => [
        'erp-orders' => [
            'origin' => 'https://erp.internal.example:8443',
            'allowedCidrs' => ['10.23.4.12/32'],
            'methods' => ['GET', 'POST'],
            'redirects' => 'none',
            'purpose' => 'ERP order reconciliation',
            'owner' => 'Integration platform team',
            'reviewAfter' => '2027-01-15',
            'expiresAt' => '2027-04-01T00:00:00Z',
        ],
    ],
];

// TYPO3 HTTP settings that the guarded clients inherit.
$GLOBALS['TYPO3_CONF_VARS']['HTTP']['timeout'] = 30;
$GLOBALS['TYPO3_CONF_VARS']['HTTP']['connect_timeout'] = 5;
$GLOBALS['TYPO3_CONF_VARS']['HTTP']['verify'] = true;
