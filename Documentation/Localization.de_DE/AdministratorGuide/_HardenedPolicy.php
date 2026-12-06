<?php

declare(strict_types=1);

// Beispiel einer geprüften Produktionspolicy. Alle synthetischen Werte ersetzen.
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
    'schemaVersion' => 1,
    'mode' => 'enforce',
    // Nie erreichbar, auch nicht über ein Endpunktprofil.
    'deniedCidrs' => ['10.99.0.0/16', 'fd12:3456:789a::/48'],
    'resolver' => [
        // Optional: einen internen Namen fest zuordnen, statt dafür DNS zu vertrauen.
        'staticHosts' => ['erp.internal.example' => ['10.23.4.12']],
    ],
    'redirects' => ['max' => 3],
    // Aufrufer dürfen die TLS-Zertifikatsprüfung nicht abschalten.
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
            'purpose' => 'Auftragsabgleich mit dem ERP',
            'owner' => 'Team Integrationsplattform',
            'reviewAfter' => '2027-01-15',
            'expiresAt' => '2027-04-01T00:00:00Z',
        ],
    ],
];

// HTTP-Einstellungen von TYPO3, die die geschützten Clients übernehmen.
$GLOBALS['TYPO3_CONF_VARS']['HTTP']['timeout'] = 30;
$GLOBALS['TYPO3_CONF_VARS']['HTTP']['connect_timeout'] = 5;
$GLOBALS['TYPO3_CONF_VARS']['HTTP']['verify'] = true;
