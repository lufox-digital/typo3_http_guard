.. _security:

========================
Schutzmodell und Grenzen
========================

Dieses Kapitel beschreibt das Schutzmodell von HTTP Guard für
Sicherheitsprüfung, Architektur und Betrieb: wie ein Verbindungsversuch
bewertet wird, wie DNS, Adressregeln, Redirects, TLS und Proxys
behandelt werden, welche Pfade die Extension nicht abdeckt und was der
Alpha-Status bedeutet.

.. _security-attempt:

Ein Verbindungsversuch
======================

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

Jeder native Versuch besitzt einen eigenen cURL-multi-Handler und eine
cURL-Factory ohne retained Easy-Handle-Pool. Fresh-Connect, Forbid-Reuse,
ausgeschalteter nativer DNS-Cache, feste Protokolle und fehlende externe
Sharing-Handles verhindern die Übernahme alter Route-/Verbindungszustände.
Ein versteckter SDK-Rewind-Retry kann den Terminalpfad nicht umgehen.

Jedes native Handle verlässt außerdem den prozessweiten DNS-Cache von
libcurl, den PHP 8.2 und 8.3 ohne Thread-Sicherheit für jedes Handle
einschalten. Mit libcurl 7.59.x und 7.60.x, die der Guard akzeptiert, trat
eine Adresse, die anderer curl-Code desselben Prozesses für Host und Port
zwischengespeichert hatte, an die Stelle des Pins. Ein Handle, auf dem sich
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
===========================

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
Gesamtfrist für Anwendung und HTTP. SDK-Timeouts beginnen nicht als
allgemeiner Resolver-Abbruchvertrag. Ein eigener Resolver ist eine
vertrauenswürdige interne Erweiterung und muss dieselbe vollständige,
begrenzt überprüfbare Antwortsemantik erfüllen.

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
==============================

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
1 bis 4 meldet das Terminal das Standardmaximum von fünf eines Clients, der
es behält, als :literal:`unverifiable` mit :literal:`redirect_forbidden`.
Der Redirect eines Requests wird nicht beurteilt, wenn die Policybewertung
seines Ziels den Request ablehnt oder ihn nicht prüfen kann: Der Modus
:literal:`enforce` hätte diesen Request nicht gesendet, und seine Ablehnung ist
bereits gemeldet. Eine Meldung :literal:`unverifiable` zu einer Option, etwa zu
Redirects, die der Aufrufer bei :literal:`redirects.max` 0 setzt, hat diese
Wirkung nicht: Der Redirect wird beurteilt und kann zusätzlich gemeldet werden.

Public Fetch verwendet eigene Requests ohne Integrationsgeheimnisse und kann
öffentliche Originwechsel unter derselben Adresspolicy gestatten. PSR-18
bleibt ohne Redirect-Folgen.

TLS-Verifikation, CA-Bundles und mTLS bleiben Transportoptionen unter der
zusätzlichen TLS-Policy. HTTP Guard ist kein Ersatz für korrekt konfigurierte
Zertifikate, CA-Trust oder Secretverwaltung.

.. _security-proxy:

Proxy und eingehende Header
===========================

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
==============================

Geschützt sind der registrierte Core-RequestFactory-Pfad nach Aktivierung
und die gebundenen Clients der Guard-Factories. Bei widersprüchlichen
Middlewarepositionen oder ABI-/Versionskonflikten wird der geschützte
Pfad ausdrücklich abgelehnt. Bestehende Core-Kontextrestriktionen bleiben
kumulativ. Eine flache Legacy-Hostliste für Vault erteilt dem öffentlichen
Core-Client keine privaten Rechte.

Die Extension kann keine beliebige PHP-Codeausführung einschließen.
Folgende Pfade sind nicht abgedeckt. Sie benötigen eine eigene
Integration oder eine Netzwerkmaßnahme:

* Frühe Bootstrap-Aufrufe vor der Registrierung.
* Unabhängige Guzzle-Clients, zum Beispiel ein mit
  :php:`new \GuzzleHttp\Client()` erzeugter Client, fremde SDKs mit
  eigenem HTTP-Stack, direkte cURL- oder Socketaufrufe.
* PHP-Stream-Funktionen, die eine URL erhalten, etwa
  :php:`file_get_contents()`, :php:`fopen()` oder :php:`copy()`.
* SOAP-Clients und andere Bibliotheken mit eigenem Transport.
* Ein requesteigener Guzzle-Handler, der den Stack bereits vor dem ersten
  Middlewareeintritt ersetzt.
* Verbindungen mit anderen Protokollen als HTTP und HTTPS, zum Beispiel
  für E-Mail, Datenbanken, FTP, SFTP, SSH, LDAP oder Redis; auf dem
  geschützten Pfad wird eine URL mit anderem Schema mit
  :literal:`scheme_forbidden` abgelehnt.
* Eingehende PSR-15-Middleware und sonstige nicht ausgehende HTTP-Verarbeitung.
* Vault ohne den bewussten optionalen Adapterpatch.

Unabhängige Clients, cURL, Sockets und PHP-Stream-Funktionen
hinterlassen kein Entscheidungsereignis. Wie sich diese Lücken schließen
lassen, beschreibt :ref:`admin-pitfalls-coverage`.

Der Guard entscheidet, wohin sich eine Anfrage verbinden darf. Er
begrenzt weder die Größe einer Antwort noch die Gesamtdauer einer
Anfrage; :literal:`timeout` und :literal:`connect_timeout` setzen, siehe
:ref:`admin-pitfalls-network`. Er führt keine Statistik: Zähler
existieren nur im Speicher eines PHP-Prozesses; siehe
:ref:`operations-events-counters`.

Rohe URI-Informationen können bereits vor PSR-18 verloren gehen; die genaue
Kompositionspflicht steht unter :ref:`api-raw-uri`. Policy-Snapshots werden
nicht automatisch in alten Workern aktualisiert; siehe
:ref:`operations-changes`. Beobachtungsmodus, Offline-Prüfung und
Agentenreview sind keine alternative Durchsetzung am echten Transport.

.. _security-alpha:

Alpha-Freigabe
==============

Version 0.1.5 ist eine Alpha-Version zur Erprobung. Für die vom Nutzer
freigegebene Alpha-Entwicklung gelten unabhängige Agentenreviews, behobene
Befunde und erfolgreiche einschlägige Prüfungen. Eine zusätzliche menschliche
Freigabe oder ein Betreiberpilot ist dafür nicht erforderlich. Keines von
beiden wird als abgeschlossen dargestellt. Für die Bewertung eines
Produktivbetriebs bleiben beide Empfehlungen. Der genaue Prüfstand steht
unter :ref:`assessment-reconciliation`.
