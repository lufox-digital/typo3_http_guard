.. _changelog:

=========
Changelog
=========

Die Änderungen von HTTP Guard nach Version, die neueste zuerst.
Änderungen, die noch nicht veröffentlicht sind, stehen unter
:ref:`changelog-unreleased`.

.. _changelog-unreleased:

Unveröffentlicht
================

Der Befehl :literal:`typo3 setup` läuft in einem neuen Projekt durch, das
diese Extension bereits enthält. In jedem Release von 0.1.0 bis 0.1.5 brach er
unter TYPO3 13.4 und 14.3 mit :literal:`configuration_invalid` ab, weil er den
Bootvorgang zweimal in einem Prozess abschließt und der Guard seine eigene
Registrierung für eine fremde hielt. Bei einem wiederholten Boot behält der
Guard seine Registrierung, wenn seine beiden Handler die selbst registrierten
sind, die Policy unverändert ist und die übrigen Handler und die
:php:`RequestFactory` gültig sind. In jedem anderen Fall lehnt er weiterhin
mit :literal:`configuration_invalid` ab.

Die Guard-Grenze beurteilt jede Redirect-Antwort, der die installierte
Guzzle-Hauptversion folgt. Guzzle 7 folgt jeder 3xx-Antwort mit
Location-Header, auch 300, 304, 305 und nicht zugewiesenen Codes; die Grenze
beurteilte bisher nur 301, 302, 303, 307 und 308. Eine solche Antwort konnte
zu einem anderen Origin führen, von HTTPS auf HTTP wechseln oder ein
Endpunktprofil ohne Redirects umgehen. Die Adresspolicy galt für die folgende
Anfrage weiterhin. Guzzle 8 folgt nur diesen fünf Statuscodes und war nicht
betroffen.

Folgt Guzzle keinem Redirect, weil das Maximum 0 ist, beurteilt die Grenze die
Redirect-Antwort nicht mehr, und der Aufrufer erhält sie unverändert. Das gilt
für Public Fetch und im Modus :literal:`enforce` für Clients, die der
Sicherheitskern mit :literal:`redirects.max` 0 erzeugt. Bisher lehnte die
Grenze eine solche Antwort mit dem Status 301, 302, 303, 307 oder 308 mit
:literal:`redirect_forbidden` ab, wenn das Profil Redirects verbietet oder
wenn ihre Location keine einzelne verwendbare URL war, von HTTPS auf HTTP
wechselte oder außerhalb von Public Fetch zu einem anderen Origin führte,
obwohl Guzzle ihr nicht gefolgt wäre.

Im Modus :literal:`observe` meldet die Grenze eine Redirect-Antwort, die der
Modus :literal:`enforce` ablehnt, als :literal:`would_deny` mit
:literal:`redirect_forbidden`; ob die Anfrage dem Redirect folgt, entscheidet
Guzzle. Bisher beurteilte der Modus :literal:`observe` keinen Redirect, sodass
ein solcher Redirect nur als erlaubte Anfragen sichtbar war. Der Modus
:literal:`observe` behält die Redirect-Vorgaben von Guzzle und des TYPO3 Core.
Bei einem Endpunktprofil ohne Redirects und bei :literal:`redirects.max` 0
ersetzt der Modus :literal:`enforce` diese Vorgabe durch eine, die keinem
Redirect folgt. Der Modus :literal:`observe` kennzeichnet sie dort nur mit
einem zusätzlichen Schlüssel, behält ihre Werte und folgt wie bisher; die
Redirects, denen er mit dieser Vorgabe folgt, werden nicht gemeldet, ebenso
wenig die Vorgabe selbst. Eine Anfrage, die eigene Redirects festlegt, wird
beurteilt. Der Redirect einer Anfrage, deren Ziel die Policy ablehnt oder
nicht prüfen kann, wird ebenfalls nicht beurteilt, weil der Modus
:literal:`enforce` die Anfrage nicht gesendet hätte. Siehe
:ref:`security-redirects`.

