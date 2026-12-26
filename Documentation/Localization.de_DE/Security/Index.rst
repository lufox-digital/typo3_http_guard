.. _security:

=======================
Schutzmodell und Grenzen
=======================

.. _security-attempt:

Ein Verbindungsversuch
=====================

Die äußere Grenze prüft Authority, Kontext, erlaubte Optionen und die
Registryposition. Danach erreicht jeder neue SDK-Leaf-Versuch das letzte
Guard-Terminal. Dort wird die Policy frisch bewertet. Ein ungültiger
Kandidat verwirft die gesamte Adressemenge. Erst beim Fortschritt des
Versands entsteht der native Transfer; nach DNS-/Body-Vorbereitung werden
Profilgültigkeit und Plan nochmals geprüft.

Die genehmigten Adressen werden mit :literal:`CURLOPT_RESOLVE` vollständig
an den Host gebunden. URL-Authority und Hostname bleiben für Host-Header,
TLS-SNI und Zertifikatsprüfung erhalten. Es gibt keinen ungebundenen
DNS-/Stream-/Default-Handler-Ersatz, wenn Pinning oder Verbindungsaufbau
fehlschlagen.

Die Request-Option :literal:`force_ip_resolve` wählt unter diesen Adressen
aus. Der Guard wendet sie an, bevor er die Adressen bindet, und gibt sie
nicht an libcurl weiter, das von 7.86.0 bis 8.19.0 einen Pin ohne Adresse
der gewählten Familie verwirft und stattdessen den System-Resolver fragt.
Ohne genehmigte Adresse dieser Familie lehnt der Modus enforce den Request mit
:literal:`resolution_unverified` ab, bevor etwas gesendet wird. Der Modus
observe meldet ihn als :literal:`unverifiable` und sendet ihn. Beides gilt auch
für eine IP-Adresse in der URL.

Mit einem libcurl ohne IPv6-Unterstützung wird ein Request, dessen genehmigte
Adressen alle IPv6-Adressen sind, mit :literal:`transport_unsupported`
abgelehnt. Ein solches libcurl kann sich nicht mit ihnen verbinden, und vor
7.78.0 verwirft es den Pin und fragt stattdessen den System-Resolver. Der Modus
observe sieht diese Ablehnung nicht vorher und meldet :literal:`allow`.

Jeder native Versuch besitzt einen eigenen cURL-multi-Handler und eine
cURL-Factory ohne retained Easy-Handle-Pool. Fresh-Connect, Forbid-Reuse,
ausgeschalteter nativer DNS-Cache, feste Protokolle und fehlende externe
Sharing-Handles verhindern die Übernahme alter Route-/Verbindungszustände.
Ein versteckter SDK-Rewind-Retry kann den Terminalpfad nicht umgehen.

Jedes native Handle verlässt außerdem den prozessweiten DNS-Cache von
libcurl, den PHP 8.2 und 8.3 ohne Thread-Sicherheit für jedes Handle
einschalten. Mit libcurl 7.59.x und 7.60.x, die der Guard akzeptiert, würde
ein Eintrag, den ein früherer curl-Request desselben Prozesses dort für Host
und Port hinterlassen hat, den Pin verdrängen. Ein Handle, auf dem sich
die Option nicht setzen lässt, wird mit :literal:`transport_unsupported`
abgelehnt. libcurl 7.61.0 ersetzt einen solchen Eintrag durch den Pin, ab
7.62.0 schaltet die Option keinen gemeinsamen Cache mehr ein, und PHP 8.4
ignoriert sie.

Abbruch, Callbackfehler und Transportfehler räumen die Ressourcen des
zugehörigen Versuchs auf. Ein Policyfehler widerruft den betreffenden
Aufruf, selbst wenn eine fremde Retry-Entscheidung unkritisch erneut senden
wollte. Reguläre Netzwerk-Retries benötigen einen neuen Policyplan.

.. _security-dns:

DNS und statische Auflösung
==========================

Der Defaultresolver fragt A, AAAA und CNAME für den exakten absoluten
FQDN ab. Er nutzt weder NSS noch Suchdomain-Erweiterungen oder
:file:`/etc/hosts` als stillen Ersatz. Statische Hosts sind ausschließlich
die expliziten Einträge der Policy.

Der DNS-Wire-Backend verwendet numerische, vertrauenswürdige Nameserver aus
:file:`/etc/resolv.conf`. Diese Datei wird erst bei der ersten DNS-Anfrage
gelesen. Bis zu drei Nameserver sind erlaubt. Bekannte Zeilen wie
:literal:`search`, :literal:`domain`, :literal:`options` und
:literal:`sortlist` werden erkannt, ihre Such-/NSS-Wirkung aber nicht
übernommen; unbekannte Serverkonfiguration wird abgelehnt.

