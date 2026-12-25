.. _developer-troubleshooting:

========================
Fehlersuche nach Symptom
========================

Diese Seite ordnet typischen Symptomen von HTTP Guard ihre Ursachen und
die Prüfung zu, die die Ursache bestätigt. Ausgangspunkt ist das
beobachtete Symptom. Die Ursachencodes erklärt :ref:`operations-reasons`,
die Befehle :ref:`operations-cli`.

.. contents:: Auf dieser Seite
    :local:

.. _developer-troubleshooting-first:

Erste Prüfungen
===============

.. code-block:: bash
    :caption: Drei Befehle, die die meisten Fragen beantworten

    vendor/bin/typo3 http-guard:doctor
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:policy-check <url> [--endpoint <profil-id>]

:literal:`doctor` beschreibt den Prozess, in dem der Befehl läuft. Ein
Kommandozeilenprozess und PHP-FPM können unterschiedliche
Umgebungsvariablen haben. Tritt ein Problem nur bei Webaufrufen auf, die
Umgebung des PHP-FPM-Prozesses mit der Kommandozeile vergleichen.

.. _developer-troubleshooting-symptoms:

Symptome
========

.. _developer-troubleshooting-policy-exception:

Eine Anfrage schlägt mit „Outbound HTTP policy: …“ fehl
-------------------------------------------------------

Der Text nach dem Doppelpunkt ist der Ursachencode. HTTP Guard hat die
Anfrage abgelehnt, in der Regel bevor eine Verbindung aufgebaut wurde. Ein Satz
nach dem Code erklärt die Ursache von :literal:`configuration_invalid` und
:literal:`grant_invalid`.

.. list-table:: Häufigste Ursachencodes im Anwendungscode
    :header-rows: 1
    :widths: 28 72

    * - Ursachencode
      - Typische Ursache
    * - :literal:`address_forbidden`
      - Der Host löst auf eine interne Adresse oder eine Adresse für
        besondere Zwecke auf, und die Anfrage wurde nicht über einen
        gebundenen Client gesendet.
    * - :literal:`endpoint_mismatch`
      - Der gebundene Client wurde für einen anderen Origin, einen
        anderen Port, eine andere Methode oder eine andere Adresse
        verwendet, als sein Profil erlaubt.
    * - :literal:`redirect_forbidden`
      - Das Ziel hat mit einem Redirect auf einen anderen Origin
        geantwortet, oder die Option :literal:`allow_redirects` der
        Anfrage ist ungültig oder erlaubt mehr Redirects als
        :literal:`redirects.max`; dann wurde nichts gesendet.
    * - :literal:`invalid_target`
      - Die URL ist relativ, auch zusammen mit :literal:`base_uri`, oder
        enthält Zugangsdaten, Leerraum, einen Unterstrich im Hostnamen oder
        eine nicht kanonische IPv4-Schreibweise wie :literal:`127.1`.
    * - :literal:`option_forbidden`
      - Die Anfrage verwendet eine nicht unterstützte Option wie
        :literal:`stream`, :literal:`curl` oder :literal:`debug`. Die
        Ablehnung nennt sie nicht; die Optionen des Aufrufs mit
        :ref:`api-sdk-options` vergleichen.

.. _developer-troubleshooting-all-requests-fail:

Nach dem Deployment schlägt jede ausgehende Anfrage fehl
--------------------------------------------------------

:literal:`http-guard:doctor` ausführen und :literal:`reasonCode` lesen.

*   :literal:`proxy_unsupported`: Die Prozessumgebung enthält eine
    Proxyvariable, die unter :literal:`proxy.processVariablesPresent`
    namentlich aufgeführt wird, oder die TYPO3-Einstellung
    :literal:`HTTP.proxy` ist gesetzt. HTTP Guard unterstützt keine
    Proxys.
*   :literal:`transport_unsupported`: :literal:`ext-curl`, libcurl oder
    die installierte Version von Guzzle liegt außerhalb des unterstützten
    Bereichs; siehe :ref:`compatibility-runtime`. Bei einer nicht
    unterstützten TYPO3-Version stoppt TYPO3 schon beim Laden der
    Extension mit diesem Ursachencode, also bevor ein Befehl läuft.
*   :literal:`option_forbidden`, :literal:`redirect_forbidden`: Eine Einstellung
    in :literal:`HTTP` von TYPO3 lässt jede Anfrage scheitern.
    :literal:`message` nennt sie; siehe :ref:`operations-http-settings`.

.. _developer-troubleshooting-configuration-invalid:

TYPO3 stoppt mit configuration_invalid
--------------------------------------

Bei einer ungültigen Policy oder Registrierung stoppt die Extension TYPO3,
statt ungeschützt weiterzulaufen (fail closed). Webaufrufe und Befehle enden
dann mit :literal:`Outbound HTTP policy: configuration_invalid`. Danach nennt
die Meldung die Ursache; sie steht im TYPO3-Log. Die fünf Diagnosebefehle laufen
weiterhin und geben sie aus, außer wenn Code eine Anfrage sendet, bevor TYPO3
vollständig gestartet ist. Das sind die möglichen Ursachen:

*   Die Policy in :literal:`EXTCONF.lf_http_guard` ist ungültig: ein
    unbekannter Schlüssel, ein falscher Typ oder ein Wert außerhalb
    seines Bereichs. Die Meldung nennt die Option; wie die Website wieder läuft,
    beschreibt :ref:`configuration-recovery`.
*   Der frühere Schlüssel :literal:`nr_http_guard` enthält Optionen, die in der
    Policy fehlen oder dort einen anderen Wert haben; siehe
    :ref:`rename-lufox-refusal`.
*   Eine andere Extension ersetzt
    :php:`TYPO3\CMS\Core\Http\RequestFactory` über
    :php:`$GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects']`. HTTP Guard
    überschreibt eine fremde Zuordnung nicht und läuft nicht neben ihr.
*   :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']` enthält einen Eintrag,
    der nicht aufrufbar ist, oder einen Eintrag unter einem der Schlüssel
    :literal:`lf/http-guard-boundary` und :literal:`lf/http-guard-terminal`. Ein
    Eintrag, den Code nach dem Start von TYPO3, zum Beispiel in
    :file:`ext_tables.php`, vor den ersten oder hinter den letzten Guard-Eintrag
    setzt, lässt jede geschützte Anfrage mit diesem Code scheitern; in den Modi
    :literal:`observe` und :literal:`disabled` sendet der HTTP-Client des
    Containers dann ungeprüft, was der Modus :literal:`observe` meldet. Ersetzt
    Code das ganze Array, scheitern Anfragen auf dieselbe Weise, aber mehr
    Clients senden ungeprüft; siehe :ref:`admin-pitfalls-coverage`.
*   Im Modus :literal:`enforce` sendet Code mit der :php:`RequestFactory` oder
    dem HTTP-Client des Containers eine Anfrage, bevor TYPO3 vollständig
    gestartet ist, zum Beispiel in :file:`ext_localconf.php`. Die Anfrage erst
    nach dem Start senden. Der Modus :literal:`observe` kündigt eine solche
    Anfrage als :literal:`would_deny` an. Fängt der Code die Ablehnung nicht ab,
    startet kein Befehl, auch kein Diagnosebefehl, und die Meldung nennt die
    Extension nicht. Um sie zu finden,
    :literal:`vendor/bin/typo3 cache:flush -v` ausführen: Dieser Befehl endet
    mit derselben Meldung, gibt aber auch den Aufrufstapel mit der Datei der
    Extension aus. Bis die Extension korrigiert ist, lässt der Modus
    :literal:`observe` TYPO3 starten; diese Anfrage geht dann ohne den Guard
    hinaus.
*   Code erzeugt mit
    :php:`GeneralUtility::makeInstance(RequestFactory::class, $clientFactory)`
    eine eigene Request-Factory und übergibt eine Client-Factory-Klasse, die der
    Container nicht verwendet. Im Modus :literal:`enforce` lehnt eine solche
    Factory jede Anfrage ab, weil ihren Clients die Handler des Guards fehlen
    können; siehe :ref:`api-core`.
*   Ein Scheduler-Task führt :literal:`language:update` mit einer Version bis
    0.1.5 aus; siehe :ref:`security-versions`.
*   Der Befehl war :literal:`typo3 setup` in einem neuen Projekt. Versionen
    bis 0.1.5 brechen ihn ab, solange die Extension installiert ist. Er hat dann
    schon :file:`config/system/settings.php` geschrieben und Tabellen angelegt:
    die Extension entfernen, die Datenbank leeren,
    :literal:`typo3 setup --force` ausführen und die Extension wieder
    installieren.

.. _developer-troubleshooting-address-forbidden:

Ein interner Host wird mit address_forbidden abgelehnt
------------------------------------------------------

