.. _operations:

=======
Betrieb
=======

.. _operations-diagnostics:

Diagnosebefehle
==============

Alle Befehle schreiben JSON. :literal:`config-check`, :literal:`doctor`
und :literal:`legacy-report` senden weder Ziel-HTTP noch DNS-Anfragen.
:literal:`policy-check` darf DNS verwenden, sendet jedoch kein Ziel-HTTP.
Mit :literal:`--no-dns` bleibt auch dieser Befehl offline.

.. code-block:: bash
    :caption: Composer-Projekt; für klassische Projekte CLI-Pfad ersetzen

    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor
    vendor/bin/typo3 http-guard:legacy-report
    vendor/bin/typo3 http-guard:policy-check https://www.example.org --no-dns
    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443 --endpoint erp-orders

.. list-table:: Diagnose und Bedeutung
    :header-rows: 1

    * - Befehl
      - Ergebnis
    * - :literal:`config-check`
      - Schema, Modus, Stelle und Revision der Policy, Fingerabdruck des
        :ref:`Keys für Hosts <configuration-logging>`, Anzahl der Endpunkt- und
        Verbindungsprofile und :ref:`Warnungen <operations-warnings>`; bei einer
        ungültigen Policy jeder Fehler.
    * - :literal:`doctor`
      - Tatsächliche Versionen, Registry, cURL, Proxyvariablennamen und
        deklarierte Abdeckung, dieselben Warnungen und eine Prüfung der
        :ref:`HTTP-Einstellungen von TYPO3 <operations-http-settings>`.
        :literal:`protected` gilt nur im unterstützten Enforce-Modus und nur,
        wenn kein Proxy und keine Einstellung jede Anfrage scheitern lässt. Die
        Clients der Client-Factory von TYPO3 müssen außerdem die Handler des
        Guards enthalten, und TYPO3 muss seinen Service-Container aus den
        aktuellen Dateien gebaut haben; siehe :ref:`installation-update`.
    * - :literal:`legacy-report`
      - Bestandsaufnahme bisheriger HTTP-Kontexte, Hostlisten und Optionen.
        Erzeugt weder Profile noch automatische Freigaben.
    * - :literal:`policy-check <url>`
      - Aktuelle diagnostische Bewertung als GET, optional mit benanntem
        Profil. Keine übertragbare Grant-/Transportberechtigung. Die
        HTTP-Einstellung :literal:`force_ip_resolve` von TYPO3 gilt wie für jede
        Anfrage.
        :literal:`decision` ist :literal:`allow`, :literal:`deny`, im
        Beobachtungsmodus :literal:`would_deny` oder :literal:`unverifiable`,
        wenn sich die Adressen oder der Transport nicht überprüfen lassen. Ein
        fehlendes Profil ist in jedem Modus :literal:`deny`, weil kein Modus
        einen Client dafür erzeugt.

.. list-table:: Verwendete Exitcodes
    :header-rows: 1

    * - Code
      - Bedeutung
    * - 0
      - Erfolgreiche Prüfung beziehungsweise erlaubte Policyentscheidung.
        :literal:`config-check` allein sagt nichts über geschützten Versand.
    * - 2
      - Ablehnung durch die Policy, auch in einem Modus, der sie nur meldet,
        oder bei :literal:`doctor` ausdrücklich ungeschützter Modus.
    * - 3
      - Ungültige Konfiguration/Registry, nicht unterstützter Transport/Proxy
        oder, bei :literal:`doctor`, HTTP-Einstellungen, mit denen jede Anfrage
        scheitert. Die Policy wird nicht stillschweigend abgeschaltet.
    * - 4
      - Auflösung nicht überprüfbar, beispielsweise ein DNS-Host ohne
        statischen Eintrag bei :literal:`policy-check --no-dns`.
    * - 5
      - :literal:`config-check` und :literal:`doctor` mit
        :literal:`--fail-on-warning`: Die Prüfung war erfolgreich, aber es gibt
        eine Warnung.

Die genaue JSON-Nutzlast bleibt maßgeblich: :literal:`httpSent=false`
bedeutet, dass der Diagnosebefehl kein Ziel-HTTP gesendet hat, nicht dass
eine Anwendung später automatisch geschützt ist.

.. _operations-warnings:

Eine Policy vor dem Deployment prüfen
-------------------------------------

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
      - Widersprüche in einem Profil, jeweils mit der Option und dem Grund. Das
        Profil kann nichts senden, weil seine Netze abgelehnt werden oder die
        Adresse seines Hosts nicht enthalten, oder es läuft vor der Warnung zu
        seiner Prüfung ab. Ein Name, den nur DNS auflöst, wird nicht geprüft.
    * - :literal:`misplacedPolicies`
      - Stellen unter :php:`$GLOBALS['TYPO3_CONF_VARS']`, die HTTP Guard nicht
        liest, obwohl dort Optionen einer Policy unter dem Namen der Extension
        oder einem ähnlichen stehen.
    * - :literal:`refusedHttpSettings`
      - Nur bei :literal:`doctor`: HTTP-Einstellungen von TYPO3, mit denen im
        Modus :literal:`enforce` jede Anfrage scheitert, siehe
        :ref:`operations-http-settings`.
    * - :literal:`tlsVerificationPolicyNotRequired`
      - :literal:`tls.requireVerification` ist :literal:`false`, das ist die
        Voreinstellung.

Mit der Option :literal:`--fail-on-warning` enden beide Befehle mit Exitcode 5
statt 0, wenn es eine Warnung gibt. Der Name einer Warnung beschränkt die Option
auf diese, und die Option lässt sich wiederholen. Andere Exitcodes bleiben, wie
sie sind.

.. code-block:: bash
    :caption: Bei jeder Warnung anhalten oder nur bei ablaufenden Profilen

    vendor/bin/typo3 http-guard:config-check --fail-on-warning
    vendor/bin/typo3 http-guard:config-check \
        --fail-on-warning=expiredEndpoints --fail-on-warning=expiringEndpoints

.. _operations-http-settings:

Die HTTP-Einstellungen von TYPO3 prüfen
---------------------------------------

TYPO3 wendet die Einstellungen in :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']` auf
jede Anfrage an. Einige davon lehnt HTTP Guard oder Guzzle ab, zum Beispiel
:literal:`debug`, :literal:`stream`, einen Proxy, eine unbekannte Option oder
einen Wert von :literal:`allow_redirects.max` über :literal:`redirects.max` der
Policy. Die Liste steht unter :ref:`api-refused-options`. Jede Anfrage, die eine
solche Einstellung nicht überschreibt, scheitert.

:literal:`doctor` lässt die Einstellungen dieselben Prüfungen durchlaufen wie
eine Anfrage, sendet aber nichts. Im Modus :literal:`enforce` endet der Befehl
mit Exitcode 3, wenn eine Einstellung abgelehnt wird. :literal:`reasonCode` ist
der Grund, aus dem HTTP Guard die Anfragen ablehnt, und :literal:`message` nennt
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

.. _operations-invalid-configuration:

Die Ursache von configuration_invalid finden
--------------------------------------------

Eine ungültige Policy oder Registrierung stoppt TYPO3 mit einer Exception. Ihre
Meldung nennt die Ursache und was erwartet wird. Sie steht im TYPO3-Log, und die
Befehle von oben und :ref:`http-guard:connection-check
<connections-operations-diagnostics>` geben sie als :literal:`message` aus:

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

Die Meldung nennt bis zu drei Fehler einer Policy. Alle diese Befehle außer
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
nicht aufrufbar ist, oder die Klasse oder den Service einer anderen Extension,
die an die Stelle der Request-Factory von TYPO3 treten.

:literal:`allowedCidrs#2` ist der zweite Eintrag der Liste. Auch statische
Hosts, Profile mit ungültiger ID und unbekannte Schlüssel, die nicht wie der
Name einer Option aussehen, werden mit ihrer Position genannt, weil sie einen
Wert enthalten könnten. Außer den Namen von Optionen, Profilen, Handlern,
Klassen und Services wiederholen die Texte nichts aus der Konfiguration.

Clients von Endpunktprofilen und von Public Fetch prüfen außerdem die
Reihenfolge ihrer Handler, wenn sie erzeugt werden. Zählt eine Meldung diese
Handler auf, steht einer davon an einer falschen Stelle, zum Beispiel weil eine
andere Extension den Service :php:`GuzzleClientFactory` von TYPO3 dekoriert und
am Ende einen Handler anfügt. Die Befehle erzeugen keinen Client und zeigen das
nicht.

.. _operations-recovery:

TYPO3 startet nach einer Policy-Änderung nicht
----------------------------------------------

Bei einer ungültigen Policy oder Registrierung enden das Frontend, das Backend
und die meisten Befehle mit einem Fehler. Der Browser zeigt "Oops, an error
occurred!", die Kommandozeile die Meldung der Exception. Die Diagnosebefehle von
HTTP Guard und :literal:`cache:flush` starten trotzdem, auch unter einem
abgekürzten Namen wie :literal:`http-guard:doc`. Dort wird jede Anfrage der
Clients von TYPO3 und jede Anfrage und Verbindung der Clients von HTTP Guard mit
:literal:`configuration_invalid` abgelehnt.

1. :literal:`http-guard:config-check` ausführen. Der Eintrag
   :literal:`message` nennt die Ursache, siehe
   :ref:`operations-invalid-configuration`.
