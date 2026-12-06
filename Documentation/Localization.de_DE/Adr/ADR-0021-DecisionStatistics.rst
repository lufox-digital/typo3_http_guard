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
Entscheidungsprotokoll aus :ref:`adr-0012` beantwortet das nicht: Erlaubte
Entscheidungen werden nur als Stichprobe protokolliert, Ablehnungen
gedrosselt, ein Ereignis nennt die aufrufende Extension nicht, und ein Log
lässt sich aus dem Backend nicht abfragen.

Was immer die Frage beantwortet, läuft auf dem Pfad jedes ausgehenden
Requests. Es darf keine Policy-Entscheidung ändern, keinen Request
scheitern lassen, nicht unbegrenzt wachsen und nicht mehr über einen
Request speichern, als das Entscheidungsprotokoll darf. Der Sicherheitskern in
:file:`Classes/HttpGuard` bleibt frei von TYPO3-Code (:ref:`adr-0015`).

.. _adr-0021-decision:

Entscheidung
============

Der TYPO3-Adapter zählt Entscheidungen; der Sicherheitskern wird nicht
geändert.

*   :php:`RecordingDecisionReporter` implementiert das
    :php:`DecisionReporterInterface` des Kerns, reicht jedes Ereignis
    unverändert an das bestehende Entscheidungsprotokoll weiter und
    übergibt es danach dem Recorder.
*   :php:`DecisionRecorder` zählt im Arbeitsspeicher und schreibt einmal je
    Prozess, also je Web-Request oder Kommandozeilenaufruf, in einer
    Shutdown-Funktion, die er bei seiner Erzeugung registriert, oder in
    einem lange laufenden Prozess mit der ersten Entscheidung nach fünf
    Minuten. Eine Entscheidung, die nach dem Lauf der Shutdown-Funktion
    fällt, wird sofort geschrieben, und Entscheidungen, die das
    abschließende Schreiben selbst auslöst, werden mit bis zu zwei
    weiteren Schreibvorgängen geschrieben. Der Recorder wirft nie eine
    Exception. Nach dem ersten Speicherfehler endet die Aufzeichnung für
    den Rest des Prozesses, und eine Warnung wird protokolliert. Die Zahl
    der Entscheidungen, die er nicht zählen konnte, protokolliert er: den
    ersten Verlust mit dem nächsten Schreiben, spätere am Ende des
    Prozesses.
*   Der Speicher ist eine Tabelle stündlicher Zähler. Ein Zähler ist durch
    Aufrufer, Zielkennung, Scheme, Port, Guard-Modus, Entscheidung,
    Reason-Code, Endpoint-Profil und Adressklasse bestimmt. URLs, Pfade,
    Header, Bodys, aufgelöste Adressen und Korrelationskennungen werden
    nicht gespeichert.
*   Die Zielkennung folgt :literal:`logging.hostMode`. Im Modus
    :literal:`hash` ohne konfigurierten Schlüssel speichert das
    Entscheidungsprotokoll kein Ziel, und die Statistik speichert ebenfalls
    keines. Die Extension-Einstellung
    :literal:`statisticsDeriveDestinationKey`, standardmäßig aus, leitet
    stattdessen einen Schlüssel aus dem TYPO3-Encryption-Key ab; die
    Statistik enthält dann ein Pseudonym, das das Protokoll nicht
    enthält. Die Statistik speichert das Ziel jeder Entscheidung, auch der
    erlaubten Entscheidungen, von denen das Protokoll keine Stichprobe
    nimmt, und der Ablehnungen jenseits seiner Drosselung. Ein Zähler
    behält die Form, in der er aufgezeichnet wurde: Im Klartext
    aufgezeichnete Hostnamen bleiben nach einem Wechsel zu
    :literal:`hash`, bis die Aufbewahrungsfrist sie entfernt. Das Modul
    weist in einem Hinweis darauf hin, und der Befehl zum Aufräumen
    entfernt mit :literal:`--all` alle Zähler.
