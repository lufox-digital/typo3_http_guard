.. _api-nested-requests:

===============================================
Verschachtelte Anfragen und Warten in Callbacks
===============================================

Diese Seite betrifft Code, der läuft, während eine geschützte Anfrage
vorbereitet oder gesendet wird: einen eigenen Resolver, Decision-Reporter oder
Log-Writer, einen Promise-Callback oder einen Transfer-Callback wie
:literal:`on_headers` oder :literal:`progress`. Code, der eine Anfrage nach
der anderen sendet, braucht sie nicht.

.. _api-nested-requests-send:

Eine weitere Anfrage senden
===========================

Ein Callback, Resolver, Decision-Reporter oder Log-Writer darf über denselben
Client eine weitere geschützte Anfrage senden. Diese verschachtelte Anfrage
läuft als eigener Versuch. Der auslösende Transfer wird dabei weder erneut
vorbereitet noch ein zweites Mal gesendet und läuft weiter, sobald die
verschachtelte Anfrage beendet ist. Sie nutzt denselben Resolver,
Decision-Reporter und Log-Writer.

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

Ein Log-Writer, der die Log-Einträge an einen Server im internen Netz sendet,
braucht den Client, der an ein Endpunktprofil gebunden ist; siehe
:ref:`api-endpoint`. Diesen Client gibt es in jedem Modus erst, wenn TYPO3
gestartet ist: Er ist beim Schreiben eines Eintrags anzufordern, nicht im
Konstruktor des Writers. Ein Eintrag kann auch früher kommen, zum Beispiel für
eine PHP-Warnung in einer :file:`ext_localconf.php`; :php:`forEndpoint()` wirft
dann eine Exception. TYPO3 gibt jede Exception eines Writers an den Code weiter,
der den Log-Eintrag schreibt, und während TYPO3 startet, beendet sie den Start,
wenn niemand sie fängt. Deshalb sind die Exceptions beider Aufrufe zu fangen:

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
                // TYPO3 startet noch, das Profil fehlt oder ist abgelaufen,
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
nennt er nicht, wenn das Profil fehlt oder im Modus :literal:`enforce`
abgelaufen ist: :php:`forEndpoint()` lehnt es ab, bevor es eine Anfrage gibt,
also gibt es keine Entscheidung zu protokollieren. Kommt beim Log-Server nichts
an, ist das Profil zu prüfen:

.. code-block:: bash
    :caption: In einer klassischen Installation den Pfad des Befehls ersetzen

    vendor/bin/typo3 http-guard:policy-check \
        https://logs.internal.example/entries --endpoint log-server

:literal:`grant_invalid` bedeutet, dass das Profil fehlt oder abgelaufen ist.
Der Befehl prüft eine GET-Anfrage, daher antwortet er für ein Profil, das nur
:literal:`POST` erlaubt, mit :literal:`endpoint_mismatch`. Das bestätigt, dass
es das Profil gibt und es nicht abgelaufen ist. Ein falsches Schema, ein
falscher Host oder ein falscher Port im Profil führt zur selben Antwort, und der
Befehl löst dann keine Adresse auf. Die drei Angaben und
:literal:`allowedCidrs` mit dem Log-Server vergleichen und den Writer mit einem
echten Log-Eintrag testen.

Ein eigener Decision-Reporter, der bei jedem Ereignis eine Anfrage sendet, muss
die Ereignisse überspringen, deren Eigenschaft :php:`nested` den Wert
:php:`true` hat. Ein eigener Resolver, der bei jedem Aufruf eine Anfrage sendet,
muss die Aufrufe überspringen, die seine eigene Anfrage auslöst. Sonst
verschachteln sich die Anfragen ohne Ende. Die Ereignisse anderer Anfragen, über
die der Guard in der Zwischenzeit entscheidet, erhält der Reporter nach seiner
Rückkehr.