2. Die Ursache beheben und den Befehl wiederholen, bis er mit Exitcode 0 endet.
3. :literal:`cache:flush` ausführen. Vor der Korrektur leert der Befehl die
   Caches ebenfalls, endet dann aber mit Exitcode 1 und der Meldung, damit ein
   Deployment anhält.

Ohne Kommandozeile die Meldung im TYPO3-Log lesen und die Datei mit der Policy
ersetzen, zum Beispiel per SFTP oder mit einem neuen Deployment. Das
Installationstool zeigt und ändert die Policy nicht. Es öffnet sich, aber seine
Funktionen, die die Extensions laden, wie das Leeren der Caches, enden mit
demselben Fehler.

Lässt sich die Policy nicht sofort korrigieren, ersetzt eine leere Policy am
Ende von :file:`config/system/additional.php` die ganze Policy. Dann gelten die
Standardwerte, und Anfragen an öffentliche Ziele bleiben möglich und geschützt:

.. code-block:: php
    :caption: Notfall-Policy ohne jede Option

    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [];

Auch mit der Policy :php:`['mode' => 'disabled']` startet TYPO3, sie schützt
aber nichts. Keine der beiden enthält ein Profil, deshalb scheitert jeder
Client, der an eines gebunden ist, mit :literal:`grant_invalid`. Keine hilft, wenn die
Meldung einen Handler oder eine Klasse einer anderen Extension nennt, denn
diese stoppen TYPO3 in jedem Modus.

.. _operations-rollout:

Einführung im Betreiberprojekt
==============================

1. Ausgehende HTTP-Pfade inventarisieren: Core RequestFactory, gebundene
   PSR-18-Clients, Vault, fremde SDKs, direkte Guzzle-/cURL-Aufrufe und frühe
   Bootstrap-Verbindungen. Jeden Pfad seiner tatsächlichen Integration
   zuordnen.
2. In Staging die Schema-, Registry-, Legacy- und Transportdiagnose
   ausführen. Core-Kontexte und vorhandene Restriktionen prüfen.
3. Bei Bedarf ausdrücklich :literal:`observe` einsetzen. Beobachtungen
   dienen der Untersuchung; beobachtete Anfragen werden nicht automatisch
   zu erlaubten Profilen. Der Modus bietet keine erzwungene Pin-Bindung.
4. Interne Integrationen einzeln begründen. Exakte Origins, Methoden,
   Verantwortliche, enge Netze und geeignete Ablaufzeiten setzen. Clients
   im vertrauenswürdigen Servicecode fest an Profile binden.
5. In einem kontrollierten Pilot :literal:`enforce` aktivieren. Zulässige
   und unzulässige Ziele, Redirects, Abbrüche, OAuth-Legs und Logredaktion
   mit tatsächlichen Zielzählern prüfen.
6. Policy, Paketstand, Dependency-Lock und Nachweise zusammen freigeben.

Die Lieferung enthält technische Nachweise und reproduzierbare Fixtures.
Eine unabhängige menschliche Sicherheitsprüfung und ein Pilot mit den
tatsächlichen Betreiber-Endpunkten sind dadurch nicht ersetzt.

.. _operations-changes:

Policy ändern oder widerrufen
============================

Konfiguration, Registry, Engine und Clients besitzen einen unveränderlichen
Stand. Nach Änderungen sind TYPO3-System-/DI-Caches neu aufzubauen und
langlebige Worker kontrolliert neu zu starten. Alte Clients übernehmen keine
neue Policy allein durch eine Dateiänderung. Für einen sofort erforderlichen
operativen Stopp zusätzlich den betroffenen Worker oder Netzwerkpfad
beenden; ein bereits laufender Transfer wird nicht nachträglich als
widerrufen dargestellt.

:literal:`expiresAt` wird bei jedem neuen Versuch unmittelbar vor dem
nativen Verbindungsstart erneut geprüft. :literal:`reviewAfter` löst
ausschließlich eine Warnung aus. Einen DNS-Memo-Cache zu leeren ersetzt
keinen Registry-/Client-Austausch.

.. _operations-logging:

Entscheidungsprotokolle
=======================

Die TYPO3-Integration schreibt über den Loggerkanal
:literal:`Netresearch.HttpGuard`. Der Reporter verwendet Ereignisversion 1
mit Zeitpunkt, Modus, Entscheidung, festem Reason-Code, Profil-ID,
Policyrevision, Adressklasse, Scheme, Port, Resolverquelle und einer
intern erzeugten Korrelations-ID. Ein Host kann gemäß
:ref:`configuration-logging` fehlen, als HMAC erscheinen oder ausdrücklich
im Klartext stehen. Die Profil-ID steht auch dann dort, wenn das Profil
abgelaufen ist.

Scheme, Host und Port nennen den Server der Anfrage; bei einem abgelehnten
Redirect ist das der Server, der ihn gesendet hat. Sie fehlen, wenn der Guard
die URL nicht lesen kann.

