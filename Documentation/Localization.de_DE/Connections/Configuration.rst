.. _connections-configuration:

==================
Verbindungsprofile
==================

Ein Verbindungsprofil benennt ein geprüftes Ziel, das kein HTTP spricht:
Protokoll, Host und Port, die Netze, in denen seine Adressen liegen müssen,
und wer dafür verantwortlich ist. Ohne Profil gibt es keine Verbindung.
Profile stehen unter dem Schlüssel :literal:`connections` von
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']`, neben den
Optionen aus :ref:`configuration-options`.

.. confval:: connections
    :name: connections-root
    :type: map<string, array>
    :default: []

    Höchstens 128 benannte Verbindungsprofile. Eine ID hat 1 bis 64
    ASCII-Zeichen: Buchstaben, Ziffern, Punkte, Unterstriche und
    Bindestriche, beginnend mit Buchstabe oder Ziffer. Eine ID wie
    :literal:`2024` wird nicht angenommen, weil PHP einen solchen
    Array-Schlüssel in eine Ganzzahl umwandelt. Eine ID, die auch unter
    :literal:`endpoints` vorkommt, macht die Konfiguration ungültig.

.. _connections-configuration-example:

Beispiel
========

Hosts, Adressen und Host-Schlüssel sind durch die freigegebenen
Produktionswerte zu ersetzen. Eine Profil-ID darf nie aus Benutzereingaben,
Datensätzen, URL-Parametern oder Headern eines Webaufrufs abgeleitet werden. Das
Beispiel weist nur den Schlüssel :literal:`connections` zu. Eine Zuweisung des
ganzen Arrays würde den Modus, die Endpunktprofile, :literal:`deniedCidrs` und
jede weitere anderswo gesetzte Option ersetzen, und das Ergebnis wäre trotzdem
eine gültige Konfiguration. Die Zeilen gehören hinter die Zuweisung des
ganzen Arrays: Eine spätere Zuweisung des ganzen Arrays entfernt die Profile
ohne Fehlermeldung.

.. code-block:: php
    :caption: Projektkonfiguration mit drei gebundenen Verbindungen

    <?php

    declare(strict_types=1);

    // Hosts, Adressen und Host-Schlüssel durch die freigegebenen Produktionswerte ersetzen.
    // Nur der Schlüssel "connections" wird zugewiesen, alle anderen Optionen bleiben unverändert.
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']['connections'] = [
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
            'owner' => 'IT-Sicherheitsbetrieb',
        ],
    ];

.. _connections-configuration-fields:

Felder
======

.. confval:: target
    :name: connections-target
    :type: string
    :default: kein Standardwert; Pflichtfeld

    Schema, Host und optionaler Port, beispielsweise
    :literal:`ftpes://files.erp.internal.example` oder
    :literal:`tls://events.erp.internal.example:6514`. Nichts anderes ist
    zulässig: kein Benutzername, kein Pfad, keine Query, kein Fragment. Das
    Schema ist eines von :literal:`ftp`, :literal:`ftpes`, :literal:`ftps`,
    :literal:`sftp`, :literal:`ssh`, :literal:`tcp` und :literal:`tls`;
    siehe :ref:`connections-schemes`. Der Host ist ein DNS-Name in
    ASCII-Form oder ein IP-Literal; IPv6-Literale benötigen eckige
    Klammern. Standardports sind 21 für :literal:`ftp` und
    :literal:`ftpes`, 990 für :literal:`ftps` und 22 für :literal:`sftp`
    und :literal:`ssh`. :literal:`tcp` und :literal:`tls` haben keinen
    Standardport und brauchen eine ausdrückliche Angabe.

.. confval:: allowedCidrs
    :name: connections-allowedCidrs
    :type: list<string>
    :default: kein Standardwert; Pflichtfeld

    Nicht leere Liste. IPv4-Netze dürfen nicht breiter als /24 sein,
    IPv6-Netze nicht breiter als /64. Eine einzelne Adresse wird als /32
    beziehungsweise /128 angegeben. Jede aufgelöste Adresse des Hosts muss
    zu einem dieser Netze passen, auch bei einem Host mit öffentlichen
    Adressen. Die Sperrliste :literal:`deniedCidrs` und die festen Sperren für
    Metadatenadressen und Adressen für besondere Zwecke haben Vorrang.