UDP-Antworten werden auf Transaktions-ID, Frage, RCODE, Typen, Längen und
Kompressionsgrenzen geprüft. Bei gesetztem TC-Bit wird derselbe Query über
TCP mit Längenpräfix innerhalb derselben Queryfrist wiederholt. Eine erneut
abgeschnittene, widersprüchliche, leere oder unvollständige Antwort wird
nicht akzeptiert. Die CNAME-Kette wird vollständig bis zur terminalen
Adresse verfolgt und begrenzt.

Die Defaultfrist beträgt eine Sekunde je Nameserver und Query. Bei drei
Nameservern, neun Namen in der maximalen CNAME-Kette und drei Querytypen
kann die sequenzielle Auflösung theoretisch bis zu 81 Sekunden benötigen,
zuzüglich lokalem Verwaltungsaufwand. Dies ist keine zugesicherte
Gesamtfrist für Anwendung und HTTP. SDK-Timeouts brechen eine
Namensauflösung nicht ab, und eine Namensauflösung während eines laufenden
Transfers zählt zu dessen Timeouts; siehe :ref:`api-concurrency`. Ein
eigener Resolver ist eine vertrauenswürdige interne Erweiterung und muss
dieselbe vollständige, begrenzt überprüfbare Antwortsemantik erfüllen.

Positive DNS-Memo-Einträge gelten höchstens fünf Sekunden und nie länger
als die kleinste verbleibende TTL der benutzten Kette. Auch ein Memo-Treffer
passiert die Adress-, Betreiber-, Profil- und Ablaufprüfung des verwendeten
Policy-Snapshots.

.. _security-addresses:

Adressregeln
============

Adressen werden binär ausgewertet, einschließlich CIDR-Grenzen und
IPv4-mapped IPv6. Nicht öffentliche oder besondere Netze sind in der
Standardpolicy gesperrt. Die Regeln basieren auf versionierten IANA-Registern
und zusätzlichen fest dokumentierten Metadaten-Sperren. Link-Local,
Multicast, Dokumentations-/reservierte Bereiche und Metadatenziele erhalten
keine allgemeine Endpoint-Ausnahme.

Enge private RFC1918-, ULA- und CGNAT-Netze sowie einzeln freigegebenes
Loopback können für gebundene Clients genehmigt werden. Betreiber-Sperren
bleiben vorrangig. Die genaue Ausnahmekonfiguration steht unter
:ref:`configuration-endpoints`.

Die ausgelieferten Regeln und die Quellen-/Hashmetadaten liegen unter
:file:`Resources/Private/HttpGuard/data/security-corpus/`. Eine Änderung
dieser Regeln ist ein Policyupdate mit neuer Revision und erneuter
Regression-/Wire-Prüfung; sie gehört nicht in eine spontane Laufzeitfreigabe.

.. _security-redirects:

Redirects, Credentials und TLS
=============================

Response-Middleware darf eine Location verändern; die Guard-Grenze prüft
die tatsächliche Location danach und vor dem SDK-Folgeversand. Gewöhnliche
Requests bleiben auf derselben Origin und dürfen kein HTTPS auf HTTP
herabstufen. Dies gilt auch für 307/308 mit erhaltener Methode und Body.
Ein Profil kann Redirects ganz verbieten.

Die Guard-Grenze beurteilt jede Antwort, der die installierte
Guzzle-Hauptversion folgen würde. Guzzle 7 folgt jeder 3xx-Antwort mit
Location-Header, auch 300, 304, 305 und nicht zugewiesenen 3xx-Codes.
Guzzle 8 folgt nur 301, 302, 303, 307 und 308; jede andere 3xx-Antwort
erhält der Aufrufer ohne weiteren Request zurück.

Folgt Guzzle gar keinem Redirect, beurteilt die Grenze keine Antwort: wenn
:literal:`allow_redirects` ausgeschaltet ist oder sein Maximum 0 oder null
beträgt. Public Fetch übergibt :literal:`redirects.max` als Maximum. Im Modus
:literal:`enforce` übergeben vom Kernel gebaute Clients, die keine eigenen
Redirects festlegen, dieses Maximum ebenfalls und folgen für einen Endpoint,
dessen Profil Redirects verbietet, keinem Redirect; mit
:literal:`redirects.max` 0 schalten die Core-Vorgaben von TYPO3 Redirects
aus. Eine Redirect-Antwort erreicht den Aufrufer dann unverändert.

