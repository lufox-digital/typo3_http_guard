.. _operations-diagnostics:
.. _operations-cli:

===============
Befehlsreferenz
===============

HTTP Guard stellt fünf Diagnosebefehle für die TYPO3-Kommandozeile bereit:
:literal:`http-guard:doctor`, :literal:`http-guard:config-check`,
:literal:`http-guard:policy-check`, :literal:`http-guard:connection-check` und
:literal:`http-guard:legacy-report`. Jeder Befehl gibt eine Zeile JSON aus und
meldet sein Ergebnis über den Exitcode. Bei ungültigen Argumenten oder Optionen
antwortet stattdessen die Konsole mit einem Fehlertext und dem Exitcode 1.
Keiner der Befehle sendet eine HTTP-Anfrage an ein Ziel, öffnet eine Verbindung
zu einem Ziel oder ändert die Policy. Nur :literal:`policy-check` und
:literal:`connection-check` senden DNS-Abfragen. Die Felder
:literal:`"httpSent":false` und :literal:`"connectionOpened":false` sagen das
über den Befehl aus, nicht über spätere Anfragen einer Anwendung. Die
Beispielausgaben auf dieser Seite sind echte Ausgaben, zuletzt am 26. Dezember
2026 mit dem Code des Commits :literal:`a2c7cf3` verglichen; Versionsnummern
und Revisionen unterscheiden sich je Installation.

Ein sechster Befehl, :literal:`http-guard:statistics-prune`, gehört zur
:ref:`control-center`: Er löscht Zähler aus der Datenbank; siehe
:ref:`operations-cli-statistics-prune`. Was diese Seite über alle Befehle sagt,
gilt für die fünf Diagnosebefehle.

In einem Composer-Projekt werden die Befehle mit :file:`vendor/bin/typo3`
gestartet, in einer klassischen Installation in der Regel mit
:file:`typo3/sysext/core/bin/typo3`.

Die Befehle starten auch bei einer ungültigen Policy oder Registrierung, sogar
unter einem abgekürzten Namen wie :literal:`http-guard:doc`, und nennen dann
die Ursache; siehe :ref:`operations-invalid-configuration`. Bei einer nicht
unterstützten Laufzeitumgebung (Guzzle, cURL) oder einem konfigurierten Proxy
registriert sich die Extension, und :literal:`doctor` meldet die Ursache mit
Exitcode 3. Bei einer nicht unterstützten TYPO3-Version stoppt TYPO3 schon
früher, beim Laden der Extension; dann läuft kein Befehl.

.. contents:: Auf dieser Seite
    :local:

.. _operations-cli-exit-codes:

Exitcodes
=========

.. list-table:: Exitcodes der Diagnosebefehle
    :header-rows: 1
    :widths: 10 90

    * - Code
      - Bedeutung
    * - 0
      - Die Prüfung war erfolgreich, oder :literal:`policy-check` oder
        :literal:`connection-check` hat :literal:`allow` geliefert.
    * - 1
      - Aufruffehler: eine fehlende :literal:`<url>`, eine Option ohne
        ihren Wert, eine unbekannte Option oder ein überzähliges
        Argument. Die Konsole gibt einen Fehlertext statt JSON aus.
    * - 2
      - :literal:`policy-check`, :literal:`connection-check`: Die Anfrage
        oder Verbindung wird abgelehnt oder würde abgelehnt.
        :literal:`doctor`: Der Modus ist :literal:`observe` oder
        :literal:`disabled`.
    * - 3
      - Ungültige Konfiguration oder Registrierung, ein konfigurierter
        Proxy oder eine nicht unterstützte Laufzeitumgebung
        (:literal:`configuration_invalid`, :literal:`proxy_unsupported`,
        :literal:`transport_unsupported`). :literal:`doctor` im Modus
        :literal:`enforce`: auch eine HTTP-Einstellung von TYPO3, mit der jede
        Anfrage scheitert.
    * - 4
      - :literal:`policy-check`, :literal:`connection-check`: Der Hostname
        ließ sich nicht überprüfbar auflösen
        (:literal:`resolution_unverified`).
    * - 5
      - :literal:`config-check`, :literal:`doctor` mit
        :literal:`--fail-on-warning`: Die Prüfung war erfolgreich, es gibt aber
        eine Warnung.

