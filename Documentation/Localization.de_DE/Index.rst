.. _start:

.. _http-guard:

=================================
HTTP Guard: SSRF-Schutz für TYPO3
=================================

.. image:: /Images/lufox-underline.svg
    :alt:
    :width: 200px
    :class: no-border

HTTP Guard (Extension-Schlüssel :literal:`lf_http_guard`, Composer-Paket
:literal:`lufox/lf-http-guard`) ist eine TYPO3-Extension, die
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

Die Version 0.1.5 ist eine Alpha-Version zur Evaluierung; siehe
:ref:`security-alpha`. Dieses Handbuch beschreibt den aktuellen Stand des
Repositorys; :ref:`security-versions` nennt, worin die veröffentlichten
Versionen abweichen. Sie tragen den früheren Namen :literal:`nr_http_guard`;
siehe :ref:`rename-lufox`.

.. important::
    Der Standardmodus nach der Aktivierung ist :literal:`enforce`.
    Anfragen, die die Policy ablehnt, schlagen mit einer Exception fehl.
    Das betrifft auch bestehende Integrationen, die interne Hosts
    aufrufen, Redirects auf einen anderen Origin folgen, hinter einem
    HTTP-Proxy laufen oder nicht unterstützte Anfrageoptionen verwenden.
    Wie sich die Einführung planen lässt, beschreibt :ref:`admin-setup`.

.. _http-guard-start:

Installieren und aktivieren
===========================

Im Composer-Projekt die veröffentlichte 0.1-Reihe installieren und die
Caches neu aufbauen:

.. code-block:: bash
    :caption: Installation im TYPO3-Projekt

    composer require lufox/lf-http-guard:^0.1
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 cache:flush

Composer registriert die Extension automatisch. Bei einer klassischen
Installation von TYPO3 ab 13.4.34 oder 14.3.6 :literal:`lf_http_guard` aus dem
`TER <https://extensions.typo3.org/extension/lf_http_guard>`_ installieren,
anschließend im Extension Manager aktivieren und die Caches neu aufbauen; ein
weiteres Paket ist nicht nötig. Der Schutz ist ohne Endpunktkonfiguration
aktiv. Voraussetzungen, Diagnose und eine Prüfung mit zwei echten Anfragen
stehen unter :ref:`installation`.

Interne Integrationen benötigen ein Endpunktprofil und einen Client, der
ausdrücklich an dieses Profil gebunden ist. Ein Profil allein erlaubt
gewöhnlichen RequestFactory-Aufrufen keinen Zugriff auf interne Ziele.

.. _http-guard-next:

Welche Seite brauche ich?
=========================

.. list-table:: Aufgaben und Seiten
    :header-rows: 1
    :widths: 50 50

    * - Ich möchte …
      - Seite
    * - die Extension installieren und prüfen, ob sie funktioniert
      - :ref:`installation`
    * - sie einführen, ohne bestehende Integrationen zu stören
      - :ref:`admin-setup`
    * - herausfinden, warum eine Anfrage abgelehnt wurde
      - :ref:`operations-reasons`, :ref:`developer-troubleshooting`
    * - ein internes System anbinden
      - :ref:`developer-first-integration`
    * - über FTP, FTPS, SFTP, SSH oder einen Socket verbinden
      - :ref:`connections`
    * - wissen, was geschützt ist und was nicht
      - :ref:`security`
    * - sehen, welche Extension welches Ziel kontaktiert
      - :ref:`control-center`
    * - eine Option, einen Befehl oder ein Ereignisfeld nachschlagen
      - :ref:`configuration`, :ref:`operations`
    * - eine kurze Antwort oder einen Begriff finden
      - :ref:`faq`, :ref:`glossary`
    * - an HTTP Guard mitarbeiten
      - :ref:`development`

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
        ausgehende HTTP- und HTTPS-Anfragen einer TYPO3-Installation;
        gebundene Clients für FTP, SSH, TCP und TLS.
    * - Geschützte Pfade
      - TYPO3-:php:`RequestFactory` nach der Registrierung, gebundene
        PSR-18-Clients, Public Fetch und die Clients der
        Verbindungsprofile. Siehe auch :ref:`security-coverage`.
    * - Unterstützte Versionen
      - TYPO3 :literal:`^13.4.12 || ^14.3`, PHP :literal:`^8.2`, Guzzle
        :literal:`^7.15.2 || ^8.2`, :literal:`ext-curl`; ohne Composer TYPO3
        ab 13.4.34 oder 14.3.6. Einzelheiten: :ref:`compatibility`.
    * - Modi
      - :literal:`enforce` (Standard), :literal:`observe` und
        :literal:`disabled`; siehe :ref:`configuration-mode`.
    * - Konfiguration
      - :php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']`;
        für öffentliche Anfragen optional, für interne Endpunkte und für
        Verbindungen ohne HTTP erforderlich.
    * - Öffentliche PHP-API
      - :php:`Lufox\HttpGuard\EndpointClientFactoryInterface`,
        :php:`Lufox\HttpGuard\PublicFetchClientInterface`,
        :php:`Lufox\HttpGuard\ConnectionClientFactoryInterface` und
        :php:`Lufox\HttpGuard\OutboundPolicyExceptionInterface`;
        für Roh-URLs
        :php:`Lufox\HttpGuard\TargetNormalizer::assertRawUri()`,
        siehe :ref:`api-raw-uri`. Alle öffentlichen Typen nennt
        :ref:`api-stability`.
    * - Kommandozeile
      - :literal:`http-guard:doctor`, :literal:`http-guard:config-check`,
        :literal:`http-guard:policy-check`,
        :literal:`http-guard:connection-check`,
        :literal:`http-guard:legacy-report` und
        :literal:`http-guard:statistics-prune`; siehe :ref:`operations-cli`.
    * - Backend-Modul
      - :guilabel:`System > HTTP Guard`, für Administratoren. Es zeichnet erst
        auf, wenn das eingeschaltet wurde; siehe :ref:`control-center`.
    * - Nicht unterstützt
      - HTTP-Proxys, der PHP-Stream-Handler und HTTP/3.
    * - Lizenz
      - GPL-2.0-or-later; der eingebettete Sicherheitskern steht unter
        der MIT-Lizenz. Siehe :ref:`licenses`.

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

.. toctree::
    :hidden:
    :maxdepth: 2

    Installation/Index
    AdministratorGuide/Index
    DeveloperGuide/Index
    Configuration/Index
    Connections/Index
    Operations/Index
    ControlCenter/Index
    Security/Index
    Faq/Index
    Glossary/Index
    Development/Index
    Changelog
