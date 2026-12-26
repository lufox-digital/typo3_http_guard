.. _api:

=================
Clients verwenden
=================

Die öffentlichen Interfaces stehen unter :php:`Netresearch\HttpGuard` und
werden durch TYPO3-Services bereitgestellt. Anwendungen sollen gebundene
PSR-18-Clients oder Public Fetch injizieren. Der interne Guzzle-Client und
sein Fortschritts-/Abbruchtreiber gehören zusammen und bilden keine
zusätzliche öffentliche Credential-API.

.. _api-core:

Gewöhnliche Core-Anfragen
========================

Der registrierte Core-Pfad erhält die öffentliche Standardpolicy. Bereits
vorhandene unterstützte Core-Middleware und Kontextrestriktionen bleiben
zusätzlich wirksam. Ein gewöhnlicher Aufruf kann beispielsweise so aussehen:

.. code-block:: php
    :caption: Öffentlicher Abruf mit TYPO3 RequestFactory

    $response = $requestFactory->request(
        'https://www.example.org/document.json',
        'GET',
        ['timeout' => 10, 'http_errors' => false],
    );

:php:`$requestFactory` ist ein injizierter
:php:`TYPO3\CMS\Core\Http\RequestFactory`. Für öffentliche Inhalte aus
unvertrauenswürdigen URLs ist :ref:`api-public-fetch` die engere API.
RequestFactory-Anfragen übernehmen durch ein konfiguriertes Endpoint-Profil
keine internen Rechte.

Mancher Code erzeugt die Factory selbst und übergibt das eine Argument der
Core-Klasse:

.. code-block:: php
    :caption: Eine Factory, die kein Service des Containers ist

    GeneralUtility::makeInstance(RequestFactory::class, $guzzleClientFactory);

Auch er erhält eine geschützte Factory; sie sendet mit der übergebenen
Client-Factory. Ist diese Client-Factory eine eigene Klasse und nicht die, die
der Container verwendet, lehnt der Modus :literal:`enforce` jede Anfrage mit
:literal:`configuration_invalid` ab, denn eine solche Klasse kann die Handler
des Guards weglassen. Der Modus :literal:`observe` meldet
:literal:`would_deny` und sendet die Anfrage.

.. _api-endpoint:

Gebundene Integrationsclients
=============================

.. php:class:: Netresearch\HttpGuard\EndpointClientFactoryInterface

    .. php:method:: forEndpoint(string $configuredEndpointId)
        :returntype: Psr\Http\Client\ClientInterface

        Erzeugt einen Client mit einem konfigurierten Endpoint-Profil.
        Unbekannte, fremde oder abgelaufene Bindungen werden abgelehnt.

Die Profil-ID steht im vertrauenswürdigen Servicecode oder dessen
Dependency-Injection-Konfiguration. Sie wird nicht aus der jeweiligen
Benutzeranfrage übernommen. Das folgende Beispiel verwendet das Profil
aus :ref:`configuration-example`:

.. literalinclude:: _ErpClient.php
    :language: php
    :caption: Classes/Service/ErpClient.php im Sitepackage

.. literalinclude:: _Services.yaml
    :language: yaml
    :caption: Services dazu in Configuration/Services.yaml des Sitepackage

Mit :literal:`lazy` erzeugt der Container den Client erst für dessen erste
Anfrage. Diese Zeile sollte bleiben: :php:`forEndpoint()` scheitert mit
:literal:`grant_invalid`, wenn die Policy kein solches Profil hat und, im Modus
:literal:`enforce`, wenn das Profil abgelaufen ist. Ohne :literal:`lazy`
geschieht das, sobald TYPO3 den Service erzeugt. Braucht zum Beispiel eine
Middleware des Frontends den Service, endet dann jede Seite mit HTTP 500, auch
eine Seite, die nichts an das ERP-System sendet. Mit :literal:`lazy` scheitert
nur die Anfrage, und der Code, der sie sendet, kann die Exception abfangen. Ihre
Meldung nennt das Profil. Ein Service, der :php:`forEndpoint()` selbst aufruft,
sollte das erst kurz vor dem Senden tun, nicht im Konstruktor.

.. warning::
    Der Eintrag unter :literal:`arguments` darf nicht fehlen. Der allgemeine Client
    von TYPO3 hat denselben Typ, deshalb injiziert TYPO3 sonst ihn, und zwar ohne
    Meldung. Der Guard prüft die Anfragen dann gegen die öffentliche
    Standardpolicy: Interne Systeme bleiben gesperrt, aber die Methoden, die
    Origin und das Ablaufdatum des Profils gelten nicht. Senden Sie in einem Test
    eine Anfrage an eine andere öffentliche Origin. Ein gebundener Client lehnt
    sie mit :literal:`endpoint_mismatch` ab.

