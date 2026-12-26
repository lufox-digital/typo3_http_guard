.. _changelog:

=========
Changelog
=========

.. _changelog-unreleased:

Unveröffentlicht
================

Nach einem Update ohne Composer PHP-FPM neu laden, alle Caches leeren und danach
:literal:`extension:setup` ausführen, was die Tabelle der :ref:`control-center`
anlegt; :ref:`installation-update` nennt alle Schritte. Bis die Caches geleert
sind, läuft die Website mit dem Service-Container der bisherigen Version weiter,
und der Guard prüft wie diese Version. Auf dem Weg zurück zu einer Version ohne
die Schaltzentrale antworten Website und Backend mit HTTP 500, bis die Caches
geleert sind. Der Befehl :literal:`cache:flush` und das Install Tool
funktionieren dann weiterhin.

In der Reihe 8.x von Guzzle installiert Composer 8.5.5 oder später. Guzzle 8.0.0
bis 8.5.4 kann eine Anfrage an einen anderen Host oder Port senden, als eine
Anwendung aus der URI einer anderen PSR-7-Bibliothek gelesen hat
(`GHSA-2g6w-c7gx-fxj8 <https://github.com/advisories/GHSA-2g6w-c7gx-fxj8>`_).
Der Guard wird dabei nicht umgangen, denn er beurteilt die fertige Anfrage,
wohl aber eine eigene Prüfung der Anwendung. Ohne Composer bringt ein Update von
TYPO3 auf 13.4.42 oder 14.3.14 ein korrigiertes Guzzle mit. Siehe
:ref:`installation-requirements`.

Der Modus :literal:`enforce` lehnt eine URL in den Anfrageoptionen
:literal:`verify`, :literal:`cert` und :literal:`ssl_key` und eine FTP-URL in
:literal:`sink` mit :literal:`option_forbidden` ab. Um eine solche Datei
anzusehen, meldet PHP sich am Server einer URL mit :literal:`ftp://` an, und
diesen Server hatte nichts geprüft. Eine Extension, die eine dieser Optionen aus
fremden Eingaben übernimmt, konnte so einen internen Server erreichen.
Funktioniert hat eine solche URL dort nie: libcurl liest Zertifikate nur aus
lokalen Dateien, und Guzzle kann nicht auf einen FTP-Server schreiben.

Geschützte Sockets lassen sich auch mit 32-Bit-PHP öffnen. :php:`openSocket()`
und :php:`openSshSocket()` scheiterten dort mit einem :php:`TypeError`, bevor
der erste Verbindungsversuch begann.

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
:literal:`multiplex` mit dem Wert :literal:`none`. Siehe
:ref:`api-sdk-options`.

Das Paket lässt sich neben Paketen installieren, die noch
:literal:`psr/http-message` 1.1 brauchen, wie es TYPO3 13.4 und 14.3 zulassen.
Bisher verlangte es Version 2.0, und Composer lehnte die Installation ab.

Die Log-Writer werden nicht mehr für jede Entscheidung über eine Anfrage
aufgerufen, die ein Log-Writer sendet, während er ein Ereignis des Guards
schreibt, auch wenn er nicht auf die Antwort wartet. Solche Entscheidungen
werden nur noch gezählt, bis auf eine Ablehnung je Minute. Bisher löste jeder
Eintrag über eine Ablehnung einen zweiten aus, wenn die Policy den Log-Server
ablehnte. Erkennt der Guard nicht, wessen Anfrage es ist, weil ein
Promise-Callback einen aus der Antwort gebildeten Wert erhält, etwa ein Token,
steht eine Ablehnung je Server und Grund einmal pro Minute im Log. Ein eigener
Decision-Reporter erkennt die Anfragen des Log-Writers an der neuen Eigenschaft
:php:`nested` von :php:`DecisionEvent`. Siehe
:ref:`api-nested-requests-send`.

Eine Ablehnung der Anwendung steht auch dann im Log, wenn gerade ein Log-Writer
einen Eintrag sendet, zum Beispiel in einem Pool von Anfragen. Bisher fehlte
sie, wenn ein Promise-Callback die Anfrage an den Server startete, den dieser
Eintrag nennt, und die Policy sie aus demselben Grund ablehnte. Siehe
:ref:`api-nested-requests-send`.

Die Zahl :php:`1.0` wird als HTTP-Version akzeptiert, wie von Guzzle allein. Mit
ihr als Wert von :literal:`HTTP.version` scheiterten :php:`send()`,
:php:`sendRequest()`, gebundene Clients und Public Fetch mit
:literal:`option_forbidden`.

Alle Ereignisse, die eine Anfrage verursacht, tragen im Entscheidungsprotokoll
dieselbe Korrelations-ID, ebenso die Ereignisse einer Operation zur
Dateiübertragung oder eines Socket-Aufrufs. Bisher hatte jedes Ereignis eine
eigene, sodass niemand erkennen konnte, dass ein :literal:`allow` und die
spätere Ablehnung des Redirects zu einer Anfrage gehören. Siehe
:ref:`operations-logging`.

:php:`PolicyEngine::hostAllowed()`, :php:`OutboundPolicyEvaluatorInterface`
und :php:`GuardedClientFactory::publicClient()` sind entfernt. In diesem Paket
verwendete sie nichts, und keine Seite dieses Handbuchs nannte sie. Der
historische Referenzpatch für nr-vault ruft die erste auf; siehe
:ref:`api-vault`.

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

Bricht ein Server seine Antwort innerhalb der Header ab, gilt das nicht mehr als
Ablehnung. Guzzle vor 7.17.3 und 8.6.3 wiederholt eine solche Anfrage selbst.
Der Guard erlaubt einen Versuch je Entscheidung, deshalb scheiterte die Anfrage
im Durchsetzungsmodus mit :literal:`transport_unsupported`, obwohl die Policy
den Server erlaubt. Sie scheitert jetzt mit einer Exception von Guzzle, die
diese Ursache nennt, wie mit einem neueren Guzzle, und wird weiterhin einmal
gesendet. In den Modi :literal:`observe` und :literal:`disabled` wiederholt
Guzzle sie wie bisher.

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

