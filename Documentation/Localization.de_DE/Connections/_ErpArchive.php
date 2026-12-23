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
        // Der Guard löst den Host auf, prüft jede Adresse, verbindet und ruft den Callback auf.
        // Einen Socket liefert er nur, wenn der Schlüssel aus dem Callback im Profil gepinnt ist.
        // $socket behalten, solange $sftp genutzt wird.
        $socket = $this->connections->openSshSocket(
            'erp-archive',
            static function ($stream) use (&$sftp): string|false {
                // phpseclib übernimmt den offenen Stream, statt selbst zu verbinden.
                $sftp = new SFTP($stream);
                $sftp->setTimeout(30);

                // Führt den Schlüsselaustausch aus und prüft die Signatur des Servers. Zugangsdaten werden nicht gesendet.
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
