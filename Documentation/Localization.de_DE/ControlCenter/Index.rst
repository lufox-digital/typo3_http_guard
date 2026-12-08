.. _control-center:

==============
Schaltzentrale
==============

Das Backend-Modul :guilabel:`HTTP Guard` zeigt, wie der Guard über
ausgehende HTTP-Requests entschieden hat: wie viele erlaubt oder blockiert
wurden, welche Extension oder welches Paket sie ausgelöst hat, an welche
Ziele sie gerichtet waren, warum Requests an der Policy scheiterten und
welche Endpoint-Profile verwendet werden. Ein Risikoindikator ordnet, was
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
    :php:`RequestFactory`-Pfad, gebundene Endpoint-Clients und Public
    Fetch. Jede Entscheidung wird gezählt. Stichprobe und Drosselung des
    Entscheidungsprotokolls (:ref:`configuration-logging`) gelten für die
    Zähler nicht.

Entscheidungen sind keine Requests
    Ein Request kann zu mehreren Entscheidungen führen, zum Beispiel wenn
    einem Redirect gefolgt wird. Das Modul spricht deshalb durchgehend von
    „Entscheidungen“.

Code am Guard vorbei bleibt unsichtbar
    Direkte cURL-Aufrufe, Sockets, Stream-Wrapper und HTTP-Clients fremder
    SDKs, die nicht von den geschützten Factories erzeugt werden, werden
    nicht bewertet und deshalb nicht gezählt. Das Modul **kann ungeschützte
    Verbindungen nicht erkennen**. Einer Extension, die in der Liste fehlt,
    ist keine Entscheidung zugeordnet: Sie hat nichts über den Guard
    gesendet, ihre Requests wurden einem anderen Paket zugeordnet
    (:ref:`control-center-attribution`), sie wurden nicht gezählt
    (:ref:`control-center-limits`), oder sie hat am Guard vorbei gesendet.
    :ref:`security-coverage` nennt, was abgedeckt ist.

Im Modus disabled wird nichts aufgezeichnet
    Im Modus :literal:`disabled` werden Requests nicht geprüft; jede
    Ansicht des Moduls weist dann darauf hin. Im Modus :literal:`observe`
    werden Policy-Verstöße aufgezeichnet und der Request trotzdem
    gesendet; das Modul nennt diese Entscheidungen „nicht blockiert“. Eine
    Ansicht, deren Zeitraum Entscheidungen aus dem Modus observe enthält,
    nennt deren Anzahl in einem Hinweis.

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
    dokumentierten Grenzen werden zusammengefasst oder verworfen. Wie viele
    Entscheidungen verloren gingen, zeigt das Modul nicht. Das TYPO3-Log
    nennt ihre Zahl für jeden Prozess, außer für einen hart beendeten
    Prozess, für Entscheidungen nach einem Speicherfehler, der die
    Aufzeichnung pausiert hat, und für einen Prozess, dessen
    Statistik-Recorder erst entsteht, nachdem PHP seine
    Shutdown-Funktionen ausgeführt hat, zum Beispiel wenn ein Destruktor
    ganz am Ende den ersten geschützten Request sendet. Siehe
    :ref:`control-center-storage`.

.. _control-center-setup:

Voraussetzungen und Aktivierung
===============================

Das Modul benötigt die Core-Pakete :literal:`typo3/cms-backend` und
:literal:`typo3/cms-fluid`. HTTP Guard setzt sie nicht voraus: Ohne sie
arbeiten Guard und Aufzeichnung wie zuvor, nur das Modul fehlt.

Nach Installation oder Update der Extension:

1.  Datenbankschema aktualisieren, wodurch die Tabelle
    :literal:`tx_nrhttpguard_decision_stat` entsteht, entweder mit
    :guilabel:`Analyze Database Structure` im Modul Maintenance oder mit
    dem Befehl :literal:`extension:setup`. Das Modul Maintenance liegt
    unter TYPO3 14.3 in :guilabel:`System > Maintenance` und unter
    TYPO3 13.4 in :guilabel:`Admin Tools > Maintenance`; nur
    System-Maintainer können es öffnen.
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

