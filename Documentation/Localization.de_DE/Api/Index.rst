.. _api:

=================
Clients verwenden
=================

Die öffentlichen Interfaces stehen unter :php:`Netresearch\HttpGuard` und
werden durch TYPO3-Services bereitgestellt. Anwendungen sollten sich
gebundene PSR-18-Clients oder Public Fetch injizieren lassen. Der interne
Guzzle-Client und die Komponente, die seinen Fortschritt und Abbruch
steuert, gehören zusammen; sie sind keine zusätzliche öffentliche API für
Zugangsdaten.

Dieses Kapitel ist die Referenz der Client-APIs. Einen geführten Einstieg mit
vollständigen Beispielen bietet :ref:`developer-guide`; aufgabenorientierte
Rezepte enthält :ref:`developer-howto`.

.. _api-core:

Gewöhnliche Core-Anfragen
=========================

Für den registrierten Core-Pfad gilt die öffentliche Standardpolicy. Bereits
vorhandene unterstützte Core-Middleware und Einschränkungen durch
Core-Kontexte bleiben zusätzlich wirksam. Ein gewöhnlicher Aufruf kann
beispielsweise so aussehen:

.. code-block:: php
    :caption: Öffentlicher Abruf mit TYPO3 RequestFactory

    $response = $requestFactory->request(
        'https://www.example.org/document.json',
        'GET',
        ['timeout' => 10, 'http_errors' => false],
    );

:php:`$requestFactory` ist eine injizierte
:php:`TYPO3\CMS\Core\Http\RequestFactory`. Für öffentliche Inhalte aus
nicht vertrauenswürdigen URLs bietet :ref:`api-public-fetch` eine stärker
eingeschränkte API. Ein konfiguriertes Endpunktprofil gibt
RequestFactory-Anfragen keinen Zugriff auf interne Ziele.

.. _api-endpoint:

Gebundene Integrationsclients
=============================

.. php:class:: Netresearch\HttpGuard\EndpointClientFactoryInterface

    .. php:method:: forEndpoint(string $configuredEndpointId)
        :returntype: Psr\Http\Client\ClientInterface

        Erzeugt einen Client mit einem konfigurierten Endpunktprofil.
        Unbekannte, fremde oder abgelaufene Bindungen werden abgelehnt.

Die Profil-ID gehört in den vertrauenswürdigen Servicecode oder in dessen
Dependency-Injection-Konfiguration. Sie darf nicht aus der jeweiligen
Benutzeranfrage stammen. Das folgende Beispiel verwendet das Profil aus
:ref:`configuration-example`:

.. code-block:: php
    :caption: Classes/Service/ErpClient.php des Site Packages

    <?php

    declare (strict_types=1);
    namespace Vendor\SitePackage\Service;

    use GuzzleHttp\Psr7\Request;
    use Netresearch\HttpGuard\EndpointClientFactoryInterface;
    use Psr\Http\Client\ClientInterface;
    use Psr\Http\Message\ResponseInterface;
    final readonly class ErpClient
    {
        private ClientInterface $client;
        public function __construct(EndpointClientFactoryInterface $factory)
        {
            $this->client = $factory->forEndpoint('erp-orders');
        }
        public function sendOrder(array $order): ResponseInterface
        {
            return $this->client->sendRequest(
                new Request(
                    'POST',
                    'https://erp.internal.example:8443/orders',
                    ['Content-Type' => 'application/json'],
                    json_encode($order, JSON_THROW_ON_ERROR)
                )
            );
        }
    }

Der Client prüft Origin, Methode und alle aufgelösten Adressen bei jedem
Versand. PSR-18 :php:`sendRequest()` folgt keinem Redirect und gibt auch
HTTP-Fehlerantworten wie 404 oder 500 als Response zurück. Netzwerkfehler
und Ablehnungen durch die Policy lösen weiterhin Exceptions aus. Einen
Policyfehler niemals mit einem ungeschützten Ersatzclient umgehen.

.. _api-public-fetch:

Public Fetch
============

.. php:class:: Netresearch\HttpGuard\PublicFetchClientInterface

    .. php:method:: fetch(Psr\Http\Message\UriInterface $uri, string $method = 'GET')
        :returntype: Psr\Http\Message\ResponseInterface

        Akzeptiert ausschließlich GET oder HEAD und baut einen eigenen
        öffentlichen Request ohne geerbte Zugangsdaten oder Body auf.

