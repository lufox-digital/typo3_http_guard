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
Beispielausgaben auf dieser Seite sind echte Ausgaben, zuletzt am 24. Dezember
2026 mit dem Code des Commits :literal:`e8ffb14` verglichen; Versionsnummern
und Revisionen unterscheiden sich je Installation.

In einem Composer-Projekt werden die Befehle mit :file:`vendor/bin/typo3`
gestartet, in einer klassischen Installation in der Regel mit
:file:`typo3/sysext/core/bin/typo3`.

Die Befehle laufen auch dann, wenn sich die Extension wegen einer
ungültigen Konfiguration nicht registrieren konnte; sie melden dann die
Ursache, statt beim Start fehlzuschlagen. Bei einer nicht unterstützten
Laufzeitumgebung (Guzzle, cURL) oder einem konfigurierten Proxy registriert
sich die Extension, und :literal:`doctor` meldet die Ursache mit
Exitcode 3. Bei einer nicht unterstützten TYPO3-Version stoppt TYPO3 schon
früher, beim Laden der Extension; dann läuft kein Befehl.

.. _operations-cli-exit-codes:

Exitcodes
=========

.. list-table:: Exitcodes aller Befehle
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
        :literal:`transport_unsupported`).
    * - 4
      - :literal:`policy-check`, :literal:`connection-check`: Der Hostname
        ließ sich nicht überprüfbar auflösen
        (:literal:`resolution_unverified`).

.. _operations-cli-doctor:

http-guard:doctor
=================

Meldet, ob dieser Prozess geschützt ist: Versionen, Proxyeinstellungen,
Modus, Registrierung und Warnungen. Der Befehl hat keine Argumente und
führt keine DNS-Abfrage aus.

.. code-block:: bash
    :caption: Aufruf

    vendor/bin/typo3 http-guard:doctor

.. code-block:: json
    :caption: Ausgabe auf einem geschützten System, Exitcode 0

    {"eventVersion":1,"versions":{"php":"8.3.6","curl":"8.5.0","guzzlehttp/guzzle":"8.8.1","guzzlehttp/promises":"3.2.0","guzzlehttp/psr7":"3.7.0","typo3/cms-core":"14.3.14"},"proxy":{"processVariablesPresent":[],"serverHttpProxyPresent":false,"valuesRedacted":true},"coverage":{"coreRequestFactoryAfterRegistration":true,"incomingPsr15":false,"vaultAutomaticallyCovered":false,"rawGuzzleAutomaticallyCovered":false,"requestHandlerOverrideCovered":false,"proxySupported":false,"streamHandlerSupported":false,"earlyBootstrapCallsCovered":false},"mode":"enforce","policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","registryValid":true,"warnings":{"overdueEndpointReviews":[],"overdueConnectionReviews":[],"tlsVerificationPolicyNotRequired":true},"protected":true,"reasonCode":null}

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
    * - :literal:`mode`, :literal:`policyRevision`
      - Aktiver Modus und Revision der geladenen Policy.
    * - :literal:`registryValid`
      - Ob beide Guard-Middlewares und die Dekoration der RequestFactory
        konsistent registriert sind.
    * - :literal:`warnings.overdueEndpointReviews`,
        :literal:`warnings.overdueConnectionReviews`
      - IDs der Endpunkt- und Verbindungsprofile, deren Datum in
        :literal:`reviewAfter` überschritten ist.
    * - :literal:`warnings.tlsVerificationPolicyNotRequired`
      - :literal:`true`, solange :literal:`tls.requireVerification`
        :literal:`false` ist.
    * - :literal:`protected`
      - :literal:`true` nur im Modus :literal:`enforce` mit
        unterstützter Laufzeitumgebung und ohne Proxy.
    * - :literal:`reasonCode`
      - :literal:`null`, :literal:`proxy_unsupported`,
        :literal:`transport_unsupported` oder
        :literal:`configuration_invalid`.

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
    * - Ungültige Policy oder Registrierung
      - :literal:`"registryValid":false,"protected":false,"reasonCode":"configuration_invalid"`
      - 3

:literal:`doctor` beschreibt den Prozess, der den Befehl ausführt. Die
Umgebungsvariablen von PHP-FPM oder eines anderen Webserver-Prozesses
kann der Befehl nicht sehen.

.. _operations-cli-config-check:

http-guard:config-check
=======================

Validiert die Policy und gibt Modus, Revision, die Anzahl der Endpunkt- und
Verbindungsprofile und Warnungen aus. Der Befehl hat keine Argumente.

.. code-block:: bash
    :caption: Aufruf

    vendor/bin/typo3 http-guard:config-check

.. code-block:: json
    :caption: Ausgabe für die Standardpolicy, Exitcode 0

    {"schemaVersion":1,"mode":"enforce","policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","endpointCount":0,"connectionCount":0,"warnings":{"overdueEndpointReviews":[],"overdueConnectionReviews":[],"tlsVerificationPolicyNotRequired":true},"httpSent":false}

.. code-block:: json
    :caption: Ausgabe für eine ungültige Policy, Exitcode 3

    {"decision":"deny","reasonCode":"configuration_invalid","httpSent":false,"diagnosticOnly":true}

Diese Ausgabe nennt den fehlerhaften Eintrag nicht; wie er sich finden lässt,
zeigt :ref:`configuration-recovery`. Ein überfälliges Review eines
Endpunktprofils erscheint als
:literal:`"overdueEndpointReviews":["erp-orders"]`, das eines
Verbindungsprofils unter :literal:`overdueConnectionReviews`. Der Exitcode
bleibt 0; eine Pipeline, die bei überfälligen Reviews anhalten soll, muss
deshalb das JSON auswerten. Der Exitcode 0 bestätigt eine gültige Policy. Über
den Modus oder den Transport sagt er nichts; dafür ist :literal:`doctor`
zuständig.

.. _operations-cli-policy-check:

http-guard:policy-check
=======================

Bewertet eine URL anhand der aktiven Policy als :literal:`GET`-Anfrage,
ohne eine Verbindung zum Ziel aufzubauen. Der Befehl prüft die
URL-Syntax, das Schema, das Endpunktprofil, die Namensauflösung und die
Adressregeln. Proxyeinstellungen, Anfrageoptionen wie :literal:`verify`
und Redirects prüft er nicht. Eine Anfrage an eine URL, die der Befehl
mit :literal:`allow` meldet, kann deshalb trotzdem mit
:literal:`proxy_unsupported`, :literal:`option_forbidden` oder
:literal:`redirect_forbidden` abgelehnt werden.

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

    {"decision":"deny","reasonCode":"resolution_unverified","httpSent":false,"diagnosticOnly":true}

.. list-table:: Werte von decision
    :header-rows: 1
    :widths: 25 75

    * - Wert
      - Bedeutung
    * - :literal:`allow`
      - Die Policy erlaubt die Anfrage.
    * - :literal:`deny`
      - Die Policy lehnt die Anfrage ab.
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
    ungültigen URL, einem unbekannten :literal:`--endpoint` oder
    :literal:`--no-dns` ohne statischen Eintrag.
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