In der Standardkonfiguration zeigt das Modul keine Ziele:
:literal:`logging.hostMode` ist :literal:`hash` und kein Schlüssel ist
konfiguriert, deshalb speichern weder das Entscheidungsprotokoll noch
die Statistik ein Ziel. :ref:`control-center-privacy` nennt die drei Wege,
Ziele aufzuzeichnen.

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
          ohne TLS gesendete Entscheidungen, ohne Endpoint-Profil gesendete
          Entscheidungen, Anzahl der Ziele und Zeitpunkt der letzten
          Entscheidung.
    *   - :guilabel:`Ziele`
        - Eine Zeile je Zielhost, so wie er aufgezeichnet wird (siehe
          :ref:`control-center-privacy`), mit denselben Zahlen und den
          Endpoint-Profilen, die den Host nennen.
    *   - :guilabel:`Ablehnungen`
        - Entscheidungen, die an der Policy scheiterten, gruppiert nach
          Reason-Code, mit den beteiligten Adressklassen und Extensions.
          Die Reason-Codes sind unter :ref:`operations-reasons` erklärt.
    *   - :guilabel:`Endpoint-Profile`
        - Die konfigurierten Endpoint-Profile mit Verantwortlichem, Zweck,
          Review-Datum, Ablauf und den für sie aufgezeichneten
          Entscheidungen. Markiert werden Profile, die im Zeitraum nicht
          verwendet wurden, abgelaufen sind, bald ablaufen oder deren
          Review überfällig ist, ebenso Profilkennungen, die aufgezeichnet
          wurden, aber nicht mehr konfiguriert sind. Ob ein Profil
          verwendet wurde, ergibt sich aus allen Entscheidungen des
          Zeitraums, gleich welche Extension der Filter auswählt, auch
          wenn die Auswertung gekürzt wurde. Kann die Statistiktabelle
          nicht gelesen werden, wird kein Profil als nicht verwendet
          markiert.

Die vier Listenansichten zeigen 25 Zeilen je Seite und lassen sich nach
ihren Kennzahlen und nach Namen sortieren. Jede bietet die Filter, die zu
ihr passen: einen Suchbegriff in jeder Ansicht, die Entscheidung in
Extensions, Ziele und Ablehnungen, den Risikoindikator in Extensions und
Ziele sowie die Extension in Ziele, Ablehnungen und Endpoint-Profile.

Der Filter nach Entscheidung wirkt je Ansicht verschieden. In Extensions
und Ziele wählt er die Zeilen mit mindestens einer solchen Entscheidung
aus, und ihre Zahlen zählen weiterhin alle ihre Entscheidungen. In
Ablehnungen zählt er nur die Entscheidungen dieser Art.

Ein abgelaufenes Endpoint-Profil wird nie als nicht verwendet markiert.
Nach seinem Ablauf nennt keine Entscheidung mehr das Profil: Im Modus
:literal:`enforce` lässt sich kein Client mehr dafür erzeugen, und nichts
wird aufgezeichnet; die Requests eines Clients, der vor dem Ablauf erzeugt
wurde, und im Modus :literal:`observe` alle seine Requests werden unter
dem Reason-Code :literal:`grant_invalid` ohne das Profil gezählt. Ob ein
abgelaufenes Profil noch verwendet wird, lässt sich deshalb aus der
Statistik nicht ablesen.

Das Diagramm der Übersicht zeigt bei 24 Stunden eine Säule je Stunde, bei
7 und 30 Tagen eine je Tag. Ein Zeitraum besteht aus der laufenden Stunde
und den 23 Stunden davor (167 bei 7 Tagen, 719 bei 30 Tagen); da die
laufende Stunde noch nicht vorbei ist, umfasst ein Zeitraum bis zu eine
Stunde weniger, als sein Name sagt. Im 24-Stunden-Diagramm umfasst nur
die letzte Säule, die laufende Stunde, einen Teil ihrer Zeit. In den
Diagrammen für 7 und 30 Tage umfasst die letzte Säule, der laufende Tag,
einen Teil ihres Tages, ebenso die erste Säule, sofern der Zeitraum nicht
um Mitternacht beginnt. Eine solche Säule ist heller gezeichnet, und ihr
Tooltip sowie die Tabelle unter dem Diagramm nennen die Zeit, die sie
umfasst. Tage vor der Aufbewahrungsfrist
(:literal:`statisticsRetentionDays`) sind gestrichelt umrandet: Ihre
Stunden wurden entfernt, für sie wird nichts gezählt. Reicht der gewählte
Zeitraum weiter zurück als die Aufbewahrungsfrist, weist ein Hinweis
darauf hin, und jede Zahl der Ansicht umfasst nur die Stunden innerhalb
der Aufbewahrungsfrist. Die Tabelle der Entscheidungen je Zeitraum in der
Übersicht zeigt alle drei Zeiträume, gleich welcher gewählt ist; eine
Zeile, deren Zeitraum weiter zurückreicht als die Aufbewahrungsfrist,
sagt das in ihrer ersten Spalte.

