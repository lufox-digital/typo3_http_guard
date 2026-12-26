.. _connections-operations:

================================
Gebundene Verbindungen betreiben
================================

Diese Seite richtet sich an Administratoren, die Integrationen mit
Verbindungsprofilen betreiben. Sie beschreibt, was PHP und libcurl
bereitstellen müssen, wie sich ein Profil vor dem ersten Einsatz prüfen lässt,
was das Log zeigt und welche Grenzen einzuplanen sind.

.. contents:: Auf dieser Seite
    :local:

.. _connections-operations-requirements:

Laufzeitvoraussetzungen
=======================

*   **Dateiübertragungen** brauchen PHPs cURL-Extension mit libcurl 7.60.0
    oder neuer und FTP-Unterstützung. In 7.59.0, der ersten Version mit dem
    Pin für mehrere Adressen, konnte eine Serverantwort Speicher im FTP-Code
    beschädigen (CVE-2018-1000300). :literal:`ftps` und :literal:`ftpes`
    brauchen zusätzlich FTPS-Unterstützung und ein TLS-Backend in libcurl.
    :literal:`ftpes` braucht libcurl 7.79.0 oder neuer: In älteren
    Versionen konnte eine Serverantwort das verlangte TLS-Upgrade
    aufheben (CVE-2021-22946, CVE-2021-22947). Hat eine
    Distribution die Korrektur in eine ältere Version übernommen, ist das
    nicht erkennbar; auch diese Version wird abgelehnt.
*   :literal:`ftps` und :literal:`ftpes` zu einem Profil, dessen Host eine
    IP-Adresse ist, werden mit libcurl 8.5.0 bis 8.6.x und mbedTLS
    abgelehnt: Diese Versionen prüfen das Zertifikat eines solchen Hosts
    nicht (CVE-2024-2466).
*   Ein Upload über :literal:`ftps` oder :literal:`ftpes` nutzt TLS 1.2,
    wenn libcurl älter als 8.9.0 ist, zum Beispiel unter Ubuntu 22.04 und
    24.04, Debian 11 und 12 und RHEL 8 und 9. Mit TLS 1.3 schließt eine
    solche Version die Datenverbindung zu früh, und ein Server wie vsftpd
    behält dann nur einen Teil der Datei. Ein Download oder eine
    Verzeichnisliste über :literal:`ftps` nutzt TLS 1.2, wenn libcurl älter
    als 7.63.0 ist, zum Beispiel unter RHEL 8. Eine solche Version nimmt
    eine Session in TLS 1.3 nicht wieder auf, und vsftpd und ProFTPD lehnen
    eine Datenverbindung ohne Wiederaufnahme in der Voreinstellung ab.
    Nimmt der Server nur TLS 1.3 an, enden diese Operationen vor der
    Anmeldung mit :literal:`tls_failed`. Das geschieht auch bei einem
    Server, der für sein Zertifikat kein TLS 1.2 anbietet. Ein Beispiel ist
    vsftpd 3.0.5 unter Alpine Linux 3.22 mit einem ECDSA-Zertifikat und ohne
    die Einstellung :literal:`ssl_ciphers`. In einem Test mit diesem Server
    half jede dieser Änderungen: :literal:`ssl_ciphers=HIGH` setzen, ein
    RSA-Zertifikat verwenden oder PHP mit einem neueren libcurl betreiben
    (getestet mit 8.14.1).
*   Mit libcurl 8.6.0 kann ein Download oder eine Verzeichnisliste über
    :literal:`ftps` oder :literal:`ftpes` stehen bleiben und mit
    :literal:`timeout` enden, zum Beispiel mit vsftpd. Das ist ein Fehler
    allein dieser Version von libcurl.
*   Ein Profil, zu dessen freigegebenen Adressen eine IPv6-Adresse gehört,
    braucht für Dateiübertragungen ein libcurl mit IPv6-Unterstützung.
    Versionen vor 7.78.0 überspringen einen Pin, den sie nicht verwenden
    können, und lösen den Namen selbst auf; deshalb lehnt der Client die
    Verbindung ab. :literal:`http-guard:connection-check` wendet dieselbe
    Prüfung auf die Adressen an, die der Befehl freigibt.
