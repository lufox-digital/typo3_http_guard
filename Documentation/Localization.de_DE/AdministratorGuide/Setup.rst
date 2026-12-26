.. _operations-rollout:
.. _admin-setup:

=======================================================
Einführung: von der Installation zum Durchsetzungsmodus
=======================================================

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
        fehlschlagen. Die Clients für Verbindungsprofile lehnen einige
        Operationen weiterhin ab; siehe :ref:`connections-operations-modes`.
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

Die Pfade dieser Anleitung sind die eines Composer-Projekts. Eine
klassische Installation liest :file:`typo3conf/system/additional.php`
statt :file:`config/system/additional.php`, schreibt ihre Logdateien
nach :file:`typo3temp/var/log/` statt nach :file:`var/log/` und startet
die Befehle meist mit :literal:`php typo3/sysext/core/bin/typo3` statt
mit :literal:`vendor/bin/typo3`; siehe :ref:`installation-classic`. Bei
einer solchen Installation diese Pfade in den Befehlen der folgenden Schritte
verwenden.

.. _admin-setup-inventory:

Schritt 1: Ausgehende Verbindungen erfassen
===========================================

HTTP Guard kann die ausgehenden Verbindungen einer Installation nicht
vorab auflisten. Die Bestandsaufnahme stützt sich deshalb auf drei
Quellen.

**Hostlisten in TYPO3.** Die Einstellung :literal:`HTTP.allowed_hosts`
nennt die Hosts, die ein Projekt für bestimmte Anfragen erlaubt, zum
Beispiel für Webhooks. Diese Ziele gehören in die Bestandsaufnahme. Sie
stehen in den Konfigurationsdateien:

.. code-block:: bash
    :caption: Vorhandene Einträge in allowed_hosts finden

    grep -rn -A 8 "allowed_hosts" config/system/

Keine Ausgabe bedeutet, dass das Projekt keine solche Liste hat. HTTP
Guard macht aus einem Eintrag keine Freigabe.

**Quellcode.** Die projekteigenen Extensions nach HTTP-, FTP- und
SSH-Clients und nach Sockets durchsuchen:

.. code-block:: bash
    :caption: Clients im Projektcode finden; Verzeichnis anpassen

    grep -rnE --include='*.php' \
        -e 'RequestFactory|GeneralUtility::getUrl|GuzzleClientFactory|ClientInterface' \
        -e 'GuzzleHttp.Client|curl_init|curl_multi_init|fsockopen|stream_socket_client|SoapClient' \
        -e 'ftp_connect|ftp_ssl_connect|ssh2_connect|phpseclib' \
        packages/

Danach die installierten Extensions von Drittanbietern durchsuchen. Der
Befehl entnimmt ihre Namen der :file:`composer.lock`; in einer
klassischen Installation stattdessen :file:`typo3conf/ext/` durchsuchen:

.. code-block:: bash
    :caption: Clients in installierten Extensions finden

    grep -rnE --include='*.php' \
        -e 'RequestFactory|GeneralUtility::getUrl|GuzzleClientFactory|ClientInterface' \
        -e 'GuzzleHttp.Client|curl_init|curl_multi_init|fsockopen|stream_socket_client|SoapClient' \
        -e 'ftp_connect|ftp_ssl_connect|ssh2_connect|phpseclib' \
        $(jq -r '.packages[] | select(.type == "typo3-cms-extension" and .name != "lufox/lf-http-guard") | "vendor/" + .name' composer.lock)

PHP-Bibliotheken, die eine Extension verwendet, erfasst die Suche nicht,
zum Beispiel das SDK eines Zahlungsanbieters.

Treffer für :php:`RequestFactory` und die :php:`GuzzleClientFactory` von TYPO3
sind geschützte Pfade. Das gilt auch für einen Client, den der Container als
:php:`GuzzleHttp\ClientInterface` oder :php:`Psr\Http\Client\ClientInterface`
injiziert, sofern die Service-Konfiguration des Projekts diesen Interfaces
keinen anderen Client zuweist. Eine Ausnahme ist ein Treffer für
:php:`GuzzleClientFactory` in einer :file:`ext_localconf.php`: Ein dort
erzeugter Client behält die Handler dieses Moments und bleibt ungeschützt; siehe
:ref:`security-coverage`. :php:`GeneralUtility::getUrl()` ist nur geschützt,
wenn die URL mit :literal:`http` oder :literal:`https` in Kleinbuchstaben
beginnt. Jede andere URL, etwa :literal:`HTTP://` oder
:literal:`compress.zlib://http://`, übergibt TYPO3 an
:php:`file_get_contents()`; siehe :ref:`admin-pitfalls-coverage`.

