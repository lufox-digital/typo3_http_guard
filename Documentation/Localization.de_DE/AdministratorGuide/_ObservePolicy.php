<?php

declare(strict_types=1);

// Beobachtungsphase: bewerten und protokollieren, aber weder blockieren noch binden.
// Zusammen mit der Extension ausrollen, wenn der Start nicht im Modus enforce erfolgen soll.
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
    'schemaVersion' => 1,
    'mode' => 'observe',
    'logging' => [
        // Während der Bestandsaufnahme jede erlaubte Entscheidung protokollieren; danach wieder senken.
        'allowedSampleRate' => 1,
        // Hosts mit einem Schlüssel aus der Prozessumgebung pseudonymisieren.
        'hostMode' => 'hash',
        'hostHmacKeyEnv' => 'HTTP_GUARD_LOG_HMAC_KEY',
    ],
];
