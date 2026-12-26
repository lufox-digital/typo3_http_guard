.. _configuration-options:

===================
Allgemeine Optionen
===================

Diese Referenz beschreibt jede allgemeine Policy-Option von HTTP Guard
mit Typ, Standardwert, erlaubtem Bereich, Wirkung und einem Beispiel.
Alle Pfade sind relativ zu :literal:`EXTCONF.nr_http_guard`. Fehlende
Felder verwenden die unten genannten Standardwerte. Ein Wert mit falschem
Typ oder außerhalb des angegebenen Bereichs wird mit
:literal:`configuration_invalid` abgelehnt; Werte werden nie umgewandelt
oder auf den Bereich begrenzt. Die Optionen eines einzelnen
Endpunktprofils beschreibt :ref:`configuration-endpoints`, die eines
Verbindungsprofils für FTP, SSH oder einen Socket
:ref:`connections-configuration`.

.. code-block:: php
    :caption: Alle allgemeinen Optionen mit ihren Standardwerten

    <?php

    declare(strict_types=1);

    // Jede allgemeine Option mit ihrem Standardwert. Einen Schlüssel wegzulassen hat dieselbe Wirkung.
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
        'schemaVersion' => 1,
        'mode' => 'enforce',
        'deniedCidrs' => [],
        'endpoints' => [],
        'resolver' => [
            'staticHosts' => [],
            'cacheTtlSeconds' => 5,
            'cacheMaxHosts' => 32,
            'maxAddresses' => 64,
            'maxCnameHops' => 8,
        ],
        'redirects' => ['max' => 5],
        'tls' => ['requireVerification' => false],
        'logging' => [
            'allowedSampleRate' => 0,
            'hostMode' => 'hash',
            'hostHmacKeyEnv' => null,
            'denyRateLimitPerMinute' => 60,
        ],
    ];

.. _configuration-mode:

Modus und Adressen
==================

.. confval:: schemaVersion
    :name: schemaVersion
    :type: integer
    :default: 1

    Nur die Schemaversion 1 wird akzeptiert. Jeder andere Wert, auch der
    String :literal:`"1"`, ist ungültig.

