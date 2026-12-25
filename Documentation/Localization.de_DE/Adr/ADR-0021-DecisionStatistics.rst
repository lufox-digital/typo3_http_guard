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

Betreiber wollen sehen, welche Extensions ausgehende Anfragen verursachen,
wohin die Anfragen gehen und welche an der Policy scheitern. Das
Entscheidungsprotokoll aus :ref:`adr-0012` beantwortet das nicht: Erlaubte
Entscheidungen werden nur als Stichprobe protokolliert, für Ablehnungen gilt
eine Ratenbegrenzung, ein Ereignis nennt die aufrufende Extension nicht, und ein
Log lässt sich aus dem Backend nicht abfragen.

Was immer die Frage beantwortet, läuft bei jeder ausgehenden Anfrage mit. Es
darf keine Policy-Entscheidung ändern, keine Anfrage scheitern lassen, nicht
unbegrenzt wachsen und nicht mehr über eine Anfrage speichern, als das
Entscheidungsprotokoll darf. Der Sicherheitskern in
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
    Prozess, also je Webaufruf oder Kommandozeilenaufruf, in einer
    Shutdown-Funktion, die er bei seiner Erzeugung registriert, oder in
    einem lange laufenden Prozess mit der ersten Entscheidung nach fünf
    Minuten. Eine Entscheidung, die nach dem Lauf der Shutdown-Funktion
    fällt, wird sofort geschrieben, und Entscheidungen, die das
    abschließende Schreiben selbst auslöst, werden mit bis zu zwei
    weiteren Schreibvorgängen geschrieben. Der Recorder wirft nie eine
    Exception. Nach einem fehlgeschlagenen Schreiben pausiert die Aufzeichnung
    für 15 Minuten, und eine Warnung wird protokolliert. Ein Worker, der auf
    Nachrichten wartet, trifft keine Entscheidung; ein Listener speichert seine
    Zähler deshalb zwischen zwei Nachrichten. Der Recorder protokolliert, wie
    viele Entscheidungen er nicht zählen konnte: den ersten Verlust mit dem
    nächsten Schreiben, spätere am Ende des Prozesses.
*   Die Aufzeichnung ist aus, bis ein Administrator die Extension-Einstellung
    :literal:`statisticsEnabled` einschaltet. Die Zähler können sich auf
    Personen beziehen; eine Installation oder ein Update darf deshalb nicht von
    selbst damit beginnen, sie zu speichern.
*   Der Speicher ist eine Tabelle stündlicher Zähler. Ein Zähler ist durch
    Aufrufer, Zielkennung, Schema, Port, Modus des Guards, Entscheidung,
    Ursachencode, Profil und Adressklasse bestimmt. URLs, Pfade, Header,
    Bodys, aufgelöste Adressen und Korrelationskennungen werden nicht
    gespeichert.
*   Verbindungen eines Verbindungsprofils (:ref:`adr-0019`) zählen in
    derselben Tabelle, mit dem Schema und dem Profil, die die Policy nennt. Sie
    brauchen keine eigene Spalte: Die IDs von Endpunkt- und
    Verbindungsprofilen überschneiden sich nie, und die Schemas unterscheiden
    beide. Die Bewertungen von :literal:`http-guard:policy-check` und
    :literal:`http-guard:connection-check` werden nicht gezählt, weil dabei
    nichts gesendet wird.
*   Die Zielkennung folgt :literal:`logging.hostMode`. Im Modus
    :literal:`hash` ohne konfigurierten Schlüssel speichert das
    Entscheidungsprotokoll kein Ziel, und die Statistik speichert ebenfalls
    keines. Die Extension-Einstellung
    :literal:`statisticsDeriveDestinationKey`, standardmäßig aus, leitet
    stattdessen einen Schlüssel aus dem Encryption Key von TYPO3 ab; die
    Statistik enthält dann ein Pseudonym, das das Protokoll nicht
    enthält. Die Statistik speichert das Ziel jeder Entscheidung, auch der
    erlaubten Entscheidungen, von denen das Protokoll keine Stichprobe
    nimmt, und der Ablehnungen jenseits seiner Ratenbegrenzung. Ein Zähler
    behält die Form, in der er aufgezeichnet wurde: Im Klartext
    aufgezeichnete Hostnamen bleiben nach einem Wechsel zu
    :literal:`hash`, bis die Aufbewahrungsfrist sie entfernt. Das Modul
    weist darauf hin, und der Befehl zum Aufräumen entfernt mit
    :literal:`--all` alle Zähler.