.. _operations-warnings:

Warnungen: eine Policy vor dem Deployment prüfen
================================================

Bei einer gültigen Policy geben :literal:`config-check` und :literal:`doctor`
:literal:`warnings` aus. Jede davon ist eine Liste der betroffenen Einträge oder
:literal:`true` oder :literal:`false`. Endpunktprofile und
:ref:`Verbindungsprofile <connections-configuration>` haben getrennte Listen:

.. list-table:: Namen der Warnungen
    :header-rows: 1

    * - Name
      - Bedeutung
    * - :literal:`expiredEndpoints`, :literal:`expiredConnections`
      - Profile, deren :literal:`expiresAt` vorbei ist. Im Modus
        :literal:`enforce` werden alle Anfragen und Verbindungen ihrer Clients
        abgelehnt.
    * - :literal:`expiringEndpoints`, :literal:`expiringConnections`
      - Profile, die in den nächsten 30 Tagen ablaufen.
    * - :literal:`overdueEndpointReviews`, :literal:`overdueConnectionReviews`
      - Profile, deren :literal:`reviewAfter` vorbei ist. Sie bleiben gültig.
    * - :literal:`ineffectiveEndpoints`, :literal:`ineffectiveConnections`
      - Widersprüche in einem Profil, jeweils mit der Option und der Ursache.
        Das Profil kann nichts senden, weil seine Netze abgelehnt werden oder
        die Adresse seines Hosts nicht enthalten, oder es läuft vor der
        Warnung zu seinem Review ab. Ein Name, den nur DNS auflöst, wird nicht
        geprüft.
    * - :literal:`misplacedPolicies`
      - Stellen unter :php:`$GLOBALS['TYPO3_CONF_VARS']`, die HTTP Guard nicht
        liest, obwohl dort Optionen einer Policy unter dem Namen der Extension
        oder einem ähnlichen stehen.
    * - :literal:`refusedHttpSettings`
      - Nur bei :literal:`doctor`: HTTP-Einstellungen von TYPO3, mit denen im
        Modus :literal:`enforce` jede Anfrage scheitert, siehe
        :ref:`operations-http-settings`.
    * - :literal:`tlsVerificationPolicyNotRequired`
      - :literal:`tls.requireVerification` ist :literal:`false`, das ist der
        Standardwert.

Mit der Option :literal:`--fail-on-warning` enden beide Befehle mit Exitcode 5
statt 0, wenn es eine Warnung gibt. Der Name einer Warnung beschränkt die Option
auf diese, und die Option lässt sich wiederholen. Andere Exitcodes bleiben, wie
sie sind. Die Standardpolicy verursacht die Warnung
:literal:`tlsVerificationPolicyNotRequired`: Ohne Namen setzt die Option deshalb
voraus, dass :literal:`tls.requireVerification` auf :literal:`true` steht.

.. code-block:: bash
    :caption: Bei jeder Warnung anhalten oder nur bei ablaufenden Profilen

    vendor/bin/typo3 http-guard:config-check --fail-on-warning
    vendor/bin/typo3 http-guard:config-check \
        --fail-on-warning=expiredEndpoints --fail-on-warning=expiringEndpoints

.. _operations-invalid-configuration:

Die Ursache von configuration_invalid finden
============================================

Eine ungültige Policy oder Registrierung stoppt TYPO3 mit einer Exception. Ihre
Meldung nennt die Ursache und was erwartet wird. Sie steht im TYPO3-Log, und die
Befehle dieser Seite geben sie als :literal:`message` aus:

.. code-block:: text
    :caption: Meldung bei falschem Modus, in der Ausgabe ohne Zeilenumbrüche

    The policy of HTTP Guard is invalid: mode must be enforce, observe or
    disabled. The policy is in
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'], usually in
    config/system/additional.php.

Auf Deutsch: Die Policy von HTTP Guard ist ungültig: mode muss enforce, observe
oder disabled sein. Die Policy steht in
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']`, meist in
:file:`config/system/additional.php`.

Die Meldung nennt bis zu drei Fehler einer Policy. Alle Befehle außer
:literal:`legacy-report` geben zusätzlich :literal:`problems` aus, eine Liste
aller Fehler:

.. code-block:: json
    :caption: problems bei falschem Modus und zwei falschen Profilfeldern

    [
        "mode must be enforce, observe or disabled",
        "endpoints.erp-orders.allowedCidrs#2 must be /24 or narrower for IPv4 and /64 or narrower for IPv6",
        "endpoints.erp-orders.owner is missing and must be a text of 1 to 120 characters in UTF-8 without line breaks or other control characters"
    ]

Ist die Liste leer, ist die Policy gültig. Dann nennt :literal:`message`, was
sonst falsch ist, zum Beispiel einen Handler in :literal:`HTTP.handler`, der
nicht aufrufbar ist, die Klasse oder den Service einer anderen Extension an der
Stelle der Request-Factory von TYPO3 oder einen Service-Container, den TYPO3 aus
den Dateien von 0.2.0 oder früher gebaut hat; siehe :ref:`installation-update`.

:literal:`allowedCidrs#2` ist der zweite Eintrag im Feld
:literal:`allowedCidrs`. Auch statische Hosts, Profile mit ungültiger ID und
unbekannte Schlüssel, die nicht wie der Name einer Option aussehen, werden mit
ihrer Position genannt, weil sie einen Wert enthalten könnten. Außer den Namen
von Optionen, Profilen, Handlern, Klassen und Services wiederholen die Texte
nichts aus der Konfiguration.

Clients von Endpunktprofilen und von Public Fetch prüfen außerdem die
Reihenfolge ihrer Handler, wenn sie erzeugt werden. Zählt eine Meldung diese
Handler auf, steht einer davon an einer falschen Stelle, zum Beispiel weil eine
andere Extension den Service :php:`GuzzleClientFactory` von TYPO3 dekoriert und
am Ende einen Handler anfügt. Die Befehle erzeugen keinen Client und zeigen das
nicht.

.. _operations-cli-doctor:

http-guard:doctor
=================

Meldet, ob dieser Prozess geschützt ist: Versionen, Proxyeinstellungen,
HTTP-Einstellungen von TYPO3, Modus, Registrierung und Warnungen. Der Befehl
führt keine DNS-Abfrage aus. Die einzige Option ist
:literal:`--fail-on-warning`; siehe :ref:`operations-warnings`.

.. code-block:: bash
    :caption: Aufruf

    vendor/bin/typo3 http-guard:doctor [--fail-on-warning[=<warnung>]]

.. code-block:: json
    :caption: Ausgabe auf einem geschützten System, Exitcode 0

    {"eventVersion":1,"versions":{"php":"8.3.6","curl":"8.5.0","guzzlehttp/guzzle":"8.8.1","guzzlehttp/promises":"3.2.0","guzzlehttp/psr7":"3.7.0","typo3/cms-core":"14.3.14"},"proxy":{"processVariablesPresent":[],"serverHttpProxyPresent":false,"valuesRedacted":true},"coverage":{"coreRequestFactoryAfterRegistration":true,"incomingPsr15":false,"vaultAutomaticallyCovered":false,"rawGuzzleAutomaticallyCovered":false,"requestHandlerOverrideCovered":false,"proxySupported":false,"streamHandlerSupported":false,"earlyBootstrapCallsCovered":false},"statistics":{"enabled":false,"tableAvailable":true},"mode":"enforce","policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","registryValid":true,"warnings":{"overdueEndpointReviews":[],"overdueConnectionReviews":[],"tlsVerificationPolicyNotRequired":true,"expiredEndpoints":[],"expiredConnections":[],"expiringEndpoints":[],"expiringConnections":[],"ineffectiveEndpoints":[],"ineffectiveConnections":[],"misplacedPolicies":[],"refusedHttpSettings":[]},"protected":true,"reasonCode":null}