.. confval:: mode
    :name: mode
    :type: string
    :default: 'enforce'

    Erlaubte Werte: :literal:`enforce`, :literal:`observe` und
    :literal:`disabled`.

    :literal:`enforce` (Durchsetzungsmodus) kontrolliert den Transport
    und blockiert abgelehnte Anfragen. :literal:`observe`
    (Beobachtungsmodus) bewertet Anfragen und meldet die Entscheidungen,
    blockiert aber keine zusätzlichen Anfragen und bindet Verbindungen
    nicht an geprüfte Adressen. Eine Redirect-Antwort, die
    :literal:`enforce` ablehnen würde, wird als :literal:`would_deny` mit
    :literal:`redirect_forbidden` gemeldet; der Client folgt dem Redirect
    trotzdem. Clients behalten dabei die Redirect-Vorgaben von Guzzle und
    des TYPO3 Core; siehe :ref:`security-redirects`. Versionen bis 0.1.5
    melden in diesem Modus keine Redirects. :literal:`disabled` schaltet
    den zusätzlichen Schutz ab. Der Modus wechselt bei einem Fehler nie
    automatisch. Prüfungen von TYPO3 selbst, zum Beispiel
    :literal:`HTTP.allowed_hosts`, und von anderen Extensions bleiben in jedem
    Modus wirksam.

    Zwei HTTP-Aufrufe schlagen in jedem Modus fehl, ohne dass eine Anfrage
    gesendet wird: :php:`forEndpoint()` mit einer Profil-ID, die die
    aktive Policy nicht enthält, wirft :literal:`grant_invalid`, und
    Public Fetch mit einer anderen Methode als :literal:`GET` oder
    :literal:`HEAD` wirft :literal:`option_forbidden`. Die Clients für FTP, SSH
    und Sockets lehnen in jedem Modus mehr ab; siehe
    :ref:`connections-operations-modes`.

    .. list-table:: Wirkung der drei Modi
        :header-rows: 1
        :widths: 25 25 25 25

        * - Verhalten
          - enforce
          - observe
          - disabled
        * - Abgelehnte Anfrage
          - Schlägt mit :php:`PolicyException` fehl.
          - Wird trotzdem gesendet, außer bei einer ungültigen Policy oder
            Registrierung (:literal:`configuration_invalid`). Bei einer
            ungültigen Registrierung senden einige Clients ohne den Guard, was
            gemeldet wird; siehe :ref:`security-coverage`.
          - Wird trotzdem gesendet, außer bei einer ungültigen Policy oder
            Registrierung (:literal:`configuration_invalid`). Bei einer
            ungültigen Registrierung senden einige Clients ohne den Guard; siehe
            :ref:`security-coverage`.
        * - Verbindung an geprüfte Adressen gebunden
          - Ja
          - Nein
          - Nein
        * - :literal:`resolver.staticHosts` für die Verbindung verwendet
          - Ja
          - Nein
          - Nein
        * - Redirect, den die Regeln verbieten
          - Schlägt mit :php:`PolicyException` fehl.
          - Wird als :literal:`would_deny` gemeldet; der Client folgt ihm.
            Versionen bis 0.1.5 melden ihn nicht.
          - Der Client folgt ihm.
        * - Entscheidungsereignisse
          - :literal:`allow`, :literal:`deny`. Nur
            :literal:`http-guard:policy-check` und
            :literal:`http-guard:connection-check` protokollieren auch
            :literal:`unverifiable`.
          - :literal:`allow`, :literal:`would_deny`,
            :literal:`unverifiable`. Bei HTTP-Anfragen :literal:`deny` nur mit
            :literal:`configuration_invalid`; die Clients für Verbindungsprofile
            melden als :literal:`deny`, was sie in jedem Modus ablehnen, siehe
            :ref:`connections-operations-events`.
          - Keine für Anfragen, außer :literal:`deny` mit
            :literal:`configuration_invalid`; siehe
            :ref:`operations-events-missing`.
        * - Exitcode von :literal:`http-guard:doctor`
          - 0, wenn unterstützt
          - 2
          - 2

    Beispiel: :php:`'mode' => 'observe'`. Den Einsatz des
    Beobachtungsmodus während der Einführung beschreibt
    :ref:`admin-setup`.

.. confval:: deniedCidrs
    :name: deniedCidrs
    :type: list<string>
    :default: []

    Weitere IPv4- oder IPv6-Netze, die gesperrt werden (Sperrliste).
    Diese Netze bleiben auch mit einem gültigen Endpunktprofil gesperrt.
    Ein leerer Wert hebt die eingebauten Sperren nicht auf. IPv4-gemappte
    IPv6-CIDRs werden nicht akzeptiert; stattdessen das entsprechende
    IPv4-CIDR konfigurieren.

    Jeder Eintrag ist ein CIDR in kanonischer Schreibweise: die
    Netzadresse mit Präfixlänge, ohne gesetzte Hostbits und bei IPv6 in
    komprimierter Form mit Kleinbuchstaben. :literal:`10.99.0.0/16` ist
    gültig; :literal:`10.99.0.5/16`, :literal:`10.99.0.0` und
    :literal:`FD12:3456:789A::/48` sind ungültig. Eine passende Adresse
    wird mit :literal:`address_forbidden` abgelehnt.

    Beispiel: :php:`'deniedCidrs' => ['10.99.0.0/16', 'fd12:3456:789a::/48']`.

.. confval:: endpoints
    :name: endpoints
    :type: map<string, array>
    :default: []

    Höchstens 128 benannte Profile. Alle Profilfelder beschreibt
    :ref:`configuration-endpoints`.

.. _configuration-resolver:

Resolver
========

