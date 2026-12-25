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

Die Extension hat einen neuen Namen. Der Extension-Schlüssel
:literal:`nr_http_guard` heißt jetzt :literal:`lf_http_guard`, das
Composer-Paket :literal:`netresearch/nr-http-guard` heißt
:literal:`lufox/lf-http-guard`, und die Namespaces beginnen mit :php:`Lufox`
statt :php:`Netresearch`. Policy, Log-Einstellungen und eine Hostliste für HTTP
Guard ziehen auf die neuen Namen um. Optionen, die nur unter dem früheren
Schlüssel stehen, stoppen TYPO3 mit einer Meldung, die sie nennt. Befehle,
Optionen, Ursachencodes und Policyrevisionen bleiben gleich. Diese Änderung ist
für jede Installation nicht abwärtskompatibel: :ref:`rename-lufox` beschreibt
den Umstieg, :ref:`adr-0022` die Gründe.

Eine abgelehnte Anfrage scheitert für Code, der die Exceptions von Guzzle
fängt, jetzt wie ein nicht erreichbarer Server, denn :php:`PolicyException`
erweitert :php:`GuzzleHttp\Exception\TransferException`. Bisher ging eine
Ablehnung an der Fehlerbehandlung des TYPO3 Core vorbei. Mit einer
konfigurierten Fehlerseite, die die Policy ablehnt oder deren Host sich nicht
auflösen lässt, antwortete jede fehlende Seite mit Status 500 statt 404. Das
Modul „Berichte“ antwortete mit 500, wenn :literal:`get.typo3.org` nicht
auflösbar war, und :php:`GeneralUtility::getUrl()` warf eine Exception, statt
:php:`false` zurückzugeben. Diese Änderung ist nicht abwärtskompatibel für Code,
der :php:`GuzzleException` oder :php:`TransferException` fängt und dort keine
Ablehnung erwartet. Siehe :ref:`api-errors`.

Eine Request-Factory, die Code selbst mit dem einen Argument der Core-Klasse
erzeugt, ist ebenfalls geschützt. Jeder solche Aufruf endete mit einem
:php:`ArgumentCountError`, in allen drei Modi; die Extensions crawler und
powermail enthalten solche Aufrufe. Hatte eine Extension, die TYPO3 vor HTTP
Guard lädt, schon in ihrer :file:`ext_localconf.php` eine Request-Factory
erzeugt, erhielten solche Aufrufe stattdessen die Factory des Core. Deren URLs
wurden nicht streng geprüft, und sie sendete ohne Policy, wenn eine Extension
das Array :literal:`HTTP.handler` ersetzt hatte. Siehe :ref:`api-core`.

Ein anderes Paket darf den Service
:php:`Psr\Http\Message\RequestFactoryInterface` mit einer eigenen PSR-17-Factory
übernehmen. Bisher startete TYPO3 dann nicht: Jede Seite und fast jeder Befehl
endete mit :literal:`configuration_invalid`, in allen drei Modi, obwohl eine
solche Factory nur Anfrage-Objekte erzeugt. Siehe :ref:`adr-0016-decision`.

In den Modi :literal:`observe` und :literal:`disabled` sendet die
:php:`RequestFactory` von TYPO3 eine Anfrage, die eine Extension in ihrer
:file:`ext_localconf.php` stellt, auch dann, wenn TYPO3 diese Extension vor HTTP
Guard lädt. Bisher lehnte sie die Anfrage je nach Ladereihenfolge der Extensions
mit :literal:`configuration_invalid` ab. Im Modus :literal:`enforce` lehnt sie
die Anfrage jetzt in jeder Reihenfolge ab; bis 0.1.5 sendete sie die Anfrage
ohne Policy, wenn TYPO3 die Extension nach HTTP Guard lud. Eine
:php:`RequestFactory`, die Code mit einem Argument erzeugt, bevor TYPO3 HTTP
Guard lädt, ist die Klasse des Core und sendet in jedem Modus ohne den Guard.
Siehe :ref:`security-coverage`.

Ein Aufruf von :php:`forEndpoint()` oder :php:`fetch()`, bevor der Guard
registriert ist, legt die Policy nicht mehr fest, zum Beispiel aus einem
Log-Writer, der einen Eintrag erhält, während TYPO3 die Dateien
:file:`ext_localconf.php` lädt. Der Guard lehnte einen solchen Aufruf auch
bisher ab, behielt aber die Policy und die Log-Writer dieses Moments: Was eine
:file:`ext_localconf.php` danach setzte, blieb bis zum Ende des Prozesses ohne
Wirkung.

Der Befehl :literal:`language:update` läuft als Scheduler-Task. Unter TYPO3
13.4 und unter 14.3 vor 14.3.8 brach er mit :literal:`configuration_invalid`
ab, weil der Core dafür einen zweiten Container im selben Prozess bootet und der
Guard die Handler des ersten ablehnte. Der Guard erkennt die Handler, die
derselbe Prozess für dieselbe Policy registriert hat.

Eine URL mit Anker, zum Beispiel
:literal:`https://www.example.org/page#prices`, ist in einer Anfrage, einem
Redirect und bei :literal:`http-guard:policy-check` erlaubt. Der Guard lehnte
sie ab, sodass der Linkvalidator von TYPO3 funktionierende Links als defekt
meldete. Das Fragment gehört nicht zum Ziel: Der Guard entfernt es vor der
Prüfung und fragt genau das an, was er geprüft hat.
:php:`TargetNormalizer::assertRawUri()` lehnt weiterhin jedes :literal:`#` ab;
die neue Methode :php:`TargetNormalizer::withoutFragment()` liefert den Teil,
den sie akzeptiert. Siehe :ref:`api-raw-uri`.

