.. _verification-report:

===========
Prüfbericht
===========

Diese Ergebnisse gelten für die jeweils genannten Quellstände. Neue Änderungen
am Produktions- oder Testcode benötigen eigene einschlägige Prüfungen. Die
aufgezeichneten Zahlen gelten für keine spätere Revision.
Der aktuelle Abgleich steht unter :ref:`assessment-reconciliation`.

.. _verification-integrated-local:

Integrierte lokale Prüfungen
============================

Die integrierte Offline-Unit-Suite läuft auf echten Graphen aus Core
13.4.36/Guzzle 7.15.5 und Core 14.3.8/Guzzle 8.2.0 unter PHP 8.5.11 jeweils
mit **1.535 Tests und 7.199 Assertions** fehlerfrei durch. Diese lokalen
Unit-Läufe sind weder ein nativer Wire-Lauf noch ein abschließendes
Mutationsergebnis über den gesamten Quellcode.

Abgeschlossene lokale Level-10-Prüfungen für Kern und echten Core 13/14
sowie die Architekturprüfung melden keine Fehler; Rector schlägt keine
Änderungen vor. Die aufgezeichnete Stilprüfung findet keine Änderungen in
**196 Dateien**: 143 im Extension-/Test-/Tool-Bereich und 53 im eingebetteten
MIT-Kern. Alle 173 aktuellen Unit-Eingaben bleiben bytegleich. Für frühere
Änderungen an Scannerkommentaren ist gesondert belegt, dass der ausführbare
AST identisch ist; ihre historischen Hashwerte bleiben erhalten.

Der vollständige Qualitätslauf und die 118 Tool-Kontrollen laufen bei
**850 Arbeitsdateien und 21.601 Vendor-Dateien** erfolgreich durch; deren
Hashes sind vor und nach dem Lauf gleich. Die Dateien entsprechen dem
eingefrorenen Stand der mechanischen Prüfung vor Erzeugung der
Abschlussberichte. Der frühere 280-Dateien-Beleg enthält Mutation-Bootstrap,
Agentenanweisungen und Forschungsquellen nicht. Für später erzeugte Berichte
und Dokumentation gilt diese Bytegleichheit nicht. Spätere Korrekturen der
Prüfsummenkontrolle und der Baseline haben eigene aktuelle Prüfbelege; der
850-Dateien-Stand enthält noch die frühere Fassung dieser Kontrolle.

Die abschließende native Gesamtmessung erreicht **90,43 % MSI/91,54 %
Covered MSI** bei 3.794 Mutanten: 3.424 durch Tests erkannt, 293 unerkannt,
46 ohne Abdeckung, drei Fehler, vier Syntaxfehler und 24 Timeouts; keine
übersprungenen oder ignorierten Mutanten. Alle 263 ursprünglichen Eingaben
und 21.601 Vendor-Dateien sind vor und nach dem Lauf gleich. 262 Eingaben
stimmen mit dem Wurzelverzeichnis überein: 261 Arbeitsdateien und eine
Metadatendatei der Installation, die getrennt mit den erfassten Vendor-Daten
und dem aktuellen Inhalt des Wurzelverzeichnisses abgeglichen wurde. Die
erzeugte Lock-Datei gehört nur zum gemessenen Stand.
Gemessen wird mit PHP 8.5.10/Core 14.3.8/Guzzle 8.2.0, Standardmutatoren und
20 Sekunden Timeout bei unveränderten Zielen von 90 %/90 %. Allein die durch
Tests erkannten Mutanten ergeben 90,2478 %. Das Tool zählt
Fehler-/Syntaxfälle zum MSI, Timeouts bei :literal:`--with-timeouts` nicht.
Dem früheren 261-Eingaben-Lauf mit 90,46 %/91,57 % fehlen vorab erfasste
Hashes beider PHP-Einstiegspunkte. Ein abgebrochener Versuch mit 297 Eingaben
hat keinen vollständigen Messwert; zurückgebliebene Reports ersetzen ihn nicht.

Öffentliche Ableitungen verwenden typisierte SHA-256-Werte und nennen
Transformation, ursprünglichen Rohhash und eigenen Bytehash. Aus ihnen lässt
sich der vollständige ursprüngliche JSON-Wert mit allen Zahlen
wiederherstellen; bytegleich mit dem Original sind sie nicht. Die
unveränderten Rohaufzeichnungen liegen außerhalb des aktiven Checkouts.

Im früheren lokalen Überarbeitungsstand liefen **340 Unit-Tests mit 2.125
Assertions** unter PHP 8.5.11 erfolgreich durch. Seine Level-10-Profile für
Kern und Core 14 und die Architekturprüfung melden keine Fehler; die
Stilprüfung über 158 Dateien sowie Rector schlagen keine Änderungen vor. Diese
aufgezeichneten Zahlen gelten nicht für spätere Ergänzungen an Quellcode und
Tests und sind auch kein neuer Beleg für die früheren nativen Läufe.

