.. _compatibility:

=====================
Kompatibilitätsmatrix
=====================

HTTP Guard läuft mit TYPO3 13.4 ab 13.4.12 und mit TYPO3 14 ab 14.3.0, mit PHP
8.2 oder neuer und mit Guzzle 7 oder Guzzle 8. Versionen bis 0.1.4 benötigen
TYPO3 13.4.36 oder 14.3.8; siehe :ref:`compatibility-releases`. Eine
klassische Installation ohne Composer benötigt mindestens TYPO3 13.4.34 oder
14.3.6. Diese Seite nennt die deklarierten Versionsbedingungen, die Prüfungen
der Extension zur Laufzeit und die Kombinationen, für die die Continuous
Integration des Projekts konfiguriert ist. Die Bedingungen stammen aus
:file:`composer.json` und :file:`ext_emconf.php`, die Testkombinationen aus
den Workflow-Dateien unter :file:`.github/workflows/`.

.. _compatibility-releases:

TYPO3-Bereich nach Version
==========================

Mit der Version 0.1.5 wurde der unterstützte TYPO3-Bereich größer.

.. list-table:: TYPO3-Bereich nach Version
    :header-rows: 1
    :widths: 28 36 36

    * - Ort
      - Versionen 0.1.0 bis 0.1.4
      - Ab Version 0.1.5
    * - :literal:`typo3/cms-core` in :file:`composer.json`
      - :literal:`^13.4.36 || ^14.3.8`
      - :literal:`^13.4.12 || ^14.3`
    * - TYPO3 in :file:`ext_emconf.php`
      - :literal:`13.4.36-14.3.99`
      - :literal:`13.4.12-14.3.99`
    * - Zur Laufzeit akzeptierte TYPO3-Version
      - Ab 13.4.36 bis ausschließlich 14.0.0 oder ab 14.3.8 bis
        ausschließlich 15.0.0.
      - Ab 13.4.12 bis ausschließlich 14.0.0 oder ab 14.3.0 bis
        ausschließlich 15.0.0.

Unter TYPO3 13.4.12 bis 13.4.35 und 14.3.0 bis 14.3.7 ist 0.1.5 die
älteste installierbare Version. Die Versionen 0.1.0 und 0.1.1 begrenzen
außerdem :literal:`symfony/console` auf :literal:`^7.4`. Der übrige Teil
dieser Seite beschreibt den aktuellen Quellstand.

.. _compatibility-constraints:

Deklarierte Versionsbedingungen
===============================

.. list-table:: Composer-Anforderungen von netresearch/nr-http-guard
    :header-rows: 1
    :widths: 30 30 40

    * - Komponente
      - Bedingung
      - Hinweis
    * - PHP
      - :literal:`^8.2`
      - Die gewählte TYPO3-Version kann eine neuere PHP-Version verlangen.
    * - :literal:`typo3/cms-core`
      - :literal:`^13.4.12 || ^14.3`
      - 13.4.12 ist das erste 13.4-Release, dessen
        :php:`RequestFactory::request()` das Argument
        :literal:`$context` annimmt.
    * - :literal:`guzzlehttp/guzzle`
      - :literal:`^7.15.2 || ^8.5.5`
      - Die passenden Hauptversionen von Promises und PSR-7 sind
        erforderlich. TYPO3 selbst erlaubt Guzzle 8 erst ab 13.4.35 und
        14.3.7; mit älteren Releases installiert Composer Guzzle 7. Guzzle
        8.0.0 bis 8.5.4 ist ausgeschlossen; siehe :ref:`compatibility-guzzle`.
    * - :literal:`guzzlehttp/promises`
      - :literal:`^2.5.1 || ^3.0.2`
      - Hauptversion 2 gehört zu Guzzle 7, Hauptversion 3 zu Guzzle 8.
    * - :literal:`guzzlehttp/psr7`
      - :literal:`^2.13 || ^3.1`
      - Hauptversion 2 gehört zu Guzzle 7, Hauptversion 3 zu Guzzle 8.
    * - :literal:`psr/http-client`
      - :literal:`^1.0`
      - PSR-18-Interfaces der gebundenen Clients.
    * - :literal:`psr/http-message`
      - :literal:`^1.1 || ^2.0`
      - PSR-7-Interfaces. Guzzle 8 benötigt Hauptversion 2.
    * - :literal:`psr/log`
      - :literal:`^3.0`
      - Logger-Interface für Entscheidungsereignisse.
    * - :literal:`symfony/console`
      - :literal:`^7.4 || ^8.0`
      - Diagnosebefehle.
    * - :literal:`ext-curl`
      - beliebige Version
      - Die libcurl-Anforderung steht unter :ref:`compatibility-runtime`.

