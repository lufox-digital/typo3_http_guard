.. _compatibility:

=====================
Kompatibilitätsmatrix
=====================

HTTP Guard läuft mit TYPO3 13.4 und TYPO3 14, mit PHP 8.2 oder neuer
und mit Guzzle 7 oder Guzzle 8. Das niedrigste TYPO3-Patch-Release hängt
von der Version ab: Das veröffentlichte Release 0.1.4 benötigt TYPO3
13.4.36 oder 14.3.8, der noch nicht veröffentlichte main-Branch
akzeptiert TYPO3 13.4.12 oder 14.3.0; siehe
:ref:`compatibility-releases`. Diese Seite nennt
die deklarierten Versionsbedingungen, die Prüfungen der Extension zur
Laufzeit und die Kombinationen, für die die Continuous Integration des
Projekts konfiguriert ist. Die Bedingungen stammen aus
:file:`composer.json` und :file:`ext_emconf.php`, die Testkombinationen
aus den Workflow-Dateien unter :file:`.github/workflows/`.

.. _compatibility-releases:

Veröffentlichtes Release und main-Branch
========================================

Zwischen den veröffentlichten Releases und dem main-Branch unterscheidet
sich nur der TYPO3-Bereich. Alle anderen Bedingungen und
Laufzeitprüfungen auf dieser Seite sind in beiden gleich.

.. list-table:: TYPO3-Bereich nach Version
    :header-rows: 1
    :widths: 28 36 36

    * - Ort
      - Releases 0.1.0 bis 0.1.4
      - main-Branch, nicht veröffentlicht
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

:literal:`composer require netresearch/nr-http-guard:^0.1` und das TER
installieren 0.1.4, das neueste veröffentlichte Release. Unter TYPO3
13.4.12 bis 13.4.35 und 14.3.0 bis 14.3.7 finden sie daher keine
installierbare Version. TYPO3 auf 13.4.36 oder 14.3.8 oder neuer
aktualisieren. Der größere Bereich gilt ab dem ersten Release aus dem
main-Branch. Bis dahin nennt :file:`ext_emconf.php` im main-Branch
weiterhin die Versionsnummer 0.1.4.

Die übrigen Tabellen dieser Seite zeigen den main-Branch.

.. _compatibility-constraints:

Deklarierte Versionsbedingungen
===============================

.. list-table:: Composer-Anforderungen von netresearch/nr-http-guard im main-Branch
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
      - :literal:`^7.15.2 || ^8.2`
      - Die passenden Hauptversionen von Promises und PSR-7 sind
        erforderlich.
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
      - :literal:`^2.0`
      - PSR-7-Interfaces.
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
      - :literal:`13.4.12-14.3.99` im main-Branch,
        :literal:`13.4.36-14.3.99` in 0.1.4. Die zusammenhängende
        Schreibweise kann das gesonderte Minimum für TYPO3 14 nicht
        ausdrücken; die Laufzeit lehnt TYPO3 14.0 bis 14.2 ab, 0.1.4
        zusätzlich 14.3.0 bis 14.3.7.
    * - PHP
      - :literal:`8.2.0-8.99.99`

Kompatible Patch- und Minor-Updates innerhalb dieser Bereiche erfordern
kein neues HTTP-Guard-Release. Eine Bedingung besagt, was Composer
installieren darf. Sie besagt nicht, dass jede Kombination innerhalb des
Bereichs getestet wurde; siehe :ref:`compatibility-ci`.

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
        ausschließlich 14.0.0 oder ab 14.3.0 bis ausschließlich 15.0.0;
        in 0.1.4 ab 13.4.36 und ab 14.3.8. Entwicklungsversionen wie
        :literal:`14.3.x-dev` werden abgelehnt.
      - TYPO3 stoppt beim Laden der Extension mit
        :literal:`transport_unsupported`, in jedem Modus. Keine Anfrage
        wird verarbeitet und kein Befehl läuft, auch nicht
        :literal:`http-guard:doctor`.
    * - RequestFactory-API
      - :php:`TYPO3\CMS\Core\Http\RequestFactory` muss die erwartete
        Signatur von :php:`request()` mit den vier Parametern
        :literal:`$uri`, :literal:`$method`, :literal:`$options` und
        :literal:`$context` besitzen.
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
Unit-Tests, statische Analyse und Codestil für die PHP-Versionen 8.2,
8.3, 8.4, 8.5 und 8.6 mit diesen festen Abhängigkeitssätzen. PHP 8.2 ist
für TYPO3 14.3.12 ausgenommen.

.. list-table:: Feste Abhängigkeitssätze in ci.yml
    :header-rows: 1

    * - TYPO3-Core
      - Guzzle
      - Promises
      - PSR-7
    * - 13.4.40
      - 7.16.3
      - 2.6.1
      - 2.13.5
    * - 13.4.40
      - 8.3.0
      - 3.1.0
      - 3.2.0
    * - 14.3.12
      - 7.16.3
      - 2.6.1
      - 2.13.5
    * - 14.3.12
      - 8.3.0
      - 3.1.0
      - 3.2.0

Der Workflow :file:`.github/workflows/verification.yml` konfiguriert die
nativen Transporttests mit PHP 8.5. Vier Zeilen legen TYPO3 14.3.12 mit
Guzzle 7.16.0, 7.16.1, 7.16.3 und 8.3.0 fest. Vier weitere Zeilen lösen
die neuesten kompatiblen Versionen für TYPO3 :literal:`^13.4.12` und
:literal:`^14.3` auf, jeweils mit Guzzle :literal:`^7.15.2` und
:literal:`^8.2`.

Eine Workflow-Konfiguration beschreibt, was getestet wird, nicht dass ein
bestimmter Lauf bestanden wurde. Die Ergebnisse der Pipeline stehen an
den Pull Requests und Commits des Repositorys. Der
:ref:`verification-report` hält datierte, quellgebundene Testläufe und
ihre Grenzen fest.

.. _compatibility-unsupported:

Nicht unterstützt
=================

* TYPO3 12 und älter, TYPO3 13.0 bis 13.4.11, TYPO3 14.0 bis 14.2 und
  Entwicklungsversionen des Core. Release 0.1.4 unterstützt außerdem
  TYPO3 13.4.12 bis 13.4.35 und 14.3.0 bis 14.3.7 nicht.
* PHP 8.1 und älter.
* Guzzle 6 und älter sowie Guzzle-Hauptversionen über 8.
* HTTP-Proxys einschließlich Forward-Proxys in Unternehmensnetzen; siehe
  :ref:`security-proxy`.
* Der PHP-Stream-Handler und Anfragen mit :literal:`stream => true`.
* HTTP/3. HTTP/1.0, HTTP/1.1 und HTTP/2 werden akzeptiert.
* Andere Protokolle als HTTP und HTTPS. FTP-, SFTP-, SSH- und ähnliche
  Verbindungen werden von dieser Version weder geschützt noch
  bereitgestellt.