*   Jede Dimension ist begrenzt. Erlaubte Entscheidungen sind getrennt von
    allen anderen begrenzt, damit erlaubte Anfragen den Platz der
    Entscheidungen, die gegen die Policy verstießen, nicht aufbrauchen können.
    Jede der beiden Arten hat 200 Zähler mit Ziel je Prozess und 400 insgesamt
    zwischen zwei Schreibvorgängen sowie eine konfigurierbare Zahl von Zeilen
    mit Ziel je Stunde und insgesamt das Doppelte davon. Zähler ohne Ziel
    verbrauchen den Platz der Zähler mit Ziel nicht. Für alle Zähler gelten
    eine Aufbewahrungsfrist und die Grenze von 20000 Zählern je Auswertung.
    Jenseits einer Grenze entfallen zuerst Ziel und Port, dann der Zähler.
*   Der Aufrufer wird zum Zeitpunkt der Entscheidung aus dem Aufrufstapel
    abgeleitet. Das ist eine Heuristik mit dokumentierten Grenzen.
*   Der Recorder fordert die Datenbankverbindung erst an, wenn er schreibt.
    TYPO3 erzeugt keine Verbindungen, solange die Dateien
    :file:`ext_localconf.php` und das TCA geladen werden, und eine Extension
    kann schon dabei eine Anfrage senden.
*   Die Einstufung des Risikos entsteht beim Rendern einer Ansicht aus der
    dokumentierten Tabelle der Befunde und Stufen
    (:ref:`control-center-risk`): Der schwerste Befund entscheidet. Sie wird
    nicht gespeichert.
*   Das Backend-Modul zeigt nur an: Es ändert weder die Policy noch einen
    Zähler. Es speichert nur den Zeitraum, den jemand gewählt hat, bei den
    übrigen Moduleinstellungen dieses Kontos. Es ist Administratoren
    vorbehalten, wird auf dem Server mit Fluid gerendert und lädt weder
    eigenes JavaScript noch externe Dateien. Die Pakete für Backend und Fluid
    bleiben optional.

.. _adr-0021-alternatives:

Betrachtete Alternativen
========================

*   **Das Entscheidungsprotokoll auswerten:** bewusst Stichprobe und
    Ratenbegrenzung, nicht abfragbar und ohne Aufrufer.
*   **Eine Zeile je Entscheidung speichern:** wächst mit dem Verkehr,
    braucht einen Schreibvorgang je Entscheidung und hält mehr Details
    fest, als ein Überblick braucht.
*   **Bei jeder Entscheidung in die Datenbank schreiben:** Jede Anfrage
    wartet dann auf die Datenbank und ist von deren Fehlern betroffen.
*   **Den Aufrufer in das Entscheidungsereignis des Kerns aufnehmen:** Die
    Paketzuordnung ist TYPO3-spezifisch, und das Ereignis ist ein
    öffentlicher Vertrag des Kerns.
*   **In einem Cache-Backend zählen:** nicht dauerhaft, wird mit den Caches
    geleert und ist nicht in jeder Installation abfragbar vorhanden.
*   **Ungeschützte Verbindungen erkennen:** Code, der die geschützten
    Clients umgeht, erzeugt keine Entscheidung. Ihn zu finden erfordert
    statische Analyse oder Netzwerküberwachung; beides leistet diese
    Extension nicht.
*   **Risiko als Summe von Punkten:** Viele harmlose Anfragen wögen schwerer
    als ein ernster Befund, und an der Zahl wäre nicht abzulesen, was zu tun
    ist.
*   **Dashboard-Widgets:** einer Folgearbeit überlassen; sie brächten eine
    Abhängigkeit von :literal:`typo3/cms-dashboard`.

.. _adr-0021-consequences:

Folgen
======

Die Zahlen zählen Entscheidungen, nicht Anfragen, und sind eine
Untergrenze: Ein hart beendeter Prozess verliert seine Zähler, und Zähler
jenseits einer Grenze werden zusammengefasst oder verworfen. Das TYPO3-Log
nennt, wie viele Entscheidungen ein Prozess verloren hat, außer für einen
hart beendeten Prozess, für Entscheidungen nach einem fehlgeschlagenen Schreiben
und für einen Prozess, dessen Recorder erst entsteht, nachdem PHP seine
Shutdown-Funktionen ausgeführt hat. Anfragen am Guard vorbei und Anfragen
im Modus :literal:`disabled` erscheinen nicht. Die Zuordnung kann die falsche
Extension nennen. Das Handbuch nennt diese Grenzen unter
:ref:`control-center-scope`.