Eine Anfrage, die eine Extension in ihrer :file:`ext_localconf.php` mit der
:php:`RequestFactory` von TYPO3 sendet, legt die Policy und die Log-Writer für die
Entscheidungen des Guards nicht mehr bis zum Ende des Prozesses fest.
Einstellungen aus einer später geladenen Datei wirkten nicht, und nichts wies
darauf hin. Benutzt eine Extension so früh einen Service von HTTP Guard, etwa
einen Verbindungsclient, und ändert sich die Policy danach, stoppt TYPO3 mit
:literal:`configuration_invalid`. **Das ist eine inkompatible Änderung:** Die
Entscheidungen folgten der Policy vor der Änderung. Siehe :ref:`configuration`.

Der Beobachtungsmodus meldet eine Anfrage, die eine Extension vor der
Registrierung des Guards sendet, etwa in ihrer :file:`ext_localconf.php`, als
:literal:`would_deny` mit :literal:`configuration_invalid`. Der
Durchsetzungsmodus lehnt eine solche Anfrage der :php:`RequestFactory` oder des
HTTP-Clients aus dem Container ab, und im Beobachtungsmodus wies nichts darauf
hin. Siehe :ref:`security-coverage`.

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
erzeugt, und :literal:`message` sagt, dass es fehlt. Mit :literal:`--no-dns`
führt ein fehlendes oder abgelaufenes Profil jetzt auch dann zu
:literal:`grant_invalid` und Exitcode 2, wenn nur DNS den Host auflösen kann;
bisher war es :literal:`resolution_unverified` mit Exitcode 4.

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
:literal:`EXTENSIONS.nr_http_guard` oder ein Schlüssel mit Tippfehler. Eine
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
jeder Anfrage ablehnt; dieser Wert führt jetzt in jedem Modus zu Exitcode 3.
Siehe :ref:`operations-http-settings`.

Wenn HTTP Guard es mit :literal:`configuration_invalid` ablehnt, den Client
eines Endpunktprofils oder von Public Fetch zu erzeugen, weil seine Handler in
einer falschen Reihenfolge stehen, zählt die Meldung der Exception diese Handler
auf. Das geschieht zum Beispiel, wenn eine andere Extension den Service
:literal:`GuzzleClientFactory` von TYPO3 dekoriert und am Ende einen Handler
anfügt. Bisher enthielt die Meldung nur den Ursachencode.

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
anderen Klassen mit :php:`@internal`. Bisher stand nirgends, welche Klassen eine
Extension verwenden darf. :php:`PolicyException` hat für jeden Ursachencode eine
Konstante, :php:`OutboundConnectionException` für jede Fehlerkategorie. Der
Service-Container injiziert die internen Klassen :php:`GuardedClientFactory` und
:php:`GuardedConnectionFactory` nicht mehr in andere Extensions. Statt der
ersten :php:`EndpointClientFactoryInterface` oder
:php:`PublicFetchClientInterface` verwenden, statt der zweiten
:php:`ConnectionClientFactoryInterface`. Siehe :ref:`api-stability`.

:php:`TargetNormalizer::assertRawUri()` lehnt eine URL mit Bytes ab, die kein
gültiges UTF-8 sind. Die Methode ließ eine solche URL zu, und das Erzeugen des
URI-Objekts scheiterte dann mit einer Exception von Guzzle, deren Meldung die
URL enthält. Siehe :ref:`api-raw-uri`.

Downloads und Verzeichnislisten über :literal:`ftps` funktionieren auch mit
libcurl vor 7.63.0, zum Beispiel unter RHEL 8. In 0.2.0 endete jede dieser
Operationen mit :literal:`transfer_failed`, wenn der Server vsftpd oder ProFTPD
in der Voreinstellung war, denn diese Version von libcurl nimmt eine Session in
TLS 1.3 nicht wieder auf. Diese Operationen nutzen dort jetzt TLS 1.2. Siehe
:ref:`connections-operations-requirements`.

Eine Datei, die der Server über :literal:`ftps` oder :literal:`ftpes`
ablehnt, wird auch dann als :literal:`remote_not_found` oder
:literal:`remote_denied` gemeldet, wenn der Server die Datenverbindung zusammen
mit seiner Ablehnung schließt, wie es ProFTPD tut. Mit libcurl ab 7.87.0 meldete
0.2.0 den Download einer fehlenden Datei als :literal:`tls_failed` und einen
abgelehnten Upload oder eine mit dem Code 550 abgelehnte Verzeichnisliste als
:literal:`transfer_failed`. Siehe :ref:`connections-operations-failures`.

Der Timeout einer Dateiübertragung gilt auch dann, wenn der Server die Zeilen
einer Antwort ohne Ende sendet. Mit libcurl vor 8.6.0 konnte ein solcher Server
den Client in 0.2.0 festhalten, solange er sendete, bei voller Prozessorlast.

Der Befehl :literal:`http-guard:doctor` meldet einen Service-Container, der aus
den Dateien von 0.2.0 oder früher stammt, mit :literal:`protected: false` und
:literal:`configuration_invalid`. Nach einem Update von 0.1.5 ohne Composer
konnte 0.2.0 bis zum Leeren der Caches mit :literal:`protected: true` antworten,
obwohl nichts die Anfragen des HTTP-Clients im Container prüfte. Dieser Zustand
blieb auch nach dem Leeren bestehen, wenn PHP-FPM den neuen Container aus
PHP-Dateien baute, die OPcache noch enthielt. :ref:`installation-update` nennt
die Reihenfolge der Schritte nach einem Update.