Der Client prüft Origin, Methode und alle aufgelösten Adressen bei jedem
Versand. PSR-18 :php:`sendRequest()` folgt keinem Redirect und gibt auch
HTTP-Fehlerantworten wie 404 oder 500 als Response zurück. Netzwerkfehler
und Policyablehnungen bleiben Exceptions. Ein Policyfehler darf nicht durch
einen ungeschützten Ersatzclient umgangen werden.

.. _api-public-fetch:

Public Fetch
============

.. php:class:: Netresearch\HttpGuard\PublicFetchClientInterface

    .. php:method:: fetch(Psr\Http\Message\UriInterface $uri, string $method = 'GET', Netresearch\HttpGuard\PublicFetchLimits $limits = new PublicFetchLimits())
        :returntype: Psr\Http\Message\ResponseInterface

        Akzeptiert ausschließlich GET oder HEAD und baut einen eigenen
        öffentlichen Request ohne geerbte Zugangsdaten oder Body auf.

Public Fetch übernimmt keine Authentifizierung, Cookies, Clientzertifikate,
SSL-Keys, benutzerdefinierte Headers, Bodies oder Query-Defaults eines anderen
Clients. In den Modi observe und disabled gelten die nativen Optionen in
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['curl']` trotzdem auch hier wie für
jeden Request von TYPO3, auch ein dort gesetztes Login. Der Modus enforce lehnt
einen Request mit solchen Optionen ab. Seine feste Headerliste besteht aus
:literal:`Accept`, :literal:`Accept-Encoding` und :literal:`User-Agent`. Die
Query einer zulässigen Ziel-URI bleibt Bestandteil dieser URI; sie wird nicht
geloggt. Erlaubte öffentliche Redirects können eine andere Origin erreichen,
ohne dass Geheimnisse eines ursprünglichen Integrationsrequests mitwandern.

.. literalinclude:: _PublicDocument.php
    :language: php
    :caption: Roh-URL vor Erstellung eines PSR-7-Objekts prüfen

Für einen Benutzerabruf wird keine Endpoint-ID akzeptiert. Private Ziele
bleiben auch dann gesperrt, wenn das Projekt ein gleichnamiges internes
Endpoint-Profil besitzt.

.. _api-public-fetch-limits:

Grenzen für Größe und Zeit
--------------------------

Der Server hinter der URL bestimmt, wie viel er sendet und wie lange das dauert.
Aus einer kleinen komprimierten Antwort kann eine sehr große werden, und eine
Antwort kann ohne Ende weiterlaufen. Jeder Abruf hat deshalb Grenzen, in jedem
Modus des Guards:

.. list-table:: Argumente von :php:`PublicFetchLimits`
    :header-rows: 1

    * - Argument
      - Standard
      - Was es begrenzt
    * - :php:`maxBytes`
      - 10485760 (10 MiB)
      - Den Body, gezählt nach dem Entpacken
    * - :php:`seconds`
      - 30
      - Den ganzen Abruf mit seinen Namensauflösungen, Redirects und
        wiederholten Anfragen
    * - :php:`connectSeconds`
      - 10
      - Den Aufbau einer Verbindung

Ein kürzerer :literal:`timeout` oder :literal:`connect_timeout` in den
HTTP-Einstellungen von TYPO3 gilt weiterhin. Die Übertragung endet an der Grenze,
und nichts darüber wird gespeichert. Nur eine Namensauflösung wird nicht
unterbrochen: Läuft die Zeit währenddessen ab, endet der Abruf nach ihr. Wie
lange eine Auflösung des Guards dauern kann, steht unter :ref:`security-dns`. In
den Modi :literal:`observe` und :literal:`disabled` löst auch libcurl den Namen
auf, mit dem Resolver des Systems.

Eine mehrfach komprimierte Antwort wird abgelehnt. Schon wenige Kilobyte davon
zu entpacken kann Minuten dauern, und nichts kann libcurl dabei unterbrechen. Im
Modus :literal:`enforce` prüft der Guard dafür jede Headerzeile. In den anderen
Modi hat er nur die Response, die Guzzle daraus erzeugt. Guzzle vor 7.17.4 und
8.6.4 kann dabei Zeilen verlieren, sodass ein Server dort verbergen kann, wie
oft seine Antwort komprimiert ist: Eine neuere Version von Guzzle verwenden.
Diese Modi lehnen auch eine einfach komprimierte Antwort ab, wenn der Server
selbst den Header :literal:`X-Encoded-Content-Encoding` sendet, mit dem Guzzle
eine Komprimierung nennt, die es entfernt hat.

Für die Headerzeilen einer Antwort gelten eigene Grenzen, einschließlich der
Zeilen nach dem Body und derer vorläufiger Antworten. Im Modus
:literal:`enforce` sind es 256 KiB und 2000 Zeilen. In den anderen Modi sendet
Guzzle die Anfrage, und nur libcurl setzt Grenzen: 300 KiB vor dem Body ab
Version 8.3.0 und 5000 Zeilen ab Version 8.14.0. Mit einem älteren libcurl
beschäftigen viele tausend kurze Zeilen Guzzle 8 länger, als die Zeit erlaubt.

Die Grenzen hängen von den Guzzle-Optionen :literal:`sink` und
:literal:`on_headers` ab. Ein eigener Handler darf sie nicht ersetzen.

Andere Grenzen übergeben Sie beim Aufruf:

.. code-block:: php
    :caption: Engere Grenzen für eine Linkvorschau

    $response = $client->fetch(
        new Uri($url),
        limits: new PublicFetchLimits(maxBytes: 2_097_152, seconds: 5),
    );

.. _api-public-fetch-errors:

Exceptions eines Abrufs
-----------------------

Ein Fehlerstatus wie 404 ist eine Response. Jeder andere Fehler ist eine
Exception, die :php:`Psr\Http\Client\ClientExceptionInterface` implementiert:

*   :php:`OutboundPolicyExceptionInterface`: Die Policy lehnt die URL, eine ihrer
    Adressen, einen Redirect oder die Methode ab. Im Modus :literal:`enforce`
    lehnt sie auch einen Redirect auf eine ungültige URL ab und einen Hostnamen,
    den der Guard nicht auflösen kann, dann mit dem Ursachencode
    :literal:`resolution_unverified`. Ein Tippfehler im Hostnamen führt dazu,
    aber auch ein DNS-Server, der kurz ausfällt; ein späterer Versuch kann also
    gelingen.
*   :php:`PublicFetchLimitException`: Die Antwort ist zu groß oder mehrfach
    komprimiert, oder der Abruf dauert zu lange.
*   Eine Exception von Guzzle: Der Server bricht seine Antwort ab oder leitet zu
    oft weiter, oder er ist nicht oder nicht innerhalb von
    :php:`connectSeconds` erreichbar. Dasselbe gilt, wenn sich die Antwort nicht
    speichern lässt, zum Beispiel weil die Festplatte voll ist, und in den Modi
    :literal:`observe` und :literal:`disabled` für einen Redirect auf eine
    ungültige URL und für einen Hostnamen ohne Adresse. Kam keine Verbindung
    zustande, implementiert die Exception auch
    :php:`Psr\Http\Client\NetworkExceptionInterface`. Ihre Meldung kann die URL
    enthalten; zeigen Sie sie deshalb nicht den Besuchern.

Fangen Sie die erste vor :php:`ClientExceptionInterface` ab, denn sie
implementiert auch dieses Interface.

.. _api-raw-uri:

Roh-URLs und PSR-7
=================

:php:`TargetNormalizer::assertRawUri(string $uri)` prüft verbotene Syntax,
solange die unveränderte Zeichenkette vorhanden ist. Backslashes,
Steuerzeichen, Bytes, die kein gültiges UTF-8 sind, und ungültige rohe
Schreibweisen sind vor der URI-Erstellung abzulehnen. Aus jeder URL, die diese
Prüfung besteht, lässt sich ein URI-Objekt erzeugen.

Ein Fragment wie :literal:`#preise` ist für den Browser bestimmt, der die Seite
anzeigt. Kein Client sendet es, deshalb gehört es nicht zum Ziel. Der Guard
entfernt es aus der URL eines RequestFactory-Aufrufs, aus einer PSR-7-Anfrage
und aus dem :literal:`Location`-Header eines Redirects; den Rest prüft er und
fragt ihn an. :php:`assertRawUri()` lehnt jedes :literal:`#` ab. Kann ein Link
einen Anker haben, dann rufen Sie zuerst
:php:`TargetNormalizer::withoutFragment(string $url)` auf, prüfen das Ergebnis
und verwenden nur dieses Ergebnis.