Die Suche nach einem Ziel findet Teile des Hostnamens. Bei
pseudonymisierten Zielen findet sie den exakten Hostnamen, die ersten
sechs oder mehr Zeichen der Kennung oder einen Teil der Kennung eines
Endpoint-Profils, das den Host nennt.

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

Die letzte Spalte, :literal:`analysis_complete`, enthält :literal:`yes`
oder :literal:`no`. Wurde die Auswertung des Zeitraums gekürzt
(:ref:`control-center-limits`), steht in jeder Zeile :literal:`no`, und
der Dateiname endet auf :file:`-incomplete.csv`: Dann können Zahlen und
Zeilen fehlen.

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
    *   - DNS-Antwort mit Adressen mehrerer Klassen, möglicherweise eine
          Metadatenadresse
        - Reason :literal:`address_forbidden` mit Adressklasse
          :literal:`mixed`. Die Entscheidung nennt nicht, welche Klasse
          die verbotene Adresse hatte.
        - 50
        - 80
    *   - Interne Netzadresse als Ziel
        - Reason :literal:`address_forbidden` mit Adressklasse
          :literal:`loopback`, :literal:`unspecified_or_this_network`
          (:literal:`0.0.0.0` oder :literal:`::`, die Dienste des lokalen
          Hosts erreichen), :literal:`link_local`, :literal:`private_ipv4`,
          :literal:`unique_local_ipv6` oder :literal:`shared_cgnat`
        - 30
        - 55
    *   - Andere verbotene Adresse als Ziel
        - Reason :literal:`address_forbidden` mit jeder anderen Adressklasse
        - 15
        - 30
    *   - Endpoint-Profil oder Redirect-Regel verletzt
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
    *   - Requests ohne Endpoint-Profil gesendet
        - Entscheidungen nur unter der allgemeinen Policy, nach denen der
          Request gesendet wurde
        - keine
        - 10
    *   - Viele verschiedene Ziele
        - 20 oder mehr aufgezeichnete Ziele, gleich mit welcher Entscheidung
        - 10
        - 10
    *   - Endpoint-Profil mit überfälligem Review in Verwendung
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
    Endpoint-Profil. Eine Extension, die nur öffentliche HTTPS-APIs
    aufruft, zeigt deshalb den Faktor „Requests ohne Endpoint-Profil
    gesendet“ mit 10 Punkten und bleibt, wenn sonst nichts zutrifft, auf
    der Stufe „Niedrig“. Das ist ein Inventarhinweis, kein Befund.
*   Ein blockierter Request hat den Server nicht verlassen. Ein hoher Wert
    aus blockierten Entscheidungen bedeutet, dass Code ein verbotenes Ziel
    erreichen wollte, etwa wegen eines Versuchs der Server-Side Request
    Forgery, einer falsch konfigurierten URL oder eines fehlenden
    Endpoint-Profils. Das Modul kann diese Fälle nicht unterscheiden.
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
demselben Reason-Code, Endpoint-Profil und derselben Adressklasse. Eine
Zeile enthält die Anzahl der Entscheidungen sowie den Zeitpunkt der ersten
und der letzten.

.. _control-center-privacy:

Was gespeichert wird und was nicht
----------------------------------

Nicht gespeichert werden: URLs, Pfade, Query-Strings, Header, Bodys,
Zugangsdaten, aufgelöste IP-Adressen, Korrelationskennungen und jegliche
Angaben über Besucher oder Backend-Benutzer, in deren Auftrag ein Request
ausgelöst wurde.

Der Zielhost wird in der Form gespeichert, die :literal:`logging.hostMode`
(:ref:`configuration-logging`) für das Entscheidungsprotokoll vorgibt.
Solange :literal:`statisticsDeriveDestinationKey` nicht eingeschaltet
ist, verwendet die Statistik keine andere Form als das Protokoll. Sie
speichert das Ziel aber zu jeder Entscheidung: auch zu erlaubten
Entscheidungen, von denen das Protokoll standardmäßig keine Stichprobe
nimmt, und zu Ablehnungen jenseits seiner Drosselung. Werden Ziele
aufgezeichnet, nennt die Statistik deshalb mehr Ziele als das Protokoll:

.. list-table:: Zielkennungen
    :header-rows: 1

    *   - Konfiguration
        - Gespeicherter Wert
    *   - :literal:`logging.hostMode` ist :literal:`plain`
        - Der kanonische Host der Request-URL im Klartext. Das ist ein
          Hostname oder, falls die URL eine enthielt, eine IP-Adresse.
    *   - :literal:`hash` mit einem Schlüssel in der Umgebungsvariable,
          die :literal:`logging.hostHmacKeyEnv` nennt
        - Eine schlüsselgebundene HMAC-SHA256-Kennung. Sie entspricht der
          Kennung im Entscheidungsprotokoll, beide lassen sich vergleichen.
    *   - :literal:`hash` ohne einen solchen Schlüssel. Das ist die
          Standardkonfiguration.
        - Kein Ziel, wie im Entscheidungsprotokoll.
    *   - :literal:`hash` ohne einen solchen Schlüssel, und
          :literal:`statisticsDeriveDestinationKey` eingeschaltet
        - Eine schlüsselgebundene HMAC-SHA256-Kennung, deren Schlüssel aus
          dem TYPO3-Encryption-Key abgeleitet ist. Das Entscheidungsprotokoll
          speichert in dieser Konfiguration weiterhin kein Ziel, die
          Statistik enthält dann also mehr als das Log. Die Kennung ändert
          sich, wenn der Encryption-Key geändert wird.
    *   - Eine ungültige Guard-Konfiguration oder
          :literal:`statisticsRecordDestinations` ausgeschaltet
        - Kein Ziel.

Um Ziele im Modul zu sehen, gibt es drei Wege: einen Schlüssel mit
:literal:`logging.hostHmacKeyEnv` konfigurieren,
:literal:`statisticsDeriveDestinationKey` einschalten
(:ref:`control-center-settings`) oder :literal:`logging.hostMode` auf
:literal:`plain` setzen. Die ersten beiden speichern Pseudonyme, der
dritte speichert Hostnamen im Klartext im Entscheidungsprotokoll und in
der Statistik.

Ein Zähler behält sein Ziel in der Form, in der es aufgezeichnet wurde.
Nach einem Wechsel von :literal:`plain` zu :literal:`hash` oder nachdem
:literal:`statisticsRecordDestinations` ausgeschaltet wurde, bleiben im
Klartext aufgezeichnete Hostnamen in der Tabelle, bis die
Aufbewahrungsfrist sie entfernt. Die Listenansichten kennzeichnen jedes
Ziel mit seiner Form, und ein Hinweis nennt es, wenn der Zeitraum noch
Hostnamen im Klartext enthält. Um sie sofort zu entfernen, alle Zähler mit
:literal:`http-guard:statistics-prune --all` löschen
(:ref:`control-center-retention`).

Die Liste der Ziele zeigt einen Host, der in beiden Formen aufgezeichnet
wurde, zweimal: einmal im Klartext und einmal als Pseudonym. Bei den
Zielen, die für eine Extension oder einen Reason-Code gezählt werden, und
damit beim Risikofaktor für viele Ziele, zählt ein im Klartext
aufgezeichneter Host unter dem Pseudonym, das er jetzt hat, solange ein
Schlüssel verfügbar ist. Werte, die mit einem früheren Schlüssel oder vor
einem Wechsel zurück zu :literal:`plain` als Pseudonym aufgezeichnet
wurden, lassen sich nicht zuordnen: Bis die Aufbewahrungsfrist sie
entfernt, zählt ein solcher Host doppelt.

Eine pseudonymisierte Kennung lässt sich nicht zurücklesen. Wer den
Schlüssel kennt, kann prüfen, ob ein bestimmter Hostname zu einer Kennung
passt; das Modul nutzt das für seine Suche, ein Administrator kann also
einen vermuteten Hostnamen bestätigen. Die Adressklasse, zum Beispiel
:literal:`private_ipv4`, wird in jedem Modus gespeichert.

