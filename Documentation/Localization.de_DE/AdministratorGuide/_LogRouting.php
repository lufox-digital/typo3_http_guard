<?php

declare(strict_types=1);

use Psr\Log\LogLevel;
use TYPO3\CMS\Core\Log\Writer\FileWriter;

// Alle Entscheidungsereignisse von HTTP Guard nach var/log/typo3_http_guard_<hash>.log schreiben.
// INFO erfasst auch die Stichprobe der "allow"-Ereignisse; Ablehnungen haben die Stufe WARNING.
// Diese Komponentenkonfiguration ersetzt für diesen Kanal die globalen Writer.
$GLOBALS['TYPO3_CONF_VARS']['LOG']['Netresearch']['HttpGuard']['writerConfiguration'] = [
    LogLevel::INFO => [
        FileWriter::class => ['logFileInfix' => 'http_guard'],
    ],
];
