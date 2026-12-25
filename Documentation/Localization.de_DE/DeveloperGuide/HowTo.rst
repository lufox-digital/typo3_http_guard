.. _developer-howto:

========================
Wie mache ich …? Rezepte
========================

Aufgabenorientierte Rezepte für alle, die HTTP Guard in einer
TYPO3-Extension oder einem Site Package verwenden. Jedes Rezept verwendet
nur die öffentlichen Typen, die :ref:`api-stability` aufzählt. Die PHP- und
YAML-Beispiele wurden ausgeführt, die Ausgaben stammen aus diesen Läufen;
:ref:`developer-guide` nennt die Versionen.

.. contents:: Auf dieser Seite
    :local:

.. _developer-howto-public:

Wie rufe ich weiterhin eine öffentliche API auf?
================================================

Es muss sich nichts ändern. :php:`TYPO3\CMS\Core\Http\RequestFactory` wie
bisher injizieren. Der Aufruf wird automatisch geschützt und darf nur
öffentliche Adressen erreichen. Die Policy-Exception vor der
Guzzle-Exception abfangen, weil eine Ablehnung auch eine
:php:`GuzzleException` ist.

.. code-block:: php
    :caption: Classes/Service/PublicApiClient.php

    <?php

    declare(strict_types=1);

    namespace Vendor\SitePackage\Service;

    use GuzzleHttp\Exception\GuzzleException;
    use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
    use RuntimeException;
    use TYPO3\CMS\Core\Http\RequestFactory;

    final readonly class PublicApiClient
    {
        public function __construct(private RequestFactory $requestFactory) {}

        public function fetchStatus(): string
        {
            try {
                // Ein gewöhnlicher RequestFactory-Aufruf: automatisch geschützt, nur öffentliche Ziele.
                $response = $this->requestFactory->request(
                    'https://api.example.org/v1/status',
                    'GET',
                    ['timeout' => 10, 'connect_timeout' => 3, 'http_errors' => false],
                );
            } catch (OutboundPolicyExceptionInterface $exception) {
                // Die Ablehnung durch die Policy zuerst abfangen: Sie ist auch eine GuzzleException. Ein
                // Hostname, den der Guard nicht auflösen kann, kommt hier an ("resolution_unverified").
                throw new RuntimeException('Request denied: ' . $exception->reasonCode(), 1765000021, $exception);
            } catch (GuzzleException $exception) {
                // Verbindungsfehler, TLS-Fehler oder Timeout.
                throw new RuntimeException('The status API could not be reached.', 1765000022, $exception);
            }

            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('Unexpected status ' . $response->getStatusCode(), 1765000023);
            }

            return (string) $response->getBody();
        }
    }

:literal:`timeout` und :literal:`connect_timeout` ausdrücklich setzen.
Der Standardwert von TYPO3 für :literal:`HTTP.timeout` ist :literal:`0`
und bedeutet: keine Begrenzung. HTTP Guard setzt selbst kein Limit.

.. _developer-howto-internal:

Wie rufe ich ein internes System auf?
=====================================

Mit einem Client, der an ein Endpunktprofil gebunden ist. Die drei Teile
zeigt :ref:`developer-first-integration`: das Profil in der
Projektkonfiguration, den Factory-Aufruf in
:file:`Configuration/Services.yaml` und den Service, der einen
PSR-18-Client erhält.

Der gebundene Client prüft jede Anfrage anhand des Profils:

.. list-table:: Ergebnisse des gebundenen Clients für das Profil erp-orders
    :header-rows: 1
    :widths: 60 40

    * - Anfrage
      - Ergebnis
    * - :literal:`POST https://erp.internal.example:8443/orders`
      - Erlaubt, wenn alle aufgelösten Adressen in
        :literal:`allowedCidrs` liegen.
    * - :literal:`DELETE https://erp.internal.example:8443/orders/1`
      - :literal:`endpoint_mismatch`: Die Methode ist nicht aufgeführt.
    * - :literal:`GET https://erp.internal.example:9443/orders`
      - :literal:`endpoint_mismatch`: Ein anderer Port ist ein anderer
        Origin.
    * - :literal:`GET https://www.example.org/`
      - :literal:`endpoint_mismatch`: Der Client ist an einen Origin
        gebunden.

Der Pfad unterhalb des Origins wird nicht eingeschränkt. Eine Antwort mit
dem Status 404 oder 500 wird als Antwortobjekt zurückgegeben;
PSR-18-Clients werfen bei HTTP-Fehlerstatus keine Exception. Auch eine
3xx-Antwort wird zurückgegeben, weil der gebundene Client nie Redirects
folgt.