Ein PSR-7-URI-Objekt kann Eingaben bereits kodiert haben. Ein späterer
PSR-18-Client kann diese Information nicht rekonstruieren. Deshalb prüft der
TYPO3-RequestFactory-Adapter rohe Strings vor Guzzle. Eigene
PSR-18-Anwendungen prüfen die ursprüngliche URL selbst, wie im
Public-Fetch-Beispiel. Diese Grenze gilt auch für rohe Vault-Resource-URLs vor
Erstellung eines RequestInterface-Objekts.

.. _api-errors:

Policyfehler behandeln
=====================

:php:`PolicyException` implementiert
:php:`OutboundPolicyExceptionInterface`. Die Methode :php:`reasonCode()`
liefert einen stabilen Code aus :ref:`operations-reasons`. Die Klasse hat für
jeden Code eine Konstante, zum Beispiel
:php:`PolicyException::ADDRESS_FORBIDDEN`. Nach dem Code kann die Meldung die
Ursache erklären, zum Beispiel, welche Option der Policy falsch ist. Der
Wortlaut kann sich ändern; auszuwerten ist der Code. Exceptiontexte enthalten
keine URL, Zugangsdaten oder Request-Bodies. Anwendungen können den Code für
eine verständliche Fehlermeldung verwenden; Geheimnisse oder vollständige
Requests gehören nicht in einen ergänzenden Fehlerlog.

