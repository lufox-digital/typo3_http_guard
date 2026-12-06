.. _control-center:

==============
Schaltzentrale
==============

Das Backend-Modul :guilabel:`HTTP Guard` zeigt, wie der Guard über
ausgehende HTTP-Requests entschieden hat: wie viele erlaubt oder blockiert
wurden, welche Extension oder welches Paket sie ausgelöst hat, an welche
Ziele sie gerichtet waren, warum Requests an der Policy scheiterten und
welche Endpunktprofile verwendet werden. Ein Risikoindikator ordnet, was
zuerst angesehen werden sollte.

Das Modul liest nur. Es ändert weder die Policy noch einen Request. Es
steht ausschließlich Backend-Administratoren zur Verfügung und liegt im
Modulmenü unter :guilabel:`System > HTTP Guard`.

.. _control-center-scope:

Was das Modul wissen kann und was nicht
=======================================

Dieser Abschnitt gehört vor jede Schlussfolgerung aus den Zahlen.

Datenquelle
    Das Modul liest Zähler von **Policy-Entscheidungen**. Eine Entscheidung
    wird jedes Mal gezählt, wenn der Guard einen Request bewertet, der durch
    einen geschützten Client läuft: den registrierten
    :php:`RequestFactory`-Pfad, gebundene Endpunkt-Clients und Public
    Fetch. Jede Entscheidung wird gezählt. Stichprobe und Drosselung des
    Entscheidungslogs (:ref:`configuration-logging`) gelten für die Zähler
    nicht.

Entscheidungen sind keine Requests
    Ein Request kann zu mehreren Entscheidungen führen, zum Beispiel wenn
    einem Redirect gefolgt wird. Das Modul spricht deshalb durchgehend von
    „Entscheidungen“.

Code am Guard vorbei bleibt unsichtbar
    Direkte cURL-Aufrufe, Sockets, Stream-Wrapper und HTTP-Clients fremder
    SDKs, die nicht von den geschützten Factories erzeugt werden, werden
    nicht bewertet und deshalb nicht gezählt. Das Modul **kann ungeschützte
    Verbindungen nicht erkennen**. Eine Extension, die in der Liste fehlt,
    hat entweder nichts gesendet oder am Guard vorbei gesendet.
    :ref:`security-coverage` nennt, was abgedeckt ist.

Im Modus disabled wird nichts aufgezeichnet
    Im Modus :literal:`disabled` werden Requests nicht geprüft. Im Modus
    :literal:`observe` werden Policy-Verstöße aufgezeichnet und der Request
    trotzdem gesendet; das Modul nennt diese Entscheidungen „nicht
    blockiert“.

Diagnosen werden nicht gezählt
    Bewertungen durch :literal:`http-guard:policy-check` sind Diagnosen,
    keine Requests, und bleiben außen vor.

Die Zuordnung ist eine Heuristik
    Die Extension, der eine Entscheidung zugeordnet wird, ergibt sich aus
    dem PHP-Aufrufstapel. :ref:`control-center-attribution` erklärt die
    Regeln und wo sie danebenliegen.

Der Risikoindikator ist eine Sortierhilfe
    Er ergibt sich allein aus den aufgezeichneten Entscheidungen. Er
    beweist keine Schwachstelle, und ein niedriger Wert beweist nicht, dass
    eine Extension sicher ist. Siehe :ref:`control-center-risk`.

Die Zahlen sind eine Untergrenze
    Zähler liegen im Arbeitsspeicher und werden geschrieben, wenn der
    Web-Request oder der Kommandozeilenaufruf endet. Ein Prozess, der hart
    beendet wird, verliert seine Zähler, und Zähler jenseits der
    dokumentierten Grenzen werden zusammengefasst oder verworfen. Siehe
    :ref:`control-center-storage`.

.. _control-center-setup:

Voraussetzungen und Aktivierung
===============================

Das Modul benötigt die Core-Pakete :literal:`typo3/cms-backend` und
:literal:`typo3/cms-fluid`. HTTP Guard setzt sie nicht voraus: Ohne sie
arbeiten Guard und Aufzeichnung wie zuvor, nur das Modul fehlt.

Nach Installation oder Update der Extension:

1.  Datenbankschema aktualisieren, entweder über
    :guilabel:`Admin Tools > Maintenance > Analyze Database Structure` oder
    mit dem Befehl :literal:`extension:setup`. Dabei entsteht die Tabelle
    :literal:`tx_nrhttpguard_decision_stat`.
2.  Alle Caches leeren.
3.  :guilabel:`System > HTTP Guard` als Administrator öffnen.

Die Aufzeichnung ist standardmäßig eingeschaltet. Solange die Tabelle
fehlt, scheitert jeder Web-Request und jeder Kommandozeilenaufruf, der
eine Policy-Entscheidung auslöst, einmal daran, seine Zähler zu
speichern. Er schreibt eine Warnung in das TYPO3-Log und pausiert die
Aufzeichnung für seine restliche Laufzeit. Requests und
Policy-Entscheidungen sind davon nicht betroffen. Das Modul zeigt dann
den Hinweis „Statistiktabelle nicht verfügbar“. Das Schema sollte bald
nach der Installation aktualisiert werden, damit es bei wenigen Warnungen
bleibt.

.. _control-center-views:

Ansichten
=========

Alle Ansichten teilen eine Zeitraumauswahl: die letzten 24 Stunden,
7 Tage oder 30 Tage. Zeiten werden in der Zeitzone des Servers angezeigt.

.. list-table:: Ansichten des Moduls
    :header-rows: 1

    *   - Ansicht
        - Inhalt
    *   - :guilabel:`Übersicht`
        - Zustand des Guards (Modus, Policy-Revision, Warnungen der
          Diagnose :literal:`doctor`), Entscheidungen der drei Zeiträume,
          ein Diagramm der Entscheidungen im Zeitverlauf, die fünf
          Extensions und die fünf Ziele mit dem höchsten Risikoindikator,
          die fünf häufigsten Reason-Codes und der Zustand des
          Statistikspeichers.
    *   - :guilabel:`Extensions`
        - Eine Zeile je Aufrufer: Risikoindikator mit seinen Faktoren,
          Entscheidungen, blockierte und nicht blockierte Entscheidungen,
          ohne TLS gesendete Entscheidungen, ohne Endpunktprofil gesendete
          Entscheidungen, Anzahl der Ziele und Zeitpunkt der letzten
          Entscheidung.
    *   - :guilabel:`Ziele`
        - Eine Zeile je Zielhost, so wie er aufgezeichnet wird (siehe
          :ref:`control-center-privacy`), mit denselben Zahlen und den
          Endpunktprofilen, die den Host nennen.
    *   - :guilabel:`Ablehnungen`
        - Entscheidungen, die an der Policy scheiterten, gruppiert nach
          Reason-Code, mit den beteiligten Adressklassen und Extensions.
          Die Reason-Codes sind unter :ref:`operations-reasons` erklärt.
    *   - :guilabel:`Endpunktprofile`
        - Die konfigurierten Endpunktprofile mit Verantwortlichem, Zweck,
          Review-Datum, Ablauf und den für sie aufgezeichneten
          Entscheidungen. Markiert werden Profile, die im Zeitraum nicht
          verwendet wurden, abgelaufen sind, bald ablaufen oder deren
          Review überfällig ist, ebenso Profilkennungen, die aufgezeichnet
          wurden, aber nicht mehr konfiguriert sind.

Die vier Listenansichten zeigen 25 Zeilen je Seite und lassen sich nach
ihren Kennzahlen und nach Namen sortieren. Jede bietet die Filter, die zu
ihr passen: einen Suchbegriff in jeder Ansicht, die Entscheidung in
Extensions, Ziele und Ablehnungen, den Risikoindikator in Extensions und
Ziele sowie die Extension in Ziele, Ablehnungen und Endpunktprofile.

Die Suche nach einem Ziel findet Teile des Hostnamens. Bei
pseudonymisierten Zielen findet sie den exakten Hostnamen, die ersten
sechs oder mehr Zeichen der Kennung oder einen Teil der Kennung eines
Endpunktprofils, das den Host nennt.

.. _control-center-export:

CSV-Export
----------