Hostnamen können personenbezogene Daten sein, zum Beispiel eine Subdomain
je Kunde oder die Adresse eines Webhooks, die ein Benutzer eingetragen
hat. Im Modus :literal:`plain` stehen solche Namen für die
Aufbewahrungsfrist im Klartext in der Tabelle; jeder Backend-Administrator
kann sie im Modul und im CSV-Export lesen. Auch ein Pseudonym ist nicht
anonym. Die Tabelle und ihre Exporte gehören deshalb in die Dokumentation
der Verarbeitung personenbezogener Daten.

Das Filterformular einer Listenansicht wird mit POST gesendet. Die Links
zum Blättern, zum Sortieren, für den Zeitraum und für den CSV-Export
wiederholen die Filter in ihrer Adresse, auch den Suchbegriff. Ein
Hostname, der in die Suche eingegeben wird, steht deshalb im
Browser-Verlauf und im Access-Log des Webservers, auch im Modus
:literal:`hash`.

.. _control-center-limits:

Grenzen
-------

*   **Je Prozess:** Ein Prozess ist hier ein Web-Request oder ein
    Kommandozeilenaufruf. Zähler werden im Arbeitsspeicher gesammelt und
    einmal geschrieben, wenn der Prozess endet; die Shutdown-Funktion für
    dieses Schreiben wird registriert, wenn der Statistik-Recorder
    entsteht, also vor der ersten Entscheidung. Ein länger laufender
    Prozess schreibt sie mit der ersten Entscheidung nach fünf Minuten.
    Ein Prozess, der hart beendet wird, verliert die noch nicht
    geschriebenen Zähler. Eine Entscheidung, die nach diesem Schreiben
    fällt, zum Beispiel für einen Request aus einer späteren
    Shutdown-Funktion oder einem Destruktor, wird sofort geschrieben.
    Entscheidungen, die das abschließende Schreiben selbst auslöst, zum
    Beispiel über einen Log-Writer, der einen geschützten Request sendet,
    werden mit bis zu zwei weiteren Schreibvorgängen geschrieben; was nach
    dem dritten noch übrig ist, geht verloren und wird als verloren
    gezählt. Ein Prozess, dessen Recorder erst entsteht, nachdem PHP seine
    Shutdown-Funktionen ausgeführt hat, speichert und zählt seine
    Entscheidungen nicht.
*   **Zwei Arten von Entscheidungen:** Die Grenzen je Prozess und je
    Stunde gelten doppelt, einmal für die Zähler erlaubter Entscheidungen
    und einmal für die Zähler aller anderen, der blockierten und der nicht
    blockierten. Viele erlaubte Requests an verschiedene Hosts können
    deshalb die Ziele von Entscheidungen, die gegen die Policy verstießen,
    nicht verdrängen.
*   **Je Prozess und Art:** Zwischen zwei Schreibvorgängen hält ein
    Prozess höchstens 200 verschiedene Zähler mit Ziel. Weitere verlieren
    Ziel und Port und erscheinen als „Weitere Ziele“. Zähler ohne Ziel und
    Port, zum Beispiel für die Ablehnung einer URL, die sich nicht lesen
    ließ, verbrauchen diesen Platz nicht und erscheinen nie als „Weitere
    Ziele“. Jenseits von 400 Zählern, mit oder ohne Ziel, werden
    Entscheidungen, die einen neuen Zähler brauchen, bis zum nächsten
    Schreiben nicht gezählt.
*   **Transaktionen:** Zähler werden nie geschrieben, solange der
    aufrufende Code auf der Verbindung der Statistiktabelle eine
    Datenbanktransaktion offen hält. Sie bleiben im Arbeitsspeicher für
    ein späteres Schreiben außerhalb der Transaktion. Ein Prozess, der
    endet, während die Transaktion noch offen ist, verliert sie; sie
    werden als verlorene Entscheidungen gezählt.
*   **Je Stunde und Art:** Eine Stunde behält höchstens
    :literal:`statisticsMaxRowsPerHour` Zeilen mit einem Ziel. Weitere
    neue Zähler dieser Stunde verlieren Ziel und Port und erscheinen als
    „Weitere Ziele“; Zeilen ohne Ziel zählen für diese Grenze nicht.
    Jenseits des Doppelten der Grenze, gezählt über alle Zeilen der Art,
    werden neue Zähler dieser Stunde nicht gespeichert. Die Grenze wird
    ohne Sperre geprüft:
    Prozesse, die im selben Moment schreiben, können sie um die Zähler
    überschreiten, die sie in diesem Moment schreiben.
