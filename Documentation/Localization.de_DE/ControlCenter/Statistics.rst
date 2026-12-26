.. _control-center-storage:

===========================================
Aufgezeichnete Daten und ihre Einstellungen
===========================================

Der Guard zählt seine Entscheidungen in der Tabelle
:literal:`tx_nrhttpguard_decision_stat`. Eine Zeile enthält für eine Stunde die
Anzahl der Entscheidungen mit gleichem Aufrufer, Ziel, Schema, Port, Modus,
Ergebnis, Ursachencode, Profil und gleicher Adressklasse sowie den genauen
Zeitpunkt der ersten und der letzten.

.. _control-center-destinations:

Anzeigen, wohin Anfragen gehen
==============================

Standardmäßig zeigt das Modul keine Ziele. Der Guard ersetzt Hosts durch
Hashwerte (:literal:`logging.hostMode` ist :literal:`hash`), und ohne Schlüssel
speichert er gar keine: weder im Entscheidungsprotokoll noch in der Statistik.
Drei Wege ändern das:

.. list-table:: Drei Wege, Ziele aufzuzeichnen
    :header-rows: 1

    *   - Einstellung
        - Das Modul zeigt
        - Geeignet, wenn
    *   - :literal:`logging.hostMode` ist :literal:`plain` in der Policy
        - Hostnamen im Klartext, ebenso im Entscheidungsprotokoll
        - Hostnamen in dieser Installation keine personenbezogenen Daten sind
          oder die Verarbeitung dokumentiert ist.
    *   - :literal:`logging.hostHmacKeyEnv` nennt eine Umgebungsvariable mit
          einem Schlüssel
        - Pseudonyme. Sie stimmen mit denen im Entscheidungsprotokoll überein.
        - Log und Modul vergleichbar sein sollen, ohne Hostnamen zu speichern.
    *   - :literal:`statisticsDeriveDestinationKey` ist eingeschaltet
        - Pseudonyme mit einem Schlüssel, der aus dem Encryption Key von TYPO3
          abgeleitet ist. Das Entscheidungsprotokoll enthält weiterhin kein
          Ziel.
        - ein Pseudonym genügt und kein Schlüssel verwaltet werden soll.

Die Variable, die :literal:`logging.hostHmacKeyEnv` nennt, braucht jeder
PHP-Prozess. PHP-FPM gibt eine Variable des Servers nur weiter, wenn die
Konfiguration seines Pools eine Zeile wie
:literal:`env[HTTP_GUARD_KEY] = $HTTP_GUARD_KEY` enthält; siehe
:ref:`admin-setup-hmac`. Ein Prozess ohne die Variable zählt seine Anfragen ohne
ihr Ziel. Das Modul prüft das für den PHP-Prozess, der es anzeigt, und nennt
einen fehlenden Schlüssel bei den offenen Punkten.

Ein Pseudonym ist ein HMAC-SHA256-Wert mit Schlüssel. Er lässt sich nicht in
einen Hostnamen zurückverwandeln, aber wer den Schlüssel hat, kann einen Namen
prüfen: Das tut die Suche des Moduls bei einem vollständigen Hostnamen. Nach
einem Wechsel des Schlüssels passen neue Pseudonyme nicht mehr zu früheren.

.. _control-center-privacy:

Datenschutz
===========

Nicht gespeichert werden URLs, Pfade, Query-Strings, Header, Bodys,
Zugangsdaten, aufgelöste IP-Adressen und wer die Website besucht oder das
Backend benutzt hat.

Zwei Eigenschaften können dennoch einen Personenbezug herstellen:

*   **Hostnamen** können personenbezogene Daten sein, zum Beispiel eine
    Subdomain je Kunde oder die Adresse eines Webhooks, die jemand eingegeben
    hat.
*   **Zeitpunkte** sind auf die Sekunde genau. Enthält eine Stunde für eine
    Extension und ein Ziel nur eine Entscheidung, sagt die Zeile, wann genau
    diese Anfrage gesendet wurde, zum Beispiel direkt nach dem Absenden eines
    Formulars.

Auch Pseudonyme sind nicht anonym. Die Tabelle, ihre Exporte und die
Aufbewahrungsfrist gehören in das Verzeichnis der Verarbeitungstätigkeiten,
sobald sie personenbezogene Daten enthalten. Die Statistik nennt mehr Ziele als
das Entscheidungsprotokoll: Sie zählt auch erlaubte Entscheidungen, und weder
Stichprobe noch Ratenbegrenzung greifen.

Ein Zähler behält die Form, in der er aufgezeichnet wurde. Hostnamen im Klartext
bleiben nach einem Wechsel zu Pseudonymen oder nach dem Ausschalten von
:literal:`statisticsRecordDestinations` erhalten, bis die Aufbewahrungsfrist
abläuft. Das Modul weist darauf hin. Sofort entfernt sie
:literal:`http-guard:statistics-prune --all`. Der Befehl löscht alle Zähler.