Jede Listenansicht exportiert alle Zeilen des aktuellen Filters und der
aktuellen Sortierung als CSV: UTF-8 ohne Byte Order Mark, jedes Feld in
Anführungszeichen, Zeilenende CRLF, Spaltennamen unabhängig von der
Backend-Sprache auf Englisch. Ein Feld, das eine Tabellenkalkulation als
Formel lesen würde (es beginnt mit :literal:`=`, :literal:`+`,
:literal:`-` oder :literal:`@`, oder mit Tabulator, Wagenrücklauf oder
Zeilenvorschub), erhält einen vorangestellten Apostroph. Der Export ist ein GET-Request,
der wie jeder Modullink durch das Routen-Token des Backends geschützt ist.

.. _control-center-risk:

Risikoindikator
===============

Jede Extension und jedes Ziel erhält einen Wert von 0 bis 100 und eine
Stufe. Der Wert ist die Summe der zutreffenden Faktoren, begrenzt auf 100.
Ein Faktor zählt einmal, gleichgültig wie viele Entscheidungen ihn
stützen; die Entscheidungen stehen als Beleg neben dem Faktor. Ein Faktor
wiegt schwerer, wenn mindestens ein solcher Request gesendet wurde, was im
Modus observe geschieht, als wenn jeder blockiert wurde.

.. list-table:: Risikofaktoren und ihre Punkte
    :header-rows: 1

    *   - Faktor
        - Grundlage
        - Punkte, wenn alle blockiert wurden
        - Punkte, wenn mindestens einer gesendet wurde
    *   - Cloud-Metadaten- oder Plattformadresse als Ziel
        - Reason :literal:`address_forbidden` mit Adressklasse
          :literal:`metadata_hard_deny` oder :literal:`platform_hard_deny`
        - 50
        - 80
    *   - Interne Netzadresse als Ziel
        - Reason :literal:`address_forbidden` mit Adressklasse
          :literal:`loopback`, :literal:`link_local`,
          :literal:`private_ipv4`, :literal:`unique_local_ipv6`,
          :literal:`shared_cgnat` oder :literal:`mixed`
        - 30
        - 55
    *   - Andere verbotene Adresse als Ziel
        - Reason :literal:`address_forbidden` mit jeder anderen Adressklasse
        - 15
        - 30
    *   - Endpunktprofil oder Redirect-Regel verletzt
        - Reasons :literal:`endpoint_mismatch`, :literal:`grant_invalid`,
          :literal:`redirect_forbidden`, :literal:`authority_mismatch`
        - 15
        - 30
    *   - Ungültiges Ziel oder verbotenes Scheme
        - Reasons :literal:`invalid_target`, :literal:`scheme_forbidden`
        - 15
        - 25
    *   - Nicht unterstützte Request-Option, Proxy oder Transport
        - Reasons :literal:`option_forbidden`, :literal:`proxy_unsupported`,
          :literal:`transport_unsupported`
        - 10
        - 20
    *   - DNS-Auflösung nicht überprüfbar
        - Reasons :literal:`resolution_unverified`,
          :literal:`resolution_limit`
        - 10
        - 20
    *   - Guard-Konfiguration ungültig
        - Reason :literal:`configuration_invalid`
        - 10
        - 20
    *   - Requests ohne TLS gesendet
        - Entscheidungen für :literal:`http://`-Ziele, nach denen der
          Request gesendet wurde
        - keine
        - 20
    *   - Requests ohne Endpunktprofil gesendet
        - Entscheidungen nur unter der allgemeinen Policy, nach denen der
          Request gesendet wurde
        - keine
        - 10
    *   - Viele verschiedene Ziele
        - 20 oder mehr aufgezeichnete Ziele, gleich mit welcher Entscheidung
        - 10
        - 10
    *   - Endpunktprofil mit überfälligem Review in Verwendung
        - Jede Entscheidung für ein Profil, dessen Datum
          :literal:`reviewAfter` überschritten ist
        - 10
        - 10
    *   - Requests an einen anderen Port als 80 oder 443
        - Entscheidungen mit einem anderen Port, nach denen der Request
          gesendet wurde
        - keine
        - 5

.. list-table:: Stufen
    :header-rows: 1

    *   - Stufe
        - Wert
    *   - Niedrig
        - 0 bis 19
    *   - Mittel
        - 20 bis 49
    *   - Hoch
        - 50 bis 79
    *   - Kritisch
        - 80 bis 100

So ist der Indikator zu lesen:

*   Gewöhnliche öffentliche Requests über :php:`RequestFactory` haben kein
    Endpunktprofil. Eine Extension, die nur öffentliche HTTPS-APIs
    aufruft, zeigt deshalb den Faktor „Requests ohne Endpunktprofil
    gesendet“ mit 10 Punkten und bleibt, wenn sonst nichts zutrifft, auf
    der Stufe „Niedrig“. Das ist ein Inventarhinweis, kein Befund.
*   Ein blockierter Request hat den Server nicht verlassen. Ein hoher Wert
    aus blockierten Entscheidungen bedeutet, dass Code ein verbotenes Ziel
    erreichen wollte, etwa wegen eines Versuchs der Server-Side Request
    Forgery, einer falsch konfigurierten URL oder eines fehlenden
    Endpunktprofils. Das Modul kann diese Fälle nicht unterscheiden.
*   „Nicht blockierte“ Entscheidungen wurden gesendet, obwohl sie an der
    Policy scheiterten. Sie treten nur im Modus observe auf und verdienen
    Aufmerksamkeit, bevor auf enforce umgestellt wird.
*   Gewichte und Schwellen stehen fest in
    :file:`Classes/Analysis/RiskAssessor.php` und sind nicht konfigurierbar.

.. _control-center-attribution:

Wie Entscheidungen Extensions zugeordnet werden
===============================================

Wenn eine Entscheidung aufgezeichnet wird, wird der PHP-Aufrufstapel
gelesen, höchstens 64 Ebenen tief. Ebenen der HTTP-Infrastruktur werden
übergangen: die Klassen dieser Extension, Guzzle, die PSR-HTTP-Pakete, die
HTTP-Klassen des TYPO3 Core und die weiterleitende Ebene von
:php:`GeneralUtility::getUrl()`. Die erste verbleibende Ebene, die einen
HTTP-Client aufruft, benennt den Aufrufer. Gibt es keine, gilt die
innerste verbleibende Ebene.

Die Datei dieser Ebene wird auf eine Bezeichnung abgebildet:

*   der Key des aktiven TYPO3-Pakets, das die Datei enthält (der längste
    passende Paketpfad gewinnt, symbolische Links werden aufgelöst);
*   andernfalls der Composer-Paketname aus dem Pfad
    :file:`vendor/<vendor>/<package>/`;
*   andernfalls „Projektcode“.

Eine Composer-Bibliothek, die weder TYPO3-Paket noch Projektcode ist, wird
dem nächstgelegenen TYPO3-Paket oder Projektcode zugeordnet, der sie
aufgerufen hat. Enthält der Stapel nur Infrastruktur, ist der Aufrufer
„Unbekannter Aufrufer“.

Wo die Zuordnung falsch oder grob ist:

*   Ein Request wird dem Code zugeordnet, der den HTTP-Client aufruft,
    nicht dem Code, der ihn veranlasst hat. Bietet Extension A einen
    API-Dienst an und Extension B nutzt ihn, zählen die Entscheidungen
    für A.
*   Bei asynchronen Requests kann die Entscheidung fallen, während anderer
    Code auf ein Promise wartet. Die Entscheidung wird dann dem wartenden
    Code zugeordnet.
*   Code in :file:`config/` oder anderen Projektdateien zählt ohne weitere
    Unterscheidung als „Projektcode“.
*   Aufrufstapel mit mehr als 64 Ebenen können enden, bevor das aufrufende
    Paket erreicht ist.

.. _control-center-storage:

Gespeicherte Daten, Grenzen und Aufbewahrung
============================================

Die Zähler liegen in der Tabelle :literal:`tx_nrhttpguard_decision_stat`.
Eine Zeile zählt für eine Stunde alle Entscheidungen mit demselben
Aufrufer, Ziel, Scheme, Port, Guard-Modus, derselben Entscheidung,
demselben Reason-Code, Endpunktprofil und derselben Adressklasse. Eine
Zeile enthält die Anzahl der Entscheidungen sowie den Zeitpunkt der ersten
und der letzten.

.. _control-center-privacy:

Was gespeichert wird und was nicht
----------------------------------

Nicht gespeichert werden: URLs, Pfade, Query-Strings, Header, Bodys,
Zugangsdaten, aufgelöste IP-Adressen, Korrelationskennungen und jegliche
Angaben über Besucher oder Backend-Benutzer, in deren Auftrag ein Request
ausgelöst wurde.

