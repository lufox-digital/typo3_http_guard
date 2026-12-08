.. _faq:

==============
Häufige Fragen
==============

Kurze Antworten auf die Fragen, die zu HTTP Guard für TYPO3 am häufigsten
gestellt werden. Jede Antwort nennt das Kapitel mit den Einzelheiten.
Alle Antworten beschreiben die Version 0.1.4.

.. _faq-general:

Allgemeines
===========

.. _faq-what-is-http-guard:

Was ist HTTP Guard für TYPO3?
-----------------------------

HTTP Guard ist eine TYPO3-Extension (Extension-Schlüssel
:literal:`nr_http_guard`, Composer-Paket
:literal:`netresearch/nr-http-guard`), die den HTTP-Client von TYPO3 vor
Server-Side Request Forgery (SSRF) schützt. Sie prüft jede Anfrage, die
über :php:`RequestFactory` gesendet wird, bevor eine Verbindung aufgebaut
wird, und lehnt Ziele in privaten Netzen, Loopback- und
Link-Local-Netzen, Cloud-Metadatendiensten und anderen besonderen Netzen
ab. Siehe :ref:`http-guard-how`.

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

.. _faq-versions:

Welche TYPO3- und PHP-Versionen werden unterstützt?
---------------------------------------------------

Die Version 0.1.4 unterstützt TYPO3 13.4.36 oder ein späteres
13.4-Release sowie TYPO3 14.3.8 oder spätere 14er-Releases. Der noch
nicht veröffentlichte main-Branch senkt die Untergrenze auf TYPO3 13.4.12
und 14.3.0. Beide benötigen PHP 8.2 oder neuer, die cURL-Erweiterung von
PHP und Guzzle 7 (ab 7.15.2) oder Guzzle 8 (ab 8.2). Die genauen
Bedingungen und die Kombinationen, die die Continuous Integration
ausführt, stehen unter :ref:`compatibility`.

.. _faq-production:

Ist die Extension reif für die Produktion?
------------------------------------------

Die Version 0.1.4 ist eine Alpha-Version zur Evaluierung. Weder eine
unabhängige menschliche Sicherheitsprüfung noch ein Pilotbetrieb mit den
echten Endpunkten eines Betreibers werden behauptet. Vor einem
Produktionseinsatz ist sie auf einem Staging-System zu bewerten; siehe
:ref:`security-alpha`.

.. _faq-firewall:

Ersetzt sie eine Firewall?
--------------------------

Nein. HTTP Guard kontrolliert den HTTP-Client von TYPO3 innerhalb des
PHP-Prozesses. Die Extension sieht keine Verbindungen, die diesen Client
umgehen, und kann Code, den ein Angreifer auf dem Server ausführt, nicht
eindämmen. Sie wird zusätzlich zu Egress-Filtern und Netzsegmentierung
eingesetzt; siehe :ref:`security-coverage`.

.. _faq-license:

Unter welcher Lizenz steht sie?
-------------------------------

Die Extension steht unter GPL-2.0-or-later. Der eingebettete
Sicherheitskern behält seine MIT-Lizenz. Die Zuordnung beschreibt die
Datei :file:`LICENSES.md` im Repository; siehe :ref:`licenses`.

.. _faq-setup:

Installation und Konfiguration
==============================

.. _faq-install:

Wie installiere ich sie?
------------------------

In einem Composer-Projekt
:literal:`composer require netresearch/nr-http-guard:^0.1` ausführen, in
einer klassischen Installation :literal:`nr_http_guard` aus dem TYPO3
Extension Repository installieren. Danach die Caches neu aufbauen und
:literal:`vendor/bin/typo3 http-guard:doctor` ausführen, in einer
klassischen Installation meist
:literal:`php typo3/sysext/core/bin/typo3 http-guard:doctor`. Siehe
:ref:`installation` und :ref:`installation-classic`.

.. _faq-configure:

Muss ich etwas konfigurieren?
-----------------------------

Nein. Ohne Konfiguration arbeitet die Extension im Modus
:literal:`enforce`: Anfragen an öffentliche Ziele werden gesendet,
Anfragen an interne Ziele abgelehnt. Eine Konfiguration ist nur für
interne Integrationen, für zusätzliche Sperrregeln und für das Logging
nötig; siehe :ref:`configuration`.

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

Ein Profil wirkt nur über einen Client, der an es gebunden ist.
Bestehende :php:`RequestFactory`-Aufrufe an dasselbe Ziel bleiben
abgelehnt. Den Aufruf durch einen gebundenen Client aus
:php:`EndpointClientFactoryInterface` ersetzen; siehe
:ref:`developer-howto-internal`.