.. _control-center-settings:

Extension-Einstellungen
=======================

Die Statistik wird in den Extension-Einstellungen konfiguriert, nicht in der
Policy des Guards: :guilabel:`System > Einstellungen > Extension Configuration`
in TYPO3 14.3, :guilabel:`Verwaltungswerkzeuge > Einstellungen > Extension
Configuration` in TYPO3 13.4. Sie beeinflusst nie eine Policy-Entscheidung.

Ein Schalter ist an bei :literal:`1`, :literal:`true`, :literal:`on` oder
:literal:`yes`, groß oder klein geschrieben. Jeder andere Wert schaltet ihn
aus, damit ein Tippfehler nie mehr aufzeichnet als beabsichtigt. Eine fehlende
Einstellung hat ihren Standardwert.

.. confval:: statisticsEnabled
    :name: control-center-statistics-enabled
    :type: boolean
    :default: false

    Policy-Entscheidungen aufzeichnen. Bis zum Einschalten wird nichts
    aufgezeichnet. Nach dem Ausschalten zeigt das Modul weiterhin, was zuvor
    aufgezeichnet wurde, und ein laufender Worker zeichnet bis zu seinem
    Neustart weiter auf.

.. confval:: statisticsRecordDestinations
    :name: control-center-statistics-record-destinations
    :type: boolean
    :default: true

    Ziele in der Form aufzeichnen, die :ref:`control-center-destinations`
    beschreibt. Ist die Einstellung ausgeschaltet, wird kein Ziel aufgezeichnet,
    in keiner Form.

.. confval:: statisticsDeriveDestinationKey
    :name: control-center-statistics-derive-destination-key
    :type: boolean
    :default: false

    Pseudonyme mit einem Schlüssel aufzeichnen, der aus dem Encryption Key von
    TYPO3 abgeleitet ist. Das gilt, wenn :literal:`logging.hostMode`
    :literal:`hash` ist und der Schlüssel aus :literal:`logging.hostHmacKeyEnv`
    nicht gesetzt ist.

.. confval:: statisticsRetentionDays
    :name: control-center-statistics-retention-days
    :type: integer
    :default: 30

    Tage, nach denen Zähler entfernt werden, von 1 bis 730. Eine ganze Zahl
    außerhalb dieses Bereichs wird auf ihn angehoben oder gesenkt, jeder andere
    Wert fällt auf den Standardwert zurück. Das Modul zeigt höchstens 30 Tage;
    ältere Zähler stehen nur in der Tabelle.

.. confval:: statisticsMaxRowsPerHour
    :name: control-center-statistics-max-rows-per-hour
    :type: integer
    :default: 500

    Zeilen einer Stunde, die ihr Ziel behalten, von 50 bis 20000: einmal für
    erlaubte Entscheidungen und einmal für alle anderen. Siehe
    :ref:`control-center-limits`.

.. _control-center-retention:

Abgelaufene Zähler entfernen
============================

Diesen Befehl täglich ausführen, mit cron oder mit dem Scheduler-Task
:guilabel:`Execute console commands`:

.. code-block:: bash
    :caption: Zähler entfernen, die älter als die Aufbewahrungsfrist sind

    vendor/bin/typo3 http-guard:statistics-prune

Ohne den Befehl werden abgelaufene Zähler nur entfernt, während neue
aufgezeichnet werden, und höchstens sechs Stunden davon je Stunde. Für den
laufenden Betrieb genügt das. Wird die Aufbewahrungsfrist von 30 Tagen auf einen
Tag gekürzt, dauert es etwa sechs Tage.

Der Befehl entfernt auch Zähler, die mehr als einen Tag in der Zukunft liegen.
Sie stammen von einem Server, dessen Uhr vorging. Keine Ansicht zählt sie mit,
und nichts anderes entfernt sie.

.. list-table:: Optionen und Ergebnisse
    :header-rows: 1

    *   - Aufruf
        - Bedeutung
    *   - :literal:`--days 7`
        - Für diesen Lauf 7 Tage statt der Einstellung verwenden, von 1 bis
          730.
    *   - :literal:`--all`
        - Jeden Zähler entfernen, auch die der laufenden Stunde.
    *   - Exitcode 0
        - Fertig. Der Befehl gibt eine Zeile JSON aus;
          :literal:`removedCounters` enthält die Anzahl der entfernten Zeilen.
    *   - Exitcode 2
        - :literal:`--days` ist keine ganze Zahl von 1 bis 730 oder wurde mit
          :literal:`--all` kombiniert.
    *   - Exitcode 3
        - Die Tabelle ließ sich nicht ändern, zum Beispiel weil sie noch nicht
          existiert.