.. confval:: allowLoopback
    :name: connections-allowLoopback
    :type: boolean
    :default: false

    Eine Loopback-Adresse erfordert :literal:`true` und einen Eintrag für
    genau diese Adresse: /32 bei IPv4, /128 bei IPv6. Breitere
    Loopback-Netze sind ungültig.

.. confval:: hostPublicKeys
    :name: connections-hostPublicKeys
    :type: list<string>
    :default: []

    Pflicht für :literal:`sftp` und :literal:`ssh`, mit einem bis acht
    Einträgen; für jedes andere Schema verboten. Jeder Eintrag ist ein
    öffentlicher Schlüssel des Servers in OpenSSH-Schreibweise,
    :literal:`<Schlüsseltyp> <base64>`, ohne Kommentar. Zulässige
    Schlüsseltypen sind :literal:`ssh-ed25519`, :literal:`ssh-rsa` mit
    einem Modulus von 2048 bis 16384 Bit sowie
    :literal:`ecdsa-sha2-nistp256`, :literal:`ecdsa-sha2-nistp384` und
    :literal:`ecdsa-sha2-nistp521`. Ein Fingerabdruck, ein Zertifikat oder
    eine known-hosts-Zeile wird nicht angenommen. Öffentliche Schlüssel
    sind keine Geheimnisse. Welchen Schlüssel des Servers die Verbindung
    verwendet, wählt die SSH-Bibliothek, nicht der Guard; daher jeden
    Schlüssel pinnen, den der Server anbietet. Beschaffung und Wechsel
    beschreibt :ref:`connections-ssh-host-keys`.

.. confval:: caFile
    :name: connections-caFile
    :type: string|null
    :default: null

    Nur für :literal:`ftpes`, :literal:`ftps` und :literal:`tls` zulässig.
    Absoluter Pfad (in UTF-8) einer PEM-Datei mit den Zertifikaten der
    Zertifizierungsstellen, für einen Server, dessen Zertifikat eine interne
    CA ausgestellt hat. Die Datei ist kein Pin: Je nachdem, wie PHP und
    libcurl gebaut und konfiguriert sind, können die Zertifizierungsstellen
    des Betriebssystems zusätzlich als vertrauenswürdig gelten. Ohne Angabe
    gelten die Zertifizierungsstellen, die PHP oder libcurl als Standard
    verwendet. Der Pfad wird beim Laden der Konfiguration nicht gelesen; eine
    fehlende oder unlesbare Datei lässt die Verbindung mit
    :literal:`tls_failed` scheitern. Es gibt keine Option, die Zertifikats-
    oder Hostnamenprüfung abschaltet.

.. confval:: dataPorts
    :name: connections-dataPorts
    :type: list<int>|null
    :default: null

    Nur für :literal:`ftp`, :literal:`ftpes` und :literal:`ftps` zulässig.
    Erster und letzter Port, den der Server für die Datenverbindung nennen
    darf, beispielsweise :literal:`[50000, 50100]`. Ohne Angabe werden die
    Ports 1024 bis 65535 angenommen. Einzutragen ist der passive Portbereich
    aus der Konfiguration des FTP-Servers: Je enger er ist, desto weniger
    andere Dienste auf dieser Adresse kann der Server zum Ziel einer
    Übertragung machen. Nur der Modus :literal:`enforce` lehnt einen anderen
    Port ab; der Modus :literal:`observe` meldet ihn, und der Modus
    :literal:`disabled` prüft ihn nicht. Siehe
    :ref:`connections-operations-limits`.

.. confval:: purpose
    :name: connections-purpose
    :type: string
    :default: kein Standardwert; Pflichtfeld

    Zweck der Verbindung als nicht leerer UTF-8-Text mit höchstens 200 Zeichen
    und ohne Steuerzeichen.

.. confval:: owner
    :name: connections-owner
    :type: string
    :default: kein Standardwert; Pflichtfeld

    Verantwortliches Team oder verantwortliche Rolle als nicht leerer
    UTF-8-Text mit höchstens 120 Zeichen und ohne Steuerzeichen. Keine
    Zugangsdaten eintragen.

.. confval:: reviewAfter
    :name: connections-reviewAfter
    :type: string|null
    :default: null

    Kalenderdatum im Format :literal:`YYYY-MM-DD`. Nach diesem Datum meldet
    :literal:`http-guard:connection-check` :literal:`reviewOverdue`, und
    :literal:`http-guard:config-check` und :literal:`http-guard:doctor` führen
    das Profil unter :literal:`overdueConnectionReviews` auf; das Profil
    funktioniert weiter.

