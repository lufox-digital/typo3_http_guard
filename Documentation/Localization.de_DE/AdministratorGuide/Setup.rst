.. _admin-setup:

========================================================
Einrichtung: von der Installation zum Durchsetzungsmodus
========================================================

Dieses Kapitel beschreibt eine stufenweise Einführung von HTTP Guard:
ausgehende Verbindungen erfassen, beobachten, die Entscheidungen
auswerten, interne Endpunkte über Profile freigeben und schließlich
durchsetzen. Kleine Installationen ohne interne Integrationen können die
Beobachtungsphase überspringen und auf einem Staging-System direkt im
Modus :literal:`enforce` beginnen.

.. important::
    Die Extension setzt die Policy durch, sobald sie aktiv ist. Eine fehlende
    Konfiguration bedeutet :literal:`enforce`, nicht :literal:`observe`.
    Eine Beobachtungsphase benötigt deshalb eine Policy mit
    :literal:`'mode' => 'observe'`, die **zusammen mit** der Extension
    ausgerollt wird.

.. list-table:: Die Einführung im Überblick
    :header-rows: 1
    :widths: 10 32 58

    * - Schritt
      - Tätigkeit
      - Ergebnis
    * - 1
      - :ref:`Bestand aufnehmen <admin-setup-inventory>`
      - Liste der ausgehenden Verbindungen und ihrer Verantwortlichen.
    * - 2
      - :ref:`Im Beobachtungsmodus installieren <admin-setup-observe>`
      - Entscheidungen werden protokolliert. Eine abgelehnte Anfrage
        wird trotzdem gesendet, bis auf zwei Aufrufe, die in jedem Modus
        fehlschlagen.
    * - 3
      - :ref:`Entscheidungen auswerten <admin-setup-evaluate>`
      - Liste der Ziele und Optionen, die der Durchsetzungsmodus ablehnen
        würde.
    * - 4
      - :ref:`Endpunktprofile anlegen <admin-setup-profiles>`
      - Interne Integrationen verwenden gebundene Clients.
    * - 5
      - :ref:`Auf enforce umstellen <admin-setup-enforce>`
      - :literal:`http-guard:doctor` meldet :literal:`"protected":true`.
    * - 6
      - :ref:`Betreiben <admin-setup-after>`
      - Überwachung, Reviews und Updates sind geregelt.

.. _admin-setup-inventory:

Schritt 1: Ausgehende Verbindungen erfassen
===========================================

HTTP Guard kann die ausgehenden Verbindungen einer Installation nicht
vorab auflisten. Die Bestandsaufnahme stützt sich deshalb auf drei
Quellen.

**Bisherige Hostlisten.** Der folgende Befehl zählt die Einträge der
TYPO3-Einstellung :literal:`HTTP.allowed_hosts`. Er gibt nur Zahlen aus,
keine Hostnamen, und erzeugt keine Freigaben:

.. code-block:: bash
    :caption: Vorhandene Einträge in allowed_hosts zählen

    vendor/bin/typo3 http-guard:legacy-report

**Quellcode.** Die projekteigenen Extensions nach HTTP-Clients
durchsuchen:

.. code-block:: bash
    :caption: HTTP-Clients im Projektcode finden; Verzeichnis anpassen

    grep -rnE --include='*.php' \
        -e 'RequestFactory|GeneralUtility::getUrl|GuzzleClientFactory|ClientInterface' \
        -e 'GuzzleHttp.Client|curl_init|curl_multi_init|fsockopen|stream_socket_client|SoapClient' \
        packages/

Treffer für :php:`RequestFactory`, :php:`GeneralUtility::getUrl()` und
die :php:`GuzzleClientFactory` von TYPO3 sind geschützte Pfade. Das gilt
auch für einen Client, den der Container als
:php:`GuzzleHttp\ClientInterface` oder
:php:`Psr\Http\Client\ClientInterface` injiziert, sofern die
Service-Konfiguration des Projekts diesen Interfaces keinen anderen
Client zuweist. Ein mit :php:`new \GuzzleHttp\Client()` erzeugter
Client, cURL-Funktionen, Sockets und :php:`SoapClient` sind
Verbindungen, die HTTP Guard **nicht** erfasst.

PHP-Stream-Funktionen öffnen ebenfalls HTTP-URLs und werden auch nicht
erfasst. Eine zweite Suche listet die gebräuchlichen auf:

.. code-block:: bash
    :caption: PHP-Stream-Funktionen im Projektcode finden; Verzeichnis anpassen

    grep -rnE --include='*.php' \
        -e '(^|[^A-Za-z0-9_>:$])(file_get_contents|fopen|readfile|file|copy)[[:space:]]*\(' \
        -e '(^|[^A-Za-z0-9_>:$])(get_headers|getimagesize|simplexml_load_file)[[:space:]]*\(' \
        packages/

Ein Treffer ist nur dort von Bedeutung, wo das Argument eine URL sein
kann. Das Muster nennt gebräuchliche Funktionen, nicht alle: Mit der
PHP-Einstellung :literal:`allow_url_fopen`, die standardmäßig
eingeschaltet ist, können viele weitere Dateifunktionen eine URL öffnen.

**Wissen der Teams.** Nach Scheduler-Tasks, Importen, Webhooks sowie
Anbindungen für Zahlung, Suche, E-Mail und Single Sign-on fragen. Für
jede Verbindung den Ziel-Origin, den Zweck, die verantwortliche Stelle
und die Einordnung als öffentliches oder internes Ziel festhalten.

.. _admin-setup-observe:

Schritt 2: Im Beobachtungsmodus installieren
============================================

Die Extension zusammen mit dieser Policy auf ein Staging-System
ausrollen, das der Produktion entspricht:

.. code-block:: php
    :caption: config/system/additional.php während der Beobachtungsphase

    <?php

    declare(strict_types=1);

    // Beobachtungsphase: bewerten und protokollieren, abgelehnte Anfragen trotzdem senden, nicht binden.
    // Zusammen mit der Extension ausrollen, wenn der Start nicht im Modus enforce erfolgen soll.
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
        'schemaVersion' => 1,
        'mode' => 'observe',
        'logging' => [
            // Während der Bestandsaufnahme jede Entscheidung "allow" protokollieren; danach wieder senken.
            'allowedSampleRate' => 1,
            // Hosts mit einem Schlüssel aus der Prozessumgebung pseudonymisieren.
            'hostMode' => 'hash',
            'hostHmacKeyEnv' => 'HTTP_GUARD_LOG_HMAC_KEY',
        ],
    ];

Die Ereignisse in eine eigene Logdatei leiten, damit auch Entscheidungen
mit :literal:`allow` erhalten bleiben. Die Standardkonfiguration von TYPO3
schreibt nur Warnungen:

.. code-block:: php
    :caption: config/system/additional.php: Log-Routing für Entscheidungsereignisse

    <?php

    declare(strict_types=1);

    // Alle Entscheidungsereignisse von HTTP Guard nach typo3_http_guard_<hash>.log im Logverzeichnis
    // von TYPO3 schreiben: var/log/ im Composer-Projekt, typo3temp/var/log/ in klassischen Installationen.
    // INFO erfasst auch die Stichprobe der "allow"-Ereignisse; Ablehnungen haben die Stufe WARNING.
    // Diese Komponentenkonfiguration ersetzt für diesen Kanal die globalen Writer.
    // Die Klassennamen sind voll qualifiziert, damit sich die Zeilen an eine Datei mit eigenen use-Zeilen anfügen lassen.
    $GLOBALS['TYPO3_CONF_VARS']['LOG']['Netresearch']['HttpGuard']['writerConfiguration'] = [
        \Psr\Log\LogLevel::INFO => [
            \TYPO3\CMS\Core\Log\Writer\FileWriter::class => ['logFileInfix' => 'http_guard'],
        ],
    ];

Beide Beispiele gehören in dieselbe Datei. :literal:`<?php` und
:php:`declare(strict_types=1);` nur einmal am Anfang behalten und das
zweite Beispiel ohne diese Zeilen anfügen; siehe :ref:`configuration`.

Die Pfade dieser Anleitung sind die eines Composer-Projekts. Eine
klassische Installation liest :file:`typo3conf/system/additional.php`
statt :file:`config/system/additional.php`, schreibt ihre Logdateien
nach :file:`typo3temp/var/log/` statt nach :file:`var/log/` und startet
die Befehle meist mit :literal:`php typo3/sysext/core/bin/typo3` statt
mit :literal:`vendor/bin/typo3`; siehe :ref:`installation-classic`. In
den Befehlen der folgenden Schritte diese Pfade verwenden.

Den HMAC-Schlüssel für Hostnamen als Umgebungsvariable der PHP-Prozesse
bereitstellen, zum Beispiel :literal:`HTTP_GUARD_LOG_HMAC_KEY`, mit einem
Zufallswert von mindestens 32 Byte aus der Secret-Verwaltung der
Plattform. HTTP Guard liest den Schlüssel nur aus der Umgebung des
PHP-Prozesses selbst:

