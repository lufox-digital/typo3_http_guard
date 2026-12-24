.. _configuration:

=============
Konfiguration
=============

HTTP Guard braucht keine Konfiguration, um öffentliche Anfragen zu
schützen: Ohne Eintrag läuft die Extension im Modus :literal:`enforce`
mit den Standardwerten aus :ref:`configuration-options`. Eine Policy ist
nötig, um interne Endpunkte freizugeben, die Standardwerte zu verschärfen
oder einen anderen Modus zu wählen.

Die Policy wird ausschließlich in
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']`
konfiguriert. Sie wird als unveränderlicher Policy-Snapshot geladen.
Änderungen an :literal:`HTTP.allowed_hosts` oder an den bisherigen
Hostlisten von Vault erzeugen keine Endpunktfreigabe in HTTP Guard.

Die Beispiele gehören in die Projektkonfiguration. TYPO3 liest in einem
Composer-Projekt mit eigenem öffentlichem Verzeichnis
:file:`config/system/additional.php`, sonst, zum Beispiel in einer
klassischen Installation, :file:`typo3conf/system/additional.php`. Die
frühere Datei :file:`typo3conf/AdditionalConfiguration.php` liest TYPO3
nicht mehr, sobald :file:`typo3conf/system/additional.php` existiert. Ob
die Policy geladen wurde, zeigt :literal:`http-guard:config-check`: Der
Befehl gibt den Modus und die Anzahl der Profile aus; siehe
:ref:`operations-cli-config-check`. HTTP Guard stellt keinen
Backend-Editor für Sicherheitsfreigaben bereit.

Jedes Beispiel ist eine vollständige Datei, die mit :literal:`<?php` und
:php:`declare(strict_types=1);` beginnt. Stehen mehrere Beispiele in einer
:file:`additional.php`, dürfen diese beiden Zeilen nur einmal am Anfang der
Datei stehen; aus den weiteren Beispielen nur die Zeilen danach übernehmen.
Ein zweites öffnendes Tag oder eine zweite :php:`declare`-Anweisung ist ein
PHP-Fehler, der jede Seite und jeden Befehl von TYPO3 stoppt, auch die
Diagnosebefehle von HTTP Guard.

Jedes Policy-Beispiel in diesem Handbuch ist eine vollständige Policy:
Es weist das ganze Array
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [...]`
zu. Eine spätere Zuweisung des ganzen Arrays ersetzt eine frühere ohne
Fehlermeldung; von zwei vollständigen Beispielen in einer Datei gilt also
nur das letzte. Von einem Beispiel ausgehen und weitere
Schlüssel, zum Beispiel zusätzliche :literal:`endpoints` oder Einträge
in :literal:`resolver.staticHosts`, in dieses eine Array einfügen.
Zeilen, die einen einzelnen Schlüssel setzen, etwa
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']['endpoints']['local-mock'] = [...]`,
müssen nach der Zuweisung des ganzen Arrays stehen.

.. warning::
    Eine ungültige Policy führt zur Ablehnung (fail closed). TYPO3 stoppt
    dann beim Start mit :literal:`configuration_invalid`: Webanfragen und
    alle Befehle außer den vier Diagnosebefehlen :literal:`http-guard:*`
    schlagen fehl, bis die Policy korrigiert ist.
    :literal:`http-guard:config-check` in der Deployment-Pipeline
    ausführen, bevor ein Release live geht; siehe
    :ref:`operations-cli-config-check`.

.. _configuration-structure:

Aufbau der Policy
=================

.. list-table:: Schlüssel der obersten Ebene von EXTCONF.nr_http_guard
    :header-rows: 1
    :widths: 25 50 25

    * - Schlüssel
      - Zweck
      - Referenz
    * - :literal:`schemaVersion`
      - Version des Policy-Schemas; immer :literal:`1`.
      - :ref:`configuration-mode`
    * - :literal:`mode`
      - :literal:`enforce`, :literal:`observe` oder :literal:`disabled`.
      - :ref:`configuration-mode`
    * - :literal:`deniedCidrs`
      - Zusätzliche Netze, die immer gesperrt sind (Sperrliste).
      - :ref:`configuration-mode`
    * - :literal:`endpoints`
      - Benannte Endpunktprofile für interne Integrationen.
      - :ref:`configuration-endpoints`
    * - :literal:`resolver`
      - Statische Hosteinträge und DNS-Grenzen.
      - :ref:`configuration-resolver`
    * - :literal:`redirects`
      - Obergrenze für Redirect-Schritte.
      - :ref:`configuration-redirect-tls`
    * - :literal:`tls`
      - Ob Aufrufer die TLS-Prüfung abschalten dürfen.
      - :ref:`configuration-redirect-tls`
    * - :literal:`logging`
      - Stichprobe, Ratenbegrenzung und Darstellung des Hosts in
        Entscheidungsereignissen.
      - :ref:`configuration-logging`

