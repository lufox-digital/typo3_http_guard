.. _security:

=============================
SSRF-Schutzmodell und Grenzen
=============================

Diese Seite beschreibt für Sicherheitsverantwortliche, Architektur und
Administration, wovor HTTP Guard den HTTP-Client von TYPO3 schützt, was die
Extension nicht abdeckt und wie sich eine Installation prüfen lässt. Die
Einzelheiten für die Sicherheitsprüfung am Ende erklären, wie
Namensauflösung, Adressregeln, Redirects, TLS und Proxys behandelt werden. Das
:ref:`glossary` erklärt die Begriffe.

.. contents:: Auf dieser Seite
    :local:

.. _security-protection:

Wovor HTTP Guard schützt
========================

Bei Server-Side Request Forgery (SSRF) bringt ein Angreifer den Server dazu,
eine Anfrage an ein Ziel seiner Wahl zu senden, zum Beispiel über eine URL in
einem Formular oder einem Import. Auf den geschützten Pfaden wirkt HTTP Guard
so:

.. list-table:: Angriffe und Fehler im Durchsetzungsmodus
    :header-rows: 1
    :widths: 44 34 22

    * - Angriff oder Fehler
      - Ergebnis
      - Ursachencode
    * - Eine URL zeigt auf einen internen Host, auf :literal:`127.0.0.1` oder
        auf eine Cloud-Metadatenadresse.
      - Abgelehnt, bevor eine Verbindung entsteht.
      - :literal:`address_forbidden`
    * - Ein öffentlicher Hostname löst auf eine interne Adresse auf oder auf
        eine öffentliche und eine interne.
      - Abgelehnt, bevor eine Verbindung entsteht.
      - :literal:`address_forbidden`
    * - Der Hostname erhält zwischen Prüfung und Verbindungsaufbau eine
        andere Adresse (DNS-Rebinding).
      - Die Verbindung geht nur an die geprüften Adressen.
      - Keiner
    * - Das Ziel antwortet mit einem Redirect zu einem anderen Origin.
      - Der Client folgt dem Redirect nicht. Public Fetch folgt ihm zu einem
        anderen öffentlichen Origin und lehnt einen internen ab.
      - :literal:`redirect_forbidden`; Public Fetch:
        :literal:`address_forbidden`
    * - Die URL verwendet :literal:`file://`, :literal:`ftp://` oder ein
        anderes Schema.
      - Abgelehnt.
      - :literal:`scheme_forbidden`
    * - Die URL enthält Zugangsdaten, einen Backslash oder eine ungewöhnliche
        Schreibweise einer IPv4-Adresse wie :literal:`127.1`.
      - Abgelehnt.
      - :literal:`invalid_target`

Ein Endpunktprofil öffnet einen internen Origin für den Client, der daran
gebunden ist; für jede andere Anfrage bleibt dieser Origin gesperrt. Versionen
bis 0.1.5 beurteilen weniger Redirects; siehe :ref:`security-versions`. Für
Verbindungen über FTP, FTPS, SSH, SFTP, TCP und TLS stellt HTTP Guard eigene
Clients bereit; jeder ist an ein :ref:`Verbindungsprofil <connections>`
gebunden.

.. _http-guard-scope:
.. _security-coverage:

Was HTTP Guard nicht abdeckt
============================

Nach der Aktivierung prüft HTTP Guard die Anfragen der :php:`RequestFactory` und
jedes anderen Clients, den die HTTP-Client-Factory von TYPO3 erzeugt, außerdem
die Anfragen der gebundenen Clients und von Public Fetch. Zu diesen Clients
gehört der, den TYPO3 in seinem Service-Container als
:php:`Psr\Http\Client\ClientInterface` und :php:`GuzzleHttp\ClientInterface`
anbietet. Alle Services eines PHP-Prozesses teilen ihn sich. Er behält die
Handler, die bei seiner Erzeugung registriert sind, schlägt die des Guards aber
bei jeder Anfrage nach. HTTP Guard prüft auch die Verbindungen, die Code über
die Verbindungs-Factory für ein Verbindungsprofil öffnet. Einschränkungen durch
TYPO3 selbst gelten zusätzlich. Ein Eintrag in :literal:`HTTP.allowed_hosts`,
auch eine flache Hostliste für nr-vault, gibt keinen Zugriff auf interne
Adressen.

Fehlt eine der beiden Guard-Middlewares in :literal:`HTTP.handler` oder steht
sie dort nicht an ihrer Position, werden die HTTP-Anfragen auf diesen Pfaden mit
:literal:`configuration_invalid` abgelehnt. An die falsche Position gerät sie,
wenn eine andere Extension nach dem Start von TYPO3 einen Handler davor oder
dahinter hinzufügt. In den Modi :literal:`observe` und :literal:`disabled` gibt
es eine Ausnahme: Der HTTP-Client des Containers sendet dann ohne den Guard, und
wenn beide Middlewares fehlen, auch die :php:`RequestFactory`. Der Modus
:literal:`observe` meldet jede dieser Anfragen als :literal:`would_deny`. Fehlen
beide, können andere Clients in jedem Modus ungeschützt sein; die folgende Liste
nennt sie. Wird die installierte Version von Guzzle oder cURL nicht unterstützt,
werden Anfragen im Modus :literal:`enforce` abgelehnt.

HTTP Guard ersetzt keine Netzwerk-Firewall: Die Extension kann nicht
verhindern, dass PHP-Code eigene Verbindungen aufbaut. Folgende Pfade sind
nicht abgedeckt. Sie benötigen eine eigene Integration oder eine
Netzwerkmaßnahme:

* Anfragen, die gesendet werden, bevor der Guard am Ende des Starts von TYPO3
  registriert ist. Im Modus :literal:`enforce` lehnen die :php:`RequestFactory`
  und der HTTP-Client des Containers sie mit :literal:`configuration_invalid`
  ab. Im Modus :literal:`observe` werden sie gesendet und als
  :literal:`would_deny` gemeldet, im Modus :literal:`disabled` ohne Ereignis
  gesendet. Der Guard registriert seine Handler in einem Listener für
  :php:`TYPO3\CMS\Core\Core\Event\BootCompletedEvent`. Ein Listener einer
  anderen Extension für dasselbe Ereignis kann vorher laufen: Sendet er
  Anfragen, braucht er den Eintrag :literal:`after: 'lf-http-guard/register'`.