.. confval:: resolver.staticHosts
    :name: resolver-staticHosts
    :type: map<string, list<string>>
    :default: []

    Exakte kanonische Hostnamen mit vollständigen, nicht leeren
    IP-Listen. Wildcards, IP-Adressen als Schlüssel und Suchdomänen des
    Betriebssystems sind verboten. Statische Antworten durchlaufen
    dieselben Adress- und Endpunktprüfungen wie DNS-Antworten. Ein
    statischer Eintrag allein ist keine Freigabe.

    Eine Liste enthält höchstens :literal:`resolver.maxAddresses` IPv4-
    oder IPv6-Adressen. Hostnamen werden ohne Rücksicht auf Groß- und
    Kleinschreibung verglichen. Im Modus :literal:`enforce` ersetzt ein
    statischer Eintrag die DNS-Abfrage für diesen Namen. Im Modus
    :literal:`observe` verwendet die Verbindung selbst weiterhin den
    Resolver des Betriebssystems.

    Beispiel: :php:`'staticHosts' => ['erp.internal.example' =>
    ['10.23.4.12']]`.

.. confval:: resolver.cacheTtlSeconds
    :name: resolver-cacheTtlSeconds
    :type: integer
    :default: 5

    Bereich: 0 bis 5 Sekunden. Der Wert 0 schaltet das Zwischenspeichern
    von DNS-Ergebnissen ab. Kein Eintrag bleibt länger gespeichert als die
    kleinste verbleibende TTL der vollständigen Antwort und der CNAME-Kette.
    Negative oder unvollständige Antworten werden nicht als positive
    Ergebnisse gespeichert.

    Der Cache liegt in der Resolver-Instanz und damit in einem
    PHP-Prozess. Webaufrufe und Server verwenden ihn nicht gemeinsam. Er
    enthält Adressen, keine Entscheidungen: Eine geänderte Policy wirkt nach
    dem Neustart des Prozesses, nicht nach dem Ablauf eines Eintrags.

    Beispiel: :php:`'cacheTtlSeconds' => 0`.

.. confval:: resolver.cacheMaxHosts
    :name: resolver-cacheMaxHosts
    :type: integer
    :default: 32

    Bereich: 1 bis 1024. Höchstzahl positiver Hosteinträge je
    Resolver-Instanz. Ist der Cache voll, wird sein ältester Eintrag
    verdrängt.

    Beispiel: :php:`'cacheMaxHosts' => 128`.

.. confval:: resolver.maxAddresses
    :name: resolver-maxAddresses
    :type: integer
    :default: 64

    Bereich: 1 bis 64. Eine Antwort mit mehr Adressen wird vollständig
    abgelehnt und nicht auf die ersten erlaubten Adressen gekürzt. Der
    Ursachencode ist :literal:`resolution_limit`.

    Beispiel: :php:`'maxAddresses' => 16`.

.. confval:: resolver.maxCnameHops
    :name: resolver-maxCnameHops
    :type: integer
    :default: 8

    Bereich: 0 bis 8. Zyklen und längere Ketten werden abgelehnt. Mit dem
    Wert 0 folgt der Resolver keinem CNAME-Eintrag. Der Ursachencode ist
    :literal:`resolution_limit`.

    Beispiel: :php:`'maxCnameHops' => 4`.

.. _configuration-redirect-tls:

Redirects und TLS
=================

