.. _control-center-views:

====================
Ansichten und Filter
====================

Jede Ansicht umfasst einen Zeitraum: die letzten 24 Stunden, 7 Tage oder 30
Tage. Das Modul merkt sich den Zeitraum für jeden Benutzer. Zeiten stehen in
der Zeitzone des Servers und im Datumsformat der Installation.

.. _control-center-overview:

Übersicht
=========

Zustand
    Der Kasten oben nennt den Modus des Guards, ob Anfragen geschützt sind, und
    die Verstöße der letzten 24 Stunden und 7 Tage. Im Modus observe sagt er
    auch, weshalb der Modus enforce jede Anfrage blockieren würde, zum Beispiel
    wegen einer Proxy-Variablen des PHP-Prozesses.

Das zuerst prüfen
    Die fünf Policy-Verstöße mit der höchsten Einstufung, davon die häufigsten
    zuerst. Der Pfeil öffnet eine Zeile: Sie sagt, was passiert ist, was zu tun
    ist und wo nachzusehen ist.

Offene Punkte
    Was ein Administrator entscheiden muss, das Dringendste zuerst: Profile, die
    abgelaufen sind, innerhalb von 30 Tagen ablaufen oder ein Review brauchen,
    HTTP-Einstellungen von TYPO3, mit denen der Modus :literal:`enforce` jede
    Anfrage ablehnen würde, Proxy-Variablen des PHP-Prozesses, eine Policy, die
    Anfragen ohne TLS-Prüfung erlaubt, und Ziele, die nicht aufgezeichnet
    werden.

Entscheidungen in diesem Zeitraum
    Die Anzahl der Entscheidungen, der erlaubten, der blockierten und der
    trotzdem gesendeten, dazu je ein Diagramm für Verstöße und für erlaubte
    Entscheidungen. :guilabel:`Zahlen als Tabelle anzeigen` nennt die Werte.

Entscheidungen je Zeitraum
    Dieselben Zahlen für alle drei Zeiträume nebeneinander.

Guard und Aufzeichnung
    Modus und Revision der Policy, die Größe der Tabelle, die älteste Stunde,
    die letzte Entscheidung und die Form, in der Ziele aufgezeichnet werden.

.. _control-center-lists:

Listen
======

.. list-table:: Die vier Listen
    :header-rows: 1

    *   - Ansicht
        - Eine Zeile für
    *   - :guilabel:`Policy-Verstöße`
        - Jede Kombination aus Grund, Extension, Ziel und Profil. Die Details
          erklären die Regel, nennen den nächsten Schritt und sagen, ob die
          Anfragen noch gesendet werden.
    *   - :guilabel:`Extensions`
        - Jede Extension, jedes Composer-Paket und jeden anderen Aufrufer mit
          Einstufung.
    *   - :guilabel:`Ziele`
        - Jedes Ziel mit den Extensions, die es aufgerufen haben. Die Details
          nennen die Profile, deren Origin oder Ziel es ist.
    *   - :guilabel:`Profile`
        - Jedes Endpunktprofil und jedes Verbindungsprofil der Policy mit
          verantwortlicher Stelle, Zweck, Review-Termin, Ablauf und Nutzung.
          Profile, die in Entscheidungen vorkommen, aber nicht mehr in der
          Policy stehen, sind ebenfalls aufgeführt.

Jede Liste zeigt 25 Zeilen je Seite. Ein Klick auf eine Spaltenüberschrift mit
Sortiersymbol sortiert die Liste, ein zweiter kehrt die Reihenfolge um. Die
Buttons in den Details öffnen eine andere Ansicht, die nur zeigt, was zu der
Zeile gehört.

.. figure:: /Images/ControlCenter/PolicyViolations.png
    :alt: Liste der Policy-Verstöße mit Filtern und fünf Zeilen, die erste davon aufgeklappt mit den Antworten auf Was ist passiert, Was ist zu tun und Wo
    :zoom: lightbox

    :guilabel:`Policy-Verstöße` mit einer aufgeklappten Zeile.

.. list-table:: Filter
    :header-rows: 1

    *   - Filter
        - Wirkung
    *   - Suche
        - Durchsucht die Spalten, die unter dem Feld stehen. Bei Pseudonymen
          findet die Suche den vollständigen Hostnamen oder die ersten Zeichen
          des Pseudonyms (mindestens 6).
    *   - Entscheidung
        - Zeilen mit mindestens einer solchen Entscheidung. Ihre Zahlen zählen
          weiterhin alle Entscheidungen: Eine 0 heißt immer, dass es keine gab.
    *   - Einstufung
        - Zeilen mit dieser oder einer höheren Einstufung.
    *   - Profil
        - Mit oder ohne Profil. HTTP-Anfragen an öffentliche Hosts brauchen
          kein Profil: Ein fehlendes ist kein Fehler. Interne Ziele
          funktionieren nur mit Profil, ebenso FTP, SSH und andere
          Verbindungen.
    *   - Extension
        - Nur Entscheidungen dieser Extension. Unter :guilabel:`Profile` nur
          die Profile, die sie im Zeitraum verwendet hat.
    *   - Profilname, Ziel
        - Genau ein Profil oder ein Ziel. Die Buttons in den Details einer Zeile
          setzen diese Filter; das Formular zeigt sie nur, solange sie gesetzt
          sind. Die Auswahl :guilabel:`Alle` entfernt sie.