Im Modus :literal:`observe` beurteilt die Grenze dieselben Antworten, lehnt
aber keine ab: Jede, die der Modus :literal:`enforce` ablehnen würde, meldet
sie als :literal:`would_deny` mit :literal:`redirect_forbidden`. Ob der
Redirect befolgt wird, bleibt Guzzle überlassen, das den Request weiterhin
beenden kann, etwa bei der Höchstzahl der Redirects oder in einem Callback der
Anwendung. Ein folgender Request wird für sich bewertet. Der
Modus observe behält die Redirect-Vorgaben von Guzzle und des TYPO3 Core,
die bis zu fünf Redirects folgen. Wo der Modus :literal:`enforce` eine
Vorgabe setzt, die keinem Redirect folgt, für ein Endpoint-Profil ohne
Redirects oder mit :literal:`redirects.max` 0, folgt der Modus observe wie
bisher, meldet aber weder diese Redirects noch die Vorgabe; ein Request, der
eigene Redirects festlegt, wird beurteilt. Mit :literal:`redirects.max` von
1 bis 4 senkt der Modus :literal:`enforce` die Vorgabe auf dieses Maximum. Der
Modus observe meldet dann nur die Anfragen jenseits des Maximums, jede als
:literal:`unverifiable` mit :literal:`redirect_forbidden`.
Der Redirect einer Anfrage wird nicht beurteilt, wenn der Modus observe bereits
gemeldet hat, dass der Modus :literal:`enforce` die Anfrage nicht gesendet
hätte, oder wenn sich ihr Ziel nicht prüfen lässt. Eine Meldung
:literal:`unverifiable` zu einer Option, etwa zu
Redirects, die der Aufrufer bei :literal:`redirects.max` 0 setzt, hat diese
Wirkung nicht: Der Redirect wird beurteilt und kann zusätzlich gemeldet werden.

Public Fetch verwendet eigene Requests ohne Integrationsgeheimnisse und kann
öffentliche Originwechsel unter derselben Adresspolicy gestatten. Größe und
Dauer der Antwort sind begrenzt, siehe :ref:`api-public-fetch-limits`. PSR-18
bleibt ohne Redirect-Folgen.

TLS-Verifikation, CA-Bundles und mTLS bleiben Transportoptionen unter der
zusätzlichen TLS-Policy. HTTP Guard ist kein Ersatz für korrekt konfigurierte
Zertifikate, CA-Trust oder Secretverwaltung.

.. _security-proxy:

Proxy und eingehende Header
==========================

Explizite Proxyrouten und echte HTTP-/HTTPS-/ALL-/NO_PROXY-Prozessvariablen
werden abgelehnt, auch bei einem vermuteten NO_PROXY-Treffer. Dabei liest
der Guard Prozessvariablen lokal und übernimmt nicht den eingehenden
:literal:`Proxy`-HTTP-Header als vertrauenswürdige Proxykonfiguration.
PHP-SAPIs können diesen Header in :php:`$_SERVER` entfernen; eine solche
SAPI-Bereinigung und die unabhängige Prozessprüfung sind unterschiedliche
Mechanismen.

Eine Variable zählt nur, wenn die Umgebung des PHP-Prozesses selbst sie mit
einem nicht leeren Wert enthält. PHP-FPM listet zusätzlich die Variablen des
aktuellen Requests auf. PHP-FPM 8.2 ab 8.2.17, 8.3 ab 8.3.4 und jede Version
ab 8.4 führen dort einen eingehenden :literal:`Proxy`-Header als
:literal:`HTTP_PROXY` auf; frühere Versionen listen eine Kopie von
:php:`$_SERVER` oder :php:`$_ENV`, aus der PHP den Header entfernt. Ein
solcher Eintrag ist keine Proxyvariable, und er verbirgt auch keine des
Prozesses. Ein FastCGI-Parameter :literal:`HTTPS_PROXY` oder
:literal:`NO_PROXY`, den der Webserver setzt, wirkt nur über Guzzle: Guzzle
liest beide aus :php:`$_SERVER` und macht daraus eine Proxyoption für einen
Client, dessen Konfiguration keinen Schlüssel :literal:`proxy` hat. Diese
Option lehnt der Guard mit :literal:`proxy_unsupported` ab. TYPO3 übergibt
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy']`, standardmäßig null, an
jeden Client, den es erzeugt, und die Clients dieser Extension übernehmen
diese Konfiguration. Mit diesem Standard leitet Guzzle keine Option ab, die
beiden Parameter bleiben wirkungslos, und Requests gehen ohne Proxy hinaus.
Ein vom Kernel gebauter Client ohne Option :literal:`proxy` oder eine
Installation, die die Einstellung entfernt hat, erhält die Option und die
Ablehnung. Unter klassischem CGI ist jeder Request-Header eine Variable des
PHP-Prozesses. Dort muss der Webserver den :literal:`Proxy`-Header entfernen;
der Guard kann beides nicht unterscheiden und lehnt den Request ab.