.. confval:: redirects.max
    :name: redirects-max
    :type: integer
    :default: 5

    Bereich: 0 bis 10. Obergrenze für unterstützte Redirect-Pfade.
    Endpunktprofile können Redirects zusätzlich ganz verbieten.
    PSR-18-:php:`sendRequest()` folgt Redirects nie, unabhängig von diesem
    Wert. Mit dem Wert 0 folgt Public Fetch keinem Redirect. Im Modus
    :literal:`enforce` gilt das auch für Clients, die der Sicherheitskern
    erzeugt, und für Clients des TYPO3 Core, die :literal:`allow_redirects`
    nicht selbst festlegen. Die Redirect-Antwort erreicht den Aufrufer dann
    unverändert; Versionen bis 0.1.5 weichen davon ab, siehe
    :ref:`security-versions`.

    Der Wert begrenzt die Anfrageoption :literal:`allow_redirects`: Ein
    größeres :literal:`max` wird mit :literal:`redirect_forbidden`
    abgelehnt, bevor die Anfrage gesendet wird. :literal:`true` und ein
    Array ohne :literal:`max` zählen als fünf Redirects; die
    TYPO3-Extension :literal:`linkvalidator` übergibt zum Beispiel
    :php:`['strict' => true]`. Mit einem Wert unter 5 scheitern solche
    Aufrufe deshalb im Modus :literal:`enforce`. Im Modus
    :literal:`enforce` wird die TYPO3-Standardeinstellung
    :literal:`HTTP.allow_redirects` durch ein Limit ersetzt, das dem
    kleineren Wert aus 5 und diesem Wert entspricht. Der Wert 0 schaltet
    Redirects für gewöhnliche RequestFactory-Aufrufe ab. Ein
    projekteigenes Array in :literal:`HTTP.allow_redirects` bleibt
    erhalten und muss das Limit einhalten. Die TYPO3-Einstellung
    :php:`false` oder :php:`null` für :literal:`HTTP.allow_redirects`
    schaltet Redirects aus, wie ohne den Guard. Public Fetch folgt höchstens
    so vielen Redirects, wie dieser Wert angibt.

    Im Modus :literal:`observe` folgen Anfragen weiterhin dem
    TYPO3-Standard von fünf Redirects. Ob dieser Standard und Aufrufe, die
    :literal:`true` oder ein Array ohne :literal:`max` übergeben, ein
    Ereignis erzeugen, hängt vom Wert dieser Option ab:

    *   Ab 5 erzeugt beides kein Ereignis.
    *   Von 1 bis 4 erzeugt ein Aufruf, der :literal:`true` oder ein Array
        ohne :literal:`max` übergibt, ein Ereignis :literal:`unverifiable`
        mit :literal:`redirect_forbidden`. Eine Anfrage, die den
        TYPO3-Standard behält, erzeugt es nur, wenn sie mehr Redirects
        folgt, als dieser Wert erlaubt.
    *   Mit 0 erzeugen dieses Ereignis nur Anfragen, die
        :literal:`allow_redirects` selbst setzen oder eine projekteigene
        Einstellung :literal:`HTTP.allow_redirects` behalten, die Redirects
        erlaubt.

    Bis Version 0.2.0 erzeugt außerdem jede RequestFactory-Anfrage, die den
    TYPO3-Standard behält, dieses Ereignis, wenn der Wert von 1 bis 4 reicht,
    bis Version 0.1.5 auch bei 0.

    Um solche Aufrufe vor der Durchsetzung zu finden, den niedrigeren Wert
    schon in der Beobachtungsphase setzen. Eine Beobachtung zeigt nur Code, der
    gelaufen ist: Zusätzlich den installierten Code einschließlich
    :file:`vendor/` nach :literal:`allow_redirects` durchsuchen.

    Beispiel: :php:`'redirects' => ['max' => 3]`.

.. confval:: tls.requireVerification
    :name: tls-requireVerification
    :type: boolean
    :default: false

    Mit :literal:`true` können Aufrufer die TLS-Prüfung nicht abschalten.
    Der Standardwert :literal:`false` schaltet die Prüfung nicht selbst
    ab: Der Transport verwendet normalerweise :literal:`verify=true`,
    lässt aber eine Anfrage zu, die die Guzzle-Option :literal:`verify` auf
    :literal:`false` setzt. :literal:`doctor` warnt, wenn die Policy
    die Prüfung nicht verlangt. Für interne HTTPS-Ziele ein passendes
    CA-Bundle und :literal:`requireVerification=true` verwenden.

    Mit :literal:`true` wird der Wert :literal:`false` in einer Anfrage
    oder in der TYPO3-Einstellung :literal:`HTTP.verify` mit
    :literal:`option_forbidden` abgelehnt. Der Pfad eines lesbaren
    CA-Bundles bleibt erlaubt.

    Beispiel: :php:`'tls' => ['requireVerification' => true]`.

.. _configuration-logging:

Logging
=======

.. confval:: logging.allowedSampleRate
    :name: logging-allowedSampleRate
    :type: integer|float
    :default: 0

    Eine endliche Zahl von 0 bis 1: der Anteil der Entscheidungen mit
    :literal:`allow`, der protokolliert wird. Der Standard ist 0 Prozent.

    :literal:`1` protokolliert jede Entscheidung mit :literal:`allow`,
    :literal:`0.01` etwa eine von hundert. Diese Ereignisse haben die
    Logstufe :literal:`info`; die Standard-Logkonfiguration von TYPO3
    schreibt nur Warnungen und höhere Stufen. Siehe
    :ref:`admin-auditing-routing`.

    Beispiel: :php:`'allowedSampleRate' => 0.01`.

