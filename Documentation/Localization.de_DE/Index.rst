.. _start:

.. _http-guard:

=================================
HTTP Guard: SSRF-Schutz für TYPO3
=================================

.. image:: /Images/lufox-underline.svg
    :alt:
    :width: 200px
    :class: no-border

HTTP Guard (Extension-Schlüssel :literal:`nr_http_guard`, Composer-Paket
:literal:`netresearch/nr-http-guard`) ist eine TYPO3-Extension, die
ausgehende HTTP-Anfragen vor Server-Side Request Forgery (SSRF) schützt.
Nach Installation und Aktivierung sichert sie den Standard-HTTP-Client von
TYPO3, :php:`RequestFactory`: Bestehende Aufrufe über die registrierte
Factory werden automatisch geprüft, ohne Änderungen an der Anwendung und
ohne eigene Policy.

Wenn eine Anwendung URLs aus Benutzereingaben, Importen oder externen
Daten abruft, sperrt der Standardmodus :literal:`enforce` private
Adressen, Loopback-Adressen, Cloud-Metadatenziele und Adressbereiche für
besondere Zwecke, bevor eine Verbindung aufgebaut wird. Auch DNS-Ergebnisse
und Redirects werden geprüft. Erlaubte Verbindungen werden an die geprüften
IP-Adressen gebunden. Das schließt die Lücke für DNS-Rebinding zwischen
Prüfung und Verbindungsaufbau.

Die Version 0.1.5 ist eine Alpha-Version zur Evaluierung. Sie enthält
den Sicherheitskern, den TYPO3-Adapter, die Adressregeln und dieses
Handbuch in **einer** Extension. Für eine klassische Installation ist
weder ein Composer-Aufruf noch ein zusätzliches HTTP-Guard-Paket
erforderlich. Dieses Handbuch beschreibt den aktuellen Stand des
Repositorys; :ref:`security-versions` nennt, worin die veröffentlichten
Versionen abweichen.

.. _http-guard-facts:

Auf einen Blick
===============

.. list-table:: Die wichtigsten Fakten zu HTTP Guard
    :header-rows: 1
    :widths: 30 70

    * - Thema
      - Angabe
    * - Zweck
      - Kontrolle ausgehender Verbindungen und SSRF-Schutz für
        ausgehende HTTP- und HTTPS-Anfragen einer TYPO3-Installation.
    * - Geschützte Pfade
      - TYPO3-:php:`RequestFactory` nach der Registrierung, gebundene
        PSR-18-Clients und Public Fetch. Was **nicht** abgedeckt ist,
        steht unter :ref:`security-coverage`.
    * - Unterstützte Versionen
      - TYPO3 :literal:`^13.4.12 || ^14.3`, PHP :literal:`^8.2`, Guzzle
        :literal:`^7.15.2 || ^8.2`, :literal:`ext-curl`. Einzelheiten:
        :ref:`compatibility`.
    * - Modi
      - :literal:`enforce` (Standard), :literal:`observe` und
        :literal:`disabled`; siehe :ref:`configuration-mode`.
    * - Konfiguration
      - :php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']`;
        für öffentliche Anfragen optional, für interne Endpunkte
        erforderlich.
    * - Öffentliche PHP-API
      - :php:`Netresearch\HttpGuard\EndpointClientFactoryInterface`,
        :php:`Netresearch\HttpGuard\PublicFetchClientInterface` und
        :php:`Netresearch\HttpGuard\OutboundPolicyExceptionInterface`;
        für Roh-URLs
        :php:`Netresearch\HttpGuard\TargetNormalizer::assertRawUri()`,
        siehe :ref:`api-raw-uri`.
    * - Kommandozeile
      - :literal:`http-guard:doctor`, :literal:`http-guard:config-check`,
        :literal:`http-guard:policy-check` und
        :literal:`http-guard:legacy-report`; siehe :ref:`operations-cli`.
    * - Nicht unterstützt
      - HTTP-Proxys, der PHP-Stream-Handler, HTTP/3 und andere Protokolle
        als HTTP und HTTPS.
    * - Lizenz
      - GPL-2.0-or-later; der eingebettete Sicherheitskern steht unter
        der MIT-Lizenz. Siehe :ref:`licenses`.

.. _http-guard-how:

Funktionsweise in fünf Schritten
================================

1.  **Registrieren.** Nach dem Start von TYPO3 setzt die Extension je
    eine Guard-Middleware vor und hinter die Guzzle-Middlewares des
    Projekts und dekoriert :php:`RequestFactory`.
2.  **Normalisieren.** Jedes Anfrageziel wird streng geparst. Nur HTTP
    und HTTPS werden akzeptiert; Zugangsdaten in der URL, Fragmente,
    Backslashes, Steuerzeichen und nicht kanonische IPv4-Schreibweisen
    wie :literal:`127.1` werden abgelehnt. Andere Schreibweisen einer
    IPv6-Adresse und ein abschließender Punkt werden vor der Prüfung
    normalisiert.
3.  **Auflösen und klassifizieren.** Der Hostname wird vom eigenen
    DNS-Resolver des Guards oder aus statischen Policy-Einträgen
    aufgelöst. Jede ermittelte Adresse wird anhand versionierter
    Adressregeln klassifiziert. Eine einzige verbotene Adresse führt zur
    Ablehnung der gesamten Anfrage.
4.  **Binden und senden.** Eine erlaubte Anfrage wird mit cURL gesendet
    und an die geprüften Adressen gebunden. Es gibt keinen Rückfall auf
    einen anderen Transport.