Code, der während der Vorbereitung eines Transfers läuft, darf über denselben
Client eine eigene geschützte Anfrage senden: ein Resolver, ein
Decision-Reporter, ein Log-Writer oder ein Body-Stream der Anfrage, der
während der Vorbereitung gelesen wird. Der wartende Transfer wird genau einmal
vorbereitet und gesendet; bisher trat die verschachtelte Anfrage erneut in ihn
ein, sodass er ein zweites Mal aufgelöst und vorbereitet wurde. Mit einem
Resolver, Decision-Reporter oder Log-Writer konnte er dann ein zweites Mal
gesendet werden, auch nachdem sein erster Versand beendet war; ein Body-Stream
wurde zweimal gelesen, der Transfer aber einmal gesendet. Verschachtelte
Anfragen aus :literal:`on_headers`, :literal:`on_trailers`,
:literal:`progress` und :literal:`on_stats` waren nicht betroffen. Ein
Transfer, auf den synchron gewartet wird, während einer seiner Callbacks
:literal:`on_headers`, :literal:`on_trailers`, :literal:`progress` oder
:literal:`on_stats` läuft, schlägt mit einer :php:`LogicException` fehl und
wird abgebrochen, statt in einer Endlosschleife zu hängen. Wartet Code aus der
Vorbereitung des Transfers synchron auf denselben Transfer, schlägt das nun
ebenso fehl, und der Transfer wird nie gesendet. **Das ist eine inkompatible
Änderung:** Ein solches Warten bereitete den Transfer ein zweites Mal vor,
wodurch er zweimal gesendet werden konnte, und gab dann seine Antwort zurück
oder scheiterte, wenn der Code bei jedem Aufruf wartete, mit der
:php:`RejectionException` der Promise-Bibliothek. Die Antwort in
:php:`$promise->then()` verarbeiten oder erst warten, wenn Resolver, Reporter,
Log-Writer oder Body-Stream fertig sind; Code an diesen Stellen, der selbst
eine HTTP-Antwort braucht, kann eine eigene geschützte Anfrage senden. Diese
Anfrage nutzt denselben Resolver, Reporter und Log-Writer, die für sie keine
weitere Anfrage senden dürfen. Diese Prüfung erfasst kein zweites Warten auf
ein Promise, auf das bereits gewartet wird: Ruft der Aufrufer
:php:`$promise->wait()` auf und wartet Code innerhalb dieses Transfers auf
dasselbe Promise, beendet die Promise-Bibliothek wie bisher jedes dieser
Warten mit einer :php:`RejectionException`, und die Anfrage wird unter
Umständen trotzdem gesendet. Ein Warten aus einer Methode eines vom Aufrufer
übergebenen Body- oder Sink-Streams, die der native Handler aufruft, während
er läuft, wird weiterhin nicht erkannt, ebenso wenig mit Guzzle 8 ein Warten
aus einer vom Aufrufer übergebenen PSR-17-:literal:`response_factory`; ein
Body der Anfrage, der während der Vorbereitung gelesen wird, fällt unter die
Prüfung. Ein Transfer bleibt registriert, bis sein Abbruch abgeschlossen ist;
lief während des Abbruchs einer seiner Callbacks und sendete eine geschützte
Anfrage, wurde das native Handle bisher innerhalb des Abbruchs freigegeben.
Dringt während eines synchronen Wartens ein Fehler aus der
Promise-Warteschlange nach außen, wird der Transfer abgebrochen, auf den
gewartet wird; bisher warf das Warten den Fehler, während der Transfer mit
offenem nativem Handle bis zu einem späteren Tick registriert blieb. Mit
:literal:`guzzlehttp/promises` vor 2.6.2 und 3.1.2, das Composer weiterhin
zulässt, verursacht ein Promise-Callback, der sein eigenes Promise abbricht
oder darauf wartet, einen solchen Fehler. Er beendet den Transfer, der in
diesem Moment läuft oder auf den gewartet wird, auch wenn der fehlgeschlagene
Callback zu einem anderen gehört. Siehe :ref:`api-nested-requests`.

