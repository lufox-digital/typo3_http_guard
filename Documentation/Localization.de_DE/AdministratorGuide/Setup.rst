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
    Die Extension setzt durch, sobald sie aktiv ist. Eine fehlende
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
      - Entscheidungen werden protokolliert, nichts wird blockiert.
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
vorab auflisten. Sie werden aus drei Quellen zusammengetragen.

**Bisherige Hostlisten.** Der Bericht zählt die Einträge der
TYPO3-Einstellung :literal:`HTTP.allowed_hosts`. Er gibt Anzahlen aus,
keine Hostnamen, und erzeugt keine Freigaben:

.. code-block:: bash
    :caption: Vorhandene Einträge in allowed_hosts zählen

    vendor/bin/typo3 http-guard:legacy-report

**Quellcode.** Die projekteigenen Extensions nach HTTP-Clients
durchsuchen. Treffer für :php:`RequestFactory` sind geschützte Pfade.
Treffer für die anderen Muster sind Verbindungen, die HTTP Guard **nicht**
erfasst:

.. code-block:: bash
    :caption: HTTP-Clients im Projektcode finden; Verzeichnis anpassen

    grep -rnE 'RequestFactory|GuzzleHttp.Client|curl_init|fsockopen|stream_socket_client|SoapClient' \
        --include='*.php' packages/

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

    // Beobachtungsphase: bewerten und protokollieren, aber weder blockieren noch binden.
    // Zusammen mit der Extension ausrollen, wenn der Start nicht im Modus enforce erfolgen soll.
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
        'schemaVersion' => 1,
        'mode' => 'observe',
        'logging' => [
            // Während der Bestandsaufnahme jede erlaubte Entscheidung protokollieren; danach wieder senken.
            'allowedSampleRate' => 1,
            // Hosts mit einem Schlüssel aus der Prozessumgebung pseudonymisieren.
            'hostMode' => 'hash',
            'hostHmacKeyEnv' => 'HTTP_GUARD_LOG_HMAC_KEY',
        ],
    ];

Die Ereignisse in eine eigene Logdatei leiten, damit auch erlaubte
Entscheidungen erhalten bleiben. Die Standardkonfiguration von TYPO3
schreibt nur Warnungen:

.. code-block:: php
    :caption: config/system/additional.php: Log-Routing für Entscheidungsereignisse

    <?php

    declare(strict_types=1);

    use Psr\Log\LogLevel;
    use TYPO3\CMS\Core\Log\Writer\FileWriter;

    // Alle Entscheidungsereignisse von HTTP Guard nach var/log/typo3_http_guard_<hash>.log schreiben.
    // INFO erfasst auch die Stichprobe der "allow"-Ereignisse; Ablehnungen haben die Stufe WARNING.
    // Diese Komponentenkonfiguration ersetzt für diesen Kanal die globalen Writer.
    $GLOBALS['TYPO3_CONF_VARS']['LOG']['Netresearch']['HttpGuard']['writerConfiguration'] = [
        LogLevel::INFO => [
            FileWriter::class => ['logFileInfix' => 'http_guard'],
        ],
    ];

Den HMAC-Schlüssel für Hostnamen als Umgebungsvariable der PHP-Prozesse
bereitstellen, zum Beispiel :literal:`HTTP_GUARD_LOG_HMAC_KEY`, mit einem
Zufallswert von mindestens 32 Byte aus der Geheimnisverwaltung der
Plattform. Danach die Caches neu aufbauen und den Zustand prüfen:

.. code-block:: bash
    :caption: Beobachtungsaufbau prüfen

    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

:literal:`doctor` meldet in dieser Phase :literal:`"mode":"observe"`,
:literal:`"protected":false` und den Exitcode 2. Das ist richtig: Der
Beobachtungsmodus schützt nicht.

.. warning::
    Im Modus :literal:`observe` wird keine Anfrage blockiert,
    Verbindungen werden nicht an geprüfte Adressen gebunden, und
    Einträge in :literal:`resolver.staticHosts` werden für die Verbindung
    nicht verwendet. Die Beobachtungsphase nicht länger als nötig
    betreiben und nie als geschützten Zustand behandeln.