.. _developer-howto-several:

Wie verwende ich mehrere interne Systeme?
=========================================

Je Origin ein Profil und einen Client-Service anlegen. Ein Client kann
nicht an zwei Profile gebunden werden, und ein Profil kann nicht zwei
Origins abdecken.

.. code-block:: yaml
    :caption: Zwei gebundene Clients in Configuration/Services.yaml

    services:
      vendor.site_package.erp_client:
        class: Psr\Http\Client\ClientInterface
        # Erst bei der ersten Anfrage binden: Ein fehlendes oder abgelaufenes Profil scheitert dann im try-Block des Services.
        lazy: Psr\Http\Client\ClientInterface
        factory: ['@Netresearch\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
        arguments: ['erp-orders']

      vendor.site_package.search_client:
        class: Psr\Http\Client\ClientInterface
        lazy: Psr\Http\Client\ClientInterface
        factory: ['@Netresearch\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
        arguments: ['search-index']

:php:`forEndpoint()` wirft eine :php:`PolicyException` mit dem
Ursachencode :literal:`grant_invalid`, wenn kein Profil mit dieser ID
existiert oder das Profil im Modus :literal:`enforce` abgelaufen ist. Mit
:literal:`lazy` geschieht das bei der ersten Anfrage, wo der Service die
Exception abfangen kann. Ohne :literal:`lazy` geschieht es, wenn der
Container den Service erzeugt: Jede Seite, die den Service benötigt,
schlägt dann fehl, auch wenn sie keine Anfrage sendet.

.. _developer-howto-untrusted:

Wie rufe ich eine URL aus einer Benutzereingabe ab?
===================================================

Mit Public Fetch. Dieser Client nimmt keine Profil-ID an, sendet keine
Zugangsdaten und lehnt jede nicht öffentliche Adresse ab, auch wenn für
denselben Host ein Profil existiert. Ein Fragment mit
:php:`TargetNormalizer::withoutFragment()` entfernen und den Rest mit der
Methode :php:`assertRawUri()` eines :php:`TargetNormalizer`-Objekts
prüfen, bevor ein URI-Objekt erzeugt wird. Jeder Abruf begrenzt Größe und Dauer
der Antwort; das Beispiel setzt engere Grenzen als die Standardwerte, siehe
:ref:`api-public-fetch-limits`.

.. code-block:: php
    :caption: Classes/Service/RemoteDocumentFetcher.php

    <?php

    declare(strict_types=1);

    namespace Vendor\SitePackage\Service;

    use GuzzleHttp\Psr7\Uri;
    use InvalidArgumentException;
    use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
    use Netresearch\HttpGuard\PublicFetchClientInterface;
    use Netresearch\HttpGuard\PublicFetchLimitException;
    use Netresearch\HttpGuard\PublicFetchLimits;
    use Netresearch\HttpGuard\TargetNormalizer;
    use Psr\Http\Client\ClientExceptionInterface;
    use RuntimeException;

    final readonly class RemoteDocumentFetcher
    {
        public function __construct(private PublicFetchClientInterface $publicFetch) {}

        /** Ruft ein öffentliches Dokument ab, dessen URL aus der Redaktion oder aus einem Import stammt. */
        public function fetch(string $untrustedUrl): string
        {
            try {
                // Den String prüfen, bevor Guzzle ihn parst: Ein PSR-7-URI-Objekt kann die
                // Eingabe bereits neu kodiert haben. Das Fragment sendet kein Client.
                $url = TargetNormalizer::withoutFragment($untrustedUrl);
                (new TargetNormalizer())->assertRawUri($url);
                // Der Transfer endet bei 2 MiB nach dem Entpacken oder nach 10 Sekunden.
                $response = $this->publicFetch->fetch(new Uri($url), limits: new PublicFetchLimits(maxBytes: 2_097_152, seconds: 10));
            } catch (OutboundPolicyExceptionInterface $exception) {
                // Zum Beispiel invalid_target, address_forbidden,
                // redirect_forbidden oder bei einem Hostnamen ohne Adresse
                // resolution_unverified.
                throw new InvalidArgumentException('This URL cannot be fetched: ' . $exception->reasonCode(), 1765000011, $exception);
            } catch (PublicFetchLimitException $exception) {
                throw new RuntimeException('The document is too large or takes too long.', 1765000013, $exception);
            } catch (ClientExceptionInterface $exception) {
                // Verbindungsfehler, TLS-Fehler oder Timeout, nachdem die Policy den Versuch erlaubt hat.
                throw new RuntimeException('The document could not be retrieved.', 1765000014, $exception);
            }

            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('Unexpected status ' . $response->getStatusCode(), 1765000012);
            }

            return (string) $response->getBody();
        }
    }

.. list-table:: Ergebnisse des Beispiels für typische Eingaben
    :header-rows: 1
    :widths: 60 40

    * - Eingabe
      - Ergebnis
    * - :literal:`http://169.254.169.254/latest/meta-data/`
      - :literal:`address_forbidden`
    * - :literal:`http://127.0.0.1/` oder :literal:`http://10.0.0.5/`
      - :literal:`address_forbidden`
    * - :literal:`https://user:secret@www.example.org/`
      - :literal:`invalid_target`
    * - :literal:`https://www.example.org/page#section`
      - Die Seite, ohne :literal:`#section` angefragt
    * - :literal:`file:///etc/passwd` oder :literal:`ftp://example.org/`
      - :literal:`scheme_forbidden`
    * - Ein Hostname, den es nicht gibt
      - :literal:`resolution_unverified`; dasselbe, wenn der DNS-Server kurz
        ausfällt

Public Fetch darf Redirects auf andere öffentliche Origins folgen, auch
dem Wechsel von HTTP zu HTTPS. Einem Redirect von HTTPS zu HTTP folgt der
Client nie, und jeder Schritt durchläuft die Adressprüfungen erneut. Eine andere
Methode als :literal:`GET` oder :literal:`HEAD` wird mit
:literal:`option_forbidden` abgelehnt.

.. _developer-howto-denial:

Wie behandle ich eine abgelehnte Anfrage?
=========================================

:php:`Netresearch\HttpGuard\OutboundPolicyExceptionInterface` abfangen. Die
Methode :php:`reasonCode()` liefert einen der stabilen Codes aus
:ref:`operations-reasons`. Die Meldung der Exception beginnt mit
:literal:`Outbound HTTP policy: <Ursachencode>`; ein Satz mit der Ursache kann
folgen. Sie enthält keine URL.

*   Den Ursachencode protokollieren, nicht die vollständige URL, wenn die
    URL in Pfad oder Query Secrets enthalten kann.
*   Benutzern eine neutrale Meldung zeigen. Der Ursachencode hilft der
    Administration und sollte nicht der einzige Inhalt einer
    Benutzermeldung sein.
*   Die Anfrage nicht über einen anderen HTTP-Client wiederholen. Eine
    Ablehnung ist eine Entscheidung, kein Transportfehler.
*   Die Policy-Exception vor
    :php:`Psr\Http\Client\ClientExceptionInterface` abfangen: Die
    Policy-Exception implementiert dieses PSR-18-Interface; ein
    allgemeinerer catch-Block davor würde sie mit abfangen und ihren
    Ursachencode verdecken.

.. _developer-howto-redirects:

Wie folge ich Redirects?
========================

.. list-table:: Redirect-Verhalten je Client
    :header-rows: 1
    :widths: 30 70

    * - Client
      - Redirects
    * - :php:`RequestFactory`
      - Folgt Redirects innerhalb desselben Schemas, Hosts und Ports bis
        zum konfigurierten Limit. Ein Redirect auf einen anderen Origin
        schlägt mit :literal:`redirect_forbidden` fehl. Übersteigt die
        Option :literal:`allow_redirects` den Wert
        :literal:`redirects.max`, schlägt die Anfrage ebenso fehl, noch
        bevor sie gesendet wird; :literal:`true` und ein Array ohne
        :literal:`max` zählen als fünf Redirects. Mit Guzzle 7 folgen
        Versionen bis 0.1.5 Redirects mit anderen Statuscodes als 301, 302,
        303, 307 und 308 auch zu einem anderen Origin; siehe
        :ref:`security-versions`.
    * - Gebundener PSR-18-Client
      - Folgt Redirects nie. Die 3xx-Antwort wird zurückgegeben; die
        Anwendung entscheidet. Ein Ziel auf einem anderen Origin braucht
        ein eigenes Profil und einen eigenen Client.
    * - Public Fetch
      - Folgt Redirects zu öffentlichen Origins, nie von HTTPS zu HTTP.

Leitet eine öffentliche API von :literal:`http://` auf
:literal:`https://` oder von einer Domain ohne :literal:`www.` auf die
Variante mit :literal:`www.` weiter, sollte die Anwendung die endgültige
URL direkt aufrufen.

.. _developer-howto-credentials:

Wie sende ich Header und Zugangsdaten?
======================================

Mit einem gebundenen Client die vollständige PSR-7-Anfrage aufbauen:
Methode, URL, Header und Body. Zugangsdaten gehören in einen Header, zum
Beispiel :literal:`Authorization`.

.. code-block:: php
    :caption: Eine Anfrage mit Bearer-Token für einen gebundenen Client

    $request = new \GuzzleHttp\Psr7\Request(
        'GET',
        'https://erp.internal.example:8443/orders/42',
        ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $accessToken],
    );
    $response = $erpClient->sendRequest($request);

