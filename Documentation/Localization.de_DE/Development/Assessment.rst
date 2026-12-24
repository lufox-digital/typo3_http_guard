.. _development-assessment:

=====================
Projektprüfung
=====================

.. _assessment-scope:

Quellstände und Messarten
========================

Die ursprüngliche Prüfung mit den Lufox-Skills Automated Assessment,
TYPO3 Conformance und Enterprise Readiness gehört zum Commit
:literal:`7a3a39bbaa763eb876ff4c9cdc743b689c557590`. Mechanische Ergebnisse,
Agentenreviews, Anwendbarkeitsentscheidungen und Laufzeitmessungen bleiben
getrennte Nachweise. Übersprungene Prüfungen sind keine bestandenen
Prüfungen.

Die elf relevanten Kataloge ergeben ursprünglich 755 mechanische
Prüfungen: 548 bestanden, 164 fehlgeschlagen und 43 übersprungen. Die
Security-Prüfung verifiziert zuvor alle 1.912 gebundenen Quellhashes und
liefert bei 376 Einträgen 364 bestandene, sieben fehlgeschlagene und fünf
übersprungene Ergebnisse.

Die 180 tatsächlichen Modellprüfungen liefern 65 bestandene Ergebnisse,
28 Befunde, 81 Anwendbarkeits- oder Umfangsausnahmen, drei zurückgestellte
Releasepunkte und drei Anforderungen an weitere Nachweise. Vier ausführbare
Prüfungen stehen im Katalog fälschlich im Abschnitt der Modellprüfungen;
werden sie getrennt ausgeführt, sind ihre Bedingungen erfüllt. Der
Definitionsfehler bleibt sichtbar.
Agentenreviews werden nicht als menschliche Sicherheitsprüfung bezeichnet.

Ein späterer vollständiger Conformance-/Enterprise-Lauf umfasst 135 Einträge
mit 109 bestandenen, 25 fehlgeschlagenen und einem übersprungenen Ergebnis.
Die gezielte Korrektur des TER-Titelpräfixes ergibt im dokumentierten
Abgleich 110 bestandene, 24 fehlgeschlagene und einen übersprungenen Eintrag.
Die Rohdaten werden nicht durch diese Zusammenführung ersetzt.

.. _assessment-runtime-evidence:

Aufgezeichnete Laufzeitmessungen
===============================

Auf der eingefrorenen Baseline laufen 145 Tests mit 2.253 Assertions
erfolgreich durch. Unter PHP
8.5 mit Xdebug beträgt die Zeilenabdeckung 80,80 %: 1.873 von 2.318
ausführbaren Zeilen. Die Methodenabdeckung beträgt 48,50 %: 97 von 200
Methoden. Die Unit-Suite allein umfasst 96 erfolgreiche Tests mit 1.173
Assertions und erreicht 57,25 % Zeilenabdeckung. Die getrennt ausgeführten
Läufe mit echtem Core-Bootstrap, CLI und klassischer Installation sind in
diesen Coverage-Werten nicht enthalten.

Spätere semantische und native Prüfläufe haben eigene Zahlen, SDK-Versionen
und Quellhashes. Sie stehen unter :ref:`verification-report`. Die
Baseline-Coverage gilt nicht für diese Läufe und ist nicht der öffentliche
Codecov-Wert.

Der korrigierte öffentliche Codecov-Bericht gehört zu Main
:literal:`27a958a`: 82,06 % Zeilenabdeckung bei 2.609 gemessenen Zeilen in
63 Dateien, davon 2.141 Treffer und 468 nicht ausgeführte Zeilen. Er belegt
keine Zweigabdeckung. Die integrierte Offline-Unit-Suite läuft auf echten
Graphen aus Core 13/Guzzle 7 und Core 14/Guzzle 8 unter PHP 8.5.11 jeweils
mit **1.535 Tests und 7.199 Assertions** fehlerfrei durch. Im früheren
lokalen Stand liefen 340 Unit-Tests mit 2.125 Assertions erfolgreich durch.
Spätere Quelländerungen, Qualitätsläufe und Mutationsmessungen sind unter
:ref:`assessment-reconciliation` mit ihrem jeweils eigenen Quellstand
dokumentiert.