* Anfragen, die TYPO3 aus seinem Failsafe-Container sendet, mit dem das Install
  Tool und einige Befehle starten. TYPO3 lädt dort keine Extension, deshalb
  sendet seine eigene :php:`RequestFactory` diese Anfragen.
* Unabhängige Guzzle-Clients, zum Beispiel ein mit
  :php:`new \GuzzleHttp\Client()` erzeugter Client, Bibliotheken von
  Drittanbietern mit eigenem HTTP-Stack und direkte cURL- oder Socketaufrufe.
* PHP-Stream-Funktionen, die eine URL erhalten, etwa
  :php:`file_get_contents()`, :php:`fopen()` oder :php:`copy()`. Die Methode
  :php:`GeneralUtility::getUrl()` von TYPO3 ruft :php:`file_get_contents()` für
  jede URL auf, deren Schema nicht klein geschrieben ist, etwa
  :literal:`HTTP://`, und für eine URL hinter einem Stream-Wrapper, etwa
  :literal:`compress.zlib://http://`.
* Die Option :literal:`sink` mit der URL eines anderen Stream-Wrappers, etwa
  :literal:`sftp://` von phpseclib oder :literal:`ssh2.sftp://`. Guzzle öffnet
  sie wie eine Datei. Im Modus :literal:`enforce` lehnt der Guard dort nur
  FTP-URLs ab.
* SOAP-Clients und andere Bibliotheken mit eigenem Transport.
* Mit Guzzle 7 eine Anfrage mit eigener Option :literal:`handler`: Die
  Option ersetzt den gesamten Handler-Stack. Guzzle 8 lehnt diese Option
  selbst ab.
* Clients, die Code mit der :php:`GuzzleClientFactory` von TYPO3 erzeugt,
  während keine Guard-Middleware registriert ist: vor dem Ende des Starts von
  TYPO3, oder nachdem Projektcode
  :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']` ein neues Array
  zugewiesen hat, zum Beispiel in :file:`ext_tables.php` oder in einem
  Event-Listener. Ein solcher Client behält die Handler dieses Moments. Dasselbe
  gilt für einen Client, den ein Projekt mit einer eigenen Factory oder mit
  einer Expression in den Container legt.
* Ein Client, aus dessen Stack Code den letzten Handler des Guards mit
  :php:`remove('lf/http-guard-terminal')` entfernt hat. Er sendet in jedem Modus
  ohne den Guard. Beim Client des Containers betrifft das jeden Service des
  Prozesses.
* Eine :php:`RequestFactory` der Klasse des Core. Code erhält sie von
  :php:`new RequestFactory()` und von einer eigenen Unterklasse jederzeit, von
  :php:`GeneralUtility::makeInstance()` mit einem Argument, bevor TYPO3 HTTP
  Guard lädt, zum Beispiel in einer :file:`ext_localconf.php`. Nur die
  registrierten Middlewares schützen sie. In jedem Modus sendet sie ohne den
  Guard vor der Registrierung, nachdem eine Extension das ganze Array
  :literal:`HTTP.handler` ersetzt hat, und immer mit einer Client-Factory, die
  die Middlewares auslässt.
* Eine Klasse, die ein Projekt im Container an die Stelle der
  :php:`GuzzleClientFactory` des Core setzt. Der Guard vertraut ihr. Lassen ihre
  Clients die Handler aus, die TYPO3 konfiguriert, prüft in keinem Modus etwas
  die Anfragen der :php:`RequestFactory` und des Clients im Container;
  :literal:`http-guard:doctor` meldet dann :literal:`configuration_invalid`.
* Verbindungen für E-Mail, Datenbanken, LDAP oder Redis sowie FTP-, SSH- und
  Socketcode, der keinen Client eines
  :ref:`Verbindungsprofils <connections>` verwendet. In einem HTTP-Client wird
  eine URL mit einem anderen Schema als HTTP oder HTTPS mit
  :literal:`scheme_forbidden` abgelehnt.
* Eingehende PSR-15-Middleware und andere Verarbeitung, die keine
  ausgehenden HTTP-Anfragen betrifft.
* Die Extension nr-vault, solange der optionale Adapter-Patch nicht
  eingespielt ist; siehe :ref:`api-vault`.

Abgesehen von den frühen Anfragen im ersten Punkt hinterlassen Anfragen auf
diesen Pfaden kein Entscheidungsereignis. Wie sich diese Lücken schließen
lassen, beschreibt :ref:`admin-pitfalls-coverage`.

Im Modus :literal:`enforce` sendet der letzte Handler des Guards die Anfrage
selbst, daher läuft ein Handler dahinter nicht und auch keiner, den Code mit
:php:`setHandler()` setzt. Code, der dem Stack eines
Clients mit :php:`push()` einen Handler hinzufügt, etwa um jede Anfrage zu
signieren oder zu protokollieren, setzt ihn dorthin. In den Modi
:literal:`observe` und :literal:`disabled` läuft ein solcher Handler und kann
die Anfrage ändern, nachdem der Guard sie beurteilt hat. Stattdessen ist er mit
:php:`before('lf/http-guard-terminal', ...)` oder :php:`unshift()`
hinzuzufügen.

Der Guard entscheidet, zu welchen Zielen eine Anfrage eine Verbindung aufbauen
darf. Die Größe einer HTTP-Antwort und die Gesamtdauer einer Anfrage begrenzt
nur :ref:`Public Fetch <api-public-fetch-limits>`. Bei allen anderen Anfragen
deshalb :literal:`timeout` und :literal:`connect_timeout` setzen; siehe
:ref:`admin-pitfalls-network`. Die :ref:`control-center` zeichnet nichts auf,
bis ein Administrator sie einschaltet. Danach speichert sie Zähler ohne URL,
aufgelöste IP-Adresse oder Inhalt und standardmäßig auch ohne das Ziel.