Public Fetch übernimmt keine Authentifizierung, Cookies, Clientzertifikate,
SSL-Keys, benutzerdefinierten Header, Bodys oder Query-Defaults eines
anderen Clients. Seine feste Headerliste besteht aus :literal:`Accept`,
:literal:`Accept-Encoding` und :literal:`User-Agent`. Die Query einer
zulässigen Ziel-URI bleibt Bestandteil dieser URI; sie wird nicht geloggt.
Erlaubte öffentliche Redirects können zu einem anderen Origin führen, ohne
dass Secrets der ursprünglichen Integrationsanfrage weitergegeben werden.

.. code-block:: php
    :caption: Roh-URL vor Erstellung eines PSR-7-Objekts prüfen

    <?php

    declare (strict_types=1);
    namespace Vendor\SitePackage\Service;

    use GuzzleHttp\Psr7\Uri;
    use Netresearch\HttpGuard\PublicFetchClientInterface;
    use Netresearch\HttpGuard\TargetNormalizer;
    use Psr\Http\Message\ResponseInterface;
    final readonly class PublicDocument
    {
        public function __construct(private PublicFetchClientInterface $client)
        {
        }
        public function fetch(string $rawUrl): ResponseInterface
        {
            (new TargetNormalizer())->assertRawUri($rawUrl);
            return $this->client->fetch(new Uri($rawUrl));
        }
    }

Ein von Benutzern ausgelöster Abruf nimmt keine Profil-ID an. Private Ziele
bleiben auch dann gesperrt, wenn das Projekt ein internes Endpunktprofil
für denselben Hostnamen hat.

.. _api-raw-uri:

Roh-URLs und PSR-7
==================

Die Methode :php:`assertRawUri(string $rawUri)` von
:php:`TargetNormalizer` prüft verbotene Syntax, solange die unveränderte
Zeichenkette vorhanden ist. Sie ist eine Instanzmethode und wird auf
einem :php:`TargetNormalizer`-Objekt aufgerufen. Fragmente einschließlich
eines leeren :literal:`#`, Backslashes, Steuerzeichen und ungültige
Schreibweisen der Roh-URL ablehnen, bevor daraus ein URI-Objekt entsteht.

Ein PSR-7-URI-Objekt kann ein leeres Fragmentkennzeichen bereits verworfen
oder Eingaben kodiert haben. Ein späterer PSR-18-Client kann diese Information
nicht rekonstruieren. Deshalb prüft der TYPO3-RequestFactory-Adapter rohe
Strings, bevor Guzzle sie verarbeitet. Eigene PSR-18-Anwendungen müssen die
ursprüngliche URL selbst prüfen, wie im Public-Fetch-Beispiel. Dasselbe gilt
für rohe Vault-Resource-URLs, bevor daraus ein RequestInterface-Objekt
entsteht.

.. _api-errors:

Policyfehler behandeln
======================

:php:`PolicyException` implementiert
:php:`OutboundPolicyExceptionInterface`. Die Methode :php:`reasonCode()`
liefert einen stabilen Code aus :ref:`operations-reasons`. Exception-Meldungen
enthalten keine URLs, Zugangsdaten oder Request-Bodys. Anwendungen können
den Code für eine verständliche Fehlermeldung verwenden; Secrets oder
vollständige Requests gehören nicht in ein zusätzliches Fehlerlog.

.. _api-sdk-options:

Anfrageoptionen und Streaming
=============================

Die Tabelle gilt für die :php:`RequestFactory` und für jeden Client, den die
:php:`GuzzleClientFactory` von TYPO3 erzeugt. Gebundene Clients und Public
Fetch nehmen keine Anfrageoptionen an.

