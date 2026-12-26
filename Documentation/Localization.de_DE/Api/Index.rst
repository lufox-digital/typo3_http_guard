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

.. contents:: Auf dieser Seite
    :local:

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

    .. php:method:: fetch(Psr\Http\Message\UriInterface $uri, string $method = 'GET', Netresearch\HttpGuard\PublicFetchLimits $limits = new PublicFetchLimits())
        :returntype: Psr\Http\Message\ResponseInterface

        Akzeptiert ausschließlich GET oder HEAD und baut eine eigene
        öffentliche Anfrage ohne geerbte Zugangsdaten oder Body auf.

Public Fetch übernimmt keine Authentifizierung, Cookies, Clientzertifikate,
SSL-Schlüssel, benutzerdefinierten Header, Bodys oder Standardwerte für
Query-Parameter eines anderen Clients. In den Modi :literal:`observe` und
:literal:`disabled` gelten die nativen Optionen in
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['curl']` trotzdem auch hier wie für
jede Anfrage von TYPO3, auch eine dort gesetzte Anmeldung. Der Modus
:literal:`enforce` lehnt eine Anfrage mit solchen Optionen ab. Seine feste
Headerliste besteht aus :literal:`Accept`, :literal:`Accept-Encoding` und
:literal:`User-Agent`. Die Query einer zulässigen Ziel-URI bleibt Bestandteil
dieser URI; sie wird nicht geloggt. Erlaubte öffentliche Redirects können zu
einem anderen Origin führen, ohne dass Secrets der ursprünglichen
Integrationsanfrage weitergegeben werden.

.. code-block:: php
    :caption: Roh-URL vor Erstellung eines PSR-7-Objekts prüfen

    use GuzzleHttp\Psr7\Uri;
    use Netresearch\HttpGuard\TargetNormalizer;

    $url = TargetNormalizer::withoutFragment($rawUrl);
    (new TargetNormalizer())->assertRawUri($url);
    $response = $publicFetchClient->fetch(new Uri($url));

Einen vollständigen Service mit Fehlerbehandlung und eigenen Grenzen zeigt
:ref:`developer-howto-untrusted`.

Ein von Benutzern ausgelöster Abruf nimmt keine Profil-ID an. Private Ziele
bleiben auch dann gesperrt, wenn das Projekt ein internes Endpunktprofil
für denselben Hostnamen hat.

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
      - Standardwert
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
HTTP-Einstellungen von TYPO3 gilt weiterhin. Der Transfer endet an der Grenze,
und nichts darüber wird gespeichert. Nur eine Namensauflösung wird nicht
unterbrochen: Läuft die Zeit währenddessen ab, endet der Abruf nach ihr. Wie
lange eine Auflösung des Guards dauern kann, steht unter :ref:`security-dns`. In
den Modi :literal:`observe` und :literal:`disabled` löst auch libcurl den Namen
auf, mit dem Resolver des Systems.

Eine mehrfach komprimierte Antwort wird abgelehnt. Schon wenige Kilobyte davon
zu entpacken kann Minuten dauern, und nichts kann libcurl dabei unterbrechen. Im
Modus :literal:`enforce` prüft der Guard dafür jede Header-Zeile. In den anderen
Modi hat er nur die Response, die Guzzle daraus erzeugt. Guzzle vor 7.17.4 und
8.6.4 kann dabei Zeilen verlieren, sodass ein Server dort verbergen kann, wie
oft seine Antwort komprimiert ist: Eine neuere Version von Guzzle verwenden.
Diese Modi lehnen auch eine einfach komprimierte Antwort ab, wenn der Server
selbst den Header :literal:`X-Encoded-Content-Encoding` sendet, mit dem Guzzle
eine Komprimierung nennt, die es entfernt hat.

Für die Header-Zeilen einer Antwort gelten eigene Grenzen, einschließlich der
Zeilen nach dem Body und derer vorläufiger Antworten. Im Modus
:literal:`enforce` sind es 256 KiB und 2000 Zeilen. In den anderen Modi sendet
Guzzle die Anfrage, und nur libcurl setzt Grenzen: 300 KiB vor dem Body ab
Version 8.3.0 und 5000 Zeilen ab Version 8.14.0. Mit einem älteren libcurl
beschäftigen viele tausend kurze Zeilen Guzzle 8 länger, als die Zeit erlaubt.

Die Grenzen hängen von den Guzzle-Optionen :literal:`sink` und
:literal:`on_headers` ab. Ein eigener Handler darf sie nicht ersetzen.

Andere Grenzen werden beim Aufruf übergeben:

.. code-block:: php
    :caption: Engere Grenzen für eine Linkvorschau

    use Netresearch\HttpGuard\PublicFetchLimits;

    $response = $publicFetchClient->fetch(
        new Uri($url),
        limits: new PublicFetchLimits(maxBytes: 2_097_152, seconds: 5),
    );

.. _api-public-fetch-errors:

Exceptions eines Abrufs
-----------------------

Eine Antwort mit einem Fehlerstatus wie 404 wird zurückgegeben. Jeder andere
Fehler ist eine Exception, die :php:`Psr\Http\Client\ClientExceptionInterface`
implementiert:

*   :php:`OutboundPolicyExceptionInterface`: Die Policy lehnt die URL, eine
    ihrer Adressen, einen Redirect oder die Methode ab. Im Modus
    :literal:`enforce` lehnt sie auch einen Redirect auf eine ungültige URL ab
    und einen Hostnamen, den der Guard nicht auflösen kann, dann mit dem
    Ursachencode :literal:`resolution_unverified`. Ein Tippfehler im Hostnamen
    führt dazu, aber auch ein DNS-Server, der kurz ausfällt; ein späterer
    Versuch kann also gelingen.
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
    enthalten und ist deshalb nicht für Besucher bestimmt.

Die erste vor :php:`ClientExceptionInterface` abfangen, denn sie implementiert
auch dieses Interface.

.. _api-raw-uri:

Roh-URLs und PSR-7
==================

Die Methode :php:`assertRawUri(string $rawUri)` von
:php:`TargetNormalizer` prüft verbotene Syntax, solange die unveränderte
Zeichenkette vorhanden ist. Sie ist eine Instanzmethode und wird auf
einem :php:`TargetNormalizer`-Objekt aufgerufen. Backslashes, Steuerzeichen,
Bytes, die kein gültiges UTF-8 sind, und ungültige Schreibweisen der Roh-URL
ablehnen, bevor daraus ein URI-Objekt entsteht. Aus jeder URL, die diese Prüfung
besteht, lässt sich ein URI-Objekt erzeugen.

Ein Fragment wie :literal:`#preise` ist für den Browser bestimmt, der die Seite
anzeigt. Kein Client sendet es, deshalb gehört es nicht zum Ziel. Der Guard
entfernt es aus der URL eines :php:`RequestFactory`-Aufrufs, aus einer
PSR-7-Anfrage und aus dem :literal:`Location`-Header eines Redirects; den Rest
prüft er und fragt ihn an. :php:`assertRawUri()` lehnt jedes :literal:`#` ab.
Kann ein Link einen Anker haben, zuerst die statische Methode
:php:`TargetNormalizer::withoutFragment(string $url)` aufrufen, das Ergebnis
prüfen und nur dieses Ergebnis verwenden.