Ein PSR-7-URI-Objekt kann von der ursprünglichen URL abweichen, zum Beispiel
weil es Zeichen kodiert. Code, der rohe URLs erhält, muss sie zuerst prüfen;
siehe :ref:`api-raw-uri`. Ein langlebiger Worker behält die Policy, mit der er
gestartet ist; siehe :ref:`admin-pitfalls-processes`. Weder der
Beobachtungsmodus noch ein Diagnosebefehl noch ein Agentenreview ersetzt die
Durchsetzung am tatsächlichen Transport.

.. _security-alpha:

Alpha-Status
============

Version 0.2.0 ist eine Alpha-Version zur Evaluierung. In der Alpha-Phase
erfordern Entwicklung und Merges unabhängige Agentenreviews, behobene Befunde
und erfolgreiche einschlägige Prüfungen. Eine zusätzliche menschliche
Freigabe oder ein Pilotbetrieb bei einem Betreiber ist dafür nicht
erforderlich. Weder eine menschliche Sicherheitsprüfung noch ein Pilotbetrieb
ist abgeschlossen; beide werden für die Bewertung eines Produktivbetriebs
weiterhin empfohlen. Den genauen Stand der Prüfungen und die Grenzen der
externen Veröffentlichung beschreibt :ref:`assessment-reconciliation`.

.. _security-audit:

Eine Installation in fünf Schritten prüfen
==========================================

1.  **Zustand.** :literal:`http-guard:doctor` auf jedem Server ausführen.
    Erwartet werden :literal:`"mode":"enforce"` und
    :literal:`"protected":true`; siehe :ref:`operations-cli-doctor`.
2.  **Policy.** :literal:`http-guard:config-check` auf jedem Server
    ausführen. Die :literal:`policyRevision` ist überall gleich,
    :literal:`endpointCount` und :literal:`connectionCount` entsprechen der Zahl
    der genehmigten Profile, und die Listen unter :literal:`warnings` sind leer;
    siehe :ref:`operations-warnings`.
3.  **Freigaben.** Die Profile unter :literal:`endpoints` und
    :literal:`connections` in der Policy lesen. Jedes nennt seinen Zweck, die
    verantwortliche Stelle und das engste Netz; siehe
    :ref:`admin-configuration-profiles`.
4.  **Lücken.** Den Code nach Clients durchsuchen, die HTTP Guard nicht sieht;
    die Befehle stehen unter :ref:`admin-setup-inventory`.
5.  **Wirkung.** Über die Website eine verbotene Anfrage auslösen und ihr
    Ereignis im Log suchen; siehe :ref:`developer-testing-staging`. Nur dieser
    Schritt prüft die Prozesse des Webservers.

.. _http-guard-how:

So wird eine Anfrage geprüft
============================

1.  **Registrieren.** Nach dem Start von TYPO3 setzt die Extension je
    eine Guard-Middleware vor und hinter die Guzzle-Middlewares des
    Projekts und dekoriert :php:`RequestFactory`.
2.  **Normalisieren.** Jedes Anfrageziel wird streng geparst. Nur HTTP
    und HTTPS werden akzeptiert; Zugangsdaten in der URL, Backslashes,
    Steuerzeichen und nicht kanonische IPv4-Schreibweisen wie
    :literal:`127.1` werden abgelehnt. Ein Fragment wird entfernt, weil kein
    Client es sendet. Andere Schreibweisen einer
    IPv6-Adresse und ein abschließender Punkt werden vor der Prüfung
    normalisiert.
3.  **Auflösen und klassifizieren.** Der Hostname wird vom eigenen
    DNS-Resolver des Guards oder aus statischen Policy-Einträgen
    aufgelöst. Jede ermittelte Adresse wird anhand versionierter
    Adressregeln klassifiziert. Eine einzige verbotene Adresse führt zur
    Ablehnung der gesamten Anfrage.
4.  **Binden und senden.** Eine erlaubte Anfrage wird mit cURL gesendet
    und an die geprüften Adressen gebunden. Es gibt keinen Rückfall auf
    einen anderen Transport.
5.  **Erneut prüfen und melden.** Redirect-Schritte und neue Versuche
    durchlaufen dieselben Prüfungen erneut. Entscheidungen werden als
    bereinigte Ereignisse mit einem stabilen Ursachencode gemeldet;
    siehe :ref:`operations-events`.

.. _security-versions:

Unterschiede in Versionen bis 0.2.0
===================================

Dieses Handbuch beschreibt den aktuellen Stand des Repositorys. Die beiden
folgenden Listen nennen die wichtigsten Abweichungen der veröffentlichten
Versionen. Diese tragen den früheren Namen :literal:`nr_http_guard`; den Umstieg
beschreibt :ref:`rename-lufox`. Das :ref:`changelog` beschreibt jede Änderung.

.. _security-versions-020:

Versionen bis 0.2.0
-------------------

Diese Punkte gelten für jede veröffentlichte Version:

*   **Namen hinter Traffic-Managern.** Diese Versionen fragen A-, AAAA- und
    CNAME-Einträge ab und verlangen, dass die Antworten übereinstimmen. Sie
    lehnen deshalb Namen, deren Anbieter in jeder Antwort einen anderen Server
    nennen kann, mit :literal:`resolution_unverified` ab, oft oder jedes Mal,
    zum Beispiel :literal:`login.microsoftonline.com`,
    :literal:`graph.microsoft.com` oder :literal:`www.paypal.com`. Eine
    DNS-Frage senden sie nur einmal, sodass ein verlorenes Paket die Anfrage
    kosten kann, und einen Alias mit Unterstrich lehnen sie ab. Keine
    Einstellung ändert das.
