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
        // Die Profil-ID ist eine Konstante dieses Service. Das Konto stammt aus dem Deployment.
        $this->files = $connections->fileTransfer(
            'erp-files',
            new TransferCredentials((string) getenv('ERP_FILES_USER'), (string) getenv('ERP_FILES_SECRET')),
        );
    }

    /** @return list<string> */
    public function pendingExports(): array
    {
        // Eintragsnamen meldet der Server: wie nicht vertrauenswürdige Eingaben behandeln.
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

        // Scheitert mit size_limit_exceeded, sobald mehr als 10 MiB ankommen.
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
            // Der Transfer war erlaubt, ist aber gescheitert. Die Kategorie ist ein fester Wert ohne Secrets.
            $this->logger->warning('ERP delivery failed', ['category' => $failure->category()]);

            return false;
        }

        // Eine Policy-Ablehnung wird hier nicht gefangen: Sie darf nicht mit einem anderen Client beantwortet werden.
        return true;
    }
}
