.. _adr-0021:

===========================================================================
ADR-0021: Aggregierte Entscheidungsstatistik für die Backend-Schaltzentrale
===========================================================================

:Status: Vorgeschlagen
:Datum: 2026-12-06
:Bezug: Ergänzt ADR-0012 und ADR-0015.

.. _adr-0021-context:

Kontext
=======

Betreiber wollen sehen, welche Extensions ausgehende Requests verursachen,
wohin die Requests gehen und welche an der Policy scheitern. Das
Entscheidungslog aus :ref:`adr-0012` beantwortet das nicht: Erlaubte
Entscheidungen werden nur als Stichprobe protokolliert, Ablehnungen
gedrosselt, ein Ereignis nennt die aufrufende Extension nicht, und ein Log
lässt sich aus dem Backend nicht abfragen.

Was immer die Frage beantwortet, läuft auf dem Pfad jedes ausgehenden
Requests. Es darf keine Policy-Entscheidung ändern, keinen Request
scheitern lassen, nicht unbegrenzt wachsen und nicht mehr über einen
Request speichern, als das Entscheidungslog darf. Der Sicherheitskern in
:file:`Classes/HttpGuard` bleibt frei von TYPO3-Code (:ref:`adr-0015`).

.. _adr-0021-decision:

Entscheidung
============

Der TYPO3-Adapter zählt Entscheidungen; der Sicherheitskern wird nicht
geändert.

*   :php:`RecordingDecisionReporter` implementiert das
    :php:`DecisionReporterInterface` des Kerns, reicht jedes Ereignis
    unverändert an das bestehende Entscheidungslog weiter und übergibt es
    danach dem Recorder.
*   :php:`DecisionRecorder` zählt im Arbeitsspeicher und schreibt einmal je
    Prozess, also je Web-Request oder Kommandozeilenaufruf, in einer
    Shutdown-Funktion, oder in einem lange laufenden Prozess mit der
    ersten Entscheidung nach fünf Minuten. Er wirft nie eine Exception.
    Nach dem ersten Speicherfehler endet die Aufzeichnung für den Rest des
    Prozesses, und eine Warnung wird protokolliert.
*   Der Speicher ist eine Tabelle stündlicher Zähler. Ein Zähler ist durch
    Aufrufer, Zielkennung, Scheme, Port, Guard-Modus, Entscheidung,
    Reason-Code, Endpunktprofil und Adressklasse bestimmt. URLs, Pfade,
    Header, Bodys, aufgelöste Adressen und Korrelationskennungen werden
    nicht gespeichert.
*   Die Zielkennung folgt :literal:`logging.hostMode`. Im Modus
    :literal:`hash` ohne konfigurierten Schlüssel wird der Schlüssel aus
    dem TYPO3-Encryption-Key abgeleitet, statt das Ziel wegzulassen.
*   Jede Dimension ist begrenzt: 200 Zähler mit Ziel je Prozess und 400
    insgesamt zwischen zwei Schreibvorgängen, eine konfigurierbare Zahl von
    Zeilen je Stunde, eine Aufbewahrungsfrist und 20000 Zähler je
    Auswertung. Jenseits einer Grenze entfallen zuerst Ziel und Port, dann
    der Zähler.
*   Der Aufrufer wird zum Zeitpunkt der Entscheidung aus dem Aufrufstapel
    abgeleitet. Das ist eine Heuristik mit dokumentierten Grenzen.
*   Der Risikoindikator wird beim Rendern einer Ansicht aus festen,
    dokumentierten Gewichten berechnet. Er wird nicht gespeichert.
*   Das Backend-Modul liest nur, ist Administratoren vorbehalten, wird auf
    dem Server mit Fluid gerendert und lädt weder eigenes JavaScript noch
    externe Assets. Backend- und Fluid-Paket bleiben optional.

.. _adr-0021-alternatives:

Betrachtete Alternativen
========================

*   **Das Entscheidungslog auswerten:** bewusst Stichprobe und Drosselung,
    nicht abfragbar und ohne Aufrufer.
*   **Eine Zeile je Entscheidung speichern:** wächst mit dem Verkehr,
    braucht einen Schreibvorgang je Entscheidung und hält mehr Details
    fest, als ein Überblick braucht.
*   **Bei jeder Entscheidung in die Datenbank schreiben:** legt
    Datenbankzugriffe und deren Fehler auf den Request-Pfad.
