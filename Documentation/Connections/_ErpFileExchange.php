<?php

declare(strict_types=1);

namespace Vendor\SitePackage\Service;

use InvalidArgumentException;
use Netresearch\HttpGuard\ConnectionClientFactoryInterface;
use Netresearch\HttpGuard\FileTransferClientInterface;
use Netresearch\HttpGuard\OutboundConnectionException;
use Netresearch\HttpGuard\TransferCredentials;
use Psr\Log\LoggerInterface;

final readonly class ErpFileExchange
{
    private const FILE_NAME = '/^[A-Za-z0-9_-]{1,64}\.csv$/D';

    private FileTransferClientInterface $files;

    public function __construct(ConnectionClientFactoryInterface $connections, private LoggerInterface $logger)
    {
        // The profile ID is a constant of this service. The account comes from the deployment.
        $this->files = $connections->fileTransfer(
            'erp-files',
            new TransferCredentials((string) getenv('ERP_FILES_USER'), (string) getenv('ERP_FILES_SECRET')),
        );
    }

    /** @return list<string> */
    public function pendingExports(): array
    {
        // Entry names are reported by the server: treat them as untrusted input.
        return array_values(array_filter(
            $this->files->listDirectory('/export'),
            static fn (string $name): bool => preg_match(self::FILE_NAME, $name) === 1,
        ));
    }

    public function fetchExport(string $name): string
    {
        if (preg_match(self::FILE_NAME, $name) !== 1) {
            throw new InvalidArgumentException('Unexpected export file name.');
        }

        // Fails with size_limit_exceeded as soon as more than 10 MiB arrive.
        return $this->files->download('/export/' . $name, 10 * 1024 * 1024);
    }

    public function deliver(string $name, string $csv): bool
    {
        if (preg_match(self::FILE_NAME, $name) !== 1) {
            throw new InvalidArgumentException('Unexpected import file name.');
        }
        try {
            $this->files->upload('/import/' . $name, $csv);
        } catch (OutboundConnectionException $failure) {
            // The transfer was permitted but failed. The category is a fixed value without secrets.
            $this->logger->warning('ERP delivery failed', ['category' => $failure->category()]);

            return false;
        }

        // A policy denial is not caught here: it must not be answered with another client.
        return true;
    }
}