.. _security-coverage:

Abdeckung und Vertrauensgrenze
=============================

Geschützt sind der registrierte Core-RequestFactory-Pfad nach Aktivierung, der
HTTP-Client, den TYPO3 in seinem Container als
:php:`Psr\Http\Client\ClientInterface` und :php:`GuzzleHttp\ClientInterface`
anbietet, und die gebundenen Clients der Guard-Factories. Den Client des
Containers teilen sich alle Services eines Prozesses. Er behält die Handler, die
bei seiner Erzeugung registriert sind, schlägt die des Guards aber bei jedem
Request nach. Fehlen die Handler des Guards in :literal:`HTTP.handler`, lehnt
der Modus enforce einen Request der Factory oder dieses Clients mit
:literal:`configuration_invalid` ab. Die Modi observe und disabled senden ihn,
und der Modus observe meldet ihn als :literal:`would_deny`. Ändert sich die
TYPO3-Einstellung :literal:`HTTP.allow_redirects`, nachdem dieser Client erzeugt
wurde, zum Beispiel weil der Guard sie an die Policy anpasst, erhält ein
Request, der den früheren Wert selbst übergibt, die aktuelle Einstellung. Die
Policy begrenzt und beurteilt seine Redirects weiterhin. Der Wert
:literal:`false`, den auch :php:`sendRequest()` übergibt, wird nie ersetzt: Ein
solcher Request folgt keinem Redirect. Ein Client, der erzeugt wurde, als die
Einstellung :literal:`false` war, folgt deshalb weiterhin keinem. Fügt eine
andere Extension nach dem Boot einen Handler vor oder hinter denen des Guards
hinzu, lehnt die Factory jeden Request in jedem Modus ab; für den Client des
Containers ist das dasselbe wie fehlende Handler. Bei ABI- und
Versionskonflikten wird der geschützte Pfad ausdrücklich abgelehnt. Bestehende
Core-Kontextrestriktionen bleiben kumulativ. Eine flache Legacy-Hostliste für
Vault erteilt dem öffentlichen Core-Client keine privaten Rechte.

Im Modus enforce sendet der letzte Handler des Guards den Request selbst, daher
läuft ein Handler dahinter nicht. Code, der dem Stack eines Clients mit
:php:`push()` einen Handler hinzufügt, etwa um jeden Request zu signieren oder
zu loggen, setzt ihn dorthin. In den Modi observe und disabled läuft ein solcher
Handler und kann den Request ändern, nachdem der Guard ihn beurteilt hat.
Stattdessen ist er mit :php:`before('nr/http-guard-terminal', ...)` oder
:php:`unshift()` hinzuzufügen.

Die Extension kann keine beliebige PHP-Codeausführung einschließen.
Folgende Pfade benötigen eine eigene Integration:

* Frühe Bootstrap-Aufrufe vor der Registrierung. Der Guard registriert seine
  Handler in einem Listener für
  :php:`TYPO3\CMS\Core\Core\Event\BootCompletedEvent`. Der Listener einer anderen
  Extension für dasselbe Event kann vorher laufen: Sendet er Requests, braucht er
  den Eintrag :literal:`after: 'nr-http-guard/register'`. Im Modus enforce lehnen
  die geschützte RequestFactory und der HTTP-Client des Containers frühere
  Aufrufe mit :literal:`configuration_invalid` ab. In den Modi observe und
  disabled werden sie gesendet, und der Modus observe meldet sie als
  :literal:`would_deny`.
* Requests, die TYPO3 aus seinem Failsafe-Container sendet, mit dem das
  Install-Tool und einige Befehle starten. TYPO3 lädt dort keine Extension, daher
  sendet sie die RequestFactory von TYPO3 selbst.
* Clients, die weder aus der RequestFactory noch aus dem Container stammen, etwa
  ein Client, den Code mit der Client-Factory des Core erzeugt. Sie behalten die
  Handler, die dann registriert sind, und bleiben daher ungeschützt, wenn sie
  vor der Registrierung entstehen oder nachdem eine Extension das ganze Array
  :literal:`HTTP.handler` ersetzt hat. Eine Extension muss stattdessen einen
  eigenen Schlüssel im Array ergänzen. Dasselbe gilt für einen Client im
  Container, den ein Projekt mit einer eigenen Factory oder mit einer Expression
  erzeugt.