Installationen benötigen für die neue Tabelle eine Aktualisierung des
Datenbankschemas, zum Beispiel mit
:literal:`vendor/bin/typo3 extension:setup`. Fehlt sie bei
eingeschalteter Aufzeichnung, pausiert diese je Prozess nach einer
protokollierten Warnung; jeder Webaufruf, der eine Policy-Entscheidung auslöst,
fügt dem TYPO3-Log also eine Warnung hinzu.

Jeder Prozess, der Policy-Entscheidungen ausgelöst hat, endet mit wenigen
Statements. Ein Zähler, der schon existiert, braucht ein :literal:`UPDATE`;
das ist der übliche Fall eines Webaufrufs. Sonst braucht jede Stunde eine
Abfrage der vorhandenen Zähler, ein :literal:`UPDATE` für bis zu 50 von ihnen,
ein :literal:`COUNT`, wenn ein Zähler neu ist, und ein :literal:`INSERT` für
bis zu 50 neue Zähler; ein einzelner Zähler, der sich als neu erweist, kostet
zusätzlich das erste :literal:`UPDATE`. Der Prozess, der den ersten Zähler
einer Stunde speichert, liest danach die älteste gespeicherte Stunde und
löscht höchstens sechs abgelaufene Stunden. Neue Zähler werden in der
Reihenfolge ihrer Schlüssel eingefügt. Hat ein anderer Prozess einen Zähler
inzwischen angelegt, wird stattdessen zu ihm addiert. Es wird nichts
geschrieben, solange der aufrufende Code auf dieser Verbindung eine Transaktion
offen hält: Die Zähler warten im Arbeitsspeicher, sodass sie weder Sperren bis
zum Ende dieser Transaktion halten noch ein fehlschlagendes Statement sie
abbrechen kann.

Zwei Prozesse, die mehrere Zeilen ändern, können sich gegenseitig blockieren,
wenn die Datenbank diese Zeilen für jeden in anderer Reihenfolge sperrt. MariaDB
und MySQL finden die Zeilen über den Primärschlüssel und damit immer in der
Reihenfolge der Schlüssel, und SQLite lässt nur einen Prozess zur selben Zeit
schreiben. PostgreSQL wählt für jedes :literal:`UPDATE`, wie es die Zeilen
findet. Oft nimmt es sie so, wie sie in der Tabelle liegen, und jedes
:literal:`UPDATE` ändert diese Reihenfolge. Auf PostgreSQL sperrt der Recorder
mehrere Zähler deshalb zuerst mit :literal:`SELECT … FOR UPDATE` in der
Reihenfolge ihrer Schlüssel und addiert in derselben Transaktion zu ihnen. Kein
anderes Statement des Recorders läuft in einer Transaktion. Ein einzelner
Zähler, der übliche Fall eines Webaufrufs, braucht diese Sperre nicht.

Beendet die Datenbank ein Statement trotzdem wegen eines Deadlocks und rollt es
zurück, führt der Recorder es noch einmal aus. Einen zweiten Deadlock behandelt
er wie jedes andere fehlgeschlagene Schreiben: eine Warnung, und die
Aufzeichnung pausiert. In Versuchen mit 16 Prozessen und je 6.400
Schreibvorgängen endeten so acht Statements in vier Versuchen auf MySQL 8.4.13
und sechs in zwei Versuchen auf MariaDB 12.3.4. Nach der Wiederholung waren alle
156.567 Entscheidungen jedes Versuchs gespeichert.

Eine Sperre auf der Tabelle verzögert weiterhin das Schreiben und damit das Ende
des Webaufrufs oder, in einem lange laufenden Prozess, die ausgehende Anfrage,
die das Schreiben ausgelöst hat. Ausgabe, die PHP noch puffert, erreicht den
Client erst nach dem Schreiben; ein Client oder Proxy mit kürzerem Timeout
bricht den Webaufruf deshalb ab. Das Schreiben setzt kein eigenes Sperr-Timeout,
weil diese Einstellung je Datenbank verschieden ist und die Verbindung ändern
würde, die auch die Anwendung verwendet.