*   **Beobachtungsmodus.** Diese Versionen kündigen nicht alles an, was der
    Durchsetzungsmodus ablehnt. Eine Anfrage, die eine Extension sendet, bevor
    der Guard registriert ist, zum Beispiel in ihrer :file:`ext_localconf.php`,
    hinterlässt kein Ereignis. Sendet eine Middleware zwischen den beiden
    Guard-Handlern eine Anfrage an ein anderes erlaubtes Ziel oder mit völlig
    neuen Optionen, gilt sie in diesen Versionen als erlaubt, und mit den
    Standardeinstellungen steht davon nichts im Log. Setzt eine solche
    Middleware eine Option, die dem Guard vorbehalten ist, meldet das Ereignis
    nur :literal:`unverifiable`. Mit :literal:`redirects.max` von 1 bis 4 melden
    diese Versionen außerdem jede RequestFactory-Anfrage, die den TYPO3-Standard
    behält, als :literal:`unverifiable` mit :literal:`redirect_forbidden`,
    obwohl der Durchsetzungsmodus sie sendet.
*   **Request-Factorys anderer Pakete.** Zeigt der Service
    :php:`Psr\Http\Message\RequestFactoryInterface` durch eine Extension auf
    eine andere Factory, etwa :php:`GuzzleHttp\Psr7\HttpFactory`, startet TYPO3
    nicht: Jede Seite und fast jeder Befehl endet mit
    :literal:`configuration_invalid`, in jedem Modus.
*   **Fragmente.** Diese Versionen lehnen eine URL mit einem Fragment wie
    :literal:`#preise` mit :literal:`invalid_target` ab und einen Redirect auf
    eine solche URL mit :literal:`redirect_forbidden`.
*   **URLs in Optionen, die eine Datei nennen.** Steht in :literal:`verify`,
    :literal:`cert`, :literal:`ssl_key` oder :literal:`sink` eine URL mit
    :literal:`ftp://`, meldet PHP sich an deren Server an, um die Datei
    anzusehen. Diese Versionen prüfen diesen Server nicht. Diese Optionen nicht
    aus fremden Eingaben übernehmen.
*   **Public Fetch.** Diese Versionen begrenzen weder die Größe noch die Dauer
    der Antwort, und :php:`fetch()` hat keinen Parameter für Grenzen. Einen
    endlichen Wert für :literal:`HTTP.timeout` setzen und die Größe nach dem
    Transfer prüfen.
*   **Parallele und wiederholte Anfragen.** Wer auf eine Anfrage wartet, sendet
    auch die wartenden Anfragen anderer Clients, zum Beispiel eine, deren
    Promise verworfen wurde. Eine langsame Namensauflösung für eine von mehreren
    wartenden Anfragen verbraucht die Zeit der vor ihr gesendeten. Die Option
    :literal:`delay` wird abgelehnt und damit jeder weitere Versuch der
    Retry-Middleware von Guzzle.
*   **Ereignisse.** Jedes Ereignis hat eine eigene :literal:`correlationId`.
    Lehnen die Guard-Middlewares oder der Transport eine Anfrage ab, nennt ihr
    Ereignis keinen Server, und das Ereignis eines abgelaufenen
    Endpunktprofils nennt kein Profil. Bei einem Namen mit mehreren Adressen
    können :literal:`addressClass` und der Ursachencode von der Reihenfolge der
    DNS-Antwort abhängen.
*   **Log-Writer, die über HTTP senden.** Der Guard entscheidet auch über die
    Anfrage, mit der ein Log-Writer einen Eintrag sendet. Protokolliert er diese
    Entscheidung, ruft er den Writer für den Eintrag ein weiteres Mal auf: wenn
    die Policy den Log-Server ablehnt und mit
    :literal:`logging.allowedSampleRate` über 0 auch, wenn sie ihn erlaubt.
    Während der Writer sendet, kann im Log eine Ablehnung fehlen: Ein
    Promise-Callback der Anwendung startet eine Anfrage an den Server und Port,
    die der Eintrag nennt, und die Policy lehnt sie aus demselben Grund ab. Die
    Anfrage wird abgelehnt und gezählt.
*   **Diagnose.** Bei einer ungültigen Policy melden diese Versionen nur
    :literal:`configuration_invalid`, ohne die fehlerhafte Option, und
    :literal:`cache:flush` schlägt fehl. :literal:`config-check` und
    :literal:`doctor` prüfen weder :literal:`expiresAt` noch die Stelle, an der
    die Policy steht, und kennen die Option :literal:`--fail-on-warning` nicht.
    Von den HTTP-Einstellungen von TYPO3 prüft :literal:`doctor` nur
    :literal:`HTTP.proxy` und ab Version 0.2.0 auch, ob Guzzle damit einen
    Client erzeugen kann.
*   **Sprachpakete.** Unter TYPO3 13.4 und unter 14.3 vor 14.3.8 endet ein
    Scheduler-Task, der :literal:`language:update` ausführt, mit
    :literal:`configuration_invalid`. Den Befehl direkt ausführen, zum Beispiel
    über die Cron-Tabelle des Systems. Auch dort bewertet die Policy seine
    Anfragen.
*   **Schaltzentrale.** Diese Versionen enthalten weder das Backend-Modul noch
    :literal:`http-guard:statistics-prune` und speichern keine Zähler.

.. _security-versions-015:

Versionen bis 0.1.5
-------------------

Diese Punkte behebt Version 0.2.0.

*   **Adressfamilie.** Ist :literal:`force_ip_resolve` für eine Anfrage oder
    in den HTTP-Einstellungen von TYPO3 gesetzt, können diese Versionen mit
    libcurl 7.86.0 bis 8.19.0 an eine Adresse senden, die die Policy nie
    genehmigt hat: Enthält die DNS-Antwort nur Adressen der anderen Familie,
    verwirft libcurl den Pin und fragt den System-Resolver. Die Prüfung der
    verbundenen Adresse lehnt die Anfrage erst ab, nachdem sie gesendet wurde.
    Die Option mit diesen Versionen nicht setzen.
*   **IPv6-Adressen.** Mit einem libcurl vor 7.78.0 ohne IPv6-Unterstützung
    verliert eine Anfrage, deren genehmigte Adressen alle IPv6-Adressen sind,
    ihren Pin auf dieselbe Weise. Ob IPv6 unterstützt wird, zeigt der Abschnitt
    zu cURL in der Ausgabe von :literal:`php -i`.
