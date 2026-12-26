.. _control-center:

==============
Schaltzentrale
==============

Das Backend-Modul :guilabel:`HTTP Guard` zeigt, wie der Guard über ausgehende
Verbindungen entschieden hat: welche Anfragen gegen die Policy verstießen,
welche Extension sie gesendet hat, wohin sie gingen und was zu tun ist. Das
Modul zählt HTTP-Anfragen und die Verbindungen eines
:ref:`Verbindungsprofils <connections>` (FTP, SSH, TCP, TLS) und nennt beides
Anfrage.

Administratoren finden es im Modulmenü unter :guilabel:`System > HTTP Guard`.
Redakteure sehen es nicht. Das Modul zeigt nur an: Es ändert weder die Policy
noch eine Anfrage.

.. figure:: /Images/ControlCenter/Overview.png
    :alt: Übersicht einer Beispiel-Website im Modus observe mit dem Hinweis auf trotzdem gesendete Verstöße, der Tabelle Das zuerst prüfen und drei offenen Punkten
    :zoom: lightbox

    Der obere Teil der :guilabel:`Übersicht`, hier von einer Beispiel-Website.

.. list-table:: Welche Ansicht welche Frage beantwortet
    :header-rows: 1

    *   - Frage
        - Wo nachsehen
    *   - Sind Anfragen gerade geschützt?
        - Der Kasten oben in der :guilabel:`Übersicht`.
    *   - Was ist zu tun?
        - :guilabel:`Das zuerst prüfen` und :guilabel:`Offene Punkte` in der
          :guilabel:`Übersicht`.
    *   - Was ginge kaputt, wenn der Modus von observe auf enforce wechselt?
        - :guilabel:`Policy-Verstöße` mit der Entscheidung
          :guilabel:`Trotzdem gesendet (alle)`. Anfragen, die eine Extension vor
          dem Ende des Starts von TYPO3 sendet, fehlen dort; wie sie im Log zu
          finden sind, zeigt :ref:`admin-setup-evaluate`.
    *   - Welche Hosts ruft eine Extension auf?
        - :guilabel:`Extensions`, die Zeile öffnen, dann der Button, der ihre
          Ziele zeigt.
    *   - Welche Extensions nutzen einen Host?
        - :guilabel:`Ziele`, nach dem Hostnamen suchen.
    *   - Welche Anfragen sind unverschlüsselt?
        - :guilabel:`Extensions` oder :guilabel:`Ziele`: Der Grund
          „Unverschlüsselte Anfragen (http://, ftp://, tcp://)“ steht unter der
          Einstufung oder, wenn ein anderer Grund mindestens gleich schwer
          wiegt, in den Details der Zeile.
    *   - Welche Anfragen laufen ohne Profil?
        - :guilabel:`Extensions` oder :guilabel:`Ziele` mit dem Filter
          :guilabel:`Ohne Profil`.
    *   - Welche Profile laufen ab oder brauchen ein Review?
        - :guilabel:`Offene Punkte` und :guilabel:`Profile`.

.. toctree::
    :maxdepth: 1
    :titlesonly:

    Views
    Levels
    Statistics

.. _control-center-setup:

Modul einrichten
================

Das Modul braucht die Core-Pakete :literal:`typo3/cms-backend` und
:literal:`typo3/cms-fluid`. HTTP Guard setzt sie nicht voraus: Ohne sie
arbeiten Guard und Aufzeichnung wie bisher, nur das Modul fehlt.

1.  Nach der Installation oder einem Update der Extension die Tabelle
    :literal:`tx_nrhttpguard_decision_stat` anlegen:

    .. code-block:: bash
        :caption: Statistiktabelle anlegen und Caches leeren

        vendor/bin/typo3 extension:setup
        vendor/bin/typo3 cache:flush

    Ohne Kommandozeile legt :guilabel:`Analyze Database Structure` im
    Wartungsmodul die Tabelle an (:guilabel:`System > Wartung` in TYPO3 14.3,
    :guilabel:`Verwaltungswerkzeuge > Wartung` in TYPO3 13.4).
2.  In den Extension-Einstellungen
    :confval:`statisticsEnabled <control-center-statistics-enabled>`
    einschalten (:ref:`control-center-settings`). Bis dahin wird nichts
    aufgezeichnet. Die Module für Wartung und Einstellungen zeigt TYPO3 nur
    System-Maintainern.
3.  Entscheiden, ob das Modul zeigen darf, wohin Anfragen gehen.
    Standardmäßig zeigt es das nicht: :ref:`control-center-destinations`.
4.  :literal:`http-guard:statistics-prune` täglich ausführen
    (:ref:`control-center-retention`).
5.  :guilabel:`System > HTTP Guard` öffnen. Die ersten Zahlen erscheinen,
    sobald TYPO3 oder eine Extension eine Anfrage über den Guard sendet.

Die Aufzeichnung ist standardmäßig aus: Eine Installation oder ein Update
speichert nichts, bis ein Administrator sie einschaltet. Fehlt bei
eingeschalteter Aufzeichnung die Tabelle oder eine Spalte dieser Version,
schreibt jeder Prozess, der eine Anfrage sendet, eine Warnung in das TYPO3-Log
und zählt nichts. Anfragen und Policy-Entscheidungen sind davon nicht betroffen.
:literal:`http-guard:doctor` meldet beides unter :literal:`statistics`:
:literal:`enabled` und :literal:`tableAvailable`.

.. _control-center-scope:

Was die Zahlen aussagen und was nicht
=====================================

Entscheidungen, nicht Anfragen
    Das Modul zählt jede Entscheidung des Guards über eine Anfrage, die durch
    einen geschützten Client läuft: über die registrierte
    :php:`RequestFactory`, gebundene Endpunkt-Clients, Public Fetch und die
    Clients eines Verbindungsprofils. Eine Anfrage kann mehrere Entscheidungen
    auslösen, zum Beispiel wenn einem Redirect gefolgt wird. Mit einem
    Verbindungsprofil ist jede Dateioperation und jeder Socket eine
    Entscheidung; ein abgelehnter SSH-Host-Schlüssel oder eine abgelehnte
    FTP-Antwort ist eine zweite. :literal:`http-guard:policy-check` und
    :literal:`http-guard:connection-check` werden nicht gezählt. Auch
    Entscheidungen über Anfragen, die vor der Registrierung des Guards am Ende
    des Starts von TYPO3 kommen, werden nicht gezählt; sie stehen nur im
    Entscheidungsprotokoll. Ein Client, den der Guard nicht erst erzeugt, zum
    Beispiel weil sein Profil fehlt oder abgelaufen ist, sendet keine Anfrage
    und hinterlässt keine Entscheidung.

Code am Guard vorbei bleibt unsichtbar
    Direkte cURL-Aufrufe, Sockets, Stream-Wrapper und HTTP-Clients fremder
    SDKs werden nicht geprüft und deshalb nicht gezählt. Dasselbe gilt für FTP
    und SSH ohne Verbindungsprofil. Das Modul **kann ungeschützte Verbindungen
    nicht erkennen**. Eine Extension, die in der Liste fehlt, kann trotzdem
    Verbindungen aufbauen. :ref:`security-coverage` nennt, was abgedeckt ist.

Modus observe und Modus disabled
    Im Modus :literal:`observe` wird eine Anfrage, die gegen die Policy
    verstößt, trotzdem gesendet; das Modul nennt sie „trotzdem gesendet“.
    Einzelne Prüfungen eines Verbindungsprofils blockieren auch in diesem
    Modus, zum Beispiel die des SSH-Host-Schlüssels. Im Modus
    :literal:`disabled` wird nichts geprüft und nichts aufgezeichnet, mit einer
    Ausnahme: Hat eine andere Extension die HTTP-Handler des Guards verändert,
    lehnt der Guard Anfragen auch in diesem Modus ab, und diese Ablehnungen
    werden aufgezeichnet.

Die Extension ergibt sich aus dem Aufrufstapel
    Die Regeln und die Fälle, in denen sie falsch liegen, stehen unter
    :ref:`control-center-attribution`.

Eine Einstufung ist ein Hinweis
    Sie sagt, was zuerst zu prüfen ist. Sie belegt keine Schwachstelle, und
    eine niedrige Einstufung belegt keine Sicherheit. Siehe
    :ref:`control-center-risk`.

Die Zahlen sind eine Untergrenze
    Zähler werden geschrieben, wenn ein Webaufruf oder ein Befehl endet. Ein
    Prozess, der abgebrochen wird, verliert seine Zähler, und
    :ref:`Obergrenzen <control-center-limits>` beschränken, wie viele behalten
    werden. Das TYPO3-Log nennt, wie viele Entscheidungen ein Prozess nicht
    zählen konnte. Es nennt weder die Verluste eines abgebrochenen Prozesses
    noch die Zahl der Entscheidungen, die fielen, während die Aufzeichnung nach
    einem fehlgeschlagenen Schreiben pausierte. Siehe
    :ref:`control-center-writes`.

Fehlende Zahlen bedeuten nicht null
    Die Übersicht lässt Diagramme und Summen weg, solange nichts aufgezeichnet
    wurde und wenn sich die Zähler nicht lesen lassen. Die anderen Seiten nennen
    statt einer leeren Liste die Ursache. Lassen sich die Zähler nicht lesen,
    endet ein Export mit einem Fehler statt mit einer Datei ohne Zeilen.

.. _control-center-coverage:

Kein Zähler heißt nicht: keine Anfrage
    Die Zähler sprechen nur für die Zeit, in der aufgezeichnet wurde. Ist die
    Aufzeichnung aus oder liegt mehr als ein Zehntel des Zeitraums vor seinem
    ersten Zähler, nennt das Modul kein Profil unbenutzt, und ein
    Export ist als unvollständig gekennzeichnet. Ein Hinweis nennt den ersten
    Zähler. Eine spätere Pause der Aufzeichnung ist nicht erkennbar.

Bei einer ungültigen Policy fehlt auch das Modul
    TYPO3 beantwortet dann jede Seite mit einem Fehler, auch im Backend. Auf
    der Kommandozeile hilft :literal:`http-guard:config-check`.

.. _control-center-troubleshooting:

Fehlersuche
===========

.. list-table:: Symptome und Ursachen
    :header-rows: 1

    *   - Symptom
        - Ursache
    *   - Das Modul fehlt im Menü.
        - Die Person hat keine Administratorrechte, die Caches wurden nach dem
          Update nicht geleert, oder :literal:`typo3/cms-backend` oder
          :literal:`typo3/cms-fluid` ist nicht installiert.
    *   - „HTTP Guard ist nicht korrekt eingerichtet“
        - Eine Extension oder das Projekt hat die HTTP-Handler des Guards
          verändert oder seine RequestFactory oder die Client-Factory von TYPO3
          ersetzt, TYPO3 kann mit seinen HTTP-Einstellungen keinen HTTP-Client
          erzeugen, oder sein Service-Container stammt noch aus den Dateien von
          0.2.0 oder früher; siehe :ref:`installation-update`. Der Kasten nennt
          auf Englisch den Handler, die Klasse, die Einstellungen oder die
          nötigen Schritte. Die Prüfung läuft im Webaufruf des Moduls. Der
          Befehl :literal:`http-guard:doctor` findet nichts, wenn eine Extension
          die Handler nur in Webaufrufen verändert.
    *   - „Statistiktabelle nicht verfügbar“
        - Die Tabelle wurde nicht angelegt, oder ein Update brachte eine neue
          Spalte mit, und :literal:`extension:setup` lief danach nicht. Siehe
          :ref:`control-center-setup`.
    *   - „Die Zahlen konnten nicht gelesen werden“
        - Die Datenbank hat eine Abfrage abgelehnt oder abgebrochen, obwohl die
          Tabelle vollständig ist. Im TYPO3-Log steht der Eintrag „The decision
          statistics could not be read.“ mit der Meldung der Datenbank.
    *   - Keine Entscheidungen, obwohl Anfragen gesendet wurden.
        - Die Aufzeichnung ist aus, was der Standardwert ist, oder sie pausiert
          nach einem fehlgeschlagenen Schreiben, was das TYPO3-Log meldet. Oder
          die Zähler eines laufenden Prozesses sind noch nicht geschrieben, der
          Modus ist :literal:`disabled`, oder die Anfragen laufen am Guard
          vorbei.
    *   - Als Ziel steht „Nicht aufgezeichnet“.
        - So ist es standardmäßig. Siehe :ref:`control-center-destinations`.
    *   - Als Ziel steht „Unbekannt“.
        - Der Guard hat schon die URL abgelehnt: Sie ist ungültig, oder ihr
          Schema ist weder HTTP noch HTTPS.
    *   - Als Ziel steht „Weitere Ziele“, oder die Zahlen sind niedriger als
          erwartet.
        - Eine Obergrenze wurde erreicht. Siehe :ref:`control-center-limits`
          und die Warnungen der Statistik im TYPO3-Log.
    *   - Als Ziel stehen Zeichen wie :literal:`3f9a1c20b7de` statt Hostnamen.
        - Das Modul zeichnet Pseudonyme auf. Siehe
          :ref:`control-center-destinations`.
    *   - Hostnamen sind zu sehen, obwohl Pseudonyme eingestellt oder Ziele
          ausgeschaltet sind.
        - Sie wurden vor der Änderung im Klartext aufgezeichnet. Das Modul
          ersetzt sie nur dann durch Pseudonyme, wenn
          :literal:`logging.hostMode` auf :literal:`hash` steht und ein
          Schlüssel vorhanden ist. Siehe :ref:`control-center-privacy`.
    *   - Bei einer Extension stehen Anfragen, die sie nicht selbst sendet.
        - Siehe :ref:`control-center-attribution`.

Einzelne Anfragen lassen sich mit dem Entscheidungsprotokoll und
:literal:`http-guard:policy-check` untersuchen
(:ref:`operations-diagnostics`).