Meist kommt eine Ablehnung, bevor etwas gesendet wurde. Der Server kann die
Anfrage aber verarbeitet haben, wenn seine Antwort ein Redirect war, den die
Policy nicht erlaubt, oder wenn die letzte Prüfung hinter der Verbindung eine
andere Adresse gefunden hat als die freigegebenen. Eine Anfrage, die nicht
zweimal ankommen darf, ist deshalb nicht zu wiederholen.

Die Exception erweitert :php:`GuzzleHttp\Exception\TransferException`. Code,
der auf einen nicht erreichbaren Server vorbereitet ist und diese Klasse oder
:php:`GuzzleException` fängt, behandelt eine Ablehnung deshalb genauso:
:php:`GeneralUtility::getUrl()` gibt :php:`false` zurück, und der
Fehlerseiten-Handler des Core antwortet mit seiner eigenen Meldung und Status
404, wenn die konfigurierte Fehlerseite abgelehnt wird. Wer eine Ablehnung von
anderen Fehlern unterscheiden will, fängt
:php:`OutboundPolicyExceptionInterface` vor den Exceptions von Guzzle. Von
:php:`getUrl()` prüft der Guard nur URLs, deren Schema kleingeschrieben ist;
siehe :ref:`security-coverage`.

Eine Ablehnung ist keine :php:`ConnectException`, weil Retry-Middleware diese
üblicherweise wiederholt, und keine :php:`RequestException`. Code, der nur diese
beiden fängt, fängt sie nicht. Eine Middleware, die nach jeder
:php:`GuzzleException` wiederholt, muss :php:`OutboundPolicyExceptionInterface`
auslassen: Eine abgelehnte Anfrage zu wiederholen ändert nichts.
:php:`getRequest()` gibt eine leere Anfrage zurück und
:php:`getHandlerContext()` ein leeres Array, damit ein Log der Exception weder
Adresse noch Header oder Body enthält.

.. _api-sdk-options:

SDK-Optionen und Streaming
=========================

Im kontrollierten RequestFactory-/SDK-Pfad bleiben reguläre Request-Bodies,
Headers und unterstützte Authentifizierung wirksam. :literal:`timeout` und
:literal:`connect_timeout` akzeptieren endliche nicht negative Zahlen,
einschließlich null. :literal:`verify` akzeptiert Boolean oder ein lesbares
CA-Bundle, unter Beachtung der TLS-Policy. Lesbare Clientzertifikate und
SSL-Keys ermöglichen mTLS. :literal:`sink` kann in einen Dateipfad, eine
Resource oder einen PSR-7-Stream schreiben, ohne eine zweite eigene
Responsekopie im Guard anzulegen. Der Modus enforce verweigert eine URL an der
Stelle eines Zertifikats, eines Schlüssels oder eines CA-Bundles und eine
FTP-URL in :literal:`sink`: Um eine solche Datei anzusehen, würde PHP sich mit
diesem Server verbinden.

Unterstützte Callbacks wie :literal:`on_headers`, :literal:`on_stats` und
:literal:`progress` bleiben erhalten; ihre Exceptions beenden den
zugehörigen Transfer. HTTP 1.0, 1.1 und 2 sind qualifiziert, HTTP/3 nicht.
Die IP-Familienoption :literal:`force_ip_resolve` nimmt :literal:`v4` oder
:literal:`v6` an. Sie wählt unter den genehmigten Adressen aus und erweitert
keine Adressfreigabe: Jede Adresse der Antwort wird weiterhin geprüft. Ohne
genehmigte Adresse der gewählten Familie lehnt der Modus enforce den Request mit
:literal:`resolution_unverified` ab; der Modus observe meldet diesen Grund als
:literal:`unverifiable` und sendet den Request.

