.. _developer-testing:

=============================
Die eigene Integration testen
=============================

Eine Integration mit HTTP Guard lässt sich auf drei Ebenen testen:
Unit-Tests des Service mit einem Ersatz für den PSR-18-Client,
funktionale Tests mit einem gestarteten TYPO3, die die Policyentscheidung
belegen, und Policy-Prüfungen in der Deployment-Pipeline. Keiner dieser
Tests benötigt eine Verbindung zum echten Zielsystem. Die Testklassen auf
dieser Seite wurden mit PHPUnit 11.5 ausgeführt; :ref:`developer-guide`
nennt die übrigen Versionen.

.. _developer-testing-unit:

Unit-Tests mit einem Ersatz-Client
==================================

Ein Service, der :php:`Psr\Http\Client\ClientInterface` erhält, lässt
sich ohne HTTP Guard testen. Der Test deckt die beiden Fälle ab, die
für Anwendungscode zählen: eine erfolgreiche Antwort und eine Ablehnung
durch die Policy. Eine anonyme Klasse, die
:php:`OutboundPolicyExceptionInterface` implementiert, ersetzt die echte
Exception.

.. code-block:: php
    :caption: Tests/Unit/Service/ErpOrderServiceTest.php

    <?php

    declare(strict_types=1);

    namespace Vendor\SitePackage\Tests\Unit\Service;

    use GuzzleHttp\Psr7\Response;
    use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
    use PHPUnit\Framework\Attributes\Test;
    use PHPUnit\Framework\TestCase;
    use Psr\Http\Client\ClientInterface;
    use Psr\Http\Message\RequestInterface;
    use Psr\Http\Message\ResponseInterface;
    use Psr\Log\NullLogger;
    use RuntimeException;
    use Vendor\SitePackage\Service\ErpOrderService;

    final class ErpOrderServiceTest extends TestCase
    {
        #[Test]
        public function sendsTheOrderToTheConfiguredOrigin(): void
        {
            $client = new class implements ClientInterface {
                public ?RequestInterface $request = null;

                public function sendRequest(RequestInterface $request): ResponseInterface
                {
                    $this->request = $request;

                    return new Response(201, ['Content-Type' => 'application/json'], '{"id":42}');
                }
            };

            $result = (new ErpOrderService($client, new NullLogger()))->sendOrder(['sku' => 'A-1']);

            self::assertSame('{"id":42}', $result);
            self::assertSame('POST', $client->request?->getMethod());
            self::assertSame('https://erp.internal.example:8443/orders', (string) $client->request?->getUri());
        }

        #[Test]
        public function reportsAPolicyDenialWithoutFallback(): void
        {
            $denial = new class ('Outbound HTTP policy: endpoint_mismatch') extends RuntimeException implements OutboundPolicyExceptionInterface {
                public function reasonCode(): string
                {
                    return 'endpoint_mismatch';
                }
            };
            $client = $this->createStub(ClientInterface::class);
            $client->method('sendRequest')->willThrowException($denial);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionCode(1765000001);

            (new ErpOrderService($client, new NullLogger()))->sendOrder(['sku' => 'A-1']);
        }
    }

Der Test gehört zum Service aus :ref:`developer-first-integration`.
Ergebnis des Laufs: :literal:`OK (2 tests, 5 assertions)`.

.. _developer-testing-functional:

Funktionale Tests mit einem gestarteten TYPO3
=============================================

Ein funktionaler Test mit :literal:`typo3/testing-framework` startet
TYPO3 mit der Extension und einer Testpolicy. Er belegt ohne
Netzwerkverkehr vier Dinge: Eine gewöhnliche Anfrage erreicht den
internen Endpunkt nicht, der Container liefert einen gebundenen Client,
ein unbekanntes Profil wird abgelehnt, und die Service-Konfiguration des
Site Packages verwendet das Profil. Die erste Anfrage wird abgelehnt, bevor
eine Verbindung aufgebaut wird, weil der Hostname statisch auf eine private
Adresse auflöst.