*   **Statuscodes von Redirects.** Diese Versionen beurteilen nur 301, 302,
    303, 307 und 308. Mit Guzzle 7 folgen sie jeder anderen 3xx-Antwort mit
    Location-Header, zum Beispiel 300 oder 304, auch zu einem anderen Origin
    oder von HTTPS zu HTTP. Die Adresspolicy gilt für die nächste Anfrage
    weiterhin, und gebundene PSR-18-Clients folgen nie Redirects.
*   **Ausgeschaltete Redirects.** Mit :literal:`redirects.max` 0 lehnen diese
    Versionen einige Redirect-Antworten trotzdem mit
    :literal:`redirect_forbidden` ab, statt sie zurückzugeben. Public Fetch
    lehnt zum Beispiel eine ab, die von HTTPS zu HTTP führt.
*   **Redirects im Beobachtungsmodus.** Diese Versionen melden im Modus
    :literal:`observe` keinen Redirect. Mit :literal:`redirects.max` 0 melden
    sie jede RequestFactory-Anfrage, die den TYPO3-Standard behält, als
    :literal:`unverifiable` mit :literal:`redirect_forbidden`.
*   **Proxyvariablen.** Unter PHP-FPM berücksichtigen diese
    Versionen auch die Variablen des aktuellen Webaufrufs. Ein eingehender
    :literal:`Proxy`-Header oder ein FastCGI-Parameter :literal:`HTTPS_PROXY`
    oder :literal:`NO_PROXY` kann jede geschützte Anfrage dieses Webaufrufs
    mit :literal:`proxy_unsupported` scheitern lassen. Ein leerer Parameter
    kann eine Proxyvariable des PHP-Prozesses vor der Prüfung verbergen.
    Siehe :ref:`admin-pitfalls-network`.
*   **DNS-Cache von libcurl.** Diese Versionen lassen den prozessweiten
    DNS-Cache eingeschaltet. Mit PHP 8.2 oder 8.3 ohne Thread-Sicherheit und
    libcurl 7.59.x oder 7.60.x verdrängt ein Eintrag, den eine frühere
    curl-Anfrage desselben Prozesses dort für Host und Port hinterlassen hat,
    den Pin. Die Anfrage wird dann erst abgelehnt, nachdem sie gesendet wurde.
    libcurl 7.61.0 oder neuer verwenden.
*   **Ablehnung nach dem Verbindungsaufbau.** Gehört die verbundene Adresse
    nicht zu den geprüften Adressen, schlägt die Anfrage mit
    :literal:`transport_unsupported` fehl, aber das Log zeigt nur ihr Ereignis
    :literal:`allow`.
*   **Verschachtelte Anfragen und Warten.** Sendet ein Resolver, ein
    Decision-Reporter oder ein Log-Writer selbst eine geschützte Anfrage, wird
    der wartende Transfer ein zweites Mal vorbereitet und kann zweimal gesendet
    werden. Dasselbe geschieht bei synchronem Warten während der Vorbereitung.
    Synchrones Warten in einem Callback eines laufenden Transfers kann endlos
    dauern. Alle drei Fälle mit diesen Versionen vermeiden.
*   **Ersetzte Handler-Liste.** Ersetzt Projektcode nach dem Start von TYPO3 das
    Array :literal:`HTTP.handler`, sendet die :php:`RequestFactory` dieser
    Versionen ohne jede Policy, ohne Fehler und ohne Ereignis, auch im Modus
    :literal:`enforce`. Eine Extension muss dem Array einen eigenen Schlüssel
    hinzufügen.
*   **Anfragen, während TYPO3 die Extensions lädt.** Was mit einer Anfrage der
    :php:`RequestFactory` in einer :file:`ext_localconf.php` geschieht, hängt in
    diesen Versionen von der Ladereihenfolge ab, und zwar in jedem Modus: Lädt
    TYPO3 die Extension nach HTTP Guard, wird die Anfrage ohne jede Policy
    gesendet; lädt es sie vor HTTP Guard, wird die Anfrage mit
    :literal:`configuration_invalid` abgelehnt.
*   **HTTP-Client des Containers.** TYPO3 hält einen einzigen HTTP-Client für
    alle Services eines PHP-Prozesses. Holt Code ihn, bevor der Guard
    registriert ist, zum Beispiel eine :file:`ext_localconf.php`, die einen
    API-Client baut, verwenden ihn alle Services bis zum Ende des Prozesses ohne
    den Guard, auch im Modus :literal:`enforce`. Mit diesen Versionen
    :php:`Psr\Http\Client\ClientInterface` und
    :php:`GuzzleHttp\ClientInterface` erst nach dem Start von TYPO3 aus dem
    Container holen.
*   **Logdateien.** Diese Versionen erzeugen die Log-Writer beim Start von
    TYPO3. Lässt sich die konfigurierte Logdatei nicht öffnen, stoppt TYPO3
    bei jedem Webaufruf und fast jedem Befehl, auch bei
    :literal:`http-guard:doctor`.
*   **Andere Protokolle.** Diese Versionen haben keine Verbindungsprofile und
    kein :literal:`http-guard:connection-check`. Sie lehnen eine Policy mit dem
    Schlüssel :literal:`connections` mit :literal:`configuration_invalid` ab.
*   **Ablehnungen sind keine Guzzle-Exceptions.** Ein :php:`catch` für
    :php:`GuzzleException` fängt in diesen Versionen keine Ablehnung ab.
    :php:`GeneralUtility::getUrl()` wirft eine Exception, statt :php:`false`
    zurückzugeben, und eine Seite, deren konfigurierte Fehlerseite abgelehnt
    wird, endet mit dem Status 500 statt 404.
*   **Eigene Request-Factory.** Code, der
    :php:`GeneralUtility::makeInstance(RequestFactory::class, $clientFactory)`
    aufruft, endet in jedem Modus mit einem :php:`ArgumentCountError`.
*   **Log-Writer, die über HTTP senden.** Ein solcher Log-Writer ruft sich für
    jede seiner Anfragen selbst wieder auf. Im Durchsetzungsmodus führt eine
    abgelehnte Anfrage der Anwendung zu bis zu 60 Aufrufen in der Minute, auch
    wenn die Policy den Logserver erlaubt. Im Beobachtungsmodus geschieht das
    nur, wenn sie ihn nicht erlaubt. Protokolliert der Guard auch erlaubte
    Anfragen, enden die Aufrufe nicht.
