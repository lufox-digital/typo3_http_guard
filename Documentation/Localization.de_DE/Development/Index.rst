.. _development:

=====================
Entwicklung und Tests
=====================

Dieses Kapitel richtet sich an alle, die an HTTP Guard selbst mitarbeiten. Es
beschreibt den Aufbau des Quellcodes, die lokalen Prüfungen, die
Functional-Tests mit Fixtures, den Umfang der Mutationstests in der CI, die
Nachweise und das Rendern dieses Handbuchs. Wer die Extension in einem Projekt
einsetzt, liest stattdessen :ref:`developer-guide`.

.. _development-layout:

Eine Extension, zwei interne Namespaces
=======================================

.. list-table:: Layout des Extension-Quellverzeichnisses
    :header-rows: 1

    * - Pfad
      - Aufgabe
    * - :file:`Classes/`
      - TYPO3-Adapter unter :php:`Netresearch\NrHttpGuard`.
    * - :file:`Classes/HttpGuard/`
      - Eingebetteter Sicherheitskern unter :php:`Netresearch\HttpGuard`.
    * - :file:`Configuration/`
      - TYPO3-Services, Aliasse und RequestFactory-Registrierung.
    * - :file:`Resources/Private/HttpGuard/data/`
      - Adressregeln für die Laufzeit, gemeinsamer Korpus und Angaben zu
        den Quellen.
    * - :file:`Documentation/`
      - Vollständiges Handbuch und wiederverwendbare Beispiele.
    * - :file:`Tests/Unit/`
      - Unit-Tests des TYPO3-Adapters.
    * - :file:`Tests/Functional/`
      - Tests mit echtem Core: Dekoration der RequestFactory, Aktivierung
        in der klassischen Installation und Start in den Modi
        :literal:`observe` und :literal:`disabled`.
    * - :file:`Tests/HttpGuard/`
      - Policy-, Transport- und echte Wire-Tests des eingebetteten Kerns.

Der Adapter liefert die unveränderliche Konfiguration, Registry, Resolver,
Clock und Reporter. Der unabhängige eingebettete Kern ermöglicht isolierte
Tests innerhalb dieser einen installierbaren Extension; siehe
:ref:`decision-single-extension`.

.. _development-unit:

Lokale Prüfungen
================

Die Entwicklungswerkzeuge werden mit :literal:`composer install` unter
:file:`.Build/vendor/` installiert. PHPUnit :literal:`^11.5`, PHPStan
:literal:`^2.3` und :literal:`netresearch/typo3-ci-workflows:^1.12 || ^2.0`
stellen die gemeinsam gepflegten Werkzeuge bereit. Das Entwicklungsverzeichnis
und die Konfigurationen der Werkzeuge gehören nicht zum klassischen
Extension-Paket.

.. code-block:: bash
    :caption: Werkzeuge installieren und lokale Prüfungen ausführen

    composer install
    composer check:harness
    composer check:secrets
    composer check:local

CaptainHook installiert Prüfungen für Commit-Meldungen, Pre-Commit-Prüfungen
und einen Pre-Push-Hook, der die Unit-Tests ausführt. Dateien im
Staging-Bereich werden zuerst auf Secrets und danach auf Qualität geprüft;
fehlende Werkzeuge und fehlgeschlagene Prüfungen gelten als Fehler. Die
Installation allein belegt keinen erfolgreichen Lauf. Über den Merge
entscheidet weiterhin die CI; den Umfang der Hooks und isolierte Checkouts
beschreibt :file:`CONTRIBUTING.de.md`.