*   **Sockets** brauchen PHPs Stream-Socket-Funktionen. Ein
    :literal:`tls`-Profil braucht die OpenSSL-Extension.

Eine fehlende Voraussetzung wird als :literal:`transport_unsupported`
gemeldet. Es gibt keinen Rückfall auf eine Verbindung ohne Pin oder ohne
Verschlüsselung.

.. _connections-operations-diagnostics:

Diagnosebefehl
==============

:literal:`http-guard:connection-check` schreibt JSON, wie die Befehle in
:ref:`operations-diagnostics`. Der Befehl öffnet nie eine Verbindung zum
Ziel und sendet keine Zugangsdaten. Mit einer Profil-ID löst er den Host
auf; mit :literal:`--no-dns` bleibt er offline.

.. code-block:: bash
    :caption: Composer-Projekt; für klassische Projekte CLI-Pfad ersetzen

    vendor/bin/typo3 http-guard:connection-check
    vendor/bin/typo3 http-guard:connection-check erp-files
    vendor/bin/typo3 http-guard:connection-check erp-archive --no-dns

Ohne ID listet der Befehl alle Profile und endet mit 0:

.. list-table:: Felder eines Inventareintrags
    :header-rows: 1
    :widths: 28 72

    * - Feld
      - Bedeutung
    * - :literal:`id`, :literal:`target`
      - Profil-ID sowie Schema, Host und wirksamer Port.
    * - :literal:`client`
      - :literal:`fileTransfer`, :literal:`socket` oder
        :literal:`sshSocket`: die Factory-Methode, die dieses Profil
        annimmt, also :php:`fileTransfer()`, :php:`openSocket()` oder
        :php:`openSshSocket()`.
    * - :literal:`transportSecurity`
      - :literal:`tls`, :literal:`ssh` oder :literal:`none`.
        :literal:`ssh` bedeutet, dass Host-Schlüssel gepinnt sind; die
        SSH-Bibliothek muss sie weiterhin prüfen, siehe
        :ref:`connections-ssh`. :literal:`none` kennzeichnet :literal:`ftp`
        und :literal:`tcp`.
    * - :literal:`dataPorts`
      - Erster und letzter Port, den der FTP-Server für die Datenverbindung
        nennen darf; :literal:`null` bei jedem anderen Schema.
    * - :literal:`hostKeyFingerprints`
      - SHA-256-Fingerabdrücke der gepinnten SSH-Host-Schlüssel.
    * - :literal:`reviewOverdue`, :literal:`expired`
      - :literal:`reviewAfter` ist überschritten; :literal:`expiresAt` ist
        überschritten.

Mit einer ID bewertet der Befehl das Profil wie ein Client im Modus
:literal:`enforce`, bis zu dem Punkt, an dem eine Verbindung geöffnet würde.
In den Modi :literal:`observe` und :literal:`disabled` belegt ein negatives
Ergebnis nicht, dass ein Client anhält: Er versucht die Verbindung auch dann,
wenn das Profil abgelaufen ist, die Policy die Adresse ablehnt, der Host nicht
überprüfbar ist oder eine Proxyvariable gesetzt ist; siehe
:ref:`connections-operations-modes`. In diesen beiden Modi prüft der Befehl
nicht, ob libcurl eine freigegebene IPv6-Adresse verwenden kann.

.. code-block:: json
    :caption: Ausgabe für ein erlaubtes Profil (Policyrevision gekürzt)

    {
        "mode": "enforce",
        "decision": "allow",
        "reasonCode": null,
        "profileId": "erp-files",
        "policyRevision": "e52689d5f84f…",
        "target": "ftpes://files.erp.internal.example:21",
        "client": "fileTransfer",
        "transportSecurity": "tls",
        "dataPorts": [1024, 65535],
        "hostKeyFingerprints": [],
        "reviewOverdue": false,
        "expired": false,
        "connectionOpened": false,
        "diagnosticOnly": true
    }

