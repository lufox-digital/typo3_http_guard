.. _admin-configuration:

=====================
Sichere Konfiguration
=====================

Dieses Kapitel empfiehlt für jede sicherheitsrelevante Einstellung von
HTTP Guard einen Wert und begründet ihn. Die Referenz mit allen Typen und
Wertebereichen ist :ref:`configuration-options`. Bereits die
Standardwerte lehnen jedes interne Ziel ab; die Empfehlungen betreffen die
Einstellungen, die die Standardwerte dem Betreiber überlassen.

.. code-block:: php
    :caption: Beispiel einer geprüften Produktionspolicy mit einem Endpunkt

    <?php

    declare(strict_types=1);

    // Beispiel einer geprüften Produktionspolicy. Alle synthetischen Werte ersetzen.
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = [
        'schemaVersion' => 1,
        'mode' => 'enforce',
        // Nie erreichbar, auch nicht über ein Endpunktprofil.
        'deniedCidrs' => ['10.99.0.0/16', 'fd12:3456:789a::/48'],
        'resolver' => [
            // Optional: einen internen Namen fest zuordnen, statt dafür DNS zu vertrauen.
            'staticHosts' => ['erp.internal.example' => ['10.23.4.12']],
        ],
        // Unter 5 scheitern Aufrufe mit allow_redirects true oder ohne 'max'; vorher testen.
        'redirects' => ['max' => 3],
        // Aufrufer dürfen die TLS-Zertifikatsprüfung nicht abschalten.
        'tls' => ['requireVerification' => true],
        'logging' => [
            'allowedSampleRate' => 0.01,
            'hostMode' => 'hash',
            'hostHmacKeyEnv' => 'HTTP_GUARD_LOG_HMAC_KEY',
            'denyRateLimitPerMinute' => 60,
        ],
        'endpoints' => [
            'erp-orders' => [
                'origin' => 'https://erp.internal.example:8443',
                'allowedCidrs' => ['10.23.4.12/32'],
                'methods' => ['GET', 'POST'],
                'redirects' => 'none',
                'purpose' => 'Auftragsabgleich mit dem ERP',
                'owner' => 'Team Integrationsplattform',
                // Eigenes Reviewdatum setzen.
                'reviewAfter' => '2027-01-15',
            ],
        ],
    ];

    // HTTP-Einstellungen von TYPO3, die die geschützten Clients übernehmen.
    $GLOBALS['TYPO3_CONF_VARS']['HTTP']['timeout'] = 30;
    $GLOBALS['TYPO3_CONF_VARS']['HTTP']['connect_timeout'] = 5;
    $GLOBALS['TYPO3_CONF_VARS']['HTTP']['verify'] = true;

.. _admin-configuration-options:

Optionen der Policy
===================

.. list-table:: Empfohlene Werte für sicherheitsrelevante Optionen
    :header-rows: 1
    :widths: 28 22 50

    * - Option
      - Empfehlung
      - Begründung
    * - :literal:`mode`
      - :literal:`enforce`
      - Nur dieser Modus blockiert und bindet Verbindungen an geprüfte
        Adressen. :literal:`observe` und :literal:`disabled` sind
        ungeschützte Zustände.
    * - :literal:`tls.requireVerification`
      - :literal:`true`
      - Verhindert, dass Anwendungscode oder die TYPO3-Einstellung
        :literal:`HTTP.verify` die Zertifikatsprüfung abschaltet.
    * - :literal:`deniedCidrs`
      - Netze, die TYPO3 nie erreichen darf
      - Bleibt wirksam, auch wenn später jemand ein Endpunktprofil für
        eine Adresse in diesen Netzen ergänzt. Typische Einträge sind
        Management-, Datenbank- und Backup-Netze.
    * - :literal:`redirects.max`
      - So niedrig, wie die Integrationen es zulassen, zum Beispiel
        :literal:`3`
      - Jeder Redirect ist eine weitere Anfrage an eine URL, die das
        Ziel bestimmt hat. Unter 5 scheitern Aufrufe, die
        :literal:`allow_redirects` als :literal:`true` oder ohne
        :literal:`max` übergeben, im Modus :literal:`enforce`, zum
        Beispiel in der TYPO3-Extension :literal:`linkvalidator`; sie vor
        dem Senken des Werts testen, siehe
        :ref:`configuration-redirect-tls`.
    * - :literal:`resolver.staticHosts`
      - Für interne Namen gebundener Endpunkte
      - Die Entscheidung hängt dann nicht von einer DNS-Antwort ab. Der
        Eintrag muss gepflegt werden, wenn sich die Adresse ändert.
    * - :literal:`resolver.maxAddresses`,
        :literal:`resolver.maxCnameHops`
      - Standardwerte oder niedriger
      - Niedrigere Werte weisen ungewöhnlich große DNS-Antworten früher
        ab.
    * - :literal:`logging.hostMode`
      - :literal:`hash` mit Schlüssel
      - Hostnamen bleiben vergleichbar, ohne im Klartext gespeichert zu
        werden. Ohne Schlüssel enthalten Ereignisse gar keinen Host.
    * - :literal:`logging.allowedSampleRate`
      - :literal:`0` bis :literal:`0.01` in der Produktion
      - Ablehnungen werden unabhängig von diesem Wert gemeldet, bis zu
        :literal:`logging.denyRateLimitPerMinute` je Prozess. Die
        :ref:`control-center` zählt Entscheidungen mit :literal:`allow`
        unabhängig von diesem Wert.
    * - :literal:`logging.denyRateLimitPerMinute`
      - Standardwert
      - Begrenzt das Logvolumen, nie die Durchsetzung.

