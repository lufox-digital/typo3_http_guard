.. _admin-incident:

=======================================================
Vorfallsbehandlung: plötzlicher Anstieg der Ablehnungen
=======================================================

Ein plötzlicher Anstieg abgelehnter ausgehender Anfragen hat eine von
zwei Ursachen: Ein Angreifer versucht, den Server für Anfragen an interne
Systeme zu missbrauchen (SSRF), oder eine Änderung hat eine berechtigte
Integration unterbrochen. Dieser Ablaufplan hilft, beides schnell zu
unterscheiden und zu reagieren, ohne den Schutz aufzugeben. Er ist an den
Vorfallsprozess der Organisation anzupassen.

.. _admin-incident-facts:

Schritt 1: Fakten sammeln
=========================

Die Ereignisse extrahieren und Ursachencodes, Zeit und Ziele betrachten.
Die Befehle sind unter :ref:`admin-auditing-analysis` erklärt. Sie lesen die
eigene Logdatei aus :ref:`admin-auditing-routing`. Ist sie nicht
eingerichtet, stattdessen :file:`var/log/typo3_*.log` lesen: Dorthin schreibt
TYPO3 Ablehnungen standardmäßig. In einer klassischen Installation
:file:`var/log/` durch :file:`typo3temp/var/log/` ersetzen.

.. code-block:: bash
    :caption: Ablehnungen nach Ursachencode, nach Stunde und nach Adressklasse

    sed -n 's/^.*Outbound HTTP policy decision - //p' var/log/typo3_http_guard_*.log > events.jsonl

    jq -r 'select(.decision == "deny") | .reasonCode' events.jsonl | sort | uniq -c | sort -rn

    jq -r 'select(.decision == "deny") | .time[0:13]' events.jsonl | sort | uniq -c

    jq -r 'select(.decision == "deny") | [(.addressClass // "-"), (.resolverSource // "-"), (.host // "-")] | @tsv' events.jsonl \
        | sort | uniq -c | sort -rn | head -20

Außerdem festhalten:

*   den Zeitpunkt der ersten Ablehnung der Serie,
*   die letzten Deployments, Policyänderungen, DNS-Änderungen und
    Infrastrukturänderungen vor diesem Zeitpunkt,
*   die Ausgabe von :literal:`http-guard:doctor` und
    :literal:`http-guard:config-check` auf einem betroffenen Server.

.. _admin-incident-classify:

Schritt 2: Einordnen
====================

.. list-table:: Anzeichen für eine Regression und für einen Angriff
    :header-rows: 1
    :widths: 50 50

    * - Eher eine unterbrochene Integration
      - Eher ein Angriff oder ein Scan
    * - Die Serie beginnt unmittelbar nach einem Deployment oder einer
        Infrastrukturänderung.
      - Der Serie ging keine Änderung voraus.
    * - Ein Host oder ein Profil ist betroffen.
      - Viele verschiedene Hosts oder Adressen sind betroffen.
    * - Ursachencodes :literal:`grant_invalid`,
        :literal:`endpoint_mismatch`,
        :literal:`resolution_unverified`,
        :literal:`proxy_unsupported`,
        :literal:`transport_unsupported`,
        :literal:`configuration_invalid`.
      - Ursachencodes :literal:`address_forbidden`,
        :literal:`invalid_target`, :literal:`scheme_forbidden`,
        :literal:`redirect_forbidden`; bei einem Verbindungsprofil auch
        :literal:`endpoint_mismatch`.
    * - Das Ziel ist ein bekanntes internes System.
      - Adressklassen :literal:`metadata_hard_deny`,
        :literal:`platform_hard_deny`, :literal:`loopback`,
        :literal:`link_local` oder :literal:`private_ipv4`;
        :literal:`resolverSource` ist :literal:`literal`.
    * - Die Häufigkeit entspricht der normalen Nutzung einer Funktion.
      - Die Häufigkeit deckt sich mit den Anfragen einzelner Clients im
        Webserver-Log.