*   **Neue Projekte.** :literal:`typo3 setup` scheitert, solange die Extension
    installiert ist; siehe
    :ref:`developer-troubleshooting-configuration-invalid`.

.. _security-details:

Einzelheiten für die Sicherheitsprüfung
=======================================

Dieser Teil beschreibt die Technik hinter den fünf Schritten. Für Installation
und Betrieb der Extension ist er nicht nötig.

.. _security-attempt:

Ein Verbindungsversuch
----------------------

Die erste Guard-Middleware, die Boundary, prüft Authority, Kontext, erlaubte
Optionen und die Position beider Middlewares im Handler-Stack. Jede einzelne
Anfrage, die Guzzle sendet, läuft danach durch die letzte Middleware, das
Terminal. Dort wird die Policy neu bewertet. Ist eine einzige Adresse nicht
zulässig, verwirft der Guard die gesamte Adressmenge. Der native Transfer
entsteht erst, wenn das Senden tatsächlich beginnt; nach der DNS-Auflösung und
der Vorbereitung des Bodys werden die Gültigkeit des Profils und die
Entscheidung nochmals geprüft.

Alle geprüften Adressen werden mit :literal:`CURLOPT_RESOLVE` an den Host
gebunden. Authority und Hostname der URL bleiben für den Host-Header, für
TLS-SNI und für die Zertifikatsprüfung erhalten. Schlägt das Pinning oder
der Verbindungsaufbau fehl, weicht der Guard nie auf eine ungebundene
DNS-Auflösung, einen Stream-Handler oder den Standard-Handler aus.

Die Anfrageoption :literal:`force_ip_resolve` wählt unter diesen Adressen aus.
Der Guard wendet sie an, bevor er die Adressen bindet, und gibt sie nicht an
libcurl weiter. libcurl verwirft von 7.86.0 bis 8.19.0 einen Pin ohne Adresse
der gewählten Familie und fragt stattdessen den System-Resolver. Ohne
genehmigte Adresse dieser Familie lehnt der Modus :literal:`enforce` die Anfrage
mit :literal:`resolution_unverified` ab, bevor etwas gesendet wird. Der Modus
:literal:`observe` meldet sie als :literal:`unverifiable` und sendet sie. Beides
gilt auch für eine IP-Adresse in der URL.

Mit einem libcurl ohne IPv6-Unterstützung wird eine Anfrage, deren genehmigte
Adressen alle IPv6-Adressen sind, mit :literal:`transport_unsupported`
abgelehnt. Ein solches libcurl kann sich nicht mit ihnen verbinden, und vor
7.78.0 verwirft es den Pin und fragt stattdessen den System-Resolver. Der
Beobachtungsmodus sieht diese Ablehnung nicht vorher und meldet
:literal:`allow`.

Jeder native Versuch hat einen eigenen cURL-Multi-Handler und eine eigene
cURL-Factory, die keine Easy-Handles für spätere Versuche aufbewahrt. Jede
Verbindung ist neu und wird nicht wiederverwendet, der native DNS-Cache ist
ausgeschaltet, die Protokolle sind festgelegt, und es gibt keine externen
Share-Handles. So übernimmt kein Versuch die Route oder die Verbindung
eines früheren. Auch wenn Guzzle den Body zurückspult und den Versuch
intern wiederholt, kann es das Terminal nicht umgehen.

Der Guard schaltet außerdem für jedes native Handle den prozessweiten
DNS-Cache von libcurl ab, den PHP 8.2 und 8.3 ohne Thread-Sicherheit für
jedes Handle einschalten. Mit libcurl 7.59.x und 7.60.x, die der Guard
akzeptiert, würde ein Eintrag, den eine frühere curl-Anfrage desselben
Prozesses dort für Host und Port hinterlassen hat, den Pin verdrängen. Ein
Handle, auf dem sich die Option nicht setzen lässt, wird mit
:literal:`transport_unsupported` abgelehnt. libcurl 7.61.0 ersetzt einen solchen
Eintrag durch den Pin, ab 7.62.0 schaltet die Option keinen gemeinsamen Cache
mehr ein, und PHP 8.4 ignoriert sie. Versionen bis 0.1.5 lassen den Cache
eingeschaltet; siehe :ref:`security-versions`.

Nach einem Abbruch, einem Fehler in einem Callback oder einem
Transportfehler werden die Ressourcen des betroffenen Versuchs freigegeben.
Ein Policyfehler beendet den Aufruf auch dann, wenn fremder Retry-Code ihn
erneut senden würde. Gewöhnliche Wiederholungen nach Netzwerkfehlern
benötigen eine neue Entscheidung der Policy.

.. _security-dns:

DNS und statische Auflösung
---------------------------

Der Standard-Resolver fragt A- und AAAA-Einträge für den exakten,
absoluten FQDN ab. Er verwendet weder den Name Service Switch des
Betriebssystems noch Suchdomänen noch :file:`/etc/hosts` als stillen Ersatz.
Als statische Hosts gelten nur die Einträge, die ausdrücklich in der Policy
stehen.

Das DNS-Wire-Backend verwendet vertrauenswürdige Nameserver aus
:file:`/etc/resolv.conf`, die dort als IP-Adresse eingetragen sind. Diese
Datei wird erst bei der ersten DNS-Anfrage gelesen. Bis zu drei Nameserver
sind erlaubt. Bekannte Zeilen wie :literal:`search`, :literal:`domain`,
:literal:`options` und :literal:`sortlist` werden erkannt, wirken aber
nicht auf die Namenssuche; unbekannte Serverkonfiguration wird abgelehnt.