.. list-table:: Exitcodes von :literal:`http-guard:connection-check`
    :header-rows: 1
    :widths: 12 88

    * - Code
      - Bedeutung
    * - 0
      - Inventar, oder die Policy erlaubt das Profil und die
        Laufzeitumgebung kann es durchsetzen.
    * - 2
      - Ablehnung: :literal:`deny`, oder :literal:`would_deny` im Modus
        :literal:`observe`. Dazu gehört ein abgelaufenes Profil. Eine
        unbekannte ID ist in jedem Modus :literal:`deny`, und
        :literal:`message` nennt sie.
    * - 3
      - Ungültige Konfiguration (:literal:`deny`) oder
        :literal:`unverifiable`: Es fehlt eine Laufzeitvoraussetzung
        (:literal:`transport_unsupported`), oder im Prozess ist eine
        Proxyvariable gesetzt (:literal:`proxy_unsupported`).
    * - 4
      - :literal:`unverifiable`: Der Host war nicht überprüfbar. DNS ist
        gescheitert, oder :literal:`--no-dns` wurde für einen DNS-Namen ohne
        statischen Eintrag verwendet.

:literal:`connectionOpened=false` bedeutet genau das: Der Befehl hat den
Server nicht kontaktiert. Er prüft weder Erreichbarkeit noch Zugangsdaten,
Serverzertifikat oder SSH-Host-Schlüssel. Er ist als der Benutzer und in
der Umgebung des Web- oder Workerprozesses auszuführen; Proxyvariablen und
Resolverergebnisse einer anderen Shell sagen nichts über diesen Prozess.

.. _connections-operations-events:

Entscheidungsereignisse
=======================

In den Modi :literal:`enforce` und :literal:`observe` erzeugt jede Operation
eines Clients für Dateiübertragungen und jeder Aufruf von :php:`openSocket()`
oder :php:`openSshSocket()` eine Policyentscheidung. Der Diagnosebefehl meldet
seine Bewertung ebenfalls, in jedem Modus, außer wenn :literal:`--no-dns` sie
beendet, weil der Host ein DNS-Name ohne statischen Eintrag ist. Ein
Host-Schlüssel, der in einem SSH-Profil nicht gepinnt ist, erzeugt ein zweites
Ereignis mit der Entscheidung :literal:`deny` und dem Ursachencode
:literal:`endpoint_mismatch`. Eine abgelehnte passive Antwort eines
FTP-Servers tut dasselbe; im Modus :literal:`observe` lautet die Entscheidung
:literal:`would_deny`, und die Übertragung läuft weiter. Die Clients melden im
Modus :literal:`disabled` kein Ereignis. Eine unbekannte oder entfernte
Profil-ID erzeugt in keinem Modus ein Ereignis: Die Factory lehnt sie mit
:literal:`grant_invalid` ab, bevor ein Client existiert, daher ist sie nur an
der Exception im aufrufenden Code zu erkennen.

Ereignisse werden über denselben Reporter gemeldet, mit demselben
Logkanal, derselben Meldung und denselben Feldern wie HTTP-Entscheidungen;
siehe :ref:`operations-logging`. Bei einer Verbindung ist
:literal:`profileId` die ID des Verbindungsprofils, :literal:`scheme` das
Schema des Profils und :literal:`port` sein Port. Alle Ereignisse einer
Operation oder eines Socket-Aufrufs tragen dieselbe Korrelations-ID. Die
Protokollierung des Hosts folgt :literal:`logging.hostMode`. Pfade,
Dateinamen, Benutzernamen, Passwörter und Serverantworten sind nie Teil eines
Ereignisses.

Wie bei HTTP werden Entscheidungen mit :literal:`allow` nicht protokolliert,
solange :literal:`logging.allowedSampleRate` nicht erhöht ist. Ablehnungen
durch den Client selbst, etwa wegen eines ungültigen Pfads, werden als
:literal:`deny`-Ereignisse mit ihrem Ursachencode gemeldet und unterliegen
wie alle Ablehnungen :literal:`logging.denyRateLimitPerMinute`.

Das Backend-Modul zählt diese Ereignisse zusammen mit denen von
HTTP-Anfragen, sobald die Aufzeichnung eingeschaltet ist, nicht aber die
Bewertungen von :literal:`http-guard:connection-check`; siehe
:ref:`control-center`.