Die Anzeichen sind Hinweise, keine Beweise. Auch ein neues Deployment
kann eine neue Schwachstelle enthalten, und auch eine unterbrochene
Integration kann :literal:`address_forbidden` erzeugen.

Die Prüfung der Metadatenadresse in einer Release-Pipeline (siehe
:ref:`developer-testing-pipeline`) protokolliert bei jedem Deployment
:literal:`metadata_hard_deny` mit :literal:`resolverSource`
:literal:`literal`. Solche Ereignisse mit den Zeitpunkten der Deployments
vergleichen, bevor sie als Angriff behandelt werden.

.. list-table:: Erste Maßnahme nach Ursachencode
    :header-rows: 1
    :widths: 35 65

    * - Vorherrschender Ursachencode
      - Erste Maßnahme
    * - :literal:`grant_invalid`
      - :literal:`expiresAt` des Profils und die Profil-ID in der
        Service-Konfiguration prüfen. Die Meldung der Exception im TYPO3-Log
        nennt ein abgelaufenes oder fehlendes Profil, und Ereignisse nennen
        ein abgelaufenes in :literal:`profileId`. Das Profil erst nach seinem
        Review verlängern. Nach einer Verlängerung erzeugen Worker, die noch
        mit der alten Policy laufen, diesen Code weiter, bis sie neu gestartet
        werden; sie lassen sich an ihrer :literal:`policyRevision` erkennen.
    * - :literal:`resolution_unverified`
      - Die Nameserver vom PHP-Host aus und :file:`/etc/resolv.conf`
        prüfen. Ein DNS-Ausfall betrifft alle Hostnamen zugleich.
    * - :literal:`proxy_unsupported`
      - Die Quelle finden: eine Proxyvariable in der Umgebung von PHP-FPM
        oder der Kommandozeile, die TYPO3-Einstellung
        :literal:`HTTP.proxy` oder eine Anfrageoption :literal:`proxy` im
        Code. :literal:`http-guard:doctor` nennt nur die Variablen seines
        eigenen Kommandozeilenprozesses; den PHP-FPM-Pool gesondert
        prüfen. Unter reinem CGI und mit HTTP Guard bis Version 0.1.5 auch
        unter den in :ref:`admin-pitfalls-network` genannten
        PHP-FPM-Releases führt ein Anfrage-Header :literal:`Proxy` eines
        Clients zur selben Ablehnung.
    * - :literal:`configuration_invalid`,
        :literal:`transport_unsupported`
      - Die Meldung im TYPO3-Log lesen und :literal:`http-guard:doctor`
        ausführen: Sie nennen die Ursache von
        :literal:`configuration_invalid`. Startet auch dieser Befehl nicht,
        sendet eine Extension eine Anfrage zu früh; wie sie zu finden ist,
        beschreibt :ref:`developer-troubleshooting-configuration-invalid`. Die
        installierten Versionen und die Policy mit dem letzten funktionierenden
        Release vergleichen; die Änderung zurückrollen.
    * - :literal:`endpoint_mismatch`
      - Bei einer HTTP-Anfrage: Das Zielsystem ist umgezogen, oder der Code
        ruft einen anderen Origin oder eine andere Methode auf. Mit dem Profil
        vergleichen. Bei einem Verbindungsprofil (:literal:`scheme` ist weder
        :literal:`http` noch :literal:`https`) mit :literal:`addressClass`
        :literal:`unknown`: Ein SSH-Server hat einen Host-Schlüssel gezeigt,
        der nicht gepinnt ist, ein FTP-Server hat eine andere Adresse oder
        einen anderen Port für die Datenverbindung genannt, oder der Code
        verwendet die falsche Clientart. In den ersten beiden Fällen das
        Ereignis als möglichen Angriff behandeln, bis der Betreiber des
        Servers die Änderung über einen zweiten Kanal bestätigt; den neuen
        Schlüssel nicht vorher pinnen.
    * - :literal:`address_forbidden`, :literal:`invalid_target`,
        :literal:`scheme_forbidden`, :literal:`redirect_forbidden`
      - Als möglichen Angriff behandeln, bis ein berechtigter Aufrufer
        gefunden ist.