Ein anderer Tab übernimmt die Filter, die er ebenfalls hat, nicht aber Suche,
Sortierung und Seite.

Die Adresse einer gefilterten Liste enthält die Filter und lässt sich deshalb
als Lesezeichen speichern. Ein Hostname in der Suche oder im Filter für ein Ziel
steht damit auch im Verlauf des Browsers und im Zugriffslog des Webservers.

.. _control-center-periods:

So wird ein Zeitraum gezählt
============================

*   Zähler gelten je Stunde. Ein Zeitraum beginnt zur vollen Stunde und
    schließt die laufende ein: „24 Stunden“ sind die laufende Stunde und die 23
    Stunden davor.
*   Die Diagramme zeigen Stunden für 24 Stunden und Tage für längere Zeiträume.
    Die erste und die letzte Säule umfassen oft nur einen Teil ihres Tages. Eine
    Zeile unter dem Diagramm nennt diese Säulen und die abgedeckte Zeit.
*   Zeiten und Zahlen gelten nur für den Zeitraum. „oder früher“ steht neben der
    Zeit einer ersten Anfrage, die in die erste Stunde mit Zählern fällt: Solche
    Anfragen kann es auch vor dieser Stunde gegeben haben.
*   Tage vor der Aufbewahrungsfrist sind gestrichelt umrandet: Ihre Zähler
    wurden entfernt. In der Tabelle steht dafür „nicht zählbar“.
*   Im Durchsetzungsmodus erzeugt der Guard für ein Endpunktprofil nach dessen
    Ablauf keinen Client mehr. Die Liste zeigt dann, was vor dem Ablauf gezählt
    wurde und was Prozesse mit einem älteren Client noch senden wollen, meist
    langlebige Worker. Ohne eine solche Entscheidung steht dort „nicht
    zählbar“. Ob das Profil noch gebraucht wird, zeigt sie nicht; das weiß nur
    die verantwortliche Stelle. Im Beobachtungsmodus wird die Nutzung auch nach
    dem Ablauf gezählt, die eines Verbindungsprofils in beiden Modi.

.. _control-center-export:

CSV-Export
==========

Der Button :guilabel:`Exportieren` im Kopf des Moduls schreibt alle Zeilen der
Liste mit ihren Filtern und ihrer Sortierung in eine Datei. Der Export der
Übersicht enthält die Policy-Verstöße des Zeitraums. Lassen sich die Zähler
nicht lesen, kommt statt einer Datei ein Fehler mit dem Status 503.

.. list-table:: Zwei Formate
    :header-rows: 1

    *   - Format
        - Eigenschaften
    *   - :guilabel:`CSV (Komma, UTF-8)`
        - Für Skripte und Importe: Komma, UTF-8 ohne Byte Order Mark.
    *   - :guilabel:`CSV für Excel (Semikolon)`
        - Zum Öffnen per Doppelklick in einem deutsch eingestellten Excel:
          Semikolon, UTF-8 mit Byte Order Mark.

In beiden Formaten steht jedes Feld in Anführungszeichen, und Zeilen enden mit
CRLF. Spaltennamen und Codes sind in jeder Backend-Sprache englisch und ändern
sich nicht mit den Texten der Oberfläche; Zeiten stehen in UTC. Ein Feld, das
eine Tabellenkalkulation als Formel lesen würde, beginnt mit einem Apostroph.

Die letzten Spalten sind in jeder Zeile gleich, damit sich eine Datei selbst
erklärt:

.. list-table:: Spalten am Ende jedes Exports
    :header-rows: 1

    *   - Spalte
        - Inhalt
    *   - :literal:`analysis_complete`
        - :literal:`no`, wenn die Auswertung gekürzt wurde
          (:ref:`control-center-limits`) oder die Zähler nicht den ganzen
          Zeitraum abdecken (:ref:`Abdeckung <control-center-coverage>`). Der
          Dateiname endet dann auf :file:`-incomplete.csv`: Zahlen und Zeilen
          können fehlen.
    *   - :literal:`site`, :literal:`exported_at_utc`
        - Name der Installation und Zeitpunkt des Exports.
    *   - :literal:`period_start_utc`, :literal:`period_end_utc`,
          :literal:`filter`
        - Was die Datei umfasst. Der Name einer gefilterten Datei enthält
          :file:`-filtered`.
    *   - :literal:`guard_mode_now`, :literal:`policy_revision_now`
        - Modus und Policyrevision zum Zeitpunkt des Exports, nicht zum
          Zeitpunkt der Entscheidungen.

Der Export von :guilabel:`Profile` enthält beide Arten; :literal:`profile_kind`
ist :literal:`endpoint` oder :literal:`connection`. Eine leere Zahl bei einem
Endpunktprofil bedeutet „nicht zählbar“, nicht null.