Ein PSR-7-URI-Objekt kann Eingaben bereits kodiert haben. Ein späterer
PSR-18-Client kann diese Information nicht rekonstruieren. Deshalb prüft die
geschützte :php:`RequestFactory` rohe Strings, bevor Guzzle sie verarbeitet.
Eigene PSR-18-Anwendungen müssen die ursprüngliche URL selbst prüfen, wie im
Public-Fetch-Beispiel. Dasselbe gilt für rohe Vault-Resource-URLs, bevor
daraus ein RequestInterface-Objekt entsteht.

.. _api-errors:

Policyfehler behandeln
======================

:php:`PolicyException` implementiert :php:`OutboundPolicyExceptionInterface`.
Die Methode :php:`reasonCode()` liefert einen stabilen Code aus
:ref:`operations-reasons`. Die Klasse hat für jeden Code eine Konstante, zum
Beispiel :php:`PolicyException::ADDRESS_FORBIDDEN`. Nach dem Code kann die
Meldung die Ursache erklären, zum Beispiel, welche Option der Policy falsch
ist. Der Wortlaut kann sich ändern; auszuwerten ist der Code.
Exception-Meldungen enthalten weder URLs noch Zugangsdaten noch den Body der
Anfrage. Anwendungen können den Code für eine verständliche Fehlermeldung
verwenden; Secrets oder vollständige Anfragen gehören nicht in ein
zusätzliches Fehlerlog.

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
      - Erlaubt: eine Liste aus Benutzername, Passwort und, wenn gewünscht,
        :literal:`basic` oder :literal:`digest`, mit Guzzle 7 auch
        :literal:`ntlm`. Guzzle 8 ignoriert :literal:`ntlm`: Die Anfrage wird
        ohne Zugangsdaten gesendet. Die Option :literal:`curl`, die Guzzle als
        Ersatz nennt, wird abgelehnt; NTLM setzt daher Guzzle 7 voraus.
    * - :literal:`timeout`, :literal:`connect_timeout`
      - Erlaubt: Zahlen ab 0. Der Wert 0 bedeutet bei :literal:`timeout`
        keine Begrenzung.
    * - :literal:`delay`
      - Erlaubt: eine Anzahl Millisekunden; siehe :ref:`api-concurrency`.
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
      - Erlaubt: :php:`true` oder eine lesbare lokale Datei mit
        CA-Zertifikaten; :php:`false` nur, solange
        :literal:`tls.requireVerification` ausgeschaltet ist.
    * - :literal:`cert`, :literal:`ssl_key`
      - Erlaubt: lesbare lokale Dateien für ein Client-Zertifikat (mTLS), auch
        als Array mit Passphrase. Eine nicht lesbare Datei oder ein Array ohne
        Passphrase endet mit :literal:`option_forbidden`.
    * - :literal:`sink`, :literal:`on_headers`, :literal:`on_stats`,
        :literal:`progress`
      - Erlaubt. Eine Exception aus einem Callback beendet den Transfer.
    * - :literal:`version`
      - Erlaubt: :literal:`1.0`, :literal:`1.1`, :literal:`2` und
        :literal:`2.0`; kein HTTP/3.
    * - :literal:`force_ip_resolve`
      - Erlaubt: :literal:`v4` oder :literal:`v6`. Die Option wählt unter den
        genehmigten Adressen aus: Jede Adresse der Antwort wird weiterhin
        geprüft. Ohne genehmigte Adresse der gewählten Familie lehnt der Modus
        :literal:`enforce` die Anfrage mit :literal:`resolution_unverified` ab;
        der Modus :literal:`observe` meldet sie als :literal:`unverifiable` und
        sendet sie.
    * - :literal:`stream`, :literal:`debug`, :literal:`idn_conversion` mit
        jedem Wert außer :php:`false`
      - :literal:`option_forbidden`
    * - :literal:`curl`, :literal:`curl_multi`, :literal:`stream_context`,
        :literal:`transport_sharing`, auch als leeres Array;
        :literal:`read_timeout`, :literal:`crypto_method`,
        :literal:`crypto_method_max`
      - :literal:`option_forbidden`. Für Digest- und NTLM-Anmeldungen setzt
        Guzzle 7 :literal:`curl` selbst; der Guard erkennt genau diese beiden
        Einstellungen.
    * - :literal:`proxy` mit einem Wert
      - :literal:`proxy_unsupported`. Eine leere Zeichenkette, ein leeres
        Array und :php:`null` sind erlaubt.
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
Tabelle vergleichen. Der Typ eines Werts zählt: :literal:`http_errors`
akzeptiert :php:`false`, aber nicht :php:`0`. Guzzle 8 lehnt einen Wert mit
falschem Typ selbst ab, mit einer :php:`InvalidArgumentException`. Eine als
Text angegebene Zahl, zum Beispiel :php:`'5'` für :literal:`timeout`, wandelt
Guzzle 7 um; Guzzle 8 lehnt sie ab. Siehe auch :ref:`operations-reasons`.