Zugangsdaten in der URL (:literal:`https://user:secret@host/`) werden mit
:literal:`invalid_target` abgelehnt. HTTP Guard speichert, injiziert und
rotiert keine Zugangsdaten.

Gebundene Clients übernehmen die globalen TYPO3-Einstellungen aus
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']`, zum Beispiel :literal:`timeout`,
:literal:`connect_timeout`, :literal:`verify` und die Standard-Header
einschließlich :literal:`User-Agent`. Public Fetch übernimmt :literal:`verify`
und, wenn sie kürzer als seine eigenen Grenzen sind, :literal:`timeout` und
:literal:`connect_timeout`. Der Client sendet einen eigenen festen
:literal:`User-Agent` und keine konfigurierten Header. :php:`forEndpoint()`
nimmt keine Anfrageoptionen an. Optionen für einen einzelnen Endpunkt, etwa
ein eigenes Client-Zertifikat, lassen sich über die öffentliche API dieser
Version nicht setzen.

.. _developer-howto-local:

Wie erreiche ich einen Dienst auf meinem Entwicklungsrechner?
=============================================================

Eine Loopback-Adresse braucht ein Profil mit :literal:`allowLoopback`.
Jeder Loopback-Eintrag muss eine einzelne Adresse sein (/32 oder /128):