.. confval:: expiresAt
    :name: connections-expiresAt
    :type: string|null
    :default: null

    Zeitstempel mit Zeitzone, beispielsweise
    :literal:`2027-04-01T00:00:00Z`. Im Modus :literal:`enforce` wird jede
    neue Operation nach diesem Zeitpunkt mit :literal:`grant_invalid`
    abgelehnt. Eine laufende Übertragung wird nicht unterbrochen. Im Modus
    :literal:`observe` wird ein abgelaufenes Profil als
    :literal:`would_deny` gemeldet und die Verbindung trotzdem geöffnet; im
    Modus :literal:`disabled` hat das Datum keine Wirkung. Um eine
    Verbindung in jedem Modus zu widerrufen, das Profil entfernen; siehe
    :ref:`connections-operations-changes`.
    :literal:`http-guard:config-check` und :literal:`http-guard:doctor` warnen
    30 Tage vorher, siehe :ref:`operations-warnings`.

.. _connections-configuration-validation:

Validierung
===========

Die Konfiguration wird beim Laden als Ganzes geprüft. Ein unbekanntes Feld,
ein falscher Typ, ein nicht unterstütztes Schema, ein fehlender Port bei
:literal:`tcp` oder :literal:`tls`, ein ungültiges Netz, ein fehlender oder
fehlerhafter Host-Schlüssel, eine ID, die PHP in eine Ganzzahl umwandelt, oder
eine ID, die auch ein Endpunktprofil trägt, führt zu
:literal:`configuration_invalid`. Wie bei den HTTP-Optionen wird eine
ungültige Konfiguration nicht durch eine schwächere ersetzt: Schon ein Fehler
in einem Verbindungsprofil stoppt TYPO3 beim Start. Webaufrufe und fast alle
Befehle schlagen fehl, bis er korrigiert ist; siehe
:ref:`configuration-recovery`. :literal:`http-guard:config-check` startet
trotzdem und nennt jeden Fehler mit seinem Feld, zum Beispiel
:literal:`connections.erp-files.allowedCidrs#2`. Den Befehl vor dem Ausrollen
ausführen.

Auch ein gültiges Profil kann nutzlos sein, zum Beispiel weil seine Netze die
Adresse seines Hosts nicht enthalten. :literal:`http-guard:config-check` und
:literal:`http-guard:doctor` nennen ein solches Profil unter
:literal:`ineffectiveConnections`, soweit es allein an der Konfiguration zu
erkennen ist; siehe :ref:`operations-warnings`.

Zugangsdaten gehören nicht in ein Profil. Der Code übergibt sie dem Client
zur Laufzeit; siehe :ref:`connections-usage-credentials`.

Verbindungsprofile gehen in die Policyrevision ein, sobald eines existiert.
Eine Installation ohne Profile behält ihre bisherige Revision. Wie bei
Endpunktprofilen erreicht eine geänderte Konfiguration laufende Worker
erst nach ihrem Neustart; siehe :ref:`operations-changes`.

.. _connections-configuration-resolution:

Namensauflösung
===============

Ein DNS-Name in :literal:`target` wird vom selben kontrollierten Resolver
aufgelöst wie HTTP-Hosts, einschließlich :literal:`resolver.staticHosts`;
siehe :ref:`security-dns`. Ein statischer Eintrag gibt allein nichts frei:
Seine Adressen müssen weiterhin zu :literal:`allowedCidrs` passen. Ein
IP-Literal als Host braucht keine Auflösung und muss ebenfalls zu
:literal:`allowedCidrs` passen.

Bei :literal:`ftpes`, :literal:`ftps` und :literal:`tls` wird das Zertifikat
gegen den Host aus :literal:`target` geprüft. Dort gehört der Name hin, auf
den das Zertifikat ausgestellt ist. Ein IP-Literal funktioniert nur, wenn
das Zertifikat diese Adresse als IP-Adress-Eintrag seiner alternativen
Namen (Subject Alternative Name) nennt (RFC 9525). Ein Hostname muss dort als
DNS-Eintrag stehen. Bei :literal:`tls` prüft der Guard beides selbst, weil PHP
allein auch den Common Name akzeptieren würde und bei einer Adresse einen
gleichlautenden DNS-Namen. Bei :literal:`ftpes` und :literal:`ftps` prüft
libcurl das Zertifikat; es akzeptiert den Common Name weiterhin, wenn das
Zertifikat gar keine alternativen Namen hat.