.. list-table:: Felder der doctor-Ausgabe
    :header-rows: 1
    :widths: 32 68

    * - Feld
      - Bedeutung
    * - :literal:`versions`
      - Installierte Versionen von PHP, libcurl, Guzzle, Promises, PSR-7
        und TYPO3-Core.
    * - :literal:`proxy.processVariablesPresent`
      - Namen der Proxyvariablen in der Prozessumgebung. Werte werden nie
        ausgegeben.
    * - :literal:`proxy.serverHttpProxyPresent`
      - Ob :php:`$_SERVER['HTTP_PROXY']` in diesem Prozess gesetzt ist.
    * - :literal:`coverage`
      - Feste Aussagen darüber, was die Extension abdeckt. Sie hängen
        nicht von der Installation ab.
    * - :literal:`statistics`
      - Ob die :ref:`control-center` aufzeichnet (:literal:`enabled`) und ob
        ihre Tabelle vollständig ist (:literal:`tableAvailable`). Der Exitcode
        hängt davon nicht ab.
    * - :literal:`mode`, :literal:`policyRevision`
      - Aktiver Modus und Revision der geladenen Policy.
    * - :literal:`registryValid`
      - Ob beide Guard-Middlewares und die Dekoration der RequestFactory
        konsistent registriert sind.
    * - :literal:`warnings`
      - Profile und Einstellungen, um die sich jemand kümmern sollte; siehe
        :ref:`operations-warnings`.
    * - :literal:`protected`
      - :literal:`true` nur im Modus :literal:`enforce` mit
        unterstützter Laufzeitumgebung, ohne Proxy und ohne eine
        HTTP-Einstellung, mit der jede Anfrage scheitert. Die Clients der
        Client-Factory von TYPO3 müssen außerdem die Handler des Guards
        enthalten, und TYPO3 muss seinen Service-Container aus den aktuellen
        Dateien gebaut haben; siehe :ref:`installation-update`.
    * - :literal:`reasonCode`
      - :literal:`null`, :literal:`proxy_unsupported`,
        :literal:`transport_unsupported`, :literal:`configuration_invalid` oder,
        bei einer abgelehnten HTTP-Einstellung, der Ursachencode der Anfragen:
        :literal:`option_forbidden` oder :literal:`redirect_forbidden`.
    * - :literal:`message`, :literal:`problems`
      - Nur, wenn etwas falsch ist: die Ursache in einem Satz und bei einer
        ungültigen Policy eine Liste aller Fehler; siehe
        :ref:`operations-invalid-configuration`.

.. list-table:: Ergebnisse von doctor
    :header-rows: 1
    :widths: 50 30 20

    * - Situation
      - Ausgabe
      - Exitcode
    * - :literal:`enforce`, unterstützte Laufzeitumgebung, kein Proxy
      - :literal:`"protected":true`
      - 0
    * - :literal:`observe` oder :literal:`disabled`
      - :literal:`"protected":false,"reasonCode":null`
      - 2
    * - Proxyvariable oder TYPO3-Einstellung :literal:`HTTP.proxy`
        vorhanden
      - :literal:`"protected":false,"reasonCode":"proxy_unsupported"`
      - 3
    * - Nicht unterstützte Laufzeitumgebung (cURL oder Guzzle)
      - :literal:`"protected":false,"reasonCode":"transport_unsupported"`
      - 3
    * - HTTP-Einstellung, mit der jede Anfrage scheitert, in :literal:`enforce`
      - :literal:`"protected":false`, der Ursachencode der Anfragen und
        :literal:`message`; siehe :ref:`operations-http-settings`
      - 3
    * - Ungültige Policy oder Registrierung
      - :literal:`"registryValid":false,"protected":false,"reasonCode":"configuration_invalid"`
        und :literal:`message`
      - 3
    * - Clients ohne die Handler des Guards oder ein Service-Container aus den
        Dateien von 0.2.0 oder früher
      - :literal:`"registryValid":true,"protected":false,"reasonCode":"configuration_invalid"`
        und :literal:`message`
      - 3