Ein Callback, Resolver, Decision-Reporter oder Log-Writer darf über
denselben Client einen weiteren geschützten Request senden. Dieser
verschachtelte Request läuft als eigener Versuch. Der auslösende Transfer
wird dabei weder erneut vorbereitet noch ein zweites Mal gesendet und läuft
weiter, sobald der verschachtelte Request beendet ist. Der verschachtelte
Request nutzt denselben Resolver, Decision-Reporter und Log-Writer.

Entscheidungen über Anfragen, die ein Log-Writer sendet, während er ein
Entscheidungsereignis des Guards schreibt, zählt der Guard nur, ebenso
Entscheidungen über Anfragen, die aus deren Antworten folgen, etwa durch einen
Redirect. Sonst würde jedes Ereignis das nächste verursachen. Einmal je Minute
steht die Ablehnung einer solchen Anfrage im Log, damit zu erkennen ist, dass
die Policy das Log-System ablehnt.

Eine Anfrage, mit der ein Log-Writer einen Eintrag von anderem Code sendet, ist
eine gewöhnliche Anfrage. Jede ihrer Ablehnungen steht im Log, bis zur
Obergrenze :literal:`logging.denyRateLimitPerMinute`. Verbraucht ein abgelehntes
Log-System diese Obergrenze, fehlen weitere Ablehnungen derselben Minute im Log.
Die Adresse des Log-Systems am besten vorher mit
:literal:`http-guard:policy-check` prüfen.

Während der Log-Writer auf seine Anfrage wartet, können Promise-Callbacks der
Anwendung weitere Anfragen senden. Deren Ablehnungen stehen im Log. Der Guard
erkennt, wessen Anfrage ein Callback sendet, wenn der Callback die Antwort oder
den Fehler selbst erhält. Erhält der Callback einen daraus gebildeten Wert, etwa
ein Token oder die Liste von :php:`Utils::settle()`, erkennt der Guard das
nicht. Dann zählt er eine Erlaubnis nur, und eine Ablehnung steht je Server und
Grund einmal pro Minute im Log.

Ein Log-Writer, der seine Einträge sammelt und später sendet, zum Beispiel am
Ende des Prozesses, sendet Anfragen wie jeder andere Code: Der Guard
protokolliert die Entscheidungen darüber. Das gilt auch für eine Anfrage, die
ein solcher Callback sendet, nachdem der Writer zurückgekehrt ist. Ein solcher
Writer sollte einmal senden und nicht so lange, bis nichts mehr übrig ist, denn
mit dem Wert 1 für :literal:`logging.allowedSampleRate` verursacht jede Anfrage
den nächsten Eintrag.

Ein eigener Decision-Reporter, der bei jedem Ereignis eine Anfrage sendet, muss
die Ereignisse überspringen, deren Eigenschaft :php:`nested` den Wert
:php:`true` hat. Ein eigener Resolver, der bei jedem Aufruf eine Anfrage sendet,
muss die Aufrufe überspringen, die seine eigene Anfrage auslöst. Sonst
verschachteln sich die Anfragen ohne Ende. Die Ereignisse anderer Anfragen, über
die der Guard in der Zwischenzeit entscheidet, erhält der Reporter nach seiner
Rückkehr.

Ein Promise-Callback darf auch auf einen anderen ausstehenden Transfer desselben
Clients warten, außer dieser wird in diesem Moment vorbereitet oder steckt in
einem seiner Callbacks, wie unten beschrieben.

Ein Log-Writer, der die Log-Einträge an einen Server im internen Netz sendet,
braucht den Client, der an ein Endpoint-Profil gebunden ist, siehe
:ref:`api-endpoint`. Diesen Client gibt es in jedem Modus erst nach dem Boot: Er
ist beim Schreiben eines Eintrags anzufordern, nicht im Konstruktor des Writers.
Ein Eintrag kann auch früher kommen, zum Beispiel für eine PHP-Warnung in einer
:file:`ext_localconf.php`; :php:`forEndpoint()` wirft dann eine Exception. TYPO3
gibt jede Exception eines Writers an den Code weiter, der den Log-Eintrag
schreibt, und während des Boots beendet sie TYPO3, wenn niemand sie fängt.
Deshalb sind die Exceptions beider Aufrufe zu fangen:

