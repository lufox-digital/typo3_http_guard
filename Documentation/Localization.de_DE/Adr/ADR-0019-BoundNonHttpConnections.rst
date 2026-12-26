.. _adr-0019:

======================================================================
ADR-0019: Gebundene Clients für ausgehende Verbindungen außerhalb HTTP
======================================================================

:Status: Angenommen
:Datum: 2026-12-06
:Bezug: Erweitert den Schutzumfang aus ADR-0001 um ausdrücklich integrierte
    Nicht-HTTP-Clients. Wendet ADR-0004, ADR-0005, ADR-0006, ADR-0012 und
    ADR-0017 auf sie an. Die HTTP-Transporte aus ADR-0007 bleiben unverändert.

.. _adr-0019-context:

Kontext
=======

Anwendungen öffnen auch ausgehende Verbindungen, die kein HTTP sprechen:
Dateiaustausch über FTP, FTPS oder SFTP, entfernte Kommandos über SSH und
weitere Protokolle auf einfachen TCP- oder TLS-Sockets. Ein Hostname aus
einem Datensatz, einem Import oder einem Konfigurationsformular kann eine
solche Verbindung genauso auf einen internen Dienst lenken wie eine URL. Der
geschützte HTTP-Pfad sieht diese Verbindungen nicht. :ref:`adr-0001` nennt
direkte Sockets als außerhalb seines Schutzumfangs, und der Kernel lehnt jede
Nicht-HTTP-URL mit :literal:`scheme_forbidden` ab.

Die Adress-Policy selbst hängt nicht an HTTP: Hostnormalisierung,
kontrollierte Auflösung (:ref:`adr-0017`), Klassifikation jeder aufgelösten
Adresse, Betreibersperren, gebundene Profile (:ref:`adr-0006`), Bindung der
Verbindung an die freigegebenen Adressen (:ref:`adr-0005`), die drei Modi
(:ref:`adr-0004`) und Entscheidungsereignisse (:ref:`adr-0012`). Zu
entscheiden war, welche Nicht-HTTP-Transporte sich an diese Policy binden
lassen, ohne sie zu schwächen. Denn jedes Protokoll bringt eigene Wege an
einer Adressprüfung vorbei mit.

.. list-table:: Betrachtete Protokolle und ihre Risiken über die Zieladresse hinaus
    :header-rows: 1
    :widths: 24 76

    * - Protokoll
      - Risiko
    * - FTP
      - Die Daten laufen über eine zweite Verbindung. Im passiven Modus nennt
        der Server eine Adresse (PASV), die den Client auf einen dritten Host
        lenken kann; im aktiven Modus (PORT, EPRT) verbindet sich der Server
        zum Client zurück. Kommandos sind Textzeilen: CR, LF oder NUL in einem
        Pfad, Benutzernamen oder Passwort beendet ein Kommando und beginnt ein
        weiteres. Zugangsdaten und Inhalte sind unverschlüsselt. libcurl
        beachtet außerdem :literal:`ftp_proxy`, :literal:`all_proxy` und
        :file:`.netrc`.
    * - FTPS mit explizitem TLS (AUTH TLS)
      - Wie FTP. Zusätzlich darf eine Serverantwort den verlangten Wechsel zu
        TLS weder abbrechen noch Antworten über ihn hinweg mitnehmen
        (CVE-2021-22946, CVE-2021-22947), und CCC darf die Kontrollverbindung
        nicht in den Klartext zurückführen.
    * - FTPS mit implizitem TLS
      - Wie FTP für Kommandos und Datenverbindungen. TLS beginnt vor dem
        ersten Protokollbyte.
    * - SFTP, SCP, SSH-Kommandoausführung
      - Der Hostkey ist die einzige Serveridentität: Ohne gepinnten Schlüssel
        erhält eine umgeleitete Verbindung die Zugangsdaten. SSH-Bibliotheken
        können Benutzerkonfiguration, Known-Hosts-Dateien, Agenten und
        Standardidentitäten lesen, die Ziel oder akzeptierte Schlüssel
        ändern. Kommandos für exec und SCP interpretiert eine entfernte
        Shell, und eine SSH-Sitzung kann vom Server aus weitergeleitete
        Verbindungen öffnen.
    * - SMTP, IMAP, LDAP, Datenbanken, Redis
      - Jeweils eigene Injektionsregeln, Upgrade-Kommandos, Verweise (LDAP)
        und Anmeldeabläufe.

.. _adr-0019-decision:

Entscheidung
============

