.. _configuration:

=============
Konfiguration
=============

HTTP Guard braucht keine Konfiguration, um öffentliche Anfragen zu
schützen: Ohne Eintrag läuft die Extension im Modus :literal:`enforce`
mit den Standardwerten aus :ref:`configuration-options`. Eine Policy ist
nötig, um interne Endpunkte freizugeben, FTP-, SSH- oder Socketverbindungen
festzulegen, die Standardwerte zu verschärfen oder einen anderen Modus zu
wählen.

Die Policy wird ausschließlich in
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']`
konfiguriert. Ein Client behält die Policy, mit der er erzeugt wurde; siehe
:ref:`admin-pitfalls-processes`. Änderungen an :literal:`HTTP.allowed_hosts`
oder an den Hostlisten der Extension nr-vault geben in HTTP Guard keinen
Endpunkt frei.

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

Die meisten Policy-Beispiele in diesem Handbuch sind vollständige Policys: Sie
weisen das ganze Array
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = [...]` zu.
Einige setzen nur einen einzelnen Schlüssel, etwa :ref:`das Beispiel für
Verbindungsprofile <connections-configuration-example>`. Eine spätere
Zuweisung des ganzen Arrays ersetzt eine frühere ohne Fehlermeldung; von zwei
vollständigen Beispielen in einer Datei gilt also nur das letzte. Von einem
Beispiel ausgehen und weitere Schlüssel, zum Beispiel zusätzliche
:literal:`endpoints` oder Einträge in :literal:`resolver.staticHosts`, in
dieses eine Array einfügen. Zeilen, die einen einzelnen Schlüssel setzen, etwa
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']['endpoints']['local-mock']
= [...]`, müssen nach der Zuweisung des ganzen Arrays stehen.

.. warning::
    Eine ungültige Policy führt zur Ablehnung (fail closed). TYPO3 stoppt dann
    beim Start mit :literal:`configuration_invalid`: Webaufrufe und fast alle
    Befehle schlagen fehl, bis die Policy korrigiert ist. Die fünf
    Diagnosebefehle :literal:`http-guard:*` laufen weiterhin, und
    :literal:`cache:flush` leert die Caches noch, endet aber mit Exitcode 1.
    :literal:`http-guard:config-check` in der Deployment-Pipeline ausführen,
    bevor ein Release live geht; siehe :ref:`operations-cli-config-check`.

.. _configuration-recovery:
.. _operations-recovery:

Eine ungültige Policy reparieren
================================

Bei einer ungültigen Policy oder Registrierung enden das Frontend, das Backend
und die meisten Befehle mit einem Fehler. Der Browser zeigt „Oops, an error
occurred!“, die Kommandozeile die Meldung der Exception. Die Diagnosebefehle von
HTTP Guard und :literal:`cache:flush` starten trotzdem, auch unter einem
abgekürzten Namen wie :literal:`http-guard:doc`. Dort wird jede Anfrage der
Clients von TYPO3 und jede Anfrage und Verbindung der Clients von HTTP Guard mit
:literal:`configuration_invalid` abgelehnt.

1.  Die letzte funktionierende :file:`additional.php` wiederherstellen. Die
    Website verwendet sie nach wenigen Sekunden. Prüft OPcache keine
    Zeitstempel der Dateien, PHP-FPM neu laden. Die Caches müssen nicht geleert
    werden. :literal:`cache:flush` leert sie auch mit einer ungültigen Policy,
    endet dann aber mit Exitcode 1 und der Meldung, damit ein Deployment anhält.
2.  Den Fehler auf einem System ohne Besucher suchen. Zuerst die PHP-Syntax
    prüfen: :literal:`php -l config/system/additional.php`.
3.  :literal:`http-guard:config-check` ausführen. Der Eintrag
    :literal:`message` nennt die Ursache und :literal:`problems` jeden Fehler
    der Policy; siehe :ref:`operations-invalid-configuration`.
4.  Die Einträge anhand von :ref:`configuration-options`,
    :ref:`configuration-endpoint-fields` oder
    :ref:`connections-configuration-fields` korrigieren und den Befehl
    wiederholen, bis er mit Exitcode 0 endet. :literal:`endpointCount` und
    :literal:`connectionCount` müssen der Zahl der eigenen Endpunkt- und
    Verbindungsprofile entsprechen, und :literal:`misplacedPolicies` muss leer
    sein.

Ohne Kommandozeile die Meldung im TYPO3-Log lesen und die Datei mit der Policy
ersetzen, zum Beispiel per SFTP oder mit einem neuen Deployment. Das Install
Tool zeigt und ändert die Policy nicht. Es öffnet sich, aber seine Funktionen,
die die Extensions laden, wie das Leeren der Caches, enden mit demselben
Fehler.

Lässt sich die Policy nicht sofort korrigieren, ersetzt eine leere Policy am
Ende von :file:`config/system/additional.php` die ganze Policy. Dann gelten die
Standardwerte, und Anfragen an öffentliche Ziele bleiben möglich und geschützt:

.. code-block:: php
    :caption: Notfall-Policy ohne jede Option

    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = [];
    unset($GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']);

Die zweite Zeile ist nur wichtig, solange das Projekt noch den Schlüssel der
Releases 0.1 und 0.2 enthält, denn TYPO3 startet nicht, wenn dieser Schlüssel
Optionen enthält, die im neuen fehlen; siehe :ref:`rename-lufox-refusal`.

Auch mit der Policy :php:`['mode' => 'disabled']` startet TYPO3, sie schützt
aber nichts. Keine der beiden enthält ein Profil, deshalb scheitert jeder
Client, der an eines gebunden ist, mit :literal:`grant_invalid`. Keine hilft
gegen eine Option, die eine :file:`ext_localconf.php` setzt, denn TYPO3 lädt
diese Datei später, oder wenn die Meldung einen Handler oder eine Klasse einer
anderen Extension nennt, denn diese stoppen TYPO3 in jedem Modus.

.. _configuration-structure:

Aufbau der Policy
=================

.. list-table:: Schlüssel der obersten Ebene von EXTCONF.lf_http_guard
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
    * - :literal:`connections`
      - Benannte Verbindungsprofile für FTP, FTPS, SFTP, SSH, TCP und TLS.
        Versionen bis 0.1.5 lehnen diesen Schlüssel ab.
      - :ref:`connections-configuration`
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
damit ein Tippfehler darin die Policy nicht unbemerkt schwächen kann.

:literal:`http-guard:config-check` nennt in :literal:`policySource`, woher die
Policy stammt: :literal:`EXTCONF.lf_http_guard` oder :literal:`default`, wenn es
diesen Schlüssel nicht gibt. Eine Policy an einer anderen Stelle, zum Beispiel
:literal:`EXTENSIONS.lf_http_guard`, oder unter einem Schlüssel mit Tippfehler
wirkt nicht. Ohne Policy an der richtigen Stelle verwendet HTTP Guard die
Standardpolicy. :literal:`config-check` und :literal:`doctor` nennen die falsche
Stelle in der Warnung :literal:`misplacedPolicies`. Es gibt eine Ausnahme:
Optionen, die nur unter dem früheren Schlüssel :literal:`nr_http_guard` stehen,
stoppen TYPO3; siehe :ref:`rename-lufox-refusal`.

Bis zum Ende des Prozesses gilt die Policy, die feststeht, wenn TYPO3 alle
Dateien :file:`ext_localconf.php` geladen hat. Der Guard behält die Policy schon
früher bei, wenn eine Extension dort einen seiner Services benutzt, zum Beispiel
einen Verbindungsclient. Ändert danach eine andere Datei die Policy, stoppt HTTP
Guard TYPO3 mit :literal:`configuration_invalid`, weil seine Entscheidungen
sonst der Policy vor der Änderung folgen würden. TYPO3 lädt die
Projektkonfiguration vor diesen Dateien; dorthin gehören die Policy und die
Log-Writer für die Entscheidungen des Guards.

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
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = [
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
                // Eigenes Reviewdatum setzen.
                'reviewAfter' => '2027-01-15',
            ],
        ],
    ];

Die statische Auflösung ist optional. Ohne sie wird der kontrollierte
DNS-Resolver verwendet. Jede aufgelöste Adresse muss im erlaubten Netz
liegen. Enthält die Antwort eine verbotene private Adresse, wird die ganze
Antwort abgelehnt, auch wenn daneben eine gültige öffentliche Adresse steht.

Weitere vollständige Beispiele: Eine Policy für den Beobachtungsmodus und
eine gehärtete Policy für den Produktivbetrieb enthalten :ref:`admin-setup`
und :ref:`admin-configuration`. Die passende Service-Konfiguration für den
Client zeigt :ref:`developer-first-integration`.

.. _configuration-schema:

Schema und Validierung
======================

Unbekannte Felder, falsche Typen, ungültige Origins und ungültige CIDRs führen
zu :literal:`configuration_invalid`. Die Meldung nennt die Option und was
erwartet wird; siehe :ref:`operations-invalid-configuration`. Strings wie
:literal:`"5"` oder
:literal:`"true"` werden nicht als Ganzzahl oder boolescher Wert akzeptiert.
:literal:`CONNECT` ist als Endpunktmethode verboten. Profil-IDs bestehen aus
höchstens 64 ASCII-Zeichen: Buchstaben, Ziffern, Punkten, Unterstrichen und
Bindestrichen, beginnend mit einem Buchstaben oder einer Ziffer. Eine ID, die
PHP als ganzzahligen Array-Schlüssel speichert, etwa :literal:`'42'`, wird
ebenfalls abgelehnt; siehe :ref:`configuration-endpoints`.

Die normalisierte Policy und der SHA-256-Hash der mitgelieferten
Adressregeln bestimmen die Revision. Die Normalisierung vereinheitlicht die
Reihenfolge der Abschnitte, Optionen und Profile, die Groß- und
Kleinschreibung und den Standardport eines Origins, die Reihenfolge von
Methoden, CIDRs und statischen Adressen sowie die Groß- und
Kleinschreibung und den abschließenden Punkt eines statischen
Hostnamens. Sie vereinheitlicht nicht die Reihenfolge der Felder innerhalb
eines Endpunktprofils und nicht die Schreibweise der Zeit in
:literal:`expiresAt`: :literal:`2027-04-01T00:00:00Z` und
:literal:`2027-04-01T02:00:00+02:00` bezeichnen denselben Zeitpunkt,
ergeben aber verschiedene Revisionen. Die Policy aller Server aus
derselben Datei erzeugen. Eine Änderung der Regeldatei ergibt eine
andere Revision. Ein bereits laufender Worker behält die alte Revision, bis er
neu gestartet wird.

Die Revision ist ein hexadezimaler Wert mit 64 Zeichen. Sie erscheint als
:literal:`policyRevision` in der erfolgreichen Ausgabe von
:literal:`doctor`, :literal:`config-check`, :literal:`policy-check` und
:literal:`connection-check` sowie in jedem Entscheidungsereignis. So lässt
sich überprüfen, dass alle Server und Worker dieselbe Policy verwenden; siehe
:ref:`admin-auditing-revision`.

.. toctree::
    :maxdepth: 1

    Options
    Endpoints