.. _faq-global-allow:

Kann ich einen Hostnamen für alle Anfragen freigeben?
-----------------------------------------------------

Nein. Es gibt keine globale Erlaubnisliste. Öffentliche Ziele brauchen
keinen Eintrag, und interne Ziele sind nur über einen gebundenen Client
erreichbar. Die TYPO3-Einstellung :literal:`HTTP.allowed_hosts` ist für
HTTP Guard keine Freigabe; siehe :ref:`configuration`.

.. _faq-block-networks:

Wie sperre ich zusätzliche Netze?
---------------------------------

Sie werden in :literal:`deniedCidrs` eingetragen. Diese Netze sind für
alle Anfragen gesperrt, auch für Anfragen über gebundene Clients; siehe
:ref:`configuration-options`.

.. _faq-proxy:

Funktioniert sie hinter einem HTTP-Proxy?
-----------------------------------------

Nein. Die Version 0.1.4 unterstützt keine Proxys. Eine Proxyvariable in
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

Schützt sie jede ausgehende Verbindung von TYPO3?
-------------------------------------------------

Nein. Geschützt sind Anfragen über die :php:`RequestFactory` von TYPO3,
über Clients der :php:`GuzzleClientFactory` von TYPO3, über gebundene
Clients und über Public Fetch. Clients, die Code selbst erzeugt, direkte
cURL-Aufrufe, PHP-Stream-Funktionen und Bibliotheken mit eigenem
Transport sind nicht abgedeckt; siehe :ref:`security-coverage`.

.. _faq-other-protocols:

Deckt sie FTP-, SFTP-, SSH-, E-Mail- oder Datenbankverbindungen ab?
-------------------------------------------------------------------

Nein. Die Version 0.1.4 bewertet ausschließlich HTTP- und
HTTPS-Anfragen. Die nicht abgedeckten Pfade stehen unter
:ref:`security-coverage`, das Schließen der Lücken unter
:ref:`admin-pitfalls-coverage`.

.. _faq-backend-module:

Gibt es ein Backend-Modul oder ein Dashboard?
---------------------------------------------

Nein. Die Version 0.1.4 hat kein Backend-Modul, kein Dashboard und keine
gespeicherten Statistiken. Policies sind PHP-Konfiguration, und
Auswertungen erfolgen anhand der Entscheidungsereignisse im Log; siehe
:ref:`admin-auditing`.

.. _faq-guzzle:

Funktioniert sie mit Guzzle 7 und Guzzle 8?
-------------------------------------------

Ja, innerhalb der Bereiche unter :ref:`compatibility`. Ein Unterschied
ist für die Abdeckung wichtig: Mit Guzzle 7 wird eine Anfrage, die eine
eigene Anfrageoption :literal:`handler` übergibt, ohne den Guard
gesendet; siehe :ref:`admin-pitfalls-coverage`.

.. _faq-operation:

Betrieb
=======

.. _faq-denial:

Was passiert, wenn eine Anfrage abgelehnt wird?
-----------------------------------------------

Der aufrufende Code erhält eine
:php:`Netresearch\HttpGuard\PolicyException` mit einem stabilen
Ursachencode. Für eine Anfrage wird außerdem ein Entscheidungsereignis in
das Log geschrieben, höchstens :literal:`logging.denyRateLimitPerMinute`
Ablehnungen je Minute und PHP-Prozess. Zwei Aufrufe werfen, bevor eine
Anfrage existiert, und schreiben kein Ereignis: :php:`forEndpoint()` mit
einem unbekannten Profil, im Modus :literal:`enforce` auch mit einem
abgelaufenen, und Public Fetch mit einer anderen Methode als
:literal:`GET` oder :literal:`HEAD`; siehe
:ref:`operations-events-missing`. Das Ziel wird geprüft, bevor eine
Verbindung aufgebaut wird. Ein verbotener Redirect wird verweigert, wenn
seine Antwort eintrifft, eine Option :literal:`allow_redirects` oberhalb
von :literal:`redirects.max`, bevor die Anfrage gesendet wird. Die
dreizehn Ursachencodes stehen unter :ref:`operations-reasons`.

.. _faq-where-denials:

Wo sehe ich, welche Anfragen abgelehnt wurden?
----------------------------------------------

Im Log von TYPO3 unter der Komponente :literal:`Netresearch.HttpGuard`.
Ablehnungen haben die Stufe :literal:`warning`. Eine eigene Logdatei
beschreibt :ref:`admin-auditing-routing`, die Felder beschreibt
:ref:`operations-events`.