Nicht-HTTP-Verbindungen gibt es **nur gebunden**. Eine Verbindung braucht ein
geprüftes Verbindungsprofil unter dem neuen Wurzelschlüssel
:literal:`connections`: Scheme, Host, Port, erlaubte Netze, Zweck,
Verantwortliche und optional Review- und Ablaufdatum. Keine Methode nimmt
einen Host, einen Port oder eine URL entgegen, und kein Standard erreicht ein
nicht konfiguriertes Ziel, weder ein öffentliches noch ein privates.
Verbindungs- und Endpoint-IDs sind disjunkt, und jede Art hat ihren eigenen
Kontexttyp; ein Verbindungsprofil lässt sich nicht über die HTTP-Factory
nutzen und umgekehrt. HTTP-Konfiguration und HTTP-Verhalten bleiben
unverändert, und eine Installation ohne Verbindungsprofile behält ihre
Policy-Revision.

Der Kernel erhält einen zweiten Planungseinstieg,
:php:`PolicyEngine::planConnection()`. Er akzeptiert nur einen Kontext, den
die Registry für ein Verbindungsprofil ausgestellt hat, löst den Host dieses
Profils mit dem konfigurierten Resolver auf, prüft jede Adresse gegen
Betreibersperren, Adressklassen und die Netze des Profils und liefert die
freigegebenen Adressliterale. :php:`evaluateConnection()` liefert die
Diagnoseentscheidung, :php:`assertCurrentConnection()` wiederholt Bindungs-
und Ablaufprüfung unmittelbar vor dem Netzwerkaufruf. Entscheidungen
verwenden das bestehende Ereignisformat und die bestehenden Reason-Codes; es
kam kein Reason-Code hinzu.

Zwei Transporte verwenden diesen Plan:

* **Dateitransfer für FTP, explizites FTPS und implizites FTPS** über libcurl,
  mit einem einmalig verwendeten Handle je Operation: Download mit
  Größengrenze, Upload, Namensliste und Löschen.
  :literal:`FileTransferOptions` schreibt den vollständigen Optionssatz aus.
  Die freigegebenen Adressen werden mit :literal:`CURLOPT_RESOLVE` gepinnt.
  Nur das Protokoll des Profils ist aktiv, kein Redirect-Protokoll. Proxys
  sind abgeschaltet, und Proxy-Prozessvariablen werden vorher abgelehnt.
  Transfers laufen ausschließlich passiv mit
  :literal:`CURLOPT_FTP_SKIP_PASV_IP`; die Datenverbindung geht damit an die
  Adresse der Kontrollverbindung, :literal:`PORT` und :literal:`EPRT` werden
  nie gesendet. libcurl übergibt jede Serverantwort seinem Header-Callback,
  bevor es nach ihr handelt. Im Modus enforce beendet der Callback den
  Transfer, wenn eine PASV-Antwort eine andere Adresse nennt als die der
  Kontrollverbindung, wenn eine EPSV-Antwort eine Adresse enthält, wenn eine
  der beiden einen Port außerhalb von :literal:`dataPorts` des Profils nennt
  (ohne Angabe 1024 bis 65535) oder wenn sie in einer Form geschrieben ist,
  die die Prüfung nicht genau so liest wie libcurl. Zu diesem Zeitpunkt
  besteht keine Datenverbindung. Die Ablehnung wird als
  :literal:`endpoint_mismatch` gemeldet. Im Modus observe werden dieselben
  Antworten als :literal:`would_deny` gemeldet, und der Transfer läuft weiter;
  im Modus disabled werden Antworten nicht geprüft. :literal:`dataPorts` ist
  deshalb nur im Modus enforce eine Grenze. Verbindungen sind frisch, ohne
  Wiederverwendung, DNS-Cache oder :file:`.netrc`. Das schließt den
  prozessweiten DNS-Cache ein, den PHP 8.2 und 8.3 für jedes Handle
  einschalten: In ihm behält libcurl 7.60.x eine Adresse, die ein früheres
  Handle gespeichert hat, und übergeht den Pin; der Client schaltet ihn
  deshalb ab. Beide FTPS-Formen verlangen TLS 1.2 oder neuer für Kontroll- und
  Datenverbindung mit Zertifikats- und Hostnamenprüfung und ohne
  :literal:`CCC`. Pfade sind absolute Listen wörtlicher Segmente; ein Pfad,
  Benutzername oder Passwort mit Steuerzeichen wird abgelehnt, bevor ein
  Handle existiert. Im Modus enforce muss die verbundene Gegenstelle eine der
  freigegebenen Adressen sein, bevor eine Datenverbindung geöffnet wird, und
  noch einmal nach dem Transfer. Die anderen Modi verbinden sich ohne Pin und
  vergleichen die Gegenstelle nicht. libcurl verlässt sich nicht auf die
  Größe, die ein Server nennt, weil es einen Download dort beenden würde und
  Erfolg melden könnte. Der Client fragt die Größe selbst ab, liest sie sonst
  aus der Antwort, die den Transfer eröffnet, und lässt einen Download
  scheitern, der eine andere Zahl von Bytes liefert als eine genannte Größe
  über 0. libcurl vor 7.87.0 beendet einen Download trotzdem bei der Größe in
  dieser Antwort. Ein Upload über TLS bleibt mit libcurl vor 8.9.0 bei
  TLS 1.2: Eine solche Version schließt eine Datenverbindung in TLS 1.3, bevor
  die Session-Tickets des Servers angekommen sind, und der darauf folgende
  Abbruch kann die Datei kürzen. Downloads und Verzeichnislisten bleiben mit
  libcurl vor 7.63.0 bei TLS 1.2: Eine solche Version nimmt eine Session in
  TLS 1.3 nicht wieder auf, und viele Server verlangen das von einer
  Datenverbindung. Ein libcurl mit wolfSSL behält in allen diesen Fällen
  TLS 1.3, weil libcurl dafür keine höchste Version anbietet.