.. code-block:: php
    :caption: Tests/Functional/OutboundPolicyTest.php

    <?php

    declare(strict_types=1);

    namespace Vendor\SitePackage\Tests\Functional;

    use GuzzleHttp\Psr7\Request;
    use Netresearch\HttpGuard\EndpointClientFactoryInterface;
    use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
    use PHPUnit\Framework\Attributes\Test;
    use Psr\Http\Client\ClientInterface;
    use TYPO3\CMS\Core\Http\RequestFactory;
    use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

    final class OutboundPolicyTest extends FunctionalTestCase
    {
        protected array $testExtensionsToLoad = ['netresearch/nr-http-guard', 'vendor/site-package'];

        protected array $configurationToUseInTestInstance = [
            'EXTCONF' => [
                'nr_http_guard' => [
                    'resolver' => ['staticHosts' => ['erp.internal.example' => ['10.23.4.12']]],
                    'endpoints' => [
                        'erp-orders' => [
                            'origin' => 'https://erp.internal.example:8443',
                            'allowedCidrs' => ['10.23.4.12/32'],
                            'methods' => ['GET', 'POST'],
                            'purpose' => 'Auftragsabgleich mit dem ERP',
                            'owner' => 'Team Integrationsplattform',
                        ],
                    ],
                ],
            ],
        ];

        #[Test]
        public function ordinaryRequestsCannotReachTheInternalEndpoint(): void
        {
            try {
                $this->get(RequestFactory::class)->request('https://erp.internal.example:8443/orders');
                self::fail('The request must be denied before a connection is opened.');
            } catch (OutboundPolicyExceptionInterface $exception) {
                self::assertSame('address_forbidden', $exception->reasonCode());
            }
        }

        #[Test]
        public function theContainerProvidesABoundClient(): void
        {
            $client = $this->get(EndpointClientFactoryInterface::class)->forEndpoint('erp-orders');

            self::assertInstanceOf(ClientInterface::class, $client);
        }

        #[Test]
        public function anUnknownProfileIsRejected(): void
        {
            try {
                $this->get(EndpointClientFactoryInterface::class)->forEndpoint('does-not-exist');
                self::fail('An unknown profile ID must be rejected.');
            } catch (OutboundPolicyExceptionInterface $exception) {
                self::assertSame('grant_invalid', $exception->reasonCode());
            }
        }

        #[Test]
        public function theServiceConfigurationUsesTheProfile(): void
        {
            // Das Profil enthält DELETE nicht, deshalb lehnt der gebundene Client die Anfrage ab.
            // Eine falsch geschriebene Profil-ID in der Services.yaml endet stattdessen mit grant_invalid.
            try {
                $this->get('vendor.site_package.erp_client')
                    ->sendRequest(new Request('DELETE', 'https://erp.internal.example:8443/orders'));
                self::fail('The bound client must deny the method.');
            } catch (OutboundPolicyExceptionInterface $exception) {
                self::assertSame('endpoint_mismatch', $exception->reasonCode());
            }
        }
    }

In :php:`$testExtensionsToLoad` den Eintrag :literal:`vendor/site-package`
durch den Composer-Namen des eigenen Site Packages ersetzen und die weiteren
Extensions ergänzen, die es benötigt. In der
:file:`Configuration/Services.yaml` für
:literal:`vendor.site_package.erp_client` die Einstellung
:literal:`public: true` setzen: Einen privaten Service kann ein Test nur
holen, wenn ihn ein öffentlicher Service verwendet. Das Beispiel lief mit
typo3/testing-framework 9.7.0 und SQLite auf TYPO3 13.4.42 und 14.3.14
fehlerfrei durch, gestartet mit der Konfiguration des Frameworks für
funktionale Tests:

.. code-block:: bash
    :caption: Den funktionalen Test mit SQLite ausführen; Vendor-Pfad anpassen

    typo3DatabaseDriver=pdo_sqlite vendor/bin/phpunit \
        --configuration vendor/typo3/testing-framework/Resources/Core/Build/FunctionalTests.xml \
        Tests/Functional/OutboundPolicyTest.php

Ergebnis des Laufs: :literal:`OK (4 tests, 4 assertions)`.

.. _developer-testing-pipeline:

Policy-Prüfungen in der Pipeline
================================

Die Diagnosebefehle liefern Exitcodes, die eine Deployment-Pipeline
auswerten kann. Sie senden keine HTTP-Anfrage an das Ziel. Die folgenden
Befehle lassen die Pipeline fehlschlagen, wenn die Policy ungültig ist, wenn
ein Endpunktprofil abgelaufen ist oder in den nächsten 30 Tagen abläuft, wenn
HTTP Guard den Prozess nicht schützt (ein anderer Modus als
:literal:`enforce`, eine nicht unterstützte Laufzeitumgebung, ein Proxy oder
eine HTTP-Einstellung, mit der jede Anfrage scheitert), wenn der gebundene
Endpunkt abgelehnt würde oder wenn die Metadatenadresse erlaubt würde. Für
Verbindungsprofile :literal:`--fail-on-warning=expiredConnections` und
:literal:`--fail-on-warning=expiringConnections` ergänzen.

.. code-block:: bash
    :caption: Shell-Schritte für eine Release-Pipeline

    set -e
    vendor/bin/typo3 http-guard:config-check --fail-on-warning=expiredEndpoints --fail-on-warning=expiringEndpoints
    vendor/bin/typo3 http-guard:doctor
    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders --endpoint erp-orders

    if vendor/bin/typo3 http-guard:policy-check http://169.254.169.254/latest/meta-data/; then
        echo "The metadata address must be denied." >&2
        exit 1
    fi