.. code-block:: php
    :caption: Classes/Log/LogServerWriter.php in einem Sitepackage

    <?php

    declare(strict_types=1);

    namespace Vendor\SitePackage\Log;

    use GuzzleHttp\Psr7\Request;
    use Netresearch\HttpGuard\EndpointClientFactoryInterface;
    use Psr\Http\Client\ClientInterface;
    use Throwable;
    use TYPO3\CMS\Core\Log\LogRecord;
    use TYPO3\CMS\Core\Log\Writer\AbstractWriter;
    use TYPO3\CMS\Core\Log\Writer\WriterInterface;
    use TYPO3\CMS\Core\Utility\GeneralUtility;

    final class LogServerWriter extends AbstractWriter
    {
        private ?ClientInterface $client = null;

        public function writeLog(LogRecord $record): WriterInterface
        {
            try {
                $this->client ??= GeneralUtility::makeInstance(
                    EndpointClientFactoryInterface::class,
                )->forEndpoint('log-server');
                $this->client->sendRequest(new Request(
                    'POST',
                    'https://logs.internal.example/entries',
                    [],
                    (string) $record,
                ));
            } catch (Throwable) {
                // TYPO3 bootet noch, das Profil fehlt oder ist abgelaufen,
                // oder der Log-Server ist nicht erreichbar.
            }

            return $this;
        }
    }

Ein solcher Writer eignet sich für wenige Einträge. Jeder Eintrag wartet auf die
Antwort des Log-Servers, mehrere Einträge einer Seite summieren sich, und die
wartenden PHP-Prozesse fehlen allen anderen Besuchern. Mehr Einträge sind besser
in eine Datei zu schreiben, die ein Log-Shipper sendet.

Seine Zeitlimits bezieht der Client nur aus den HTTP-Einstellungen von TYPO3,
und der Standard von :literal:`HTTP.timeout` ist kein Limit. Ein Log-Server, der
die Verbindung annimmt, aber nicht antwortet, kann dann die ganze Website
anhalten. :literal:`HTTP.timeout` und :literal:`HTTP.connect_timeout` sind auf
ein bis zwei Sekunden zu setzen. Diese Werte gelten für jeden HTTP-Client von
TYPO3, der keine eigenen setzt.

Daneben ist ein File-Writer von TYPO3 zu konfigurieren: Er behält die Einträge,
die der Guard schreibt, die aber den Log-Server nicht erreichen. Die Ursache
nennt er nicht, wenn das Profil fehlt oder im Modus enforce abgelaufen ist:
:php:`forEndpoint()` lehnt es ab, bevor es einen Request gibt, also gibt es
keine Entscheidung zu loggen. Kommt beim Log-Server nichts an, ist das Profil zu
prüfen:

.. code-block:: bash
    :caption: In einer klassischen Installation den Pfad des Befehls ersetzen

    vendor/bin/typo3 http-guard:policy-check \
        https://logs.internal.example/entries --endpoint log-server

:literal:`grant_invalid` bedeutet, dass das Profil fehlt oder abgelaufen ist.
Der Befehl prüft einen GET-Request, daher antwortet er für ein Profil, das nur
:literal:`POST` erlaubt, mit :literal:`endpoint_mismatch`. Das bestätigt, dass
es das Profil gibt und es nicht abgelaufen ist. Ein falsches Schema, ein
falscher Host oder ein falscher Port im Profil führt zur selben Antwort, und der
Befehl löst dann keine Adresse auf. Die drei Angaben und
:literal:`allowedCidrs` sind mit dem Log-Server zu vergleichen, und der Writer
ist mit einem echten Log-Eintrag zu testen.

Ein Transfer kann nicht fortschreiten, solange er vorbereitet wird, was
seinen Resolver, Decision-Reporter und Log-Writer einschließt, oder solange
einer seiner Callbacks :literal:`on_headers`, :literal:`on_trailers`,
:literal:`progress` oder :literal:`on_stats` läuft. Ein synchrones Warten
auf diesen Transfer während eines solchen Aufrufs kann nie bedient werden,
gleich ob es aus dem Aufruf selbst kommt oder aus Code, der darin läuft. Ein
Promise-Callback eines anderen Transfers läuft zum Beispiel darin, wenn der
Decision-Reporter oder Log-Writer des erwarteten Transfers einen
verschachtelten Request sendet; ob das geschieht, hängt vom zeitlichen
Ablauf ab. Der Guard beendet das Warten mit einer :php:`LogicException`,
weist den Transfer ab und bricht ihn wie bei einem Abbruch ab, statt den
PHP-Prozess zu blockieren. Ein Transfer, der so während seiner Vorbereitung
scheitert, wird nie gesendet. Drei Fälle liegen außerhalb dieser Prüfung.
Ein zweites :php:`wait()` auf ein Promise, auf das bereits gewartet wird,
lässt die Promise-Bibliothek dieses Promise mit einer
:php:`RejectionException` abweisen, die dann jedes Warten darauf wirft, auch
das erste. Der Transfer wird dadurch nicht abgebrochen: Fängt der wartende
Code die Exception ab und läuft weiter, wird der Request trotzdem gesendet
und seine Antwort verworfen; Exceptions eines Decision-Reporters fängt der
Guard selbst immer ab. Ein Aufrufer, der den Request nach diesem Fehler
wiederholt, sendet ihn unter Umständen zweimal. Ein Warten aus einer Methode
eines vom Aufrufer übergebenen
Body- oder Sink-Streams, die der native Handler aufruft, während er läuft,
um den Request-Body zu streamen oder die Antwort zu schreiben, wird nicht
erkannt und kehrt nicht zurück; ein Request-Body, der während der
Vorbereitung gelesen wird, wie es Guzzle bei einem Body bekannter Größe
unter 1.000.000 Byte tut, fällt unter die Prüfung. Unter Guzzle 8 gilt
dasselbe für ein Warten aus einer vom Aufrufer übergebenen
PSR-17-:literal:`response_factory` und aus der Antwort, die sie erzeugt,
weil der native Handler beide aufruft, während er läuft.