Ein abgelaufenes oder unbekanntes Profil erzeugt nicht immer ein
Ereignis. :php:`forEndpoint()` wirft :literal:`grant_invalid`, ohne eines
zu schreiben, für ein unbekanntes Profil in jedem Modus und für ein
abgelaufenes Profil im Modus :literal:`enforce`. Mit der
Service-Konfiguration aus :ref:`developer-first-integration` geschieht
das bei der ersten Anfrage des Service, der den Ursachencode selbst
protokolliert. Ohne die Zeile :literal:`lazy` dieses Beispiels geschieht es,
wenn TYPO3 den Service erzeugt: Jede Seite, die den Service benötigt,
schlägt dann fehl, auch wenn sie keine Anfrage sendet. Nur gebundene
HTTP-Clients, die vor dem Ablauf erzeugt wurden, typischerweise in langlebigen
Workern, schreiben ein Ereignis mit diesem Code; bei einem abgelaufenen
Verbindungsprofil schreibt jeder Versuch eines. Das TYPO3-Log zusätzlich auf
:literal:`grant_invalid` überwachen und :literal:`expiresAt` prüfen, bevor
der Zeitpunkt erreicht ist; siehe :ref:`admin-setup-after`.

.. _admin-incident-attack:

Schritt 3a: Einen vermuteten Angriff eindämmen
==============================================

Die abgelehnten Anfragen wurden nicht an das abgelehnte Ziel gesendet. Drei
Codes verdienen einen genaueren Blick. Bei :literal:`endpoint_mismatch` für ein
Verbindungsprofil kann der Guard bereits verbunden gewesen sein: Einen
SSH-Host-Schlüssel vergleicht er nach dem Schlüsselaustausch und vor der
Anmeldung, Adresse und Port einer FTP-Datenverbindung nach der Anmeldung. Bei
:literal:`redirect_forbidden` wurde entweder die ursprüngliche Anfrage gesendet
und beantwortet und nur dem Redirect nicht gefolgt, oder die Anfrage wurde vor
dem Senden abgelehnt, weil ihre Option :literal:`allow_redirects` ungültig ist
oder :literal:`redirects.max` überschreitet; das Ereignis zeigt nicht, welcher
Fall vorliegt. :literal:`transport_unsupported` kann auch nach einer Antwort
gemeldet werden, wenn die verbundene Adresse nicht zu den geprüften Adressen
passt. Als Nächstes die Funktion finden, die die Eingabe des Angreifers annimmt:
Sie kann auch erlaubte Ziele erreichen oder einen ungeschützten Pfad verwenden.

1.  Den Modus :literal:`enforce` beibehalten. Die Policy nicht ändern.
2.  Die Spuren sichern: das Entscheidungsprotokoll, das TYPO3-Log und das
    Webserver-Log des Zeitraums kopieren, bevor die Rotation sie löscht.
3.  Den Einstiegspunkt finden. Die Logzeile des File-Writers von TYPO3
    enthält eine Request-ID, die für alle Logeinträge eines Webaufrufs
    gleich ist. Die Zeiten der Ereignisse mit dem Webserver-Log
    vergleichen: Welche URLs wurden in denselben Sekunden aufgerufen und
    von welchem Client? Typische Kandidaten sind Funktionen, die eine URL
    aus Benutzereingaben abrufen, zum Beispiel Importe, Feeds,
    Linkprüfungen, Vorschauen oder Webhooks. Solange die Anfragen
    andauern, TYPO3 den aufrufenden Code an die Ereignisse anhängen lassen;
    siehe :ref:`admin-auditing-caller`.
4.  Diese Funktion abschalten oder einschränken, bis sie korrigiert ist.
5.  Prüfen, was der Client sonst getan hat: Entscheidungen mit
    :literal:`allow` im selben Zeitraum, sofern sie in der Stichprobe
    liegen, und Anfragen an andere Funktionen.
6.  Die ungeschützten Pfade der betroffenen Funktion prüfen; siehe
    :ref:`admin-pitfalls-coverage`.
