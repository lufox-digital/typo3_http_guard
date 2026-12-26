.. _assessment-reconciliation:

======================
Abgleich der Prüfungen
======================

.. _reconciliation-inventory:

Eingefrorenes 940-ID-Inventar
=============================

Der eingefrorene Abgleich am Commit :literal:`e2e125f` umfasst **940
verschiedene IDs** aus elf relevanten Katalogen. Für jede ID gibt es eine
Entscheidung; keine fehlt und keine wird doppelt gezählt. Kataloghashes und
historische Rohdaten bleiben unverändert. Die nachfolgenden
Dokumentationsänderungen beginnen bei :literal:`475ef55`, nach dem geprüften
Dependency-PR 10.

756 IDs sind mechanisch: 755 wurden ausgeführt, AH-37 blieb durch seine
Bedingung ausgeschlossen. Das ist kein bestandenes Ergebnis. Daneben gibt
es 180 tatsächliche Modellprüfungen und vier Definitionsfehler: SA-55 bis
SA-58 enthalten mechanische Bedingungen im Modellabschnitt. Die separat
ausgeführten Prüfungen sind erfolgreich; der Definitionsfehler bleibt.

Der ursprüngliche mechanische Lauf liefert 548 bestandene, 164
fehlgeschlagene und 43 übersprungene Ergebnisse. Der eingefrorene spätere
Lauf liefert **617 bestandene, 117 fehlgeschlagene und 21 übersprungene
Ergebnisse**, ohne blockierte Einträge. Die 180 ursprünglichen
Agentenreviews liefern 65 bestandene Ergebnisse, 28 Befunde, 81
Anwendbarkeits- oder Umfangsausnahmen, drei zurückgestellte Releasepunkte
und dreimal die Bitte um weitere Nachweise. Dieser Inventarlauf erzeugt
keine neuen Modellantworten.

.. list-table:: Eingefrorene Entscheidungen je ID
    :header-rows: 1

    * - Einstufung
      - IDs
    * - Bereits erfüllt
      - 378
    * - Bereits behoben
      - 89
    * - Nicht anwendbar
      - 358
    * - Offen und anwendbar
      - 108
    * - Externe Bedingung
      - 3
    * - Fehler im Kriterium
      - 4

Die Summe ist 940. Diese Einstufungen sind keine Erfolgsquote oder
Compliance-Prozentzahl. Eine Auslassung, externe Bedingung oder ein
Kriterienfehler ist kein bestandenes Ergebnis. Bereits vorhandene passende
Nachweise werden nicht als neu implementierte Korrektur ausgegeben.
Das Inventar und spätere Entscheidungen liegen im
`Nachweisverzeichnis
<https://github.com/lufox-digital/typo3_http_guard/tree/main/Build/Reports/Assessment/completion>`_.
Neue Nachweise ergänzen Quelle und Ergebnis; sie überschreiben keine
alten Rohdaten oder Katalogdefinitionen.
Die unveränderte Inventardatei im Nachweisverzeichnis hat den SHA-256-Hash
:literal:`fd2b0df7c7b532269929804a39441b55dfeb5272a40231e8b06ef7d613e9f767`.
Die separate :file:`reconciliation.json` führt alle 940 IDs genau einmal
mit ursprünglichem Ergebnis, aktuellem Rohbefund und begründeter
Einstufung. Der frühere Arbeitsstand :literal:`fd7f6d8` enthält 684 Erfolge,
61 Fehler und zehn Auslassungen vor späteren Hook-, Functional- und
Lizenzkorrekturen. Der vollständige Stand :literal:`c823234` hält vor
Erzeugung der Abschlussberichte 850 Dateien fest: 755 anwendbare Prüfungen
liefern **690 Erfolge, 55 Fehler und zehn Auslassungen**; AH-37 bleibt
ausgeschlossen. Wörtliche Regex-Ergebnisse, Quellprüfung, begründete
Kalibrierung und Anwendbarkeit bleiben getrennt. Aus ihnen folgt nicht,
dass alle 940 Punkte bestanden sind. Spätere Berichte und Dokumentation
gehören nicht zu den unveränderten Bytes dieses Laufs. Für spätere
Korrekturen der Prüfsummenkontrolle und der Baseline gibt es eigene aktuelle
Prüfbelege.

.. _reconciliation-calibration:

Grenzen der Kriterien und Prüfwerkzeuge
=======================================