Versionen von :literal:`guzzlehttp/promises` vor 2.6.2 und 3.1.2, die
Composer weiterhin zulässt, lassen den Fehler eines Promise-Callbacks, der
sein eigenes Promise abbricht oder auf es wartet, aus der Promise-Warteschlange
entweichen; die Bibliothek hat das in diesen Versionen behoben. Ein solcher
Fehler beendet den Transfer, den der Guard in diesem Moment antreibt oder auf
den er wartet, auch wenn der fehlgeschlagene Callback zu einem anderen
Transfer gehört. Der Guard weist diesen Transfer ab und bricht ihn ab, und ein
synchrones Warten auf ihn wirft die :php:`LogicException` der Bibliothek.

.. _api-refused-options:

Optionen, die der Guard ablehnt
-------------------------------

Eine Option, die den Weg einer Anfrage ändern könnte oder die der Guard nicht
kennt, lehnt er im Durchsetzungsmodus ab, bevor die Anfrage gesendet wird. Der
Ursachencode ist :literal:`option_forbidden`, sofern die Tabelle keinen anderen
nennt.

..  list-table::
    :header-rows: 1
    :widths: 35 65

    * - Option
      - Abgelehnter Wert
    * - :literal:`proxy`
      - Jeder Proxy, mit :literal:`proxy_unsupported`. Eine leere Zeichenkette,
        ein leeres Array und :php:`null` sind erlaubt.
    * - :literal:`curl`, :literal:`curl_multi`, :literal:`stream_context`,
        :literal:`transport_sharing`
      - Jeder Wert, auch ein leeres Array. Für Digest- und NTLM-Anmeldungen
        setzt Guzzle 7 :literal:`curl` selbst; der Guard erkennt genau diese
        beiden Einstellungen.
    * - :literal:`stream`, :literal:`debug`, :literal:`idn_conversion`
      - Jeder Wert außer :php:`false`
    * - :literal:`read_timeout`, :literal:`crypto_method`,
        :literal:`crypto_method_max`
      - Jeder Wert
    * - :literal:`allow_redirects`
      - Mehr Redirects als :literal:`redirects.max`, mit
        :literal:`redirect_forbidden`
    * - :literal:`verify`
      - :php:`false`, wenn :literal:`tls.requireVerification` gesetzt ist
    * - :literal:`auth`
      - Alles außer einer Liste aus Benutzername, Passwort und, wenn
        gewünscht, :literal:`basic`, :literal:`digest` oder :literal:`ntlm`
    * - :literal:`cert`, :literal:`ssl_key`
      - Eine Datei, die PHP nicht lesen kann, und ein Array ohne Passphrase
    * - Optionen, die der Guard nicht kennt
      - Jeder Wert

Der Typ eines Werts zählt: :literal:`http_errors` akzeptiert :php:`false`, aber
nicht :php:`0`. Guzzle 8 weist einen solchen Wert selbst ab, mit einer
:php:`InvalidArgumentException`. Eine als Text angegebene Zahl, zum Beispiel
:php:`'5'` für :literal:`timeout`, wandelt Guzzle 7 um; Guzzle 8 weist sie ab.
Eine Response-Sink-Datei ist kein alternativer Stream-HTTP-Handler.

Guzzle 8 weist auch die Anfrageoption :literal:`handler` ab. Bei Guzzle 7 ersetzt
sie die Handler des Clients, und die Anfrage wird ohne den Guard gesendet.

.. _api-concurrency:

Mehrere Anfragen gleichzeitig
-----------------------------