Gewöhnliche :php:`RequestFactory`-Aufrufe und Public Fetch erreichen nie
interne Adressen. Ein Endpunktprofil allein ändert daran nichts. Die
Anfrage muss mit dem Client aus :php:`forEndpoint('<profil-id>')`
gesendet werden; siehe :ref:`developer-first-integration`. Adressen wie
:literal:`169.254.169.254` werden für jeden Client abgelehnt. Sendet die
Extension eines Drittanbieters die Anfrage, siehe
:ref:`developer-howto-third-party`.

Erwartet der Code bereits einen gebundenen Client, die
:file:`Configuration/Services.yaml` prüfen: Fehlt dort das Argument
:literal:`$erpClient` aus dem Beispiel, injiziert TYPO3 seinen gewöhnlichen
Client. Der Container meldet dafür keinen Fehler.

.. _developer-troubleshooting-endpoint-mismatch:

Der gebundene Client meldet endpoint_mismatch
---------------------------------------------

Die Anfrage Feld für Feld mit dem Profil vergleichen:

.. code-block:: bash
    :caption: Dieselbe URL mit und ohne Profil

    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders --endpoint erp-orders
    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders

*   Schema, Host und Port müssen :literal:`origin` entsprechen. Ein
    fehlender Port bedeutet 443 bei HTTPS und 80 bei HTTP.
*   Die Methode muss in :literal:`methods` in derselben Groß- und
    Kleinschreibung aufgeführt sein.
*   Jede Adresse, auf die der Host auflöst, muss innerhalb von
    :literal:`allowedCidrs` liegen. Ein Host mit mehreren A- oder
    AAAA-Einträgen wird abgelehnt, wenn einer davon außerhalb liegt.

.. _developer-troubleshooting-grant-invalid:

Der gebundene Client meldet grant_invalid
-----------------------------------------

Die Meldung nennt das Profil und welche dieser Ursachen zutrifft:

*   Die Profil-ID existiert nicht. Die Schreibweise in
    :file:`Configuration/Services.yaml` und in der Policy prüfen.
*   Das Profil hat seinen Zeitstempel in :literal:`expiresAt`
    überschritten.

Ein Worker behält die geladene Policy, bis er neu gestartet wird. Er
wendet entfernte Profile weiter an und meldet nach einer Verlängerung
diesen Fehler weiter für ein Profil, das in seiner Policy abgelaufen
ist. Nach jeder Policyänderung PHP-FPM und alle langlebigen Worker neu
starten.

Im Modus :literal:`enforce` wird derselbe Code gemeldet, wenn eine Anfrage
eine der Optionen :literal:`lf_http_guard_context`,
:literal:`lf_http_guard_envelope`, :literal:`lf_http_guard_invocation` oder
:literal:`lf_http_guard_grant` übergibt. Diese Namen sind der Extension
vorbehalten.

.. _developer-troubleshooting-redirect-forbidden:

Ein Redirect endet mit redirect_forbidden
-----------------------------------------

Gewöhnliche Anfragen folgen Redirects nur innerhalb desselben Schemas, Hosts
und Ports. Die endgültige URL direkt aufrufen oder für öffentliche Dokumente
Public Fetch verwenden. Ein Redirect von HTTPS zu HTTP wird für gewöhnliche
Anfragen und Public Fetch abgelehnt. Ein gebundener Client folgt keinem
Redirect und gibt die 3xx-Antwort zurück. Siehe
:ref:`developer-howto-redirects`; für die Widgets mit TYPO3-Meldungen und das
Core-Update von TYPO3 siehe :ref:`faq-typo3-news`. Mit Guzzle 7 folgen
Versionen bis 0.1.5 Redirects mit anderen Statuscodes als 301, 302, 303, 307
und 308 auch zu einem anderen Origin, ohne diesen Code zu melden; siehe
:ref:`security-versions`.

Derselbe Code wird schon vor dem Senden gemeldet, wenn die Option
:literal:`allow_redirects` der Anfrage ungültig ist oder mehr Redirects
erlaubt als :literal:`redirects.max`. :literal:`true` und ein Array ohne
:literal:`max`, etwa :php:`['strict' => true]`, zählen als fünf
Redirects. Die Option weglassen oder :literal:`max` höchstens auf den
konfigurierten Wert von :literal:`redirects.max` setzen; siehe
:ref:`configuration-redirect-tls`. Ein Wert mit falschem Typ, etwa
:php:`['max' => '3']`, endet mit Guzzle 8 in einer Exception von Guzzle
selbst, ohne Ursachencode; siehe :ref:`operations-reasons`.

.. _developer-troubleshooting-resolution-unverified:

Die Auflösung eines Hostnamens schlägt mit resolution_unverified fehl
---------------------------------------------------------------------