Ein anderes Paket darf den Service
:php:`Psr\Http\Message\RequestFactoryInterface` mit einer eigenen PSR-17-Factory
übernehmen. Bisher startete TYPO3 dann nicht: Jede Seite und fast jeder Befehl
endete mit :literal:`configuration_invalid`, in allen drei Modi, obwohl eine
solche Factory nur Anfrage-Objekte erzeugt. Siehe :ref:`adr-0016-decision`.

Ist die TYPO3-Einstellung :literal:`HTTP.allow_redirects` :php:`null`, wird wie
ohne den Guard keinem Redirect gefolgt. Der Durchsetzungsmodus ersetzte den Wert
durch höchstens fünf Redirects.

Das Handbuch und die Dokumente des Repositorys wurden auf Englisch und Deutsch
neu gegliedert und erweitert. Neu sind ein Entwicklerleitfaden mit Rezepten,
Tests und Fehlersuche, ein Administrationsleitfaden mit Einführung, sicherer
Konfiguration, Auditing, Stolperfallen und Vorfallsbehandlung, Referenzen zu
Befehlen, Entscheidungsereignissen und Kompatibilität sowie eine FAQ und ein
Glossar. Die Referenzen der Optionen, Endpunktprofile und Ursachencodes wurden
anhand des Codes neu geschrieben. Neue Rezepte behandeln eine Prüfung mit zwei
echten Anfragen, die Umstellung eines vorhandenen Guzzle-Clients, Extensions
anderer Hersteller, das Zurückrollen und die Deinstallation.
:ref:`security-versions` nennt, was in Versionen bis 0.2.0 anders ist.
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
:literal:`tx_nrhttpguard_decision_stat` gezählt. Weder URL noch Pfad, Header,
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

.. _changelog-020:

Version 0.2.0 (2026-12-26)
==========================

Dieses Release schließt Wege an der Policy vorbei und bindet FTP-, FTPS- und
Socket-Verbindungen über Verbindungsprofile. Es enthält inkompatible
Änderungen, die unten gekennzeichnet sind. Nennt ein Absatz keinen engeren
Bereich, betreffen die beschriebenen Wege an der Policy vorbei jedes Release von
0.1.0 bis 0.1.5. Die Extension bleibt eine Alpha-Version zur Evaluierung.

Ein Composer-Projekt mit einer Versionsbedingung wie :literal:`^0.1` erhält
diese Version nicht, und :literal:`composer update` weist nicht darauf hin.
Dafür ist :literal:`composer require netresearch/nr-http-guard:^0.2`
auszuführen. Nach einem Update ohne Composer sind sofort alle Caches zu leeren.
Bis dahin behält TYPO3 den Service-Container des bisherigen Releases, und der
Guard prüft den HTTP-Client im Container nur wie dieses. Siehe
:ref:`installation-update`.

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
das Array :literal:`HTTP.handler` ersetzt hatte oder die übergebene
Client-Factory die Handler des Guards ausließ. Betroffen sind 0.1.0 bis 0.1.5.
Siehe :ref:`api-core`.

In den Modi observe und disabled sendet die Request-Factory von TYPO3 einen
Request, den eine Extension in ihrer :file:`ext_localconf.php` stellt, auch
dann, wenn TYPO3 diese Extension vor HTTP Guard lädt. Bisher lehnte sie ihn je
nach Ladereihenfolge der Extensions mit :literal:`configuration_invalid` ab. Im
Modus enforce lehnt die Factory ihn jetzt in jeder Reihenfolge ab; bis 0.1.5
sendete sie ihn ohne Policy, wenn TYPO3 die Extension nach HTTP Guard lud. Eine
Request-Factory, die Code mit einem Argument erzeugt, bevor TYPO3 HTTP Guard
lädt, ist die Klasse des Core. Sie sendet ohne den Guard, bis dessen Handler
registriert sind, und später dann, wenn eine andere Extension das Array
:literal:`HTTP.handler` ersetzt hat oder ihre Client-Factory die Handler
auslässt. Siehe :ref:`security-coverage`.

Ein Aufruf von :php:`forEndpoint()` oder :php:`fetch()`, bevor der Guard
registriert ist, legt die Policy nicht mehr fest, zum Beispiel aus einem
Log-Writer, der einen Eintrag erhält, während TYPO3 die Dateien
:file:`ext_localconf.php` lädt. Der Guard lehnte einen solchen Aufruf auch
bisher ab, behielt aber die Policy und die Log-Writer dieses Moments: Was eine
:file:`ext_localconf.php` danach setzte, blieb bis zum Ende des Prozesses ohne
Wirkung.

TYPO3 startet auch dann, wenn sich ein Log-Writer für die Entscheidungen des
Guards nicht erzeugen lässt, zum Beispiel weil seine Logdatei einem anderen
Benutzer gehört. Bisher endete jeder Webaufruf und fast jeder Befehl mit diesem
Fehler, in jedem Modus und in jedem Release von 0.1.0 bis 0.1.5, weil der Guard
die Log-Writer beim Booten von TYPO3 erzeugte. Sie entstehen nun erst beim
ersten Eintrag. Solange das scheitert, prüft der Guard jeden Request wie sonst,
loggt aber keine seiner Entscheidungen, und keine Meldung weist darauf hin: Nach
jeder Änderung der Log-Konfiguration ist deshalb zu prüfen, ob eine Ablehnung
einen Eintrag hinterlässt.

Eine Ablehnung behält ihren Grund, wenn ein Handler zwischen den beiden Handlern
des Guards den Request wiederholt, zum Beispiel eine Retry-Middleware. Bisher
scheiterte der wiederholte Request mit :literal:`grant_invalid` und verursachte
weitere Ereignisse.

Ein Request, dessen Request-Factory nicht mehr die geschützte ist, zum Beispiel
weil eine Extension den Eintrag in :literal:`SYS.Objects` ersetzt hat, wird
weiterhin in allen drei Modi abgelehnt. Das Entscheidungsprotokoll nennt ihn nun
als :literal:`deny` mit :literal:`configuration_invalid`.