Ein Promise-Callback darf auch auf einen anderen ausstehenden Transfer
desselben Clients warten, außer dieser wird in diesem Moment vorbereitet oder
steckt in einem seiner Callbacks; siehe :ref:`api-nested-requests-wait`.

Versionen bis 0.1.5 können den wartenden Transfer zweimal senden; siehe
:ref:`security-versions`.

.. _api-nested-requests-wait:

Auf einen Transfer warten
=========================

Solange ein Transfer vorbereitet wird, kommt er nicht voran; zur Vorbereitung
gehören auch sein Resolver, sein Decision-Reporter und sein Log-Writer.
Dasselbe gilt, solange einer seiner Callbacks :literal:`on_headers`,
:literal:`on_trailers`, :literal:`progress` oder :literal:`on_stats` läuft.
Wartet Code während eines solchen Aufrufs synchron auf diesen Transfer, kann
das Warten nie enden, gleich ob es aus dem Aufruf selbst kommt oder aus Code,
der darin läuft. Ein Promise-Callback eines anderen Transfers läuft zum
Beispiel darin, wenn der Decision-Reporter oder Log-Writer des erwarteten
Transfers eine verschachtelte Anfrage sendet; ob das geschieht, hängt vom
zeitlichen Ablauf ab. Statt den PHP-Prozess zu blockieren, beendet der Guard
das Warten mit einer :php:`LogicException`, lässt den Transfer fehlschlagen
und stoppt ihn wie bei einem Abbruch. Ein Transfer, der so während seiner
Vorbereitung scheitert, wird nie gesendet. Versionen bis 0.1.5 haben diese
Prüfung nicht; siehe :ref:`security-versions`.

Drei Fälle erfasst diese Prüfung nicht:

*   Ein zweites :php:`wait()` auf ein Promise, auf das bereits gewartet wird:
    Die Promise-Bibliothek lässt dieses Promise dann mit einer
    :php:`RejectionException` fehlschlagen, und jedes Warten darauf wirft
    diese Exception, auch das erste. Der Transfer wird dadurch nicht
    gestoppt: Fängt der wartende Code die Exception ab und läuft weiter, wird
    die Anfrage trotzdem gesendet und ihre Antwort verworfen. Wiederholt der
    Aufrufer die Anfrage nach diesem Fehler, wird sie unter Umständen zweimal
    gesendet. Exceptions eines Decision-Reporters fängt der Guard selbst
    immer ab.
*   Ein Warten in einer Methode eines vom Aufrufer übergebenen Body- oder
    Sink-Streams, die der native Handler aufruft, um den Body der Anfrage zu
    streamen oder die Antwort zu schreiben: Es wird nicht erkannt und endet
    nie. Erfasst ist dagegen ein Body, der während der Vorbereitung gelesen
    wird, wie es Guzzle bei einem Body bekannter Größe unter 1.000.000 Byte
    tut.
*   Mit Guzzle 8 ein Warten in einer vom Aufrufer übergebenen
    PSR-17-:literal:`response_factory` oder in der Antwort, die sie erzeugt:
    Auch hier ruft der native Handler den Code auf, während er läuft; das
    Warten wird nicht erkannt und endet nie.

.. _api-nested-requests-promises:

Fehler in der Promise-Warteschlange
===================================

Composer lässt weiterhin Versionen von :literal:`guzzlehttp/promises` vor
2.6.2 und 3.1.2 zu. In ihnen gelangt der Fehler eines Promise-Callbacks, der
sein eigenes Promise abbricht oder darauf wartet, aus der
Promise-Warteschlange nach außen; ab 2.6.2 und 3.1.2 ist das behoben. Ein
solcher Fehler beendet den Transfer, den der Guard in diesem Moment antreibt
oder auf den er wartet, auch wenn der fehlgeschlagene Callback zu einem
anderen Transfer gehört. Der Guard lässt diesen Transfer fehlschlagen und
stoppt ihn; ein synchrones Warten auf ihn wirft die :php:`LogicException` der
Bibliothek.