* **Ein geschützter Socket** für Profile mit :literal:`tcp`, :literal:`tls`,
  :literal:`ssh` und :literal:`sftp`. Im Modus enforce verbindet sich der
  Connector ausschließlich mit freigegebenen IP-Literalen und übernimmt den
  Stream nur, wenn die verbundene Gegenstelle das angewählte Literal ist. In
  jedem Modus führt er für :literal:`tls` selbst einen Handshake in TLS 1.2
  oder 1.3 aus und prüft das Zertifikat gegen den konfigurierten Host. Zusätzlich verlangt er
  für einen Hostnamen einen dNSName-Eintrag und für ein IP-Literal einen
  iPAddress-Eintrag des Zertifikats (RFC 9525), weil PHPs Namensprüfung allein
  auch den Common Name akzeptieren würde und bei einer Adresse einen
  DNS-Namen, der sie ausschreibt. Der Aufrufer spricht sein Protokoll über den
  zurückgegebenen Stream. Ein Profil für SSH muss mindestens einen
  öffentlichen Serverschlüssel pinnen und wird nur von :php:`openSshSocket()`
  bedient. Diese Methode führt den Schlüsselaustausch der SSH-Bibliothek des
  Aufrufers in einem Callback auf dem verbundenen Stream aus und liefert einen
  Socket nur, wenn der vom Callback gemeldete Serverschlüssel einer der
  gepinnten Schlüssel ist. Jedes andere Ergebnis schließt den Stream und führt
  in jedem Modus zur Fehlerkategorie :literal:`host_key_rejected`; in den Modi
  :literal:`enforce` und :literal:`observe` wird es zusätzlich als
  Entscheidung :literal:`deny` mit dem Grund :literal:`endpoint_mismatch`
  gemeldet. :php:`openSocket()` lehnt ein SSH-Profil ab. Ein Vertrauen beim
  ersten Kontakt gibt es nicht.

Die Extension liefert keine SSH-Implementierung. SFTP und entfernte Kommandos
nutzen über den geschützten Socket eine SSH-Bibliothek, die einen offenen
Stream übernimmt, etwa phpseclib 3; siehe :ref:`connections-ssh`.

Fehlt eine Fähigkeit, wird ohne Rückfall mit :literal:`transport_unsupported`
abgelehnt: libcurl älter als 7.60.0, ein Build ohne FTP oder – für FTPS – ohne
TLS-Unterstützung sowie explizites FTPS mit libcurl älter als 7.79.0, der
ersten Version mit den Korrekturen der beiden genannten CVEs. Ein
Distributions-Backport dieser Korrekturen lässt sich nicht erkennen und wird
nicht angenommen. Zwei weitere Fälle werden abgelehnt: FTPS zu einem
IP-Literal mit libcurl 8.5.0 bis 8.6.x und mbedTLS, das das Zertifikat eines
solchen Hosts nicht prüft (CVE-2024-2466), und ein Pin mit einer IPv6-Adresse
auf einem libcurl ohne IPv6-Unterstützung, weil Versionen vor 7.78.0 einen
solchen Pin überspringen und den Namen selbst auflösen.