:literal:`sink` kann in einen Dateipfad, eine Resource oder einen
PSR-7-Stream schreiben, ohne dass der Guard eine zusätzliche Kopie der
Antwort anlegt.

Eine URL in :literal:`verify`, :literal:`cert` oder :literal:`ssl_key` und eine
FTP-URL in :literal:`sink` lehnt der Modus :literal:`enforce` mit
:literal:`option_forbidden` ab: Um eine solche Datei anzusehen, würde PHP sich
mit diesem Server verbinden.

In den Callbacks eines Transfers nicht synchron auf denselben Transfer warten;
siehe :ref:`api-nested-requests`.

Guzzle 8 lehnt die Anfrageoption :literal:`handler` selbst ab. Mit Guzzle 7
ersetzt sie den Stack, und die Anfrage wird ohne den Guard gesendet; siehe
:ref:`security-coverage`. Die Option :literal:`sink` legt nur fest,
wohin der Body geschrieben wird; den Stream-Handler von Guzzle aktiviert sie
nicht.

Gebundene Clients und Public Fetch geben eine Antwort zurück, wenn sie
vollständig ist. Einen Transfer abzubrechen oder eine Antwort zu lesen, während
sie eintrifft, erfordert einen Adapter, der den internen Transfer steuert, wie
es der Referenzpatch für nr-vault für dessen eigene APIs tut; einen
Guzzle-Client weiterzugeben, reicht dafür nicht.