.. _admin-configuration-profiles:

Endpunktprofile
===============

Ein Profil ist eine in PHP geschriebene Firewall-Ausnahme und sollte auch
so behandelt werden.

*   **Ein Profil je Integration.** Ein Profil nicht für einen zweiten
    Zweck wiederverwenden; :literal:`purpose` und :literal:`owner` müssen
    genau eine Verantwortung beschreiben.
*   **Engstes Netz.** Für einen einzelnen Server :literal:`/32` oder
    :literal:`/128` verwenden. Das Schema lehnt IPv4-Netze ab, die größer
    als ein :literal:`/24`-Netz sind, und IPv6-Netze, die größer als ein
    :literal:`/64`-Netz sind.
*   **Nur die verwendeten Methoden.** Eine rein lesende Integration
    erhält :literal:`['GET']`.
*   **HTTPS.** Wo das Ziel es unterstützt, einen Origin mit
    :literal:`https://` verwenden, zusammen mit
    :literal:`tls.requireVerification`.
*   **Review und Ablauf.** Für jedes Profil :literal:`reviewAfter`
    setzen, für befristete Integrationen zusätzlich
    :literal:`expiresAt`. Ein abgelaufenes Profil lehnt Anfragen mit
    :literal:`grant_invalid` ab; die Verlängerung rechtzeitig vor diesem
    Datum einplanen. :literal:`http-guard:config-check` endet mit der Option
    :literal:`--fail-on-warning` ab 30 Tage vorher mit Exitcode 5.
*   **Kein Loopback in der Produktion,** außer ein lokaler Dienst ist
    tatsächlich das Ziel. :literal:`allowLoopback` erlaubt nur einzelne
    Adressen (/32 oder /128), nie ein Loopback-Netz.
*   **Profil-IDs sind keine Geheimnisse,** dürfen aber nie aus
    Benutzereingaben stammen. Sie gehören in
    :file:`Configuration/Services.yaml`.

Ein Profil schränkt weder Pfade noch Query-Parameter ein. Bietet das
Zielsystem Funktionen an, die die Integration nicht aufrufen darf, sind
sie am Zielsystem mit dessen eigener Autorisierung einzuschränken.

Für ein Verbindungsprofil (FTP, SSH oder Socket) gelten dieselben Regeln,
abgesehen von den Methoden. Es nennt außerdem, woran der Server zu erkennen
ist: die CA-Datei oder die SSH-Host-Schlüssel. Siehe
:ref:`connections-configuration-fields`.

.. _admin-configuration-typo3:

HTTP-Einstellungen von TYPO3
============================

Geschützte Clients übernehmen :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']`.
Diese Einstellungen gehören zu einer sicheren Konfiguration:

.. list-table:: TYPO3-HTTP-Einstellungen, die für HTTP Guard wichtig sind
    :header-rows: 1
    :widths: 28 22 50

    * - Einstellung
      - Empfehlung
      - Begründung
    * - :literal:`HTTP.timeout`
      - Ein endlicher Wert, zum Beispiel :literal:`30`
      - Der Standardwert von TYPO3 ist :literal:`0` und bedeutet: keine
        Begrenzung. HTTP Guard begrenzt die Dauer und die Größe einer
        HTTP-Antwort nur bei :ref:`Public Fetch <api-public-fetch-limits>`. Ein
        Log-Writer, der über HTTP sendet, braucht einen viel kleineren Wert;
        siehe :ref:`api-nested-requests-send`.
    * - :literal:`HTTP.connect_timeout`
      - Wenige Sekunden
      - Begrenzt die Zeit für Verbindungsversuche zu allen erlaubten
        Adressen.
    * - :literal:`HTTP.verify`
      - :literal:`true` oder der Pfad eines CA-Bundles
      - :literal:`false` schaltet die Zertifikatsprüfung für alle
        Anfragen ab, sofern :literal:`tls.requireVerification` das nicht
        ablehnt.
    * - :literal:`HTTP.proxy`
      - Nicht gesetzt
      - Proxys werden nicht unterstützt; ein Wert führt zu
        :literal:`proxy_unsupported`.
    * - :literal:`HTTP.allowed_hosts`
      - Unabhängig von HTTP Guard
      - HTTP Guard liest diese TYPO3-Einstellung nicht als Freigabe. Ein
        Eintrag dort erlaubt nie den Zugriff auf ein internes Ziel.
    * - :literal:`HTTP.handler`
      - Nur aufrufbare Middlewares
      - Ein nicht aufrufbarer Eintrag stoppt TYPO3 mit
        :literal:`configuration_invalid`. Projekteigene Middlewares
        laufen zwischen den beiden Guard-Middlewares. Jede
        projekteigene Middleware unter einem eigenen Schlüssel in
        :file:`ext_localconf.php` oder in
        :file:`config/system/additional.php` registrieren und später nie
        ein neues Array zuweisen; siehe :ref:`admin-pitfalls-coverage`.