*   **Schreibvorgänge:** Ein Web-Request, dessen Zähler schon existiert,
    endet mit einem :literal:`UPDATE`; das ist der übliche Fall. Ein
    einzelner neuer Zähler braucht vier Anweisungen: dieses
    :literal:`UPDATE`, das keine Zeile findet, eine Abfrage, eine Zählung
    der Zeilen seiner Stunde und ein :literal:`INSERT`. Mehrere Zähler
    werden gemeinsam geschrieben: je Stunde eine Abfrage für bis zu 500
    Zähler, eine Zählung, wenn neue Zähler darunter sind, ein
    :literal:`UPDATE` für bis zu 50 vorhandene Zähler und ein
    :literal:`INSERT` für bis zu 50 neue. Der Prozess, der den ersten
    Zähler einer Stunde speichert, fragt außerdem die älteste gespeicherte
    Stunde ab und löscht, wenn Stunden abgelaufen sind, höchstens sechs
    davon (:ref:`control-center-retention`).
*   **Sperren:** Die Anweisungen laufen am Ende des Requests und setzen
    kein eigenes Sperr-Timeout. Eine Sperre auf der Tabelle, zum Beispiel
    während eines Backups, das Tabellen sperrt, oder einer
    Schemaänderung, verzögert dieses Ende, bis die Datenbank die Sperre
    gewährt oder die Anweisung nach Ablauf ihres Sperr-Timeouts beendet;
    manche Datenbanken setzen standardmäßig kein solches Timeout. Ausgabe,
    die PHP noch in seinem Ausgabepuffer hält (Einstellung
    :literal:`output_buffering`, 4096 Bytes in den :file:`php.ini`-Dateien,
    die PHP mitliefert), erreicht den Client erst nach dem Schreiben, und
    ein Client oder Proxy, dessen Timeout vorher abläuft, gibt den Request
    auf. In einem lange laufenden Prozess verzögert die Sperre den
    ausgehenden Request, der das Schreiben ausgelöst hat.
*   **Je Auswertung:** Eine Ansicht liest höchstens 20000 Zähler des
    gewählten Zeitraums: zuerst die Policy-Verstöße, deren Request
    gesendet wurde (:literal:`would_deny`, :literal:`unverifiable`), dann
    die blockierten, dann die erlaubten Entscheidungen, jeweils die mit den
    meisten Entscheidungen zuerst. Sind es mehr, weist die Ansicht darauf
    hin, dass die Auswertung gekürzt wurde, und ihr CSV-Export sagt es in
    jeder Zeile und im Dateinamen (:ref:`control-center-export`). Die
    Hinweise zum Modus observe und zu Hostnamen im Klartext und ob ein
    Endpoint-Profil verwendet wurde, berücksichtigen weiterhin alle Zähler
    des Zeitraums.
*   **Fehler:** Scheitert das Speichern, endet die Aufzeichnung für den
    Rest dieses Prozesses, und eine Warnung mit der Klasse der Exception
    und der Anzahl der verlorenen Entscheidungen wird in das TYPO3-Log
    geschrieben. Entscheidungen nach dem Fehler werden weder aufgezeichnet
    noch gezählt. Solange die Ursache besteht, schreibt jeder weitere
    Prozess, der eine Policy-Entscheidung auslöst, eine solche Warnung.
    Scheitert nur das Entfernen abgelaufener Stunden, sagt das eine eigene
    Warnung; die Zähler wurden gespeichert, und die Aufzeichnung geht
    weiter. Ein Fehler der Statistik lässt nie einen Request scheitern;
    ein Schreiben, das auf eine Sperre wartet, verzögert ihn wie unter
    **Sperren** beschrieben.
*   **Verlorene Entscheidungen:** Entscheidungen, die ein Prozess nicht
    zählen konnte, weil eine Grenze erreicht war, weil an seinem Ende noch
    eine Transaktion offen war oder weil die abschließenden
    Schreibvorgänge sie übrig ließen, meldet er mit der Warnung „HTTP
    Guard decision statistics are incomplete“ und ihrer Anzahl in das
    TYPO3-Log: das erste Mal mit dem Schreiben, das auf den ersten Verlust
    folgt, und noch einmal am Ende des Prozesses, wenn weitere
    Entscheidungen verloren gingen. Ein gescheitertes Schreiben meldet
    seine Verluste in seiner eigenen Warnung. Zusammen ergeben diese
    Warnungen die Zahl der Entscheidungen, die der Prozess verloren hat,
    außer in den Fällen, die unter „Die Zahlen sind eine Untergrenze“
    (:ref:`control-center-scope`) genannt sind. Das Modul zeigt diese
    Zahlen nicht.

