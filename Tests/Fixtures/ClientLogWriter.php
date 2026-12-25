<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use Psr\Http\Client\ClientInterface;
use TYPO3\CMS\Core\Log\LogRecord;
use TYPO3\CMS\Core\Log\Writer\AbstractWriter;
use TYPO3\CMS\Core\Log\Writer\WriterInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** A log writer that takes the HTTP client of the container when it is created, as for a central log system. */
final class ClientLogWriter extends AbstractWriter
{
    /** @var list<string> */
    public static array $reasons = [];

    public static int $created = 0;

    public static ?ClientInterface $client = null;

    /** @param array<string,mixed> $options */
    public function __construct(array $options = [])
    {
        parent::__construct($options);
        ++self::$created;
        self::$client = GeneralUtility::makeInstance(ClientInterface::class);
    }

    public function writeLog(LogRecord $record): WriterInterface
    {
        self::$reasons[] = $record->getData()['reasonCode'];

        return $this;
    }
}
