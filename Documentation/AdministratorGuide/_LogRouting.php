<?php

declare(strict_types=1);

// Write all HTTP Guard decision events to typo3_http_guard_<hash>.log in TYPO3's log
// directory: var/log/ in a Composer project, typo3temp/var/log/ in a classic installation.
// INFO also captures sampled "allow" events; denials are logged as WARNING.
// This component configuration replaces the global writers for this channel.
// The class names are fully qualified, so the lines can be appended to a file with its own use lines.
$GLOBALS['TYPO3_CONF_VARS']['LOG']['Netresearch']['HttpGuard']['writerConfiguration'] = [
    \Psr\Log\LogLevel::INFO => [
        \TYPO3\CMS\Core\Log\Writer\FileWriter::class => ['logFileInfix' => 'http_guard'],
    ],
];