.. code-block:: php
    :caption: Profil für einen lokalen Dienst in einem Entwicklungskontext

    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']['endpoints']['local-mock'] = [
        'origin' => 'http://localhost:8025',
        'allowedCidrs' => ['127.0.0.1/32'],
        'methods' => ['GET', 'POST'],
        'allowLoopback' => true,
        'purpose' => 'Lokaler Mock des Benachrichtigungsdienstes',
        'owner' => 'Entwicklungsteam',
    ];
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']['resolver']['staticHosts']['localhost'] = ['127.0.0.1'];

Der Guard löst Hostnamen mit DNS-Abfragen an die Nameserver aus
:file:`/etc/resolv.conf` auf. Er liest weder :file:`/etc/hosts` noch
Suchdomänen. Ein Name, den das Betriebssystem nur aus :file:`/etc/hosts`
kennt, wie :literal:`localhost`, braucht deshalb einen Eintrag in
:literal:`resolver.staticHosts`. Solche Profile gehören nicht in die
Produktionskonfiguration.

Entwicklungsumgebungen exportieren oft :literal:`HTTP_PROXY` oder
:literal:`NO_PROXY`. Diese Variablen führen bei jeder geschützten Anfrage
zu :literal:`proxy_unsupported`; sie sind aus dem PHP-Prozess zu
entfernen.

.. _developer-howto-check:

Wie prüfe ich eine URL, ohne eine Anfrage zu senden?
====================================================

Auf der Kommandozeile bewertet :literal:`http-guard:policy-check` eine
URL als :literal:`GET`-Anfrage, ohne eine Anfrage zu senden:

.. code-block:: bash
    :caption: Diagnostische Bewertung zweier URLs

    vendor/bin/typo3 http-guard:policy-check http://169.254.169.254/latest/meta-data/
    vendor/bin/typo3 http-guard:policy-check https://www.example.org --no-dns

In PHP validiert die Methode :php:`assertRawUri()` eines
:php:`TargetNormalizer`-Objekts nur die Syntax eines URL-Strings. Die
Methode löst den Host nicht auf und kann deshalb nicht feststellen, ob
das Ziel öffentlich ist. Es gibt keine öffentliche PHP-API, die die
vollständige Entscheidung vorhersagt; stattdessen die Anfrage senden und
die Exception behandeln.

.. _developer-howto-migrate:

Wie stelle ich einen vorhandenen Guzzle-Client auf den geschützten Pfad um?
===========================================================================