:literal:`doctor` beschreibt den Prozess, der den Befehl ausführt. Die
Umgebungsvariablen von PHP-FPM oder eines anderen Webserver-Prozesses
kann der Befehl nicht sehen.

.. _operations-http-settings:

Die HTTP-Einstellungen von TYPO3 prüfen
---------------------------------------

TYPO3 wendet die Einstellungen in :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']` auf
jede Anfrage an. Einige davon lehnt HTTP Guard oder Guzzle ab, zum Beispiel
:literal:`debug`, :literal:`stream`, einen Proxy, eine unbekannte Option oder
einen Wert von :literal:`allow_redirects.max` über :literal:`redirects.max` der
Policy. Die Liste steht unter :ref:`api-sdk-options`. Jede Anfrage, die eine
solche Einstellung nicht überschreibt, scheitert.

:literal:`doctor` lässt die Einstellungen dieselben Prüfungen durchlaufen wie
eine Anfrage, sendet aber nichts. Im Modus :literal:`enforce` endet der Befehl
mit Exitcode 3, wenn eine Einstellung abgelehnt wird. :literal:`reasonCode` ist
der Code, mit dem HTTP Guard die Anfragen ablehnt, und :literal:`message` nennt
die Einstellungen und was erwartet wird:

.. code-block:: text
    :caption: Meldung zur Einstellung debug, in der Ausgabe ohne Zeilenumbrüche

    No request can pass with these HTTP settings of TYPO3: HTTP.debug must be
    false. They are in $GLOBALS['TYPO3_CONF_VARS']['HTTP'], usually in
    config/system/settings.php or config/system/additional.php.

Lehnt Guzzle eine Einstellung vor HTTP Guard ab, scheitern die Anfragen
stattdessen mit einer Exception von Guzzle.

In den Modi :literal:`observe` und :literal:`disabled` hält HTTP Guard diese
Anfragen nicht auf. Dort nennt nur die Warnung :literal:`refusedHttpSettings`
die Einstellungen, damit sie korrigiert werden können, bevor der Modus zu
:literal:`enforce` wechselt. Ein Proxy führt in jedem Modus zu Exitcode 3,
ebenso eine Einstellung, mit der Guzzle gar keinen Client erzeugt, zum Beispiel
eine fehlerhafte :literal:`base_uri`.

Der Befehl liest Dateien wie die in :literal:`HTTP.verify` als Benutzer der
Kommandozeile. PHP-FPM kann andere Rechte haben. Nennt die Umgebung des Befehls
einen Proxy, werden die Einstellungen nicht geprüft, und
:literal:`refusedHttpSettings` ist :literal:`null`.

.. _operations-cli-config-check:

http-guard:config-check
=======================

Validiert die Policy und gibt Modus, Fundstelle und Revision, einen
Fingerabdruck des :ref:`Schlüssels für Hostnamen <configuration-logging>`, die
Anzahl der Endpunkt- und Verbindungsprofile und Warnungen aus. Die einzige
Option ist :literal:`--fail-on-warning`; siehe :ref:`operations-warnings`.

.. code-block:: bash
    :caption: Aufruf

    vendor/bin/typo3 http-guard:config-check [--fail-on-warning[=<warnung>]]