5.  **Erneut prüfen und melden.** Redirect-Schritte und neue Versuche
    durchlaufen dieselben Prüfungen erneut. Entscheidungen werden als
    bereinigte Ereignisse mit einem stabilen Ursachencode gemeldet;
    siehe :ref:`operations-events`.

.. _http-guard-start:

Installieren und aktivieren
===========================

Im Composer-Projekt die veröffentlichte 0.1-Reihe installieren und die
Caches neu aufbauen:

.. code-block:: bash
    :caption: Installation im TYPO3-Projekt

    composer require netresearch/nr-http-guard:^0.1
    vendor/bin/typo3 cache:flush

Composer registriert die Extension automatisch. Bei einer klassischen
Installation :literal:`nr_http_guard` aus dem `TER
<https://extensions.typo3.org/extension/nr_http_guard>`_ installieren,
anschließend im Extension Manager aktivieren und die Caches neu aufbauen. Der
Schutz ist ohne Endpunktkonfiguration aktiv. Voraussetzungen und Diagnose
stehen unter :ref:`installation`.

.. important::
    Der Standardmodus nach der Aktivierung ist :literal:`enforce`.
    Anfragen, die die Policy ablehnt, schlagen mit einer Exception fehl.
    Das betrifft auch bestehende Integrationen, die interne Hosts
    aufrufen, Redirects auf einen anderen Origin folgen, hinter einem
    HTTP-Proxy laufen oder nicht unterstützte Anfrageoptionen verwenden.
    Wie sich die Einführung planen lässt, beschreibt :ref:`admin-setup`.

Interne Integrationen benötigen ein Endpunktprofil und einen Client, der
ausdrücklich an dieses Profil gebunden ist. Ein Profil allein erlaubt
gewöhnlichen RequestFactory-Aufrufen keinen Zugriff auf interne Ziele.

.. _http-guard-next:

Weitere Schritte
================

.. card-grid::
    :columns: 1
    :columns-md: 2
    :gap: 4
    :card-height: 100

    .. card:: Installation

        Voraussetzungen prüfen und mit Composer oder aus dem TER installieren.

        .. card-footer:: :ref:`HTTP Guard installieren <installation>`
            :button-style: btn btn-primary stretched-link

    .. card:: Konfiguration

        Policyfelder kennenlernen und Profile für interne Endpunkte einrichten.

        .. card-footer:: :ref:`Policys konfigurieren <configuration>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Entwicklerleitfaden

        Das Modell verstehen, eine erste Integration bauen, testen und
        typische Fehler beheben.

        .. card-footer:: :ref:`In die Entwicklung einsteigen <developer-guide>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Client-APIs

        Gebundene PSR-18-Clients und Public Fetch im eigenen Projekt verwenden.

        .. card-footer:: :ref:`APIs kennenlernen <api>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Administrationsleitfaden

        HTTP Guard bis zum Durchsetzungsmodus einführen, sicher konfigurieren,
        die Entscheidungsdaten auswerten und Vorfälle behandeln.

        .. card-footer:: :ref:`HTTP Guard administrieren <admin-guide>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Betrieb

        Diagnosebefehle ausführen, Entscheidungsereignisse und
        Ursachencodes lesen.

        .. card-footer:: :ref:`HTTP Guard betreiben <operations>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Sicherheit

        DNS-, Transport- und Redirectprüfungen sowie die Grenzen der Abdeckung
        verstehen.

        .. card-footer:: :ref:`Schutzmodell und Grenzen nachlesen <security>`
            :button-style: btn btn-secondary stretched-link

    .. card:: FAQ

        Kurze Antworten auf die häufigsten Fragen finden.

        .. card-footer:: :ref:`Häufige Fragen lesen <faq>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Glossar

        Die Begriffe dieses Handbuchs nachschlagen.

        .. card-footer:: :ref:`Einen Begriff nachschlagen <glossary>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Entwicklung

        Entwicklungsumgebung einrichten und die Prüfwerkzeuge ausführen.

        .. card-footer:: :ref:`An HTTP Guard mitarbeiten <development>`
            :button-style: btn btn-secondary stretched-link

.. _http-guard-manual:

Handbuch
========

.. toctree::
    :maxdepth: 2

    Installation/Index
    Configuration/Index
    DeveloperGuide/Index
    Api/Index
    AdministratorGuide/Index
    Operations/Index
    Security/Index
    Faq/Index
    Glossary/Index
    Development/Index
    Adr/Index
    Changelog

.. _http-guard-scope:

Geltungsbereich
===============

Die Extension ersetzt keine Netzwerk-Firewall. Sie kontrolliert den
dokumentierten TYPO3-HTTP-Pfad nach ihrer Registrierung und die von ihren
Factories erzeugten Clients. Eingehende PSR-15-Middleware, frühe
Bootstrap-Anfragen, fremde SDK-Clients, direkte cURL-Aufrufe und eigene
Socketverbindungen benötigen eine separate Integration. Die vollständige
Abgrenzung steht unter :ref:`security-coverage`.

Die optionale nr-vault-Anpassung gehört zu einer gesonderten Migration;
die globale Extension schützt Vault nicht automatisch. Das API-Kapitel
verlinkt den aufgezeichneten Referenzpatch und seine historischen Nachweise
unter :ref:`api-vault`. Für Installation und Betrieb genügt dieses Handbuch.

.. card-grid::
    :columns: 1

    .. card:: Eine Lufox-Extension

        .. image:: /Images/lufox-underline.svg
            :alt:
            :width: 120px
            :class: no-border

        Entwickelt und gepflegt von der Lufox Digital GmbH.

        .. card-footer:: `lufox.de <https://www.lufox.de/>`__
            :button-style: btn btn-secondary stretched-link