Bevor die Extension entfernt oder durch eine Version ohne Schaltzentrale ersetzt
wird, den Befehl mit :literal:`--all` ausführen. Danach bietet der
Datenbankvergleich an, die Tabelle zu löschen.

.. _control-center-limits:

Obergrenzen
===========

Obergrenzen halten die Tabelle klein, wenn jemand die Website dazu bringt,
Anfragen an viele Hosts zu senden. Ist eine erreicht, zählen weitere
Entscheidungen ohne Hostname und Port als „Weitere Ziele“. Die Obergrenzen
gelten getrennt für erlaubte und für alle anderen Entscheidungen. Viele erlaubte
Anfragen können einen Verstoß deshalb nicht verdrängen.

.. list-table:: Obergrenzen und ihre Wirkung
    :header-rows: 1

    *   - Obergrenze
        - Wirkung
    *   - 200 Zähler mit Ziel je Prozess und Art
        - Weitere werden zusammengefasst. Ab 400 Zählern werden neue bis zum
          nächsten Schreiben nicht gezählt.
    *   - :literal:`statisticsMaxRowsPerHour` Zeilen mit Ziel je Stunde und Art
        - Weitere werden zusammengefasst. Ab dem Doppelten werden neue Zeilen
          nicht gespeichert. Prozesse, die im selben Moment schreiben, sehen die
          neuen Zeilen der anderen nicht und können die Obergrenze um diese
          überschreiten.
    *   - 20000 Zähler je Ansicht
        - Eine Ansicht liest zuerst trotzdem gesendete, dann blockierte, dann
          erlaubte Anfragen, jeweils die größten Zähler zuerst. Gibt es mehr,
          weisen Ansicht und Export darauf hin, dass die Auswertung gekürzt
          ist.

.. _control-center-size:

Größe der Tabelle
-----------------

Eine Stunde belegt höchstens viermal :literal:`statisticsMaxRowsPerHour` Zeilen.
Nur Prozesse, die im selben Moment schreiben, können das überschreiten. Mit den
Standardwerten sind das 1,44 Millionen Zeilen für 30 Tage; üblich sind wenige
Zeilen je Stunde. Soll die Tabelle kleiner bleiben,
:literal:`statisticsMaxRowsPerHour` oder :literal:`statisticsRetentionDays`
senken.

.. _control-center-writes:

Wann Zähler geschrieben werden
==============================

*   Ein Prozess, also ein Webaufruf oder ein Befehl, sammelt seine Zähler im
    Speicher und schreibt sie am Ende. Läuft er länger, schreibt er sie alle
    fünf Minuten mit der nächsten Entscheidung, ein Messenger-Worker auch
    zwischen zwei Nachrichten. Ein Prozess, der abgebrochen wird oder sein
    Speicherlimit überschreitet, verliert, was er noch nicht geschrieben hat.
    Kein Log-Eintrag nennt diesen Verlust.
*   Im Regelfall endet ein Webaufruf mit einem :literal:`UPDATE`. Ein neuer
    Zähler braucht vier Datenbankabfragen.
*   Prozesse, die im selben Moment zu denselben Zählern addieren, warten kurz
    aufeinander. Beendet die Datenbank eine Abfrage wegen eines Deadlocks, wird
    sie einmal wiederholt.
*   Zähler werden nie innerhalb einer offenen Datenbanktransaktion des
    aufrufenden Codes geschrieben. Endet ein Prozess mit offener Transaktion,
    gehen sie verloren. Ausgenommen ist eine Transaktion, die der Code mit
    reinem SQL begonnen hat: Der Treiber :literal:`mysqli` meldet sie nicht,
    SQLite erst ab PHP 8.4.
*   Eine Sperre auf der Tabelle, zum Beispiel während eines Backups, verzögert
    das Ende des Webaufrufs, bis die Sperre aufgehoben ist oder die Datenbank
    das Warten abbricht.
*   Schlägt das Schreiben fehl, pausiert die Aufzeichnung für 15 Minuten, bei
    einem Webaufruf also bis zu seinem Ende. Eine Warnung im TYPO3-Log nennt die
    Klasse der Exception und die Zahl der Entscheidungen, die bei diesem
    Schreiben verloren gingen. Entscheidungen während der Pause werden nicht
    gezählt, und kein Log-Eintrag nennt ihre Zahl. Eine Anfrage scheitert nie an
    der Statistik.
*   Entscheidungen, die aus einem anderen Grund nicht gezählt werden konnten,
    meldet die Warnung „HTTP Guard decision statistics are incomplete“ mit
    ihrer Zahl.