*   **PHP-FPM.** PHP-FPM entfernt die Variablen seines Dienstes aus den
    Prozessen eines Pools, wenn der Pool sie nicht weitergibt;
    :literal:`clear_env = yes` ist die Voreinstellung. Die Zeile
    :literal:`env[HTTP_GUARD_LOG_HMAC_KEY] = $HTTP_GUARD_LOG_HMAC_KEY`
    in die Poolkonfiguration aufnehmen. Sie übernimmt die Variable aus
    der Umgebung des PHP-FPM-Dienstes, zum Beispiel aus der systemd-Unit
    oder dem Container. :literal:`clear_env = no` funktioniert ebenfalls,
    gibt aber jede Variable des Dienstes an den Pool weiter, auch
    Proxyvariablen. Danach PHP-FPM neu starten.
*   **Webserver.** Werte, die der Webserver mit jeder Anfrage übergibt,
    etwa :literal:`fastcgi_param` in nginx oder :literal:`SetEnv` in
    Apache, werden nicht gelesen. Ebenso wenig werden Werte gelesen, die
    ein :file:`.env`-Loader nur in :php:`$_ENV` oder :php:`$_SERVER`
    schreibt.
*   **Kommandozeile.** Die Befehle und der Scheduler lesen den Schlüssel
    aus der Umgebung der Shell, des Cronjobs oder der systemd-Unit, die
    sie startet.

Danach die Caches neu aufbauen und den Zustand prüfen:

.. code-block:: bash
    :caption: Beobachtungsaufbau prüfen

    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

:literal:`doctor` meldet in dieser Phase :literal:`"mode":"observe"`,
:literal:`"protected":false` und den Exitcode 2. Das ist richtig: Der
Beobachtungsmodus schützt nicht.

Keiner der Befehle zeigt, ob die PHP-FPM-Prozesse den HMAC-Schlüssel
lesen können. Eine ausgehende Anfrage über die Website oder das Backend
auslösen und prüfen, dass ihr Ereignis in der Logdatei ein Feld
:literal:`host` enthält.

.. warning::
    Im Modus :literal:`observe` wird eine abgelehnte Anfrage trotzdem
    gesendet, Verbindungen werden nicht an geprüfte Adressen gebunden,
    und Einträge in :literal:`resolver.staticHosts` werden für die
    Verbindung nicht verwendet. Die Beobachtungsphase nicht länger als
    nötig betreiben und nie als geschützten Zustand behandeln.

Zwei Aufrufe schlagen in jedem Modus fehl, auch in :literal:`observe`
und :literal:`disabled`, und schreiben kein Entscheidungsereignis:
:php:`forEndpoint()` mit einer Profil-ID, die die aktive Policy nicht
enthält, wirft :literal:`grant_invalid`, und Public Fetch mit einer
anderen Methode als :literal:`GET` oder :literal:`HEAD` wirft
:literal:`option_forbidden`. Ein Profil spätestens zusammen mit dem Code
ausrollen, der einen Client daran bindet, und es erst nach diesem Code
entfernen.

.. _admin-setup-evaluate:

Schritt 3: Entscheidungen auswerten
===================================

Das System benutzen: Scheduler-Tasks und Importe ausführen, Formulare
absenden, Backend-Funktionen aufrufen, die Daten anderer Systeme abrufen.
Danach die Ereignisse nach Entscheidung, Ursachencode und Profil
zusammenfassen:

.. code-block:: bash
    :caption: Zusammenfassung aller Entscheidungen im Beobachtungslog

    sed -n 's/^.*Outbound HTTP policy decision - //p' var/log/typo3_http_guard_*.log \
        | jq -r '[.decision, (.reasonCode // "-"), (.profileId // "-")] | @tsv' \
        | sort | uniq -c | sort -rn

.. code-block:: text
    :caption: Beispielergebnis

          5 would_deny address_forbidden -
          4 allow - -
          1 unverifiable resolution_unverified -

Jede Zeile, die nicht :literal:`allow` lautet, erfordert vor der
Umstellung auf enforce eine Maßnahme:

.. list-table:: Umgang mit beobachteten Entscheidungen
    :header-rows: 1
    :widths: 32 68

    * - Beobachtung
      - Maßnahme
    * - :literal:`would_deny address_forbidden`
      - Eine Anfrage an eine interne Adresse. Ist die Integration
        berechtigt, in Schritt 4 ein Profil anlegen. Kennt niemand die
        Verbindung, ist sie zu untersuchen: Dafür gibt es die Extension.
    * - :literal:`would_deny invalid_target` oder
        :literal:`scheme_forbidden`
      - Der aufrufende Code erzeugt eine URL, die der Durchsetzungsmodus
        ablehnt. Den Code korrigieren. Ein RequestFactory-Aufruf
        protokolliert dieses Ereignis im Modus :literal:`observe` meist
        zweimal. Bei einer URL, die beim Parsen repariert wird, zum Beispiel mit
        einem Backslash oder einem Leerzeichen, ist das zweite Ereignis
        die Entscheidung für die reparierte URL, etwa
        :literal:`would_deny address_forbidden` für eine interne Adresse;
        siehe :ref:`operations-events-decisions`.
    * - :literal:`unverifiable resolution_unverified`
      - Der Resolver des Guards konnte den Namen nicht auflösen. DNS
        prüfen oder einen statischen Hosteintrag ergänzen; siehe
        :ref:`admin-pitfalls`.
    * - :literal:`unverifiable` mit :literal:`option_forbidden` oder
        :literal:`proxy_unsupported`
      - Die Anfrage verwendet Optionen oder einen Proxy, die der
        kontrollierte Transport nicht unterstützt. Im Durchsetzungsmodus
        schlägt sie fehl.
    * - :literal:`would_deny redirect_forbidden`
      - Das Ziel hat mit einem Redirect geantwortet, den der
        Durchsetzungsmodus ablehnt, und die Anfrage ist ihm gefolgt.
        Eine gewöhnliche RequestFactory-Anfrage muss bei demselben Schema,
        Host und Port bleiben: Auch ein Redirect von :literal:`http://` auf
        :literal:`https://` oder auf einen :literal:`www.`-Host wird
        abgelehnt. Die URL im aufrufenden Code oder in dessen
        Konfiguration auf die endgültige Adresse korrigieren. Versionen
        bis 0.1.5 melden dieses Ereignis nicht.
    * - :literal:`unverifiable redirect_forbidden`
      - Die Anfrage lässt mehr Redirects zu, als
        :literal:`redirects.max` erlaubt. Mit einem Wert von 1 bis 4
        erzeugt jede RequestFactory-Anfrage, die den TYPO3-Standard von
        fünf Redirects behält, im Beobachtungsmodus dieses Ereignis. Im
        Durchsetzungsmodus verschwindet es, weil der Guard dort den
        TYPO3-Standard senkt. Ein projekteigener Wert in
        :literal:`HTTP.allow_redirects` oder eine Anfrageoption oberhalb
        des Limits schlägt dort fehl; die Option :literal:`true` und ein
        Array ohne :literal:`max` zählen als fünf. Solche Aufrufe erzeugen
        hier dasselbe Ereignis und mit dem Standardwert von
        :literal:`redirects.max` gar keines; siehe Schritt 5. Mit 0
        erzeugen es nur Anfragen, die :literal:`allow_redirects` selbst
        setzen; Versionen bis 0.1.5 erzeugen es für jede
        RequestFactory-Anfrage, die Redirects nicht selbst ausschaltet.

.. warning::
    Der Beobachtungsmodus zeigt nur die Redirects, mit denen Ziele
    während der Beobachtung geantwortet haben. Versionen bis 0.1.5 zeigen
    keine: Die Redirects der Ziele dann vor der Umstellung von Hand prüfen,
    zum Beispiel mit :literal:`curl -sI <url>`. Mit
    :literal:`redirects.max` 0 fehlen auch die Redirects von
    Anfragen, die :literal:`allow_redirects` nicht selbst setzen: Der
    Durchsetzungsmodus gibt eine solche Redirect-Antwort an den aufrufenden
    Code zurück, der damit umgehen können muss. Integrationen, die Redirects
    folgen, vor der Umstellung im Durchsetzungsmodus auf einem
    Staging-System testen. Siehe :ref:`security-redirects`.

Bei Entscheidungen über ein Ziel zeigt das Log, welcher Host betroffen ist; zu
gehashten Hostnamen siehe :ref:`admin-auditing-hosts`. Ereignisse zu
Anfrageoptionen, einem Proxy oder Redirects enthalten keinen Host; sie lassen
sich über Zeitpunkt und :literal:`profileId` zuordnen. Das Log zeigt nicht,
welche Extension eine Anfrage gesendet hat. Die Bestandsaufnahme aus Schritt 1
und der Zeitpunkt des Ereignisses helfen, den Aufrufer zu finden.