UDP-Antworten werden auf Transaktions-ID, Frage, RCODE, Typen, Längen und
Kompressionsgrenzen geprüft. Eine Abfrage ohne Antwort wird nach einem
Viertel und nach drei Vierteln ihrer Frist über denselben Socket erneut
gesendet; die erste Antwort, die eintrifft, entscheidet. Ist das TC-Bit
gesetzt, wird dieselbe Abfrage innerhalb derselben Frist über TCP mit
Längenpräfix wiederholt. Eine erneut abgeschnittene, widersprüchliche,
leere oder unvollständige Antwort wird nicht akzeptiert.

Jede Antwort wird für sich ausgewertet. Ihre CNAME-Kette wird vom
abgefragten Namen bis zu den Adressen verfolgt. Enthält die Antwort zum
letzten Alias keine Adresse, wird als Nächstes dieser Alias abgefragt, mit
demselben Eintragstyp. Traffic-Manager und Content-Netzwerke können in
jeder Antwort einen anderen Server nennen, deshalb dürfen die A- und die
AAAA-Antwort verschiedene Ketten enthalten. Alle Adressen beider Antworten
werden geprüft, und nur geprüfte Adressen werden für die Verbindung
verwendet. Der Guard lehnt die Anfrage ab, wenn eine Adresse verboten ist
oder eine Abfrage keine gültige Antwort erhält. Einträge außerhalb der
Kette werden nicht verwendet. Die Länge einer Kette und die Zahl der
Adressen sind begrenzt. Namen in DNS-Einträgen dürfen einen Unterstrich
enthalten, der Host einer URL nicht.

Die Standardfrist beträgt eine Sekunde je Nameserver und Abfrage. Bei drei
Nameservern, neun Namen in einer CNAME-Kette maximaler Länge und zwei
Abfragetypen kann die sequenzielle Auflösung theoretisch bis zu 54 Sekunden
dauern, zuzüglich der lokalen Verarbeitungszeit. Das ist keine zugesicherte
Gesamtfrist für Anwendung und HTTP. Die Optionen :literal:`timeout` und
:literal:`connect_timeout` begrenzen die Namensauflösung nicht, und ein Signal,
das der Prozess behandelt, beendet das Warten nicht. Auch der Beobachtungsmodus
löst jeden Namen auf, selbst für eine Anfrage über einen Proxy: Nameserver, die
nicht antworten, verzögern seine Anfragen um dieselbe Zeit. Eine Namensauflösung
während eines laufenden Transfers zählt zu dessen Timeouts; siehe
:ref:`api-concurrency`. Ein eigener Resolver ist eine vertrauenswürdige interne
Erweiterung und muss Antworten liefern, die ebenso vollständig, begrenzt und
überprüfbar sind.

Positive Einträge im DNS-Cache gelten höchstens fünf Sekunden und nie
länger als die kleinste verbleibende TTL der verwendeten Ketten. Auch ein
Treffer im DNS-Cache durchläuft alle Prüfungen der verwendeten Policy: die
Adressregeln, die Sperrliste, das Profil und sein Ablaufdatum.

.. _security-addresses:

Adressregeln
------------

Adressen werden in Binärform ausgewertet, einschließlich der CIDR-Grenzen
und IPv4-gemappter IPv6-Adressen. Die Standardpolicy sperrt alle nicht
öffentlichen Netze und alle Adressbereiche für besondere Zwecke. Die Regeln
beruhen auf versionierten IANA-Registern und zusätzlichen festen,
dokumentierten Sperren für Metadatenadressen. Link-Local-, Multicast-,
Dokumentations- und reservierte Bereiche sowie Metadatenadressen kann kein
Endpunktprofil freigeben.

Kleine private Netze (RFC 1918, ULA und CGNAT) und einzelne
Loopback-Adressen lassen sich für gebundene Clients freigeben. Netze in
:literal:`deniedCidrs` haben Vorrang. Wie solche Ausnahmen konfiguriert
werden, beschreibt :ref:`configuration-endpoints`.

Die mitgelieferten Regeln und die Angaben zu ihren Quellen und Hashwerten
liegen unter :file:`Resources/Private/HttpGuard/data/security-corpus/`.
Eine Änderung dieser Regeln ist ein Update der Policy mit neuer Revision
und erneuten Regressions- und Wire-Tests und keine spontane Freigabe zur
Laufzeit.

.. _security-redirects:

Redirects, Zugangsdaten und TLS
-------------------------------

Eine Response-Middleware darf den Header :literal:`Location` verändern; die
Boundary prüft danach den tatsächlichen Wert, bevor Guzzle die nächste
Anfrage sendet. Gewöhnliche Anfragen bleiben beim selben Origin und dürfen
nicht von HTTPS auf HTTP wechseln. Das gilt auch für 307 und 308, bei denen
Methode und Body erhalten bleiben. Ein Profil kann Redirects ganz
verbieten.

Die Boundary beurteilt jede Antwort, der die installierte
Guzzle-Hauptversion folgen würde. Guzzle 7 folgt jeder 3xx-Antwort mit
Location-Header, auch 300, 304, 305 und nicht zugewiesenen 3xx-Codes.
Guzzle 8 folgt nur 301, 302, 303, 307 und 308; jede andere 3xx-Antwort
erhält der Aufrufer ohne weitere Anfrage zurück.

Folgt Guzzle gar keinem Redirect, beurteilt die Boundary keine Antwort. Das
ist der Fall, wenn :literal:`allow_redirects` ausgeschaltet ist oder
:literal:`max` darin den Wert :literal:`0` oder :literal:`null` hat. Public
Fetch übergibt :literal:`redirects.max` als Maximum. Im Modus
:literal:`enforce` übergeben Clients, die der Sicherheitskern erzeugt und die
:literal:`allow_redirects` nicht selbst festlegen, dieses Maximum ebenfalls;
verbietet das Profil ihres Endpunkts Redirects, folgen sie keinem. Hat
:literal:`redirects.max` den Wert :literal:`0`, schalten die Core-Vorgaben von
TYPO3 Redirects aus. Eine Redirect-Antwort erreicht den Aufrufer dann
unverändert.