Der Zielhost wird so gespeichert, wie :literal:`logging.hostMode`
(:ref:`configuration-logging`) es für das Entscheidungslog vorgibt:

.. list-table:: Zielkennungen
    :header-rows: 1

    *   - Konfiguration
        - Gespeicherter Wert
    *   - :literal:`logging.hostMode` ist :literal:`plain`
        - Der kanonische Host der Request-URL im Klartext. Das ist ein
          Hostname oder, falls die URL eine enthielt, eine IP-Adresse.
    *   - :literal:`hash` (Standard) mit einem Schlüssel in der
          Umgebungsvariable, die :literal:`logging.hostHmacKeyEnv` nennt
        - Eine schlüsselgebundene HMAC-SHA256-Kennung. Sie entspricht der
          Kennung im Entscheidungslog, beide lassen sich vergleichen.
    *   - :literal:`hash` ohne einen solchen Schlüssel
        - Eine schlüsselgebundene HMAC-SHA256-Kennung, deren Schlüssel aus
          dem TYPO3-Encryption-Key abgeleitet ist. Sie lässt sich nicht mit
          dem Entscheidungslog vergleichen und ändert sich, wenn der
          Encryption-Key geändert wird.
    *   - Gar kein Schlüssel, eine ungültige Guard-Konfiguration oder
          :literal:`statisticsRecordDestinations` ausgeschaltet
        - Kein Ziel.

Eine pseudonymisierte Kennung lässt sich nicht zurücklesen. Wer den
Schlüssel kennt, kann prüfen, ob ein bestimmter Hostname zu einer Kennung
passt; das Modul nutzt das für seine Suche. Die Adressklasse, zum Beispiel
:literal:`private_ipv4`, wird in jedem Modus gespeichert.

.. _control-center-limits:

Grenzen
-------

*   **Je Prozess:** Ein Prozess ist hier ein Web-Request oder ein
    Kommandozeilenaufruf. Zähler werden im Arbeitsspeicher gesammelt und
    einmal geschrieben, wenn der Prozess endet. Ein länger laufender
    Prozess schreibt sie mit der ersten Entscheidung nach fünf Minuten. Ein Prozess
    hält höchstens 200 verschiedene Zähler mit ihrem Ziel; weitere
    verlieren Ziel und Port, und jenseits von 400 Zählern werden
    Entscheidungen bis zum nächsten Schreiben nicht mehr gezählt. Ein
    Prozess, der hart beendet wird, verliert die noch nicht geschriebenen
    Zähler.
*   **Transaktionen:** Zähler werden nie geschrieben, solange der
    aufrufende Code auf der Verbindung der Statistiktabelle eine
    Datenbanktransaktion offen hält. Sie bleiben im Arbeitsspeicher bis
    zur nächsten Entscheidung außerhalb der Transaktion oder bis zum Ende
    des Prozesses. Ein Prozess, der mit offener Transaktion endet,
    verliert sie.
*   **Je Stunde:** Eine Stunde behält höchstens
    :literal:`statisticsMaxRowsPerHour` Zeilen mit einem Ziel. Weitere
    neue Zähler dieser Stunde verlieren Ziel und Port und erscheinen als
    „Weitere Ziele“. Jenseits des Doppelten der Grenze werden neue Zähler
    dieser Stunde nicht gespeichert.
*   **Je Auswertung:** Eine Ansicht liest höchstens 20000 Zähler des
    gewählten Zeitraums, Policy-Verstöße zuerst. Sind es mehr, weist die
    Ansicht darauf hin, dass die Auswertung gekürzt wurde.
*   **Fehler:** Scheitert das Speichern, endet die Aufzeichnung für den
    Rest dieses Prozesses, und eine Warnung mit der Klasse der Exception
    wird in das TYPO3-Log geschrieben. Solange die Ursache besteht,
    schreibt jeder weitere Prozess, der eine Policy-Entscheidung auslöst,
    eine solche Warnung. Kein Request scheitert wegen der Statistik.

.. _control-center-retention:

Aufbewahrung
------------

Zähler, die älter als :literal:`statisticsRetentionDays` Tage sind
(:ref:`control-center-settings`), werden entfernt. Etwa jedes hundertste
Schreiben entfernt abgelaufene Stunden nebenbei; eine Website mit wenig
ausgehendem Verkehr kann ältere Zeilen deshalb eine Weile behalten. Um sie
zuverlässig zu entfernen, den Befehl regelmäßig ausführen, zum Beispiel
täglich per Cron oder mit dem Scheduler-Task
:guilabel:`Execute console commands`:

.. code-block:: bash
    :caption: Zähler entfernen, die älter als die Aufbewahrungsfrist sind

    vendor/bin/typo3 http-guard:statistics-prune
    vendor/bin/typo3 http-guard:statistics-prune --days 30

Der Befehl gibt eine Zeile JSON aus. :literal:`--days` akzeptiert 1 bis
730 und ersetzt die konfigurierte Frist für diesen Lauf. Die Stunde, in
der die Grenze liegt, bleibt vollständig erhalten.

.. list-table:: Exit-Codes von :literal:`http-guard:statistics-prune`
    :header-rows: 1

    *   - Code
        - Bedeutung
    *   - 0
        - Erledigt; :literal:`removedCounters` nennt die Anzahl der
          entfernten Zeilen.
    *   - 2
        - :literal:`--days` ist keine ganze Zahl von 1 bis 730.
    *   - 3
        - Die Tabelle konnte nicht geändert werden, zum Beispiel weil sie
          noch nicht existiert.

.. _control-center-settings:

Einstellungen der Extension
===========================

Die Statistik wird in der Extension-Konfiguration eingestellt
(:guilabel:`Admin Tools > Settings > Extension Configuration`), nicht in
der Guard-Policy. Ein ungültiger Wert fällt auf seinen Standard zurück und
beeinflusst nie eine Policy-Entscheidung.

.. confval:: statisticsEnabled
    :type: boolean
    :default: true

    Policy-Entscheidungen für die Schaltzentrale aufzeichnen. Ist die
    Einstellung aus, wird nichts Neues aufgezeichnet; das Modul zeigt
    weiterhin, was zuvor aufgezeichnet wurde.

.. confval:: statisticsRecordDestinations
    :type: boolean
    :default: true

    Den Zielhost zu jedem Zähler aufzeichnen, in der unter
    :ref:`control-center-privacy` beschriebenen Form. Ist die Einstellung
    aus, zeigt die Ansicht Ziele nur Entscheidungen ohne Ziel.

.. confval:: statisticsRetentionDays
    :type: integer
    :default: 90

    Tage, nach denen Zähler entfernt werden. Werte von 1 bis 730; andere
    Zahlen werden auf diesen Bereich begrenzt.

.. confval:: statisticsMaxRowsPerHour
    :type: integer
    :default: 1000

    Zeilen einer Stunde, die ihr Ziel behalten. Werte von 50 bis 20000;
    andere Zahlen werden auf diesen Bereich begrenzt.

.. _control-center-troubleshooting:

Fehlersuche
===========

.. list-table:: Symptome und Ursachen
    :header-rows: 1

    *   - Symptom
        - Ursache
    *   - Das Modul fehlt im Menü.
        - Der Benutzer ist kein Administrator, die Caches wurden nach dem
          Update nicht geleert, oder :literal:`typo3/cms-backend` oder
          :literal:`typo3/cms-fluid` ist nicht installiert.
    *   - „Statistiktabelle nicht verfügbar“
        - Das Datenbankschema wurde nicht aktualisiert. Siehe
          :ref:`control-center-setup`.
    *   - Keine Entscheidungen, obwohl Requests gesendet wurden.
        - Die Zähler eines laufenden Prozesses sind noch nicht geschrieben,
          die Aufzeichnung ist ausgeschaltet, der Guard-Modus ist
          :literal:`disabled`, oder die Requests laufen nicht durch einen
          geschützten Client.
    *   - Ziele zeigen Kennungen statt Hostnamen.
        - :literal:`logging.hostMode` ist :literal:`hash`. Siehe
          :ref:`control-center-privacy`.
    *   - Eine Extension zeigt Requests, die sie nicht selbst sendet.
        - Siehe die Grenzen der Zuordnung unter
          :ref:`control-center-attribution`.

Für einen einzelnen Request sind das Entscheidungslog und
:literal:`http-guard:policy-check` (:ref:`operations-diagnostics`) die
richtigen Werkzeuge. Die Schaltzentrale enthält Zähler, keine einzelnen
Ereignisse.