.. confval:: logging.hostMode
    :name: logging-hostMode
    :type: string
    :default: 'hash'

    Erlaubte Werte: :literal:`hash` und :literal:`plain`.

    :literal:`hash` pseudonymisiert den Host mit dem konfigurierten
    HMAC-Schlüssel. Ohne Schlüssel entfällt der Host. :literal:`plain`
    protokolliert den kanonischen Host im Klartext und ist bewusst zu wählen.
    Pfade, Querys und vollständige URLs entfallen in beiden Modi.

    Beispiel: :php:`'hostMode' => 'plain'`.

.. confval:: logging.hostHmacKeyEnv
    :name: logging-hostHmacKeyEnv
    :type: string|null
    :default: null

    Name einer echten Umgebungsvariablen des Prozesses, die den
    HMAC-Schlüssel enthält. Der Name besteht aus ASCII-Buchstaben,
    Ziffern und Unterstrichen, beginnt mit einem Buchstaben oder
    Unterstrich und enthält höchstens 128 Zeichen. Der Schlüssel selbst
    darf nicht Teil eines Policy-Arrays oder einer Anfrage sein. Einen langen
    Zufallswert verwenden, zum Beispiel aus :literal:`openssl rand -hex 32`.
    Wer den Schlüssel erraten kann, findet auch die Hosts heraus.

    Alle Server einer Website brauchen denselben Schlüssel, sonst haben ihre
    Logs verschiedene Pseudonyme für denselben Host. Zum Vergleich gibt
    :literal:`http-guard:config-check` den :literal:`hostKeyFingerprint` aus:
    die ersten 8 Zeichen eines Hashes, der vom Schlüssel abhängt, oder
    :literal:`null` ohne Schlüssel. Der Befehl liest die Umgebung der
    Kommandozeile. Die von PHP-FPM kann abweichen.

    Mit :literal:`logging.hostMode` :literal:`hash` enthält das Ereignisfeld
    :literal:`host` den HMAC-SHA256 des kanonischen Hostnamens. Eine nicht
    gesetzte oder leere Variable wirkt wie ein fehlender Schlüssel:
    Ereignisse enthalten dann kein Feld :literal:`host`. Die Zuordnung
    gehashter Hosts beschreibt :ref:`admin-auditing-hosts`.

    HTTP Guard liest die Variable mit :php:`getenv($name, true)`, also
    nur aus der Umgebung des PHP-Prozesses. PHP-FPM gibt sie an die
    Prozesse eines Pools nur mit einer Zeile :literal:`env[…]` oder mit
    :literal:`clear_env = no` in der Poolkonfiguration weiter; Werte, die
    der Webserver mit jeder Anfrage übergibt, werden nicht gelesen. Siehe
    :ref:`admin-setup-hmac`.

    Beispiel: :php:`'hostHmacKeyEnv' => 'HTTP_GUARD_LOG_HMAC_KEY'`.

.. confval:: logging.denyRateLimitPerMinute
    :name: logging-denyRateLimitPerMinute
    :type: integer
    :default: 60

    Bereich: 1 bis 10000. Begrenzt die Rate der Logereignisse für
    Ablehnungen, nie die Durchsetzung der Policy. Das Ereignisformat
    beschreibt :ref:`operations-events`.

    Das Limit gilt für alle Ereignisse außer :literal:`allow` innerhalb von 60
    Sekunden in einem PHP-Prozess. Mit PHP-FPM beginnt die Zählung bei jedem
    Webaufruf neu; das Limit begrenzt deshalb die Ereignisse eines einzelnen
    Webaufrufs oder eines langlebigen Workers und nicht die des gesamten
    Servers.

    Ereignisse, die das Limit verwirft, werden im Speicher des
    PHP-Prozesses weiterhin gezählt, HTTP Guard stellt diese Zähler aber
    nicht bereit; siehe :ref:`operations-events-counters`.

    Beispiel: :php:`'denyRateLimitPerMinute' => 120`.