.. code-block:: json
    :caption: Ausgabe für die Standardpolicy, Exitcode 0

    {"schemaVersion":1,"mode":"enforce","policySource":"default","policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","hostKeyFingerprint":null,"endpointCount":0,"connectionCount":0,"warnings":{"overdueEndpointReviews":[],"overdueConnectionReviews":[],"tlsVerificationPolicyNotRequired":true,"expiredEndpoints":[],"expiredConnections":[],"expiringEndpoints":[],"expiringConnections":[],"ineffectiveEndpoints":[],"ineffectiveConnections":[],"misplacedPolicies":[]},"httpSent":false}

.. code-block:: json
    :caption: Ausgabe für eine Policy mit falschem Modus, Exitcode 3

    {"decision":"deny","reasonCode":"configuration_invalid","httpSent":false,"diagnosticOnly":true,"message":"The policy of HTTP Guard is invalid: mode must be enforce, observe or disabled. The policy is in $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'], usually in config/system/additional.php.","problems":["mode must be enforce, observe or disabled"]}

Den Weg zurück von einer ungültigen Policy beschreibt
:ref:`configuration-recovery`. Ein überfälliges Review eines Endpunktprofils
erscheint als :literal:`"overdueEndpointReviews":["erp-orders"]`, das eines
Verbindungsprofils unter :literal:`overdueConnectionReviews`. Der Exitcode
bleibt 0. Eine Pipeline, die anhalten soll, verwendet
:literal:`--fail-on-warning=overdueEndpointReviews`.

:literal:`policySource` ist :literal:`EXTCONF.nr_http_guard` oder, ohne Policy
an der richtigen Stelle, :literal:`default`. :literal:`hostKeyFingerprint` ist
ohne Schlüssel :literal:`null`. Der Exitcode 0 bestätigt eine gültige Policy.
Über den Modus oder den Transport sagt er nichts; dafür ist :literal:`doctor`
zuständig.

.. _operations-cli-policy-check:

http-guard:policy-check
=======================

Bewertet eine URL anhand der aktiven Policy als :literal:`GET`-Anfrage, ohne
eine Verbindung zum Ziel aufzubauen. Der Befehl prüft die URL-Syntax, das
Schema, das Endpunktprofil, die Namensauflösung und die Adressregeln, und er
wendet die Adressfamilie in :literal:`HTTP.force_ip_resolve` an.
Proxyeinstellungen, Anfrageoptionen wie :literal:`verify` und Redirects prüft
er nicht. Eine Anfrage an eine URL, die der Befehl mit :literal:`allow`
meldet, kann deshalb trotzdem mit :literal:`proxy_unsupported`,
:literal:`option_forbidden` oder :literal:`redirect_forbidden` abgelehnt
werden.

.. code-block:: bash
    :caption: Aufruf

    vendor/bin/typo3 http-guard:policy-check <url> [--endpoint=<profil-id>] [--no-dns]

.. list-table:: Argumente und Optionen
    :header-rows: 1
    :widths: 28 72

    * - Argument oder Option
      - Bedeutung
    * - :literal:`<url>`
      - Pflicht. Die absolute HTTP- oder HTTPS-URL, die bewertet wird.
        In der Shell in Anführungszeichen setzen.
    * - :literal:`--endpoint=<profil-id>`
      - Als gebundener Client dieses Profils bewerten. Ohne die Option
        wird die URL als gewöhnliche öffentliche Anfrage bewertet.
    * - :literal:`--no-dns`
      - DNS nicht abfragen. Für einen Hostnamen ohne Eintrag in
        :literal:`resolver.staticHosts` meldet der Befehl dann
        :literal:`resolution_unverified` und den Exitcode 4. IP-Literale
        und statische Hosts werden normal bewertet.

.. code-block:: bash
    :caption: Beispiele

    vendor/bin/typo3 http-guard:policy-check http://169.254.169.254/latest/meta-data/
    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders --endpoint erp-orders
    vendor/bin/typo3 http-guard:policy-check https://www.example.org --no-dns