.. list-table:: Qualitätsprüfungen über Composer
    :header-rows: 1

    * - Composer-Befehl
      - Umfang
    * - :literal:`ci:test:php:cgl`
      - PHP-Stilprüfung als Dry-Run.
    * - :literal:`ci:test:php:rector`
      - Modernisierung, kompatibel mit PHP 8.2, als Dry-Run.
    * - :literal:`ci:test:php:phpstan`
      - Ausgewählte Profile für den Sicherheitskern und echte Core-Profile,
        konfiguriert auf Level 10.
    * - :literal:`ci:test:php:unit`
      - Offline-Unit-Tests für Adapter und Kern.
    * - :literal:`ci:test:php:functional`
      - Native Tests gegen kontrollierte Ziele.
    * - :literal:`ci:test:php:backend`
      - Guard und Backend-Modul in einem gestarteten TYPO3 mit SQLite.
    * - :literal:`ci:test:php:architecture`
      - Schichtregeln: wovon Kern, Anfragepfad, Statistik und Backend-Modul
        abhängen dürfen.
    * - :literal:`ci:test:php:mutation`
      - Infection über alle Quellen, einschließlich nicht abgedeckter Mutanten.
    * - :literal:`ci:test:php:fuzz`
      - Deterministische Eingabe- und Eigenschaftsprüfungen.
    * - :literal:`ci:test:php:performance`
      - Benchmark für Normalisierung, Klassifizierung und Policy.

Die Regeln der statischen Analyse kommen ohne Baseline und ohne pauschale
Unterdrückung aus. Die Stubs für HandlerStack und Client dienen nur der
Analyse: Sie behalten die echten Methoden und Eigenschaften des SDK bei und
ergänzen das fehlende Template von Guzzle 7 sowie die offenen Verträge von
Konstruktor und :literal:`getConfig` in beiden Hauptversionen. Native
Kontrolltests behalten die Vorgaben des Aufrufers bei; kein Stub läuft in
der Produktion.

In der Aufzeichnung vom 10. Oktober 2026 (Commit :literal:`45273b9`) lief die
integrierte Offline-Suite auf echten Graphen aus Core 13/Guzzle 7 und Core
14/Guzzle 8 unter PHP 8.5.11 jeweils mit **1.535 Unit-Tests und 7.199
Assertions** fehlerfrei durch; spätere Änderungen haben Tests ergänzt. Die
statische Analyse auf Level 10 für Kern, Core 13 und Core 14, die
Architekturprüfung und Rector meldeten keine Befunde. Die aufgezeichnete
Stilprüfung meldete keine Änderungen in 196 Dateien der
GPL-Extension-/Test-/Tool- und MIT-Kernbereiche. Die Gesamtmessung der
Mutationstests mit 263 Eingaben erreichte 90,43 % MSI und 91,54 % Covered MSI
ohne übersprungene oder ignorierte Mutanten; gezielte Ergebnisse gelten
jeweils nur für ihren eigenen Quellstand. Die vollständigen Belege zu 850
Dateien und die unveränderten Ziele von 90 %/90 % stehen unter
:ref:`verification-integrated-local`.

Einige Unit-Tests ersetzen PHP-Funktionen wie :php:`fread()` oder
:php:`extension_loaded()`. Ihre Fixtures in den Verzeichnissen
:file:`Fixtures/` unterhalb von :file:`Tests/HttpGuard/Unit/` deklarieren eine
gleichnamige Funktion im Namespace der Kernklasse, und PHP zieht sie der
globalen vor. Das gelingt nur bei einem Aufruf ohne führenden Backslash. Im
Kern werden PHP-Funktionen deshalb ohne Backslash aufgerufen. Ändert sich ein
Namespace des Kerns, müssen auch diese Fixtures geändert werden.

Wire-Tests benötigen eigene Ziele und TCP-/HTTP-Zähler. Läufe mit denselben
Zählern müssen nacheinander ausgeführt werden. Die gewöhnlichen Unit-Tests
bleiben offline und benötigen keine Datenbank. Eine minimale
SDK-Installation kann die Policy-Tests mit dem separaten Bootstrap ausführen:

.. code-block:: bash
    :caption: Isolierte Policy-Tests mit ausdrücklich gewähltem SDK-Loader

    HTTP_GUARD_TEST_AUTOLOAD=/absolute/sdk/vendor/autoload.php \
        /absolute/sdk/vendor/bin/phpunit \
        --configuration Build/phpunit-http-guard.xml \
        Tests/HttpGuard/Unit/Policy

Feste Fixtures halten exakte Quellstände fest. Vier Matrixeinträge mit
Core 13/14 und Guzzle 7/8 lösen bei Pull Requests und wöchentlich die
neuesten kompatiblen Versionen auf und prüfen sie. Sie laufen mit PHP 8.2,
8.3, 8.4 und 8.6, die zwei festen nativen Einträge mit PHP 8.5. Die 20 festen
PHP-Einträge der CI sind eine eigene Matrix: Jede PHP-Version von 8.2 bis 8.6
läuft mit jeder der vier Kombinationen aus Core und SDK. Zwei weitere Jobs
führen die Suite, die TYPO3 startet, auf MySQL und auf PostgreSQL aus.

Welche Versionen tatsächlich geprüft wurden, zeigt
:ref:`verification-semantic-support`. Die aktuellen Maßnahmen und ihre
Nachweise stehen unter :ref:`assessment-reconciliation`.

.. _development-functional-routes:

Functional-Tests mit echten Fixtures
====================================

Die drei ausgeführten Core-Einstiegspunkte liegen unter
:file:`Tests/Functional/`. Die Fixture muss bereits mit echten Paketen
installiert sein; auch die kontrollierten Wire-Ziele werden separat vorbereitet.

.. code-block:: bash
    :caption: Core-Tests auf dem Host und im ausgewählten Container

    bash Build/Scripts/runTests.sh -s integration -f .Build/fixtures/core14g8
    bash Build/Scripts/runTests.sh -s classic -f .Build/classic-sites/classic14 -- active
    bash Build/Scripts/runTests.sh -s mode -f .Build/fixtures/core14g8 -- observe
    bash Build/Scripts/runTests.sh -s integration -f .Build/fixtures/core14g8 -p 8.5 -t 14

Ohne Laufzeitauswahl verwendet der Wrapper das Host-PHP. Ausgewählte Container
laufen über den offiziellen :literal:`suite_http_guard_functional`-Hook mit
dem per Digest festgelegten Image. Kurzlebige Container verwenden das
Host-Netzwerk, um die vorbereiteten Kontrollziele dieser Einstiegspunkte zu
erreichen. Sie binden das Projektverzeichnis ein, dessen Pfad zuvor mit
aufgelösten Symlinks geprüft wurde, und reichen Fixture-Argumente unverändert
weiter. Vor dem Test prüft der Runner den tatsächlichen PHP-/Core-Graphen der
Fixture. Externe Fixtures und Autoloader-Symlinks, die aus dem Projekt
herausführen, werden vor der Übergabe abgelehnt. Der Fixture-Graph bleibt
unverändert; die übrigen Suites laufen weiterhin über die gemeinsamen
Einstiege.

Container laufen unter der Benutzerkennung des Aufrufers, ohne Capabilities
und mit schreibgeschütztem Root-Dateisystem. Beim Aufräumen entfernt der
Runner nur die Container, deren IDs er selbst erfasst hat; Fehler gibt er
weiter. Fehlt :literal:`composer/semver` in Core 13, lädt das Prüfskript nur
dessen Namespace aus den Entwicklungswerkzeugen; Core und SDK stammen
weiterhin aus der Fixture.

Die 27 Offline-Kontrollen prüfen Argumente, Pfadgrenzen, Ressourcenbesitz und
Fehlerweitergabe. Getrennt davon liefen 20 echte Functional-Tests auf dem
Host mit PHP 8.5.11 und 20 im ausgewählten Container mit PHP 8.5.10
erfolgreich durch. Diese Nachweise gelten nur für die dabei verwendeten
Quellen und Graphen. Einzelheiten stehen unter
:file:`Build/Fixtures/README.md`.

