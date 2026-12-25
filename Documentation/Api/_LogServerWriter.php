<?php

declare(strict_types=1);

namespace Vendor\SitePackage\Log;

use GuzzleHttp\Psr7\Request;
use Netresearch\HttpGuard\EndpointClientFactoryInterface;
use Psr\Http\Client\ClientInterface;
use Throwable;
use TYPO3\CMS\Core\Log\LogRecord;
use TYPO3\CMS\Core\Log\Writer\AbstractWriter;
use TYPO3\CMS\Core\Log\Writer\WriterInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class LogServerWriter extends AbstractWriter
{
    private ?ClientInterface $client = null;

    public function writeLog(LogRecord $record): WriterInterface
    {
        try {
            $this->client ??= GeneralUtility::makeInstance(
                EndpointClientFactoryInterface::class,
            )->forEndpoint('log-server');
            $this->client->sendRequest(new Request(
                'POST',
                'https://logs.internal.example/entries',
                [],
                (string) $record,
            ));
        } catch (Throwable) {
            // TYPO3 is still booting, the profile is missing or has expired,
            // or the log server cannot be reached.
        }

        return $this;
    }
}