Eine Ablehnung, die der Guard selbst im nativen Handler auslöst, wird als
:literal:`deny` gemeldet: die Prüfung der verbundenen Adresse nach einer
Antwort und die Ablehnung eines zweiten nativen Handles, wenn Guzzle einen
Transfer wiederholt. Bisher scheiterte die Anfrage mit der
:php:`PolicyException`, gemeldet wurde aber nur seine Entscheidung
:literal:`allow`. Eine :php:`PolicyException`, die ein Callback des Aufrufers
in einen laufenden Transfer wirft, ergibt kein Ereignis dieses Transfers. Vor
Guzzle 7.17.5 drang eine solche Exception aus :literal:`progress`, einem
gestreamten Body der Anfrage oder einem Sink aus dem nativen Tick nach außen,
was ein :literal:`deny` ergab. Eine Middleware zwischen den beiden Schichten
des Guards, die synchron auf die Anfrage wartet, kann zwei Logereignisse für
eine Ablehnung verursachen, bei der Prüfung der aufgelösten Adresse wie
bisher.

Ein Transfer, den eine Ablehnung durch die Policy vor dem Senden stoppt, etwa
mit :literal:`proxy_unsupported`, wird abgeschlossen, bevor die Ablehnung
gemeldet wird. Schlug diese Meldung bisher fehl, etwa in einer Clock, die der
Aufrufer übergeben hat, blieb der Transfer offen, und der Fehler beendete das
synchrone Warten auf den Transfer, auf den der Aufrufer gerade wartete. Siehe
:ref:`operations-reasons`.