7.  Den Vorfall nach den Regeln der Organisation melden. Deutet das Verhalten
    auf eine Schwachstelle in HTTP Guard selbst hin, gehört die Meldung in die
    `vertrauliche Schwachstellenmeldung von GitHub
    <https://github.com/lufox-digital/typo3_http_guard/security/advisories/new>`_
    und nicht in ein öffentliches Issue. Das Verfahren beschreibt die Datei
    :file:`SECURITY.de.md` des Repositorys; was eine Meldung enthalten soll,
    steht unter :ref:`developer-troubleshooting-report`.

.. _admin-incident-regression:

Schritt 3b: Eine unterbrochene Integration reparieren
=====================================================

1.  Die Änderung ermitteln, die der Serie vorausging, und sie
    zurückrollen oder korrigieren: die Policy, die Version der Extension,
    den Dependency-Lock, DNS oder die Umgebung.
2.  Bei einem abgelaufenen Profil die Integration prüfen und ein neues
    :literal:`expiresAt` setzen.
3.  Bei einem umgezogenen Ziel :literal:`origin`,
    :literal:`allowedCidrs` und :literal:`resolver.staticHosts` gemeinsam
    korrigieren.
4.  :literal:`http-guard:config-check`, :literal:`http-guard:policy-check` und
    für ein Verbindungsprofil :literal:`http-guard:connection-check` ausführen,
    danach PHP-FPM und alle Worker neu starten.
5.  Mit einer echten Anfrage überprüfen.

.. warning::
    Mit :literal:`disabled` entfallen die Bewertung und die Ereignisse, und
    :literal:`observe` blockiert nicht mehr. Beides lässt den Server
    ungeschützt, solange die Ursache unbekannt ist. Besser ist es, die
    Änderung zurückzurollen. Lässt sich ein ungeschützter Modus nicht
    vermeiden, sollte es :literal:`observe` sein, damit weiterhin Ereignisse
    geschrieben werden. In diesem Fall den Zeitraum begrenzen und die
    Entscheidung festhalten. Keiner der beiden Modi hilft, wenn eine ungültige
    Policy, eine fremde Klasse anstelle der Request-Factory oder ein nicht
    aufrufbarer Handler TYPO3 mit :literal:`configuration_invalid` stoppt: Das
    geschieht in jedem Modus. Eine Anfrage, die eine Extension zu früh sendet,
    stoppt TYPO3 nur im Modus :literal:`enforce`. In den anderen Modi startet
    TYPO3, aber diese Anfrage geht ohne den Guard hinaus: die Extension
    korrigieren und dann zurückschalten; siehe
    :ref:`developer-troubleshooting-configuration-invalid`.

.. _admin-incident-avoid:

Was zu vermeiden ist
====================

*   :literal:`allowedCidrs` nicht erweitern und kein Profil für ein Ziel
    anlegen, das niemand erklären kann.
*   Die TLS-Prüfung auch dann nicht abschalten, wenn eine Integration ohne sie
    wieder funktionieren würde.
*   Die Logs nicht löschen oder kürzen, um Plattenplatz zu gewinnen,
    bevor sie gesichert sind.
*   Fehlende Ereignisse nicht als Beleg dafür werten, dass nichts
    geschehen ist: Die Zahl der Ereignisse ist begrenzt, und ungeschützte
    Pfade schreiben keine.

.. _admin-incident-followup:

Schritt 4: Nachbereiten
=======================

*   Die Ursache, den zeitlichen Ablauf und die Maßnahmen festhalten.
*   Einen Test für die korrigierte Funktion ergänzen; siehe
    :ref:`developer-testing`.
*   Den Schwellwert des Alarms anpassen, wenn der Alarm zu spät oder zu
    oft kam.
*   Die Bestandsaufnahme und die Profile aktualisieren; siehe
    :ref:`admin-setup-inventory`.
*   Prüfen, ob Netzwerkmaßnahmen den Vorfall unabhängig von HTTP Guard
    begrenzt hätten.