Prüfungen mit dem festen Pfad :file:`docs/` finden das gültige TYPO3-Handbuch
und seine ADRs unter :file:`Documentation/` nicht. Ein zweites Handbuch ist
deswegen nicht nötig. Zulässige Leerzeichen in PHP-Deklarationen sind kein
Syntaxfehler;
heruntergeladene Forschungsquellen sind keine aktiven Fluid-Templates.
Tatsächlich verwendete PHPStan-Profile und Includes werden geprüft, statt
fehlende Konfiguration aus einem Dateinamenmuster abzuleiten.

Die Vorlagen der Organisation liegen unter kleingeschriebenen Pfaden im
Wurzelverzeichnis. Ein 404 unter einem geratenen Pfad in Großbuchstaben
belegt nicht, dass sie fehlen. Factory-Komposition und echter Core-Bootstrap
werden getrennt von der allgemeinen automatischen Service-Erkennung
nachgewiesen. Datenbank, TCA, Frontend und Authentifizierung kommen in diesem
Projekt nicht vor; die zugehörigen Prüfungen bleiben als nicht anwendbar
eingestuft.

TD-49 wurde falsch bewertet: Den Pfad :file:`Documentation/Decisions/`
akzeptiert das Prüfwerkzeug nicht. Die frühere Begründung im eingefrorenen
Inventar und Abgleich wird zurückgenommen. Der kanonische
:ref:`ADR-Index <adr-index>` enthält vierzehn historische Vorschläge und vier
angenommene aktuelle Entscheidungen. Eine eigene TD-49-Prüfung an einem
festgehaltenen Quellstand ist erfolgreich; neue AH-40-/ER-45-Quellreviews
erfassen die aktuellen Factory-, DNS- und Transportentscheidungen.
:file:`reconciliation.json` führt die Korrektur unter
:literal:`post_snapshot_adr_correction`. Die 755 Rohbefunde und früheren
850-/916-Dateien-Qualitätsläufe sowie die 263-Eingaben-Native-Messung bleiben
unverändert. Das abschließende Rendering und die Prüfung des Pakets haben
eigene Nachweise.

.. _reconciliation-documentation:

Dokumentationspunkte und externe Dienste
========================================

.. list-table:: Aktuelle Dokumentationsmaßnahmen
    :header-rows: 1

    * - IDs
      - Maßnahme und Status
    * - GH-11, ER-22
      - CI-Badge des Branches main mit Link zum Workflow ergänzt.
    * - GH-10, TT-43, ER-23
      - Der Bericht zum main-Commit :literal:`27a958a` ist vollständig:
        82,06 % gemessene Zeilenabdeckung.
    * - ER-04
      - Scorecard-Badge verlinkt: tatsächlicher Wert 7,5 bei
        :literal:`475ef55` am 9. Oktober 2026.
    * - ER-06
      - Vorhandene Signaturen von v0.1.1 und die Herkunftsnachweise der
        Archive geprüft; SLSA Level 3 wird nicht beansprucht.
    * - ER-05, ER-24
      - Registrierung vorbereitet, angemeldeter Browserzugang nicht verfügbar;
        weder eine Projekt-ID noch eine erreichte Badge-Stufe wird angegeben.
    * - TD-21
      - Veröffentlichung und Alpha-Freigabe stimmen in README,
        Sicherheitsrichtlinie und beiden Handbuchsprachen überein.
    * - TD-26
      - Lange Prüfkapitel in navigierbare Seiten aufgeteilt.
    * - GH-15, GH-16
      - Badges geordnet und eigene Abschnitte zu Beiträgen und Entwicklung
        mit Nennung der Mitwirkenden ergänzt; fehlende externe Badges sind
        benannt.

NB-20 ist separat an den tatsächlichen Repositorymetadaten geprüft: Die
Beschreibung endet mit :literal:`- by Netresearch`; die Änderung hat ihren
eigenen Metadatennachweis. Am 5. Dezember 2026, nach der Umbenennung in
Lufox, endet die Beschreibung mit :literal:`- by Lufox`. Das festgehaltene
NB-20-Kriterium und sein Nachweis behalten den früheren Wortlaut.

Die öffentliche Codecov-API meldet am 9. Oktober 2026 für Main
:literal:`27a958a8e7549a9154deb11a1c85bef29c568fa2` den Zustand
:literal:`complete`: **63 Dateien, 2.609 gemessene Zeilen, 2.141 Treffer und
468 nicht ausgeführte Zeilen, also 82,06 % Zeilenabdeckung**. Dieser Bericht
ersetzt den früheren Verarbeitungsfehler. :literal:`branches=0` belegt weder
eine gemessene Zweigabdeckung noch das Fehlen von Zweigen im Code. Die lokale
historische Baseline von 80,80 % ist eine andere Messung. Den aktuellen Stand
zeigt das `öffentliche Codecov-Projekt
<https://app.codecov.io/gh/lufox-digital/typo3_http_guard>`_.