Die Request-Option :literal:`force_ip_resolve` wählt unter den genehmigten
Adressen aus, bevor die Verbindung gepinnt wird. Hat der Host keine genehmigte
Adresse der gewählten Familie, wird der Request mit
:literal:`resolution_unverified` abgelehnt. Die Option ging an libcurl, das von
7.86.0 bis 8.19.0 einen :literal:`CURLOPT_RESOLVE`-Pin ohne Adresse dieser
Familie verwirft und stattdessen den System-Resolver fragt. Enthielt die
DNS-Antwort nur die andere Familie, konnte ein geschützter Request so an eine
Adresse gehen, die die Policy nie genehmigt hatte; die Prüfung der verbundenen
Adresse lehnte ihn erst nach dem Versand ab, und nur wenn das Ziel antwortete.
Sie erfasst nun auch eine Verbindung ohne Antwort. Betroffen sind 0.1.0 bis 0.1.5,
sofern die Option gesetzt ist, für einen Request oder mit
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['force_ip_resolve']` für alle. Der
Observe-Modus meldet einen solchen Request als :literal:`unverifiable`. Siehe
:ref:`security-attempt`.

Jedes native Handle schaltet den prozessweiten DNS-Cache von libcurl aus. PHP
8.2 und 8.3 ohne Thread-Sicherheit schalten ihn für jedes Handle ein, und
libcurl 7.59.x und 7.60.x, die der Guard akzeptiert, behielten dann eine
Adresse, die anderer curl-Code desselben Prozesses für Host und Port
zwischengespeichert hatte, statt des :literal:`CURLOPT_RESOLVE`-Pins. Eine
geschützte Anfrage konnte so an eine Adresse gehen, die die Policy nie
genehmigt hatte; die Prüfung der verbundenen Adresse lehnte sie erst nach dem
Versand ab. Ein Handle, auf dem sich die Option nicht setzen lässt, wird mit
:literal:`transport_unsupported` abgelehnt. libcurl ab 7.61.0 war nicht
betroffen. Siehe :ref:`security-attempt`.

Im Modus :literal:`enforce` lehnt die :php:`RequestFactory` von TYPO3 eine
Anfrage mit :literal:`configuration_invalid` ab, wenn die beiden Handler des
Guards nicht an ihrem Platz sind. Eine Extension, die nach dem Start von TYPO3
das ganze Array :literal:`HTTP.handler` ersetzt, entfernt damit auch die Handler
des Guards, zum Beispiel wenn irgendeine Extension aktiviert wird und jede
:file:`ext_localconf.php` noch einmal läuft. In jedem Release von 0.1.0 bis
0.1.5 wurden Anfragen der Factory dann bis zum Ende dieser Webanfrage oder
dieses Befehls ohne Policy und ohne Fehlermeldung gesendet. Eine Anfrage der
Factory, bevor der Guard beim Start von TYPO3 registriert ist, wird ebenfalls
abgelehnt; sie konnte ungeschützt gesendet werden. Eine solche Anfrage erst nach
dem Start senden. Die Modi :literal:`observe` und :literal:`disabled` sind
unverändert. Clients, die ohne die :php:`RequestFactory` entstehen, erfasst
diese Prüfung nicht. Siehe :ref:`security-coverage`.

Eine Proxyvariable zählt nur, wenn die Umgebung des PHP-Prozesses selbst sie
enthält. Unter PHP-FPM sah die Prüfung auch die Variablen der aktuellen
Webanfrage, sodass eine leere Variable der Webanfrage eine gleichnamige
Proxyvariable des Prozesses verdeckte. PHP-FPM 8.2 ab 8.2.17, 8.3 ab 8.3.4 und
jede Version ab 8.4 führen dort zusätzlich einen eingehenden
:literal:`Proxy`-Header als :literal:`HTTP_PROXY` auf. Sendete ein Client
diesen Header, wurde jede geschützte Anfrage, die aus seiner Webanfrage
hervorging, mit :literal:`proxy_unsupported` abgelehnt, sofern der Webserver
den Header nicht entfernte. Frühere PHP-FPM-Versionen listen eine Kopie von
:php:`$_SERVER` oder :php:`$_ENV`, aus der PHP den Header entfernt;
:literal:`HTTP_PROXY` ist dort immer die Variable des Prozesses.
FastCGI-Parameter zählen nicht mehr als Proxyvariablen. Guzzle macht aus
:literal:`HTTPS_PROXY` und :literal:`NO_PROXY` in :php:`$_SERVER` weiterhin
eine Proxyoption, die der Guard ablehnt, aber nur für einen Client, dessen
Konfiguration keinen Schlüssel :literal:`proxy` hat, etwa einen, den der
Sicherheitskern ohne diese Option erzeugt. TYPO3 übergibt seine Einstellung
:literal:`HTTP.proxy`, standardmäßig :php:`null`, an jeden Client, den es
erzeugt, und die Clients dieser Extension übernehmen sie. Mit diesem Standard
bleiben die beiden Parameter wirkungslos: Eine geschützte Anfrage, die mit
:literal:`proxy_unsupported` abgelehnt wurde, wenn der Webserver einen von
ihnen setzte, wird jetzt ohne Proxy gesendet. :literal:`ALL_PROXY` und
:literal:`http_proxy` als FastCGI-Parameter, die weder libcurl noch Guzzle
liest, werden für keinen Client mehr abgelehnt. Unter Windows, wo jede
Schreibweise eines Namens dieselbe Variable findet, nennt :literal:`doctor`
jede Proxyvariable einmal statt unter bis zu drei Schreibweisen. Siehe
:ref:`security-proxy`.

Ein Transfer, auf den sein Aufrufer synchron wartet, wartet bis zu 10 ms auf
Socket-Aktivität, statt jede Millisekunde abzufragen, sofern bei seiner
Vorbereitung kein anderer Transfer des Clients aussteht. Jeder andere Transfer
behält die Abfrage im Millisekundentakt. Das Intervall steht mit der
Vorbereitung fest; ein Transfer, den ein Callback später startet, wird deshalb
in jeder Runde bis zu 10 ms später bedient. Solange die Verbindung eines solchen
Transfers ruht, läuft sein :literal:`progress`-Callback entsprechend seltener.
Der Adressklassifizierer liest jedes zugewiesene IPv6-Präfix nur einmal ein,
und der interne Marker für native Warnungen entsteht erst, wenn eine Warnung
auftritt. Ein einzelner Backslash im Host wird bereits an der dafür
vorgesehenen Prüfung erkannt; die Entscheidungen bleiben gleich, weil die
spätere Validierung solche Hosts schon bisher abgelehnt hat.

Das Handbuch und die Dokumente des Repositorys wurden auf Englisch und Deutsch
neu gegliedert und erweitert. Neu sind ein Entwicklerleitfaden mit Rezepten,
Tests und Fehlersuche, ein Administrationsleitfaden mit Einführung, sicherer
Konfiguration, Auditing, Stolperfallen und Vorfallsbehandlung, Referenzen zu
Befehlen, Entscheidungsereignissen und Kompatibilität sowie eine FAQ und ein
Glossar. Die Referenzen der Optionen, Endpunktprofile und Ursachencodes wurden
anhand des Codes neu geschrieben. Neue Rezepte behandeln eine Prüfung mit zwei
echten Anfragen, die Umstellung eines vorhandenen Guzzle-Clients, Extensions
anderer Hersteller, das Zurückrollen und die Deinstallation.
:ref:`security-versions` nennt, was in Versionen bis 0.1.5 anders ist.
:ref:`compatibility-constraints` nennt 13.4.34 und 14.3.6 als erste
TYPO3-Pakete, die ohne Composer funktionieren. Die Beschreibungen für
Packagist und das TYPO3 Extension Repository nennen den SSRF-Schutz, und der
Dokumentationslink des Composer-Pakets führt zu docs.typo3.org. Die Arbeit an
der Dokumentation ändert das HTTP-Schutzverhalten nicht.

.. _changelog-unreleased-connections:

Gebundene Nicht-HTTP-Verbindungen
---------------------------------

Verbindungsprofile unter dem neuen Konfigurationsschlüssel
:literal:`connections` binden ausgehende Verbindungen, die kein HTTP verwenden,
an die Adresspolicy. :php:`ConnectionClientFactoryInterface` erzeugt einen
Client für Dateiübertragungen über :literal:`ftp`, :literal:`ftpes` und
:literal:`ftps` sowie geschützte Sockets für :literal:`tcp`, :literal:`tls`,
:literal:`ssh` und :literal:`sftp`. Den Socket eines Profils mit
:literal:`ssh` oder :literal:`sftp` erhält der Aufrufer erst, nachdem der
Serverschlüssel, den seine SSH-Bibliothek gemeldet hat, einem im Profil
gepinnten Schlüssel entsprach. Die Clients verwenden die vorhandene
Normalisierung der Hosts, die kontrollierte DNS-Auflösung, die Einteilung in
Adressklassen, die Sperren des Betreibers, die Bindung an die geprüften
Adressen, die drei Modi und die Entscheidungsereignisse.
:literal:`http-guard:connection-check` listet die Profile auf und bewertet
eines, ohne eine Verbindung zu öffnen.

Die Datenverbindung einer FTP-Übertragung geht nur an die Adresse der
Steuerverbindung und im Modus :literal:`enforce` nur an einen Port innerhalb von
:literal:`dataPorts` des Profils. Bei einem Profil mit :literal:`tls` muss der
Hostname als DNS-Eintrag im Zertifikat stehen; der Common Name zählt nicht.
:literal:`http-guard:config-check` und :literal:`http-guard:doctor` führen
Verbindungsprofile mit überfälligem Review auf, und :literal:`config-check`
zählt die Profile.

Installationen ohne Verbindungsprofile behalten ihr Verhalten und ihre
Policyrevision. SFTP und SSH laufen über eine SSH-Bibliothek auf einem
geschützten Socket; HTTP Guard enthält keine SSH-Implementierung. Kein
automatisierter Test verbindet sich mit einem echten FTP- oder SSH-Server; die
Clients liefen von Hand gegen vsftpd 3.0.5 und, mit phpseclib 3.0.60, gegen
OpenSSH 10.0p2. Vor der Rückkehr zu einem Release ohne Verbindungsprofile muss
der Schlüssel :literal:`connections` entfernt werden: Ein solches Release lehnt
die Konfiguration ab. Siehe :ref:`connections` und :ref:`adr-0019`.

.. _changelog-015:

Version 0.1.5 (2026-12-10)
==========================

Diese Alpha-Wartungsversion enthält die Umfirmierung und unterstützt weitere
TYPO3-Patch-Releases. Das HTTP-Schutzverhalten bleibt unverändert.

Die Extension unterstützt jetzt jedes TYPO3-13.4-Release ab 13.4.12 und jedes
14.3-Release: Composer verlangt :literal:`typo3/cms-core`
:literal:`^13.4.12 || ^14.3`, die klassischen Metadaten deklarieren
:literal:`13.4.12-14.3.99`. Core 13.4.0 bis 13.4.11 bleiben ausgeschlossen,
weil ihrem :php:`RequestFactory::request()` der vierte Parameter
:php:`?string $context` fehlt. Die Laufzeitprüfung der Core-Eltern-API
bleibt unverändert.

Als Autorin und Firma nennen :file:`ext_emconf.php` und
:file:`composer.json` jetzt die Lufox Digital GmbH, vormals Netresearch DTT
GmbH, mit einer neuen Kontaktadresse in :file:`ext_emconf.php` und Links zur
GitHub-Organisation :literal:`lufox-digital`. Paketname, PHP-Namespaces und
Extension-Schlüssel bleiben unverändert. Das Extension-Icon und die
Überschriftenlinie beider Handbuchsprachen folgen dem Lufox-Design.

Die CI führt die Testmatrix zusätzlich mit PHP 8.6 aus und prüft
TYPO3 13.4.40 und 14.3.12 mit den passenden Guzzle-, Promises- und
PSR-7-Releases. Ein DNS-Wire-Test wählt den Port des Responders neu, wenn die
TCP-Bindung kollidiert. Ein zweisprachiger Policy-Explorer erscheint über
GitHub Pages; er gehört nicht zum Extension-Paket.

.. _changelog-014:

Version 0.1.4 (2026-10-18)
==========================

Diese Alpha-Wartungsversion aktualisiert die Dokumentation und ergänzt 102
Unit-Testfälle für Konfigurations- und Policy-Grenzen, DNS-Validierung und
Resolver-Fallback, TYPO3-Registrierung, Laufzeitprüfungen und den
Transfer-Lifecycle. HTTP-Schutzverhalten und Abhängigkeitsgrenzen bleiben
unverändert.

Ein deterministischer Test prüft vollständige DNS-over-TCP-Antworten, wenn die
Längenangabe und die Nutzdaten innerhalb der bestehenden Frist stückweise
lesbar werden. Der projektspezifische Test-Runner ist direkt ausführbar.

Beide Handbuchsprachen verwenden Netresearch-Karten, türkisfarbene Akzente und
den Netresearch-Footer. Die Links führen zu den veröffentlichten Handbüchern;
datierte Beobachtungen zum Veröffentlichungsstand bleiben erhalten.
:file:`.bestpractices.json` enthält OpenSSF-Vorschläge mit Quellen und
Begründungen zu den einzelnen Kriterien. Vier Fehlalarme der statischen
Analyse sind an den geprüften TYPO3-Initialisierungsaufrufen in Entwicklungs-
und Test-Fixtures erläutert.

.. _changelog-013:

Version 0.1.3 (2026-10-11)
==========================

Dieser Alpha-Patch gleicht den kanonischen Build und die Git-Quellarchive an
den Paketumfang des TER an. Die beiden Editor-Konfigurationsdateien der
Dokumentation bleiben im Repository und werden aus den installierbaren
Archiven ausgeschlossen.

Die Prüfung unveränderlicher Quellstände liest deren Inhalt nicht als Code,
sondern wertet nur die beiden ausdrücklichen Angaben zu Entwicklungsdateien als
Daten aus. Historische Releases behalten ihren dokumentierten Paketinhalt.

.. _changelog-012:

Version 0.1.2 (2026-10-11)
==========================

Diese Alpha-Wartungsversion präzisiert die Behandlung ungültiger Eingaben und
den Transfer-Lifecycle. IPv4-/DNS-Authorities in eckigen Klammern und
ungültige Resolverdatensätze werden vor dem Verbindungsplan abgelehnt.
Konfiguration und Transportoptionen werden validiert; Leases, denen die
Anfrage oder eine unterstützte Laufzeitumgebung fehlt, werden beendet und
freigegeben. Meldungen bleiben begrenzt und enthalten keine vertraulichen
Rohdaten.

Die Entwicklung verwendet den gemeinsamen Coding-Style, statische Analyse
auf Level 10, Architektur-, Fuzz-, Policy-Performance- und Mutationstests
für vollständige Dateien. Coverage-Berichte beziehen sich auf gemessene
Repository-Pfade; die Release-Prüfung nutzt unterstützte Provenance-Optionen.
Symfony Console 8 ist neben 7.4 in kompatiblen Abhängigkeitsgraphen zulässig.

Alle vierzehn ursprünglichen nummerierten Architekturvorschläge stehen wieder
vollständig auf Englisch und Deutsch unter :ref:`adr-index`. ADR-0015 bis
ADR-0018 dokumentieren die angenommenen Entscheidungen zu Paketaufbau,
öffentlicher RequestFactory, kontrollierten DNS-Abfragen und Einmal-cURL-Factory
sowie deren Bezug zu den historischen Vorschlägen. Die Wiederherstellung
ändert kein Laufzeitverhalten und macht geplante Tests nicht zu ausgeführten.

Aktuelle Anforderungen und Entscheidungen stehen im Handbuch, Tests unter
:file:`Tests/` und unterstützende Werkzeuge unter :file:`Build/`.
Originalentwürfe, alte Läufe und die externe Vault-Referenzintegration bleiben
in unveränderter Git-Historie. Die Extension enthält weiterhin ihren
Sicherheitskern und das englische und deutsche Handbuch in einem Paket. Der
registrierte RequestFactory-Pfad erhält Standardschutz ohne eine
Vault-Migration.

.. _changelog-011:

Version 0.1.1 (2026-10-09)
==========================

Die Ereignisauswahl des gemeinsamen DCO-Workflows wurde für Pull Requests und
Main-Pushes korrigiert. Die tatsächlich veröffentlichten Artefakte und ihre
Prüfung sind unter :ref:`release-provenance` dokumentiert.

.. _changelog-010:

Version 0.1.0 (2026-10-09)
==========================

Erster Alpha-Quellstand mit eingebettetem Sicherheitskern, TYPO3-Integration,
Endpunkt-Clients, kontrolliertem nativem Transport und Offline-Diagnose.
Der Publish-Workflow des ersten Tags wurde blockiert, bevor er Artefakte
erzeugte und die Version im TER veröffentlichte. Version 0.1.1 behielt den
Schutz bei und korrigierte diesen Workflow.

Der `vollständige Changelog des Repositorys
<https://github.com/lufox-digital/typo3_http_guard/blob/main/CHANGELOG.md>`_
enthält weiterhin die Originaleinträge. Prüfergebnisse gelten für ihren
dokumentierten Quellstand und nicht automatisch für spätere Versionen. Der
Alpha-Status belegt keine menschliche Sicherheitsprüfung, keinen Pilotbetrieb
bei einem Betreiber, keine Zertifizierung und keine externe Freigabe des
Online-Handbuchs.
