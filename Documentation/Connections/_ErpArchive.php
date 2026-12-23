<?php

declare(strict_types=1);

namespace Vendor\SitePackage\Service;

use InvalidArgumentException;
use Netresearch\HttpGuard\ConnectionClientFactoryInterface;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use RuntimeException;

final readonly class ErpArchive
{
    public function __construct(private ConnectionClientFactoryInterface $connections) {}

    public function store(string $name, string $pdf): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}\.pdf$/D', $name) !== 1) {
            throw new InvalidArgumentException('Unexpected archive file name.');
        }
        $sftp = null;
        // The guard resolves the host, checks every address, connects and runs the callback.
        // It returns a socket only if the key from the callback is pinned in the profile.
        // Keep $socket while $sftp is in use.
        $socket = $this->connections->openSshSocket(
            'erp-archive',
            static function ($stream) use (&$sftp): string|false {
                // phpseclib adopts the open stream instead of connecting by itself.
                $sftp = new SFTP($stream);
                $sftp->setTimeout(30);

                // Runs the key exchange and verifies the server's signature. No credentials are sent.
                return $sftp->getServerPublicHostKey();
            },
        );
        try {
            if (!$sftp instanceof SFTP) {
                throw new RuntimeException('The archive connection was not set up.');
            }
            $key = PublicKeyLoader::load((string) file_get_contents((string) getenv('ERP_ARCHIVE_KEY_FILE')));
            if (!$sftp->login((string) getenv('ERP_ARCHIVE_USER'), $key)) {
                throw new RuntimeException('The archive server refused the login.');
            }
            if (!$sftp->put('/incoming/' . $name, $pdf)) {
                throw new RuntimeException('The archive upload failed.');
            }
        } finally {
            $sftp?->disconnect();
            $socket->close();
        }
    }
}
