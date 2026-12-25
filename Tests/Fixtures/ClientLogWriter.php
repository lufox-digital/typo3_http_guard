<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\NrHttpGuard\Tests\Fixtures;

use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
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

    /** @var list<int|null> the ports of the servers that the records name */
    public static array $ports = [];

    public static int $created = 0;

    /** Whether the writer sends each record to a log server, here to one that the policy refuses. */
    public static bool $sends = false;

    /** Whether it waits for the answer of the log server. */
    public static bool $waits = true;

    /** @var list<PromiseInterface> the requests for which it has not waited */
    public static array $open = [];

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
        self::$ports[]   = $record->getData()['port'];
        $request         = new Request('POST', 'http://127.0.0.1:7002/');
        if (self::$sends && self::$waits) {
            self::$client?->sendRequest($request);
        } elseif (self::$sends && self::$client instanceof GuzzleClientInterface) {
            self::$open[] = self::$client->sendAsync($request);
        }

        return $this;
    }
}
