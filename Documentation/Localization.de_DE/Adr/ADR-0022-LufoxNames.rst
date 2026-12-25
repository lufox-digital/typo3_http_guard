.. _adr-0022:

===================================================
ADR-0022: Lufox-Namen für Paket, Schlüssel und Code
===================================================

:Status: Angenommen
:Datum: 2026-12-24
:Bezug: Ersetzt die Namen in ADR-0002 und ADR-0015. Deren Entscheidungen
    bleiben bestehen.

.. _adr-0022-context:

Kontext
=======

Die Lufox Digital GmbH ist die frühere Netresearch DTT GmbH. Release 0.1.5 nennt
Lufox als Autor, aber Paket, Extension-Schlüssel und PHP-Namespaces tragen noch
den früheren Namen.

Composer, Packagist und das TYPO3 Extension Repository (TER) erkennen eine
Extension an ihrem Namen. Eine umbenannte Extension ist für sie eine andere, und
jede Installation muss Konfiguration und Code einmal ändern. Der Aufwand wächst
mit der Zahl der Installationen. HTTP Guard ist ein Alpha-Release; am
24. Dezember 2026 zählte Packagist sieben Downloads und kein Paket, das die
Extension benötigt.

.. _adr-0022-decision:

Entscheidung
============

Die Extension trägt den Namen von Lufox überall dort, wo sie den Namen selbst
wählt:

.. list-table:: Namen
    :header-rows: 1
    :widths: 34 33 33

    * - Name
      - Vorher
      - Jetzt
    * - Composer-Paket
      - :literal:`netresearch/nr-http-guard`
      - :literal:`lufox/lf-http-guard`
    * - Extension-Schlüssel
      - :literal:`nr_http_guard`
      - :literal:`lf_http_guard`
    * - Namespace des TYPO3-Adapters
      - :php:`Netresearch\NrHttpGuard`
      - :php:`Lufox\LfHttpGuard`
    * - Namespace des Sicherheitskerns
      - :php:`Netresearch\HttpGuard`
      - :php:`Lufox\HttpGuard`
    * - Komponente im Entscheidungsprotokoll
      - :literal:`Netresearch.HttpGuard`
      - :literal:`Lufox.HttpGuard`
    * - Schlüssel in :literal:`HTTP.handler`
      - :literal:`nr/http-guard-…`
      - :literal:`lf/http-guard-…`

*   Befehle, Optionen der Policy, Ursachencodes und die Felder eines
    Entscheidungsereignisses bleiben gleich. Sie enthalten keinen Firmennamen.
*   Eine Policy, die nur unter dem früheren Schlüssel steht, wird mit
    :literal:`configuration_invalid` abgelehnt. Der Guard verwendet nicht
    stattdessen seine Standardpolicy, denn dann gingen die Regeln des Projekts
    verloren, und niemand würde es bemerken.
*   :file:`composer.json` und :file:`ext_emconf.php` erklären einen Konflikt mit
    dem früheren Paket, weil sich zwei Guards in einer Installation für
    dieselben Anfragen registrieren und TYPO3 dann nicht mehr startet.
    Composer beachtet den Eintrag. TYPO3 ohne Composer beachtet ihn nicht,
    deshalb nennt das Handbuch die Reihenfolge für den Austausch.
*   Das Paket enthält keine Klassen-Aliase und erklärt nicht, das frühere Paket
    zu ersetzen.
*   Aufzeichnungen behalten die Namen ihrer Zeit: ADR-0001 bis ADR-0018, die
    datierten Nachweise in diesem Handbuch und unter :file:`Build/Reports/` und
    das Changelog der veröffentlichten Releases.

:ref:`rename-lufox` beschreibt den Umstieg einer bestehenden Installation.

.. _adr-0022-alternatives:

Geprüfte Alternativen
=====================

*   **Die früheren Namen behalten:** kein Aufwand für bestehende Installationen,
    aber Paket und Extension-Schlüssel enthielten den Namen einer Firma, die
    nicht mehr so heißt, und ein späterer Umstieg beträfe mehr Installationen.
*   **Nur das Composer-Paket umbenennen:** Konfiguration, Namespaces und TER
    behielten einen zweiten Namen für dasselbe Produkt.
*   **Klassen-Aliase für die früheren Namespaces ausliefern:** Alter Code
    funktionierte weiter, aber jeder Typ des Sicherheitskerns hätte zwei Namen,
    die mit und ohne Composer zu testen wären. Kein bekanntes Paket hängt von
    der Extension ab, deshalb ist der Nutzen zu klein.
*   **Das frühere Paket mit** :literal:`replace` **ersetzen:** Composer nähme
    das neue Paket auch dort an, wo Code das frühere benötigt, und dieser Code
    scheiterte zur Laufzeit an fehlenden Klassen.
*   **Auch den früheren Schlüssel lesen:** Die Policy wirkte weiter, aber nichts
    zeigte, dass sie noch den alten Namen trägt. Mit dem Ende der Unterstützung
    ginge die Policy verloren.

.. _adr-0022-consequences:

Folgen
======

Das erste Release mit dem neuen Namen ist eine inkompatible Änderung. Weder
Composer noch das TER kündigen es einer Installation von
:literal:`nr_http_guard` an. Deshalb muss das frühere Paket auf Packagist als
aufgegeben gekennzeichnet werden, und sein TER-Eintrag muss den neuen Schlüssel
nennen.

Einstellungen, die nichts prüft, etwa ein Log-Writer für die frühere Komponente,
verlieren ihre Wirkung ohne Meldung. Die Seite über den Umstieg nennt sie.