.. _faq-observe:

Kann ich testen, ohne etwas zu blockieren?
------------------------------------------

Ja, mit :literal:`'mode' => 'observe'`. Die Extension bewertet dann Ziel
und Optionen jeder Anfrage, protokolliert, was sie ablehnen würde, und
sendet die Anfrage trotzdem. Zwei Aufrufe schlagen in jedem Modus fehl;
siehe :ref:`admin-setup-observe`. Redirects, die der Durchsetzungsmodus
verweigern würde, zeigt sie nicht; siehe :ref:`admin-setup-evaluate`.
Dieser Modus schützt nicht und muss zusammen mit der Extension
ausgerollt werden, weil der Standard :literal:`enforce` ist; siehe
:ref:`admin-setup`.

.. _faq-switch-off:

Wie schalte ich den Schutz ab?
------------------------------

:literal:`'mode' => 'disabled'` setzen oder die Extension deaktivieren.
Im Modus :literal:`disabled` werden Anfragen weder bewertet noch
protokolliert, und :literal:`http-guard:doctor` liefert den Exitcode 2.
Vorzuziehen ist, die Ursache einer Ablehnung zu beheben; siehe
:ref:`admin-incident`.

.. _faq-personal-data:

Protokolliert sie URLs oder personenbezogene Daten?
---------------------------------------------------

Ein Entscheidungsereignis enthält keinen Pfad, keinen Query-String, keine
Header, keinen Body und keine Zugangsdaten. Standardmäßig enthält es auch
keinen Hostnamen: Der Host wird nur dann als schlüsselabhängiger Hash
geschrieben, wenn ein Schlüssel konfiguriert ist, und nur mit
:literal:`hostMode` :literal:`plain` im Klartext. Siehe
:ref:`admin-auditing-retention`.

.. _faq-which-extension:

Wie finde ich heraus, welche Extension eine Anfrage gesendet hat?
-----------------------------------------------------------------

Das Entscheidungsereignis nennt den Aufrufer nicht. Bei einer abgelehnten
Anfrage zeigt der Stacktrace der Exception im Fehlerlog der Anwendung den
aufrufenden Code. Für einen Überblick den Code nach HTTP-Clients
durchsuchen; siehe :ref:`admin-setup-inventory`.

.. _faq-performance:

Macht sie Anfragen langsamer?
-----------------------------

Jede geschützte Anfrage wird zuerst bewertet; für einen Hostnamen führt
der Guard eine eigene DNS-Abfrage aus, deren Ergebnis je PHP-Prozess
höchstens fünf Sekunden lang behalten wird. Jede Anfrage verwendet eine
neue Verbindung; Verbindungen werden nicht wiederverwendet. Für die
Version 0.1.4 gibt es keinen Benchmark mit realen Lasten. Integrationen,
die viele Anfragen an denselben Host senden, sind zu messen. Siehe
:ref:`developer-troubleshooting-slow-requests`.

.. _faq-development:

Entwicklung
===========

.. _faq-existing-code:

Muss ich bestehenden Code ändern?
---------------------------------

Für öffentliche Ziele nicht. Bestehende :php:`RequestFactory`-Aufrufe
werden automatisch geschützt. Code, der interne Systeme aufruft, muss
einen gebundenen Client verwenden, und Code muss die Policy-Exception
behandeln; siehe :ref:`developer-existing-code`.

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

:php:`Netresearch\HttpGuard\OutboundPolicyExceptionInterface` fangen und
:php:`reasonCode()` lesen. Die Exception implementiert das
PSR-18-Interface :php:`ClientExceptionInterface`, ist aber keine
Guzzle-Exception. Siehe :ref:`developer-howto-denial`.

.. _faq-address-forbidden:

Was bedeutet „Outbound HTTP policy: address_forbidden“?
-------------------------------------------------------

Das Ziel löst auf eine Adresse auf, die gewöhnliche Anfragen nicht
erreichen dürfen, zum Beispiel eine private Adresse oder eine
Loopback-Adresse, oder auf ein Netz in :literal:`deniedCidrs`. Diese und
weitere Meldungen behandelt :ref:`developer-troubleshooting`.

.. _faq-test-integration:

Wie teste ich meine Integration?
--------------------------------

Mit Unit-Tests gegen das PSR-18-Interface, einem funktionalen TYPO3-Test
mit einer Testpolicy und :literal:`http-guard:policy-check` in der
Pipeline. Siehe :ref:`developer-testing`.