Das Ergebnis der `Scorecard-API
<https://api.securityscorecards.dev/projects/github.com/lufox-digital/typo3_http_guard>`_
gilt nur für die dort genannte Quelle und das dort genannte Datum. Ein
erfolgreicher Workflow ergibt keine bestimmte Punktzahl oder
Best-Practices-/Baseline-Stufe. Die unterstützten Suchen nach der genauen
Repository-URL und dem Projektnamen liefern jeweils eine leere Liste.
Metadaten und belegte Antworten auf die Kriterien sind vorbereitet; der
angemeldete Registrierungszugang ist nicht verfügbar. Eine Projekt-ID oder ein
gespeicherter Live-Status ist noch nicht nachgewiesen. Dass dieser externe
Zugang fehlt, ändert nichts an der Freigabe der Alpha-Arbeit.

.. _reconciliation-current-validation:

Neue Maßnahmen und ihre Ausführung
==================================

Die Überarbeitung installiert echte Commit-/Secret-Hooks unter
:file:`Build/`, importiert die gemeinsamen Makefile-Targets und führt echte
Core-Einstiege über :file:`Tests/Functional/` aus. Validierte Konfiguration,
Level 10, Stil/Rector, Architektur und Mutation haben getrennte Prüfwege.
Acht Offline-Workflowkontrollen erfassen hinzugefügte, geänderte und
umbenannte direkte sowie verschachtelte Produktionsdateien. Ein
übersprungener PR-Diff ist kein Mutationsergebnis.

Gezielte Regressionstests fanden drei weitere Fehler in Grenzfällen:
IPv4-Adressen und DNS-Namen in eckigen Klammern, NUL-Bytes in
A-/AAAA-Datensätzen des Resolvers und eine Lease ohne Anfrage. Die
veröffentlichten minimalen Korrekturen lehnen jeden Fall an seiner Grenze mit
dem dokumentierten Ursachencode ab. Die Positivfälle mit gewöhnlichen Adressen
und normalem Ablauf funktionieren weiterhin. Die frühere Korrektur für
NUL-Bytes in CIDR-Angaben ist ein eigener historischer Fix. Tests mit
fehlerhaften Offline-Datensätzen belegen keinen nativen DNS-Exploit,
ABI-Doubles keinen nativen Wire-Transfer.

Die integrierte Offline-Suite läuft auf echten Graphen aus Core
13.4.36/Guzzle 7.15.5 und Core 14.3.8/Guzzle 8.2.0 unter PHP 8.5.11 jeweils
mit **1.535 Unit-Tests und 7.199 Assertions** fehlerfrei durch. Diese lokalen
Unit-Läufe sind weder ein nativer Wire-Lauf noch eine Mutationsmessung über
den gesamten Quellcode. Die abgeschlossenen Level-10-Prüfungen für Kern,
Core 13 und Core 14, die Architekturprüfung und Rector melden keine Befunde.
Die Stilprüfung findet keine Änderungen in 143 Extension-/Test-/Tool- und 53
MIT-Kern-Dateien. Alle 173 aktuellen Unit-Eingaben bleiben bytegleich. Für
frühere Änderungen an Scannerkommentaren ist gesondert belegt, dass der
ausführbare AST identisch ist; ihre historischen Hashwerte bleiben erhalten.
Der vollständige Qualitätslauf und die 118 Tool-Kontrollen liefen vor
Erzeugung der Abschlussberichte bei 850 unveränderten Arbeitsdateien und
21.601 unveränderten Vendor-Dateien erfolgreich durch. Im früheren
280-Dateien-Beleg fehlen Mutation-Bootstrap, Agentenanweisungen und
Forschungsquellen. Öffentliche Ableitungen enthalten den Rohhash und den
vollständigen ursprünglichen JSON-Wert; ihre Bytes sind keine
Originalaufzeichnungen.

Frühere Gesamtmessungen gelten nur für ihren jeweiligen Umfang:
66,07 %/73,47 % bei 420 Eingaben, 86,29 %/88,65 % bei 556 und 89,38 %/91,48 %
bei 295. Der Lauf mit 261 Eingaben erreicht 90,46 %/91,57 %, enthält aber
keine vor dem Start erfassten Hashes beider PHP-Einstiegspunkte. Die Prüfung
auf vollständige Eingaben besteht er deshalb nicht.