Abgelaufene Stunden entfernt der Befehl
:literal:`http-guard:statistics-prune` und, höchstens sechs auf einmal,
der Prozess, der den ersten Zähler einer Stunde speichert. Ein Webaufruf
führt nie ein :literal:`DELETE` ohne Grenze aus. Mit :literal:`--all`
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
Rendering, Export und eine Anfrage, die eine Extension sendet, während ihre
:file:`ext_localconf.php` geladen wird. Diese Suite hat eine eigene
Konfiguration, :file:`Build/phpunit-backend.xml`. Die CI führt sie nach der
Unit-Suite mit SQLite aus, mit jeder PHP- und TYPO3-Version ihrer Matrix, und je
einmal auf dem MySQL- und dem PostgreSQL-Server ihres Runners. In einem der
Tests addieren acht Prozesse zu denselben Zählern. Ein anderer zeigt auf
PostgreSQL, dass ein Prozess, der auf einen Zähler wartet, keinen sperrt, der in
der Reihenfolge der Schlüssel später kommt.

Dieselbe Suite bestand auf lokalen Servern: MariaDB 10.11.14, MySQL 8.0.46 und
PostgreSQL 16.15. In Lastversuchen auf diesen Servern schrieben viele Prozesse
ohne Pause in dieselbe Stunde, je dreimal: 48 Prozesse 40-mal mit 50 von 4.000
Zählern, während ein weiterer Prozess 9.600 abgelaufene Zeilen entfernte; 16
Prozesse 20-mal mit 300 von 3.000 Zählern gegen eine Obergrenze von 200 Zeilen;
und 24 Prozesse 200-mal mit drei von sechs Zählern. Die ersten beiden
speicherten in jedem Lauf rund 287.000 Entscheidungen, der dritte 42.789. Kein
Schreibvorgang schlug fehl. In einem Lauf wurden 39 Entscheidungen verworfen,
weil die Stunde voll war. Wegen eines Deadlocks beendete PostgreSQL kein
Statement, MariaDB eines und MySQL zwei.

Ohne die Sperre in der Reihenfolge der Schlüssel waren dieselben Versuche auf
PostgreSQL gescheitert. Es beendete bis zu 139 Statements in einem Lauf, jedes
erst nach der Sekunde, die der Server wartet, bevor er nach einem Deadlock
sucht, und bis zu 11.721 Entscheidungen eines Laufs gingen verloren. Der dritte
Versuch war nach 280 Sekunden nicht fertig; mit der Sperre dauert er etwa 3
Sekunden. Frühere Versuche auf PostgreSQL 16.15 und 17.11 hatten keinen Deadlock
verzeichnet.

Parallele Prozesse prüfen die Obergrenze je Stunde ohne Sperre. Im Versuch gegen
eine Obergrenze von 200 endete die Stunde deshalb mit 1.225 bis 2.391 statt
höchstens 800 Zeilen. Kein Test lief gegen einen Datenbank-Cluster oder unter
Produktionslast.

Ein Mikro-Benchmark im Entwicklungscontainer (PHP 8.3.6, 81 Pakete) maß
5 bis 7 Mikrosekunden für das Aufzeichnen einer Entscheidung bei
Aufrufstapeln von 9 und 44 Ebenen. Das Schreiben von 200 neuen Zählern
dauerte etwa 2 Millisekunden auf SQLite im Arbeitsspeicher und etwa 9 auf
dem lokalen PostgreSQL; mit einem Statement je Zähler waren es etwa 17
und 60. Das Addieren zu 200 vorhandenen Zählern dauerte etwa 7
Millisekunden auf SQLite, so lange wie mit einzelnen Statements, und etwa
10 statt 27 auf PostgreSQL. Das Addieren zu einem vorhandenen Zähler, der
übliche Fall eines Webaufrufs, wurde langsamer, weil es das Statement
verwendet, das auch mehrere Zähler bedient: etwa 0,09 Millisekunden statt
0,04 auf SQLite und etwa 0,4 statt 0,14 auf PostgreSQL. Die Sperre auf
PostgreSQL kam später hinzu und kostet 3 bis 4 Millisekunden mehr bei 200
Zählern und etwa 0,3 bei dreien. Der PostgreSQL-Server lief auf derselben
Maschine ohne synchrone Schreibvorgänge auf die Platte. Das sind keine
Produktionswerte.

.. _adr-0021-reassessment-trigger:

Anlass für eine Neubewertung
============================

Diese Entscheidung ist neu zu bewerten, wenn einzelne Anfragen im Backend
nachvollziehbar sein müssen, wenn ein zweiter Verbraucher den Aufrufer im
Entscheidungsereignis des Kerns benötigt oder wenn die Schreibvorgänge am
Prozessende in der Produktion messbar werden.