.. _control-center-size:

Größe der Tabelle
-----------------

Eine Stunde enthält höchstens das Vierfache von
:literal:`statisticsMaxRowsPerHour` an Zeilen: das Doppelte der
Einstellung für erlaubte Entscheidungen und das Doppelte für alle anderen.
Mit den Standardwerten, 500 Zeilen und 30 Tagen, sind das höchstens 2000
Zeilen je Stunde und 1,44 Millionen Zeilen in der Tabelle. Die höchsten
Einstellungen, 20000 Zeilen und 730 Tage, erlauben etwa 1,4 Milliarden
Zeilen.

Eine Stunde füllt sich nur, wenn in ihr so viele verschiedene Ziele oder
Ports vorkommen. Wer die Website dazu bringen kann, Requests an Hosts
seiner Wahl zu senden, zum Beispiel über eine öffentliche Funktion, die
eine URL abruft, kann das absichtlich herbeiführen. Deshalb mit dem
Höchstwert planen und :literal:`statisticsMaxRowsPerHour` oder
:literal:`statisticsRetentionDays` senken, wenn die Tabelle klein bleiben
muss.

.. _control-center-retention:

Aufbewahrung
------------

Zähler, die älter als :literal:`statisticsRetentionDays` Tage sind
(:ref:`control-center-settings`), werden auf zwei Wegen entfernt.

Solange Entscheidungen aufgezeichnet werden, entfernt der Prozess, der den
ersten Zähler einer Stunde speichert, auch abgelaufene Stunden: höchstens
sechs, gezählt ab der ältesten gespeicherten Stunde. Das begrenzt, was ein
Request löscht, auf die Zeilen von sechs Stunden, und es hält Schritt,
solange regelmäßig Entscheidungen aufgezeichnet werden. Es entfernt
nichts, solange keine Entscheidungen aufgezeichnet werden, und es braucht
mehrere Stunden, um einen Rückstand abzubauen, zum Beispiel nachdem die
Aufbewahrungsfrist verkürzt wurde.

Um abgelaufene Zähler zuverlässig zu entfernen, den Befehl regelmäßig
ausführen, zum Beispiel täglich per Cron oder mit dem Scheduler-Task
:guilabel:`Execute console commands`. Er entfernt alle abgelaufenen
Stunden in einer Anweisung:

.. code-block:: bash
    :caption: Abgelaufene Zähler entfernen, oder alle Zähler

    vendor/bin/typo3 http-guard:statistics-prune
    vendor/bin/typo3 http-guard:statistics-prune --days 30
    vendor/bin/typo3 http-guard:statistics-prune --all

Der Befehl gibt eine Zeile JSON aus. :literal:`--days` akzeptiert 1 bis
730 und ersetzt die konfigurierte Frist für diesen Lauf. Die Stunde, in
der die Grenze liegt, bleibt vollständig erhalten. :literal:`--all`
entfernt jeden Zähler, auch die der laufenden Stunde, zum Beispiel um
Hostnamen zu löschen, die im Klartext aufgezeichnet wurden, bevor Ziele
pseudonymisiert oder ausgeschaltet wurden (:ref:`control-center-privacy`).
Die Option lässt sich nicht mit :literal:`--days` kombinieren.

.. list-table:: Exit-Codes von :literal:`http-guard:statistics-prune`
    :header-rows: 1

    *   - Code
        - Bedeutung
    *   - 0
        - Erledigt; :literal:`removedCounters` nennt die Anzahl der
          entfernten Zeilen.
    *   - 2
        - :literal:`--days` ist keine ganze Zahl von 1 bis 730, oder
          :literal:`--all` wurde mit :literal:`--days` kombiniert.
    *   - 3
        - Die Tabelle konnte nicht geändert werden, zum Beispiel weil sie
          noch nicht existiert.

.. _control-center-settings:

Einstellungen der Extension
===========================