* Ein Client, aus dessen Stack Code den letzten Handler des Guards mit
  :php:`remove('nr/http-guard-terminal')` entfernt hat. Er sendet ohne den Guard
  und ohne Meldung, auch im Modus enforce. Beim Client des Containers betrifft
  das jeden Service des Prozesses.
* Eine RequestFactory der Klasse des Core. Code erhält sie von
  :php:`new RequestFactory()` und von einer eigenen Unterklasse jederzeit, von
  :php:`GeneralUtility::makeInstance()` mit einem Argument, bevor TYPO3 HTTP
  Guard lädt, zum Beispiel in einer :file:`ext_localconf.php`. Nur die
  registrierten Handler schützen sie. In jedem Modus sendet sie ohne den Guard
  vor der Registrierung, nachdem eine Extension das ganze Array
  :literal:`HTTP.handler` ersetzt hat, und immer mit einer Client-Factory, die
  die Handler auslässt.
* Eine Klasse, die ein Projekt im Container an die Stelle der
  :php:`GuzzleClientFactory` des Core setzt. Der Guard vertraut ihr. Lassen ihre
  Clients die Handler aus, die TYPO3 konfiguriert, prüft in keinem Modus etwas
  die Requests der RequestFactory und des Clients im Container;
  :literal:`http-guard:doctor` meldet dann :literal:`configuration_invalid`.
* Unabhängige Guzzle-Clients, fremde SDKs, direkte cURL- oder Socketaufrufe.
* PHP-Funktionen, die selbst eine URL öffnen, etwa :php:`file_get_contents()`.
  :php:`GeneralUtility::getUrl()` von TYPO3 ruft diese Funktion für jede URL
  auf, deren Schema nicht kleingeschrieben ist, zum Beispiel :literal:`HTTP://`,
  und für eine URL hinter einem Stream-Wrapper, zum Beispiel
  :literal:`compress.zlib://http://`. Ein solcher Request wird weder geprüft
  noch geloggt. Code, der URLs von anderen erhält, ruft stattdessen die
  RequestFactory auf, die jede Schreibweise prüft. Braucht keine Extension URLs
  in den Dateifunktionen von PHP, in der PHP-Konfiguration
  :literal:`allow_url_fopen = 0` setzen, was alle diese Requests unterbindet.
* Die Request-Option :literal:`sink` mit der URL eines anderen Stream-Wrappers,
  zum Beispiel :literal:`sftp://` von phpseclib oder :literal:`ssh2.sftp://`.
  Guzzle öffnet sie wie eine Datei. Im Modus :literal:`enforce` verweigert der
  Guard dort nur FTP-URLs.
* Ein requesteigener Guzzle-Handler, der den Stack bereits vor dem ersten
  Middlewareeintritt ersetzt.
* Eingehende PSR-15-Middleware und sonstige nicht ausgehende HTTP-Verarbeitung.
* Vault ohne den bewussten optionalen Adapterpatch.

Verbindungen, die kein HTTP sprechen, sind nur abgedeckt, wenn der Code sie
über die Verbindungs-Factory für ein konfiguriertes Verbindungsprofil
bezieht; siehe :ref:`connections`. Anderer FTP-, SSH- und Socket-Code bleibt
außerhalb des Guards.

Rohe URI-Informationen können bereits vor PSR-18 verloren gehen; die genaue
Kompositionspflicht steht unter :ref:`api-raw-uri`. Policy-Snapshots werden
nicht automatisch in alten Workern aktualisiert; siehe
:ref:`operations-changes`. Beobachtungsmodus, Offline-Prüfung und
Agentenreview sind keine alternative Durchsetzung am echten Transport.

.. _security-alpha:

Alpha-Freigabe
==============

Version 0.2.0 ist eine Alpha-Version zur Erprobung. Für die vom Nutzer
freigegebene Alpha-Entwicklung gelten unabhängige Agentenreviews, behobene
Befunde und erfolgreiche einschlägige Prüfungen. Eine zusätzliche menschliche
Freigabe oder ein Betreiberpilot ist dafür nicht erforderlich. Keines von
beiden wird als abgeschlossen dargestellt. Für die Bewertung eines
Produktivbetriebs bleiben beide Empfehlungen. Der genaue Prüfstand steht
unter :ref:`assessment-reconciliation`.