.. _development-mutation-scope:

Umfang der Mutationstests in der CI
===================================

Bei Pull Requests und ihren Einträgen in der Merge-Queue werden die
produktiven PHP-Dateien ausgewählt, die seit dem validierten Basiscommit
hinzugefügt, geändert oder umbenannt wurden. Die durch NUL-Zeichen getrennte
Dateiliste von Git wird geprüft und in Form von Pfadargumenten an Infection
übergeben. Infection mutiert die vollständigen Dateien einschließlich
unveränderter Funktionen, direkt unter :file:`Classes/` und in
Unterverzeichnissen. Eine Datei, in der sich gegenüber dem Basiscommit nur
Kommentare oder das Layout unterscheiden, entfällt, denn sie enthält dieselben
Mutanten. Für MSI und Covered MSI gilt weiterhin die Schwelle von jeweils 90 %;
Standardmutatoren, nicht abgedeckte Mutanten und gemessene Fehler bleiben im
Prüfumfang.

Die Zusammenfassung des Jobs nennt jeden Mutanten, den kein Test bemerkt hat,
zuerst die auf geänderten Zeilen. Bis zu zehn geänderte Zeilen erhalten im
Pull Request eine Anmerkung. Die Liste entscheidet nichts; ein Mutant, der
nichts ändert, braucht keinen Test.

Ohne hinzugefügte, geänderte oder umbenannte produktive PHP-Dateien, oder wenn
sich nur deren Kommentare oder Layout geändert haben, wird die Mutationsmessung
ausdrücklich als übersprungen dokumentiert. Unit-Tests und native
Verhaltensprüfungen laufen weiterhin; daraus ergibt sich kein Mutationswert.
Zeitgesteuerte Läufe, Pushes auf :literal:`main` und manuelle Aufrufe prüfen das
gesamte Verzeichnis :file:`Classes/` ohne Auswahl geänderter Dateien. Die
vollständige Prüfung der Alpha-Version wird gesondert dokumentiert, mit dem
tatsächlich gemessenen Wert und dem zugehörigen Quellstand. Eine konfigurierte
Schwelle belegt noch keinen erfolgreichen Lauf.

Führt kein Unit- oder Transporttest eine der ausgewählten Klassen aus, endet
Infection erfolgreich und ohne Bericht. Der Workflow schlägt dann fehl und nennt
die Klassen. Ein Interface enthält nichts, was ein Test ausführen könnte, und
eine Klasse nur mit Konstruktor-Properties nichts, was sich mutieren ließe:
Beide bestehen ohne Mutationswert.

Eine Klasse gehört zu keinem Umfang: :file:`Classes/Backend/View/ModuleView.php`
übergibt eine Ansicht an die Template-Klassen von TYPO3. Diese Klassen sind
final und lassen sich in Unit-Tests nicht ersetzen; deshalb führen nur die
Functional-Tests sie aus. Sie entscheidet nichts: Die Schaltflächen über einer
Ansicht entstehen daneben in :file:`HeaderButtons.php` und werden dort gemessen.

.. _development-evidence:

Nachweise und Reproduktion
==========================

Die technische Prüfung unterscheidet zwischen Ergebnissen der Policy, dem
Aufbau nativer Transfers und tatsächlich neuen TCP- und HTTP-Kontakten. Ein
Mock-Handler allein belegt kein Pinning. Die Wire-Fixtures verwenden eigene
synthetische Adressen und DNS-Antworten; Produktivsysteme Dritter sind für
die Tests nicht erforderlich.