Der Befehl :literal:`typo3 setup` läuft in einem neuen Projekt durch, das diese
Extension bereits enthält. Er brach mit :literal:`configuration_invalid` ab, in
jedem Release von 0.1.0 bis 0.1.5 und unter TYPO3 13.4 und 14.3, weil er den
Bootvorgang zweimal in einem Prozess abschließt und der Guard seine eigene
Registrierung für eine fremde hielt. Bei einem wiederholten Boot behält der
Guard seine Registrierung, wenn seine beiden Handler die selbst registrierten
sind, die Policy unverändert ist und die übrigen Handler und die
Request-Factory gültig sind. In jedem anderen Fall lehnt er weiterhin mit
:literal:`configuration_invalid` ab.

Die Guard-Grenze beurteilt jede Redirect-Antwort, der die installierte
Guzzle-Hauptversion folgt. Guzzle 7 folgt jeder 3xx-Antwort mit
Location-Header, auch 300, 304, 305 und nicht zugewiesenen Codes; die Grenze
beurteilte bisher nur 301, 302, 303, 307 und 308. Eine solche Antwort konnte
die Origin des Requests verlassen, HTTPS auf HTTP herabstufen oder ein
Endpoint-Profil ohne Redirects umgehen. Die Adresspolicy galt für den
Folge-Request weiterhin. Guzzle 8 folgt nur diesen fünf Statuscodes und war
nicht betroffen. Folgt kein Redirect, weil das Maximum 0 ist, wie bei Public
Fetch und im Modus enforce bei vom Kernel gebauten Clients mit
:literal:`redirects.max` 0, erhält der Aufrufer die Redirect-Antwort
unbeurteilt; bisher lehnte die Grenze eine solche Antwort 301, 302, 303, 307
oder 308 mit :literal:`redirect_forbidden` ab, wenn das Profil Redirects
verbietet oder ihre Location keine einzelne verwendbare URL war, HTTPS auf
HTTP herabstufte oder außerhalb von Public Fetch die Origin verließ, obwohl
Guzzle ihr nicht gefolgt wäre. Im Modus observe meldet die Grenze eine
Redirect-Antwort, die der Modus enforce ablehnt, als :literal:`would_deny` mit
:literal:`redirect_forbidden` und überlässt das Folgen Guzzle; bisher
beurteilte der Modus observe keinen Redirect, sodass ein solcher Redirect nur
als erlaubte Requests erschien. Der Modus observe behält die
Redirect-Vorgaben von Guzzle und des TYPO3 Core. Wo der Modus enforce eine
Vorgabe setzt, die keinem Redirect folgt, für ein Endpoint-Profil ohne
Redirects oder mit :literal:`redirects.max` 0, kennzeichnet der Modus observe
diese Vorgabe mit einem zusätzlichen Schlüssel, behält ihre Werte und folgt
wie bisher; die Redirects, denen er mit dieser Vorgabe folgt, werden nicht
gemeldet, ebenso wenig die Vorgabe selbst. Ein Request, der eigene Redirects
festlegt, wird beurteilt. Der Redirect eines Requests, dessen Ziel die Policy
ablehnt oder nicht prüfen kann, wird ebenfalls nicht beurteilt, da der Modus enforce
den Request nicht gesendet hätte. Siehe :ref:`security-redirects`.

Code, der während der Vorbereitung eines Transfers läuft, darf über denselben
Client einen eigenen geschützten Request senden: ein Resolver, ein
Decision-Reporter, ein Log-Writer oder ein Request-Body-Stream, der während
der Vorbereitung gelesen wird. Der wartende Transfer wird genau einmal
vorbereitet und gesendet; bisher trat der verschachtelte Request erneut in ihn
ein, sodass er ein zweites Mal aufgelöst und vorbereitet wurde. Mit einem
Resolver, Decision-Reporter oder Log-Writer konnte er dann ein zweites Mal
gesendet werden, auch nachdem sein erster Versand beendet war; ein
Request-Body-Stream wurde zweimal gelesen, der Transfer aber einmal gesendet.
Verschachtelte Requests aus :literal:`on_headers`, :literal:`on_trailers`,
:literal:`progress` und :literal:`on_stats` waren nicht betroffen. Ein
Transfer, auf den synchron gewartet wird, während einer seiner Callbacks
:literal:`on_headers`, :literal:`on_trailers`, :literal:`progress` oder
:literal:`on_stats` läuft, wird mit einer :php:`LogicException` abgewiesen und
abgebrochen, statt ohne Fortschritt zu kreisen. Ein synchrones Warten aus
seiner eigenen Vorbereitung scheitert nun ebenso, und der Transfer wird nie
gesendet. **Das ist eine inkompatible Änderung:** Ein solches Warten bereitete den Transfer
ein zweites Mal vor, wodurch er zweimal gesendet werden konnte, und gab dann
seine Antwort zurück oder scheiterte, wenn der Code bei jedem Aufruf wartete,
mit der :php:`RejectionException` der Promise-Bibliothek. Verarbeiten Sie die
Antwort in :php:`$promise->then()`, oder warten Sie erst, nachdem Resolver,
Reporter, Log-Writer oder Body-Stream zurückgekehrt sind; Code an diesen
Stellen, der selbst eine HTTP-Antwort braucht, kann einen eigenen geschützten
Request senden. Dieser Request nutzt denselben Resolver und Reporter; sie
dürfen für ihn nicht wieder einen Request senden. Ein zweites Warten auf ein Promise, auf das bereits gewartet
wird, liegt außerhalb dieser Prüfung: Ruft der Aufrufer
:php:`$promise->wait()` auf und wartet Code innerhalb dieses Transfers auf
dasselbe Promise, beendet die Promise-Bibliothek wie bisher jedes dieser
Warten mit einer :php:`RejectionException`, und der Request wird unter
Umständen trotzdem gesendet. Ein Warten aus einer Methode eines vom Aufrufer
übergebenen Body- oder Sink-Streams, die der native Handler aufruft, während
er läuft, wird weiterhin nicht erkannt, ebenso wenig unter Guzzle 8 ein Warten
aus einer vom Aufrufer übergebenen PSR-17-:literal:`response_factory`; ein
Request-Body, der während der Vorbereitung gelesen wird, fällt unter die
Prüfung. Ein Transfer
bleibt registriert, bis sein Abbruch zurückgekehrt ist; lief während des
Abbruchs einer seiner Callbacks und sendete einen geschützten Request, wurde
das native Handle bisher innerhalb des Abbruchs freigegeben. Verlässt ein
Fehler während eines synchronen Wartens die Promise-Warteschlange, wird der
erwartete Transfer abgebrochen; bisher warf das Warten den Fehler, während der
Transfer mit offenem nativem Handle bis zu einem späteren Tick registriert
blieb. Mit :literal:`guzzlehttp/promises` vor 2.6.2 und 3.1.2, das Composer
weiterhin zulässt, verursacht ein Promise-Callback, der sein eigenes Promise
abbricht oder auf es wartet, einen solchen Fehler, und er beendet den
Transfer, der in diesem Moment angetrieben oder erwartet wird, auch wenn der
fehlgeschlagene Callback zu einem anderen gehört. Siehe
:ref:`api-nested-requests`.