:literal:`doctor` ist der einzige Schritt, der den Modus prüft: Der
Befehl endet nur im Modus :literal:`enforce` mit dem Exitcode 0.
:literal:`config-check` und :literal:`policy-check` liefern in den Modi
:literal:`observe` und :literal:`disabled`, in denen abgelehnte Anfragen
gesendet werden, dieselben Exitcodes. :literal:`doctor` beschreibt den
Prozess, der den Befehl ausführt. Eine Proxyvariable in der Umgebung der
Pipeline lässt den Schritt fehlschlagen; die Umgebung des Webservers
wird nicht untersucht.

In der Beobachtungsphase der Einführung endet :literal:`doctor` ebenfalls
mit dem Exitcode 2 (siehe :ref:`admin-setup-observe`). Die Schritte
schlagen deshalb fehl, bis die Policy auf :literal:`enforce` umgestellt
ist. Den Schritt :literal:`doctor` mit dieser Umstellung in die Pipeline
aufnehmen; siehe :ref:`admin-setup-enforce`.

:literal:`policy-check` bewertet die Anfrage als :literal:`GET`. Der
Befehl kann nicht belegen, dass eine andere Methode des Profils erlaubt
ist, und antwortet für ein Profil ohne :literal:`GET` mit
:literal:`endpoint_mismatch` und dem Exitcode 2, sodass der Schritt
fehlschlägt. Ein solches Profil stattdessen mit einer Anfrage auf dem
Staging-System prüfen. Ein Hostname ohne statischen Eintrag wird über
DNS aufgelöst, sofern nicht :literal:`--no-dns` angegeben ist; siehe
:ref:`operations-cli-policy-check`.

Die Prüfung der Metadatenadresse protokolliert bei jedem Deployment
:literal:`metadata_hard_deny`. Diese Läufe aus den Alarmen heraushalten; siehe
:ref:`admin-auditing-analysis`.

.. _developer-testing-staging:

End-to-End-Prüfung auf einem Staging-System
===========================================

Diagnosebefehle und Ersatz-Clients belegen nicht, dass der echte
Client-Pfad geschützt ist. Vor einem Release den eigenen Codepfad der
Anwendung auf einem Staging-System ausführen:

1.  Eine Anfrage an ein erlaubtes öffentliches Ziel auslösen und
    prüfen, ob die Funktion wie erwartet arbeitet.
2.  Über dieselbe Funktion eine Anfrage an ein verbotenes internes Ziel
    auslösen, zum Beispiel durch die Eingabe von
    :literal:`http://169.254.169.254/` an einer Stelle, an der die
    Anwendung eine URL annimmt. Die Anfrage muss fehlschlagen.
3.  Prüfen, ob das Entscheidungsereignis mit
    :literal:`"decision":"deny"` im Log erscheint; siehe
    :ref:`admin-auditing-routing`.
4.  Anhand der Zugriffslogs oder Zähler des Zielsystems, sofern
    vorhanden, prüfen, dass die abgelehnte Anfrage dort nicht angekommen
    ist.

.. _developer-testing-pitfalls:

Stolperfallen in Testumgebungen
===============================

Proxyvariablen
    Eine Prozessumgebung mit :literal:`HTTP_PROXY`,
    :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` oder :literal:`NO_PROXY`
    lässt jede geschützte Anfrage mit :literal:`proxy_unsupported`
    fehlschlagen. Der obige funktionale Test meldet dann diesen
    Ursachencode statt :literal:`address_forbidden`. Die Namen werden in
    beliebiger Groß- und Kleinschreibung erkannt. Die Tests ohne diese
    Variablen starten. Der folgende Befehl entfernt die groß- und die
    kleingeschriebene Form jedes Namens:

    .. code-block:: bash
        :caption: PHPUnit ohne Proxyvariablen starten

        env -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u NO_PROXY \
            -u http_proxy -u https_proxy -u all_proxy -u no_proxy \
            vendor/bin/phpunit

DNS
    Tests sollten nicht von einem DNS-Server abhängen. Für jeden
    Hostnamen eines Tests einen Eintrag in
    :literal:`resolver.staticHosts` anlegen.

Test-Doubles auf localhost
    Ein HTTP-Server auf :literal:`127.0.0.1` ist ein Loopback-Ziel. Er
    ist nur für einen gebundenen Client erreichbar, mit einem Profil, das
    :literal:`allowLoopback` setzt und in :literal:`allowedCidrs`
    einzelne Loopback-Adressen (/32 oder /128) aufführt; siehe
    :ref:`developer-howto-local`.

Abgeschwächte Testpolicys
    Eine Testpolicy im Modus :literal:`observe` oder
    :literal:`disabled` testet nicht, was die Produktion durchsetzt. Den
    Modus der Testinstanz bei :literal:`enforce` belassen.