*   Jede Dimension ist begrenzt. Erlaubte Entscheidungen sind getrennt von
    allen anderen begrenzt, damit erlaubte Requests den Platz der
    Entscheidungen, die gegen die Policy verstießen, nicht aufbrauchen können.
    Jede der beiden Arten hat 200 Zähler mit Ziel je Prozess und 400 insgesamt
    zwischen zwei Schreibvorgängen sowie eine konfigurierbare Zahl von Zeilen
    mit Ziel je Stunde und insgesamt das Doppelte davon. Zähler ohne Ziel
    verbrauchen den Platz der Zähler mit Ziel nicht. Für alle Zähler gelten
    eine Aufbewahrungsfrist und die Grenze von 20000 Zählern je Auswertung.
    Jenseits einer Grenze entfallen zuerst Ziel und Port, dann der Zähler.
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

*   **Das Entscheidungsprotokoll auswerten:** bewusst Stichprobe und Drosselung,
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
jenseits einer Grenze werden zusammengefasst oder verworfen. Das TYPO3-Log
nennt, wie viele Entscheidungen ein Prozess verloren hat, außer für einen
hart beendeten Prozess, für Entscheidungen nach einem Speicherfehler und
für einen Prozess, dessen Recorder erst entsteht, nachdem PHP seine
Shutdown-Funktionen ausgeführt hat. Requests am Guard vorbei und Requests
im Modus :literal:`disabled` erscheinen nicht.
Die Zuordnung kann die falsche Extension nennen. Das Handbuch nennt diese
Grenzen unter :ref:`control-center-scope`.

Installationen benötigen für die neue Tabelle eine Aktualisierung des
Datenbankschemas. Bis dahin pausiert die Aufzeichnung je Prozess nach einer
protokollierten Warnung; jeder Web-Request, der eine Policy-Entscheidung
auslöst, fügt dem TYPO3-Log also eine Warnung hinzu.

Jeder Prozess, der Policy-Entscheidungen ausgelöst hat, endet mit wenigen
Statements. Ein Zähler, der schon existiert, braucht ein :literal:`UPDATE`;
das ist der übliche Fall eines Web-Requests. Sonst braucht jede Stunde eine
Abfrage der vorhandenen Zähler, ein :literal:`UPDATE` für bis zu 50 von ihnen,
ein :literal:`COUNT`, wenn ein Zähler neu ist, und ein :literal:`INSERT` für
bis zu 50 neue Zähler; ein einzelner Zähler, der sich als neu erweist, kostet
zusätzlich das erste :literal:`UPDATE`. Der Prozess, der den ersten Zähler
einer Stunde speichert, liest danach die älteste gespeicherte Stunde und
löscht höchstens sechs abgelaufene Stunden. Neue Zähler werden in der
Reihenfolge ihrer Schlüssel eingefügt. Hat ein anderer Prozess einen Zähler
inzwischen angelegt, wird stattdessen zu ihm addiert. Die Statements laufen
nicht in einer Transaktion, und es wird nichts geschrieben, solange der
aufrufende Code auf dieser Verbindung eine Transaktion offen hält: Die Zähler
warten im Arbeitsspeicher, sodass sie weder Sperren bis zum Ende dieser
Transaktion halten noch ein fehlschlagendes Statement sie abbrechen kann.

Ein Statement, das mehrere Zeilen ändert, kann mit einem anderen in einen
Deadlock geraten, wenn die Datenbank die Zeilen in anderer Reihenfolge
sperrt; die frühere Form, ein Statement je Zähler, konnte das nicht. Die
Datenbank beendet dann eines der beiden Statements, und der Recorder
behandelt das wie jeden Speicherfehler: eine Warnung, und die
Aufzeichnung pausiert für diesen Prozess. Der unten beschriebene Versuch
ergab keinen Deadlock. Eine Sperre auf der Tabelle verzögert weiterhin
das Schreiben und damit das Ende des Requests oder, in einem lange
laufenden Prozess, den ausgehenden Request, der das Schreiben ausgelöst
hat. Ausgabe, die PHP noch puffert, erreicht den Client erst nach dem
Schreiben; ein Client oder Proxy mit kürzerem Timeout gibt den Request
deshalb auf. Das Schreiben setzt kein eigenes Sperr-Timeout, weil diese
Einstellung je Datenbank verschieden ist und die Verbindung ändern
würde, die sich die Anwendung teilt.