Die erste native Gesamtmessung liefert 3.790 Mutanten, 66,07 % MSI und
73,47 % Covered MSI auf ihrem Stand mit 420 Eingaben. Der spätere Lauf
misst 3.794 Mutanten und 86,29 %/88,65 % bei 556 unveränderten Eingaben.
Er liegt vor den jüngsten Reporter-, DNS-, Lease- und Runner-Korrekturen.
Beide verfehlen die unveränderten Ziele von 90 %/90 %. Ein erfolgreicher
gezielter Lauf belegt keinen erfolgreichen Gesamtlauf.

Die erste native Suite läuft mit 389 Tests und 3.255 Assertions erfolgreich
durch; drei Wiederholungen verwenden denselben Seed :literal:`1791577989` und
sind deshalb keine unabhängigen Zufallsstichproben. Die benannte
GitHub-Policy-Referenz misst 0,604912 ms p95 bei einer Grenze von 2 ms auf
ihrem eigenen Quellstand. Alle Zahlen, die Zählung von Fehlern und Timeouts
und die Grenzen der Quellstände stehen unter :ref:`assessment-reconciliation`.

.. _verification-current-core:

Geprüfte Stände mit gepatchtem Core
===================================

Die festen Framework-Fixtures verwendeten damals Core 13.4.36 und 14.3.8.
Die folgenden Zahlen gehören zum früheren Quellstand :literal:`e69ddad`
vor der Umstellung auf semantische Versionsbereiche. Alle vier
Composer-Fixtures haben den echten Testlauf mit Bootstrap, Modi, CLI und
Wire-Tests bestanden: 168 Prozesse, 140 Bootstrap-Prüfungen einschließlich
erwarteter Ablehnungen durch den Guard und 156 Offline-Nachweise ohne neue
TCP- oder HTTP-Kontakte. Mit den beiden damaligen klassischen Archiven liefen
getrennt davon 84 Prozesse, 70 Bootstrap-Prüfungen und 78 Offline-Nachweise
erfolgreich. Die echte Aktivierung im Core trägt die Extension in
PackageStates ein und erzeugt den Class-Loading-Cache. Die damalige
Unit-/Wire-Suite lief je SDK-Kombination mit 145 Tests und 2.253 Assertions
unter PHP 8.5.10 und PHPUnit 11.5.57 erfolgreich durch. Historische Zahlen zu
Coverage, Mutationstests und Assessment gelten nicht für diese neuen Läufe.

.. _verification-semantic-support:

Semantische Kompatibilität und aufgezeichnete Läufe
===================================================

Die Produktionsconstraints erlauben PHP :literal:`^8.2`, Core
:literal:`^13.4.12 || ^14.3` sowie die SDK-Bereiche aus
:ref:`compatibility-constraints`. Kompatible Patch- und Minor-Updates
benötigen keine neue Extension-Version. Die Laufzeitprüfungen kontrollieren
die echte Core-Elternklasse vor dem Laden der Ersatzklasse sowie die
öffentlichen SDK-Methoden und die Middleware-Struktur. Fehlende Fähigkeiten
und inkompatible APIs führen zur Ablehnung (fail closed). Zusätzliche
optionale Konstruktorargumente bleiben kompatibel. Künftige PHP-Versionen sind
damit zulässig, soweit der Core sie unterstützt, aber noch nicht als
tatsächlich geprüft ausgewiesen.

Die Factory über das öffentliche :literal:`CurlFactoryInterface` begrenzt
jede Lease auf ein natives Handle. Ein zweiter Aufruf wird vor der
Handle-Erzeugung durch die innere Factory abgelehnt. Die Sperre gilt auch
bei erneuter Ausführung während der Body-Vorbereitung und hängt nicht von
privaten SDK-Wiederholungszählern ab. Reguläre Middleware-Retries und
Redirects erzeugen jeweils eine neue Lease.

Der aufgezeichnete Stand mit semantischen Versionsbereichen hat fünf
vollständige Unit-/Wire-Läufe mit jeweils **201 Tests und 2.405 Assertions**
im per Digest festgelegten PHP-8.5.10-Image mit PHPUnit 11.5.57 bestanden.
Jeder Lauf umfasst 152 Unit-Tests mit 1.329 Assertions und 49
Integrationstests mit 1.076 Assertions, ohne Fehler oder übersprungene Tests.
Die Hashes aller 108 erfassten Produktions-, Test- und
PHPUnit-Konfigurationsdateien sind zu Beginn und am Ende der Läufe identisch.