Eine Ablehnung, die der Guard selbst im nativen Handler auslöst, wird als
:literal:`deny` gemeldet: die Prüfung der verbundenen Adresse nach einer
Antwort und die Ablehnung eines zweiten nativen Handles, wenn Guzzle einen
Transfer wiederholt. Der Request scheiterte mit der :php:`PolicyException`,
gemeldet wurde aber nur seine Entscheidung :literal:`allow`. Eine
:php:`PolicyException`, die ein Callback des Aufrufers in einen laufenden
Transfer wirft, ergibt kein Ereignis dieses Transfers. Vor Guzzle 7.17.5
verließ eine aus :literal:`progress`, einem gestreamten Request-Body oder einem
Sink den nativen Tick, was ein :literal:`deny` ergab. Eine Middleware zwischen den beiden Schichten des
Guards, die synchron auf den Request wartet, kann zwei Logereignisse für eine
Ablehnung verursachen, bei der Prüfung der aufgelösten Adresse wie bisher.
Ein Transfer, den eine Ablehnung durch die Policy vor dem Versand
stoppt, etwa mit :literal:`proxy_unsupported`, wird abgeschlossen, bevor die
Ablehnung gemeldet wird. Scheiterte diese Meldung, etwa an einer vom Aufrufer
übergebenen Uhr, blieb der Transfer ausstehend, und der Fehler beendete das
synchrone Warten auf den Transfer, den der Aufrufer gerade erwartete. Siehe
:ref:`operations-reasons`.

