.. _faq:

==============
Häufige Fragen
==============

Kurze Antworten auf die Fragen, die zu HTTP Guard für TYPO3 am häufigsten
gestellt werden. Jede Antwort nennt das Kapitel mit den Einzelheiten.

.. contents:: Auf dieser Seite
    :local:

.. _faq-general:

Allgemeines
===========

.. _faq-what-is-http-guard:

Was ist HTTP Guard für TYPO3?
-----------------------------

HTTP Guard ist eine TYPO3-Extension (Extension-Schlüssel
:literal:`lf_http_guard`, Composer-Paket
:literal:`lufox/lf-http-guard`), die den HTTP-Client von TYPO3 vor
Server-Side Request Forgery (SSRF) schützt. Sie prüft die Anfragen, die
:php:`RequestFactory` über den Handler-Stack von TYPO3 sendet, bevor eine
Verbindung aufgebaut wird, und lehnt private Adressen, Loopback- und
Link-Local-Adressen, die Adressen von Cloud-Metadatendiensten und andere
Adressbereiche für besondere Zwecke ab. Mit Guzzle 7 wird eine Anfrage mit
eigener Option :literal:`handler` nicht geprüft; siehe
:ref:`security-coverage`. Die Schritte beschreibt :ref:`http-guard-how`.

.. _faq-ssrf:

Was ist SSRF?
-------------

Server-Side Request Forgery ist ein Angriff, bei dem jemand einen Server
dazu bringt, eine Anfrage an ein Ziel nach Wahl des Angreifers zu senden,
typischerweise an ein internes System oder an den Metadatendienst einer
Cloud-Plattform, der aus dem Internet nicht erreichbar ist. Jede
Funktion, die eine URL aus Benutzereingaben, einem Import oder externen
Daten abruft, ist ein möglicher Einstiegspunkt. Siehe :ref:`security` und
das :ref:`glossary`.

.. _faq-protect-ssrf:

Wie schütze ich TYPO3 vor SSRF?
-------------------------------

Drei Maßnahmen zusammen sichern ausgehende HTTP-Anfragen (Requests) von
TYPO3 ab. Jede erfasst, was die anderen nicht sehen:

1.  **Das Ziel der Anfrage prüfen.** Das übernimmt HTTP Guard für Anfragen
    über die :php:`RequestFactory` von TYPO3: Die Extension löst den
    Hostnamen auf, lehnt private Adressen, Loopback-, Link-Local- und
    Cloud-Metadatenadressen ab und verbindet sich nur mit den Adressen, die
    sie geprüft hat. Der Schutz ist nach der Installation aktiv; siehe
    :ref:`installation`.
2.  **Die Hostnamen begrenzen, wo die Ziele bekannt sind.** Dafür hat TYPO3
    die Einstellung :literal:`HTTP.allowed_hosts`, zum Beispiel für
    Webhooks; siehe :ref:`faq-outbound-allowlist`.
3.  **Ausgehende Verbindungen im Netzwerk filtern.** Nur eine Firewall oder
    ein Egress-Filter erfasst auch Code, der den HTTP-Client von TYPO3
    nicht verwendet, etwa direkte cURL-Aufrufe oder
    :php:`file_get_contents()` mit einer URL, und mit Guzzle 7 Anfragen mit
    eigener Option :literal:`handler`; siehe :ref:`security-coverage`.

HTTP Guard ist eine Alpha-Version zur Evaluierung. Die Extension zuerst auf
einem Staging-System testen; siehe :ref:`admin-setup`.

.. _faq-outbound-allowlist:

Hat TYPO3 eine Allowlist für ausgehende HTTP-Anfragen?
------------------------------------------------------

