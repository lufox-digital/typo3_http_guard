.. _developer-guide:

===================
Entwicklerleitfaden
===================

Dieser Leitfaden erklärt HTTP Guard für alle, die TYPO3-Extensions oder
Site Packages mit ausgehenden HTTP-Anfragen schreiben oder pflegen. Er
beschreibt das Grundprinzip in einfachen Worten, zeigt, welche API zu
welcher Aufgabe passt, und führt durch eine erste Integration. Alle
Beispiele des Leitfadens wurden zuletzt am 26. Dezember 2026 mit dem Code
des Commits :literal:`a2c7cf3` ausgeführt, unter TYPO3 13.4.42 mit Guzzle
7.19.1 und unter TYPO3 14.3.14 mit Guzzle 8.8.1, mit gleichen Ergebnissen.

.. _developer-mental-model:

Das Grundprinzip
================

HTTP Guard beantwortet für die Anfragen, die der HTTP-Client von TYPO3
sendet, eine Frage: *Darf dieser Code eine Verbindung zu dieser Adresse
aufbauen?* Andere Anfragen sieht die Extension nicht;
:ref:`security-coverage` nennt sie. Die Antwort hängt nicht allein vom Text
der URL ab. Sie hängt von den IP-Adressen ab, auf die der Hostname
tatsächlich auflöst, denn ein harmlos aussehender Hostname kann auf
:literal:`127.0.0.1`, auf einen internen Dienst oder auf eine
Cloud-Metadatenadresse zeigen. Dieser Angriff heißt Server-Side Request
Forgery (SSRF).

Für die Arbeit mit der Extension genügen drei Grundideen:

**Ein geschützter Pfad.**
    TYPO3 baut den Handler-Stack seiner HTTP-Clients aus der Liste in
    :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']`. HTTP Guard
    setzt eine Middleware vor diese Liste und eine dahinter. Middlewares
    des Projekts bleiben dazwischen. Die erste prüft die Anfrage und
    jeden Redirect; die letzte löst den Hostnamen auf, prüft jede Adresse
    und sendet die Anfrage mit cURL, gebunden an genau diese Adressen.

**Drei Arten von Clients.**
    Ein gewöhnlicher :php:`RequestFactory`-Aufruf darf nur öffentliche
    Internetadressen erreichen. Ein *gebundener Client* erreicht nur den
    einen Endpunkt, den eine Administratorin oder ein Administrator in einem
    Endpunktprofil freigegeben hat; dieser darf intern sein. *Public Fetch*
    ruft ein öffentliches Dokument von einer nicht vertrauenswürdigen URL
    ab, ohne Zugangsdaten zu senden.

**Ablehnen statt ausweichen.**
    Lehnt die Policy eine Anfrage im Modus :literal:`enforce` ab, schlägt
    die Anfrage mit einer Exception fehl, die einen stabilen Ursachencode
    enthält. HTTP Guard wiederholt die Anfrage nie über einen
    ungeschützten Transport, und Anwendungscode sollte das ebenfalls nicht
    tun.

.. _developer-which-api:

Welche API für welche Aufgabe
=============================

.. list-table:: Den Client wählen
    :header-rows: 1
    :widths: 34 33 33

    * - Aufgabe
      - Verwenden
      - Zu beachten
    * - Eine öffentliche API aufrufen oder von einer festen öffentlichen
        URL herunterladen.
      - :php:`TYPO3\CMS\Core\Http\RequestFactory`, wie bisher.
      - Folgt Redirects nur innerhalb desselben Origins. Mit Guzzle 7
        folgen Versionen bis 0.1.5 Redirects mit anderen Statuscodes als
        301, 302, 303, 307 und 308 auch zu einem anderen Origin; siehe
        :ref:`security-versions`.
    * - Ein internes System aufrufen, zum Beispiel ein ERP, einen
        Suchserver oder einen internen Microservice.
      - Einen PSR-18-Client aus
        :php:`EndpointClientFactoryInterface::forEndpoint()`.
      - Benötigt ein Endpunktprofil. Folgt nie Redirects; gibt 4xx- und
        5xx-Antworten zurück, statt eine Exception zu werfen.
    * - Eine URL abrufen, die aus einer Benutzereingabe, aus der Redaktion
        oder aus einem Import stammt.
      - :php:`PublicFetchClientInterface::fetch()`.
      - Nur GET und HEAD; keine Zugangsdaten, Cookies oder eigenen
        Header; darf Redirects auf andere öffentliche Origins folgen.
    * - Dateien über FTP oder FTPS übertragen oder eine SSH-, TCP- oder
        TLS-Verbindung öffnen.
      - Einen Client aus :php:`ConnectionClientFactoryInterface`.
      - Benötigt ein Verbindungsprofil; siehe :ref:`connections`. Für SFTP
        und SSH bindet das Projekt eine SSH-Bibliothek ein.
    * - Eine URL prüfen, ohne eine Anfrage zu senden.
      - Den Befehl :literal:`http-guard:policy-check`.
      - Nur diagnostisch; siehe :ref:`operations-cli-policy-check`.