Im Modus :literal:`observe` beurteilt die Boundary dieselben Antworten, lehnt
aber keine ab: Jede, die der Modus :literal:`enforce` ablehnen würde, meldet
sie als :literal:`would_deny` mit :literal:`redirect_forbidden`. Ob die
Anfrage dem Redirect folgt, entscheidet Guzzle; es kann die Anfrage
weiterhin beenden, etwa bei der Höchstzahl der Redirects oder in einem
Callback der Anwendung. Die folgende Anfrage wird für sich bewertet.

Der Modus :literal:`observe` behält die Redirect-Vorgaben von Guzzle und des
TYPO3 Core, die bis zu fünf Redirects folgen. Bei einem Endpunktprofil ohne
Redirects und bei :literal:`redirects.max` :literal:`0` setzt der Modus
:literal:`enforce` eine Vorgabe, die keinem Redirect folgt. Der Modus
:literal:`observe` folgt dort wie bisher, meldet aber weder diese Redirects
noch die Vorgabe; eine Anfrage, die :literal:`allow_redirects` selbst setzt,
wird beurteilt. Bei :literal:`redirects.max` von 1 bis 4 senkt der Modus
:literal:`enforce` die Vorgabe auf dieses Maximum. Der Modus
:literal:`observe` meldet dann nur die Anfragen jenseits des Maximums, jede
als :literal:`unverifiable` mit :literal:`redirect_forbidden`.

Der HTTP-Client im Service-Container von TYPO3 behält die Einstellung
:literal:`HTTP.allow_redirects`, mit der er erzeugt wurde. Ändert sie sich
danach, zum Beispiel weil der Guard sie an die Policy anpasst, folgen die
Anfragen dieses Clients der aktuellen Einstellung, auch wenn sie den früheren
Wert selbst übergeben. Der Wert :literal:`false`, den auch
:php:`sendRequest()` übergibt, wird nie ersetzt: Eine solche Anfrage folgt
keinem Redirect. Ein Client, der erzeugt wurde, als die Einstellung
:literal:`false` war, folgt deshalb weiterhin keinem.

Der Redirect einer Anfrage wird nicht beurteilt, wenn der Modus
:literal:`observe` bereits gemeldet hat, dass der Modus :literal:`enforce` die
Anfrage nicht gesendet hätte, oder wenn sich ihr Ziel nicht prüfen lässt. Eine
Meldung :literal:`unverifiable` zu einer Option, etwa zu Redirects, die der
Aufrufer bei :literal:`redirects.max` :literal:`0` setzt, hat diese Wirkung
nicht: Der Redirect wird beurteilt und kann zusätzlich gemeldet werden.

Versionen bis 0.1.5 beurteilen weniger Redirects und im Modus
:literal:`observe` keinen; siehe :ref:`security-versions`.

Public Fetch erzeugt eigene Anfragen ohne Secrets der Integration und kann
Redirects zu einem anderen öffentlichen Origin folgen; für ihn gilt dieselbe
Adresspolicy. Größe und Dauer der Antwort sind begrenzt; siehe
:ref:`api-public-fetch-limits`. PSR-18-Clients folgen keinem Redirect.

TLS-Prüfung, CA-Bundles und mTLS bleiben Transportoptionen, für die
zusätzlich die TLS-Policy gilt. HTTP Guard ersetzt keine korrekt
konfigurierten Zertifikate, keine vertrauenswürdigen CAs und keine
Secret-Verwaltung.

.. _security-proxy:

Proxys und eingehende Header
----------------------------

Ein ausdrücklich gesetzter Proxy und die Prozessvariablen
:literal:`HTTP_PROXY`, :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` und
:literal:`NO_PROXY` führen zur Ablehnung, auch wenn :literal:`NO_PROXY` das
Ziel ausnehmen würde. Der Guard liest die Prozessvariablen selbst und
übernimmt den eingehenden HTTP-Header :literal:`Proxy` nicht als
Proxykonfiguration. PHP-SAPIs können diesen Header aus :php:`$_SERVER`
entfernen; das ist ein anderer Mechanismus als die eigene Prüfung der
Prozessvariablen durch den Guard.

Eine Variable zählt nur, wenn die Umgebung des PHP-Prozesses selbst sie mit
einem nicht leeren Wert enthält. PHP-FPM listet zusätzlich die Variablen des
aktuellen Webaufrufs auf. PHP-FPM 8.2 ab 8.2.17, 8.3 ab 8.3.4 und jede Version
ab 8.4 führen dort einen eingehenden :literal:`Proxy`-Header als
:literal:`HTTP_PROXY` auf; frühere Versionen listen eine Kopie von
:php:`$_SERVER` oder :php:`$_ENV`, aus der PHP den Header entfernt. Ein
solcher Eintrag ist keine Proxyvariable, und er verdeckt auch keine
Variable des Prozesses. Ein FastCGI-Parameter :literal:`HTTPS_PROXY` oder
:literal:`NO_PROXY`, den der Webserver setzt, wirkt nur über Guzzle: Guzzle
liest beide aus :php:`$_SERVER` und macht daraus eine Proxyoption für einen
Client, dessen Konfiguration keinen Schlüssel :literal:`proxy` hat. Diese
Option lehnt der Guard mit :literal:`proxy_unsupported` ab. TYPO3 übergibt
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy']`, standardmäßig
:php:`null`, an jeden Client, den es erzeugt, und die Clients dieser
Extension übernehmen diese Konfiguration. Mit diesem Standardwert leitet
Guzzle keine Option ab, die beiden Parameter bleiben wirkungslos, und Anfragen
werden ohne Proxy gesendet. Erzeugt der Sicherheitskern einen Client ohne
die Option :literal:`proxy` oder hat eine Installation die Einstellung
entfernt, setzt Guzzle die Option, und der Guard lehnt die Anfrage ab. Public
Fetch ist davon nicht betroffen und wird ohne Proxy gesendet. Unter
reinem CGI ist jeder Anfrage-Header eine Variable des PHP-Prozesses.
Dort muss der Webserver den :literal:`Proxy`-Header entfernen; der Guard
kann beides nicht unterscheiden und lehnt die Anfrage ab.

Versionen bis 0.1.5 berücksichtigen auch die Variablen des aktuellen
Webaufrufs, die PHP-FPM auflistet; siehe :ref:`security-versions`.