.. _api-concurrency:

Mehrere Anfragen gleichzeitig
=============================

Die Anfragen eines Clients kommen gemeinsam voran, wie bei Guzzle. Das gilt
für :php:`requestAsync()`, :php:`GuzzleHttp\Pool` und
:php:`GuzzleHttp\Promise\Utils::settle()`: Wer auf ein Promise wartet, treibt
auch die übrigen Anfragen desselben Clients an. Jeder Client treibt nur seine
eigenen Anfragen an, auch wenn TYPO3 mehrere Clients erzeugt. Eine Anfrage,
deren Promise verworfen wurde, etwa weil eine Exception die Methode vor
:php:`wait()` verlassen hat, sendet daher kein anderer Code.

Eine Namensauflösung blockiert den PHP-Prozess. Der Guard löst die Namen aller
wartenden Anfragen auf, bevor er die erste von ihnen sendet. Fügt ein Pool
später eine Anfrage hinzu, zählt deren Namensauflösung trotzdem zum
:literal:`timeout` der Anfragen, die dann bereits laufen. Für einen Pool mit
vielen verschiedenen Hostnamen einen längeren :literal:`timeout` wählen; wie
lange eine Namensauflösung dauern kann, steht unter :ref:`security-dns`.

Die Option :literal:`delay` hält eine Anfrage um eine Anzahl Millisekunden
zurück. Die Retry-Middleware von Guzzle setzt sie für jeden weiteren Versuch.
Der Guard löst den Namen erst nach dieser Zeit auf und beurteilt die Anfrage
dann. Ist eine Freigabe inzwischen abgelaufen, lehnt er die Anfrage ab.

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
kann sich mit jeder Version ändern oder verschwinden und sollte in anderen
Extensions weder erzeugt noch erweitert noch injiziert werden.

.. _api-vault:

Optionale nr-vault-Migration
============================

nr-vault ist eine eigenständige TYPO3-Extension, die API-Schlüssel,
Zugangsdaten und andere Secrets speichert. HTTP Guard liest sie nicht und
prüft die Anfragen von nr-vault nicht automatisch. Der historische
Referenzpatch ist für seinen aufgezeichneten nr-vault-Quellstand vorgesehen
und muss im Projekt gezielt integriert werden. Er setzt auch den damaligen
Stand von HTTP Guard voraus: Er ruft :php:`PolicyEngine::hostAllowed()` auf,
und diese Methode gibt es nicht mehr. Resource-Origin und OAuth-Token-Origin
benötigen jeweils eigene gebundene Clients und gegebenenfalls eigene Profile.
Die Freigabe für eine öffentliche Resource gilt nicht für einen privaten
Token-Origin und umgekehrt.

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
