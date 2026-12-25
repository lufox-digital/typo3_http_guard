.. _admin-auditing:

=====================================
Auditing mit Entscheidungsereignissen
=====================================

HTTP Guard protokolliert seine Entscheidungen über ausgehende Anfragen
als Entscheidungsereignisse: Ablehnungen bis zu einer Grenze je Minute,
erlaubte Anfragen nur als Stichprobe, deren Anteil konfigurierbar ist.
Dieses Kapitel zeigt, wie diese Ereignisse gesammelt werden, wie sich
gehashte Hostnamen zuordnen lassen, wie typische Auditfragen mit
Standardwerkzeugen beantwortet werden und was die Daten nicht belegen
können. Die Feldreferenz ist :ref:`operations-events`. Alle Befehle wurden
mit Logdateien ausgeführt, die HTTP Guard geschrieben hat;
:ref:`admin-guide` nennt die Versionen.

Einen Überblick ohne Kommandozeile gibt die :ref:`control-center`: Sie zählt
jede Entscheidung nach Stunde, Extension und Ziel, bewahrt aber kein einzelnes
Ereignis auf.

.. contents:: Auf dieser Seite
    :local:

.. _admin-auditing-routing:

Ereignisse sammeln
==================

Die Ereignisse gehen an das Logging-Framework von TYPO3 unter der
Komponente :literal:`Netresearch.HttpGuard`. Ablehnungen haben die Stufe
:literal:`warning`, Entscheidungen mit :literal:`allow` die Stufe
:literal:`info`.

Mit der Standard-Logkonfiguration von TYPO3 stehen Warnungen zusammen mit
allen anderen TYPO3-Meldungen in :file:`var/log/typo3_<hash>.log`.
Entscheidungen mit :literal:`allow` werden dort verworfen, weil der
Standard-Writer erst ab der Stufe :literal:`warning` schreibt.

Diese Pfade sind die eines Composer-Projekts. Eine klassische Installation
schreibt ihre Logdateien nach :file:`typo3temp/var/log/` statt nach
:file:`var/log/` und startet TYPO3-Befehle meist mit
:literal:`php typo3/sysext/core/bin/typo3` statt mit
:literal:`vendor/bin/typo3`; die Befehle dieses Kapitels entsprechend
anpassen.

Die folgende Konfiguration schreibt alle Entscheidungsereignisse in eine
eigene Datei. Sie gehört in :file:`config/system/additional.php`, in
einer klassischen Installation in :file:`typo3conf/system/additional.php`.
Existiert die Datei bereits, beim Anfügen die Zeilen :literal:`<?php` und
:php:`declare(strict_types=1);` weglassen; siehe :ref:`configuration`.

.. code-block:: php
    :caption: Entscheidungsereignisse nach var/log/typo3_http_guard_<hash>.log leiten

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

Entscheidungen mit :literal:`allow` erscheinen nur, wenn
:literal:`logging.allowedSampleRate` größer als 0 ist. Jeder andere
Log-Writer von TYPO3 lässt sich auf dieselbe Weise verwenden, zum
Beispiel ein Syslog-Writer, der ein zentrales Logsystem beliefert. Bei
Installationen mit mehreren Servern die Ereignisse zentral sammeln: Jeder
Server kennt nur seine eigenen Anfragen.

Um die Ereignisse über HTTP an einen Logserver zu senden, ist ein File-Writer
mit einem Log-Shipper vorzuziehen, der die Datei liest. Bei einem Log-Writer,
der seine Einträge selbst sendet, wartet jeder Eintrag auf die Antwort des
Logservers: Ohne kurze Zeitlimits kann ein Logserver, der nicht antwortet, die
Website anhalten. Ein solcher Writer ist außerdem ein Client wie jeder andere,
also beurteilt die Policy seine Anfragen. Ein gewöhnlicher Client erreicht im
Modus :literal:`enforce` keinen internen Logserver; der Writer braucht einen
gebundenen Client oder ein Protokoll, das kein HTTP verwendet. Lehnt die Policy
den Logserver ab, kann nur ein zweiter Log-Writer das zeigen, zum Beispiel eine
Datei: Der Guard protokolliert eine solche Ablehnung je Minute.
:ref:`api-nested-requests-send` zeigt einen Writer und die nötigen Limits. Die
Adresse zuerst mit :literal:`http-guard:policy-check` prüfen.