Die abschließende Messung mit **263 unveränderten Eingaben** liefert **3.794
Mutanten, 90,43 % MSI und 91,54 % Covered MSI**, Exitcode 0 und keine
übersprungenen oder ignorierten Mutanten. Alle Quell- und 21.601
Vendor-Dateien stimmen mit ihren Hashes vor dem Start überein. 262 Eingaben
stimmen mit dem Wurzelverzeichnis überein; die erzeugte :file:`composer.lock`
gehört nur zum gemessenen Stand. Beide PHP-Einstiegspunkte der Extension sind
enthalten. 3.424 Mutanten werden durch Tests erkannt (90,2478 %); 293 bleiben
unerkannt, 46 ohne Abdeckung. Drei Fehler, vier Syntaxfehler und 24 Timeouts
werden separat ausgewiesen. Das Tool zählt Fehler-/Syntaxfälle zum MSI; bei
:literal:`--with-timeouts` zählen Timeouts nicht dazu. Beide 90-%-Ziele sind
erreicht; die Rohbelege nennen Laufzeitumgebung und Quellumfang genau.

Die erste native Suite läuft mit **389 Tests und 3.255 Assertions** unter
PHP 8.5.10/Xdebug 3.5.3/Core 14.3.8/Guzzle 8.2.0 erfolgreich durch. Drei
nacheinander ausgeführte Wiederholungen verwenden denselben Seed
:literal:`1791577989` und sind deshalb keine unabhängigen
Zufallsstichproben. Der Nachweis trennt die Testdateien des
Wurzelverzeichnisses von der ergänzten Instrumentierung für das Aufräumen.

Der benannte `GitHub-Referenzlauf
<https://github.com/lufox-digital/typo3_http_guard/actions/runs/38000922527>`_
misst **0,604912 ms p95 bei einer Grenze von 2 ms**: 500 Messungen nach 30
Aufwärmungen, 64 IPv6-Adressen und 128 Profile auf Ubuntu 24.04/AMD EPYC
7763/PHP 8.5.11/Core 14.3.8/Guzzle 8.2.0, ohne DNS-, Netzwerk- oder Logzeit.
Die Merge-Referenz ist :literal:`de0807b2979360bfc5f0993a66904674214cc44d`;
der Produktionsbaum hat den Hash
:literal:`36eafea456ddf1115b56b1e059b3e8d8992b1fabc5d9fc8a49f6244b48c6d866`.
Der Caller-Sink-Nachweis der ersten nativen Suite überträgt separat 4 MiB
mit weniger als 4 MiB zusätzlichem Spitzenspeicher. Keine Messung gilt
automatisch für spätere Dateiinhalte.

Frühere Zahlen und Hashes der Suiten gelten nur für ihre Quellstände. Vor
dem Merge müssen die Gates für CI, Verification und Security am unabhängig
geprüften Head-Commit grün sein. Ein lokaler Erfolg belegt keinen späteren
GitHub-Lauf.

.. _reconciliation-alpha:

Alpha-Umfang und Veröffentlichung
=================================

In der Alpha-Phase erfordern Entwicklung und Merges unabhängige
Agentenreviews, behobene Befunde und erfolgreiche einschlägige Prüfungen.
Eine zusätzliche menschliche Freigabe oder ein Pilotbetrieb bei einem
Betreiber ist dafür nicht erforderlich. Eine unabhängige menschliche
Sicherheitsprüfung und ein tatsächlicher repräsentativer Pilotbetrieb stehen
noch aus. Beide werden für die Bewertung eines Produktivbetriebs empfohlen
und nicht als bestanden gezählt.

Version **0.1.1 ist auf TER und Packagist veröffentlicht**. Der ursprüngliche
Veröffentlichungslauf hat die Artefakte und Pakete veröffentlicht, ist danach
aber an seiner Prüfung der Herkunftsnachweise gescheitert. Der korrigierte
Verifikationslauf prüft das unveränderte Release erfolgreich und ersetzt kein
Asset. Siehe :ref:`release-provenance`.

Am 9. Oktober 2026 standen die dokumentierten TYPO3-Intercept-Deployments
:literal:`main` und :literal:`0.1` auf **Awaiting Approval**. Die öffentliche
Main-Handbuchadresse lieferte 404. Ein lokaler Build allein belegte keine
Veröffentlichung.

Am 18. Oktober 2026 sind das `englische Main-Handbuch
<https://docs.typo3.org/p/netresearch/nr-http-guard/main/en-us/>`_ und das
`deutsche Main-Handbuch
<https://docs.typo3.org/p/netresearch/nr-http-guard/main/de-de/>`_ öffentlich
erreichbar. Beide nennen Version 0.1.3 und den 16. Oktober 2026 als
Renderingdatum. Damit ist die Veröffentlichung der Main-Handbücher belegt,
jedoch nicht der Zustand des gesonderten :literal:`0.1`-Deployments. Diese
Dokumentationsänderungen erzeugen kein neues Extension-Release.