Jeder Schlüssel ist optional. Unbekannte Schlüssel werden abgelehnt,
damit ein Tippfehler die Policy nicht unbemerkt schwächen kann.

.. _configuration-example:

Beispiel für einen internen Endpunkt
====================================

Den Beispielhost und die Beispieladresse durch die Werte der freigegebenen
produktiven Integration ersetzen. Das Profil gilt nur für einen Client,
den eine vertrauenswürdige Service-Konfiguration an :literal:`erp-orders`
bindet.

.. code-block:: php
    :caption: Projektkonfiguration für einen gebundenen ERP-Client

    <?php

    declare(strict_types=1);

    // Diesen synthetischen Endpunkt durch den freigegebenen produktiven Origin und seine Adresse ersetzen.
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
        'schemaVersion' => 1,
        'mode' => 'enforce',
        'resolver' => ['staticHosts' => ['erp.internal.example' => ['10.23.4.12']]],
        'tls' => ['requireVerification' => true],
        'endpoints' => [
            'erp-orders' => [
                'origin' => 'https://erp.internal.example:8443',
                'allowedCidrs' => ['10.23.4.12/32'],
                'methods' => ['GET', 'POST'],
                'redirects' => 'none',
                'allowLoopback' => false,
                'purpose' => 'Bestellabgleich mit dem internen ERP',
                'owner' => 'ERP-Team',
                'reviewAfter' => '2027-01-15',
                'expiresAt' => '2027-04-01T00:00:00Z',
            ],
        ],
    ];

Die statische Auflösung ist optional. Ohne sie wird der kontrollierte
DNS-Resolver verwendet. Jede aufgelöste Adresse muss im erlaubten Netz
liegen. Enthält die Antwort eine verbotene private Adresse, wird sie
abgelehnt, auch wenn daneben eine gültige öffentliche Adresse steht.

Weitere vollständige Beispiele: Eine Policy für den Beobachtungsmodus und
eine gehärtete Policy für den Produktivbetrieb enthalten :ref:`admin-setup`
und :ref:`admin-configuration`. Die passende Service-Konfiguration für den
Client zeigt :ref:`developer-first-integration`.

.. _configuration-schema:

Schema und Validierung
======================

Unbekannte Felder, falsche Typen, ungültige Origins und ungültige CIDRs
führen zu :literal:`configuration_invalid`. Strings wie :literal:`"5"`
oder :literal:`"true"` werden nicht als Ganzzahl oder boolescher Wert
akzeptiert.
:literal:`CONNECT` ist als Endpunktmethode verboten. Profil-IDs bestehen
aus höchstens 64 ASCII-Zeichen: Buchstaben, Ziffern, Punkten,
Unterstrichen und Bindestrichen, beginnend mit einem Buchstaben oder
einer Ziffer. Eine ID, die PHP als ganzzahligen Array-Schlüssel
speichert, etwa :literal:`'42'`, wird ebenfalls abgelehnt; siehe
:ref:`configuration-endpoints`.

Die normalisierte Policy und der SHA-256-Hash der mitgelieferten
Adressregeln bestimmen die Revision. Die Normalisierung vereinheitlicht die
Reihenfolge der Abschnitte, Optionen und Profile, die Groß- und
Kleinschreibung und den Standardport eines Origins, die Reihenfolge von
Methoden, CIDRs und statischen Adressen sowie die Groß- und
Kleinschreibung und den abschließenden Punkt eines statischen
Hostnamens. Sie vereinheitlicht nicht die Reihenfolge der Felder innerhalb
eines Profils und nicht die Schreibweise der Zeit in
:literal:`expiresAt`: :literal:`2027-04-01T00:00:00Z` und
:literal:`2027-04-01T02:00:00+02:00` bezeichnen denselben Zeitpunkt,
ergeben aber verschiedene Revisionen. Die Policy aller Server aus
derselben Datei erzeugen. Eine Änderung der Regeldatei ergibt eine
andere Revision. Um eine neue Revision zu verwenden, sind Registry,
Engine und Clients neu zu erzeugen. Clients in bestehenden Workern
verlieren dadurch nicht automatisch ihre Freigabe.

Die Revision ist ein hexadezimaler Wert mit 64 Zeichen. Sie erscheint als
:literal:`policyRevision` in der erfolgreichen Ausgabe von
:literal:`doctor`, :literal:`config-check` und :literal:`policy-check`
sowie in jedem Entscheidungsereignis. So lässt sich überprüfen, dass alle
Server und Worker dieselbe Policy verwenden; siehe
:ref:`admin-auditing-revision`.

.. toctree::
    :maxdepth: 1

    Options
    Endpoints