Ja, für einzelne Zwecke:
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['allowed_hosts']` nennt die
erlaubten Hostnamen je Kontext, zum Beispiel für Webhooks. Eigener Code
nennt seinen Kontext im vierten Argument von
:php:`RequestFactory::request()`. TYPO3 vergleicht nur den Hostnamen und
prüft nicht, auf welche IP-Adresse er auflöst. Siehe :ref:`die
TYPO3-Referenz dieser Einstellung
<t3coreapi:typo3confvars-http-allowed-hosts>`.

.. list-table:: Allowlist, HTTP Guard und Firewall im Vergleich
    :header-rows: 1
    :widths: 22 26 26 26

    * - Frage
      - :literal:`HTTP.allowed_hosts`
      - HTTP Guard
      - Firewall oder Egress-Filter
    * - Was wird geprüft?
      - Der Hostname in der URL, auch der eines Redirects
      - Die URL, jede aufgelöste IP-Adresse und Redirects
      - Meist IP-Adresse und Port der Verbindung
    * - Welche Anfragen?
      - Anfragen mit einem Kontext, der eine Liste hat
      - Anfragen über die :php:`RequestFactory` von TYPO3
      - Alle Verbindungen des Servers
    * - Was gilt ohne Konfiguration?
      - Jeder Host ist erlaubt.
      - Öffentliche Adressen sind erlaubt, interne Adressen abgelehnt.
      - Das hängt vom Netzwerk ab.

Ist HTTP Guard installiert, gelten beide Prüfungen. Ein Eintrag in
:literal:`HTTP.allowed_hosts` erlaubt keine interne Adresse; siehe
:ref:`faq-internal-system`.

.. _faq-block-internal:

Wie blockiere ich Anfragen von TYPO3 an interne IP-Adressen?
------------------------------------------------------------

HTTP Guard installieren und den Standardmodus :literal:`enforce`
beibehalten. Eine Anfrage über :php:`RequestFactory` an eine private
Adresse, eine Loopback-, Link-Local- oder Cloud-Metadatenadresse schlägt
dann mit dem Ursachencode :literal:`address_forbidden` fehl, auch wenn ein
öffentlicher Hostname auf eine solche Adresse auflöst. Dieser Befehl zeigt
die Entscheidung, ohne eine Anfrage zu senden:

.. code-block:: bash
    :caption: Eine interne Adresse gegen die Policy prüfen

    vendor/bin/typo3 http-guard:policy-check http://10.0.0.5/

Er gibt :literal:`"decision":"deny","reasonCode":"address_forbidden"` aus
und endet mit dem Exitcode 2. Anfragen, die den HTTP-Client von TYPO3 nicht
verwenden, und mit Guzzle 7 Anfragen mit eigener Option :literal:`handler`
brauchen einen Filter im Netzwerk; siehe :ref:`security-coverage`.

.. _faq-incoming:

Filtert HTTP Guard eingehende Anfragen wie eine Web Application Firewall?
-------------------------------------------------------------------------

Nein. HTTP Guard prüft Anfragen, die TYPO3 an andere Server sendet.
Anfragen, die Browser oder Bots an die Website senden, untersucht die
Extension nicht. Das übernehmen eine Web Application Firewall oder Regeln
des Webservers.

.. _faq-versions:

Welche TYPO3- und PHP-Versionen werden unterstützt?
---------------------------------------------------

TYPO3 13.4.12 oder ein späteres 13.4-Release sowie TYPO3 14.3.0 oder ein
späteres 14er-Release. Ohne Composer ist mindestens TYPO3 13.4.34 oder 14.3.6
nötig, weil ältere Pakete eine nicht unterstützte Guzzle-Version enthalten.
Versionen bis 0.1.4 benötigen TYPO3 13.4.36 oder 14.3.8. Außerdem benötigt HTTP
Guard PHP 8.2 oder neuer, die cURL-Extension von PHP und Guzzle 7 (ab 7.15.2)
oder Guzzle 8 (mit Composer ab 8.5.5, im TYPO3-Paket ab 8.2.0; siehe
:ref:`compatibility-guzzle`). TYPO3 selbst erlaubt Guzzle 8 erst ab 13.4.35 und
14.3.7; mit älteren Releases installiert Composer Guzzle 7. Die genauen
Bedingungen und die Kombinationen, die die Continuous Integration ausführt,
stehen unter :ref:`compatibility`.

.. _faq-production:

Ist HTTP Guard reif für den Produktivbetrieb?
---------------------------------------------

Version 0.2.0 ist eine Alpha-Version zur Evaluierung. Weder eine
unabhängige menschliche Sicherheitsprüfung noch ein Pilotbetrieb mit den
echten Endpunkten eines Betreibers ist abgeschlossen. Vor dem Einsatz im
Produktivbetrieb die Extension auf einem Staging-System bewerten; siehe
:ref:`security-alpha`.

.. _faq-firewall:

Ersetzt HTTP Guard eine Firewall?
---------------------------------

Nein. HTTP Guard kontrolliert den HTTP-Client von TYPO3 innerhalb des
PHP-Prozesses. Die Extension sieht keine Verbindungen, die diesen Client
umgehen, und kann Code, den ein Angreifer auf dem Server ausführt, nicht
eindämmen. Sie wird zusätzlich zu Egress-Filtern und Netzsegmentierung
eingesetzt; siehe :ref:`security-coverage`.

.. _faq-license:

Unter welcher Lizenz steht HTTP Guard?
--------------------------------------

Die Extension steht unter GPL-2.0-or-later. Der eingebettete
Sicherheitskern behält seine MIT-Lizenz. Welche Lizenz für welche Dateien
gilt, beschreibt :file:`LICENSES.md` im Repository; siehe :ref:`licenses`.

.. _faq-setup:

Installation und Konfiguration
==============================

.. _faq-install:

Wie installiere ich HTTP Guard?
-------------------------------

In einem Composer-Projekt
:literal:`composer require lufox/lf-http-guard:^0.3` ausführen, in einer
klassischen Installation :literal:`lf_http_guard` aus dem TYPO3 Extension
Repository installieren. Danach
:literal:`vendor/bin/typo3 extension:setup`, das die Tabelle der
:ref:`control-center` anlegt, :literal:`cache:flush` und
:literal:`http-guard:doctor` ausführen; eine klassische Installation startet
sie meist mit :literal:`php typo3/sysext/core/bin/typo3`. Siehe
:ref:`installation` und :ref:`installation-classic`.

.. _faq-renamed:

Was wurde aus nr_http_guard?
----------------------------

Es ist dieselbe Extension unter ihrem früheren Namen. Die Releases der Reihen
0.1 und 0.2 heißen :literal:`nr_http_guard`, ab Version 0.3.0 heißt die
Extension :literal:`lf_http_guard`. Eine Installation mit dem früheren Namen
erhält keine Version ab 0.3.0, bis das Projekt umsteigt; siehe
:ref:`rename-lufox`.

.. _faq-configure:

Muss ich etwas konfigurieren?
-----------------------------

Nein. Ohne Konfiguration arbeitet die Extension im Modus
:literal:`enforce`: Anfragen an öffentliche Ziele werden gesendet,
Anfragen an interne Ziele abgelehnt. Eine Konfiguration ist nötig für
interne Integrationen, für Verbindungen über FTP, SSH oder einen Socket, für
strengere Regeln oder einen anderen Modus und für das Logging; siehe
:ref:`configuration`.

.. _faq-internal-system:

Wie erlaube ich eine Anfrage an ein internes System?
----------------------------------------------------

In zwei Schritten: Eine Administratorin oder ein Administrator ergänzt
ein Endpunktprofil mit dem exakten Origin, den Methoden und dem Netz des
Ziels, und eine Entwicklerin oder ein Entwickler injiziert einen Client,
der an dieses Profil gebunden ist. Siehe :ref:`configuration-endpoints`
und :ref:`developer-first-integration`.

.. _faq-denied-with-profile:

Warum wird meine Anfrage trotz Profil weiterhin abgelehnt?
----------------------------------------------------------

Ein Profil wirkt nur über einen Client, der an dieses Profil gebunden ist.
Bestehende :php:`RequestFactory`-Aufrufe an dasselbe Ziel bleiben
abgelehnt. Den Aufruf durch einen gebundenen Client aus
:php:`EndpointClientFactoryInterface` ersetzen; siehe
:ref:`developer-howto-internal`.

.. _faq-global-allow:

Kann ich einen Hostnamen für alle Anfragen freigeben?
-----------------------------------------------------

Nein. Es gibt keine globale Allowlist. Öffentliche Ziele brauchen
keinen Eintrag, und interne Ziele sind nur über einen gebundenen Client
erreichbar. Die TYPO3-Einstellung :literal:`HTTP.allowed_hosts` ist für
HTTP Guard keine Freigabe; siehe :ref:`configuration`.

.. _faq-block-networks:

Wie sperre ich zusätzliche Netze?
---------------------------------

Die Netze in :literal:`deniedCidrs` eintragen. Sie sind dann für alle
Anfragen gesperrt, auch für Anfragen über gebundene Clients; siehe
:ref:`configuration-options`.

.. _faq-proxy:

Funktioniert HTTP Guard hinter einem HTTP-Proxy?
------------------------------------------------

Nein. HTTP Guard unterstützt keine Proxys. Eine Proxyvariable in
der Umgebung oder die TYPO3-Einstellung :literal:`HTTP.proxy` lässt
geschützte Anfragen mit :literal:`proxy_unsupported` fehlschlagen; siehe
:ref:`admin-pitfalls-network`.

.. _faq-localhost:

Warum wird eine Anfrage an localhost abgelehnt?
-----------------------------------------------

Loopback-Adressen sind interne Ziele. Eine Anfrage an
:literal:`127.0.0.1` braucht ein Endpunktprofil mit
:literal:`allowLoopback` und einen gebundenen Client. Der Name
:literal:`localhost` braucht zusätzlich einen Eintrag in
:literal:`resolver.staticHosts`, weil der Resolver des Guards
:file:`/etc/hosts` nicht liest. Siehe :ref:`developer-howto-local`.

.. _faq-scope:

Umfang
======

.. _faq-coverage:

Schützt HTTP Guard jede ausgehende Verbindung von TYPO3?
--------------------------------------------------------

Nein. Geschützt sind Anfragen über die :php:`RequestFactory` von TYPO3,
über Clients der :php:`GuzzleClientFactory` von TYPO3, über gebundene
Clients und über Public Fetch, außerdem Verbindungen, die Code für ein
:ref:`Verbindungsprofil <connections>` öffnet. Clients, die Code selbst
erzeugt, direkte cURL-Aufrufe, PHP-Stream-Funktionen und Bibliotheken mit
eigenem Transport sind nicht abgedeckt; siehe :ref:`security-coverage`.

.. _faq-other-protocols:

Deckt HTTP Guard FTP-, SFTP-, SSH-, E-Mail- oder Datenbankverbindungen ab?
--------------------------------------------------------------------------

FTP, FTPS, SFTP, SSH, TCP und TLS: nur Verbindungen, die Code mit den Clients
von HTTP Guard öffnet. Jede davon braucht ein Verbindungsprofil, und für SFTP
und SSH bringt das Projekt eine eigene SSH-Bibliothek mit; siehe
:ref:`connections`. FTP- oder SSH-Code, der seine Verbindung selbst öffnet, ist
nicht abgedeckt, E-Mail- und Datenbankverbindungen ebenso wenig. Wie sich die
Lücken schließen lassen, beschreibt :ref:`admin-pitfalls-coverage`. Versionen
bis 0.1.5 bewerten ausschließlich HTTP- und HTTPS-Anfragen.

.. _faq-backend-module:

Gibt es ein Backend-Modul oder ein Dashboard?
---------------------------------------------

Es gibt ein Backend-Modul. :guilabel:`System > HTTP Guard` zeigt
Administratoren, welche Anfragen gegen die Policy verstießen, welche Extension
sie gesendet hat und wohin sie gingen; siehe :ref:`control-center`. Es zeichnet
nichts auf, bis ein Administrator das einschaltet, und es ändert weder die
Policy noch eine Anfrage: Policys bleiben PHP-Konfiguration. Eine einzelne
Anfrage zeigen die Entscheidungsereignisse im Log; siehe :ref:`admin-auditing`.
Ein Widget für das TYPO3-Dashboard gibt es nicht. Versionen bis 0.2.0 enthalten
das Modul nicht.

.. _faq-guzzle:

Funktioniert HTTP Guard mit Guzzle 7 und Guzzle 8?
--------------------------------------------------

Ja, mit den Versionen, die :ref:`compatibility` nennt. Ein Unterschied
ist für die Abdeckung wichtig: Mit Guzzle 7 wird eine Anfrage, die eine
eigene Anfrageoption :literal:`handler` übergibt, ohne den Guard
gesendet; siehe :ref:`admin-pitfalls-coverage`.

.. _faq-operation:

Betrieb
=======

.. _faq-denial:

Was passiert, wenn eine Anfrage abgelehnt wird?
-----------------------------------------------

Der aufrufende Code erhält eine :php:`Lufox\HttpGuard\PolicyException`
mit einem stabilen Ursachencode. Für eine Anfrage wird außerdem ein
Entscheidungsereignis in das Log geschrieben, höchstens
:literal:`logging.denyRateLimitPerMinute` Ablehnungen je Minute und
PHP-Prozess. Einige Aufrufe werfen die Exception, bevor eine Anfrage oder eine
Verbindung existiert, und schreiben kein Ereignis, zum Beispiel
:php:`forEndpoint()` mit einem unbekannten Profil; siehe
:ref:`operations-events-missing`. Das Ziel wird geprüft, bevor eine Verbindung
aufgebaut wird. Einen verbotenen Redirect lehnt der Guard ab, wenn die
Redirect-Antwort eintrifft, eine Option :literal:`allow_redirects` oberhalb
von :literal:`redirects.max` schon, bevor die Anfrage gesendet wird. Die
dreizehn Ursachencodes stehen unter :ref:`operations-reasons`.

.. _faq-where-denials:

Wo sehe ich, welche Anfragen abgelehnt wurden?
----------------------------------------------

Im Log von TYPO3 unter der Komponente :literal:`Lufox.HttpGuard`.
Ablehnungen haben die Stufe :literal:`warning`. Eine eigene Logdatei
beschreibt :ref:`admin-auditing-routing`, die Felder beschreibt
:ref:`operations-events`. Sobald die Aufzeichnung eingeschaltet ist, zeigt auch
die :ref:`control-center` sie unter :guilabel:`Policy-Verstöße`, außer bei
Anfragen, die vor dem Ende des Starts von TYPO3 gesendet werden.

.. _faq-typo3-news:

Warum zeigen die Dashboard-Widgets mit TYPO3-Meldungen einen Fehler?
--------------------------------------------------------------------

Die Widgets :guilabel:`TYPO3 Meldungen` und
:guilabel:`TYPO3-Sicherheitsankündigungen` rufen eine Adresse bei typo3.org ab,
die mit einem Redirect zu news.typo3.com antwortet. Eine gewöhnliche Anfrage
folgt keinem Redirect zu einem anderen Host und endet deshalb im Modus
:literal:`enforce` mit :literal:`redirect_forbidden`. TYPO3 14.3 zeigt dann
"Fehler im Feed", TYPO3 13.4 "Beim Abrufen der Informationen für dieses Widget
ist ein Fehler aufgetreten". Den Widgets die endgültigen Adressen geben:

.. code-block:: php
    :caption: Configuration/Services.php des Site Packages

    <?php

    declare(strict_types=1);

    use Symfony\Component\DependencyInjection\ContainerBuilder;
    use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

    return static function (ContainerConfigurator $configurator, ContainerBuilder $container): void {
        $feeds = [
            'dashboard.widget.t3news' => 'https://news.typo3.com/rss',
            'dashboard.widget.t3securityAdvisories' => 'https://news.typo3.com/security/rss-security',
        ];
        foreach ($feeds as $widget => $url) {
            $container->getDefinition($widget)->setArgument('$options', ['feedUrl' => $url]);
        }
    };

Das Core-Update im Install Tool, das es nur in Installationen ohne Composer
gibt, scheitert aus demselben Grund. Das Release stattdessen von Hand von
`get.typo3.org <https://get.typo3.org/>`__ herunterladen.