Die vollständige API-Referenz steht unter :ref:`api`.

.. _developer-first-integration:

Eine erste Integration in vier Schritten
========================================

Das Beispiel verbindet ein Site Package mit einem internen ERP-System
unter :literal:`https://erp.internal.example:8443`.

**Schritt 1: Das Endpunktprofil ergänzen.** Das Profil gehört zur
Projektkonfiguration und wird in der Regel von der Administration
geprüft. Es nennt den Origin, die erlaubten Methoden und das enge Netz
des ERP-Systems. Das vollständige Beispiel zeigt
:ref:`configuration-example`.

In derselben Datei die Zeitlimits setzen. Ein gebundener Client übernimmt
sie nur aus den globalen Einstellungen von TYPO3, und deren Standardwert für
:literal:`timeout` ist: keine Begrenzung.

.. code-block:: php
    :caption: config/system/additional.php: Limits für die HTTP-Clients von TYPO3

    $GLOBALS['TYPO3_CONF_VARS']['HTTP']['timeout'] = 30;
    $GLOBALS['TYPO3_CONF_VARS']['HTTP']['connect_timeout'] = 5;

**Schritt 2: Einen Client in der Service-Konfiguration binden.** Die
Profil-ID steht genau einmal in der Dependency-Injection-Konfiguration.
Sie wird nie aus einer Anfrage übernommen.