Jeder Client sendet nur seine eigenen Anfragen. TYPO3 erzeugt fast für jede
Anfrage einen Client, und alle teilten sich eine Liste der wartenden Anfragen.
Verwarf Code das Promise eines Aufrufs von :php:`requestAsync()`, etwa weil eine
Exception die Methode vor :php:`wait()` verließ, sendete die nächste geschützte
Anfrage irgendeines anderen Codes die verworfene mit. Anfragen, die mehrere
Clients mit :php:`requestAsync()` senden, kommen nicht mehr gleichzeitig voran;
für parallele Anfragen einen gemeinsamen Client verwenden. Siehe
:ref:`api-concurrency`.

Die Namen aller wartenden Anfragen werden aufgelöst, bevor die erste von ihnen
gesendet wird. Bei zwei parallelen Anfragen lief die Namensauflösung der
zweiten, während die erste schon auf ihre Antwort wartete. Ein langsamer
Nameserver ließ die erste Anfrage dadurch an ihrem Timeout scheitern, obwohl
deren Server geantwortet hatte.

Der Guard akzeptiert vier Optionen, die er bisher ablehnte. Die Retry-Middleware
von Guzzle setzt :literal:`delay` für jeden weiteren Versuch, daher gelang keine
Wiederholung; eine verzögerte Anfrage wird aufgelöst und beurteilt, wenn sie
gesendet wird. Drei weitere können den Weg einer Anfrage nicht ändern: die
Einstellung :literal:`allowed_hosts` in einem Client, den eine Extension aus den
vollständigen :literal:`HTTP`-Einstellungen baut, der :literal:`sink` des
Aufrufers während einer Digest-Anmeldung mit Guzzle 8 und
:literal:`multiplex` mit dem Wert :literal:`none`. Ist die TYPO3-Einstellung
:literal:`HTTP.allow_redirects` :php:`null`, wird wie ohne den Guard keinem
Redirect gefolgt; der Durchsetzungsmodus ersetzte den Wert durch höchstens fünf
Redirects. Siehe :ref:`api-sdk-options`.

Das Paket lässt sich neben Paketen installieren, die noch
:literal:`psr/http-message` 1.1 brauchen, wie es TYPO3 13.4 und 14.3 zulassen.
Bisher verlangte es Version 2.0, und Composer lehnte die Installation ab.

Ein Log-Writer wird nicht mehr für jede Entscheidung über eine Anfrage
aufgerufen, die er für ein Entscheidungsereignis des Guards sendet, auch wenn er
nicht auf die Antwort wartet. Ein Writer, der seine Einträge über HTTP an ein
Log-System sendet, das die Policy ablehnt, wurde für jede Ablehnung erneut
aufgerufen, bis die Obergrenze der Logeinträge je Minute erreicht war; mit dem
Wert 1 für :literal:`logging.allowedSampleRate` rief sich ein solcher Writer
ohne Ende selbst auf. Diese Entscheidungen werden nur noch gezählt, bis auf eine
Ablehnung je Minute. Erkennt der Guard nicht, wessen Anfrage es ist, weil ein
Promise-Callback einen aus der Antwort gebildeten Wert erhält, etwa ein Token,
steht eine Ablehnung je Server und Grund einmal pro Minute im Log. Ein eigener
Decision-Reporter erkennt die Anfragen des Log-Writers an der neuen Eigenschaft
:php:`nested` von :php:`DecisionEvent`. Ablehnungen der Anwendung, zu denen es
kommt, während der Log-Writer einen Eintrag sendet, zum Beispiel in einem Pool
von Anfragen, stehen wie alle anderen im Log, mit dem Zeitpunkt der
Entscheidung. Siehe :ref:`api-nested-requests-send`.

Eine Ablehnung behält ihren Grund, wenn ein Handler zwischen den beiden Handlern
des Guards den Request wiederholt, zum Beispiel eine Retry-Middleware. Bisher
scheiterte der wiederholte Request mit :literal:`grant_invalid` und verursachte
weitere Ereignisse.

Ein Request, dessen Request-Factory nicht mehr die geschützte ist, zum Beispiel
weil eine Extension den Eintrag in :literal:`SYS.Objects` ersetzt hat, wird
weiterhin in allen drei Modi abgelehnt. Das Entscheidungsprotokoll nennt ihn nun
als :literal:`deny` mit :literal:`configuration_invalid`.

Die Zahl :php:`1.0` wird als HTTP-Version akzeptiert, wie von Guzzle allein. Mit
ihr als Wert von :literal:`HTTP.version` scheiterte jede geschützte Anfrage mit
:literal:`option_forbidden`.

Alle Ereignisse, die eine Anfrage verursacht, tragen im Entscheidungsprotokoll
dieselbe Korrelations-ID, ebenso die Ereignisse einer Operation zur
Dateiübertragung oder eines Socket-Aufrufs. Bisher hatte jedes Ereignis eine
eigene, sodass niemand erkennen konnte, dass ein :literal:`allow` und die
spätere Ablehnung des Redirects zu einer Anfrage gehören. Siehe
:ref:`operations-logging`.

:php:`PolicyEngine::hostAllowed()`, :php:`OutboundPolicyEvaluatorInterface`
und :php:`GuardedClientFactory::publicClient()` sind entfernt. Nichts
verwendete sie, und keine Seite dieses Handbuchs nannte sie.

Der Beobachtungsmodus meldet jede Anfrage, die der Durchsetzungsmodus wegen
einer Middleware zwischen den beiden Handlern des Guards ablehnt: ein anderer
Host, Port oder ein anderes Schema (:literal:`authority_mismatch`), ersetzte
Optionen oder eine dem Guard vorbehaltene Option (:literal:`grant_invalid`)
und eine Methode, ein Body oder ein Header, die Public Fetch nicht zulässt
(:literal:`option_forbidden`). Bisher meldete er solche Anfragen als erlaubt
oder eine Option als :literal:`unverifiable`, sodass sie erst nach dem Wechsel
in den Durchsetzungsmodus scheiterten. Die Anfragen werden weiterhin gesendet.
Siehe :ref:`operations-logging`.