.. _faq-observe:

Kann ich testen, ohne etwas zu blockieren?
------------------------------------------

Ja, mit :literal:`'mode' => 'observe'`. Die Extension bewertet dann Ziel und
Optionen jeder Anfrage, protokolliert, was sie ablehnen würde, und sendet die
Anfrage trotzdem. Einen Redirect, den der Durchsetzungsmodus ablehnen würde,
protokolliert sie ebenfalls, Versionen bis 0.1.5 jedoch nicht; siehe
:ref:`admin-setup-evaluate`. Zwei HTTP-Aufrufe und einige Operationen der
Clients für Verbindungsprofile schlagen in jedem Modus fehl; siehe
:ref:`configuration-mode` und :ref:`connections-operations-modes`. Dieser
Modus schützt nicht und muss zusammen mit der Extension ausgerollt werden,
weil der Standardmodus :literal:`enforce` ist; siehe :ref:`admin-setup`.

.. _faq-switch-off:

Wie schalte ich den Schutz ab?
------------------------------

:literal:`'mode' => 'disabled'` setzen oder die Extension deaktivieren.
Im Modus :literal:`disabled` werden Anfragen weder bewertet noch
protokolliert, und :literal:`http-guard:doctor` liefert den Exitcode 2.
Besser ist es, die Ursache einer Ablehnung zu beheben; siehe
:ref:`admin-incident`.