.. list-table:: Bedingungen der klassischen Installation in ext_emconf.php
    :header-rows: 1
    :widths: 30 70

    * - Komponente
      - Bedingung
    * - TYPO3
      - :literal:`13.4.12-14.3.99`. Die zusammenhängende Schreibweise kann
        das gesonderte Minimum für TYPO3 14 nicht ausdrücken; die Extension
        lehnt TYPO3 14.0 bis 14.2 beim Start ab. Die offiziellen Pakete von
        TYPO3 13.4.12 bis 13.4.33 und 14.3.0 bis 14.3.5 enthalten Guzzle
        7.14.1 oder älter; auch das lehnt die Extension ab. Die ersten
        verwendbaren Pakete sind 13.4.34 und 14.3.6.
    * - PHP
      - :literal:`8.2.0-8.99.99`

Kompatible Patch- und Minor-Updates innerhalb dieser Bereiche erfordern
kein neues HTTP-Guard-Release. Eine Bedingung besagt, was Composer
installieren darf. Sie besagt nicht, dass jede Kombination innerhalb des
Bereichs getestet wurde; siehe :ref:`compatibility-ci`.

.. _compatibility-guzzle:

Guzzle 8.0.0 bis 8.5.4
----------------------

Diese Versionen können eine Anfrage an einen anderen Host oder Port senden, als
eine Anwendung aus der URI einer anderen PSR-7-Bibliothek gelesen hat
(`GHSA-2g6w-c7gx-fxj8 <https://github.com/advisories/GHSA-2g6w-c7gx-fxj8>`_).
HTTP Guard beurteilt den Server, den Guzzle kontaktiert; seine Policy wird also
nicht umgangen. Umgehen lässt sich eine Prüfung, die eine Anwendung vor dem
Senden selbst vornimmt. Composer installiert Guzzle 8 deshalb erst ab 8.5.5.

Ohne Composer liefert TYPO3 Guzzle mit, und HTTP Guard nimmt es ab 8.2.0 an. Die
offiziellen Pakete von TYPO3 13.4.36 bis 13.4.40 und 14.3.8 bis 14.3.12
enthalten eine betroffene Version: auf 13.4.41 oder 14.3.13 oder neuer
aktualisieren. Guzzle 7 betrifft diese Schwachstelle nicht. Andere
Sicherheitsmeldungen betreffen es aber, deshalb TYPO3 in jedem Fall aktuell
halten.

.. _compatibility-runtime:

Prüfungen zur Laufzeit
======================

Die Extension prüft ihre Umgebung. Im Modus :literal:`enforce` führt
eine fehlgeschlagene Prüfung nie zu einer ungeschützten Anfrage. Was
stattdessen geschieht, hängt von der Anforderung ab:

.. list-table:: Anforderungen zur Laufzeit
    :header-rows: 1
    :widths: 18 44 38

    * - Anforderung
      - Einzelheiten
      - Wenn sie nicht erfüllt ist
    * - TYPO3-Version
      - Eine Release-Version der Form :literal:`X.Y.Z` ab 13.4.12 bis
        ausschließlich 14.0.0 oder ab 14.3.0 bis ausschließlich 15.0.0.
        Entwicklungsversionen wie :literal:`14.3.x-dev` werden abgelehnt.
      - TYPO3 stoppt beim Laden der Extension mit
        :literal:`transport_unsupported`, in jedem Modus. Kein Webaufruf
        wird verarbeitet und kein Befehl läuft, auch nicht
        :literal:`http-guard:doctor`.
    * - RequestFactory-API
      - :php:`TYPO3\CMS\Core\Http\RequestFactory` muss die erwartete
        Signatur von :php:`request()` mit den vier Parametern
        :literal:`$uri`, :literal:`$method`, :literal:`$options` und
        :literal:`$context` haben.
      - Wie bei der TYPO3-Version.
    * - cURL
      - :literal:`ext-curl` mit :php:`curl_multi_exec()` und den Optionen
        :literal:`CURLOPT_RESOLVE`, :literal:`CURLOPT_FRESH_CONNECT` und
        :literal:`CURLOPT_FORBID_REUSE`; libcurl 7.59.0 oder neuer.
      - Im Modus :literal:`enforce` wird jede geschützte Anfrage mit
        :literal:`transport_unsupported` abgelehnt.
        :literal:`http-guard:doctor` meldet diesen Ursachencode mit dem
        Exitcode 3.
    * - Guzzle-Pakete
      - Guzzle 7 mit mindestens Guzzle 7.15.2, Promises 2.5.1 und PSR-7
        2.13.0 oder Guzzle 8 mit mindestens Guzzle 8.2.0, Promises 3.0.2
        und PSR-7 3.1.0. Die installierten Versionen werden aus den
        Laufzeit-Metadaten von Composer gelesen.
      - Wie bei cURL.
    * - DNS
      - Eine lesbare :file:`/etc/resolv.conf` mit ein bis drei numerischen
        Nameservern oder Einträge in :literal:`resolver.staticHosts` für
        jeden aufgerufenen Hostnamen. Siehe :ref:`security-dns`.
      - Im Modus :literal:`enforce` wird eine Anfrage an einen Hostnamen
        ohne statischen Eintrag mit :literal:`resolution_unverified`
        abgelehnt. :literal:`http-guard:doctor` führt keine DNS-Abfrage
        aus und meldet den Fehler nicht;
        :literal:`http-guard:policy-check` endet für einen solchen
        Hostnamen mit dem Exitcode 4.
    * - Proxy
      - Keine Prozessvariable :literal:`HTTP_PROXY`,
        :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` oder
        :literal:`NO_PROXY` in beliebiger Groß- und Kleinschreibung und
        keine TYPO3-Einstellung :literal:`HTTP.proxy`.
      - Im Modus :literal:`enforce` wird jede geschützte Anfrage mit
        :literal:`proxy_unsupported` abgelehnt.
        :literal:`http-guard:doctor` meldet diesen Ursachencode mit dem
        Exitcode 3.

Das libcurl-Minimum ist eine funktionale Anforderung, keine
Sicherheitsbewertung. Sicherheitsupdates für Betriebssystem und PHP nach
den Vorgaben des jeweiligen Herstellers einspielen.

.. _compatibility-ci:

Kombinationen in der Continuous Integration
===========================================

Der Workflow :file:`.github/workflows/ci.yml` konfiguriert die Jobs für
Unit-Tests und statische Analyse für die PHP-Versionen 8.2, 8.3, 8.4, 8.5
und 8.6 mit jedem dieser Sätze fester Dependency-Versionen, insgesamt 20
Kombinationen. Die Codestil-Prüfung läuft einmal, im Job :literal:`quality` mit
PHP 8.5.

.. list-table:: Feste Dependency-Versionen in ci.yml
    :header-rows: 1

    * - TYPO3-Core
      - Guzzle
      - Promises
      - PSR-7
    * - 13.4.42
      - 7.19.1
      - 2.6.2
      - 2.13.8
    * - 13.4.42
      - 8.8.1
      - 3.2.0
      - 3.6.2
    * - 14.3.14
      - 7.19.1
      - 2.6.2
      - 2.13.8
    * - 14.3.14
      - 8.8.1
      - 3.2.0
      - 3.6.2

Der Workflow :file:`.github/workflows/verification.yml` konfiguriert die
nativen Transporttests. Zwei Matrixeinträge legen TYPO3 14.3.14 mit Guzzle
7.19.1 und 8.8.1 auf PHP 8.5 fest. Vier weitere installieren die jeweils
neuesten kompatiblen Versionen: TYPO3 :literal:`^13.4.12` mit Guzzle
:literal:`^7.15.2` auf PHP 8.2 und mit :literal:`^8.5.5` auf PHP 8.3 sowie TYPO3
:literal:`^14.3` mit Guzzle :literal:`^7.15.2` auf PHP 8.4 und mit
:literal:`^8.5.5` auf PHP 8.6.

Eine Workflow-Konfiguration beschreibt, was getestet wird, belegt aber
nicht, dass ein bestimmter Lauf erfolgreich war. Die Ergebnisse der Pipeline
stehen an den Pull Requests und Commits des Repositorys. Der
:ref:`verification-report` hält datierte Testläufe, ihren Quellstand und
ihre Grenzen fest.

.. _compatibility-unsupported:

Nicht unterstützt
=================

* TYPO3 12 und älter, TYPO3 13.0 bis 13.4.11, TYPO3 14.0 bis 14.2 und
  Entwicklungsversionen des Core.
* PHP 8.1 und älter.
* Guzzle 6 und älter sowie Guzzle-Hauptversionen über 8.
* HTTP-Proxys einschließlich Forward-Proxys in Unternehmensnetzen; siehe
  :ref:`security-proxy`.
* Der PHP-Stream-Handler und Anfragen mit :literal:`stream => true`.
* HTTP/3. HTTP/1.0, HTTP/1.1 und HTTP/2 werden akzeptiert.
* Verbindungen für E-Mail, Datenbanken, LDAP und Redis. FTP, FTPS, SFTP, SSH,
  TCP und TLS werden nur über ein Verbindungsprofil unterstützt; welche
  Versionen von libcurl und welche PHP-Extensions sie brauchen, nennt
  :ref:`connections-operations-requirements`.