*   **Den Aufrufer in das Entscheidungsereignis des Kerns aufnehmen:** Die
    Paketzuordnung ist TYPO3-spezifisch, und das Ereignis ist ein
    öffentlicher Vertrag des Kerns.
*   **In einem Cache-Backend zählen:** nicht dauerhaft, wird mit den Caches
    geleert und ist nicht in jeder Installation abfragbar vorhanden.
*   **Ungeschützte Verbindungen erkennen:** Code, der die geschützten
    Clients umgeht, erzeugt keine Entscheidung. Ihn zu finden erfordert
    statische Analyse oder Netzwerküberwachung; beides leistet diese
    Extension nicht.
*   **Dashboard-Widgets:** einer Folgearbeit überlassen; sie brächten eine
    Abhängigkeit von :literal:`typo3/cms-dashboard`.

.. _adr-0021-consequences:

Folgen
======

Die Zahlen zählen Entscheidungen, nicht Requests, und sind eine
Untergrenze: Ein hart beendeter Prozess verliert seine Zähler, und Zähler
jenseits einer Grenze werden zusammengefasst oder verworfen. Requests am
Guard vorbei und Requests im Modus :literal:`disabled` erscheinen nicht.
Die Zuordnung kann die falsche Extension nennen. Das Handbuch nennt diese
Grenzen unter :ref:`control-center-scope`.

Installationen benötigen für die neue Tabelle eine Aktualisierung des
Datenbankschemas. Bis dahin pausiert die Aufzeichnung je Prozess nach einer
protokollierten Warnung; jeder Web-Request, der eine Policy-Entscheidung
auslöst, fügt dem TYPO3-Log also eine Warnung hinzu.

Jeder Prozess, der ausgehende Requests gesendet hat, endet mit einer
kleinen Folge von Statements: ein :literal:`UPDATE` je Zähler, ein
:literal:`INSERT` für jeden neuen Zähler und ein :literal:`COUNT` für jede
Stunde, die einen neuen Zähler erhält. Die Statements laufen nicht in
einer Transaktion; parallele Prozesse können deshalb nicht über die
Reihenfolge ihrer Zeilen in einen Deadlock geraten. Aus demselben Grund
wird nichts geschrieben, solange der aufrufende Code auf dieser
Verbindung eine Transaktion offen hält: Die Zähler warten im
Arbeitsspeicher, sodass sie weder Sperren bis zum Ende dieser Transaktion
halten noch ein fehlschlagendes Statement sie abbrechen kann.

.. _adr-0021-verification:

Quellen und Nachweise
=====================

Die Implementierung liegt in :file:`Classes/Statistics/`,
:file:`Classes/Analysis/`, :file:`Classes/Backend/` und
:file:`Classes/Command/StatisticsPruneCommand.php`, die Tabelle in
:file:`ext_tables.sql`.

Unit-Tests liegen in :file:`Tests/Unit/Statistics/`,
:file:`Tests/Unit/Analysis/` und :file:`Tests/Unit/Backend/`. Sie nutzen
den Query Builder des Core auf einer SQLite-Datenbank im Arbeitsspeicher,
die aus :file:`ext_tables.sql` erzeugt wird.
:file:`Tests/Functional/Backend/` startet eine TYPO3-Instanz und prüft
Service-Verdrahtung, Modulregistrierung, Zugriffskontrolle, Routen-Token,
Rendering und Export; diese Suite hat eine eigene Konfiguration,
:file:`Build/phpunit-backend.xml`, und ist nicht Teil der CI-Workflows.
Kein Test lief gegen MySQL, MariaDB oder PostgreSQL.

Ein Mikro-Benchmark im Entwicklungscontainer (PHP 8.3.6, 81 Pakete, SQLite
im Arbeitsspeicher) maß 5 bis 7 Mikrosekunden für das Aufzeichnen einer
Entscheidung bei Aufrufstapeln von 9 und 44 Ebenen und 16 bis 20
Millisekunden für das Schreiben von 200 neuen Zählern. Das sind keine
Produktionswerte.

.. _adr-0021-reassessment-trigger:

Anlass für eine Neubewertung
============================

Diese Entscheidung ist neu zu bewerten, wenn einzelne Requests im Backend
nachvollziehbar sein müssen, wenn ein zweiter Verbraucher den Aufrufer im
Entscheidungsereignis des Kerns benötigt oder wenn die Schreibvorgänge am
Prozessende in der Produktion messbar werden.