:literal:`disabled` hilft nicht gegen jedes :literal:`configuration_invalid`:
Eine ungültige Policy, eine fremde Klasse anstelle der Request-Factory oder ein
nicht aufrufbarer Handler stoppt TYPO3 in jedem Modus, auch das Backend und
:literal:`extension:deactivate`. Die Ursache beheben oder die Extension mit
:literal:`composer remove lufox/lf-http-guard` entfernen. In einer
klassischen Installation den Ordner :file:`typo3conf/ext/lf_http_guard/`
löschen und :literal:`php typo3/sysext/core/bin/typo3 cache:flush` ausführen:
Ohne diesen Befehl verwenden Webaufrufe die zwischengespeicherte Liste der
Extensions weiter und schlagen weiterhin fehl. Setzt eine andere aktive
Extension HTTP Guard voraus, vorher auch deren Ordner aus
:file:`typo3conf/ext/` verschieben. TYPO3 startet nicht, solange eine Extension
fehlt, die eine andere voraussetzt.

Eine Anfrage, die eine Extension vor dem Ende des Starts von TYPO3 sendet,
stoppt TYPO3 nur im Modus :literal:`enforce`. In den anderen Modi startet TYPO3
und sendet diese Anfrage ohne den Guard; siehe
:ref:`developer-troubleshooting-configuration-invalid`.