Mit :literal:`redirects.max` von 1 bis 4 meldet der Beobachtungsmodus nur noch
die Anfragen jenseits dieses Maximums. Bisher löste jede Anfrage ein
zusätzliches Ereignis :literal:`unverifiable` mit
:literal:`redirect_forbidden` aus, obwohl der Durchsetzungsmodus die Vorgabe
von TYPO3 und Guzzle selbst senkt und die Anfrage sendet. Siehe
:ref:`security-redirects`.

Der gemeldete Ursachencode und die Adressklasse sind für jede Reihenfolge der
Adressen in einer DNS-Antwort gleich. Die Prüfung endete bei der ersten
abgelehnten Adresse, daher wurde derselbe Name einmal als
:literal:`private_ipv4` und einmal als :literal:`mixed` gemeldet und bei einem
Endpunktprofil einmal mit :literal:`endpoint_mismatch` und einmal mit
:literal:`address_forbidden`. Die Entscheidung selbst hing nicht von der
Reihenfolge ab.

Der Befehl :literal:`typo3 setup` läuft in einem neuen Projekt durch, das
diese Extension bereits enthält. In jedem Release von 0.1.0 bis 0.1.5 brach er
unter TYPO3 13.4 und 14.3 mit :literal:`configuration_invalid` ab, weil er den
Bootvorgang zweimal in einem Prozess abschließt und der Guard seine eigene
Registrierung für eine fremde hielt. Bei einem wiederholten Boot behält der
Guard seine Registrierung, wenn seine beiden Handler die selbst registrierten
sind, die Policy unverändert ist und die übrigen Handler und die
:php:`RequestFactory` gültig sind. In jedem anderen Fall lehnt er weiterhin
mit :literal:`configuration_invalid` ab.

Die Boundary des Guards beurteilt jede Redirect-Antwort, der die installierte
Guzzle-Hauptversion folgt. Guzzle 7 folgt jeder 3xx-Antwort mit
Location-Header, auch 300, 304, 305 und nicht zugewiesenen Codes; die Boundary
beurteilte bisher nur 301, 302, 303, 307 und 308. Eine Antwort mit
einem der übrigen Codes konnte zu einem anderen Origin führen, von HTTPS auf
HTTP wechseln oder ein Endpunktprofil ohne Redirects umgehen. Die Adresspolicy
galt für die folgende Anfrage weiterhin. Guzzle 8 folgt nur den fünf
beurteilten Statuscodes und war nicht betroffen.

Folgt Guzzle keinem Redirect, weil das Maximum 0 ist, beurteilt die Boundary die
Redirect-Antwort nicht mehr, und der Aufrufer erhält sie unverändert. Das gilt
für Public Fetch und im Modus :literal:`enforce` für Clients, die der
Sicherheitskern mit :literal:`redirects.max` 0 erzeugt. Bisher lehnte die
Boundary eine solche Antwort mit dem Status 301, 302, 303, 307 oder 308 mit
:literal:`redirect_forbidden` ab, wenn das Profil Redirects verbietet oder
wenn ihre Location keine einzelne verwendbare URL war, von HTTPS auf HTTP
wechselte oder außerhalb von Public Fetch zu einem anderen Origin führte,
obwohl Guzzle ihr nicht gefolgt wäre.

Im Modus :literal:`observe` meldet die Boundary eine Redirect-Antwort, die der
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
wenig die Vorgabe selbst. Eine Anfrage, die :literal:`allow_redirects` selbst
setzt, wird beurteilt. Der Redirect einer Anfrage, deren Ziel die Policy
ablehnt oder nicht prüfen kann, wird dagegen nicht beurteilt, weil der Modus
:literal:`enforce` die Anfrage nicht gesendet hätte. Siehe
:ref:`security-redirects`.

Code, der während der Vorbereitung eines Transfers läuft, darf über denselben
Client eine eigene geschützte Anfrage senden: ein Resolver, ein
Decision-Reporter, ein Log-Writer oder ein Body-Stream der Anfrage, der
während der Vorbereitung gelesen wird. Der wartende Transfer wird genau einmal
vorbereitet und gesendet; bisher stieß die verschachtelte Anfrage ihn erneut
an, sodass er ein zweites Mal aufgelöst und vorbereitet wurde. Mit einem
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
Anfrage nutzt denselben Resolver und Reporter, die für sie keine weitere
Anfrage senden dürfen. Diese Prüfung erfasst kein zweites Warten auf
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

Bricht ein Server seine Antwort innerhalb der Header ab, gilt das nicht mehr als
Ablehnung. Guzzle vor 7.17.3 und 8.6.3 wiederholt einen solchen Request selbst.
Der Guard erlaubt einen Versuch je Entscheidung, deshalb scheiterte der Request
im Modus enforce mit :literal:`transport_unsupported`, obwohl die Policy den
Server erlaubt. Er scheitert jetzt mit einer Exception von Guzzle, die diese
Ursache nennt, wie mit einem neueren Guzzle, und wird weiterhin einmal gesendet.
In den Modi observe und disabled wiederholt Guzzle ihn wie bisher.

Eine Ablehnung, die der Guard selbst im nativen Handler auslöst, wird als
:literal:`deny` gemeldet, zum Beispiel die Prüfung der verbundenen Adresse nach
einer Antwort. Bisher scheiterte die Anfrage mit der :php:`PolicyException`,
gemeldet wurde aber nur ihre Entscheidung :literal:`allow`. Eine
:php:`PolicyException`, die ein Callback des Aufrufers in einen laufenden
Transfer wirft, ergibt kein Ereignis dieses Transfers. Vor Guzzle 7.17.5 verließ
eine solche Exception den nativen Tick, wenn sie aus :literal:`progress`, einem
gestreamten Body der Anfrage oder einem Sink kam; das ergab ein :literal:`deny`.
Eine Middleware zwischen den beiden Schichten des Guards, die synchron auf die
Anfrage wartet, kann zwei Logereignisse für eine Ablehnung verursachen, bei der
Prüfung der aufgelösten Adresse wie bisher.

