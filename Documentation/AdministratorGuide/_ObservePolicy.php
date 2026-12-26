<?php

declare(strict_types=1);

// Observation phase: evaluate and log, send denied requests anyway, do not pin.
// Deploy this together with the extension if you do not want to start in enforce mode.
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = [
    'schemaVersion' => 1,
    'mode' => 'observe',
    'logging' => [
        // Log every allowed decision while you take stock; lower this again afterwards.
        'allowedSampleRate' => 1,
        // Staging only: you can compare a hash with a known host name, but not read it.
        // The production policy uses 'hash' with a key.
        'hostMode' => 'plain',
    ],
];