.. _faq-personal-data:

Protokolliert HTTP Guard URLs oder personenbezogene Daten?
----------------------------------------------------------

Ein Entscheidungsereignis enthält keinen Pfad, keinen Query-String, keine
Header, keinen Body und keine Zugangsdaten. Standardmäßig enthält es auch
keinen Hostnamen: Der Host wird nur dann als schlüsselabhängiger Hash
geschrieben, wenn ein Schlüssel konfiguriert ist, und nur mit
:literal:`hostMode` :literal:`plain` im Klartext. Siehe
:ref:`admin-auditing-retention`.

.. _faq-which-extension:

Wie finde ich heraus, welche Extension eine Anfrage gesendet hat?
-----------------------------------------------------------------

Die :ref:`control-center` zeigt es, sobald die Aufzeichnung eingeschaltet ist:
Ihre Liste :guilabel:`Extensions` nennt die Aufrufer.

Das Entscheidungsereignis nennt den Aufrufer nicht. Auch das Log von TYPO3
nennt ihn in der Produktion nicht: Sein Eintrag zu einer nicht abgefangenen
Ablehnung nennt nur die URL der Seite und eine Datei von HTTP Guard. Für die
Dauer der Suche TYPO3 den Aufrufstapel an die Ablehnungen anhängen lassen;
:ref:`admin-auditing-caller` zeigt die Einstellung und einen Befehl, der die
Aufrufer auflistet. Bei einem Befehl gibt die Option :literal:`-v` den
Aufrufstapel einer nicht abgefangenen Ablehnung aus. Stoppt die Ablehnung TYPO3
schon während des Starts, gibt ihn nur :literal:`cache:flush -v` aus. Für einen
Überblick über alle HTTP-Clients den Code durchsuchen; siehe
:ref:`admin-setup-inventory`.

