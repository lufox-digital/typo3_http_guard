.. _developer-howto:

========================
Wie mache ich …? Rezepte
========================

Aufgabenorientierte Rezepte für alle, die HTTP Guard in einer
TYPO3-Extension oder einem Site Package verwenden. Jedes Rezept verwendet
nur die drei öffentlichen Interfaces und, um Roh-URLs zu prüfen, die
unter :ref:`api-raw-uri` beschriebene Methode
:php:`TargetNormalizer::assertRawUri()`. Die PHP- und YAML-Beispiele
wurden ausgeführt, die Ausgaben stammen aus diesen Läufen;
:ref:`developer-guide` nennt die Versionen.

.. _developer-howto-public:

Wie rufe ich weiterhin eine öffentliche API auf?
================================================

Es muss sich nichts ändern. :php:`TYPO3\CMS\Core\Http\RequestFactory`
wie bisher injizieren. Der Aufruf wird automatisch geschützt und darf nur
öffentliche Adressen erreichen. Die Policy-Exception vor der
Guzzle-Exception abfangen, weil eine Ablehnung keine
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
                // Die Ablehnung durch die Policy zuerst abfangen: Sie ist keine GuzzleException. Ein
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
Projektkonfiguration, der Factory-Aufruf in
:file:`Configuration/Services.yaml` und der Service, der einen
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
        factory: ['@Netresearch\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
        arguments: ['erp-orders']

      vendor.site_package.search_client:
        class: Psr\Http\Client\ClientInterface
        factory: ['@Netresearch\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
        arguments: ['search-index']

:php:`forEndpoint()` wirft eine :php:`PolicyException` mit dem
Ursachencode :literal:`grant_invalid`, wenn kein Profil mit dieser ID
existiert. Mit dieser Service-Konfiguration geschieht das, sobald der
Container den Service erzeugt, der den Client verwendet, und nicht erst
bei der ersten Anfrage.

.. _developer-howto-untrusted:

Wie rufe ich eine URL aus einer Benutzereingabe ab?
===================================================

Mit Public Fetch. Dieser Client nimmt keine Profil-ID an, sendet keine
Zugangsdaten und lehnt jede nicht öffentliche Adresse ab, auch wenn für
denselben Host ein Profil existiert. Den unveränderten String mit der
Methode :php:`assertRawUri()` eines :php:`TargetNormalizer`-Objekts
prüfen, bevor ein URI-Objekt erzeugt wird.

.. code-block:: php
    :caption: Classes/Service/RemoteDocumentFetcher.php

    <?php

    declare(strict_types=1);

    namespace Vendor\SitePackage\Service;

    use GuzzleHttp\Psr7\Uri;
    use InvalidArgumentException;
    use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
    use Netresearch\HttpGuard\PublicFetchClientInterface;
    use Netresearch\HttpGuard\TargetNormalizer;
    use RuntimeException;

    final readonly class RemoteDocumentFetcher
    {
        private const MAX_BYTES = 2_097_152;

        public function __construct(private PublicFetchClientInterface $publicFetch) {}

        /** Ruft ein öffentliches Dokument ab, dessen URL aus der Redaktion oder aus einem Import stammt. */
        public function fetch(string $untrustedUrl): string
        {
            try {
                // Zuerst den unveränderten String prüfen: Ein PSR-7-URI-Objekt kann ein
                // leeres Fragment bereits verworfen oder die Eingabe neu kodiert haben.
                (new TargetNormalizer())->assertRawUri($untrustedUrl);
                $response = $this->publicFetch->fetch(new Uri($untrustedUrl));
            } catch (OutboundPolicyExceptionInterface $exception) {
                // Zum Beispiel invalid_target, address_forbidden oder redirect_forbidden.
                throw new InvalidArgumentException('This URL cannot be fetched: ' . $exception->reasonCode(), 1765000011, $exception);
            }

            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('Unexpected status ' . $response->getStatusCode(), 1765000012);
            }
            // HTTP Guard begrenzt die Größe der Antwort nicht. Die Übertragung ist hier
            // abgeschlossen; diese Prüfung deshalb mit einem endlichen HTTP-Timeout kombinieren.
            $size = $response->getBody()->getSize();
            if ($size === null || $size > self::MAX_BYTES) {
                throw new RuntimeException('The document is too large.', 1765000013);
            }

            return (string) $response->getBody();
        }
    }

.. list-table:: Ergebnisse des Beispiels für typische Eingaben
    :header-rows: 1
    :widths: 60 40

    * - Eingabe
      - Ursachencode
    * - :literal:`http://169.254.169.254/latest/meta-data/`
      - :literal:`address_forbidden`
    * - :literal:`http://127.0.0.1/` oder :literal:`http://10.0.0.5/`
      - :literal:`address_forbidden`
    * - :literal:`https://user:secret@www.example.org/`
      - :literal:`invalid_target`
    * - :literal:`https://www.example.org/page#section`
      - :literal:`invalid_target`
    * - :literal:`file:///etc/passwd` oder :literal:`ftp://example.org/`
      - :literal:`scheme_forbidden`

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
:ref:`operations-reasons`. Die Meldung der Exception hat die Form
:literal:`Outbound HTTP policy: <Ursachencode>` und enthält keine URL.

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
        :literal:`max` zählen als fünf Redirects. Mit Guzzle 7 beurteilen
        Versionen bis 0.1.5 nur einige Statuscodes; siehe
        :ref:`security-redirects`.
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

Gebundene Clients übernehmen die globalen
TYPO3-Einstellungen aus :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']`, zum
Beispiel :literal:`timeout`, :literal:`connect_timeout`,
:literal:`verify` und die Standard-Header einschließlich
:literal:`User-Agent`. Public Fetch übernimmt :literal:`timeout`,
:literal:`connect_timeout` und :literal:`verify`, sendet aber einen
eigenen festen :literal:`User-Agent` und keine konfigurierten Header.
:php:`forEndpoint()` nimmt keine Anfrageoptionen an. Optionen für einen
einzelnen Endpunkt, etwa ein eigenes Client-Zertifikat, lassen sich über
die öffentliche API dieser Version nicht setzen.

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

.. _developer-howto-sdk:

Wie verwende ich das SDK eines Drittanbieters?
==============================================

*   Ein SDK, das einen PSR-18-Client annimmt und mit **einem internen
    Origin** spricht, kann einen gebundenen Client erhalten.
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
HTTP Guard begrenzt die Größe einer Antwort nicht.