.. _admin-configuration-environment:

Umgebung
========

*   **Keine Proxyvariablen.** :literal:`HTTP_PROXY`,
    :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` und :literal:`NO_PROXY`
    in jeder Groß- und Kleinschreibung aus der Umgebung von PHP-FPM, des
    Webservers und der Kommandozeile entfernen, auch aus
    Container-Images und systemd-Units. Läuft PHP als reines CGI oder mit
    HTTP Guard bis Version 0.1.5 unter PHP-FPM, den Anfrage-Header
    :literal:`Proxy` eines Clients im Webserver entfernen; siehe
    :ref:`admin-pitfalls-network`.
*   **DNS.** Die PHP-Prozesse benötigen eine lesbare
    :file:`/etc/resolv.conf` mit einem bis drei numerischen Nameservern,
    die sie über UDP und TCP auf Port 53 erreichen. Die Datei darf nur
    die Direktiven :literal:`nameserver`, :literal:`search`,
    :literal:`domain`, :literal:`options` und :literal:`sortlist`
    enthalten; bei jeder anderen Direktive endet jede Auflösung mit
    :literal:`resolution_unverified`. Resolver verwenden, die die
    Organisation kontrolliert.
*   **HMAC-Schlüssel.** Den in :literal:`logging.hostHmacKeyEnv`
    benannten Schlüssel als echte Umgebungsvariable jedes PHP-Prozesses
    bereitstellen, der Anfragen sendet. Unter PHP-FPM muss der Pool ihn
    weitergeben, zum Beispiel mit einer Zeile :literal:`env[…]`. Werte,
    die der Webserver mit jeder Anfrage übergibt, werden nicht gelesen;
    siehe :ref:`admin-setup-hmac`. Das Ergebnis prüfen: Ereignisse
    aus Webaufrufen müssen ein Feld :literal:`host` enthalten. Den
    Schlüssel nie in die Policy oder in das Repository schreiben.
*   **Uhrzeit.** :literal:`expiresAt` und :literal:`reviewAfter`
    verwenden die Uhr des Servers. Sie muss synchronisiert sein.
*   **Konfiguration als Code.** Die Policy in der Versionsverwaltung
    führen, jede Änderung von einer zweiten Person prüfen lassen und
    :literal:`http-guard:config-check` in der Pipeline ausführen, bevor
    ein Release live geht. Eine ungültige Policy stoppt TYPO3. Mit
    :literal:`--fail-on-warning` hält der Befehl die Pipeline auch bei einer
    Policy an der falschen Stelle und bei einem Profil an, das nichts senden
    kann.

.. _admin-configuration-avoid:

Einstellungen, die zu vermeiden sind
====================================

.. list-table:: Riskante Einstellungen und ihre Folge
    :header-rows: 1
    :widths: 35 65

    * - Einstellung
      - Folge
    * - :literal:`'mode' => 'disabled'` als schnelle Abhilfe
      - Der gesamte Schutz ist aus, und Anfragen werden nicht mehr
        protokolliert. Stattdessen die Ursache beheben oder die Änderung
        zurückrollen; siehe :ref:`admin-incident`. Der Modus hilft nicht, wenn
        eine ungültige Policy oder eine fremde Klasse anstelle der
        Request-Factory TYPO3 stoppt.
    * - :literal:`'mode' => 'observe'` in der Produktion ohne Enddatum
      - Das System wirkt überwacht, ist aber ungeschützt.
    * - :literal:`'hostMode' => 'plain'`
      - Zielhostnamen stehen in jedem Logziel im Klartext. Bewusst
        entscheiden und dokumentieren.
    * - :literal:`HTTP.verify` mit dem Wert :literal:`false`
      - Jede HTTPS-Verbindung akzeptiert ein beliebiges Zertifikat.
    * - Ein Profil für eine Adresse, die sich viele Dienste teilen
      - Der gebundene Client erreicht jeden Dienst auf dieser Adresse
        und diesem Port, unabhängig vom Pfad.
