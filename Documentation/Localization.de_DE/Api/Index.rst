.. _api:

==========
Client-API
==========

Die öffentlichen Interfaces stehen unter :php:`Netresearch\HttpGuard` und
werden durch TYPO3-Services bereitgestellt. Anwendungen sollten sich
gebundene PSR-18-Clients oder Public Fetch injizieren lassen. Der Guzzle-Client
dahinter ist intern und keine öffentliche API.

Diese Seite ist die Referenz der API für HTTP-Anfragen. Einen geführten
Einstieg mit vollständigen Beispielen bietet :ref:`developer-guide`;
aufgabenorientierte Rezepte enthält :ref:`developer-howto`. Die Clients für
FTP, SSH und Sockets beschreibt :ref:`connections-usage`.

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

        Erzeugt einen an ein konfiguriertes Endpunktprofil gebundenen Client.
        Eine unbekannte Profil-ID wird in jedem Modus mit
        :literal:`grant_invalid` abgelehnt, ein abgelaufenes Profil nur im
        Modus :literal:`enforce`.

Die Profil-ID gehört in den vertrauenswürdigen Servicecode oder in dessen
Dependency-Injection-Konfiguration. Sie darf nicht aus dem aktuellen
Webaufruf stammen. Das folgende Beispiel verwendet das Profil aus
:ref:`configuration-example`:

.. code-block:: php
    :caption: Eine Anfrage mit einem gebundenen Client senden

    use GuzzleHttp\Psr7\Request;

    $client = $endpointClientFactory->forEndpoint('erp-orders');
    $response = $client->sendRequest(
        new Request('GET', 'https://erp.internal.example:8443/orders'),
    );

Einen vollständigen Service zeigt :ref:`developer-first-integration`. Seine
Konfiguration erzeugt den Client erst bei der ersten Anfrage, damit ein
fehlendes Profil keine Seiten stört, die nichts senden.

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

        Akzeptiert ausschließlich GET oder HEAD und baut eine eigene
        öffentliche Anfrage ohne geerbte Zugangsdaten oder Body auf.

Public Fetch übernimmt keine Authentifizierung, Cookies, Clientzertifikate,
SSL-Schlüssel, benutzerdefinierten Header, Bodys oder Standardwerte für
Query-Parameter eines anderen Clients. Seine feste Headerliste besteht aus
:literal:`Accept`, :literal:`Accept-Encoding` und :literal:`User-Agent`. Die
Query einer zulässigen Ziel-URI bleibt Bestandteil dieser URI; sie wird nicht
geloggt. Erlaubte öffentliche Redirects können zu einem anderen Origin führen,
ohne dass Secrets der ursprünglichen Integrationsanfrage weitergegeben werden.

.. code-block:: php
    :caption: Roh-URL vor Erstellung eines PSR-7-Objekts prüfen

    use GuzzleHttp\Psr7\Uri;
    use Netresearch\HttpGuard\TargetNormalizer;

    (new TargetNormalizer())->assertRawUri($rawUrl);
    $response = $publicFetchClient->fetch(new Uri($rawUrl));

Einen vollständigen Service mit Fehlerbehandlung und Größenprüfung zeigt
:ref:`developer-howto-untrusted`.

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
nicht rekonstruieren. Deshalb prüft die geschützte :php:`RequestFactory` rohe
Strings, bevor Guzzle sie verarbeitet. Eigene PSR-18-Anwendungen müssen die
ursprüngliche URL selbst prüfen, wie im Public-Fetch-Beispiel. Dasselbe gilt
für rohe Vault-Resource-URLs, bevor daraus ein RequestInterface-Objekt
entsteht.

.. _api-errors:

Policyfehler behandeln
======================