Abgelaufene Stunden entfernt der Befehl
:literal:`http-guard:statistics-prune` und, höchstens sechs auf einmal,
der Prozess, der den ersten Zähler einer Stunde speichert. Ein Request
führt kein :literal:`DELETE` ohne Grenze mehr aus. Mit :literal:`--all`
entfernt der Befehl jeden Zähler, zum Beispiel Hostnamen, die vor einem
Wechsel zu :literal:`hash` im Klartext aufgezeichnet wurden.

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
Rendering und Export. Diese Suite hat eine eigene Konfiguration,
:file:`Build/phpunit-backend.xml`, und ist nicht Teil der CI-Workflows:
Der PHPUnit-Job dort ist ein geteilter Workflow, der einen Befehl
ausführt, die Unit-Suite. Die CI deckt Zugriffskontrolle und Rendering
deshalb nur über Unit-Tests mit einer Ersatz-View und eine statische
Prüfung der Templates ab. Die Suite lief im Entwicklungscontainer auf
TYPO3 14.3 und 13.4 mit SQLite.

Die Unit-Tests der Statistik, der Auswertung und des Backend-Moduls liefen
außerdem gegen ein lokales PostgreSQL 16.15. Alle bestanden, bis auf zwei
Testsonden, die SQLite-Syntax verwenden. In einem Versuch auf diesem Server
schrieben sechs Prozesse gleichzeitig 9000 Stapel von 1 bis 120 Zählern, alle
für dieselben zwei Stunden, einmal mit 38004 neuen Zeilen und einmal gegen
eine Grenze von 300 Zeilen je Stunde und Art. Jede Entscheidung fand sich in
der Tabelle wieder, kein Schreibvorgang schlug fehl, und der Server
verzeichnete keinen Deadlock. Im ersten Lauf wies die Datenbank 310
:literal:`INSERT`-Statements ab, weil ein anderer Prozess einen ihrer Zähler
gerade angelegt hatte; zu diesen Zählern wurde stattdessen addiert. Unter der
Grenze endeten die beiden Arten bei 300 und 303 Zeilen mit Ziel, in einem
früheren Lauf bei 302 und 316, weil parallele Prozesse die Grenze ohne Sperre
prüfen. Kein Test lief gegen MySQL oder MariaDB, keiner gegen einen
Datenbank-Cluster und keiner unter Produktionslast. Die Läufe auf PostgreSQL
und der Versuch fanden auf einem früheren Stand dieser Änderung statt, bei dem
die Grenze je Stunde auch Zeilen ohne Ziel zählte, und wurden danach nicht
wiederholt.

Ein Mikro-Benchmark im Entwicklungscontainer (PHP 8.3.6, 81 Pakete) maß
5 bis 7 Mikrosekunden für das Aufzeichnen einer Entscheidung bei
Aufrufstapeln von 9 und 44 Ebenen. Das Schreiben von 200 neuen Zählern
dauerte etwa 2 Millisekunden auf SQLite im Arbeitsspeicher und etwa 9 auf
dem lokalen PostgreSQL; mit einem Statement je Zähler waren es etwa 17
und 60. Das Addieren zu 200 vorhandenen Zählern dauerte etwa 7
Millisekunden auf SQLite, so lange wie mit einzelnen Statements, und etwa
10 statt 27 auf PostgreSQL. Das Addieren zu einem vorhandenen Zähler, der
übliche Fall eines Web-Requests, wurde langsamer, weil es das Statement
verwendet, das auch mehrere Zähler bedient: etwa 0,09 Millisekunden statt
0,04 auf SQLite und etwa 0,4 statt 0,14 auf PostgreSQL. Der
PostgreSQL-Server lief auf derselben Maschine ohne synchrone
Schreibvorgänge auf die Platte. Das sind keine Produktionswerte.

.. _adr-0021-reassessment-trigger:

Anlass für eine Neubewertung
============================

Diese Entscheidung ist neu zu bewerten, wenn einzelne Requests im Backend
nachvollziehbar sein müssen, wenn ein zweiter Verbraucher den Aufrufer im
Entscheidungsereignis des Kerns benötigt oder wenn die Schreibvorgänge am
Prozessende in der Produktion messbar werden.
