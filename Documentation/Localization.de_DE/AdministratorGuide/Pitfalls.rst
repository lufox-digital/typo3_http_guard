.. _admin-pitfalls:

=============================
Stolperfallen und Checklisten
=============================

Dieses Kapitel sammelt die Punkte, die im Betrieb von HTTP Guard am häufigsten
überraschen, nach Themen geordnet, und endet mit Checklisten für die
Inbetriebnahme, für Policyänderungen und für Updates. Jede Aussage beschreibt
das Verhalten im Standardmodus :literal:`enforce`, sofern sie keinen
anderen Modus nennt. Die Tabelle in :ref:`configuration-mode` zeigt, was
:literal:`observe` und :literal:`disabled` anders machen.

.. contents:: Auf dieser Seite
    :local:

.. _admin-pitfalls-deployment:

Aktivierung und Deployment
==========================

**Die Extension setzt die Policy sofort durch.** Ohne Konfiguration gilt der
Modus :literal:`enforce`. Anfragen an interne Systeme, die bisher funktioniert
haben, schlagen ab der ersten Anfrage nach der Aktivierung fehl. Zuerst auf
einem Staging-System testen oder zusammen mit der Extension eine
Beobachtungspolicy ausrollen; siehe :ref:`admin-setup`.

**Eine ungültige Policy stoppt TYPO3.** Ein unbekannter Schlüssel, ein
falscher Typ oder ein nicht kanonisches Netz lässt Frontend, Backend und fast
jeden Befehl mit :literal:`configuration_invalid` fehlschlagen.
:literal:`typo3 list`, :literal:`cache:flush` und die fünf Diagnosebefehle von
HTTP Guard starten weiterhin. Die Diagnosebefehle nennen die fehlerhafte Option;
den Weg zurück beschreibt :ref:`configuration-recovery`.
:literal:`http-guard:config-check` in der Deployment-Pipeline ausführen, bevor
das Release live geht.

**Andere Ersetzungen der RequestFactory kollidieren.** Ein XCLASS oder
eine zweite Service-Dekoration der :php:`RequestFactory` von TYPO3 sowie
ein nicht aufrufbarer Eintrag in :literal:`HTTP.handler` führen ebenfalls
zu :literal:`configuration_invalid`. Das ist zu prüfen, wenn eine andere
Extension den HTTP-Client von TYPO3 verändert. Beide Fehler stoppen TYPO3 in
jedem Modus, auch in :literal:`observe` und :literal:`disabled`.

**Exitcode 2 ist kein Erfolg.** :literal:`http-guard:doctor` liefert in
den Modi :literal:`observe` und :literal:`disabled` den Exitcode 2. Eine
Produktionspipeline muss jeden Exitcode ungleich 0 als Fehler
behandeln.

.. _admin-pitfalls-network:

Netzwerkumgebung
================