Die Versionsregeln folgen einem Kriterium. Eine Version wird abgelehnt, wenn
eine zugesagte Schutzwirkung des Clients in ihr stillschweigend nicht gilt
(der Pin, das verlangte TLS-Upgrade, die Zertifikatsprüfung) und der Fall an
:php:`curl_version()` erkennbar ist; 7.59.0 wird abgelehnt, weil eine
Serverantwort Speicher in ihrem FTP-Code beschädigen kann (CVE-2018-1000300).
Stellt eine Option die Schutzwirkung wieder her, setzt der Client die Option,
statt die Version abzulehnen: Der prozessweite DNS-Cache von libcurl 7.60.x
wird, wie oben beschrieben, abgeschaltet. Einen Patchstand sichern die Regeln
nicht zu.

Im Modus :literal:`observe` wird eine Verbindung bewertet und gemeldet und
danach ohne Pin über den Hostnamen geöffnet. Im Modus :literal:`disabled` wird
sie weder bewertet noch gemeldet. Die Eigenschaften der Clients selbst gelten
in jedem Modus: nur ein konfiguriertes Profil der passenden Clientart, Pfad-
und Zugangsdatenprüfung, passiver Modus mit einer Datenverbindung nur zur
Adresse der Kontrollverbindung, TLS-Prüfung, die
gepinnten SSH-Host-Schlüssel, kein Proxy und die Fähigkeitsprüfungen. Ein
abgelaufenes Profil wird nur im Modus :literal:`enforce` abgelehnt; das
Entfernen des Profils widerruft es in jedem Modus.

.. _adr-0019-alternatives:

Verworfene Alternativen
=======================

* **Ungebundene öffentliche Ziele wie im öffentlichen HTTP-Pfad erlauben:**
  verworfen. Ein Dateitransfer- oder Shell-Konto gehört zu einem bekannten
  Server. Ein öffentlicher Standard würde eine SSRF-Fläche ohne
  Anwendungsfall schaffen.
* **libcurl für SFTP und SCP:** derzeit nicht übernommen. In den für diese
  Entscheidung gelesenen Quellen von libcurl 8.5.0 vergleicht nur das
  libssh2-Backend :literal:`CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256`. Das
  libssh-Backend wertet stattdessen die MD5-Option und Known-Hosts-Dateien aus
  und liest die SSH-Konfiguration des Benutzers; das wolfSSH-Backend kennt
  keine Hostkey-Option. Ein strikter Schlüssel-Pin hinge vom SSH-Backend der
  installierten libcurl ab, und es stand kein SSH-Server zur Verfügung, um
  eines davon zu qualifizieren.
* **PHPs FTP-Extension:** Ihre Verbindungsfunktionen nehmen einen Hostnamen
  und öffnen einen eigenen Socket. Die API hat keine Option, eine
  freigegebene Adresse unter einem geprüften Namen zu pinnen, und keine für
  die Zertifikatsprüfung. :literal:`FTP_USEPASVADDRESS` deckt nur die
  PASV-Adresse ab.
* **PHPs SSH2-Extension:** :php:`ssh2_connect()` öffnet eine eigene
  Verbindung und kann den geschützten Stream nicht übernehmen; die
  dokumentierte Fingerprint-API bietet nur MD5 und SHA-1. Die Extension war
  in der Umgebung dieser Entscheidung nicht installiert. Verbindungen mit ihr
  bleiben außerhalb des Guards.
* **Eine SSH-Implementierung mitliefern oder phpseclib voraussetzen:**
  verworfen. Jede Installation trüge eine kryptografische Abhängigkeit, auch
  solche, die nur HTTP nutzen.
* **Dem Aufrufer eine freigegebene Adresse übergeben:** verworfen. Der Guard
  könnte dann weder die verbundene Gegenstelle prüfen noch den Stream
  besitzen.

.. _adr-0019-consequences:

Konsequenzen
============

Integrationen für FTP, FTPS, SFTP, SSH und Socket-Protokolle können die
geprüfte Adress-Policy, ihre Diagnose und ihre Entscheidungsereignisse
mitnutzen. Jede braucht ein Profil und vertrauenswürdigen Servicecode, der es
benennt.