.. list-table:: Tatsächlich ausgeführte Core- und SDK-Versionen
    :header-rows: 1

    * - Lauf
      - Core
      - Guzzle / Promises / PSR-7
    * - Guzzle-7-Untergrenze
      - 13.4.36
      - 7.15.2 / 2.5.1 / 2.13.0
    * - Historischer Guzzle-7-Archivstand
      - 14.3.8
      - 7.15.3 / 2.5.2 / 2.13.0
    * - Fester Guzzle-7-Teststand
      - 14.3.8
      - 7.15.5 / 2.5.3 / 2.13.1
    * - Fester Guzzle-8-Teststand
      - 14.3.8
      - 8.2.0 / 3.0.2 / 3.1.0
    * - Separat aufgelöste Guzzle-8-Untergrenze
      - 14.3.8
      - 8.2.0 / 3.0.2 / 3.1.0

Die fünf Läufe prüfen vier unterschiedliche Kombinationen von SDK-Versionen.
Die getrennte Auflösung der Guzzle-8-Untergrenze ergibt dieselben
SDK-Versionen wie der feste Guzzle-8-Teststand. Läufe mit künftigen
kompatiblen Versionen sind damit nicht belegt. Die getrennt wiederholte
Composer-Core-Matrix lief nach der Korrektur der Elternklassen-ABI erfolgreich
durch: **168 Prozesse, 140 Bootstrap-Prüfungen einschließlich erwarteter
Ablehnungen durch den Guard und 156 Offline-Nachweise ohne neue TCP- oder
HTTP-Kontakte**. Die gemeinsamen ausgewählten PHPStan-Profile für Core 13 und
14 melden keine Fehler. Der Regressionstest für Referenzparameter der
Elternklasse läuft mit 19 Tests und 31 Assertions erfolgreich durch.
Mutationen der Sicherheitsuntergrenze, der Annahme künftiger Minor-Versionen
und der Wiederherstellung des Warning-Handlers scheitern an ihren vorgesehenen
Kontrollen. Die Nachweise der klassischen Installation stehen separat in
:file:`Build/Reports/Assessment/review-loop/semantic-qualification/summary.json`;
die früheren klassischen Ergebnisse gelten weiterhin nur für ihren damaligen
Quellstand. Die aktuellen Berichte mit Angabe der Quellstände liegen im
`Nachweisverzeichnis
<https://github.com/lufox-digital/typo3_http_guard/tree/main/Build/Reports/Assessment/review-loop/semantic-runtime>`_.

Bei der früheren Übergabe des Factory-Moduls liefen mit den echten
Guzzle-Versionen 7.15.3, 7.15.5 und 8.2.0 jeweils fünf Factory-Tests mit 23
Assertions unter PHP 8.5.11 und PHPUnit 11.5.57 erfolgreich durch. Die
Kontrolle über den öffentlichen Finish-Pfad erzeugt ohne Sperre ein zweites
natives Handle; mit Sperre wird der Versuch abgelehnt, bevor das Handle
entsteht. Diese Tests führen keinen nativen Tick und kein
Netzwerk-I/O aus. Nach Entfernen der Sperre schlägt der gezielte Nachweis
auf beiden aktuellen Guzzle-Hauptversionen fehl. Diese Zahlen gehören
nicht zu den vollständigen Core- und Wire-Testläufen.

Drei historische SDK-Teststände bleiben erhalten. Die CI hat 20 feste
Matrixeinträge für PHP. Die native Verifikation hat je einen festen
Matrixeintrag pro Guzzle-Hauptversion und vier mit frei aufgelösten Versionen,
insgesamt also sechs. Die vier Einträge für Core 13/14 und Guzzle 7/8 lösen
bei Pull Requests und wöchentlichen CI-Läufen die neuesten kompatiblen
Versionen auf. Ihre Ergebnisse werden getrennt von den historischen Zahlen
dokumentiert. Lokale Prüfungen belegen keinen späteren Remote-Lauf mit einem
anderen Commit.

In den vier vollständig aufgelösten Graphen des früheren Quellstands ist
SVG-Sanitizer 1.0.0 installiert; bekannte Sicherheitslücken enthalten sie
nicht. Composer blockiert weiterhin Versionen mit bekannten
Sicherheitslücken. Core 13 benötigt weiterhin das aufgegebene Upstream-Paket
:literal:`doctrine/annotations`; die explizite Option
:literal:`--abandoned=report` zeigt diesen Wartungshinweis weiterhin an und
lässt das Audit bei jeder Sicherheitsmeldung fehlschlagen. Für Core 14 läuft
auch das Standard-Audit mit Exitcode 0 durch. Historische Manifeste und Locks
bleiben bytegetreu in gekennzeichneten ZIP-Archiven erhalten und sind keine
Installationsquellen.

Die früheren statischen Prüfungen mit PHPStan 2.3.1 auf Level 8 liefen mit den
echten Core- und SDK-Konfigurationen ohne Befund durch. Die integrierten
aktuellen Level-10-Ergebnisse stehen unter
:ref:`verification-integrated-local`; die alten Level-8-Ergebnisse gelten nur
für ihren damaligen Quellstand.

.. toctree::
    :maxdepth: 1

    VerificationHistory