Die Request-Option :literal:`force_ip_resolve` wählt unter den genehmigten
Adressen aus, bevor die Verbindung gepinnt wird. Hat der Host keine genehmigte
Adresse der gewählten Familie, wird der Request mit
:literal:`resolution_unverified` abgelehnt. Das gilt auch für eine IP-Adresse in
der URL. Je nach Version von libcurl ging ein solcher Request bisher an eine
genehmigte Adresse der anderen Familie. Die Option ging an libcurl, das von
7.86.0 bis 8.19.0 einen :literal:`CURLOPT_RESOLVE`-Pin ohne Adresse dieser
Familie verwirft und stattdessen den System-Resolver fragt. Enthielt die
DNS-Antwort nur die andere Familie, konnte ein geschützter Request so an eine
Adresse gehen, die die Policy nie genehmigt hatte; die Prüfung der verbundenen
Adresse lehnte ihn erst nach dem Versand ab, und nur wenn das Ziel antwortete.
Sie erfasst nun auch eine Übertragung ohne Antwort, wenn libcurl die Adresse
nennt. Betroffen sind 0.1.0 bis 0.1.5,
sofern die Option gesetzt ist, für einen Request oder mit
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['force_ip_resolve']` für alle. Der
Observe-Modus meldet einen solchen Request als :literal:`unverifiable`. Siehe
:ref:`security-attempt`.

Ein Request, dessen genehmigte Adressen alle IPv6-Adressen sind, wird mit
:literal:`transport_unsupported` abgelehnt, wenn das installierte libcurl keine
IPv6-Unterstützung hat. Ein solches libcurl übergeht diese Adressen, und vor
7.78.0 verwirft es dann den Pin und fragt stattdessen den System-Resolver. Ein
geschützter Request konnte so an eine Adresse gehen, die die Policy nie
genehmigt hatte; die Prüfung der verbundenen Adresse lehnte ihn erst nach dem
Versand ab. Betroffen sind 0.1.0 bis 0.1.5 mit einem solchen libcurl; der
Bereich ergibt sich aus dem Lesen des Codes, nicht aus einem Test mit einem
solchen libcurl. Siehe :ref:`security-attempt`.

Jedes native Handle schaltet den prozessweiten DNS-Cache von libcurl aus. PHP
8.2 und 8.3 ohne Thread-Sicherheit schalten ihn für jedes Handle ein, und
libcurl 7.59.x und 7.60.x, die der Guard akzeptiert, verwarfen dann den
:literal:`CURLOPT_RESOLVE`-Pin, wenn der Cache für Host und Port schon einen
Eintrag aus einem früheren curl-Request desselben Prozesses enthielt, mit oder
ohne Guard. Die Verbindung nutzte die Adresse eines früheren geschützten
Requests, oder libcurl fragte den System-Resolver. Ein
geschützter Request konnte so an eine Adresse gehen, die die Policy nie
genehmigt hatte; die Prüfung der verbundenen Adresse lehnte ihn erst nach dem
Versand ab. Ein Handle, auf dem sich die Option nicht setzen lässt, wird mit
:literal:`transport_unsupported` abgelehnt. libcurl ab 7.61.0 war nicht
betroffen. Siehe :ref:`security-attempt`.

Im Modus enforce lehnt die Request-Factory von TYPO3 einen Request mit
:literal:`configuration_invalid` ab, wenn die beiden Handler des Guards nicht an
ihrem Platz sind. Eine Extension, die nach dem Boot das ganze Array
:literal:`HTTP.handler` ersetzt, entfernt damit auch die Handler des Guards, zum
Beispiel wenn irgendeine Extension aktiviert wird und jede
:file:`ext_localconf.php` noch einmal läuft. Bis zum Ende dieses Requests oder
Befehls sendete die Factory dann ohne Policy und ohne Fehlermeldung, in jedem
Release von 0.1.0 bis 0.1.5. Ein Request der Factory vor der Registrierung des
Guards während des Boots wird ebenfalls abgelehnt; er konnte ungeschützt
gesendet werden. **Das ist eine inkompatible Änderung:** Fängt der Code, der ihn
sendet, weder :php:`GuzzleException` noch :php:`TransferException`, startet
TYPO3 nicht. :php:`ConnectException` und :php:`RequestException`, die Code
üblicherweise für einen nicht erreichbaren Server fängt, erfassen eine Ablehnung
nicht. Ein solcher Request ist nach dem Boot zu senden; ein Listener für das
:php:`BootCompletedEvent`, der einen sendet, braucht den Eintrag
:literal:`after: 'nr-http-guard/register'`. Die Modi observe und disabled senden
alle diese Requests; nach dem Boot meldet der Modus observe einen Request ohne
die Handler des Guards als :literal:`would_deny` mit
:literal:`configuration_invalid`. Wie bisher lehnt die Factory ihre Requests in
jedem Modus ab, wenn eine Extension nach dem Boot einen Handler vor oder hinter
denen des Guards hinzufügt. Siehe :ref:`security-coverage`.

Jeder Request des HTTP-Clients, den TYPO3 in seinem Container bereithält, wird
geprüft. Im Modus enforce wird er mit :literal:`configuration_invalid`
abgelehnt, solange die beiden Handler des Guards nicht an ihrem Platz sind. Alle
Services, die vom Container :php:`Psr\Http\Client\ClientInterface` oder
:php:`GuzzleHttp\ClientInterface` anfordern, teilen sich diesen Client, und er
behält die Handler, die bei seiner Erzeugung registriert sind. Wurde er
gebraucht, bevor der Guard registriert war, zum Beispiel von einem Service, den
eine :file:`ext_localconf.php` verwendet, von einem früheren Listener für das
:php:`BootCompletedEvent` oder von einem Log-Writer, wurden alle seine Requests
bis zum Ende des Prozesses ohne Policy und ohne Fehlermeldung gesendet, in jedem
Release von 0.1.0 bis 0.1.5. Der Client schlägt die Handler des Guards jetzt bei
jedem Request nach, ebenso jeder Client, den ein Projekt im Container mit der
Client-Factory des Core definiert. Die anderen Handler sind weiterhin die, die
bei der Erzeugung des Clients registriert waren. Ein Request vor der
Registrierung wird ebenfalls abgelehnt; was der vorige Absatz über einen solchen
Request sagt, gilt auch hier. Die Modi observe und disabled senden einen Request
ohne die Handler des Guards, und nach dem Boot meldet der Modus observe ihn
ebenfalls. Der Guard holt außerdem seinen Logger erst mit dem ersten Ereignis
statt bei der Registrierung, weil TYPO3 die Log-Writer zusammen mit dem Logger
erzeugt. Weder diese noch die vorige Prüfung erfasst einen Client, den Code mit
der Client-Factory des Core erzeugt, eine Request-Factory aus
:php:`new RequestFactory()` oder einer eigenen Unterklasse, eine, die Code mit
einem Argument erzeugt, bevor TYPO3 HTTP Guard lädt, einen Client im Container,
den ein Projekt mit einer eigenen Factory oder mit einer Expression erzeugt,
oder die Clients einer Klasse, die ein Projekt an die Stelle der Client-Factory
des Core setzt. Siehe :ref:`security-coverage`.

Auch die Requests eines Log-Writers, der die Log-Einträge mit dem HTTP-Client
des Containers sendet, werden geprüft. **Das ist eine inkompatible Änderung:**
Ein solcher Writer erzeugte den Client oft, bevor der Guard registriert war,
sodass seine Requests ohne Policy gesendet wurden. Im Modus enforce braucht ein
Log-Server im internen Netz jetzt ein Endpoint-Profil, und der Writer muss den
gebundenen Client dieses Profils verwenden. Jeder Eintrag wartet auf den
Log-Server, und der Client bezieht seine Zeitlimits nur aus
:literal:`HTTP.timeout` und :literal:`HTTP.connect_timeout`: Ohne ein kurzes
Limit kann ein Log-Server, der nicht antwortet, die Website anhalten. Der Guard
loggt auch seine Entscheidungen über die Requests eines Writers. Für einen
solchen Request ruft er die Log-Writer von TYPO3 nur noch einmal auf, auch wenn
der Writer nicht auf die Antwort wartet; bis 0.1.5 löste eine Ablehnung bis zu
60 Einträge aus, wenn die Policy den Log-Server ablehnte, und eine endlose
Kette, wenn der Guard auch die erlaubten Requests loggte
(:literal:`logging.allowedSampleRate` 1). Ein Request, den der Writer später
sendet, etwa aus einem Promise-Callback oder am Ende des Web-Requests, zählt als
Request der Anwendung. Während der Writer einen Eintrag sendet, fehlt eine
Ablehnung im Log, wenn ein Promise-Callback der Anwendung einen Request an den
Server und Port startet, die der Eintrag nennt, und die Policy ihn aus demselben
Grund ablehnt; der Request wird abgelehnt und gezählt. Siehe
:ref:`api-nested-requests-send`.

Eine Proxyvariable zählt nur, wenn die Umgebung des PHP-Prozesses selbst sie
enthält. Unter PHP-FPM sah die Prüfung auch die Variablen des aktuellen
Requests, sodass eine leere Request-Variable eine gleichnamige Proxyvariable
des Prozesses verbarg. PHP-FPM 8.2 ab 8.2.17, 8.3 ab 8.3.4 und jede Version ab
8.4 führen dort zusätzlich einen eingehenden :literal:`Proxy`-Header als
:literal:`HTTP_PROXY` auf. Sendete ein Client diesen Header, wurde jeder
geschützte Request seines Web-Requests mit :literal:`proxy_unsupported`
abgelehnt, sofern der Webserver den Header nicht entfernte. Frühere
PHP-FPM-Versionen listen eine Kopie von :php:`$_SERVER` oder :php:`$_ENV`, aus
der PHP den Header entfernt; :literal:`HTTP_PROXY` ist dort immer die Variable
des Prozesses. FastCGI-Parameter zählen nicht mehr als Proxyvariablen. Guzzle
macht aus :literal:`HTTPS_PROXY` und :literal:`NO_PROXY` in :php:`$_SERVER`
weiterhin eine Proxyoption, die der Guard ablehnt, aber nur für einen Client,
dessen Konfiguration keinen Schlüssel :literal:`proxy` hat, etwa einen vom
Kernel ohne diese Option gebauten. TYPO3 übergibt seine Einstellung
:literal:`HTTP.proxy`, standardmäßig null, an jeden Client, den es erzeugt,
und die Clients dieser Extension übernehmen sie. Mit diesem Standard bleiben
die beiden Parameter wirkungslos: Ein geschützter Request, der mit
:literal:`proxy_unsupported` abgelehnt wurde, wenn der Webserver einen von
ihnen setzte, geht jetzt ohne Proxy hinaus. :literal:`ALL_PROXY` und
:literal:`http_proxy` als FastCGI-Parameter, die weder libcurl noch Guzzle
liest, werden für keinen Client mehr abgelehnt. Unter Windows, wo jede
Schreibweise eines Namens dieselbe Variable findet, nennt der Doctor jede
Proxyvariable einmal statt unter bis zu drei Schreibweisen. Siehe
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

Public Fetch nennt im Header :literal:`User-Agent` die aktuelle Release-Reihe,
:literal:`HTTP-Guard-PublicFetch/0.2`. Der Betreiber eines Servers kann eine
Regel für den bisherigen Wert :literal:`HTTP-Guard-PublicFetch/0.1` haben.

:literal:`http-guard:doctor` meldet :literal:`configuration_invalid` mit
Exitcode 3, wenn ein Projekt eine eigene Klasse an die Stelle der Client-Factory
des Core gesetzt hat und deren Clients die Handler des Guards auslassen. Dann
prüft nichts die Requests der Request-Factory von TYPO3 und des Clients im
Container, der Befehl antwortete aber mit :literal:`protected: true`. Dasselbe
meldet er, wenn Guzzle die HTTP-Einstellungen von TYPO3 ablehnt, etwa eine
fehlerhafte :literal:`base_uri`, und keinen Client erzeugt: Dann scheitert jeder
Request.

:literal:`http-guard:policy-check` wendet die Einstellung
:literal:`HTTP.force_ip_resolve` von TYPO3 an, wie jede Anfrage. Der Befehl gab
:literal:`allow` für einen Host ohne genehmigte Adresse dieser Familie aus,
obwohl dessen Anfragen mit :literal:`resolution_unverified` abgelehnt werden.

.. _changelog-020-connections:

Gebundene Nicht-HTTP-Verbindungen
---------------------------------

Verbindungsprofile unter dem neuen Konfigurationsschlüssel
:literal:`connections` binden ausgehende Verbindungen, die kein HTTP sprechen,
an die Adress-Policy. :php:`ConnectionClientFactoryInterface` erzeugt einen
Client für Dateiübertragungen per :literal:`ftp`, :literal:`ftpes` und
:literal:`ftps` sowie geschützte Sockets für :literal:`tcp`, :literal:`tls`,
:literal:`ssh` und :literal:`sftp`. Ein Socket eines Profils mit
:literal:`ssh` oder :literal:`sftp` wird erst geliefert, nachdem der von der
SSH-Bibliothek des Aufrufers gemeldete Serverschlüssel einem im Profil
gepinnten Schlüssel entsprach. Die Clients verwenden Host-Normalisierung,
kontrollierte DNS-Auflösung, Adressklassifikation, Betreiber-Sperren, das
Pinning der Adressen, die drei Modi und Entscheidungsereignisse wieder.
:literal:`http-guard:connection-check` listet die Profile und bewertet eines,
ohne eine Verbindung zu öffnen.

Die Datenverbindung einer FTP-Übertragung geht nur an die Adresse der
Kontrollverbindung und im Modus enforce nur an einen Port innerhalb von
:literal:`dataPorts` des Profils. Ein :literal:`tls`-Profil braucht seinen Hostnamen als DNS-Eintrag
des Zertifikats; der Common Name zählt nicht.
:literal:`http-guard:config-check` und :literal:`http-guard:doctor` führen
Verbindungsprofile mit überfälliger Prüfung auf, und :literal:`config-check`
zählt die Profile.

Ohne Verbindungsprofile ändert diese Funktion weder das Verhalten noch die
Policy-Revision einer Installation. SFTP und SSH laufen über eine SSH-Bibliothek auf einem
geschützten Socket; HTTP Guard liefert keine SSH-Implementierung. Kein
automatisierter Test kontaktiert einen echten FTP- oder SSH-Server; die
Clients liefen von Hand gegen vsftpd 3.0.5 und, mit phpseclib 3.0.60, gegen
OpenSSH 10.0p2. Vor der Rückkehr zu einem Release ohne Verbindungsprofile ist
der Schlüssel :literal:`connections` zu entfernen: Ein solches Release weist
die Konfiguration zurück. Siehe :ref:`connections` und
:ref:`adr-0019`.

.. _changelog-015:

Version 0.1.5 (2026-12-09)
==========================

Diese Alpha-Wartungsversion veröffentlicht die Umfirmierung und akzeptiert
weitere TYPO3-Patch-Releases. Das HTTP-Schutzverhalten bleibt unverändert.

Die Extension unterstützt jetzt jedes TYPO3-13.4-Release ab 13.4.12 und jedes
14.3-Release: Composer verlangt ``typo3/cms-core`` ``^13.4.12 || ^14.3``,
die klassischen Metadaten deklarieren ``13.4.12-14.3.99``. Core 13.4.0 bis
13.4.11 bleiben ausgeschlossen, weil ihrem ``RequestFactory::request()`` der
vierte Parameter ``?string $context`` fehlt. Die Laufzeitprüfung der
Core-Eltern-API bleibt unverändert.

Als Autorin und Firma nennen ``ext_emconf.php`` und ``composer.json`` jetzt
die Lufox Digital GmbH, vormals Netresearch DTT GmbH, mit der Kontaktadresse
typo3@lufox.de in ``ext_emconf.php`` und Links zur GitHub-Organisation
``lufox-digital``. Paketname, PHP-Namespaces und Extension-Schlüssel bleiben
unverändert. Das Extension-Icon und die Überschriftenlinie beider
Handbuchsprachen folgen dem Lufox-Design.

Die CI führt die Testmatrix zusätzlich mit PHP 8.6 aus und qualifiziert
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
Längenangabe und die Nutzdaten innerhalb der bestehenden Frist stückweise lesbar
werden.
Der projektspezifische Test-Runner ist direkt ausführbar.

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

Dieser Alpha-Patch gleicht den kanonischen Build und die Git-Quellarchive an den
Paketumfang des TER an. Die beiden Editor-Konfigurationsdateien der Dokumentation
bleiben im Repository und werden aus den installierbaren Archiven ausgeschlossen.

Die Prüfung unveränderlicher Quellstände liest ausschließlich ihre beiden
expliziten Entwicklungsdatei-Deklarationen als Daten. Historische Releases
behalten ihren dokumentierten Paketinhalt.

.. _changelog-012:

Version 0.1.2 (2026-10-11)
==========================

Diese Alpha-Wartungsversion präzisiert die Behandlung ungültiger Eingaben
und den Transfer-Lifecycle. IPv4-/DNS-Authorities in eckigen Klammern und
ungültige Resolverdatensätze werden vor dem Verbindungsplan abgelehnt.
Konfiguration und Transportoptionen werden validiert; Leases ohne Request
oder unterstützte Laufzeit werden beendet und freigegeben. Meldungen bleiben
begrenzt und enthalten keine vertraulichen Rohdaten.

Die Entwicklung verwendet den gemeinsamen Coding-Style, statische Analyse
auf Level 10, Architektur-, Fuzz-, Policy-Performance- und Mutationstests
für vollständige Dateien. Coverageberichte beziehen sich auf gemessene
Repositorypfade; die Releaseprüfung nutzt unterstützte Provenanceoptionen.
Symfony Console 8 ist neben 7.4 in kompatiblen Dependencygraphen zulässig.

Alle vierzehn ursprünglichen nummerierten Architekturvorschläge stehen wieder
vollständig auf Englisch und Deutsch unter :ref:`adr-index`. ADR-0015 bis
ADR-0018 dokumentieren die angenommenen Entscheidungen zu Paketaufbau,
öffentlicher RequestFactory, kontrollierten DNS-Abfragen und Einmal-cURL-Factory
sowie deren Bezug zu den historischen Vorschlägen. Die Wiederherstellung
ändert kein Laufzeitverhalten und macht geplante Tests nicht zu ausgeführten.

Aktuelle Anforderungen und Entscheidungen stehen im Handbuch, Tests unter
Tests und unterstützende Werkzeuge unter Build. Originalentwürfe, alte Läufe
und die externe Vault-Referenzintegration bleiben in unveränderter Git-Historie.
Die Extension enthält weiterhin ihren Sicherheitskern und das englische und
deutsche Handbuch in einem Paket. Der registrierte RequestFactory-Pfad erhält
Standardschutz ohne eine Vault-Migration.

Version 0.1.1 (2026-10-09)
==========================

Die Ereignisauswahl des gemeinsamen DCO-Workflows wurde für Pull Requests und
Main-Pushes korrigiert. Die tatsächlich veröffentlichten Artefakte und ihre
Prüfung sind unter :ref:`release-provenance` dokumentiert.

Version 0.1.0 (2026-10-09)
==========================

Erster Alpha-Quellstand mit eingebettetem Sicherheitskern, TYPO3-Integration,
Endpoint-Clients, kontrolliertem nativem Transport und Offline-Diagnose.
Der Publisher des ersten Tags wurde vor Artefakten und TER-Veröffentlichung
blockiert. Version 0.1.1 behielt den Schutz bei und korrigierte diesen Workflow.

Der `vollständige Changelog des Repositorys
<https://github.com/lufox-digital/typo3_http_guard/blob/main/CHANGELOG.md>`_
erhält die Originaleinträge. Prüfergebnisse gelten für ihren dokumentierten
Quellstand und nicht automatisch für spätere Versionen. Der Alpha-Status
belegt keine menschliche Sicherheitsprüfung, keinen Betreiberpilot, keine
Zertifizierung und keine externe Freigabe des Online-Handbuchs.