Eine Verbindung, die erlaubt war, aber gescheitert ist, ist **kein**
Entscheidungsereignis. Der Client wirft
:php:`OutboundConnectionException`; deren :php:`category()` ist im eigenen
Service zu protokollieren, wie es die Beispiele in :ref:`connections-usage`
tun.

.. _connections-operations-reasons:

Ursachencodes für Verbindungen
==============================

Die Codes sind die festen Werte aus :ref:`operations-reasons`. Die folgende
Tabelle nennt, was sie bei Verbindungsprofilen auslöst.

.. list-table:: Ursachencodes einer abgelehnten Verbindung
    :header-rows: 1
    :widths: 26 40 34

    * - Code
      - Auslöser
      - Nächster Schritt
    * - :literal:`grant_invalid`
      - Unbekannte oder entfernte Profil-ID, die ID eines
        Endpunktprofils oder ein abgelaufenes Profil. Eine unbekannte
        oder entfernte ID wird ohne Ereignis abgelehnt.
      - ID und :literal:`expiresAt` prüfen. Die Meldung der Exception nennt das
        Profil.
    * - :literal:`endpoint_mismatch`
      - Eine aufgelöste Adresse liegt außerhalb von :literal:`allowedCidrs`,
        das Profil gehört zur anderen Clientart, ein SSH-Server hat einen
        Host-Schlüssel gezeigt, der nicht in :literal:`hostPublicKeys` gepinnt
        ist (nur im Ereignis; der Code erhält :literal:`host_key_rejected`),
        oder die passive Antwort eines FTP-Servers nennt eine andere Adresse
        oder einen Port außerhalb von :literal:`dataPorts`.
      - Vollständige Adressliste des Hosts mit dem Profil abgleichen; die in
        :literal:`client` genannte Factory-Methode verwenden. Bei einem nicht
        gepinnten Host-Schlüssel den neuen Schlüssel vom Betreiber des Servers
        bestätigen lassen, bevor das Profil geändert wird; siehe
        :ref:`connections-ssh-host-keys`. Bei einem FTP-Server hinter einer
        Adressübersetzung dessen passive Adresse und Portbereich so
        einstellen, dass seine Antworten die Adresse nennen, mit der sich der
        Client verbindet.
    * - :literal:`address_forbidden`
      - Eine Adresse liegt in einem Netz aus :literal:`deniedCidrs`, fällt
        unter eine feste Sperre oder ist eine Loopback-Adresse ohne
        :literal:`allowLoopback`.
      - Adresse mit dem Betreiber klären. Eine feste Sperre lässt sich
        durch kein Profil aufheben.
    * - :literal:`resolution_unverified`
      - DNS hat nichts Verwertbares geliefert oder war nicht erreichbar.
      - DNS und :literal:`resolver.staticHosts` prüfen.
    * - :literal:`resolution_limit`
      - Der Host löst zu mehr Adressen auf, als der Resolver annimmt, seine
        CNAME-Kette ist zu lang, oder sie enthält einen Zyklus.
      - DNS-Daten korrigieren; der Resolver kürzt die Adressliste nie selbst.
    * - :literal:`invalid_target`
      - Ein Pfad auf dem Server verletzt die Regeln aus
        :ref:`connections-usage-paths`.
      - Aufrufenden Code korrigieren; die Pfadregeln nicht umgehen.
    * - :literal:`option_forbidden`
      - Ein Timeout oder eine Größengrenze außerhalb des Bereichs, ein leerer
        Benutzername, etwa weil dem Prozess die Umgebungsvariable fehlt,
        Zugangsdaten mit Steuerzeichen oder Überlänge oder ein Argument
        :php:`$sink` oder :php:`$source`, das kein Stream ist. Abgelehnte
        Zugangsdaten hinterlassen kein Ereignis.
      - Die Umgebung des Web- oder Workerprozesses prüfen, dann den aufrufenden
        Code korrigieren.
    * - :literal:`transport_unsupported`
      - Eine Laufzeitvoraussetzung fehlt, die Übertragung ließ sich nicht
        konfigurieren, oder die verbundene Gegenstelle war keine
        freigegebene Adresse.
      - :ref:`connections-operations-requirements` prüfen. Eine
        abweichende Gegenstelle in einer unterstützten Laufzeitumgebung ist
        ein Fehler der Extension und zu melden.
    * - :literal:`proxy_unsupported`
      - Eine der Variablen :literal:`http_proxy`, :literal:`https_proxy`,
        :literal:`all_proxy`, :literal:`no_proxy`, :literal:`ftp_proxy`
        und :literal:`ftps_proxy`, in beliebiger Groß- und
        Kleinschreibung, hat in der Umgebung des Prozesses einen Wert
        (Modus :literal:`enforce`). Dann wird jede Verbindungsart abgelehnt,
        auch Sockets.
      - Diese Variablen in der Umgebung des Web- oder Workerprozesses
        suchen; weder die Ablehnung noch
        :literal:`http-guard:connection-check` nennt sie, und
        :literal:`http-guard:doctor` listet nur die ersten vier. Die
        Variable für diesen Prozess entfernen. Verbindungen über einen
        Proxy werden nicht unterstützt.
    * - :literal:`configuration_invalid`
      - Die Konfiguration, einschließlich eines Verbindungsprofils, ist
        ungültig.
      - :literal:`http-guard:config-check` ausführen, der Befehl nennt jeden
        Fehler.