.. code-block:: json
    :caption: Eine abgelehnte Metadatenadresse, Exitcode 2

    {"mode":"enforce","decision":"deny","reasonCode":"address_forbidden","profileId":null,"policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","httpSent":false,"diagnosticOnly":true}

.. code-block:: json
    :caption: Ein erlaubter gebundener Endpunkt, Exitcode 0

    {"mode":"enforce","decision":"allow","reasonCode":null,"profileId":"erp-orders","policyRevision":"f64f8a607ff681cc10869ca2d0bc2fafbb056006a20867d6f7e01573c7d77f37","httpSent":false,"diagnosticOnly":true}

.. code-block:: json
    :caption: Ein Hostname mit --no-dns und ohne statischen Eintrag, Exitcode 4

    {"mode":"enforce","decision":"unverifiable","reasonCode":"resolution_unverified","profileId":null,"policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","httpSent":false,"diagnosticOnly":true}

.. list-table:: Werte von decision
    :header-rows: 1
    :widths: 25 75

    * - Wert
      - Bedeutung
    * - :literal:`allow`
      - Die Policy erlaubt die Anfrage.
    * - :literal:`deny`
      - Die Policy lehnt die Anfrage ab. Ein unbekannter :literal:`--endpoint`
        ist in jedem Modus :literal:`deny`, weil kein Modus einen Client dafür
        erzeugt.
    * - :literal:`would_deny`
      - Modus :literal:`observe`: Die Anfrage würde im Modus
        :literal:`enforce` abgelehnt.
    * - :literal:`unverifiable`
      - Der Hostname ließ sich nicht überprüfbar auflösen; eine
        Entscheidung über seine Adressen ist deshalb nicht möglich.

Zu beachten:

*   Der Befehl bewertet nur :literal:`GET`. Ein Profil ohne
    :literal:`GET` ergibt :literal:`endpoint_mismatch`, obwohl andere
    Methoden erlaubt sind.
*   Ohne :literal:`--no-dns` werden Hostnamen mit echten DNS-Abfragen
    aufgelöst. Eine HTTP-Anfrage wird in keinem Fall gesendet.
*   Der Befehl bewertet auch im Modus :literal:`disabled` und meldet dann
    :literal:`"mode":"disabled"`. In diesem Modus werden echte Anfragen
    gar nicht bewertet.
*   Jeder Lauf, der die Bewertung erreicht, meldet wie eine echte
    Anfrage ein Entscheidungsereignis. Es ist unter denselben
    Bedingungen im Log sichtbar; siehe :ref:`operations-events`. Ein
    Lauf, der früher scheitert, meldet keines, zum Beispiel bei einer
    ungültigen URL, einem unbekannten oder abgelaufenen
    :literal:`--endpoint` oder :literal:`--no-dns` ohne statischen Eintrag.
*   Das Ergebnis dient nur der Diagnose. Es reserviert oder erlaubt nichts
    für eine spätere Anfrage.

.. _operations-cli-connection-check:

http-guard:connection-check
===========================

Listet die :ref:`Verbindungsprofile <connections>` der Policy auf oder bewertet
mit der ID eines Profils dieses Profil wie der daran gebundene Client, ohne eine
Verbindung zu öffnen. Eine Bewertung löst den Host auf. Sie prüft außerdem, ob
die installierten Versionen von PHP und libcurl das Profil durchsetzen können
und ob im Prozess keine Proxyvariable gesetzt ist.

.. code-block:: bash
    :caption: Aufruf

    vendor/bin/typo3 http-guard:connection-check [<profil-id>] [--no-dns]

.. code-block:: json
    :caption: Ausgabe für eine Policy ohne Verbindungsprofile, Exitcode 0

    {"mode":"enforce","policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","connectionCount":0,"connections":[],"connectionOpened":false,"diagnosticOnly":true}