.. list-table:: Anfrageoptionen im Durchsetzungsmodus
    :header-rows: 1
    :widths: 48 52

    * - Option
      - Ergebnis
    * - :literal:`headers`, :literal:`query`, :literal:`body`,
        :literal:`json`, :literal:`form_params`, :literal:`multipart`
      - Erlaubt. Ein :literal:`Host`-Header, der von der URL abweicht, endet
        mit :literal:`authority_mismatch`.
    * - :literal:`auth`
      - Erlaubt: Basic-, :literal:`digest`- und
        :literal:`ntlm`-Authentifizierung.
    * - :literal:`timeout`, :literal:`connect_timeout`
      - Erlaubt: Zahlen ab 0. Der Wert 0 bedeutet bei :literal:`timeout`
        keine Begrenzung.
    * - :literal:`cookies`
      - Erlaubt: ein Cookie-Jar-Objekt.
    * - :literal:`http_errors`, :literal:`decode_content`,
        :literal:`expect`
      - Erlaubt.
    * - :literal:`allow_redirects`
      - Erlaubt: :php:`false`, :php:`true` oder ein Array. Mehr Redirects,
        als :literal:`redirects.max` erlaubt, enden mit
        :literal:`redirect_forbidden`; siehe
        :ref:`configuration-redirect-tls`.
    * - :literal:`verify`
      - Erlaubt: :php:`true` oder eine lesbare Datei mit CA-Zertifikaten;
        :php:`false` nur, solange :literal:`tls.requireVerification`
        ausgeschaltet ist.
    * - :literal:`cert`, :literal:`ssl_key`
      - Erlaubt: lesbare Dateien für ein Client-Zertifikat (mTLS). Eine nicht
        lesbare Datei endet mit :literal:`option_forbidden`.
    * - :literal:`sink`, :literal:`on_headers`, :literal:`on_stats`,
        :literal:`progress`
      - Erlaubt. Eine Exception aus einem Callback beendet die Übertragung.
    * - :literal:`version`
      - Erlaubt: :literal:`1.0`, :literal:`1.1`, :literal:`2` und
        :literal:`2.0`; kein HTTP/3.
    * - :literal:`force_ip_resolve`
      - Erlaubt: :literal:`v4` oder :literal:`v6`. Die Option gibt keine
        weiteren Adressen frei.
    * - :literal:`stream`, :literal:`debug`, :literal:`idn_conversion` mit
        :php:`true`; :literal:`delay` über 0; :literal:`curl`, auch als
        leeres Array; :literal:`read_timeout`; :literal:`stream_context`;
        :literal:`crypto_method`
      - :literal:`option_forbidden`
    * - :literal:`proxy` mit einem Wert
      - :literal:`proxy_unsupported`
    * - Jeder andere Name, zum Beispiel eine Option für eine Middleware des
        Projekts
      - :literal:`option_forbidden`

Die Ablehnung nennt die Option nicht. Die Optionen des Aufrufs mit dieser
Tabelle vergleichen. Ein Wert mit falschem Typ kann stattdessen mit einer
Exception von Guzzle selbst enden; siehe :ref:`operations-reasons`.

:literal:`sink` kann in einen Dateipfad, eine Resource oder einen
PSR-7-Stream schreiben, ohne dass der Guard eine zusätzliche Kopie der
Antwort anlegt.

Ein Callback, Resolver, Decision-Reporter oder Log-Writer darf über
denselben Client einen weiteren geschützten Request senden. Dieser
verschachtelte Request läuft als eigener Versuch. Der auslösende Transfer
wird dabei weder erneut vorbereitet noch ein zweites Mal gesendet und läuft
weiter, sobald der verschachtelte Request beendet ist. Der verschachtelte
Request nutzt denselben Resolver, Decision-Reporter und Log-Writer. Sendet
einer davon bei jedem Aufruf eine Anfrage, muss er die Aufrufe überspringen,
die seine eigene Anfrage auslöst; sonst verschachteln sich die Anfragen ohne
Ende. Ein Promise-Callback darf auch auf einen anderen ausstehenden Transfer
desselben Clients warten, außer dieser wird in diesem Moment vorbereitet oder
steckt in einem seiner Callbacks, wie der nächste Absatz beschreibt. Versionen
bis 0.1.5 können den wartenden Transfer zweimal senden; siehe
:ref:`security-versions`.

Solange ein Transfer vorbereitet wird, kommt er nicht voran; zur
Vorbereitung gehören auch sein Resolver, sein Decision-Reporter und sein
Log-Writer. Dasselbe gilt, solange einer seiner Callbacks
:literal:`on_headers`, :literal:`on_trailers`, :literal:`progress` oder
:literal:`on_stats` läuft. Wartet Code während eines solchen Aufrufs synchron
auf diesen Transfer, kann das Warten nie enden, gleich ob es aus dem Aufruf
selbst kommt oder aus Code, der darin läuft. Ein Promise-Callback eines
anderen Transfers läuft zum Beispiel darin, wenn der Decision-Reporter oder
Log-Writer des erwarteten Transfers einen verschachtelten Request sendet; ob
das geschieht, hängt vom zeitlichen Ablauf ab. Statt den PHP-Prozess zu
blockieren, beendet der Guard das Warten mit einer :php:`LogicException`,
lässt den Transfer fehlschlagen und stoppt ihn wie bei einem Abbruch. Ein
Transfer, der so während seiner Vorbereitung scheitert, wird nie gesendet.
Versionen bis 0.1.5 haben diese Prüfung nicht; siehe :ref:`security-versions`.