Die Anfragen eines Clients kommen gemeinsam voran, wie bei Guzzle. Das gilt für
:php:`requestAsync()`, :php:`GuzzleHttp\Pool` und
:php:`GuzzleHttp\Promise\Utils::settle()`: Wer auf ein Promise wartet, treibt
auch die übrigen Anfragen desselben Clients an. Jeder Client treibt nur seine
eigenen Anfragen an, auch wenn TYPO3 mehrere Clients erzeugt. Eine Anfrage, deren
Promise verworfen wurde, etwa weil eine Exception die Methode vor
:php:`wait()` verlassen hat, sendet daher kein anderer Code.

Eine Namensauflösung blockiert den PHP-Prozess. Der Guard löst die Namen aller
wartenden Anfragen auf, bevor er die erste von ihnen sendet. Fügt ein Pool später
eine Anfrage hinzu, zählt deren Namensauflösung trotzdem zum
:literal:`timeout` der Anfragen, die dann bereits laufen. Wählen Sie für einen
Pool mit vielen verschiedenen Hostnamen einen längeren :literal:`timeout`; wie
lange eine Namensauflösung dauern kann, steht unter :ref:`security`.

Die Option :literal:`delay` hält eine Anfrage um eine Anzahl Millisekunden
zurück. Die Retry-Middleware von Guzzle setzt sie für jeden weiteren Versuch. Der
Guard löst den Namen erst nach dieser Zeit auf und beurteilt die Anfrage dann.
Ist eine Freigabe inzwischen abgelaufen, lehnt er die Anfrage ab.

Abbruch und inkrementelles Streaming benötigen einen Adapter, der den
zugehörigen internen Fortschrittstreiber verwendet. Der aufgezeichnete
nr-vault-Referenzadapter tut dies für seine bestehenden APIs; ein beliebiger zurückgegebener
Guzzle-Client allein garantiert diese Lebensdauerbindung nicht.

.. _api-stability:

Was stabil bleibt
=================

Die öffentliche API besteht aus diesen Typen. Der Code kennzeichnet sie mit
:php:`@api`:

*   :php:`Netresearch\HttpGuard\EndpointClientFactoryInterface`
*   :php:`Netresearch\HttpGuard\PublicFetchClientInterface`,
    :php:`Netresearch\HttpGuard\PublicFetchLimits` und
    :php:`Netresearch\HttpGuard\PublicFetchLimitException`
*   Für :ref:`Verbindungen, die kein HTTP sprechen <connections-usage>`:
    :php:`Netresearch\HttpGuard\ConnectionClientFactoryInterface`,
    :php:`Netresearch\HttpGuard\FileTransferClientInterface`,
    :php:`Netresearch\HttpGuard\TransferCredentials`,
    :php:`Netresearch\HttpGuard\GuardedSocket` und
    :php:`Netresearch\HttpGuard\OutboundConnectionException`
*   :php:`Netresearch\HttpGuard\OutboundPolicyExceptionInterface` und
    :php:`Netresearch\HttpGuard\PolicyException`
*   :php:`Netresearch\HttpGuard\TargetNormalizer`, aber nur dessen Methoden
    :php:`assertRawUri()` und :php:`withoutFragment()`

Eine Änderung dieser Typen, an der eine Extension scheitern kann, ist im
Changelog als nicht abwärtskompatibel gekennzeichnet. Alles andere trägt die
Kennzeichnung :php:`@internal`, auch die übrigen Klassen im selben Namespace. Es
kann sich mit jeder Version ändern oder verschwinden: Erzeugen, erweitern und
injizieren Sie es nicht.

.. _api-vault:

Optionale nr-vault-Migration
===========================

Die Extension liest keine Vault-Secrets und übernimmt Vault nicht
automatisch. Der historische Referenzpatch ist für seinen aufgezeichneten
nr-vault-Quellstand vorgesehen und benötigt eine bewusste Projektintegration.
Er setzt auch den damaligen Stand von HTTP Guard voraus: Er ruft
:php:`PolicyEngine::hostAllowed()` auf, und diese Methode gibt es nicht mehr.
Resource- und OAuth-Token-Origin benötigen eigene gebundene Clients und
gegebenenfalls eigene Profile. Eine private Token-Origin erbt weder eine
öffentliche Resource-Freigabe noch umgekehrt.

Secret-Abruf, Audit, Maskierung, Größenlimits und Vaults bestehende
Cancel-/Streaming-Semantik bleiben Aufgaben des Vault-Adapters. Dessen
konkrete `Referenzmigration samt Nachweisen
<https://github.com/lufox-digital/typo3_http_guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/integrations/nr-vault/EVIDENCE.md>`_
bleibt an diesen historischen Stand gebunden. Die Extension liefert kein
Vault-Overlay und übernimmt weder Deployment noch eine neue vollständige
Vault-Prüfung. Der reguläre TYPO3-RequestFactory-Schutz benötigt keine
Vault-Migration.