.. _connections-operations-failures:

Fehlerkategorien
================

:php:`OutboundConnectionException::category()` liefert einen der folgenden
festen Werte. Die Meldung der Exception enthält nichts weiter.

.. list-table:: Kategorien einer gescheiterten Verbindung
    :header-rows: 1
    :widths: 28 72

    * - Kategorie
      - Bedeutung
    * - :literal:`connect_failed`
      - Keine TCP-Verbindung: abgewiesen, nicht erreichbar oder, außerhalb
        des Modus :literal:`enforce`, ein Hostname, der nicht auflöst.
    * - :literal:`timeout`
      - Der Verbindungs-Timeout oder der Timeout der ganzen Operation
        wurde erreicht, oder der Server brauchte für die Antwort auf einen
        FTP-Befehl länger als den Verbindungs-Timeout.
    * - :literal:`tls_failed`
      - Der TLS-Handshake ist gescheitert, das Zertifikat wurde für Host
        oder Adresse des Profils nicht akzeptiert, die CA-Datei war nicht
        verwendbar, oder der Server hat das verlangte TLS-Upgrade
        abgelehnt. Vor der Anmeldung kann es auch bedeuten, dass der Server
        nur TLS 1.3 annimmt und libcurl dafür zu alt ist; siehe
        :ref:`connections-operations-requirements`. Nach einer
        erfolgreichen Anmeldung kann der Server auch die Datei abgelehnt
        haben; siehe unter der Tabelle.
    * - :literal:`authentication_failed`
      - Der Server hat die Anmeldung abgelehnt.
    * - :literal:`host_key_rejected`
      - Der Schlüsselaustausch in :php:`openSshSocket()` meldete einen
        Host-Schlüssel, der im Profil nicht gepinnt ist, oder keinen
        Schlüssel. Der Stream ist geschlossen.
    * - :literal:`remote_not_found`
      - Der Server hat die Datei oder die Namensliste nicht ausgeliefert:
        Sie existiert nicht, oder der Server hat die Auslieferung abgelehnt.
    * - :literal:`remote_denied`
      - Der Server hat einen Upload, ein Löschen oder einen Verzeichniswechsel
        abgelehnt, etwa wegen fehlender Rechte, oder er hat während eines
        Uploads mit dem Code 552 einen vollen Datenträger gemeldet. Ein
        Verzeichnis, das nicht existiert, wird bei jeder Operation hier
        gemeldet, ebenso jedes gescheiterte Löschen, auch das einer Datei, die
        nicht existiert.
    * - :literal:`size_limit_exceeded`
      - Es sind mehr Bytes eingetroffen, als :php:`$maxBytes` erlaubt, oder
        der Server nennt eine höhere Dateigröße.
    * - :literal:`transfer_failed`
      - Alles andere: eine unterbrochene Übertragung, eine unerwartete
        Serverantwort, ein Datenträger des Servers, der während eines
        Uploads voll wurde und mit einem anderen Code gemeldet wird, oder ein
        eigener Stream, der sich nicht lesen oder beschreiben ließ.