:php:`PolicyException` implementiert :php:`OutboundPolicyExceptionInterface`.
Die Methode :php:`reasonCode()` liefert einen stabilen Code aus
:ref:`operations-reasons`. Exception-Meldungen enthalten weder URLs noch
Zugangsdaten noch den Body der Anfrage. Anwendungen können den Code für eine
verständliche Fehlermeldung verwenden; Secrets oder vollständige Anfragen
gehören nicht in ein zusätzliches Fehlerlog.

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
      - Erlaubt: Basic- und :literal:`digest`-Authentifizierung, mit Guzzle 7
        auch :literal:`ntlm`. Guzzle 8 ignoriert :literal:`ntlm`: Die Anfrage
        wird ohne Zugangsdaten gesendet. Die Option :literal:`curl`, die Guzzle
        als Ersatz nennt, wird abgelehnt; NTLM setzt daher Guzzle 7 voraus.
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
      - Erlaubt. Eine Exception aus einem Callback beendet den Transfer.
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
    * - :literal:`base_uri`, :literal:`synchronous`, :literal:`protocols`,
        :literal:`on_trailers`, :literal:`cert_type`, :literal:`ssl_key_type`,
        :literal:`multiplex`, :literal:`retries` und die PSR-17-Factorys von
        Guzzle 8, zum Beispiel :literal:`response_factory`
      - Erlaubt; :literal:`protocols` nur mit :literal:`http` und
        :literal:`https`. Die :php:`RequestFactory` verlangt auch mit
        :literal:`base_uri` eine absolute URL.
    * - Jeder andere Name, zum Beispiel eine Option für eine Middleware des
        Projekts
      - :literal:`option_forbidden`

Die Ablehnung nennt die Option nicht. Die Optionen des Aufrufs mit dieser
Tabelle vergleichen. Ein Wert mit falschem Typ kann stattdessen mit einer
Exception von Guzzle selbst enden; siehe :ref:`operations-reasons`.

:literal:`sink` kann in einen Dateipfad, eine Resource oder einen
PSR-7-Stream schreiben, ohne dass der Guard eine zusätzliche Kopie der
Antwort anlegt.

In den Callbacks eines Transfers nicht synchron auf denselben Transfer warten;
siehe :ref:`api-nested-requests`.

Unix-Sockets, Transport-Sharing und rohe cURL-multi-Optionen werden ebenfalls
abgelehnt. Guzzle 8 lehnt die Anfrageoption :literal:`handler` selbst ab. Mit
Guzzle 7 ersetzt sie den Stack, und die Anfrage wird ohne den Guard gesendet;
siehe :ref:`security-coverage`. Die Option :literal:`sink` legt nur fest,
wohin der Body geschrieben wird; den Stream-Handler von Guzzle aktiviert sie
nicht. Die Optionen, mit denen Guzzle 7 intern Digest- und
NTLM-Authentifizierung steuert, sind am Quellcode geprüft; der Guard
unterscheidet sie von beliebigen rohen cURL-Optionen.

Gebundene Clients und Public Fetch geben eine Antwort zurück, wenn sie
vollständig ist. Einen Transfer abzubrechen oder eine Antwort zu lesen, während
sie eintrifft, erfordert einen Adapter, der den internen Transfer steuert, wie
es der Referenzpatch für nr-vault für dessen eigene APIs tut; einen
Guzzle-Client weiterzugeben, reicht dafür nicht.

.. _api-vault:

Optionale nr-vault-Migration
============================

nr-vault ist eine eigenständige TYPO3-Extension, die API-Schlüssel,
Zugangsdaten und andere Secrets speichert. HTTP Guard liest sie nicht und
prüft die Anfragen von nr-vault nicht automatisch. Der historische
Referenzpatch ist für seinen aufgezeichneten nr-vault-Quellstand vorgesehen
und muss im Projekt gezielt integriert werden. Resource-Origin und
OAuth-Token-Origin benötigen jeweils eigene gebundene Clients und
gegebenenfalls eigene Profile. Die Freigabe für eine öffentliche Resource gilt
nicht für einen privaten Token-Origin und umgekehrt.

Der Abruf von Secrets, Auditing, Maskierung, Größenlimits und das bestehende
Abbruch- und Streamingverhalten von Vault bleiben Aufgaben des
Vault-Adapters. Dessen konkrete `Referenzmigration samt Nachweisen
<https://github.com/lufox-digital/typo3_http_guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/integrations/nr-vault/EVIDENCE.md>`_
gilt nur für diesen historischen Stand. Die Extension liefert kein
Vault-Overlay und übernimmt weder Deployment noch eine neue vollständige
Vault-Prüfung. Der reguläre TYPO3-RequestFactory-Schutz benötigt keine
Vault-Migration.

.. toctree::
    :maxdepth: 1

    NestedRequests
