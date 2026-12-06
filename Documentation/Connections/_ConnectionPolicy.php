<?php

declare(strict_types=1);

// Replace the synthetic hosts, addresses and host key with the approved production values.
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
    'schemaVersion' => 1,
    'mode' => 'enforce',
    'connections' => [
        'erp-files' => [
            'target' => 'ftpes://files.erp.internal.example',
            'allowedCidrs' => ['10.23.5.12/32'],
            'purpose' => 'Nightly CSV exchange with the ERP file server',
            'owner' => 'ERP team',
            'reviewAfter' => '2027-01-15',
            'expiresAt' => '2027-04-01T00:00:00Z',
        ],
        'erp-archive' => [
            'target' => 'sftp://archive.erp.internal.example:22',
            'allowedCidrs' => ['10.23.5.20/32'],
            // Public key of the server, verified through a second channel. Not a secret.
            'hostPublicKeys' => [
                'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAICOKJoX7XsR+YEJ2UNZ/RzyWnJZmAuw3kcGccmcUEvuo',
            ],
            'purpose' => 'Invoice archive upload',
            'owner' => 'ERP team',
            'reviewAfter' => '2027-01-15',
        ],
        'erp-events' => [
            'target' => 'tls://events.erp.internal.example:6514',
            'allowedCidrs' => ['10.23.5.30/32'],
            'caFile' => '/etc/ssl/erp/internal-ca.pem',
            'purpose' => 'Audit event delivery to the ERP log receiver',
            'owner' => 'ERP team',
        ],
    ],
];