Bei Dateiübertragungen wird die Kategorie aus der libcurl-Fehlernummer
abgeleitet, die :php:`nativeCode()` liefert. Ein Server entscheidet frei,
welche Antwort er sendet; aus dem Unterschied zwischen
:literal:`remote_not_found` und :literal:`remote_denied` dürfen daher keine
Sicherheitsentscheidungen abgeleitet werden. Ein Zertifikat, das der Client
auf der Datenverbindung von :literal:`ftps` oder :literal:`ftpes` ablehnt,
wird als :literal:`tls_failed` oder, je nach zeitlichem Ablauf, als
:literal:`transfer_failed` gemeldet: libcurl fordert dann unter Umständen
zuerst eine weitere Datenverbindung an und meldet eine unerwartete Antwort
auf diese Anforderung. Die abgelehnte Verbindung trägt in beiden Fällen
keine Dateidaten.

Manche Server, zum Beispiel ProFTPD, schließen die Datenverbindung von
:literal:`ftps` und :literal:`ftpes` auch, wenn sie eine Datei ablehnen.
libcurl endet dann unter Umständen mit dem abgebrochenen Handshake, bevor es die
Antwort des Servers liest. Der Download einer Datei, die existiert, die das
Konto aber nicht lesen darf, wird in diesem Fall als :literal:`tls_failed`
gemeldet. Überträgt dasselbe Profil andere Dateien, sind zuerst die Rechte des
Kontos und erst danach das Zertifikat zu prüfen. Ein Upload, den ein solcher
Server ablehnt, kann mit der Ablehnung :literal:`endpoint_mismatch` durch die
Policy enden, wenn der Server außerdem in seiner Antwort auf :literal:`PASV`
eine andere Adresse nennt. Über IPv6 wird ein Upload oder eine
Verzeichnisliste, die ein solcher Server ablehnt, unter Umständen als
:literal:`transfer_failed` gemeldet. Über IPv4 gilt das auch für eine
Verzeichnisliste, die ProFTPD mit dem Code 450 ablehnt, denn dieser kann auch
ein Verzeichnis ohne Dateien bedeuten.

Scheitert der TLS-Handshake der Datenverbindung aus einem anderen Grund, kann
das bei zwei Einstellungen eines Servers trotzdem wie eine abgelehnte Datei
aussehen. Lehnt der Server :literal:`SIZE` für jede Datei ab, wird ein Download
unter Umständen als :literal:`remote_not_found` gemeldet. Nimmt er
:literal:`EPSV` an und lehnt :literal:`PASV` ab, wird ein Upload unter
Umständen als :literal:`remote_denied` gemeldet und eine Verzeichnisliste als
:literal:`remote_not_found`. Scheitert ein Profil so bei jeder Datei, sind
zuerst das Zertifikat und die TLS-Einstellungen des Servers zu prüfen.

.. _connections-operations-modes:

Modi
====

Die Clients folgen dem globalen :literal:`mode` aus
:ref:`configuration-mode`. Einen Modus je Verbindung gibt es nicht.

.. list-table:: Verhalten der Verbindungsclients je Modus
    :header-rows: 1
    :widths: 16 84

    * - Modus
      - Verhalten
    * - :literal:`enforce`
      - Der Host wird vom kontrollierten Resolver aufgelöst, und jede
        Adresse wird geprüft. Die Verbindung wird nur zu einer
        freigegebenen Adresse geöffnet, und die verbundene Gegenstelle
        wird damit verglichen. Eine Proxyvariable im Prozess führt zu
        :literal:`proxy_unsupported`.
    * - :literal:`observe`
      - Dieselbe Bewertung läuft und wird als :literal:`would_deny` oder
        :literal:`unverifiable` gemeldet; die Verbindung wird danach aber
        über den Hostnamen und den Systemresolver geöffnet, ohne Pin. Eine
        Proxyvariable wird gemeldet und nicht verwendet.
    * - :literal:`disabled`
      - Keine Bewertung und kein Ereignis. Die Verbindung wird über den
        Hostnamen geöffnet.

