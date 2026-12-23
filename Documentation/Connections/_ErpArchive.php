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
        // The guard resolves the host, checks every address and connects. Keep $socket while $sftp is in use.
        $socket = $this->connections->openSocket('erp-archive');
        $sftp   = null;
        try {
            // phpseclib adopts the open stream instead of connecting by itself.
            $sftp = new SFTP($socket->stream());
            $sftp->setTimeout(30);
            // Runs the key exchange and verifies the server's signature. No credentials are sent yet.
            $hostKey = $sftp->getServerPublicHostKey();
            if (!is_string($hostKey)) {
                throw new RuntimeException('The archive server did not prove its host key.');
            }
            // Closes the stream and throws unless this key is pinned in the profile.
            $socket->assertHostKey($hostKey);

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
