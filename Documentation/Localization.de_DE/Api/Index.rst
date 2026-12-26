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

Der Client prüft Origin, Methode und alle aufgelösten Adressen bei jedem
Versand. PSR-18 :php:`sendRequest()` folgt keinem Redirect und gibt auch
HTTP-Fehlerantworten wie 404 oder 500 als Response zurück. Netzwerkfehler
und Policyablehnungen bleiben Exceptions. Ein Policyfehler darf nicht durch
einen ungeschützten Ersatzclient umgangen werden.

.. _api-public-fetch:

Public Fetch
============

.. php:class:: Netresearch\HttpGuard\PublicFetchClientInterface

    .. php:method:: fetch(Psr\Http\Message\UriInterface $uri, string $method = 'GET')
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

.. _api-raw-uri:

Roh-URLs und PSR-7
=================

:php:`TargetNormalizer::assertRawUri(string $uri)` prüft verbotene Syntax,
solange die unveränderte Zeichenkette vorhanden ist. Fragmente einschließlich
eines leeren :literal:`#`, Backslashes, Steuerzeichen und ungültige rohe
Schreibweisen sind vor der URI-Erstellung abzulehnen.

Ein PSR-7-URI-Objekt kann ein leeres Fragmentkennzeichen bereits verworfen
oder Eingaben kodiert haben. Ein späterer PSR-18-Client kann diese Information
nicht rekonstruieren. Deshalb prüft der TYPO3-RequestFactory-Adapter rohe
Strings vor Guzzle. Eigene PSR-18-Anwendungen prüfen die ursprüngliche URL
selbst, wie im Public-Fetch-Beispiel. Diese Grenze gilt auch für rohe
Vault-Resource-URLs vor Erstellung eines RequestInterface-Objekts.

.. _api-errors:

Policyfehler behandeln
=====================

:php:`PolicyException` implementiert
:php:`OutboundPolicyExceptionInterface`. Die Methode :php:`reasonCode()`
liefert einen stabilen Code aus :ref:`operations-reasons`. Exceptiontexte
enthalten keine URL, Zugangsdaten oder Request-Bodies. Anwendungen können
den Code für eine verständliche Fehlermeldung verwenden; Geheimnisse oder
vollständige Requests gehören nicht in einen ergänzenden Fehlerlog.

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
Responsekopie im Guard anzulegen. Der Modus enforce verweigert jede URL außer
:literal:`file://` an der Stelle eines Zertifikats, eines Schlüssels oder eines
CA-Bundles und eine FTP-URL in :literal:`sink`: Um eine solche Datei anzusehen,
würde PHP sich mit diesem Server verbinden.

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
Request nutzt denselben Resolver und Decision-Reporter. Sendet einer davon bei
jedem Aufruf einen Request, muss er die Aufrufe überspringen, die sein eigener
Request auslöst; sonst verschachteln sich die Requests ohne Ende.
Ein Promise-Callback darf auch auf einen anderen ausstehenden Transfer desselben
Clients warten, außer dieser wird in diesem Moment vorbereitet oder steckt in
einem seiner Callbacks, wie unten beschrieben.

Ein Log-Writer von TYPO3, der jeden Eintrag mit einem solchen Client sendet,
wird noch einmal aufgerufen, für die Entscheidung über seinen eigenen Request,
aber nicht für die Entscheidung über den Request, mit dem er diesen zweiten
Eintrag sendet, auch wenn er nicht auf die Antworten wartet. Ein Request, den er
später sendet, etwa aus einem Promise-Callback oder am Ende des Web-Requests,
zählt als Request der Anwendung, sodass jede geloggte Entscheidung darüber den
nächsten Eintrag auslöst. Für einen solchen Writer muss die Policy den
Log-Server erlauben, einen internen mit einem Endpoint-Profil, und
:literal:`logging.allowedSampleRate` muss 0 bleiben.

Während ein Log-Writer mit einem beliebigen Guzzle-Client einen Eintrag sendet,
können wartende Promise-Callbacks der Anwendung laufen. Startet ein solcher
Callback einen Request an denselben Server und Port wie den im Eintrag und lehnt
die Policy ihn aus demselben Grund ab, fehlt diese Ablehnung im Log, auch wenn
der Guard erst entscheidet, nachdem der Writer zurückgekehrt ist. Ein einzelner
Request genügt; der übliche Fall ist ein Pool, der viele Requests an einen
Server sendet. Kein Log-Writer erhält den fehlenden Eintrag, auch kein
File-Writer daneben. Der Request wird wie üblich abgelehnt und gezählt.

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

Rohe :literal:`curl`-/cURL-multi-Optionen, :literal:`stream_context`,
Unix-Sockets, Proxy-Routen, eigene Handler, Transport-Sharing,
verzögerter Transportversand, Debug-Dumps, unbekannte Optionen und
:literal:`stream=true` werden im geschützten Pfad abgelehnt. Eine
Response-Sink-Datei ist kein alternativer Stream-HTTP-Handler.
Guzzle-intern erzeugte und quellgeprüfte Digest-/NTLM-Steuerung unter
Guzzle 7 ist von beliebigen rohen cURL-Optionen unterschieden.

Abbruch und inkrementelles Streaming benötigen einen Adapter, der den
zugehörigen internen Fortschrittstreiber verwendet. Der aufgezeichnete
nr-vault-Referenzadapter tut dies für seine bestehenden APIs; ein beliebiger zurückgegebener
Guzzle-Client allein garantiert diese Lebensdauerbindung nicht.

.. _api-vault:

Optionale nr-vault-Migration
===========================

Die Extension liest keine Vault-Secrets und übernimmt Vault nicht
automatisch. Der historische Referenzpatch ist für seinen aufgezeichneten
nr-vault-Quellstand vorgesehen und benötigt eine bewusste Projektintegration.
Resource- und OAuth-Token-Origin benötigen eigene gebundene Clients und
gegebenenfalls eigene Profile. Eine private Token-Origin erbt weder eine
öffentliche Resource-Freigabe noch umgekehrt.

Secret-Abruf, Audit, Maskierung, Größenlimits und Vaults bestehende
Cancel-/Streaming-Semantik bleiben Aufgaben des Vault-Adapters. Dessen
konkrete `Referenzmigration samt Nachweisen
<https://github.com/lufox-digital/t3x-lf-http-guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/integrations/nr-vault/EVIDENCE.md>`_
bleibt an diesen historischen Stand gebunden. Die Extension liefert kein
Vault-Overlay und übernimmt weder Deployment noch eine neue vollständige
Vault-Prüfung. Der reguläre TYPO3-RequestFactory-Schutz benötigt keine
Vault-Migration.