Der Benutzer des Webservers und der Benutzer der Kommandozeile müssen
beide in die Logdatei schreiben können, auch wenn ein Befehl oder die
Logrotation die Datei zuerst anlegt. Kann TYPO3 die Datei nicht öffnen,
entscheidet der Guard wie sonst, aber das Ereignis geht verloren; beim nächsten
Ereignis versucht es TYPO3 erneut. Kein Befehl meldet das. Das Log deshalb nach
jeder Änderung seiner Konfiguration prüfen: über die Website eine verbotene
Anfrage auslösen und ihr Ereignis suchen; siehe
:ref:`developer-testing-staging`. Versionen bis 0.1.5 stoppen stattdessen TYPO3;
siehe :ref:`security-versions`.

.. _admin-auditing-hosts:

Gehashte Hostnamen zuordnen
===========================

Mit :literal:`logging.hostMode` :literal:`hash` enthält das Feld
:literal:`host` den HMAC-SHA256 des kanonischen Hostnamens, berechnet mit
dem Wert der Umgebungsvariablen aus :literal:`logging.hostHmacKeyEnv`.
Derselbe Host ergibt immer denselben Wert, sodass sich Ereignisse
gruppieren lassen, ohne den Namen zu speichern.

Um festzustellen, ob ein Ereignis zu einem bekannten Host gehört, den
Wert für diesen Host mit demselben Schlüssel berechnen. Den Schlüssel
dazu zuerst aus der Secret-Verwaltung in die Shell laden und
exportieren. :literal:`read -rs` wartet auf die Eingabe des Schlüssels,
zeigt ihn nicht an und schreibt ihn nicht in den Befehlsverlauf der
Shell:

.. code-block:: bash
    :caption: Den Schlüssel in die Shell laden

    read -rs HTTP_GUARD_LOG_HMAC_KEY && export HTTP_GUARD_LOG_HMAC_KEY

Danach den Hash berechnen:

.. code-block:: bash
    :caption: Den Hash eines bekannten Hostnamens berechnen

    printf '%s' 'erp.internal.example' | openssl dgst -sha256 -hmac "${HTTP_GUARD_LOG_HMAC_KEY:?is not set}"

    php -r 'echo hash_hmac("sha256", "erp.internal.example", getenv("HTTP_GUARD_LOG_HMAC_KEY") ?: throw new RuntimeException("HTTP_GUARD_LOG_HMAC_KEY is not set")), PHP_EOL;'

Beide Hashberechnungen brechen mit einem Fehler ab, wenn die Variable
leer oder nicht gesetzt ist. Ohne diese Prüfung würden sie einen mit
leerem Schlüssel berechneten Hash ausgeben. Die Extension protokolliert einen
solchen Wert nie, weil sie ohne Schlüssel kein Feld :literal:`host`
schreibt; das Ergebnis würde also zu keinem Ereignis passen. Die
Variante mit :literal:`openssl` übergibt den Schlüssel als
Kommandozeilenargument, das andere Benutzer der Maschine während der
Laufzeit in der Prozessliste sehen können; auf einer gemeinsam genutzten
Maschine die PHP-Variante verwenden.

Die kanonische Form des Hosts verwenden: Kleinbuchstaben, ohne
abschließenden Punkt und bei IPv6 ohne eckige Klammern.
:literal:`EXAMPLE.org.` wird als :literal:`example.org` gehasht, eine
IP-Adresse als ihr kanonischer Text. Der Port gehört nicht zum Hash; er
ist ein eigenes Feld.

*   Wer den Schlüssel kennt, kann vermutete Hostnamen mit dem Log
    abgleichen. Den Schlüssel wie Zugangsdaten schützen.
*   Ein neuer Schlüssel erzeugt neue Werte. Den alten Schlüssel
    aufbewahren, solange alte Ereignisse zugeordnet werden müssen.
*   Ohne lesbaren Schlüssel enthalten die Ereignisse kein Feld
    :literal:`host`. Der Schlüssel wird aus der Umgebung des PHP-Prozesses
    gelesen, nicht aus Werten, die der Webserver mit jeder Anfrage
    übergibt; siehe :ref:`admin-setup-hmac`. Nach jeder Änderung an
    der Konfiguration des Webservers oder von PHP-FPM ein Ereignis aus
    einem echten Webaufruf prüfen.

.. _admin-auditing-analysis:

Auditfragen beantworten
=======================

Die Beispiele lesen die Datei aus dem Routing-Beispiel. Der erste Befehl
extrahiert die JSON-Daten jedes Ereignisses; die übrigen verwenden sie
weiter.