Der Guard hat keine vollständige DNS-Antwort erhalten.

*   Der Name existiert nur in :file:`/etc/hosts` oder wird durch eine
    Suchdomäne ergänzt. Den Namen in :literal:`resolver.staticHosts`
    eintragen. Ein interner Name benötigt zusätzlich ein Endpunktprofil und
    einen gebundenen Client: Mit dem statischen Eintrag allein folgt als
    Nächstes die Ablehnung :literal:`address_forbidden`.
*   Der PHP-Prozess erreicht die Nameserver aus :file:`/etc/resolv.conf`
    nicht über UDP und TCP auf Port 53.
*   :file:`/etc/resolv.conf` fehlt, ist nicht lesbar oder größer als
    64 KiB, nennt keinen oder mehr als drei Nameserver, nennt einen
    Server, der keine reine IP-Adresse ist, zum Beispiel einen mit
    Zonen-ID, enthält eine Zeile :literal:`nameserver` mit etwas anderem
    als genau einer Adresse oder enthält eine andere Direktive als
    :literal:`nameserver`, :literal:`search`, :literal:`domain`,
    :literal:`options` und :literal:`sortlist`.
*   Der Name existiert nicht oder hat weder einen A- noch einen
    AAAA-Eintrag.
*   Die Anfrage oder die HTTP-Einstellungen von TYPO3 setzen
    :literal:`force_ip_resolve`, und der Name hat keine Adresse dieser Familie.
*   Die installierte Version ist 0.1.5 oder älter, und der Name gehört zu einem
    Traffic-Manager oder einem Content-Netzwerk, zum Beispiel
    :literal:`graph.microsoft.com`. Siehe :ref:`security-versions`.

.. _developer-troubleshooting-not-blocked:

Anfragen werden gar nicht blockiert
-----------------------------------

*   Der Modus ist :literal:`observe` oder :literal:`disabled`.
    :literal:`http-guard:doctor` meldet dann :literal:`"protected":false`
    mit dem Exitcode 2.
*   Die Anfrage verwendet keinen geschützten Pfad. Mit
    :php:`new \GuzzleHttp\Client()` erzeugte Clients, direkte
    cURL-Aufrufe und SDKs mit eigenem HTTP-Stack sind nicht abgedeckt;
    siehe :ref:`security-coverage`.

.. _developer-troubleshooting-no-events:

Im Log erscheinen keine Entscheidungsereignisse
-----------------------------------------------

*   Entscheidungen mit :literal:`allow` werden nur protokolliert, wenn
    :literal:`logging.allowedSampleRate` größer als 0 ist, und zwar mit
    der Stufe :literal:`info`. Die Standardkonfiguration von TYPO3
    schreibt Warnungen und höhere Stufen. Siehe
    :ref:`admin-auditing-routing`.
*   Ablehnungen werden als Warnungen in das Log von TYPO3 geschrieben,
    standardmäßig nach :file:`var/log/typo3_<hash>.log` (in einer
    klassischen Installation nach
    :file:`typo3temp/var/log/typo3_<hash>.log`), mit der
    Komponente :literal:`Lufox.HttpGuard`.
*   Eine Ablehnung, die vor der Guard-Middleware entsteht, zum Beispiel
    :literal:`grant_invalid` aus :php:`forEndpoint()` mit einer
    unbekannten ID, erzeugt kein Ereignis; siehe
    :ref:`operations-events-missing`.

.. _developer-troubleshooting-slow-requests:

Anfragen sind langsam oder hängen
---------------------------------

*   Jede DNS-Abfrage wartet je Nameserver bis zu einer Sekunde. Sind
    mehrere Nameserver nicht erreichbar, summieren sich die Wartezeiten;
    siehe :ref:`security-dns`.
*   Der Standardwert von TYPO3 für :literal:`HTTP.timeout` ist
    :literal:`0` und bedeutet: keine Begrenzung. :literal:`timeout` und
    :literal:`connect_timeout` setzen.

.. _developer-troubleshooting-report:

Ein Problem melden
==================

Zu einer Meldung gehören die Ausgabe von :literal:`http-guard:doctor`, der
Ursachencode und das Entscheidungsereignis. Sie enthalten weder URLs noch
Zugangsdaten noch den Body einer Anfrage. Hostnamen entfernen, wenn
:literal:`logging.hostMode` :literal:`plain` ist. Vermutete Schwachstellen
vertraulich melden, wie in der Datei :file:`SECURITY.de.md` des Repositorys
beschrieben.
