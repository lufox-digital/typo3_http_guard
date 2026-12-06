.. _compatibility:

=====================
Kompatibilitätsmatrix
=====================

HTTP Guard 0.1.4 läuft mit TYPO3 13.4 (ab 13.4.12) und TYPO3 14 (ab 14.3),
mit PHP 8.2 oder neuer und mit Guzzle 7 oder Guzzle 8. Diese Seite nennt
die deklarierten Versionsbedingungen, die Prüfungen der Extension zur
Laufzeit und die Kombinationen, für die die Continuous Integration des
Projekts konfiguriert ist. Die Bedingungen stammen aus
:file:`composer.json` und :file:`ext_emconf.php`, die Testkombinationen
aus den Workflow-Dateien unter :file:`.github/workflows/`.

.. _compatibility-constraints:

Deklarierte Versionsbedingungen
===============================

.. list-table:: Composer-Anforderungen von netresearch/nr-http-guard 0.1.4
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
      - :literal:`13.4.12-14.3.99`. Die zusammenhängende Schreibweise kann
        das gesonderte Minimum für TYPO3 14 nicht ausdrücken; die Laufzeit
        lehnt TYPO3 14.0 bis 14.2 ab.
    * - PHP
      - :literal:`8.2.0-8.99.99`

Kompatible Patch- und Minor-Updates innerhalb dieser Bereiche erfordern
kein neues HTTP-Guard-Release. Eine Bedingung besagt, was Composer
installieren darf. Sie besagt nicht, dass jede Kombination innerhalb des
Bereichs getestet wurde; siehe :ref:`compatibility-ci`.

.. _compatibility-runtime:

Prüfungen zur Laufzeit
======================

Die Extension prüft ihre Umgebung, bevor sie eine geschützte Anfrage
sendet. Eine fehlgeschlagene Prüfung lehnt die Anfrage mit dem
Ursachencode :literal:`transport_unsupported` ab; ein Rückfall auf einen
ungeschützten Transport findet nie statt. :literal:`http-guard:doctor`
meldet dasselbe Ergebnis mit dem Exitcode 3.

.. list-table:: Anforderungen zur Laufzeit
    :header-rows: 1
    :widths: 35 65

    * - Anforderung
      - Einzelheiten
    * - TYPO3-Version
      - Eine Release-Version der Form :literal:`X.Y.Z` ab 13.4.12 bis
        ausschließlich 14.0.0 oder ab 14.3.0 bis ausschließlich 15.0.0.
        Entwicklungsversionen wie :literal:`14.3.x-dev` werden abgelehnt.
    * - RequestFactory-API
      - :php:`TYPO3\CMS\Core\Http\RequestFactory` muss die erwartete
        Signatur von :php:`request()` mit den vier Parametern
        :literal:`$uri`, :literal:`$method`, :literal:`$options` und
        :literal:`$context` besitzen.
    * - cURL
      - :literal:`ext-curl` mit :php:`curl_multi_exec()` und den Optionen
        :literal:`CURLOPT_RESOLVE`, :literal:`CURLOPT_FRESH_CONNECT` und
        :literal:`CURLOPT_FORBID_REUSE`; libcurl 7.59.0 oder neuer.
    * - Guzzle-Pakete
      - Guzzle 7 mit mindestens Guzzle 7.15.2, Promises 2.5.1 und PSR-7
        2.13.0 oder Guzzle 8 mit mindestens Guzzle 8.2.0, Promises 3.0.2
        und PSR-7 3.1.0. Die installierten Versionen werden aus den
        Laufzeit-Metadaten von Composer gelesen.
    * - DNS
      - Eine lesbare :file:`/etc/resolv.conf` mit ein bis drei numerischen
        Nameservern oder Einträge in :literal:`resolver.staticHosts` für
        jeden aufgerufenen Hostnamen. Siehe :ref:`security-dns`.
    * - Proxy
      - Keine Prozessvariable :literal:`HTTP_PROXY`,
        :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` oder
        :literal:`NO_PROXY` in beliebiger Groß- und Kleinschreibung und
        keine TYPO3-Einstellung :literal:`HTTP.proxy`. Ein Proxy führt zu
        :literal:`proxy_unsupported`.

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
den Pull Requests und Commits des Repositorys.
:ref:`verification-report` hält datierte, quellgebundene Testläufe und
ihre Grenzen fest.

.. _compatibility-unsupported:

Nicht unterstützt
=================

* TYPO3 12 und älter, TYPO3 14.0 bis 14.2 und Entwicklungsversionen des
  Core.
* PHP 8.1 und älter.
* Guzzle 6 und älter sowie Guzzle-Hauptversionen über 8.
* HTTP-Proxys einschließlich Forward-Proxys in Unternehmensnetzen; siehe
  :ref:`security-proxy`.
* Der PHP-Stream-Handler und Anfragen mit :literal:`stream => true`.
* HTTP/3. HTTP/1.0, HTTP/1.1 und HTTP/2 werden akzeptiert.
* Andere Protokolle als HTTP und HTTPS. FTP-, SFTP-, SSH- und ähnliche
  Verbindungen werden von dieser Version weder geschützt noch
  bereitgestellt.