Abgeschlossene lokale Level-10-Prüfungen für Kern und echten Core 13/14
sowie die Architekturprüfung melden keine Fehler; Rector schlägt keine
Änderungen vor. Die aufgezeichnete Stilprüfung findet keine Änderungen in
**196 Dateien**: 143 im Extension-/Test-/Tool-Bereich und 53 im eingebetteten
MIT-Kern. Alle 173 aktuellen Unit-Eingaben bleiben bytegleich. Für frühere
Änderungen an Scannerkommentaren ist gesondert belegt, dass der ausführbare
AST identisch ist; ihre historischen Hashwerte bleiben erhalten.

.. _assessment-repository-corrections:

Projektkonventionen
===================

Das englische Handbuch liegt unter :file:`Documentation/`, die deutsche
Fassung unter :file:`Documentation/Localization.de_DE/`. README,
Sicherheitsrichtlinie und Beitragsanleitung liegen auf Englisch vor und
haben deutsche Fassungen (:file:`*.de.md`). Der frühere
:file:`docs/`-Inhalt wurde in das Handbuch übernommen. Historische Quellen,
Spezifikationen und ADRs bleiben unverändert erhalten.

Die Produktionsbereiche erlauben PHP :literal:`^8.2` und Core
:literal:`^13.4.12 || ^14.3`. Kompatible Patches und Minor-Versionen
benötigen keine neue Extension-Version. Die tatsächlichen Core-/SDK-APIs
und Transportfähigkeiten werden geprüft. Eine erlaubte künftige Version
ist damit noch nicht als tatsächlich ausgeführt dokumentiert.

Die aufgezeichnete Main-Konfiguration verlangt signierte Commits und die
CI-, Verification- und Security-Gates auch für Administratoren. Die
regelbasierte PR-Freigabe ist eine automatisierte Repositoryprüfung; sie
belegt keine unabhängige menschliche Sicherheitsprüfung. Die genauen
Ausführungen und aktuellen Maßnahmen stehen unter
:ref:`assessment-reconciliation`.

.. _assessment-open-work:

Aktueller Abgleich
==================

Der eingefrorene 940-ID-Abgleich, die nachfolgenden Maßnahmen und die
externen Grenzen stehen auf einer eigenen Seite. Dadurch bleiben
ursprüngliche Fehlerzahlen sichtbar, ohne bereits behobene Befunde erneut
als aktuelle Projektfehler zu behandeln. Ein bestandener Kataloglauf ist
keine Enterprise-Zertifizierung oder SLSA-Level-3-Freigabe.

Eine unabhängige menschliche Sicherheitsprüfung und ein repräsentativer
Pilotbetrieb bei einem Betreiber sind für die Alpha-Abnahme zurückgestellt.
Beide stehen noch aus und werden für die Bewertung eines Produktivbetriebs
empfohlen. Sie gelten weder als bestanden noch als neue Alpha-Blocker.

Die erste abgeschlossene native Gesamtmessung liefert bei 3.790 Mutanten
66,07 % MSI und 73,47 % Covered MSI. Ein späterer Stand mit 556 Eingaben
misst 86,29 %/88,65 % bei 3.794 Mutanten; er liegt vor den jüngsten
Reporter-, DNS-, Lease- und Runner-Aufräumkorrekturen. Beide Läufe scheitern
an den unveränderten Zielen von 90 %/90 %. Die abschließende Messung mit
263 unveränderten Eingaben erreicht **90,43 % MSI/91,54 % Covered MSI**,
Exitcode 0, keine übersprungenen oder ignorierten Mutanten und 21.601
unveränderte Vendor-Dateien. Der frühere Lauf mit 90,46 %/91,57 % ohne vorab
erfasste Hashes beider Einstiegspunkte gilt nur als eingeschränkter
historischer Nachweis. Gezielte Vertragstests haben ihren eigenen Umfang. Die
benannte GitHub-Policy-Referenz misst 0,604912 ms p95 bei einer Grenze von
2 ms. Jede Messung gilt nur für ihren Quellstand und ihre Laufzeitumgebung.
Der veröffentlichte 940-ID-Abgleich enthält die Rohbefunde und begründet
seine Einstufungen getrennt davon. Für OpenSSF sind die
Registrierungsangaben vorbereitet; der angemeldete Browserzugang ist
technisch nicht verfügbar. Daraus werden keine erreichten Badge-Stufen
oder zusätzlichen Freigabebedingungen abgeleitet.