.. _admin-setup-profiles:

Schritt 4: Endpunktprofile anlegen
==================================

Für jede berechtigte interne Integration ein Profil mit dem exakten
Origin, den Methoden und dem engsten Netz ergänzen; siehe
:ref:`configuration-endpoints` und :ref:`admin-configuration-profiles`.
Anschließend bindet eine Entwicklerin oder ein Entwickler einen Client an
das Profil; siehe :ref:`developer-first-integration`. Ein Profil ohne
gebundenen Client hat keine Wirkung.

Jedes Profil prüfen, ohne das Ziel zu kontaktieren:

.. code-block:: bash
    :caption: Ein Profil bewerten

    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders --endpoint erp-orders

Im Modus :literal:`observe` zeigt die Ausgabe für ein korrektes Profil
:literal:`"mode":"observe"` und :literal:`"decision":"allow"`. Der Befehl
bewertet die Anfrage als :literal:`GET`: Erlaubt ein Profil
:literal:`GET` nicht, meldet er :literal:`endpoint_mismatch` und endet
mit dem Exitcode 2, auch wenn das Profil korrekt ist, und der Lauf
protokolliert dieses Ereignis. Ein solches Profil stattdessen mit einer
echten Anfrage auf dem Staging-System prüfen und :literal:`GET` nicht nur
deshalb in das Profil aufnehmen, damit die Prüfung durchläuft. Schritt 3
wiederholen, bis nur noch erwartete Ablehnungen übrig sind.

.. _admin-setup-enforce:

Schritt 5: Auf enforce umstellen
================================

1.  :literal:`'mode' => 'enforce'` setzen oder den Schlüssel entfernen,
    zuerst auf dem Staging-System. Dort auch die übrigen Werte der
    Produktionspolicy verwenden: Ein :literal:`redirects.max` unter 5
    lässt Aufrufe scheitern, die :literal:`allow_redirects` als
    :literal:`true` oder ohne :literal:`max` übergeben, und die
    Beobachtungsphase zeigt sie nicht; siehe
    :ref:`configuration-redirect-tls`.
2.  Ausrollen, die Caches neu aufbauen und PHP-FPM sowie alle
    langlebigen Worker neu starten.
3.  :literal:`http-guard:doctor` ausführen. Erwartet werden
    :literal:`"mode":"enforce"`, :literal:`"protected":true` und der
    Exitcode 0.
4.  Über die Anwendung eine erlaubte öffentliche Anfrage, eine gebundene
    interne Anfrage und eine verbotene Anfrage testen; siehe
    :ref:`developer-testing-staging`.
5.  In der Produktion wiederholen. Die :literal:`policyRevision` aller
    Server vergleichen; siehe :ref:`admin-auditing-revision`.

Ein Beispiel einer geprüften Produktionspolicy steht unter
:ref:`admin-configuration`.

.. _admin-setup-after:

Schritt 6: Betreiben
====================

*   :literal:`logging.allowedSampleRate` auf einen kleinen Wert oder auf
    :literal:`0` senken.
*   Bei Ablehnungen alarmieren; siehe :ref:`admin-auditing-analysis` und
    :ref:`admin-incident`.
*   :literal:`warnings.overdueEndpointReviews` aus
    :literal:`http-guard:config-check` regelmäßig auswerten, zum Beispiel
    in einer zeitgesteuerten Pipeline.
*   :literal:`expiresAt` jedes Profils prüfen, bevor der Zeitpunkt
    erreicht ist. :literal:`config-check` und :literal:`doctor` werten
    den Wert nicht aus, und im Modus :literal:`enforce` wirft
    :php:`forEndpoint()` bei einem abgelaufenen Profil eine Exception,
    ohne ein Entscheidungsereignis zu schreiben; siehe
    :ref:`admin-incident-classify`. :literal:`reviewAfter` vor
    :literal:`expiresAt` legen, damit die Review-Warnung rechtzeitig
    erscheint, und bei der Meldung
    :literal:`Outbound HTTP policy: grant_invalid` im TYPO3-Log
    alarmieren.
*   :literal:`http-guard:config-check` und :literal:`http-guard:doctor`
    bei jedem Deployment ausführen.
*   Die Bestandsaufnahme wiederholen, wenn Extensions hinzukommen oder
    aktualisiert werden.