Der Guard wählt und prüft die Adresse der Gegenstelle. Was über einen
geschützten Socket gesprochen wird, wertet er nicht aus. Für SSH heißt das:
Die Bibliothek übernimmt Schlüsselaustausch, Anmeldung und Kanäle. Der
Guard erzwingt, dass der von der Bibliothek gemeldete Schlüssel mit den
gepinnten Schlüsseln verglichen wird, bevor ein Socket entsteht. Er kann
nicht prüfen, ob die Bibliothek die Signatur des Servers mit diesem
Schlüssel geprüft hat, und er kann keinen Callback aufhalten, der vor seiner
Rückgabe Zugangsdaten sendet. Der Aufrufer darf Kommandos nicht aus nicht
vertrauenswürdigen Eingaben bauen und keine Weiterleitungen freigeben.

Bewusst nicht Teil dieser Entscheidung und künftige Arbeit sind:

* SFTP und SCP über libcurl einschließlich eines Pin-Konzepts je SSH-Backend.
* Umbenennen, Verzeichnisse anlegen und atomarer Upload. Ein abgebrochener
  Upload kann eine unvollständige Datei auf dem Server hinterlassen.
* Eine Pfadbeschränkung je Profil. Was ein Pfad erreicht, bestimmt das
  Serverkonto.
* Protokollclients für SMTP, IMAP, LDAP, Datenbanken oder Redis. Sie sind nur
  als Protokolle in Verantwortung des Aufrufers über :literal:`tcp`- oder
  :literal:`tls`-Sockets möglich.
* Proxy-Unterstützung. Eine Proxy-Prozessvariable wird im Modus
  :literal:`enforce` abgelehnt.

Weitere Grenzen: Unverschlüsseltes :literal:`ftp` legt Zugangsdaten und
Inhalte auf dem Netzwerkpfad offen. Innerhalb von :literal:`dataPorts` wählt
bei allen drei FTP-Schemes weiterhin der Server den Port der Datenverbindung.
Bei :literal:`ftp` kann ein Server oder ein Angreifer auf dem Netzwerkpfad
die Bytes eines Uploads zu einem anderen Dienst in diesem Bereich auf der
Kontrolladresse lenken. Bei :literal:`ftps` und :literal:`ftpes` erhält der
Dienst auf diesem Port einen TLS-Handshake und keine Dateidaten, sofern er
kein Zertifikat vorlegt, das für den Hostnamen des Profils gültig ist.
Das Profil sollte deshalb den passiven Portbereich des Servers nennen. Eine
unverschlüsselte Kontrollverbindung belegt die Identität des Servers nicht:
Ein Angreifer auf dem Netzwerkpfad kann an seiner Stelle antworten, die
Zugangsdaten lesen und die Dateien austauschen, und keine Prüfung des Clients
kann das erkennen. Der Pin auf die freigegebenen Adressen hält Zugangsdaten
von einer anderen Gegenstelle fern; die Prüfung der Gegenstelle läuft unter
Umständen erst nach der Anmeldung, weil libcurl 8.24.0 die Adresse der
Kontrollverbindung erst dann meldet. Jede freigegebene
Adresse erhält der Reihe nach einen gleichen Anteil der verbleibenden
Verbindungszeit, die letzte den ganzen Rest. Der Handshake eines
:literal:`tls`-Profils hat noch einmal die Zeit seines Verbindungsversuchs;
das Öffnen kann daher etwa das Doppelte des Verbindungs-Timeouts dauern.

Bei FTPS akzeptiert libcurl den Common Name eines Zertifikats, das gar keine
alternativen Namen hat. Der Client überlässt diese Prüfung libcurl, wie die
HTTP-Transporte.

:literal:`caFile` wirkt je Client unterschiedlich. Ein :literal:`tls`-Socket
vertraut nur dieser Datei, sofern :literal:`openssl.capath` nicht gesetzt
ist. Bei FTPS ersetzt die Datei die CA-Bündeldatei von libcurl, während das
CA-Verzeichnis des libcurl-Builds vertraut bleibt, weil PHP es nicht
abschalten kann.

libcurl bleibt Teil der vertrauten Basis. Ein bekannter Fehler ist
dokumentiert und wird nicht abgelehnt: libcurl 8.10.0 bis 8.22.0 kann endlos
schleifen, wenn ein FTP-Server eine Antwort nie abschließt, und der
Transfer-Timeout beendet die Schleife nicht (CVE-2026-92387, korrigiert in
8.14.3, 8.16.2, 8.20.2 und 8.23.0). Er betrifft nur die Verfügbarkeit, und
eine Ablehnung träfe auch Distributionspakete mit der Korrektur.