Ein Transfer, den eine Ablehnung durch die Policy vor dem Senden stoppt, etwa
mit :literal:`proxy_unsupported`, wird abgeschlossen, bevor die Ablehnung
gemeldet wird. Schlug diese Meldung bisher fehl, etwa in einer Clock, die der
Aufrufer übergeben hat, blieb der Transfer offen, und der Fehler beendete das
synchrone Warten auf den Transfer, auf den der Aufrufer gerade wartete. Siehe
:ref:`operations-reasons`.

Die Anfrageoption :literal:`force_ip_resolve` wählt unter den genehmigten
Adressen aus, bevor die Verbindung gepinnt wird. Hat der Host keine genehmigte
Adresse der gewählten Familie, wird die Anfrage mit
:literal:`resolution_unverified` abgelehnt. Die Option ging an libcurl, das
von 7.86.0 bis 8.19.0 einen :literal:`CURLOPT_RESOLVE`-Pin ohne Adresse dieser
Familie verwirft und stattdessen den System-Resolver fragt. Enthielt die
DNS-Antwort nur die andere Familie, konnte eine geschützte Anfrage so an eine
Adresse gehen, die die Policy nie genehmigt hatte; die Prüfung der verbundenen
Adresse lehnte sie erst nach dem Versand ab, und nur wenn das Ziel antwortete.
Diese Prüfung erfasst nun auch eine Verbindung ohne Antwort. Betroffen sind
0.1.0 bis 0.1.5, sofern die Option gesetzt ist, für eine Anfrage oder mit
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['force_ip_resolve']` für alle. Der
Beobachtungsmodus meldet eine solche Anfrage als :literal:`unverifiable`. Siehe
:ref:`security-attempt`.

Eine Anfrage, deren genehmigte Adressen alle IPv6-Adressen sind, wird mit
:literal:`transport_unsupported` abgelehnt, wenn das installierte libcurl keine
IPv6-Unterstützung hat. Ein solches libcurl übergeht diese Adressen, und vor
7.78.0 verwirft es dann den Pin und fragt stattdessen den System-Resolver. Eine
geschützte Anfrage konnte so an eine Adresse gehen, die die Policy nie
genehmigt hatte; die Prüfung der verbundenen Adresse lehnte sie erst nach dem
Versand ab. Betroffen sind 0.1.0 bis 0.1.5 mit einem solchen libcurl. Siehe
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
das ganze Array :literal:`HTTP.handler` ersetzt, entfernt damit auch die
Handler des Guards, zum Beispiel wenn irgendeine Extension aktiviert wird und
jede :file:`ext_localconf.php` noch einmal läuft. In jedem Release von 0.1.0
bis 0.1.5 wurden Anfragen der Factory dann bis zum Ende dieses Webaufrufs oder
dieses Befehls ohne Policy und ohne Fehlermeldung gesendet. Eine Anfrage, die
die Factory sendet, bevor der Guard beim Start von TYPO3 registriert ist, wird
ebenfalls abgelehnt; bisher konnte sie ungeschützt gesendet werden. **Das ist
eine inkompatible Änderung:** Fängt der Code, der sie sendet, weder
:php:`GuzzleException` noch :php:`TransferException`, startet TYPO3 nicht.
:php:`ConnectException` und :php:`RequestException`, die Code üblicherweise für
einen nicht erreichbaren Server fängt, erfassen eine Ablehnung nicht. Eine
solche Anfrage erst nach dem Start senden; ein Listener für das
:php:`BootCompletedEvent`, der eine sendet, braucht den Eintrag
:literal:`after: 'lf-http-guard/register'`. Die Modi :literal:`observe` und
:literal:`disabled` senden alle diese Anfragen; nach dem Start von TYPO3 meldet
der Modus :literal:`observe` eine Anfrage ohne die Handler des Guards als
:literal:`would_deny` mit :literal:`configuration_invalid`. Wie bisher lehnt die
Factory ihre Anfragen in jedem Modus ab, wenn eine Extension nach dem Start
einen Handler vor oder hinter denen des Guards hinzufügt. Siehe
:ref:`security-coverage`.

Jede Anfrage des HTTP-Clients, den TYPO3 in seinem Container bereithält, wird
geprüft. Im Modus :literal:`enforce` wird sie mit
:literal:`configuration_invalid` abgelehnt, solange die beiden Handler des
Guards nicht an ihrem Platz sind. Alle Services, die vom Container
:php:`Psr\Http\Client\ClientInterface` oder :php:`GuzzleHttp\ClientInterface`
anfordern, teilen sich diesen Client, und er behält die Handler, die bei seiner
Erzeugung registriert sind. Wurde er gebraucht, bevor der Guard registriert war,
zum Beispiel von einem Service, den eine :file:`ext_localconf.php` verwendet,
von einem früheren Listener für das :php:`BootCompletedEvent` oder von einem
Log-Writer, wurden alle seine Anfragen bis zum Ende des Prozesses ohne Policy
und ohne Fehlermeldung gesendet, in jedem Release von 0.1.0 bis 0.1.5. Der
Client schlägt die Handler des Guards jetzt bei jeder Anfrage nach, ebenso jeder
Client, den ein Projekt im Container mit der Client-Factory des Core definiert.
Die anderen Handler sind weiterhin die, die bei der Erzeugung des Clients
registriert waren. Eine Anfrage vor der Registrierung wird ebenfalls abgelehnt;
was der vorige Absatz über eine solche Anfrage sagt, gilt auch hier. Die Modi
:literal:`observe` und :literal:`disabled` senden eine Anfrage ohne die Handler
des Guards, und nach dem Start von TYPO3 meldet der Modus :literal:`observe` sie
ebenfalls. Der Guard holt außerdem seinen Logger erst mit dem ersten Ereignis
statt bei der Registrierung, weil TYPO3 die Log-Writer zusammen mit dem Logger
erzeugt. Lässt sich ein Log-Writer nicht erzeugen, zum Beispiel weil seine
Logdatei einem anderen Benutzer gehört, startet TYPO3 deshalb, und der Guard
prüft jede Anfrage, protokolliert aber keine seiner Entscheidungen: Nach der
Einrichtung prüfen, ob eine Ablehnung einen Eintrag hinterlässt. Weder diese
noch die vorige Prüfung erfasst einen Client, den Code mit der Client-Factory
des Core erzeugt, eine :php:`RequestFactory` aus :php:`new RequestFactory()`
oder einer eigenen Unterklasse, eine, die Code mit einem Argument erzeugt, bevor
TYPO3 HTTP Guard lädt, einen Client im Container, den ein Projekt mit einer
eigenen Factory oder mit einer Expression erzeugt, oder die Clients einer
Klasse, die ein Projekt an die Stelle der Client-Factory des Core setzt. Siehe
:ref:`security-coverage`.

Auch die Anfragen eines Log-Writers, der die Log-Einträge mit dem HTTP-Client
des Containers sendet, werden geprüft. **Das ist eine inkompatible Änderung:**
Ein solcher Writer erzeugte den Client oft, bevor der Guard registriert war,
sodass seine Anfragen ohne Policy gesendet wurden. Im Modus :literal:`enforce`
braucht ein Logserver im internen Netz jetzt ein Endpunktprofil, und der Writer
muss den gebundenen Client dieses Profils verwenden. Jeder Eintrag wartet auf
den Logserver, und der Client bezieht seine Zeitlimits nur aus
:literal:`HTTP.timeout` und :literal:`HTTP.connect_timeout`: Ohne ein kurzes
Limit kann ein Logserver, der nicht antwortet, die Website anhalten. Siehe
:ref:`api-nested-requests-send`.

Eine Proxyvariable zählt nur, wenn die Umgebung des PHP-Prozesses selbst sie
enthält. Unter PHP-FPM sah die Prüfung auch die Variablen des aktuellen
Webaufrufs, sodass eine leere Variable des Webaufrufs eine gleichnamige
Proxyvariable des Prozesses verdeckte. PHP-FPM 8.2 ab 8.2.17, 8.3 ab 8.3.4 und
jede Version ab 8.4 führen dort zusätzlich einen eingehenden
:literal:`Proxy`-Header als :literal:`HTTP_PROXY` auf. Sendete ein Client
diesen Header, wurde jede geschützte Anfrage, die aus seinem Webaufruf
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
erzeugt, und die Clients dieser Extension übernehmen sie. Mit diesem
Standardwert bleiben die beiden Parameter wirkungslos: Eine geschützte
Anfrage, die mit :literal:`proxy_unsupported` abgelehnt wurde, wenn der
Webserver einen von ihnen setzte, wird jetzt ohne Proxy gesendet.
:literal:`ALL_PROXY` und :literal:`http_proxy` als FastCGI-Parameter, die
weder libcurl noch Guzzle liest, werden für keinen Client mehr abgelehnt.
Unter Windows, wo jede Schreibweise eines Namens dieselbe Variable findet,
nennt :literal:`doctor` jede Proxyvariable einmal statt unter bis zu drei
Schreibweisen. Siehe :ref:`security-proxy`.

Ein Transfer, auf den sein Aufrufer synchron wartet, wartet bis zu 10 ms auf
Socket-Aktivität, statt jede Millisekunde abzufragen, sofern bei seiner
Vorbereitung kein anderer Transfer des Clients aussteht. Jeder andere Transfer
behält die Abfrage im Millisekundentakt. Das Intervall steht mit der
Vorbereitung fest; ein Transfer, den ein Callback später startet, wird deshalb
in jeder Runde bis zu 10 ms später bedient. Solange die Verbindung eines
Transfers ruht, auf den der Aufrufer wartet, läuft der
:literal:`progress`-Callback dieses Transfers entsprechend seltener.
Der Adressklassifizierer liest jedes zugewiesene IPv6-Präfix nur einmal ein,
und der interne Marker für native Warnungen entsteht erst, wenn eine Warnung
auftritt. Ein einzelner Backslash im Host wird bereits von der dafür
vorgesehenen Prüfung erkannt; die Entscheidungen bleiben gleich, weil die
spätere Validierung solche Hosts schon bisher abgelehnt hat.

Namen hinter Traffic-Managern und Content-Netzwerken werden jetzt aufgelöst,
etwa :literal:`login.microsoftonline.com`, :literal:`graph.microsoft.com` und
:literal:`www.paypal.com`. Der Resolver fragte A-, AAAA- und CNAME-Records jedes
Namens einer Alias-Kette ab und verlangte, dass die Antworten übereinstimmen.
Diese Dienste können in jeder Antwort einen anderen Server nennen, deshalb
wurden ihre Namen mit :literal:`resolution_unverified` abgelehnt, oft oder jedes
Mal. Der Resolver fragt A und AAAA jetzt je einmal ab, beurteilt jede Antwort
für sich und fragt nur bei einem Alias nach, zu dem die Antwort keine Adresse
enthält. Wie bisher wird jede Adresse geprüft, eine verbotene Adresse oder eine
Frage ohne gültige Antwort führt zur Ablehnung der Anfrage, und nur geprüfte
Adressen werden für die Verbindung verwendet. Die längste mögliche Auflösung
sinkt von 81 auf 54 Sekunden. Eine eigene Implementierung von
:php:`DnsQueryInterface` muss die Aliasse in ihren Antworten auf A und AAAA
nennen, wie es ein Nameserver tut.

Eine DNS-Frage wird erneut gesendet, wenn ihr Datagramm oder die Antwort
verloren geht: nach einem Viertel und nach drei Vierteln der Sekunde, die jeder
Nameserver hat, über denselben Socket. Ein einzelner Verlust kostete diese
Sekunde und bei nur einem Nameserver die Anfrage. Ein Signal, das der Prozess
behandelt, etwa SIGTERM in einem Queue-Worker mit
:php:`pcntl_async_signals(true)`, beendet das Warten auf eine DNS-Antwort nicht
mehr. Namen in DNS-Records dürfen einen Unterstrich enthalten, etwa bei einem
Alias auf :literal:`_edge.provider.example`, und ein DNAME-Record wird neben dem
Alias akzeptiert, der aus ihm folgt. Das Signal und solche Antworten führten zur
Ablehnung der Anfrage mit :literal:`resolution_unverified`. Der Host einer URL
darf weiterhin keinen Unterstrich enthalten. Siehe :ref:`security-dns`.

Die Diagnosebefehle starten bei einer ungültigen Policy auch dann, wenn eine
andere Extension während des Starts von TYPO3 die :literal:`RequestFactory`,
:literal:`EndpointClientFactoryInterface`,
:literal:`ConnectionClientFactoryInterface` oder
:literal:`PublicFetchClientInterface` braucht, zum Beispiel in einem Listener
für :literal:`BootCompletedEvent`. Der Container konnte den Service dieser
Extension nicht bauen, deshalb endeten :literal:`http-guard:doctor` und
:literal:`http-guard:config-check` mit Exitcode 1 und einfachem Text statt mit
Exitcode 3 und JSON. Diese Services entstehen jetzt auch bei einer
ungültigen Policy und lehnen jede Anfrage und jede Verbindung mit
:literal:`configuration_invalid` ab.

Wenn HTTP Guard TYPO3 mit :literal:`configuration_invalid` stoppt, sagt die
Meldung der Exception, was falsch ist. Sie nennt die Option der Policy und was
dort erwartet wird, und sie sagt, wo die Policy steht. Bei einer ungültigen
Registrierung nennt sie den Handler in :literal:`HTTP.handler` mit seinem
Schlüssel, die Klasse, die in :literal:`SYS.Objects` die Request-Factory
ersetzt, oder den Service, den eine andere Extension definiert oder dekoriert.
Die Diagnosebefehle geben denselben Text als :literal:`message` aus und, außer
:literal:`http-guard:legacy-report`, jeden Fehler der Policy als
:literal:`problems`. Bisher hatten alle diese Ursachen dieselbe Meldung. Außer
den Namen von Optionen, Profilen, Handlern, Klassen und Services wiederholt kein
Text etwas aus der Konfiguration. Siehe :ref:`operations-invalid-configuration`.

Ein Request, den eine Extension in ihrer :file:`ext_localconf.php` mit der
:php:`RequestFactory` von TYPO3 sendet, legt die Policy und die Log-Writer für
die Entscheidungen des Guards nicht mehr bis zum Ende des Prozesses fest.
Einstellungen aus einer später geladenen Datei wirkten nicht, und nichts wies
darauf hin. Benutzt eine Extension so früh einen Service von HTTP Guard, etwa
einen Verbindungsclient, und ändert sich die Policy danach, stoppt TYPO3 mit
:literal:`configuration_invalid`. **Das ist eine inkompatible Änderung:** Die
Entscheidungen folgten der Policy vor der Änderung. Siehe :ref:`configuration`.

Der Modus observe meldet einen Request, den eine Extension vor der Registrierung
des Guards sendet, etwa in ihrer :file:`ext_localconf.php`, als
:literal:`would_deny` mit :literal:`configuration_invalid`. Der Modus enforce
lehnt einen solchen Request der :php:`RequestFactory` oder des HTTP-Clients aus
dem Container ab, und im Modus observe wies nichts darauf hin. Siehe
:ref:`security-coverage`.

Der Befehl :literal:`cache:flush` startet mit einer ungültigen Policy oder
Registrierung, damit eine Korrektur wirksam werden kann. Er hielt an, nachdem
er nur einen Teil der Caches entfernt hatte. Jetzt leert er alle, lehnt jede
ausgehende Anfrage ab und endet weiterhin mit Exitcode 1 und dem Grund, damit
ein Deployment anhält. Bei einer ungültigen Konfiguration halten alle anderen
Befehle weiterhin an, außer den Diagnosebefehlen. Siehe
:ref:`operations-recovery`.

Die Diagnosebefehle starten bei einer ungültigen Policy auch unter einem
abgekürzten Namen, den die Konsole annimmt, wie :literal:`http-guard:doc`, und
nach :literal:`help`. Sie endeten mit Exitcode 1 und der Exception statt mit dem
JSON-Bericht.

:literal:`http-guard:policy-check` gibt bei jeder Ablehnung die Entscheidung des
Modus aus: :literal:`would_deny` im Beobachtungsmodus und
:literal:`unverifiable` bei einem Hostnamen mit :literal:`--no-dns`, immer mit
Modus, Profil und Policyrevision. Eine Ablehnung vor der Bewertung, zum Beispiel
der URL, erschien ohne diese Angaben als :literal:`deny`. Ein fehlendes Profil
bleibt in jedem Modus :literal:`deny`, weil kein Modus einen Client dafür
erzeugt, und :literal:`message` sagt, dass es fehlt.

:literal:`http-guard:config-check` und :literal:`http-guard:doctor` warnen vor
Problemen mit Endpunkt- und Verbindungsprofilen: Profile, die abgelaufen sind
oder in den nächsten 30 Tagen ablaufen, und Widersprüche, zum Beispiel eine
Adresse außerhalb der Netze ihres Profils oder ein Review nach dem Ablauf des
Profils. Mit :literal:`--fail-on-warning`, für alle oder für genannte Warnungen,
enden beide Befehle mit Exitcode 5 statt 0, wenn es eine Warnung gibt, damit ein
Deployment anhalten kann. Siehe :ref:`operations-warnings`.

Wird ein Client eines fehlenden oder abgelaufenen Endpunkt- oder
Verbindungsprofils mit :literal:`grant_invalid` abgelehnt, nennt die Meldung der
Exception das Profil. Auch der Logeintrag eines abgelaufenen Endpunktprofils
nennt es; bisher hatte er keine Profil-ID. :ref:`developer-howto-several` zeigt,
wie ein gebundener Client erst für seine erste Anfrage erzeugt wird, damit ein
fehlendes oder abgelaufenes Profil nur die Anfrage stoppt und nicht jede Seite,
für die TYPO3 den Service erzeugt.

Das Ereignis jeder HTTP-Anfrage nennt Schema, Host und Port, sofern der Guard
die URL lesen kann. Bisher fehlten sie, wenn der Guard einen Redirect, eine
Option, eine von einer Middleware geänderte Anfrage, ein abgelaufenes
Endpunktprofil, eine Verbindung zu einer ungeprüften Adresse oder die
RequestFactory von TYPO3 ablehnte. Das Ereignis eines abgelehnten Redirects
nennt den Server, der ihn gesendet hat. Siehe :ref:`operations-logging`.

:literal:`http-guard:config-check` gibt in :literal:`policySource` aus, woher
die Policy stammt. Dieser Befehl und :literal:`http-guard:doctor` warnen vor
einer Policy an einer Stelle, die HTTP Guard nicht liest, zum Beispiel
:literal:`EXTENSIONS.lf_http_guard` oder ein Schlüssel mit Tippfehler. Eine
solche Policy blieb wirkungslos, ohne dass etwas darauf hinwies.

:literal:`http-guard:config-check` gibt als :literal:`hostKeyFingerprint`
einen Fingerabdruck des Schlüssels für Hostnamen aus, nie den Schlüssel
selbst. Server mit verschiedenen Schlüsseln protokollieren verschiedene
Pseudonyme für denselben Host, und kein Befehl zeigte das. Alle Server einer
Website brauchen denselben Schlüssel; siehe :ref:`configuration-logging`.

:literal:`http-guard:doctor` lässt die HTTP-Einstellungen von TYPO3 dieselben
Prüfungen durchlaufen wie eine Anfrage. Im Modus :literal:`enforce` endet der
Befehl mit Exitcode 3 und nennt die Einstellungen, mit denen jede Anfrage
scheitert, zum Beispiel :literal:`HTTP.debug`, :literal:`HTTP.stream`, eine
unlesbare Datei in :literal:`HTTP.verify` oder einen Wert von
:literal:`HTTP.allow_redirects.max` über dem Limit der Policy. In den anderen
Modi warnt er davor. Bisher meldete der Befehl geschützte Anfragen, auch mit
:literal:`HTTP.proxy` auf :literal:`false`, was Guzzle 8 oder HTTP Guard bei
jeder Anfrage ablehnt. Siehe :ref:`operations-http-settings`.

Wenn HTTP Guard es mit :literal:`configuration_invalid` ablehnt, den Client
eines Endpunktprofils oder von Public Fetch zu erzeugen, weil seine Handler in
einer falschen Reihenfolge stehen, zählt die Meldung der Exception diese Handler
auf. Das geschieht zum Beispiel, wenn eine andere Extension den Service
:literal:`GuzzleClientFactory` von TYPO3 dekoriert und am Ende einen Handler
anfügt. Bisher enthielt die Meldung nur den Ursachencode.

:literal:`http-guard:doctor` meldet :literal:`configuration_invalid` mit
Exitcode 3, wenn ein Projekt eine eigene Klasse an die Stelle der Client-Factory
des Core gesetzt hat und deren Clients die Handler des Guards auslassen. Dann
prüft nichts die Anfragen der :php:`RequestFactory` von TYPO3 und des Clients im
Container, der Befehl antwortete aber mit :literal:`protected: true`. Dasselbe
meldet er, wenn Guzzle die HTTP-Einstellungen von TYPO3 ablehnt, etwa eine
fehlerhafte :literal:`base_uri`, und keinen Client erzeugt: Dann scheitert jede
Anfrage.

:literal:`http-guard:policy-check` wendet die Einstellung
:literal:`HTTP.force_ip_resolve` von TYPO3 an, wie jede Anfrage. Der Befehl gab
:literal:`allow` für einen Host ohne genehmigte Adresse dieser Familie aus,
obwohl dessen Anfragen mit :literal:`resolution_unverified` abgelehnt werden.

Jeder Public Fetch hat Grenzen für Größe und Zeit, in allen drei Modi. Der
Server einer URL, die jemand anderes angibt, bestimmte bisher allein, wie viel
er sendet: Aus 300 KB komprimierter Daten wurden 300 MB auf der Festplatte, und
eine Antwort konnte ohne Ende weiterlaufen. Standardmäßig darf der Body nach dem
Entpacken 10 MiB groß sein, der Abruf mit seinen Namensauflösungen und Redirects
darf 30 Sekunden dauern und der Aufbau einer Verbindung 10 Sekunden. Im Modus
:literal:`enforce` darf eine Antwort 2000 Header-Zeilen mit 256 KiB haben. Eine
mehrfach komprimierte Antwort wird abgelehnt, weil es Minuten dauern konnte,
wenige Kilobyte davon zu entpacken; in den anderen Modi braucht das Guzzle
7.17.4 oder 8.6.4, denn vor einer älteren Version kann ein Server es verbergen.
Ein Abruf, der eine Grenze überschreitet, endet mit
:php:`PublicFetchLimitException`; ein Server, der eine Verbindung nicht
rechtzeitig annimmt, führt wie ein nicht erreichbarer zu einer Exception von
Guzzle, die :php:`Psr\Http\Client\NetworkExceptionInterface` implementiert.
**Diese Änderung ist nicht abwärtskompatibel:** Code, der größere Dokumente
abruft oder länger wartet, muss :php:`PublicFetchLimits` an :php:`fetch()`
übergeben, und eine eigene Klasse, die :php:`PublicFetchClientInterface`
implementiert, etwa ein Test-Double, braucht den neuen dritten Parameter. Siehe
:ref:`api-public-fetch-limits`.

Die Einstellung :literal:`HTTP.stream` von TYPO3 gilt nicht mehr für Public
Fetch. Im Modus :literal:`enforce` lehnte der Guard damit jeden Abruf ab.

In den Modi :literal:`observe` und :literal:`disabled` beendet ein Redirect auf
eine ungültige URL einen Public Fetch mit einer Exception von Guzzle, in jedem
Modus auch eine Antwort, die sich nicht speichern lässt, zum Beispiel weil die
Festplatte voll ist. Mit Guzzle 7 war es eine :php:`InvalidArgumentException`
oder eine :php:`RuntimeException`, die Code für :php:`ClientExceptionInterface`
nicht fängt.

Der Code kennzeichnet die Typen der öffentlichen API mit :php:`@api` und alle
anderen Klassen mit :php:`@internal`. Bisher stand nirgends, welche Klassen
eine Extension verwenden darf. :php:`PolicyException` hat für jeden
Ursachencode eine Konstante, :php:`OutboundConnectionException` für jede
Fehlerkategorie. Der Service-Container injiziert die interne Klasse
:php:`GuardedClientFactory` nicht mehr in andere Extensions; stattdessen
:php:`EndpointClientFactoryInterface` oder :php:`PublicFetchClientInterface`
verwenden. Siehe :ref:`api-stability`.

:php:`TargetNormalizer::assertRawUri()` lehnt eine URL mit Bytes ab, die kein
gültiges UTF-8 sind. Die Methode ließ eine solche URL zu, und das Erzeugen des
URI-Objekts scheiterte dann mit einer Exception von Guzzle, deren Meldung die
URL enthält. Siehe :ref:`api-raw-uri`.

Nach einem Update ohne Composer, zum Beispiel im Extension Manager, sind sofort
alle Caches zu leeren. TYPO3 behält den bisherigen Service-Container, der nicht
zu den neuen Dateien passt; Website und Backend antworten bis dahin mit HTTP
500. Der Befehl :literal:`cache:flush` und das Install Tool funktionieren
weiterhin. Siehe :ref:`installation-update`.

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

.. _changelog-unreleased-control-center:

Schaltzentrale
--------------

Das Backend-Modul :guilabel:`HTTP Guard` zeigt Administratoren, wie der Guard
über ausgehende HTTP-Anfragen und über die Verbindungen von Verbindungsprofilen
entschieden hat: was zuerst zu prüfen ist, die Policy-Verstöße mit Ursache und
Abhilfe und die Zahlen je Extension, Ziel und Profil. Verstöße, Extensions und
Ziele haben eine Einstufung des Risikos mit ihren Gründen, Profile einen Status.
Listen lassen sich durchsuchen, filtern und sortieren und als CSV-Datei
exportieren, auch für Excel. Das Modul braucht TYPO3 13.4 oder 14.3 mit den
optionalen Paketen :literal:`typo3/cms-backend` und :literal:`typo3/cms-fluid`.
Siehe :ref:`control-center`.

Die Aufzeichnung ist standardmäßig aus. Nachdem ein Administrator die
Extension-Einstellung :literal:`statisticsEnabled` eingeschaltet hat, wird jede
Policy-Entscheidung in stündlichen, aggregierten Zählern in der neuen Tabelle
:literal:`tx_lfhttpguard_decision_stat` gezählt. Weder URL noch Pfad, Header,
Body oder aufgelöste Adresse werden gespeichert; Ziele folgen
:literal:`logging.hostMode`. In der Standardkonfiguration, dem Modus
:literal:`hash` ohne Schlüssel, wird kein Ziel aufgezeichnet, wie im
Entscheidungsprotokoll. Die Zähler sind je Prozess, je Stunde und durch eine
Aufbewahrungsfrist von 30 Tagen begrenzt, getrennt für erlaubte Entscheidungen
und für alle anderen. **Nach der Installation dieser Version**
:literal:`vendor/bin/typo3 extension:setup` **ausführen**: Das legt die Tabelle
an. Fehlt sie bei eingeschalteter Aufzeichnung, protokolliert jeder Prozess, der
eine Anfrage sendet, eine Warnung und zählt nichts; Anfragen sind davon nicht
betroffen. Lassen sich die Zähler nicht lesen, sagen das Modul und sein Export
das, statt Nullen zu zeigen. Außerdem :literal:`http-guard:statistics-prune`
täglich ausführen.

Neu sind die Extension-Einstellungen :literal:`statisticsEnabled`,
:literal:`statisticsRecordDestinations`,
:literal:`statisticsDeriveDestinationKey`,
:literal:`statisticsRetentionDays` und
:literal:`statisticsMaxRowsPerHour`, der Befehl
:literal:`http-guard:statistics-prune`, der abgelaufene Zähler oder mit
:literal:`--all` alle entfernt, und :ref:`adr-0021`. Die Ausgabe von
:literal:`http-guard:doctor` hat den neuen Eintrag :literal:`statistics` mit
:literal:`enabled` und :literal:`tableAvailable`.

Die Schaltzentrale ändert weder eine Policy-Entscheidung noch einen Eintrag des
Entscheidungsprotokolls noch etwas im Sicherheitskern. Das Modul sieht nur
Anfragen, die durch den Guard laufen; Verbindungen am Guard vorbei kann es nicht
erkennen.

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
Host-Schlüssel, den seine SSH-Bibliothek gemeldet hat, einem im Profil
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
Clients wurden von Hand gegen vsftpd 3.0.5 und, mit phpseclib 3.0.60, gegen
OpenSSH 10.0p2 geprüft. Vor der Rückkehr zu einem Release ohne
Verbindungsprofile muss der Schlüssel :literal:`connections` entfernt werden:
Ein solches Release lehnt die Konfiguration ab. Siehe :ref:`connections` und
:ref:`adr-0019`.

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
:php:`?string $context` fehlt. Die Laufzeitprüfung der Elternklasse im
Core bleibt unverändert.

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