Code, der :php:`new \GuzzleHttp\Client()` aufruft, ist nicht geschützt. Welcher
Client ihn ersetzt, hängt vom Ziel ab:

.. list-table:: Ersatz für einen eigenen Guzzle-Client
    :header-rows: 1
    :widths: 20 35 45

    * - Ziel
      - Stattdessen verwenden
      - Anpassen
    * - Öffentlich
      - Im Konstruktor :php:`GuzzleHttp\ClientInterface` von TYPO3
        injizieren lassen. Das ist der geschützte Client von TYPO3.
      - Aufrufe wie :php:`$client->request('GET', $url, $options)` bleiben
        unverändert. Optionen des bisherigen Konstruktors, zum Beispiel
        :literal:`base_uri`, bei jeder Anfrage übergeben. Ein :php:`catch`
        für :php:`GuzzleException` fängt auch eine Ablehnung ab.
    * - Öffentlich, mit Prüfung des unveränderten URL-Strings
      - :php:`RequestFactory::request($url, 'GET', $options)`
      - Die URL steht an erster Stelle und muss absolut sein: Eine relative
        URL mit :literal:`base_uri` endet mit :literal:`invalid_target`.
    * - Intern
      - Ein gebundener Client; siehe :ref:`developer-first-integration`.
      - Der Client hat nur die Methode :php:`sendRequest()`. Die absolute URL
        mit Query, die Header und den Body in die PSR-7-Anfrage schreiben.
        Antworten mit dem Status 4xx und 5xx werden zurückgegeben.
        Zeitlimits kommen aus den globalen Einstellungen von TYPO3.

.. _developer-howto-third-party:

Wie verbinde ich die Extension eines Drittanbieters mit einem internen System?
==============================================================================

Den Konstruktor des Services ansehen, der die Anfrage sendet.

**Er nimmt einen PSR-18-Client an.** Der Konstruktor hat einen Parameter vom
Typ :php:`Psr\Http\Client\ClientInterface`. Den Service im eigenen Site
Package neu definieren und einen gebundenen Client übergeben:

.. code-block:: yaml
    :caption: Configuration/Services.yaml des Site Packages

    services:
      # Gebunden an das Endpunktprofil "search-index".
      vendor.site_package.search_client:
        class: Psr\Http\Client\ClientInterface
        lazy: Psr\Http\Client\ClientInterface
        factory: ['@Netresearch\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
        arguments: ['search-index']

      # Service der Drittanbieter-Extension; sein Parameter heißt $client.
      Acme\ThirdParty\SearchConnector:
        autowire: true
        public: true
        arguments:
          $client: '@vendor.site_package.search_client'

Die neue Definition ersetzt die ursprüngliche vollständig: Deren Einstellungen
wiederholen, zum Beispiel :literal:`public` und Tags. Die Extension des
Drittanbieters in der :file:`composer.json` des Site Packages unter
:literal:`require` aufführen, damit TYPO3 das Site Package nach ihr lädt. Ohne
diesen Eintrag bleibt die Definition ohne Wirkung, und TYPO3 meldet keinen
Fehler. Ohne Wirkung bleibt sie auch, wenn die Extension das Objekt selbst
erzeugt, statt es aus dem Container zu holen; einen solchen Fall zeigt
:ref:`developer-howto-solr`.

**Er ruft** :php:`RequestFactory` **auf.** Keine Einstellung öffnet für diese
Aufrufe eine interne Adresse; siehe :ref:`faq-global-allow`. Die Extension
muss so geändert werden, dass sie einen PSR-18-Client annimmt.

**Er erzeugt einen eigenen Guzzle- oder cURL-Client.** Die Verbindung
funktioniert und ist nicht geschützt; siehe :ref:`security-coverage`.

.. _developer-howto-solr:

Wie verbinde ich EXT:solr mit einem internen Solr-Server?
=========================================================

EXT:solr erzeugt das Objekt der Klasse :php:`SolrConnection` selbst, und diese
Klasse holt den gewöhnlichen PSR-18-Client von TYPO3 aus dem Container. Ein
Solr-Server mit einer internen Adresse wird deshalb mit
:literal:`address_forbidden` abgelehnt, und die Service-Definition aus dem
vorigen Rezept bleibt ohne Wirkung.

1.  Ein Endpunktprofil für den Server ergänzen, hier mit der ID
    :literal:`solr` und den Methoden :literal:`GET`, :literal:`POST` und
    :literal:`DELETE`; siehe :ref:`configuration-endpoints`.
2.  Die Klasse im eigenen Site Package durch eine ersetzen, die einen
    gebundenen Client übergibt:

    .. code-block:: php
        :caption: Classes/Solr/BoundSolrConnection.php

        <?php

        declare(strict_types=1);

        namespace Vendor\SitePackage\Solr;

        use ApacheSolrForTypo3\Solr\System\Configuration\TypoScriptConfiguration;
        use ApacheSolrForTypo3\Solr\System\Solr\SolrConnection;
        use Solarium\Core\Client\Endpoint;
        use TYPO3\CMS\Core\Utility\GeneralUtility;

        final class BoundSolrConnection extends SolrConnection
        {
            public function __construct(
                Endpoint $readEndpoint,
                Endpoint $writeEndpoint,
                ?TypoScriptConfiguration $configuration = null,
            ) {
                parent::__construct(
                    $readEndpoint,
                    $writeEndpoint,
                    $configuration,
                    // In Configuration/Services.yaml an das Endpunktprofil "solr" gebunden.
                    psr7Client: GeneralUtility::getContainer()->get('vendor.site_package.solr_client'),
                );
            }
        }

    .. code-block:: php
        :caption: ext_localconf.php des Site Packages

        $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][\ApacheSolrForTypo3\Solr\System\Solr\SolrConnection::class] = [
            'className' => \Vendor\SitePackage\Solr\BoundSolrConnection::class,
        ];

    .. code-block:: yaml
        :caption: Configuration/Services.yaml

        services:
          # Öffentlich, weil die Klasse oben diesen Client über seinen Namen abruft.
          vendor.site_package.solr_client:
            class: Psr\Http\Client\ClientInterface
            lazy: Psr\Http\Client\ClientInterface
            public: true
            factory: ['@Netresearch\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
            arguments: ['solr']

Das Rezept lief mit EXT:solr 13.1.7 auf TYPO3 13.4.42 und mit EXT:solr 14.0.4
auf TYPO3 14.3.14: Ein Ping und eine Update-Anfrage erreichten den Testserver.
Den Konstruktor von :php:`SolrConnection` nach einem Update von EXT:solr
vergleichen.

EXT:solr 13.1 ruft außerdem die Seiten der Website über die
:php:`RequestFactory` ab, um sie zu indexieren. Der Hostname der Website muss
auf diesem Server deshalb auf öffentliche Adressen auflösen.

.. _developer-howto-sdk:

Wie verwende ich das SDK eines Drittanbieters?
==============================================

*   Ein SDK, das einen PSR-18-Client annimmt und mit **einem internen
    Origin** spricht, kann einen gebundenen Client erhalten.
*   Ein SDK, das einen Guzzle-Client annimmt und mit öffentlichen Zielen
    spricht, kann den geschützten Client von TYPO3 erhalten; siehe
    :ref:`developer-howto-migrate`.
*   Ein SDK, das seinen eigenen Guzzle- oder cURL-Client erzeugt, ist
    **nicht geschützt**. Es gehört in die Bestandsaufnahme der
    ausgehenden Pfade und ist mit Netzwerkmaßnahmen abzusichern; siehe
    :ref:`admin-setup-inventory`.
*   Ein SDK, das Anfragen über die :php:`RequestFactory` von TYPO3
    sendet, ist wie jeder andere RequestFactory-Aufruf geschützt.

.. _developer-howto-downloads:

Wie lade ich große Dateien herunter?
====================================

Die Option :literal:`stream => true` wird mit :literal:`option_forbidden`
abgelehnt, weil der PHP-Stream-Handler kein kontrollierter Transport ist.
Mit der Option :literal:`sink` der :php:`RequestFactory` lässt sich der
Body der Antwort in eine Datei schreiben; siehe :ref:`api-sdk-options`.
HTTP Guard begrenzt die Größe einer solchen Antwort nicht. Nur Public Fetch hat
eine Grenze; siehe :ref:`api-public-fetch-limits`.

.. _developer-howto-connections:

Wie übertrage ich Dateien per FTP oder SFTP?
============================================

HTTP-Clients decken diese Protokolle nicht ab. Dafür
:php:`Netresearch\HttpGuard\ConnectionClientFactoryInterface` injizieren und
ein Verbindungsprofil nennen. FTP und FTPS brauchen nichts weiter; für SFTP und
Befehle über SSH ist eine SSH-Bibliothek nötig, die mit dem geschützten Stream
arbeitet. Vollständige Klassen enthalten :ref:`connections-usage` und
:ref:`connections-ssh`.
