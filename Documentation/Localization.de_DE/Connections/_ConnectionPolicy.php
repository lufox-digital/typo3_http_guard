<?php

declare(strict_types=1);

// Synthetische Hosts, Adressen und Hostkey durch die freigegebenen Produktionswerte ersetzen.
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
    'schemaVersion' => 1,
    'mode' => 'enforce',
    'connections' => [
        'erp-files' => [
            'target' => 'ftpes://files.erp.internal.example',
            'allowedCidrs' => ['10.23.5.12/32'],
            'purpose' => 'Nächtlicher CSV-Austausch mit dem ERP-Dateiserver',
            'owner' => 'ERP-Team',
            'reviewAfter' => '2027-01-15',
            'expiresAt' => '2027-04-01T00:00:00Z',
        ],
        'erp-archive' => [
            'target' => 'sftp://archive.erp.internal.example:22',
            'allowedCidrs' => ['10.23.5.20/32'],
            // Öffentlicher Schlüssel des Servers, über einen zweiten Kanal geprüft. Kein Geheimnis.
            'hostPublicKeys' => [
                'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAICOKJoX7XsR+YEJ2UNZ/RzyWnJZmAuw3kcGccmcUEvuo',
            ],
            'purpose' => 'Upload ins Rechnungsarchiv',
            'owner' => 'ERP-Team',
            'reviewAfter' => '2027-01-15',
        ],
        'erp-events' => [
            'target' => 'tls://events.erp.internal.example:6514',
            'allowedCidrs' => ['10.23.5.30/32'],
            'caFile' => '/etc/ssl/erp/internal-ca.pem',
            'purpose' => 'Zustellung von Audit-Ereignissen an den ERP-Logempfänger',
            'owner' => 'ERP-Team',
        ],
    ],
];