**Proxys werden nicht unterstützt.** Eine nicht leere Proxyvariable
(:literal:`HTTP_PROXY`, :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY`,
:literal:`NO_PROXY`, in beliebiger Groß- und Kleinschreibung) in der
Umgebung des PHP-Prozesses oder ein Wert in der TYPO3-Einstellung
:literal:`HTTP.proxy` lässt jede geschützte Anfrage mit
:literal:`proxy_unsupported` fehlschlagen. Eine Installation, die das
Internet nur über einen Forward-Proxy erreicht, kann HTTP Guard nicht im
Modus :literal:`enforce` verwenden.

Es zählen nur Variablen des PHP-Prozesses selbst. Unter PHP-FPM bleibt
der Anfrage-Header :literal:`Proxy` eines Clients, der PHP als
FastCGI-Parameter :literal:`HTTP_PROXY` erreicht, deshalb ohne Wirkung.
Unter reinem CGI ist jeder Anfrage-Header eine Variable des Prozesses;
dort muss der Webserver den Header :literal:`Proxy` entfernen, sonst kann
jeder Client die geschützten Anfragen seines eigenen Webaufrufs scheitern
lassen. Versionen bis 0.1.5 berücksichtigen diesen Parameter auch unter PHP-FPM:
PHP-FPM 8.2 ab 8.2.17, 8.3 ab 8.3.4 und jedes Release ab 8.4 geben ihn
weiter. Für diese Versionen den Parameter im Webserver auf einen leeren
Wert setzen, zum Beispiel mit :literal:`fastcgi_param HTTP_PROXY "";` in
nginx. Siehe :ref:`security-proxy`.

**Der Guard hat einen eigenen DNS-Resolver.** Er liest die Nameserver aus
:file:`/etc/resolv.conf` und benötigt ein bis drei numerische
Nameserver-Einträge, die auf Port 53 über UDP und TCP antworten. Er liest
:file:`/etc/hosts` nicht, verwendet den Name Service Switch des
Betriebssystems nicht und wendet keine Suchdomänen an. Ein Kurzname wie
:literal:`printer` führt deshalb zu :literal:`resolution_unverified`. Dasselbe
gilt für :literal:`localhost`, es sei denn, der DNS-Server beantwortet den
Namen mit einer Loopback-Adresse; dann ist das Ergebnis
:literal:`address_forbidden`. Vollqualifizierte Namen verwenden oder den Namen
in :literal:`resolver.staticHosts` definieren.

**Jede Adresse einer DNS-Antwort zählt.** Löst ein Name gleichzeitig auf
eine öffentliche und eine interne Adresse auf, wird die Anfrage mit
:literal:`address_forbidden` abgelehnt. Das betrifft Umgebungen mit
Split-DNS, in denen derselbe Name interne und externe Einträge hat.

**Anfragen von TYPO3 selbst können an einem Redirect enden.** Im Modus
:literal:`enforce` zeigen die Dashboard-Widgets mit TYPO3-Meldungen einen
Fehler, und das Core-Update einer Installation ohne Composer scheitert, weil
typo3.org mit einem Redirect zu einem anderen Host antwortet. Den Ausweg zeigt
:ref:`faq-typo3-news`.

**Timeouts legt TYPO3 fest.** Außer bei
:ref:`Public Fetch <api-public-fetch-limits>` begrenzt HTTP Guard weder die
Dauer noch die Größe einer HTTP-Antwort. Der Standardwert von TYPO3 für
:literal:`HTTP.timeout` ist :literal:`0` und bedeutet: keine Begrenzung. Einen
endlichen Wert setzen.

.. _admin-pitfalls-coverage:

Abdeckung
=========

**Von allen HTTP-Clients ist nur der von TYPO3 geschützt.** Anfragen über
:php:`RequestFactory`, über Clients der :php:`GuzzleClientFactory` von
TYPO3, über gebundene Clients und über Public Fetch werden bewertet. Ein
Client, den Code selbst mit :php:`new \GuzzleHttp\Client()` erzeugt,
direkte cURL-Aufrufe, PHP-Stream-Funktionen wie
:php:`file_get_contents()`, SOAP-Clients und Bibliotheken mit eigenem
Transport umgehen den Guard ohne jedes Ereignis.

**getUrl() ist nur mit klein geschriebenem Schema geschützt.** Die Methode
:php:`GeneralUtility::getUrl()` von TYPO3 sendet eine URL, die mit
:literal:`http` oder :literal:`https` in Kleinbuchstaben beginnt, über die
:php:`RequestFactory`. Jede andere Schreibweise, etwa :literal:`HTTP://`, und
eine URL hinter einem Stream-Wrapper, etwa :literal:`compress.zlib://http://`,
übergibt sie an :php:`file_get_contents()`. Diese Funktion sendet die Anfrage
ohne den Guard und ohne Ereignis. Code, der URLs von anderen erhält, sollte die
:php:`RequestFactory` aufrufen: Sie bewertet jede Schreibweise. Braucht keine
Extension URLs in den Dateifunktionen von PHP, :literal:`allow_url_fopen` in der
PHP-Konfiguration auf :literal:`0` setzen. Das schließt die Lücke für alle diese
Funktionen.

**Andere Protokolle nur mit Verbindungsprofil.** Verbindungen über FTP, FTPS,
SFTP, SSH, TCP und TLS werden geprüft, wenn Code sie mit den Clients aus
:ref:`connections` öffnet. FTP-, SSH- oder Socketcode, der diese Clients nicht
verwendet, wird weder gefunden noch blockiert. Verbindungen für E-Mail,
Datenbanken, LDAP oder Redis sind nicht abgedeckt. Versionen bis 0.1.5 kennen
keine Verbindungsprofile.

**Eine Anfrageoption kann den Handler-Stack ersetzen.** Mit Guzzle 7
sendet Code, der eine eigene Anfrageoption :literal:`handler` übergibt,
die Anfrage ohne den Guard. Guzzle 8 lehnt diese Option ab. In
Installationen mit Guzzle 7 den Projektcode nach dieser Option durchsuchen.

**Eine neue Handler-Liste entfernt den Guard.** Projekteigene Middlewares unter
einem eigenen Schlüssel in :file:`ext_localconf.php` oder in
:file:`config/system/additional.php` registrieren. :literal:`HTTP.handler`
später, zum Beispiel in :file:`ext_tables.php`, nie ein neues Array zuweisen:
Das entfernt den Guard. Ein Client, den Code danach mit der
:php:`GuzzleClientFactory` von TYPO3 erzeugt, sendet ungeprüft und ohne
Ereignis. Im Modus :literal:`enforce` lehnen alle anderen Clients von TYPO3 ihre
Anfragen mit :literal:`configuration_invalid` ab. In den Modi :literal:`observe`
und :literal:`disabled` senden auch die :php:`RequestFactory` und der
HTTP-Client des Containers ungeprüft; der Modus :literal:`observe` meldet jede
dieser Anfragen als :literal:`would_deny` mit :literal:`configuration_invalid`.
Gebundene Clients, Public Fetch und Clients, die Code schon vorher mit der
:php:`GuzzleClientFactory` erzeugt hat, lehnen ihre Anfragen auch dort ab. In
Versionen bis 0.1.5 sendet die :php:`RequestFactory` auch im Modus
:literal:`enforce` ungeprüft.

**Ein zu spät ergänzter Handler stoppt die Anfragen.** Eine Extension, die ihren
Handler erst nach dem Start von TYPO3 zu :literal:`HTTP.handler` hinzufügt, zum
Beispiel in :file:`ext_tables.php` oder in einem Event-Listener, setzt ihn
hinter den letzten Handler des Guards. Alle Clients von TYPO3 lehnen ihre
Anfragen dann mit :literal:`configuration_invalid` ab. Nur der HTTP-Client des
Containers sendet in den Modi :literal:`observe` und :literal:`disabled`
weiterhin, und zwar ungeprüft; der Modus :literal:`observe` meldet das. Die
Extension muss den Handler in ihrer :file:`ext_localconf.php` hinzufügen.

:literal:`http-guard:doctor` meldet beide Fälle mit
:literal:`configuration_invalid` und Exitcode 3, wenn sie auch auf der
Kommandozeile auftreten. Der Kasten in der :ref:`control-center` zeigt sie, wenn
sie in Aufrufen des Backends auftreten. Eine Änderung, die nur im Frontend
geschieht, sehen beide nicht. Dann nennt die Meldung der Exception, zum Beispiel
im TYPO3-Log, die Ursache. Wird eine Anfrage gesendet und nur gemeldet, die
Extensions nach :literal:`['HTTP']['handler']` durchsuchen.

Diese Lücken mit Netzwerkmaßnahmen schließen: Egress-Filter auf dem Host
oder im Netz einrichten und keine Route vom Webserver zu Systemen zulassen,
die er nicht braucht. Siehe :ref:`security-coverage`.

.. _admin-pitfalls-processes:

Prozesse, Server und Caches
===========================

**Eine Policy gilt so lange, wie ihr PHP-Prozess läuft.** Jeder Webaufruf liest
die Policy neu. Langlebige Worker und Befehle behalten die
Policy, mit der sie gestartet sind, und wenden sie ohne jeden Fehler
weiter an. Ein entferntes Profil bleibt dort nutzbar, und ein neuer
Eintrag in :literal:`deniedCidrs` wirkt nicht, bis der Prozess neu
startet. Worker nach jeder Policyänderung neu starten. Veraltete Worker
lassen sich finden, indem die :literal:`policyRevision` ihrer Ereignisse
mit der Ausgabe von :literal:`http-guard:doctor` verglichen wird; siehe
:ref:`admin-auditing-revision`.

**OPcache kann eine Änderung verdecken.** OPcache prüft die Zeitstempel der
Dateien nur alle paar Sekunden, daher verwenden Webaufrufe eine geänderte
:file:`additional.php` mit einer kurzen Verzögerung. Prüft OPcache sie laut
seiner Konfiguration gar nicht, wirkt die Änderung erst nach einem Reload von
PHP-FPM.

**Jeder Server hat seine eigene Policy.** Nach einem Deployment die
:literal:`policyRevision` aller Server vergleichen; siehe
:ref:`admin-auditing-revision`. Auch den :literal:`hostKeyFingerprint`
vergleichen, den :literal:`http-guard:config-check` ausgibt: Server mit
verschiedenen Schlüsseln protokollieren verschiedene Pseudonyme für denselben
Host.

**Die Kommandozeile ist nicht der Webserver.** Die Diagnosebefehle
beschreiben den Prozess, in dem sie laufen. Proxyvariablen, der
HMAC-Schlüssel, :file:`/etc/resolv.conf` und das installierte cURL können
sich zwischen Kommandozeile und PHP-FPM unterscheiden, besonders in
Containern. PHP-FPM entfernt zum Beispiel die Variablen seines Dienstes
aus den Prozessen eines Pools, wenn der Pool sie nicht weitergibt; siehe
:ref:`admin-setup-hmac`. Den Webkontext mit einer echten Anfrage über
die Anwendung überprüfen.

**configuration:show HTTP bricht mit einem Fehler ab.** Dieser Befehl von
TYPO3 14.3 (EXT:lowlevel) kann die Handler des Guards nicht ausgeben und endet
mit "Objects are not supported", wie bei jeder registrierten Guzzle-Middleware.
Stattdessen eine einzelne Einstellung abfragen, zum Beispiel
:literal:`configuration:show HTTP/timeout`.

.. _admin-pitfalls-profiles:

Profile und Termine
===================

**Ein Profil allein ändert nichts.** Nur ein Client, der an das Profil
gebunden wurde, kann es nutzen. Bestehende :php:`RequestFactory`-Aufrufe
an dasselbe Ziel bleiben abgelehnt, bis der Code den gebundenen Client
verwendet.

**Ein Profil erlaubt den gesamten Origin.** Pfade und Query-Strings
werden nicht eingeschränkt. Jeder Pfad des Dienstes auf dieser Adresse
und diesem Port ist mit den erlaubten Methoden erreichbar.

:literal:`expiresAt` **ist eine harte Grenze.** Ab diesem Zeitpunkt schlägt
die Integration mit :literal:`grant_invalid` fehl. Im Modus :literal:`observe`
wird die Anfrage trotzdem gesendet. Den späteren Ausfall zeigen dann nur ihr
Ereignis, :literal:`would_deny` mit :literal:`grant_invalid`, die Warnungen von
:literal:`http-guard:config-check` und :literal:`http-guard:doctor` und die
:ref:`control-center` an. Das Review vor dem Datum einplanen: Die Befehle und
die Schaltzentrale weisen ab dem 30. Tag vorher auf den Ablauf hin; siehe
:ref:`operations-warnings`.

:literal:`reviewAfter` **warnt nur.** Ein überfälliges Review ist in der
:ref:`control-center` und in der Ausgabe der Befehle sichtbar: unter
:literal:`warnings` von :literal:`http-guard:doctor` und
:literal:`http-guard:config-check`, bei einem Verbindungsprofil auch als
:literal:`reviewOverdue` von :literal:`http-guard:connection-check`. Keine
Anfrage wird blockiert und kein Ereignis protokolliert. Ein zeitgesteuerter Job
mit :literal:`--fail-on-warning` kann den Ablauf und das überfällige Review
melden.

**Statische Hosts veralten.** Die Verbindung geht an die Adresse aus
:literal:`resolver.staticHosts`, unabhängig von DNS. Zieht das Ziel um,
muss auch der Eintrag geändert werden; sonst schlagen Anfragen fehl oder
erreichen das System, das nun die alte Adresse verwendet. Im Modus
:literal:`observe` verwendet nur die Bewertung den Eintrag: Das
Ereignis nennt :literal:`static` als :literal:`resolverSource`, die
Verbindung folgt aber dem Resolver des Betriebssystems. Ob die
statische Adresse erreichbar ist, zeigt sich deshalb erst im Modus
:literal:`enforce`.

.. _admin-pitfalls-logging:

Logging
=======

**Das Standardlog verwirft Entscheidungen mit** :literal:`allow`. Der
Standard-Writer von TYPO3 schreibt ab der Stufe :literal:`warning`; diese
Entscheidungen haben die Stufe :literal:`info`. Ohne einen Writer für die
Komponente werden keine Nutzungsdaten aufgezeichnet, unabhängig von der
Stichprobenrate.

**Ein Komponenten-Writer ersetzt den globalen.** Mit dem Routing-Beispiel
aus :ref:`admin-auditing-routing` erscheinen Entscheidungsereignisse
nicht mehr in der allgemeinen TYPO3-Logdatei. Die Überwachung auf die
neue Datei ausrichten.

**Kein Schlüssel, kein Host.** Mit :literal:`hostMode` :literal:`hash`
und ohne lesbaren Schlüssel enthalten Ereignisse kein Feld
:literal:`host`. Die Auswertung nach Hosts ist dann nachträglich nicht
mehr möglich. :literal:`http-guard:config-check` gibt dann
:literal:`"hostKeyFingerprint":null` aus.

**Die Ratenbegrenzung gilt je Prozess.** Unter PHP-FPM bearbeitet ein
Prozess jeweils einen Webaufruf, und die Begrenzung beginnt mit jedem
Webaufruf neu. Sie begrenzt die Ereignisse eines Webaufrufs oder eines
Workers, nicht das gesamte Logvolumen einer stark genutzten Site. Das
Volumen zusätzlich im Logsystem begrenzen.

**Alles zu protokollieren ist aufwendig.** Mit
:literal:`logging.allowedSampleRate` :literal:`1` entsteht für jede
ausgehende Anfrage eine Logzeile. Diesen Wert nur für die
Beobachtungsphase verwenden.

.. _admin-pitfalls-checklist:

Checkliste für die Inbetriebnahme
=================================

1.  Die Bestandsaufnahme der ausgehenden Verbindungen ist vollständig,
    und jede interne Integration hat eine verantwortliche Stelle; siehe
    :ref:`admin-setup-inventory`.
2.  Die Policy liegt in der Versionsverwaltung und wurde von einer
    zweiten Person geprüft.
3.  :literal:`mode` ist :literal:`enforce` und
    :literal:`tls.requireVerification` ist :literal:`true`, oder die
    Abweichung ist dokumentiert.
4.  Jedes Profil hat das engste Netz, nur die verwendeten Methoden,
    einen :literal:`purpose`, einen :literal:`owner` und ein Datum in
    :literal:`reviewAfter`.
5.  In der Umgebung von PHP-FPM und der Kommandozeile gibt es keine
    Proxyvariablen, und :literal:`HTTP.proxy` ist nicht gesetzt.
6.  :literal:`HTTP.timeout` hat einen endlichen Wert.
7.  :literal:`http-guard:config-check --fail-on-warning` liefert den Exitcode 0,
    oder jemand hat die verbleibenden Warnungen bewertet.
8.  :literal:`http-guard:doctor` liefert auf jedem Server den Exitcode 0
    und :literal:`"protected":true`.
9.  Eine öffentliche Anfrage, eine gebundene interne Anfrage und eine
    verbotene Anfrage verhalten sich über die Webanwendung wie erwartet.
10. Entscheidungsereignisse kommen im Logsystem an, enthalten ein Feld
    :literal:`host` und haben auf allen Servern dieselbe
    :literal:`policyRevision`. Auch der :literal:`hostKeyFingerprint` ist
    überall gleich.
11. Ein Alarm für Ablehnungen ist eingerichtet, und jemand erhält ihn.
12. Egress-Filter decken die Verbindungen ab, die HTTP Guard nicht sieht.
13. Der Rollback ist beschrieben und wurde auf Staging erprobt; siehe
    :ref:`operations-rollback`.
14. Zeichnet die :ref:`control-center` auf, meldet :literal:`http-guard:doctor`
    :literal:`"tableAvailable":true`, :literal:`http-guard:statistics-prune`
    läuft täglich, und die Datenschutzdokumentation nennt die Zähler; siehe
    :ref:`control-center-privacy`.

.. _operations-changes:
.. _admin-pitfalls-change-checklist:

Checkliste für jede Policyänderung
==================================

1.  Die Policy in der Versionsverwaltung ändern und prüfen lassen.
2.  :literal:`http-guard:config-check` in der Pipeline ausführen, mit
    :literal:`--fail-on-warning=<warnung>` für jede Warnung, die ein Deployment
    anhalten soll.
3.  Neue oder geänderte Profile mit
    :literal:`http-guard:policy-check <url> --endpoint <profil-id>`
    bewerten. Der Befehl prüft nur :literal:`GET`; ein Profil ohne
    :literal:`GET` antwortet mit :literal:`endpoint_mismatch` und
    braucht stattdessen eine Anfrage auf dem Staging-System. Ein
    Verbindungsprofil mit :literal:`http-guard:connection-check <profil-id>`
    bewerten.
4.  Ausrollen, die Caches neu aufbauen und PHP-FPM sowie alle Worker neu
    starten.
5.  Die :literal:`policyRevision` aller Server vergleichen.
6.  Die Ablehnungen in den folgenden Stunden beobachten.

Um eine Freigabe sofort zu entziehen, zusätzlich die betroffenen Worker
beenden oder den Netzwerkpfad sperren: Ein bereits laufender Transfer wird
nicht unterbrochen.

.. _admin-pitfalls-update-checklist:

Checkliste für Updates der Extension
====================================

1.  Das Changelog lesen; siehe :ref:`changelog`. Ein Release kann die
    Adressregeln, die Standardwerte oder die unterstützten Versionen
    ändern.
2.  Auf Staging aktualisieren: in einem Composer-Projekt mit
    :literal:`composer update netresearch/nr-http-guard`, in einer
    klassischen Installation im Extension Manager, aus dem TER oder durch
    Hochladen des neuen Archivs mit aktivierter Option
    :guilabel:`Overwrite` (vorhandene Extension überschreiben). Dann PHP-FPM
    neu laden, alle Caches leeren und :literal:`http-guard:config-check`,
    :literal:`http-guard:doctor` und :literal:`extension:setup` ausführen;
    :ref:`installation-update` erklärt die Reihenfolge. In einer klassischen
    Installation prüft der Guard wie die bisherige Version, bis die Caches
    geleert sind. Die Versionsbedingung :literal:`^0.2` erlaubt nur Releases der
    Reihe 0.2.x.
3.  Mit einer neuen :literal:`policyRevision` rechnen, wenn sich die
    Adressregeln geändert haben, auch bei unveränderter Policy.
4.  Die drei Testanfragen der Checkliste für die Inbetriebnahme
    wiederholen.
5.  Die Produktion in derselben Reihenfolge aktualisieren und alle Worker neu
    starten.
6.  Für einen Rollback die Extension, den Dependency-Lock und die Policy
    gemeinsam wiederherstellen; siehe :ref:`operations-rollback`.