.. _admin-setup-evaluate:

Schritt 3: Entscheidungen auswerten
===================================

Das System benutzen: Scheduler-Tasks und Importe ausführen, Formulare
absenden, Backend-Funktionen aufrufen, die entfernte Daten abrufen.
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

Jede Zeile, die nicht :literal:`allow` lautet, braucht vor der Umstellung
auf enforce eine Entscheidung:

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
        ablehnt. Den Code korrigieren.
    * - :literal:`unverifiable resolution_unverified`
      - Der Resolver des Guards konnte den Namen nicht auflösen. DNS
        prüfen oder einen statischen Hosteintrag ergänzen; siehe
        :ref:`admin-pitfalls`.
    * - :literal:`unverifiable` mit :literal:`option_forbidden` oder
        :literal:`proxy_unsupported`
      - Die Anfrage verwendet Optionen oder einen Proxy, die der
        kontrollierte Transport nicht unterstützt. Im Durchsetzungsmodus
        schlägt sie fehl.
    * - :literal:`unverifiable redirect_forbidden`
      - Die Anfrage verlangt mehr Redirects, als
        :literal:`redirects.max` erlaubt. Mit dem TYPO3-Standard von fünf
        Redirects und einem kleineren :literal:`redirects.max` erzeugt
        jede RequestFactory-Anfrage im Beobachtungsmodus dieses Ereignis.
        Im Durchsetzungsmodus verschwindet es, weil der Guard dort den
        TYPO3-Standard senkt. Ein projekteigener Wert in
        :literal:`HTTP.allow_redirects` oder eine Anfrageoption oberhalb
        des Limits schlägt dort fehl.

.. warning::
    Der Beobachtungsmodus zeigt keine Redirects, die der
    Durchsetzungsmodus verweigern würde. Er bewertet jeden Schritt einer
    Redirect-Kette als eigene Anfrage und wendet die Redirect-Regeln
    nicht an. Im Durchsetzungsmodus scheitert eine gewöhnliche
    RequestFactory-Anfrage, die auf ein anderes Schema, einen anderen
    Host oder einen anderen Port weitergeleitet wird, mit
    :literal:`redirect_forbidden`, zum Beispiel ein Redirect von
    :literal:`http://` auf :literal:`https://` oder auf einen
    :literal:`www.`-Host. Integrationen, die Redirects folgen, vor der
    Umstellung im Durchsetzungsmodus auf einem Staging-System testen.

Bei Entscheidungen über ein Ziel zeigt das Log, welcher Host betroffen
ist; zu gehashten Hostnamen siehe :ref:`admin-auditing-hosts`. Ereignisse
zu Anfrageoptionen, einem Proxy oder Redirects tragen keinen Host; sie
lassen sich über Zeitpunkt und :literal:`profileId` zuordnen. Das Log
zeigt nicht, welche Extension eine Anfrage
gesendet hat. Die Bestandsaufnahme aus Schritt 1 und der Zeitpunkt des
Ereignisses helfen, den Aufrufer zu finden.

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
:literal:`"mode":"observe"` und :literal:`"decision":"allow"`. Schritt 3
wiederholen, bis nur noch erwartete Ablehnungen übrig sind.

.. _admin-setup-enforce:

Schritt 5: Auf enforce umstellen
================================

1.  :literal:`'mode' => 'enforce'` setzen oder den Schlüssel entfernen,
    zuerst auf dem Staging-System.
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
    null senken.
*   Bei Ablehnungen alarmieren; siehe :ref:`admin-auditing-analysis` und
    :ref:`admin-incident`.
*   :literal:`warnings.overdueEndpointReviews` aus
    :literal:`http-guard:config-check` regelmäßig auswerten, zum Beispiel
    in einer zeitgesteuerten Pipeline.
*   :literal:`http-guard:config-check` und :literal:`http-guard:doctor`
    bei jedem Deployment ausführen.
*   Die Bestandsaufnahme wiederholen, wenn Extensions hinzukommen oder
    aktualisiert werden.