In jedem Modus gilt: Nur konfigurierte Profile sind nutzbar, die Clientart
muss passen, Pfade und Zugangsdaten werden geprüft, FTP läuft im passiven
Modus und verbindet sich nie mit einer Adresse aus der Serverantwort, TLS wird
geprüft und ist Pflicht, wo das Schema es sagt, ein SSH-Profil muss den
Host-Schlüssel pinnen, und kein Proxy wird verwendet. Diese Clients
verhalten sich daher nie wie ein ungeschützter Client, aber nur
:literal:`enforce` bindet die Verbindung an die geprüften Adressen.

.. _connections-operations-rollout:

Eine Verbindung einführen
=========================

1.  Zweck, Verantwortliche und die exakten Serveradressen festhalten. Das
    Profil mit den engsten Netzen, einem :literal:`reviewAfter`-Datum und,
    bei einer befristeten Integration, :literal:`expiresAt` anlegen.
2.  Für :literal:`sftp` und :literal:`ssh` den Host-Schlüssel über einen
    vertrauenswürdigen Kanal beschaffen; siehe
    :ref:`connections-ssh-host-keys`.
3.  :literal:`http-guard:config-check` und
    :literal:`http-guard:connection-check <id>` in der Zielumgebung
    ausführen.
4.  Den bisherigen Verbindungscode durch den geschützten Client ersetzen.
    Ein direkter Aufruf von :php:`ftp_connect()`, :php:`fsockopen()` oder
    cURL, der im Code bleibt, ist vom Profil nicht betroffen.
5.  Eine erlaubte Operation und eine Ablehnung testen, beispielsweise mit
    einem Profil, dessen Netze die Serveradresse nicht enthalten.
6.  Die Egress-Regeln der Firewall beibehalten. Der Guard ersetzt sie
    nicht; er ergänzt eine Prüfung innerhalb der Anwendung.

.. _connections-operations-changes:

Änderungen und Widerruf
=======================

Ein geändertes oder entferntes Profil wirkt wie jede Konfigurationsänderung:
für Webaufrufe nach wenigen Sekunden oder, wenn OPcache keine Zeitstempel der
Dateien prüft, erst nach einem Reload von PHP-FPM; in langlebigen Workern nach
ihrem Neustart. Siehe :ref:`operations-changes`. Die Factory und die Clients,
die sie erzeugt hat, behalten die Konfiguration, unter der sie erzeugt wurden.
In einem Worker, der weiterläuft, verwenden sie ein Profil, das ein Deployment
geändert oder entfernt hat, weiter, bis der Worker neu gestartet wird. Eine
bereits laufende Operation wird nicht unterbrochen.

Um eine Verbindung zu widerrufen, ihr Profil entfernen, die Änderung
ausrollen, die Caches neu aufbauen und PHP-FPM sowie alle Worker neu starten.
Ein entferntes Profil wird in jedem Modus mit :literal:`grant_invalid`
abgelehnt. Ein :literal:`expiresAt` in der Vergangenheit lehnt neue
Operationen nur im Modus :literal:`enforce` ab: Im Modus :literal:`observe`
wird das abgelaufene Profil als :literal:`would_deny` gemeldet und verbindet
trotzdem, im Modus :literal:`disabled` verbindet es ohne Ereignis. Das
Ändern eines Passworts oder Schlüssels auf dem Server ist ein eigener
Schritt: Das Profil enthält keine Zugangsdaten.

.. _connections-operations-limits:

Einzuplanende Grenzen
=====================

*   Der Guard sieht nur Verbindungen, die mit seinen Clients geöffnet
    werden. Anderen FTP-, SSH- oder Socket-Code der Installation findet
    und blockiert er nicht.
*   :literal:`caFile` wirkt je Client unterschiedlich und ist kein Pin. Bei
    einem :literal:`tls`-Socket vertraut PHP nur den Zertifizierungsstellen
    dieser Datei, sofern :literal:`openssl.capath` in der :file:`php.ini`
    nicht gesetzt ist. Bei :literal:`ftps` und :literal:`ftpes` ersetzt die
    Datei die CA-Bündeldatei von libcurl; die Zertifizierungsstellen aus dem
    CA-Verzeichnis, mit dem libcurl gebaut wurde, gelten weiterhin als
    vertrauenswürdig. PHP bietet keinen Weg, dieses Verzeichnis abzuschalten.
    Hat libcurl ein solches Verzeichnis, nimmt der Client für den Hostnamen
    des Profils auch ein Zertifikat an, das eine Zertifizierungsstelle des
    Betriebssystems ausgestellt hat.