Vor PHP 8.6 führt eine Exception, die ein Signal-Handler zu Beginn eines
libcurl-Callbacks wirft, dazu, dass libcurl die Antwort als angenommen
behandelt. Dann kann eine Verbindung zu einem Port außerhalb von
:literal:`dataPorts` auf der Kontrolladresse entstehen; sie trägt keine Inhalte
eines Uploads. Das zu verhindern hieße, für die Dauer eines Transfers die
Signalbehandlung der Anwendung zu übernehmen.

Stack-Traces zeigen in den Frames der Clients Platzhalter für Pfade, Inhalte
und Zugangsdaten, nicht aber in den Frames der PHP-Funktionen, die sie
aufrufen. Wird PHP in einer solchen Funktion unterbrochen, durch ein Zeitlimit
oder durch einen Signal-Handler, der eine Exception wirft, kann der Trace den
Wert zeigen, sofern :literal:`zend.exception_ignore_args` nicht eingeschaltet
ist. In :file:`php.ini-production` ist die Einstellung an, ohne :file:`php.ini`
aus.

Die Proxy-Prüfung liest nur die Prozessumgebung; unter
reinem CGI gehören Request-Header zu dieser Umgebung, daher muss der
Webserver den Header :literal:`Proxy` entfernen.

.. _adr-0019-verification:

Quellen und Nachweis
====================

Die Policy-Einstiege stehen in :file:`Classes/HttpGuard/PolicyEngine.php`,
:file:`Classes/HttpGuard/PolicyRegistry.php` und
:file:`Classes/HttpGuard/GuardConfig.php`. Die Transporte stehen in
:file:`Classes/HttpGuard/Transport/CurlFileTransferClient.php`,
:file:`Classes/HttpGuard/Transport/FileTransferOptions.php`,
:file:`Classes/HttpGuard/Transport/SocketConnector.php` und
:file:`Classes/HttpGuard/Transport/ConnectionRuntime.php`.

Die Tests liegen unter :file:`Tests/HttpGuard/Unit/Connection/`. Sie halten
die vollständigen Optionsarrays, die Konfigurations- und Pfadregeln, die
Policy-Entscheidungen und die Fähigkeitsuntergrenzen fest. Wire-Tests laufen
gegen Fixtures auf Loopback: einen skriptgesteuerten FTP-Serverprozess für
Klartext, explizites TLS und implizites TLS mit einem zur Testzeit erzeugten
Zertifikat sowie TCP- und TLS-Listener im Testprozess. Mit libcurl 8.18.0 und
OpenSSL 3.5.5 zeigen sie, dass eine PASV-Antwort mit einer anderen Adresse
und ein Datenport außerhalb des Profils den Transfer ohne Datenverbindung
beenden; ein Kontrollversuch mit einem reinen libcurl-Handle und
abgeschaltetem Schutz erreicht diese Adresse.

Kein automatisierter Test kontaktiert einen echten FTP-, SFTP- oder
SSH-Server, und keiner nutzt IPv6-Transport. Die Clients liefen einmal von
Hand, am 24. Dezember 2026, gegen vsftpd 3.0.5 und OpenSSH 10.0p2 in lokalen
Containern ohne Zugang zu anderen Netzen: mit libcurl 8.24.0 unter PHP 8.4.29
und 8.6.1 und mit libcurl 8.14.1 unter PHP 8.4.29. Für jedes der drei
FTP-Schemes umfasste der Lauf Download, Upload, Namensliste, Löschen, die
Größengrenze, eine fehlende Datei, eine abgelehnte Anmeldung und einen
abgelehnten Datenport, dazu eine PASV-Antwort mit der Adresse des Servers und
mit einer anderen, eine fehlende CA und einen :literal:`tls`-Socket. Mit
phpseclib 3.0.60 umfasste er SFTP-Übertragungen, einen entfernten Befehl und
abgelehnte Host-Schlüssel. Dieser Eintrag
dokumentiert einen von einem Agenten geschriebenen Entwurf mit Selbstreview.
Er ist kein menschliches Security-Review.

.. _adr-0019-reassessment-trigger:

Anlass für Neubewertung
=======================

Ein weiteres Protokoll oder eine weitere SSH-Integration, ein Bedarf an
ungebundenen Zielen oder Proxys sowie eine libcurl-Änderung am Resolve-Pin,
an der Adressbehandlung im passiven Modus oder an den TLS-Anforderungen für
FTP verlangen eine neue Entscheidung und neue Wire-Nachweise. Ein
Dependency-Update allein belegt dieses Verhalten nicht.