Gepflegte Runner und Fixtures liegen unter :file:`Tests/` und :file:`Build/`,
quellgebundene Berichte unter :file:`Build/Reports/Assessment/`.
:ref:`development-requirements` ordnet die ursprünglichen 45 Anforderungen,
84 Szenarien und acht Invarianten den heutigen Tests und der unveränderten
Historie zu. Der :ref:`verification-report` trennt aktuelle Läufe von alten
Messungen; diese Entwicklungsnachweise sind keine Laufzeitabhängigkeiten
des TER-ZIP. Die deutschen Seiten fassen die datierten Nachweise zusammen;
alle Messwerte enthält das `englische Handbuch
<https://docs.typo3.org/p/netresearch/nr-http-guard/main/en-us/Development/Index.html>`__.

Die Prüfungen umfassen insbesondere:

* IPv4-/IPv6-CIDR-Grenzen, IPv4-gemapptes IPv6, Metadatenadressen und enge
  Endpunktfreigaben.
* Vollständige DNS-Ketten, Wiederholung über TCP bei gesetztem TC-Bit,
  Limits, Ausschluss von NSS sowie Prüfung von DNS-Cache und Ablauf.
* Tatsächliches cURL-Pinning, fehlende Fähigkeiten, Optionen, Verhalten
  gegenüber Proxyvariablen je SAPI, Redirects, Retries, Streaming und
  Lebensdauer bei Abbruch.
* Echte Bootstraps von TYPO3-DI und RequestFactory, Einschränkungen durch
  Core-Kontexte, CLI-Befehle und klassische Archive ohne separat
  installierte Library.
* Optionale Vault-Migration mit unabhängigen Bindungen für Resource und
  OAuth.
* Isolierte Mutanten, die Sperren entfernen oder Pinning und Fallback-Verbot
  verletzen; die Kontrollziele prüfen tatsächliche Kontakte vor den
  Assertions.

Die Matrix aus PHP und SDK für den Sicherheitskern ist von der
Frameworkmatrix getrennt. Läuft der Sicherheitskern unter PHP 8.2
erfolgreich durch, belegt das nicht automatisch, dass jede TYPO3-Version mit
dieser PHP-Version funktioniert. Kompatible Patch- und Minor-Updates bleiben
innerhalb der unterstützten Bereiche installierbar. Änderungen an
Hauptversionen, Untergrenzen, Handlern, Protokollen oder erlaubten Optionen
erfordern einen Vergleich des Quellcodes und die einschlägigen Policy-,
Wire-, Integrations- und Mutationstests.

Der benannte Policy-Benchmark und historische Messungen gelten nur für
ihren jeweiligen Quellstand und ihre Laufzeitumgebung; siehe
:ref:`assessment-reconciliation`.

.. _development-docs:

Handbuch rendern
================

Die Quellen unter :file:`Documentation/` verwenden die aktuelle
phpDocumentor-Guides-Konfiguration. :file:`Settings.cfg` wird nicht benötigt.
Die offizielle TYPO3-Dokumentation beschreibt den
:ref:`Rendering-Container <h2document:rendering-docs>`.

.. code-block:: bash
    :caption: Offizieller Renderer im Extension-Verzeichnis

    docker run --rm -v "$PWD":/project \
        ghcr.io/typo3-documentation/render-guides@sha256:fcf1ea87377ac401ce595b8c320c03b2b1bf2505ec0109561ca2fe56d7d71fc1 \
        --config=Documentation --no-progress --fail-on-log

Das HTML liegt danach unter :file:`Documentation-GENERATED-temp/`; ein
eigenes Zielverzeichnis muss innerhalb des gemounteten Verzeichnisses
liegen. Mit :literal:`--fail-on-log` gelten Warnungen als Fehler; ohne diese
Option belegt der Exitcode nicht, dass alle Verweise gültig sind. Der Digest
bezeichnet den aufgezeichneten Renderer. Nach einem Update des Renderers das
englische und das deutsche Handbuch neu rendern, bevor ein erfolgreicher
Build gemeldet wird.

.. toctree::
    :maxdepth: 1

    Licenses
    Requirements
    Verification
    Dependencies
    Assessment
    Reconciliation
    ReleaseProvenance
    /Adr/Index