Die Statistik wird in der Extension-Konfiguration eingestellt, nicht in
der Guard-Policy: unter TYPO3 14.3 in :guilabel:`System > Settings >
Extension Configuration`, unter TYPO3 13.4 in :guilabel:`Admin Tools >
Settings > Extension Configuration`; beides können nur System-Maintainer
öffnen. Ein ungültiger Wert fällt auf seinen Standard zurück und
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
    aus, werden neue Entscheidungen ohne Ziel gezählt. Zuvor aufgezeichnete
    Zähler behalten ihres, bis die Aufbewahrungsfrist sie entfernt oder
    :literal:`http-guard:statistics-prune --all` alle Zähler löscht.

.. confval:: statisticsDeriveDestinationKey
    :type: boolean
    :default: false

    Gilt, wenn :literal:`logging.hostMode` :literal:`hash` ist und der in
    :literal:`logging.hostHmacKeyEnv` benannte Schlüssel nicht gesetzt ist.
    Das Entscheidungsprotokoll speichert in diesem Fall kein Ziel. Ist die
    Einstellung an, speichert die Statistik zu jedem Ziel ein
    schlüsselgebundenes Pseudonym, dessen Schlüssel aus dem
    TYPO3-Encryption-Key abgeleitet ist. Ist sie aus, speichert auch die
    Statistik kein Ziel. Nur die Werte :literal:`1`, :literal:`true`,
    :literal:`on` und :literal:`yes` schalten sie ein.

.. confval:: statisticsRetentionDays
    :type: integer
    :default: 30

    Tage, nach denen Zähler entfernt werden. Werte von 1 bis 730. Eine
    ganze Zahl außerhalb dieses Bereichs wird auf ihn angehoben oder
    gesenkt; jeder andere Wert fällt auf den Standard zurück, auch Text
    wie :literal:`-5` oder eine Zahl mit mehr als neun Ziffern. Das Modul
    zeigt höchstens die letzten 30 Tage. Länger aufbewahrte Zähler lassen
    sich nur aus der Tabelle selbst lesen. Ist die Aufbewahrungsfrist
    kürzer als der gewählte Zeitraum, umfasst jede Zahl einer Ansicht nur
    die aufbewahrten Stunden; die Ansicht weist in einem Hinweis darauf
    hin, und das Diagramm kennzeichnet die Tage davor.

.. confval:: statisticsMaxRowsPerHour
    :type: integer
    :default: 500

    Zeilen einer Stunde, die ihr Ziel behalten, getrennt gezählt für
    erlaubte Entscheidungen und für alle anderen; Zeilen ohne Ziel zählen
    nicht mit. Werte von 50 bis 20000, gelesen wie bei
    :literal:`statisticsRetentionDays`: Eine ganze Zahl außerhalb des
    Bereichs wird auf ihn angehoben oder gesenkt, jeder andere Wert fällt
    auf den Standard zurück. Siehe
    :ref:`control-center-size` zur Größe der Tabelle, die sich daraus
    ergibt.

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
    *   - Die Ansicht Ziele zeigt nur „Kein Ziel“.
        - Es wird kein Ziel aufgezeichnet. Das ist die
          Standardkonfiguration: :literal:`logging.hostMode` ist
          :literal:`hash` und kein Schlüssel ist gesetzt. Siehe
          :ref:`control-center-privacy`.
    *   - Ziele zeigen Kennungen statt Hostnamen.
        - :literal:`logging.hostMode` ist :literal:`hash`. Siehe
          :ref:`control-center-privacy`.
    *   - Ziele zeigen Hostnamen, obwohl :literal:`logging.hostMode`
          :literal:`hash` ist oder Ziele ausgeschaltet sind.
        - Sie wurden vor dem Wechsel aufgezeichnet und bleiben, bis die
          Aufbewahrungsfrist sie entfernt. Siehe
          :ref:`control-center-privacy`.
    *   - Viele Entscheidungen erscheinen als „Weitere Ziele“, oder die
          Zahlen sind niedriger als erwartet.
        - Eine Grenze wurde erreicht. Siehe :ref:`control-center-limits`
          und die Warnungen der Statistik im TYPO3-Log.
    *   - Eine Extension zeigt Requests, die sie nicht selbst sendet.
        - Siehe die Grenzen der Zuordnung unter
          :ref:`control-center-attribution`.

Für einen einzelnen Request sind das Entscheidungsprotokoll und
:literal:`http-guard:policy-check` (:ref:`operations-diagnostics`) die
richtigen Werkzeuge. Die Schaltzentrale enthält Zähler, keine einzelnen
Ereignisse.
