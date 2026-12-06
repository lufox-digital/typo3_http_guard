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
        // Der Guard löst den Host auf, prüft jede Adresse und verbindet. $socket behalten, solange $sftp genutzt wird.
        $socket = $this->connections->openSocket('erp-archive');
        $sftp   = null;
        try {
            // phpseclib übernimmt den offenen Stream, statt selbst zu verbinden.
            $sftp = new SFTP($socket->stream());
            $sftp->setTimeout(30);
            // Führt den Schlüsselaustausch aus und prüft die Signatur des Servers. Noch wurden keine Zugangsdaten gesendet.
            $hostKey = $sftp->getServerPublicHostKey();
            if (!is_string($hostKey)) {
                throw new RuntimeException('The archive server did not prove its host key.');
            }
            // Schließt den Stream und wirft eine Exception, wenn dieser Schlüssel nicht im Profil gepinnt ist.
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