.. code-block:: yaml
    :caption: Configuration/Services.yaml des Site Packages

    services:
      _defaults:
        autowire: true
        autoconfigure: true
        public: false

      Vendor\SitePackage\:
        resource: '../Classes/*'

      # Ein PSR-18-Client, der dauerhaft an das Endpunktprofil "erp-orders" gebunden ist.
      vendor.site_package.erp_client:
        class: Psr\Http\Client\ClientInterface
        # Erst bei der ersten Anfrage binden: Ein fehlendes oder abgelaufenes Profil scheitert dann im try-Block des Services.
        lazy: Psr\Http\Client\ClientInterface
        factory: ['@Netresearch\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
        arguments: ['erp-orders']

      Vendor\SitePackage\Service\ErpOrderService:
        arguments:
          $erpClient: '@vendor.site_package.erp_client'

.. warning::
    Der letzte Eintrag unter :literal:`arguments` darf nicht fehlen. Der
    allgemeine Client von TYPO3 hat denselben Typ, deshalb injiziert TYPO3 sonst
    ihn, und zwar ohne Meldung. Der Guard prüft die Anfragen dann gegen die
    öffentliche Standardpolicy: Interne Systeme bleiben gesperrt, aber die
    Methoden, der Origin und das Ablaufdatum des Profils gelten nicht. In einem
    Test eine Anfrage an einen anderen öffentlichen Origin senden: Ein
    gebundener Client lehnt sie mit :literal:`endpoint_mismatch` ab.

**Schritt 3: Den Client verwenden.** Der Service erhält einen
gewöhnlichen PSR-18-Client. Er behandelt die beiden Fehlerarten getrennt:
eine Ablehnung durch die Policy und einen Netzwerkfehler.

.. code-block:: php
    :caption: Classes/Service/ErpOrderService.php

    <?php

    declare(strict_types=1);

    namespace Vendor\SitePackage\Service;

    use GuzzleHttp\Psr7\Request;
    use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
    use Psr\Http\Client\ClientExceptionInterface;
    use Psr\Http\Client\ClientInterface;
    use Psr\Log\LoggerInterface;
    use RuntimeException;

    final readonly class ErpOrderService
    {
        public function __construct(
            // In Configuration/Services.yaml an das Endpunktprofil "erp-orders" gebunden.
            private ClientInterface $erpClient,
            private LoggerInterface $logger,
        ) {}

        /** @param array<string, mixed> $order */
        public function sendOrder(array $order): string
        {
            $request = new Request(
                'POST',
                'https://erp.internal.example:8443/orders',
                ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
                json_encode($order, JSON_THROW_ON_ERROR),
            );

            try {
                $response = $this->erpClient->sendRequest($request);
            } catch (OutboundPolicyExceptionInterface $exception) {
                // Die Policy hat die Anfrage abgelehnt. Dazu gehört ein Hostname, den der
                // Guard nicht auflösen konnte ("resolution_unverified").
                // Den stabilen Ursachencode protokollieren; nie über einen anderen Client wiederholen.
                $this->logger->error('ERP request denied by outbound policy', ['reasonCode' => $exception->reasonCode()]);
                throw new RuntimeException('The ERP request was not permitted.', 1765000001, $exception);
            } catch (ClientExceptionInterface $exception) {
                // Verbindungsfehler, TLS-Fehler oder Timeout, nachdem die Policy den Versuch erlaubt hat.
                throw new RuntimeException('The ERP system could not be reached.', 1765000002, $exception);
            }

            // PSR-18 gibt 4xx- und 5xx-Antworten zurück, statt eine Exception zu werfen.
            if ($response->getStatusCode() !== 201) {
                throw new RuntimeException('Unexpected ERP status ' . $response->getStatusCode(), 1765000003);
            }

            return (string) $response->getBody();
        }
    }

**Schritt 4: Die Entscheidung überprüfen.** Nach dem Leeren der Caches
bewertet der Diagnosebefehl die URL anhand der Policy, ohne das ERP-System
zu kontaktieren:

.. code-block:: bash
    :caption: Den gebundenen Endpunkt bewerten, ohne eine Anfrage zu senden

    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders --endpoint erp-orders

.. code-block:: json
    :caption: Ausgabe für das Profil aus dem Konfigurationsbeispiel

    {"mode":"enforce","decision":"allow","reasonCode":null,"profileId":"erp-orders","policyRevision":"f64f8a607ff681cc10869ca2d0bc2fafbb056006a20867d6f7e01573c7d77f37","httpSent":false,"diagnosticOnly":true}

Dieselbe URL ohne :literal:`--endpoint` wird mit
:literal:`address_forbidden` abgelehnt: Das Profil öffnet die interne
Adresse nicht für gewöhnliche Anfragen. Der Wert von
:literal:`policyRevision` hängt von der Policy ab.

.. _developer-existing-code:

Was sich für bestehenden Code ändert
====================================

Bestehende :php:`RequestFactory`-Aufrufe an öffentliche Ziele
funktionieren unverändert weiter. Im Modus :literal:`enforce` sind für
Anwendungscode die folgenden Unterschiede zu einem ungeschützten TYPO3
sichtbar:

.. list-table:: Verhalten geschützter RequestFactory-Aufrufe
    :header-rows: 1
    :widths: 40 60

    * - Situation
      - Ergebnis
    * - Der Host löst auf eine private Adresse, eine Loopback-,
        Link-Local- oder Metadatenadresse oder eine andere nicht
        öffentliche Adresse auf.
      - :literal:`address_forbidden`
    * - Die URL ist relativ, auch zusammen mit :literal:`base_uri`, enthält
        Zugangsdaten (:literal:`user:pass@`), Leerraum, Steuerzeichen oder
        einen Backslash oder ist länger als 8192 Byte.
      - :literal:`invalid_target`
    * - Die URL endet mit einem Fragment wie :literal:`#preise`.
      - Erlaubt. Der Guard entfernt das Fragment, weil kein Client es sendet.
    * - Der Hostname enthält einen Unterstrich oder Nicht-ASCII-Zeichen,
        oder die IP-Adresse ist als eine einzige Dezimalzahl, oktal oder
        hexadezimal geschrieben.
      - :literal:`invalid_target`. Internationalisierte Domainnamen in
        ihrer :literal:`xn--`-Form schreiben.
    * - Das Schema ist weder :literal:`http` noch :literal:`https`.
      - :literal:`scheme_forbidden`
    * - Ein Redirect zeigt auf ein anderes Schema, einen anderen Host
        oder einen anderen Port. Dazu zählen auch der Wechsel von HTTP zu
        HTTPS und ein Redirect von :literal:`example.org` zu
        :literal:`www.example.org`.
      - :literal:`redirect_forbidden`. Die endgültige URL direkt
        aufrufen oder für öffentliche Dokumente Public Fetch verwenden.
    * - Die Anfrage setzt einen :literal:`Host`-Header, der von der URL
        abweicht.
      - :literal:`authority_mismatch`
    * - Die Anfrage verwendet :literal:`proxy`, oder in der
        Prozessumgebung ist eine Proxyvariable gesetzt.
      - :literal:`proxy_unsupported`
    * - Die Anfrage verwendet :literal:`stream`, :literal:`curl`,
        :literal:`debug` oder eine unbekannte Option.
      - :literal:`option_forbidden`. Alle Optionen nennt
        :ref:`api-sdk-options`.

Vier weitere Punkte werden leicht übersehen:

*   :php:`PolicyException` erweitert die :php:`TransferException` von Guzzle und
    implementiert das PSR-18-Interface :php:`ClientExceptionInterface`. Ein
    Block :php:`catch (GuzzleException $e)` fängt deshalb auch eine Ablehnung
    ab, wie bei einem Server, der nicht erreichbar ist. Soll der Code eine
    Ablehnung anders behandeln, vorher
    :php:`OutboundPolicyExceptionInterface` abfangen.
*   Die Entscheidung :literal:`allow` bedeutet, dass die Policy den Versuch
    erlaubt hat. Die Anfrage kann trotzdem an einem Verbindungsfehler,
    einem TLS-Fehler oder einem Timeout scheitern. Ein DNS-Fehler wird im
    Modus :literal:`enforce` anders gemeldet: Der Guard löst den Namen
    selbst auf, der Fehler kommt deshalb als :php:`PolicyException` mit
    :literal:`resolution_unverified` an.
*   Nur :ref:`Public Fetch <api-public-fetch-limits>` begrenzt die Größe einer
    HTTP-Antwort und die Gesamtdauer einer Anfrage. Bei einem
    RequestFactory-Aufruf die Optionen :literal:`timeout` und
    :literal:`connect_timeout` setzen. Gebundene Clients nehmen keine Optionen
    an; sie verwenden die globalen Einstellungen :literal:`HTTP.timeout` und
    :literal:`HTTP.connect_timeout`. Die Größe ihrer Antworten in der Anwendung
    prüfen.
*   :php:`GeneralUtility::getUrl()` gibt bei einer Ablehnung :php:`false`
    zurück, wie bei einem Verbindungsfehler oder einem Fehlerstatus. Die
    Ursache steht dann nur im Log. Braucht der Code sie, die Anfrage mit der
    :php:`RequestFactory` senden und die Exception abfangen.

    Für eine URL, die von anderen kommt, stattdessen die
    :php:`RequestFactory` aufrufen: :php:`getUrl()` übergibt eine URL, deren
    Schema nicht klein geschrieben ist, etwa :literal:`HTTP://`, oder die
    hinter einem Stream-Wrapper steht, am Guard vorbei an
    :php:`file_get_contents()`; siehe :ref:`admin-pitfalls-coverage`.

Guzzle-Clients, die die :php:`GuzzleClientFactory` von TYPO3 erzeugt,
verwenden denselben Handler-Stack; auch ihre Anfragen werden bewertet. Nur die
dekorierte :php:`RequestFactory` prüft zusätzlich streng den unveränderten
URL-String. Ersetzt anderer Code die Handler-Liste, nachdem TYPO3 gestartet ist,
sendet ein Client, der danach mit der :php:`GuzzleClientFactory` entsteht,
ungeprüft; die :php:`RequestFactory` und der HTTP-Client des Containers lehnen
ihre Anfragen im Modus :literal:`enforce` dagegen ab; siehe
:ref:`admin-pitfalls-coverage`. Die :php:`RequestFactory` bleibt deshalb der
empfohlene Einstiegspunkt.

Einen mit :php:`new \GuzzleHttp\Client()` erzeugten Client und SDKs von
Drittanbietern mit eigenem HTTP-Stack schützt der Guard nicht. Dasselbe
gilt für eine Anfrage, die mit Guzzle 7 eine eigene Anfrageoption
:literal:`handler` übergibt: Die Option ersetzt den gesamten
Handler-Stack. Guzzle 8 lehnt diese Anfrageoption selbst ab. Die
vollständige Liste steht unter :ref:`security-coverage`. Wie ein vorhandener
Guzzle-Client auf den geschützten Pfad kommt, zeigt
:ref:`developer-howto-migrate`.

.. _developer-next:

Weiterlesen
===========

.. toctree::
    :maxdepth: 1

    HowTo
    /Api/Index
    Testing
    Troubleshooting

:ref:`developer-howto` enthält Rezepte für typische Aufgaben,
:ref:`developer-testing` zeigt, wie sich eine Integration testen lässt,
und :ref:`developer-troubleshooting` ordnet Symptomen ihre Ursachen zu.
Wer an HTTP Guard selbst arbeiten möchte, liest :ref:`development`.