Drei Fälle erfasst diese Prüfung nicht:

*   Ein zweites :php:`wait()` auf ein Promise, auf das bereits gewartet wird:
    Die Promise-Bibliothek lässt dieses Promise dann mit einer
    :php:`RejectionException` fehlschlagen, und jedes Warten darauf wirft
    diese Exception, auch das erste. Der Transfer wird dadurch nicht
    gestoppt: Fängt der wartende Code die Exception ab und läuft weiter,
    wird der Request trotzdem gesendet und seine Antwort verworfen.
    Wiederholt der Aufrufer den Request nach diesem Fehler, wird er unter
    Umständen zweimal gesendet. Exceptions eines Decision-Reporters fängt
    der Guard selbst immer ab.
*   Ein Warten in einer Methode eines vom Aufrufer übergebenen Body- oder
    Sink-Streams, die der native Handler aufruft, um den Request-Body zu
    streamen oder die Antwort zu schreiben: Es wird nicht erkannt und endet
    nie. Erfasst ist dagegen ein Request-Body, der während der Vorbereitung
    gelesen wird, wie es Guzzle bei einem Body bekannter Größe unter
    1.000.000 Byte tut.
*   Unter Guzzle 8 ein Warten in einer vom Aufrufer übergebenen
    PSR-17-:literal:`response_factory` oder in der Antwort, die sie erzeugt:
    Auch hier ruft der native Handler den Code auf, während er läuft; das
    Warten wird nicht erkannt und endet nie.

Composer lässt weiterhin Versionen von :literal:`guzzlehttp/promises` vor
2.6.2 und 3.1.2 zu. In ihnen gelangt der Fehler eines Promise-Callbacks, der
sein eigenes Promise abbricht oder darauf wartet, aus der
Promise-Warteschlange nach außen; ab 2.6.2 und 3.1.2 ist das behoben. Ein
solcher Fehler beendet den Transfer, den der Guard in diesem Moment antreibt
oder auf den er wartet, auch wenn der fehlgeschlagene Callback zu einem
anderen Transfer gehört. Der Guard lässt diesen Transfer fehlschlagen und
stoppt ihn; ein synchrones Warten auf ihn wirft die :php:`LogicException` der
Bibliothek.

Unix-Sockets, Transport-Sharing und rohe cURL-multi-Optionen werden ebenfalls
abgelehnt. Guzzle 8 lehnt die Anfrageoption :literal:`handler` selbst ab. Mit
Guzzle 7 ersetzt sie den Stack, und die Anfrage wird ohne den Guard gesendet;
siehe :ref:`security-coverage`. Eine Response-Sink-Datei ist kein alternativer
Stream-HTTP-Handler. Die Optionen, mit denen Guzzle 7 intern Digest- und
NTLM-Authentifizierung steuert, sind am Quellcode geprüft; der Guard
unterscheidet sie von beliebigen rohen cURL-Optionen.

Abbruch und inkrementelles Streaming benötigen einen Adapter, der die
zugehörige interne Komponente für Fortschritt und Abbruch verwendet. Der
aufgezeichnete nr-vault-Referenzadapter tut dies für seine bestehenden APIs.
Nur einen beliebigen Guzzle-Client zurückzugeben, garantiert diese Kopplung
nicht.

.. _api-vault:

Optionale nr-vault-Migration
============================

Die Extension liest keine Vault-Secrets und bindet Vault nicht automatisch
ein. Der historische Referenzpatch ist für seinen aufgezeichneten
nr-vault-Quellstand vorgesehen und muss im Projekt gezielt integriert
werden. Resource-Origin und OAuth-Token-Origin benötigen jeweils eigene
gebundene Clients und gegebenenfalls eigene Profile. Die Freigabe für eine
öffentliche Resource gilt nicht für einen privaten Token-Origin und
umgekehrt.

Der Abruf von Secrets, Auditing, Maskierung, Größenlimits und das bestehende
Abbruch- und Streamingverhalten von Vault bleiben Aufgaben des
Vault-Adapters. Dessen konkrete `Referenzmigration samt Nachweisen
<https://github.com/lufox-digital/typo3_http_guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/integrations/nr-vault/EVIDENCE.md>`_
gilt nur für diesen historischen Stand. Die Extension liefert kein
Vault-Overlay und übernimmt weder Deployment noch eine neue vollständige
Vault-Prüfung. Der reguläre TYPO3-RequestFactory-Schutz benötigt keine
Vault-Migration.