Ein mit :php:`new \GuzzleHttp\Client()` erzeugter Client, cURL-Funktionen,
Sockets, FTP- und SSH-Funktionen und :php:`SoapClient` öffnen Verbindungen,
die HTTP Guard **nicht** erfasst. Code für FTP, FTPS, SFTP, SSH, TCP oder TLS
lässt sich auf einen Client mit Verbindungsprofil umstellen; siehe
:ref:`connections`.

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
Braucht das keine Extension, die Einstellung ausschalten: Die Dateifunktionen
von PHP öffnen dann keine HTTP- oder FTP-URL mehr.

**Wissen der Teams.** Nach Scheduler-Tasks, Importen, Webhooks sowie
Anbindungen für Zahlung, Suche, E-Mail und Single Sign-on fragen. Für
jede Verbindung den Ziel-Origin, den Zweck, die verantwortliche Stelle
und die Einordnung als öffentliches oder internes Ziel festhalten.

.. _admin-setup-observe:

Schritt 2: Im Beobachtungsmodus installieren
============================================

Ein Staging-System verwenden, das der Produktion entspricht. Zuerst diese
Policy eintragen:

.. code-block:: php
    :caption: config/system/additional.php während der Beobachtungsphase

    <?php

    declare(strict_types=1);

    // Beobachtungsphase: bewerten und protokollieren, abgelehnte Anfragen trotzdem senden, nicht binden.
    // Zusammen mit der Extension ausrollen, wenn der Start nicht im Modus enforce erfolgen soll.
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] = [
        'schemaVersion' => 1,
        'mode' => 'observe',
        'logging' => [
            // Während der Bestandsaufnahme jede Entscheidung "allow" protokollieren; danach wieder senken.
            'allowedSampleRate' => 1,
            // Nur auf Staging: Ein Hash lässt sich mit einem bekannten Hostnamen vergleichen, aber nicht lesen.
            // Die Produktionspolicy verwendet 'hash' mit einem Schlüssel.
            'hostMode' => 'plain',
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
    $GLOBALS['TYPO3_CONF_VARS']['LOG']['Lufox']['HttpGuard']['writerConfiguration'] = [
        \Psr\Log\LogLevel::INFO => [
            \TYPO3\CMS\Core\Log\Writer\FileWriter::class => ['logFileInfix' => 'http_guard'],
        ],
    ];

Zusätzlich die Zeilen aus :ref:`admin-auditing-caller` eintragen: Damit
nennt jede Ablehnung den Code, der die Anfrage gesendet hat. Alle drei
Beispiele gehören in dieselbe Datei. :literal:`<?php` und
:php:`declare(strict_types=1);` nur einmal am Anfang behalten und die
weiteren Beispiele ohne diese Zeilen anfügen; siehe :ref:`configuration`.

Danach die Extension installieren und den Zustand prüfen. In umgekehrter
Reihenfolge startet die Extension im Modus :literal:`enforce`:

.. code-block:: bash
    :caption: Die Extension nach der Policy installieren

    composer require lufox/lf-http-guard:^0.3
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor
    vendor/bin/typo3 http-guard:legacy-report

:literal:`doctor` meldet in dieser Phase :literal:`"mode":"observe"`,
:literal:`"protected":false` und den Exitcode 2. Das ist richtig: Der
Beobachtungsmodus schützt nicht. :literal:`legacy-report` zählt die
Einträge, die TYPO3 aus :literal:`HTTP.allowed_hosts` lädt; die Zahl mit
den Listen aus Schritt 1 vergleichen.

Wer lieber im Backend als auf der Kommandozeile auswertet, schaltet jetzt auch
die Aufzeichnung der :ref:`Schaltzentrale <control-center-setup>` ein. Mit der
Policy oben zeigt sie auch die Hostnamen. Eine Art von Ablehnungen steht nur im
Log; Schritt 3 nennt sie.

.. warning::
    Im Modus :literal:`observe` wird eine abgelehnte Anfrage trotzdem
    gesendet, Verbindungen werden nicht an geprüfte Adressen gebunden,
    und Einträge in :literal:`resolver.staticHosts` werden für die
    Verbindung nicht verwendet. Die Beobachtungsphase nicht länger als
    nötig betreiben und nie als geschützten Zustand behandeln.

Ein Profil spätestens zusammen mit dem Code ausrollen, der einen Client daran
bindet, und es erst nach diesem Code entfernen: Ohne das Profil schlägt
:php:`forEndpoint()` in jedem Modus fehl; siehe :ref:`configuration-mode`.

.. _admin-setup-evaluate:

Schritt 3: Entscheidungen auswerten
===================================

Das System benutzen: Scheduler-Tasks und Importe ausführen, Formulare
absenden, Backend-Funktionen aufrufen, die Daten anderer Systeme abrufen.
Danach die Ablehnungen mit ihren Zielen und dem Code auflisten, der die
Anfragen gesendet hat:

.. code-block:: bash
    :caption: Welche Anfragen würde der Durchsetzungsmodus ablehnen?

    REV=$(vendor/bin/typo3 http-guard:config-check | jq -r .policyRevision)
    sed -n 's/^.*Outbound HTTP policy decision - //p' var/log/typo3_*.log \
        | jq -r --arg rev "$REV" '
            select(.policyRevision == $rev and .decision != "allow")
            | [.decision, .reasonCode, (.host // "-"), (.port // "-"),
               ([.backtrace[]? | select(.file) | select(.file
                   | test("/(lufox/lf-http-guard|lf_http_guard|guzzlehttp|(cms-core|core)/Classes/(Http|Log|Utility)|cache/code/di)/") | not)
                 | "\(.file):\(.line)"] | first // "-")] | @tsv' \
        | sort | uniq -c | sort -rn

.. code-block:: text
    :caption: Beispielergebnis, Spalten ausgerichtet und Pfade gekürzt

    2  would_deny    redirect_forbidden  feed.example.org      443   …/FeedImport.php:16
    1  would_deny    address_forbidden   erp.internal.example  8443  …/ErpExport.php:17
    1  unverifiable  option_forbidden    feed.example.org      443   …/FeedImport.php:21

Die Spalten zeigen die Zahl der Ereignisse, die Entscheidung, den
Ursachencode, den Host, den Port und den aufrufenden Code. Der Befehl
liest nur die Ereignisse der aktuellen Policy. Keine Ausgabe bedeutet,
dass der Durchsetzungsmodus keine der Anfragen ablehnen würde, sofern
überhaupt Anfragen protokolliert wurden; die Ereignisse zählt
:literal:`grep -c "Outbound HTTP policy decision" var/log/typo3_*.log`.
Zeichnet die Schaltzentrale auf, zeigt ihre Ansicht
:guilabel:`Policy-Verstöße` die Entscheidungen auch je Extension, aber für den
ganzen gewählten Zeitraum: Verstöße aus der Zeit vor einer Policyänderung
bleiben darin stehen. Anfragen, die eine Extension vor dem Ende des Starts von
TYPO3 sendet, zeigt sie nicht: Nur der Befehl listet sie auf, als
:literal:`would_deny configuration_invalid`.

Jede Zeile erfordert vor der Umstellung auf enforce eine Maßnahme:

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
        zweimal. Bei einer URL, die beim Parsen repariert wird, zum Beispiel
        einer mit Backslash oder Leerzeichen, ist das zweite Ereignis
        die Entscheidung für die reparierte URL, etwa
        :literal:`would_deny address_forbidden` für eine interne Adresse;
        siehe :ref:`operations-events-decisions`.
    * - :literal:`unverifiable resolution_unverified`
      - Der Resolver des Guards konnte den Namen nicht auflösen. DNS
        prüfen oder einen statischen Hosteintrag ergänzen; siehe
        :ref:`admin-pitfalls`. Ein interner Name benötigt zusätzlich ein
        Endpunktprofil und einen gebundenen Client: Mit dem statischen
        Eintrag allein folgt als Nächstes die Ablehnung
        :literal:`address_forbidden`.
    * - :literal:`unverifiable` mit :literal:`option_forbidden` oder
        :literal:`proxy_unsupported`
      - Die Anfrage verwendet Optionen oder einen Proxy, die der
        kontrollierte Transport nicht unterstützt. Im Durchsetzungsmodus
        schlägt sie fehl. Die erlaubten Optionen nennt
        :ref:`api-sdk-options`.
    * - :literal:`would_deny configuration_invalid`
      - Der Code hat die Anfrage gesendet, bevor TYPO3 gestartet war, oder eine
        Extension hat die Handler-Liste geändert. Der Durchsetzungsmodus lehnt
        eine solche Anfrage ab, und dann startet TYPO3 unter Umständen gar
        nicht. Den Code vor der Umstellung korrigieren; siehe
        :ref:`developer-troubleshooting-configuration-invalid`. Ist die Datei
        :file:`ext_localconf_<hash>.php` im Cache von TYPO3, nennt der Kommentar
        über der Zeile die Extension. Versionen bis 0.1.5 melden dieses Ereignis
        nicht, Version 0.2.0 nur für Anfragen nach dem Start von TYPO3.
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
      - Die Anfrage lässt mehr Redirects zu, als :literal:`redirects.max`
        erlaubt, oder folgt mehr Redirects. Ein projekteigener Wert in
        :literal:`HTTP.allow_redirects` oder eine Anfrageoption oberhalb des
        Limits scheitert im Durchsetzungsmodus, bevor etwas gesendet wird; die
        Option :literal:`true` und ein Array ohne :literal:`max` zählen als
        fünf. Mit dem Standardwert 5 von :literal:`redirects.max` erzeugen nur
        Werte über fünf dieses Ereignis; die Option :literal:`true` und ein
        Array ohne :literal:`max` bleiben dann unsichtbar; siehe Schritt 5.
        Bis Version 0.2.0 erzeugt außerdem jede RequestFactory-Anfrage, die den
        TYPO3-Standard behält, das Ereignis, wenn der Wert von 1 bis 4 reicht,
        bis Version 0.1.5 auch bei 0.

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

Bei einem abgelehnten Redirect zeigt der Befehl den Server, der ihn gesendet
hat, nicht das Ziel des Redirects. In Versionen bis 0.2.0 enthalten Ereignisse
zu Anfrageoptionen, einem Proxy oder Redirects bei HTTP-Anfragen keinen Host;
dort zeigen Datei und Zeile des Aufrufers, zu welcher Anfrage sie gehören. Nach
jeder Änderung der Policy das System erneut benutzen: Der Befehl zeigt dann nur
Entscheidungen der neuen Policy.

.. _admin-setup-profiles:

Schritt 4: Endpunktprofile anlegen
==================================

Für jede berechtigte interne Integration ein Profil mit dem exakten
Origin, den Methoden und dem engsten Netz ergänzen; siehe
:ref:`configuration-endpoints` und :ref:`admin-configuration-profiles`.
Anschließend bindet eine Entwicklerin oder ein Entwickler einen Client an
das Profil; siehe :ref:`developer-first-integration`. Sendet die Extension
eines Drittanbieters die Anfrage, siehe :ref:`developer-howto-third-party`.
Ein Profil ohne gebundenen Client hat keine Wirkung.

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

1.  Die Beobachtungspolicy durch die Produktionspolicy ersetzen, zuerst
    auf dem Staging-System; ein geprüftes Beispiel zeigt
    :ref:`admin-configuration`. :literal:`'mode' => 'enforce'` setzen oder
    die Einstellung :literal:`mode` entfernen, den :ref:`Schlüssel für
    gehashte Hostnamen <admin-setup-hmac>` bereitstellen und die Zeilen aus
    :ref:`admin-auditing-caller` entfernen. Ein :literal:`redirects.max`
    unter 5 lässt Aufrufe scheitern, die :literal:`allow_redirects` als
    :literal:`true` oder ohne :literal:`max` übergeben. Die
    Beobachtungsphase zeigt sie nur, wenn dort derselbe Wert galt; siehe
    :ref:`configuration-redirect-tls`.
2.  Ausrollen, die Caches neu aufbauen und PHP-FPM sowie alle
    langlebigen Worker neu starten.
3.  :literal:`http-guard:doctor` ausführen. Erwartet werden
    :literal:`"mode":"enforce"`, :literal:`"protected":true` und der
    Exitcode 0.
4.  Über die Anwendung eine erlaubte öffentliche Anfrage, eine gebundene
    interne Anfrage und eine verbotene Anfrage testen; siehe
    :ref:`developer-testing-staging`. Das Ereignis der verbotenen Anfrage
    muss ein Feld :literal:`host` enthalten. Fehlt es, können die
    PHP-FPM-Prozesse den Schlüssel nicht lesen; das zeigt keiner der
    Befehle.
5.  In der Produktion wiederholen. Die :literal:`policyRevision` aller
    Server vergleichen; siehe :ref:`admin-auditing-revision`.

.. _admin-setup-hmac:

Den Schlüssel für gehashte Hostnamen bereitstellen
--------------------------------------------------

Die Produktionspolicy speichert Hostnamen als Hash mit einem Schlüssel;
siehe :ref:`admin-auditing-hosts`. Den Schlüssel als Umgebungsvariable der
PHP-Prozesse bereitstellen, zum Beispiel
:literal:`HTTP_GUARD_LOG_HMAC_KEY`, mit einem Zufallswert von mindestens
32 Byte aus der Secret-Verwaltung der Plattform;
:literal:`openssl rand -hex 32` erzeugt einen solchen Wert. HTTP Guard
liest den Schlüssel nur aus der Umgebung des PHP-Prozesses selbst:

*   **PHP-FPM.** PHP-FPM entfernt die Variablen seines Dienstes aus den
    Prozessen eines Pools, wenn der Pool sie nicht weitergibt;
    :literal:`clear_env = yes` ist der Standardwert. Die Zeile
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

.. _operations-rollback:

Zurückrollen
------------

Viele Ablehnungen sind ein Grund, die Ursache zu suchen, nicht den Schutz
auszuschalten: Zuerst den Ursachencode und die betroffene Integration
bestimmen, wie in :ref:`admin-incident` beschrieben. HTTP Guard wechselt seinen
Modus nie von selbst.

Um zum letzten funktionierenden Stand zurückzukehren, die vorherige Policy, die
Extension und den Dependency-Lock gemeinsam wiederherstellen. Eine Version vor
0.2.0 weist eine Policy mit :literal:`connections` zurück und kennt
:php:`ConnectionClientFactoryInterface` nicht; :ref:`installation-update` nennt,
was vorher zu ändern ist. Danach die Caches neu aufbauen, PHP-FPM und alle
langlebigen Worker neu starten und die drei Testanfragen aus Schritt 5
wiederholen. In einer Installation ohne Composer den Cronjob des
TYPO3-Schedulers anhalten und den ganzen Ordner der Extension ersetzen. Die
Website kann dann mit HTTP 500 antworten, bis die Caches geleert sind; siehe
:ref:`installation-update`. Der Weg zurück zum früheren Namen der Extension hat
eine eigene Reihenfolge; siehe :ref:`rename-lufox-back`.

Auch der Wechsel des Modus auf :literal:`observe` oder :literal:`disabled` ist
möglich, entfernt aber den Schutz: Das System bis zur nächsten Umstellung als
ungeschützt behandeln. :literal:`http-guard:doctor` endet dann mit dem Exitcode
2 oder, wenn etwas anderes ungültig ist, mit 3. Der Modus ändert nicht die
Kontrollen anderer Extensions, zum Beispiel die von nr-vault.

.. _admin-setup-after:

Schritt 6: Betreiben
====================

*   :literal:`logging.allowedSampleRate` auf einen kleinen Wert oder auf
    :literal:`0` senken.
*   Bei Ablehnungen alarmieren; siehe :ref:`admin-auditing-analysis` und
    :ref:`admin-incident`.
*   :literal:`http-guard:config-check --fail-on-warning` täglich in einem
    zeitgesteuerten Job ausführen. Der Befehl endet ab 30 Tage vor dem Ablauf
    eines Profils und bei einem überfälligen Review mit Exitcode 5. Mit dem
    Standardwert von :literal:`tls.requireVerification` endet er immer so; dann
    die Option auf einzelne Warnungen beschränken, siehe
    :ref:`operations-warnings`.
*   Ein Profil vor seinem :literal:`expiresAt` verlängern und danach alle Worker
    neu starten: Ein laufender Worker behält das Datum, das er beim Start
    gelesen hat. Im Modus :literal:`enforce` wirft :php:`forEndpoint()` bei
    einem abgelaufenen Endpunktprofil eine Exception, ohne ein
    Entscheidungsereignis zu schreiben; siehe :ref:`admin-incident-classify`.
    Zusätzlich bei :literal:`grant_invalid` im TYPO3-Log alarmieren.
*   :literal:`http-guard:config-check` und :literal:`http-guard:doctor`
    bei jedem Deployment ausführen.
*   Zeichnet die Schaltzentrale auf, täglich
    :literal:`http-guard:statistics-prune` ausführen; siehe
    :ref:`control-center-retention`.
*   Die Bestandsaufnahme wiederholen, wenn Extensions hinzukommen oder
    aktualisiert werden.