.. code-block:: json
    :caption: Ein erlaubtes Verbindungsprofil, Exitcode 0

    {"mode":"enforce","decision":"allow","reasonCode":null,"profileId":"erp-files","policyRevision":"dbcc996c50c672f0d0a4f45a89ff3ce0fb1271212d52fe1eee8947b1cca1c983","target":"ftpes://files.erp.internal.example:21","client":"fileTransfer","transportSecurity":"tls","dataPorts":[1024,65535],"hostKeyFingerprints":[],"reviewOverdue":false,"expired":false,"connectionOpened":false,"diagnosticOnly":true}

:ref:`connections-operations-diagnostics` erklärt die Felder und die Exitcodes.

.. _operations-cli-legacy-report:

http-guard:legacy-report
========================

Zählt die Einträge der TYPO3-Einstellung :literal:`HTTP.allowed_hosts`
als Vorbereitung einer Migration. Der Befehl hat keine Argumente, erzeugt
keine Endpunktprofile und ändert die Policy nicht.

.. code-block:: bash
    :caption: Aufruf

    vendor/bin/typo3 http-guard:legacy-report

.. code-block:: json
    :caption: Ausgabe ohne bisherige Einträge, Exitcode 0

    {"automaticGrantsCreated":0,"sources":[{"location":"HTTP.allowed_hosts","semantics":"flat Vault legacy entries","entries":0},{"location":"HTTP.allowed_hosts[context]","semantics":"Core context lists","contexts":0,"entries":0}],"invalidEntries":0,"requiredEndpointFields":["origin","allowedCidrs","methods","purpose","owner"],"missingLegacyFields":["scheme","port","addressRanges","methods","purpose","owner"],"policyChanged":false,"httpSent":false,"reasonCode":null}

.. list-table:: Felder des Legacy-Berichts
    :header-rows: 1
    :widths: 32 68

    * - Feld
      - Bedeutung
    * - :literal:`sources`
      - Anzahl der flachen Hosteinträge und der Kontextlisten mit ihren
        Einträgen in :literal:`HTTP.allowed_hosts`.
    * - :literal:`invalidEntries`
      - Anzahl der Werte, die keine Host-Strings sind: jeder Eintrag der
        obersten Ebene, der weder ein String noch eine Liste ist, jedes
        Element einer Kontextliste, das kein String ist, und 1, wenn
        :literal:`HTTP.allowed_hosts` selbst kein Array ist. Die gültigen
        Hosts einer Liste mit ungültigen Elementen zählen weiterhin unter
        :literal:`sources`.
    * - :literal:`requiredEndpointFields`
      - Felder, die jedes Endpunktprofil benötigt.
    * - :literal:`missingLegacyFields`
      - Angaben, die eine Hostliste nicht enthält und die für jedes
        Profil entschieden werden müssen.
    * - :literal:`automaticGrantsCreated`, :literal:`policyChanged`
      - Immer :literal:`0` und :literal:`false`. Der Bericht erzeugt nie
        Freigaben.

Der Bericht nennt nur Zahlen, keine Hostnamen. Ausgehende Verbindungen
im Code von Extensions findet er nicht; die vollständige Bestandsaufnahme
beschreibt :ref:`admin-setup-inventory`.

.. _operations-cli-statistics-prune:

http-guard:statistics-prune
===========================

Löscht Zähler der :ref:`control-center`: ohne Option diejenigen, die älter als
:confval:`statisticsRetentionDays <control-center-statistics-retention-days>`
sind, mit :literal:`--all` alle. Der Befehl ändert die Datenbank und startet,
anders als die Diagnosebefehle, nicht mit einer ungültigen Policy. Wann er
auszuführen ist und welche Exitcodes er hat, beschreibt
:ref:`control-center-retention`.

.. code-block:: bash
    :caption: Aufruf

    vendor/bin/typo3 http-guard:statistics-prune [--days=<tage> | --all]

.. code-block:: json
    :caption: Ausgabe, Exitcode 0

    {"status":"ok","retentionDays":30,"removedCounters":0}
