<?php

declare(strict_types=1);

// Only while you analyze denials: add the call stack to every denial.
// It contains files, lines, classes and functions, but no arguments.
$GLOBALS['TYPO3_CONF_VARS']['LOG']['Netresearch']['HttpGuard']['processorConfiguration'] = [
    \Psr\Log\LogLevel::WARNING => [
        \TYPO3\CMS\Core\Log\Processor\IntrospectionProcessor::class => ['appendFullBackTrace' => true],
    ],
];