.. code-block:: bash
    :caption: Die Ereignisdaten als JSON-Zeilen extrahieren

    sed -n 's/^.*Outbound HTTP policy decision - //p' var/log/typo3_http_guard_*.log > events.jsonl

.. code-block:: bash
    :caption: Wie viele Entscheidungen welcher Art gab es?

    jq -r '[.decision, (.reasonCode // "-"), (.profileId // "-")] | @tsv' events.jsonl \
        | sort | uniq -c | sort -rn

.. code-block:: bash
    :caption: Welche Hosts wurden am häufigsten abgelehnt, und warum?

    jq -r 'select(.decision != "allow" and .host != null) | [.host, .reasonCode] | @tsv' events.jsonl \
        | sort | uniq -c | sort -rn | head

Bei einem abgelehnten Redirect ist der Host der Server, der ihn gesendet hat,
nicht das Ziel des Redirects. In Versionen bis 0.1.5 enthalten Ereignisse zu
Redirects, Anfrageoptionen, einem Proxy und dem Transport bei HTTP-Anfragen
keinen Host und fehlen in dieser Liste; siehe :ref:`operations-events-missing`.

.. code-block:: bash
    :caption: Wie viele Ablehnungen gab es pro Stunde?

    jq -r 'select(.decision == "deny") | .time[0:13]' events.jsonl | sort | uniq -c

.. code-block:: bash
    :caption: Hat etwas versucht, eine Cloud-Metadatenadresse zu erreichen?

    jq -c 'select(.addressClass == "metadata_hard_deny" or .addressClass == "platform_hard_deny")
        | {time, decision, reasonCode, addressClass, host, port}' events.jsonl

Die beiden Adressklassen umfassen die Metadatenadressen
:literal:`169.254.169.254`, :literal:`fd00:ec2::254` und
:literal:`100.100.100.200` sowie die Plattformadresse
:literal:`168.63.129.16`; siehe :ref:`operations-events-address-classes`.
Die Abfrage findet nicht jeden Versuch:

*   Ein Hostname mit mehreren Adressen wird mit der Adressklasse
    :literal:`mixed` protokolliert, wenn eine Metadatenadresse neben einer
    Adresse einer anderen Klasse steht.
*   Im Modus :literal:`enforce` wird ein Redirect, der von einer
    RequestFactory-Anfrage zu einer Metadatenadresse führt, wie jeder
    Redirect auf einen anderen Origin mit :literal:`redirect_forbidden`
    abgelehnt, bevor das Ziel bewertet wird. Das Ereignis nennt den Server,
    der den Redirect gesendet hat, und hat die Adressklasse
    :literal:`unknown`.
*   Ein gebundener Client folgt keinen Redirects: Er gibt die
    Redirect-Antwort an den aufrufenden Code zurück. Ruft der Code das
    Redirect-Ziel über denselben Client auf, wird die Anfrage mit
    :literal:`endpoint_mismatch` abgelehnt, bevor das Ziel aufgelöst
    wird. Das Ereignis enthält den Host und hat die Adressklasse
    :literal:`unknown`.

Die folgende Abfrage listet diese Ereignisse auf. Bei
:literal:`redirect_forbidden` zeigt das Log nicht, ob eine Metadatenadresse
beteiligt war. Bei :literal:`endpoint_mismatch` den Host mit den
Metadatenadressen vergleichen, auch in der Form
:literal:`::ffff:169.254.169.254`, gehasht wie unter
:ref:`admin-auditing-hosts` beschrieben. Diese Ereignisse gesondert prüfen.

.. code-block:: bash
    :caption: Ablehnungen mit gemischten Adressklassen, abgelehnte Redirects und Profilabweichungen

    jq -c 'select(.addressClass == "mixed" or .reasonCode == "redirect_forbidden"
            or .reasonCode == "endpoint_mismatch")
        | {time, decision, reasonCode, addressClass, host, port}' events.jsonl

.. code-block:: bash
    :caption: Welche Endpunktprofile werden verwendet?

    jq -r 'select(.decision == "allow" and .profileId != null) | .profileId' events.jsonl \
        | sort | uniq -c | sort -rn

Einfache Zählungen gelingen auch ohne :literal:`jq` direkt in der
Logdatei:

.. code-block:: bash
    :caption: Zählungen mit grep und awk

    grep -c '"decision":"deny"' var/log/typo3_http_guard_*.log

    grep -o '"reasonCode":"[a-z_]*"' var/log/typo3_http_guard_*.log | sort | uniq -c | sort -rn

    awk -F'[][]' '/Netresearch.HttpGuard/ { count[$2]++ } END { for (level in count) print count[level], level }' \
        var/log/typo3_http_guard_*.log

Für die Alarmierung im Logsystem die Ereignisse mit
:literal:`"decision":"deny"` je Zeitintervall zählen und ab einem
Schwellwert alarmieren, der zur Installation passt. Ereignisse mit
:literal:`metadata_hard_deny` oder :literal:`platform_hard_deny`
verdienen einen eigenen Alarm: Keine legitime TYPO3-Funktion ruft diese
Adressen auf. Ein solcher Alarm erfasst die oben beschriebenen Fälle
nicht; sie gehen nur in die Zählung der Ablehnungen ein.

Ein Lauf von :literal:`http-guard:policy-check` protokolliert dasselbe Ereignis
wie eine echte Anfrage, ohne Kennzeichnung; siehe
:ref:`operations-cli-policy-check`. Die Prüfung der Metadatenadresse in der
Release-Pipeline aus :ref:`developer-testing-pipeline` protokolliert deshalb
bei jedem Deployment :literal:`metadata_hard_deny`, wenn die Pipeline in das
überwachte Log schreibt. Diese Läufe über den Zeitpunkt des Deployments von
den Alarmen ausnehmen oder die Prüfungen dort ausführen, wo ihr Log keine
Alarme auslöst.

.. _admin-auditing-caller:

Den aufrufenden Code finden
===========================

Ein Ereignis nennt weder die Extension noch die Klasse, von der die Anfrage
stammt. Für die Dauer einer Analyse kann TYPO3 den Aufrufstapel an die
Ablehnungen anhängen. Dazu diese Zeilen an die
:file:`config/system/additional.php` anfügen; existiert die Datei bereits,
die Zeilen :literal:`<?php` und :php:`declare(strict_types=1);` weglassen:

.. code-block:: php
    :caption: config/system/additional.php: Aufrufstapel für Ablehnungen

    <?php

    declare(strict_types=1);

    // Nur für die Dauer einer Analyse: den Aufrufstapel an jede Ablehnung anhängen.
    // Er enthält Dateien, Zeilen, Klassen und Funktionen, aber keine Argumente.
    $GLOBALS['TYPO3_CONF_VARS']['LOG']['Netresearch']['HttpGuard']['processorConfiguration'] = [
        \Psr\Log\LogLevel::WARNING => [
            \TYPO3\CMS\Core\Log\Processor\IntrospectionProcessor::class => ['appendFullBackTrace' => true],
        ],
    ];

Der folgende Befehl listet dann die Ablehnungen der aktuellen Policy auf: die
Zahl der Ereignisse, die Entscheidung, den Ursachencode, den Host, den Port
und die erste Datei außerhalb von HTTP Guard, Guzzle und den HTTP-Klassen von
TYPO3:

.. code-block:: bash
    :caption: Welcher Code hat die abgelehnten Anfragen gesendet?

    REV=$(vendor/bin/typo3 http-guard:config-check | jq -r .policyRevision)
    sed -n 's/^.*Outbound HTTP policy decision - //p' var/log/typo3_*.log \
        | jq -r --arg rev "$REV" '
            select(.policyRevision == $rev and .decision != "allow")
            | [.decision, .reasonCode, (.host // "-"), (.port // "-"),
               ([.backtrace[]? | select(.file) | select(.file
                   | test("/(netresearch/nr-http-guard|nr_http_guard|guzzlehttp|(cms-core|core)/Classes/(Http|Log|Utility)|cache/code/di)/") | not)
                 | "\(.file):\(.line)"] | first // "-")] | @tsv' \
        | sort | uniq -c | sort -rn

Er liest das Standardlog von TYPO3 und die eigene Datei aus
:ref:`admin-auditing-routing`. Ein Beispielergebnis zeigt
:ref:`admin-setup-evaluate`. Ein Lauf von :literal:`http-guard:policy-check`
erscheint mit einer Datei der Symfony Console.

Mit dem Aufrufstapel belegt ein Ereignis mehrere Kilobyte. Die Zeilen nach
der Analyse wieder entfernen.

.. _admin-auditing-revision:

Die aktive Policy überprüfen
============================

Jedes Ereignis und die erfolgreiche Ausgabe von :literal:`doctor`,
:literal:`config-check`, :literal:`policy-check` und
:literal:`connection-check` enthalten die
:literal:`policyRevision`. Alle Server und Worker eines Releases müssen
denselben Wert melden.

.. code-block:: bash
    :caption: Revisionen in den Ereignissen und auf diesem Server

    jq -r '.policyRevision' events.jsonl | sort | uniq -c

    vendor/bin/typo3 http-guard:config-check | jq -r '.policyRevision'

Ereignisse aus der Zeit vor dem Deployment tragen noch die alte Revision; nur
die späteren vergleichen. Mehr als eine Revision bedeutet dann, dass ein Server
nicht aktualisiert wurde, dass ein langlebiger Worker noch die alte
Policy hält oder dass die Server nicht dieselbe Policydatei verwenden.
Einen Server oder Worker, der eine alte Revision meldet, neu starten.
Melden zwei Server nach einem Neustart weiterhin verschiedene
Revisionen, sind ihre Policydateien zu vergleichen: Die Reihenfolge der Felder
innerhalb eines Endpunktprofils und die Schreibweise von :literal:`expiresAt`
ändern die Revision; siehe :ref:`configuration-schema`. Die Revision
ändert sich mit jeder Änderung der Policy und mit jeder Änderung der
Adressregeln, die mit der Extension ausgeliefert werden.

.. _admin-auditing-retention:

Aufbewahrung und Datenschutz
============================

Ein Entscheidungsereignis enthält die Zeit, die Entscheidung, die
Ursache, die Profil-ID, die Policyrevision, die Adressklasse, das Schema,
den Port und je nach Konfiguration einen gehashten Hostnamen oder einen
Hostnamen im Klartext. Es enthält keinen URL-Pfad, keine Query, keine
Header, keinen Body, keine Zugangsdaten, keine aufgelöste IP-Adresse und
keine Angabe zu der Person, die die Anfrage als Besucher oder
Backend-Benutzer ausgelöst hat.

*   Der File-Writer von TYPO3 ergänzt in jeder Zeile seine eigene
    Request-ID. Sie fasst die Ereignisse eines Webaufrufs zusammen, wird
    von HTTP Guard aber nicht mit einer Person verknüpft.
*   Hostnamen können schutzwürdig sein, zum Beispiel Namen interner
    Systeme oder von Geschäftspartnern. Deshalb ist :literal:`hash` der
    Standardwert.
*   Die Aufbewahrungsfrist nach der Logging-Richtlinie der Organisation
    festlegen. HTTP Guard rotiert und löscht keine Logdateien; die
    Rotation im Logsystem oder im Betriebssystem konfigurieren.
*   Den Lesezugriff auf die Logdateien und auf den HMAC-Schlüssel
    einschränken.

.. _admin-auditing-limits:

Was die Daten nicht belegen
===========================

*   **Nicht jede Anfrage erscheint.** Entscheidungen mit
    :literal:`allow` werden nur als Stichprobe protokolliert, die Zahl
    der übrigen Ereignisse ist je PHP-Prozess begrenzt, und ein
    Log-Writer, der beim Schreiben fehlschlägt, verliert Ereignisse, ohne
    die Entscheidung zu beeinflussen.
*   **Nur geschützte Pfade erscheinen.** Verbindungen, die den
    HTTP-Client von TYPO3 umgehen, hinterlassen kein Ereignis; siehe
    :ref:`security-coverage`.
*   :literal:`allow` **bedeutet nicht Erfolg.** Es besagt, dass die
    Policy den Versuch erlaubt hat, nicht dass das Ziel geantwortet hat.
*   **Kein Aufrufer.** Ein Ereignis nennt weder die Extension noch die
    Klasse noch den Benutzer, von dem die Anfrage stammt. Für eine Analyse
    kann TYPO3 den aufrufenden Code ergänzen; siehe
    :ref:`admin-auditing-caller`. Die :ref:`control-center` leitet die Extension
    aus dem Aufrufstapel ab.
*   **Keine vollständigen Summen.** Wegen der Stichprobe und der
    Ratenbegrenzung ist die Zahl der Logeinträge nicht die Zahl der
    Entscheidungen. Für die Schaltzentrale gelten beide nicht, aber auch ihre
    Zahlen sind eine Untergrenze; siehe :ref:`control-center-scope`.
*   **Kein Manipulationsschutz.** Die Ereignisse sind gewöhnliche
    Logeinträge. Verlangen Auditanforderungen mehr, müssen die
    Ereignisse an ein System mit eigenem Integritätsschutz weitergeleitet
    werden.