*   Im passiven Modus nennt der FTP-Server den Port der Datenverbindung.
    Der Client verbindet sich nur mit der Adresse der Steuerverbindung und
    im Modus :literal:`enforce` nur mit einem Port innerhalb von
    :literal:`dataPorts`. In diesem Bereich entscheidet der Server, bei
    :literal:`ftp`, :literal:`ftpes` und :literal:`ftps`. Bei
    :literal:`ftp` erreichen die Bytes eines Uploads den Dienst, der auf dem
    Port lauscht. Bei :literal:`ftps` und :literal:`ftpes` erhält dieser
    Dienst einen TLS-Handshake und keine Dateidaten, sofern er kein
    Zertifikat vorlegt, das für den Hostnamen des Profils gültig ist.
    :literal:`dataPorts` auf den passiven Bereich des Servers setzen und
    andere Dienste daraus fernhalten.
*   :literal:`ftp` kann nicht belegen, welcher Server antwortet. Jeder auf dem
    Netzwerkpfad kann an seiner Stelle antworten, die Zugangsdaten lesen,
    einen Port in :literal:`dataPorts` wählen und die Dateien lesen oder
    austauschen. Wo der Server :literal:`ftpes`, :literal:`ftps` oder
    :literal:`sftp` anbietet, eines davon verwenden.
*   Vor PHP 8.6 kann ein Signal-Handler, der eine Exception wirft, die
    Prüfung einer Serverantwort beenden. Das setzt
    :php:`pcntl_async_signals(true)` und ein Signal in dem Moment voraus, in
    dem die Antwort eintrifft. libcurl behandelt die Antwort dann als
    angenommen: Die Übertragung scheitert mit der Exception des Handlers,
    vorher kann aber eine Verbindung zu einem Port außerhalb von
    :literal:`dataPorts` entstehen, weiterhin auf der Adresse der
    Steuerverbindung. Sie trägt keine Inhalte eines Uploads, und kein
    Ereignis meldet sie. Ein solcher Handler sollte ein Kennzeichen setzen,
    statt eine Exception zu werfen.
*   Die Proxy-Prüfung liest die Umgebung des PHP-Prozesses. Unter reinem
    CGI legt der Webserver Anfrage-Header in diese Umgebung, sodass ein
    Anfrage-Header :literal:`Proxy` zu :literal:`HTTP_PROXY` wird; die
    Prüfung lehnt dann im Modus :literal:`enforce` ab. Der Webserver muss
    diesen Header entfernen.
*   libcurl 8.10.0 bis 8.22.0 kann in eine Endlosschleife geraten, wenn ein
    FTP-Server eine Antwort nie abschließt; der Timeout der Operation beendet
    sie nicht (CVE-2026-92387, korrigiert in 8.14.3, 8.16.2, 8.20.2 und
    8.23.0). Der Client lehnt diese Versionen nicht ab, weil sich ein
    korrigiertes Distributionspaket nicht von einem betroffenen
    unterscheiden lässt. Mit libcurl vor 8.6.0 kann auch ein Server den Timeout
    überdauern, der eine einzige Zeile ohne Ende mit mehreren Gigabit pro
    Sekunde sendet. libcurl ist aktuell zu halten, und Kommandozeilenjobs, die
    Dateien übertragen, brauchen eine äußere Laufzeitgrenze.
*   Nachdem :php:`openSocket()` oder :php:`openSshSocket()` zurückgekehrt
    ist, liegt das Protokoll auf dem Stream außerhalb des Guards. Bei SSH
    vergleicht der Guard den Host-Schlüssel, den der Callback
    zurückgegeben hat; die Prüfung der Signatur des Servers leistet die
    Bibliothek.
*   :literal:`ftp` und :literal:`tcp` sind nicht verschlüsselt.
    Zugangsdaten und Inhalte können auf dem Netzwerkpfad gelesen und
    verändert werden.
*   Die Kontrollen wurden nur gegen lokale Testserver geprüft;
    :ref:`adr-0019` nennt, was ausgeführt wurde und was nicht.