.. _faq-performance:

Macht HTTP Guard Anfragen langsamer?
------------------------------------

Jede geschützte Anfrage wird zuerst bewertet; für einen Hostnamen führt
der Guard eine eigene DNS-Abfrage aus, deren Ergebnis je PHP-Prozess
höchstens fünf Sekunden lang behalten wird. Jede Anfrage verwendet eine
neue Verbindung; Verbindungen werden nicht wiederverwendet. Ein
Benchmark mit realen Lasten ist nicht veröffentlicht. Bei Integrationen,
die viele Anfragen an denselben Host senden, die Dauer messen. Siehe
:ref:`developer-troubleshooting-slow-requests`.

.. _faq-development:

Entwicklung
===========

.. _faq-existing-code:

Muss ich bestehenden Code ändern?
---------------------------------

Für öffentliche Ziele nicht. Bestehende :php:`RequestFactory`-Aufrufe
werden automatisch geschützt, und ein :php:`catch` für :php:`GuzzleException`
fängt auch eine Ablehnung ab. Code, der interne Systeme aufruft, muss einen
gebundenen Client verwenden; siehe :ref:`developer-existing-code`.

.. _faq-which-api:

Welche API verwende ich wofür?
------------------------------

:php:`RequestFactory` für feste öffentliche Ziele,
:php:`EndpointClientFactoryInterface` für ein konfiguriertes internes
System und :php:`PublicFetchClientInterface` für eine öffentliche URL,
die aus nicht vertrauenswürdiger Eingabe stammt. Siehe
:ref:`developer-which-api`.

.. _faq-catch-denial:

Wie fange ich eine Ablehnung ab?
--------------------------------

:php:`Lufox\HttpGuard\OutboundPolicyExceptionInterface` abfangen und
:php:`reasonCode()` auslesen. Die Exception ist auch eine Guzzle-Exception und
implementiert das PSR-18-Interface :php:`ClientExceptionInterface`; sie deshalb
vor diesen beiden abfangen. Siehe :ref:`developer-howto-denial`.

.. _faq-address-forbidden:

Was bedeutet „Outbound HTTP policy: address_forbidden“?
-------------------------------------------------------

Das Ziel löst auf eine Adresse auf, die gewöhnliche Anfragen nicht
erreichen dürfen, zum Beispiel eine private Adresse, eine Loopback-Adresse
oder eine Adresse aus einem Netz in :literal:`deniedCidrs`. Diese und
weitere Meldungen behandelt :ref:`developer-troubleshooting`.

.. _faq-test-integration:

Wie teste ich meine Integration?
--------------------------------

Mit Unit-Tests gegen das PSR-18-Interface, einem funktionalen TYPO3-Test
mit einer Testpolicy und :literal:`http-guard:policy-check` in der
Pipeline. Siehe :ref:`developer-testing`.