Bodies, Headers, Cookies, Zugangsdaten, Querys, vollständige URLs,
Zertifikat-/Key-Pfade und Requestobjekte gehören nicht zum Ereignisformat.
Die Korrelations-ID ist zufällig und stammt nicht aus einem eingehenden
Header. Alle Ereignisse, die eine Anfrage verursacht, tragen dieselbe ID, zum
Beispiel ihr :literal:`allow` und die spätere Ablehnung ihres Redirects. Ein
Redirect, dem gefolgt wird, ist eine eigene Anfrage mit eigener ID. Die ID hat
24 Hexadezimalziffern. Bei einer Anfrage, die ein Log-Writer sendet, während er
ein solches Ereignis schreibt, sind es 26, und eine ID mit 28 Ziffern gehört zu
einer Anfrage, die vielleicht eine von diesen ist, siehe :ref:`api-sdk-options`.

Für erlaubte Entscheidungen gilt standardmäßig keine Logstichprobe.
Ablehnungen werden pro Reporter und Zeitfenster gedrosselt; Zähler erfassen
weiterhin jede Entscheidung mit begrenzten Labels. Diese Zähler enden mit dem
PHP-Prozess: :php:`DecisionReporter::metrics()` gibt sie an Code desselben
Prozesses zurück, und eine Auswertung über längere Zeit braucht das Log.
Loggerfehler verändern die Autorisierung nicht. Lässt sich ein Log-Writer nicht
erzeugen, zum Beispiel weil seine Logdatei einem anderen Benutzer gehört, loggt
der Guard keine seiner Entscheidungen, und keine Meldung nennt die Ursache: Nach
der Einrichtung ist zu prüfen, ob ein abgelehnter Request einen Eintrag
hinterlässt. Eine Middleware zwischen den beiden Schichten des Guards, die
synchron auf den Request wartet, kann zwei Ereignisse für eine Ablehnung
verursachen.

Bei :literal:`observe` zeigt :literal:`would_deny` eine festgestellte
Policyverletzung. Dazu gehört eine Redirect-Antwort, die der Modus
:literal:`enforce` ablehnen würde: Sie wird mit :literal:`redirect_forbidden`
gemeldet. Ob er befolgt wird, bleibt Guzzle überlassen, das den Request
weiterhin beenden kann, etwa bei der Höchstzahl der Redirects. Ein folgender
Request wird für sich bewertet. Der Modus observe behält die Redirect-Vorgaben
von Guzzle und des TYPO3 Core; :ref:`security-redirects` beschreibt, was er
meldet, wo der Modus :literal:`enforce` andere Vorgaben setzt. Ebenso gehört
eine Anfrage dazu, die eine Middleware zwischen den beiden Handlern des Guards
so ändert, dass der Modus :literal:`enforce` sie ablehnt: ein anderer Origin
(:literal:`authority_mismatch`), ersetzte Optionen (:literal:`grant_invalid`)
oder eine Methode, ein Body oder ein Header, die Public Fetch nicht zulässt
(:literal:`option_forbidden`). Eine solche Anfrage wird einmal gemeldet, mit
dem Ursachencode, den der Modus :literal:`enforce` melden würde, und trotzdem
gesendet. :literal:`unverifiable` kennzeichnet fehlende überprüfbare
Transportbindung oder Auflösung. Diese Ereignisse stellen keinen Nachweis einer
erzwungenen sicheren Verbindung dar.

.. _operations-rollback:

Rollback
========

Für einen bewussten Rollback werden vorherige Policy, Extension und
Dependency-Lock gemeinsam wiederhergestellt. Eine Version vor 0.2.0 weist eine
Policy mit :literal:`connections` zurück. Danach Caches neu aufbauen (ohne
Composer wie unter :ref:`installation-update` beschrieben), Worker neu starten
und Funktions-/Auditprüfungen wiederholen.
Alternativ kann ausdrücklich :literal:`observe` oder :literal:`disabled`
deployt werden. Beide reduzieren den zusätzlichen Schutz und müssen im
Betrieb als ungeschützt ausgewiesen werden. :literal:`doctor` meldet den
bewusst ungeschützten Modus mit Exitcode 2, sofern keine andere ungültige
Fähigkeit Exitcode 3 auslöst.

Eine hohe Ablehnungsrate löst keinen automatischen Rollback aus. Ursache,
betroffener Pfad, Reason-Code und Profilbindung werden zuerst untersucht.
Bestehende Vault-Kontrollen werden durch einen solchen Moduswechsel nicht
entfernt. Die eigenen Deployment-, Cache- und Workerabläufe des
Betreiberprojekts sind im Pilot zu überprüfen.

.. toctree::
    :maxdepth: 1

    Reasons
