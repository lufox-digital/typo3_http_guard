.. _operations:

=======
Betrieb
=======

Dieses Kapitel beschreibt den Betrieb von HTTP Guard: Diagnose, Einführung,
Policyänderungen, Entscheidungsprotokoll und Rollback. Für die
Administration enthält :ref:`admin-guide` ein schrittweises Vorgehen. Drei
Referenzseiten ergänzen das Kapitel: :ref:`operations-cli`,
:ref:`operations-events` und :ref:`operations-reasons`.

.. _operations-diagnostics:

Diagnosebefehle
===============

Alle Befehle geben JSON aus. :literal:`config-check`, :literal:`doctor`
und :literal:`legacy-report` senden weder HTTP-Anfragen an ein Ziel noch
DNS-Anfragen. :literal:`policy-check` kann DNS verwenden, sendet aber
keine HTTP-Anfrage an das Ziel.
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
      - Schema, Modus, Policyrevision, Profilanzahl und Review-/TLS-Warnungen.
    * - :literal:`doctor`
      - Installierte Versionen, Registrierung, cURL, Namen der
        Proxyvariablen und feste Angaben zur Abdeckung. :literal:`protected`
        ist nur im Modus :literal:`enforce` mit unterstützter
        Laufzeitumgebung und ohne Proxy :literal:`true`.
    * - :literal:`legacy-report`
      - Anzahl der Einträge in der TYPO3-Einstellung
        :literal:`HTTP.allowed_hosts`, getrennt nach der flachen Liste und
        nach benannten Kontexten. Gibt keine Hostnamen aus und erzeugt weder
        Profile noch automatische Freigaben.
    * - :literal:`policy-check <url>`
      - Bewertung zum jetzigen Zeitpunkt als :literal:`GET`, auf Wunsch mit
        einem benannten Profil. Das Ergebnis ist keine Freigabe für spätere
        Anfragen.

.. list-table:: Verwendete Exitcodes
    :header-rows: 1

    * - Code
      - Bedeutung
    * - 0
      - Erfolgreiche Prüfung oder die Entscheidung :literal:`allow`.
        :literal:`config-check` allein sagt nichts darüber, ob Anfragen
        geschützt gesendet werden.
    * - 1
      - Aufruffehler, zum Beispiel eine fehlende :literal:`<url>` oder eine
        unbekannte Option. Die Konsole gibt einen Fehlertext statt JSON aus.
    * - 2
      - Ablehnung durch die Policy, einschließlich :literal:`would_deny` im
        Modus :literal:`observe`, oder bei :literal:`doctor` ein
        ausdrücklich gewählter ungeschützter Modus.
    * - 3
      - Ungültige Konfiguration oder Registrierung, nicht unterstützter
        Transport oder ein Proxy. Die Policy wird nicht stillschweigend
        abgeschaltet.
    * - 4
      - Auflösung nicht überprüfbar, beispielsweise ein DNS-Host ohne
        statischen Eintrag bei :literal:`policy-check --no-dns`.

Maßgeblich ist die tatsächliche JSON-Ausgabe. :literal:`httpSent=false`
bedeutet, dass der Diagnosebefehl keine HTTP-Anfrage an das Ziel gesendet
hat. Es bedeutet nicht, dass eine Anwendung später automatisch geschützt
ist.

.. _operations-rollout:

Einführung im Projekt des Betreibers
====================================

1. Ausgehende HTTP-Pfade erfassen: die RequestFactory des Cores, gebundene
   PSR-18-Clients, Vault, fremde SDKs, direkte Guzzle- und cURL-Aufrufe und
   frühe Verbindungen im Bootstrap. Jeden Pfad seiner tatsächlichen
   Integration zuordnen.
2. Auf dem Staging-System Schema, Registrierung, bisherige Hostlisten und
   Transport mit den Diagnosebefehlen prüfen. Auch Core-Kontexte und
   vorhandene Einschränkungen prüfen.
3. Bei Bedarf ausdrücklich :literal:`observe` einsetzen. Beobachtungen
   helfen bei der Untersuchung; aus beobachteten Anfragen entstehen nicht
   automatisch Profile. Der Modus bindet Verbindungen nicht an geprüfte
   Adressen.
4. Interne Integrationen einzeln begründen. Exakte Origins, Methoden,
   Verantwortliche, enge Netze und geeignete Ablaufzeiten setzen. Clients
   im vertrauenswürdigen Servicecode fest an Profile binden.
5. In einem kontrollierten Pilotbetrieb :literal:`enforce` aktivieren.
   Erlaubte und verbotene Ziele, Redirects, Abbrüche, die einzelnen
   OAuth-Anfragen und die Bereinigung der Logs anhand der Zähler am Ziel
   prüfen.
6. Policy, Paketstand, Dependency-Lock und Nachweise zusammen freigeben.

Das Projekt enthält technische Nachweise und reproduzierbare Fixtures.
Sie ersetzen weder eine unabhängige menschliche Sicherheitsprüfung noch
einen Pilotbetrieb mit den tatsächlichen Endpunkten des Betreibers.

.. _operations-changes:

Policy ändern oder widerrufen
=============================

Konfiguration, Registry, Engine und Clients arbeiten mit einem
unveränderlichen Policy-Snapshot. Nach Änderungen die System- und DI-Caches
von TYPO3 neu aufbauen und langlebige Worker kontrolliert neu starten.
Bestehende Clients übernehmen eine neue Policy nicht allein dadurch, dass
sich eine Datei ändert. Müssen Verbindungen sofort enden, zusätzlich den
betroffenen Worker beenden oder den Netzwerkpfad sperren: Ein bereits
laufender Transfer wird nicht nachträglich widerrufen.

:literal:`expiresAt` wird bei jedem neuen Versuch unmittelbar vor dem
Aufbau der nativen Verbindung erneut geprüft. :literal:`reviewAfter` löst
nur eine Warnung aus. Den DNS-Cache zu leeren ersetzt nicht den Austausch
von Registry und Clients.

.. _operations-logging:

Entscheidungsprotokoll
======================

Die TYPO3-Integration schreibt über den Log-Kanal
:literal:`Netresearch.HttpGuard`. Der Reporter verwendet Ereignisversion 1
mit Zeitpunkt, Modus, Entscheidung, festem Ursachencode, Profil-ID,
Policyrevision, Adressklasse, Schema, Port, Resolverquelle und einer
intern erzeugten Korrelations-ID. Ein Host kann gemäß
:ref:`configuration-logging` fehlen, als HMAC erscheinen oder ausdrücklich
im Klartext stehen. Die Felder mit ihren Typen und Werten stehen unter
:ref:`operations-events`.

Bodys, Header, Cookies, Zugangsdaten, Querys, vollständige URLs, Pfade von
Zertifikaten oder Schlüsseln sowie Request-Objekte gehören nicht zum
Ereignisformat. Die Korrelations-ID stammt nicht aus einem beliebigen
eingehenden Header. Entscheidungen mit :literal:`allow` werden
standardmäßig nicht protokolliert. Die Zahl der Ereignisse zu Ablehnungen
ist je Reporter und Zeitfenster begrenzt; die Zähler erfassen weiterhin
jede Entscheidung mit begrenzten Labels. Diese Zähler liegen im Speicher
der Reporter-Instanz und benötigen für eine zentrale Langzeitauswertung
eine eigene Metrik-Anbindung. Fehler des Loggers verändern die
Autorisierung nicht.
Eine Middleware zwischen den beiden Schichten des Guards, die synchron auf den
Request wartet, kann zwei Ereignisse für eine Ablehnung verursachen.

Bei :literal:`observe` zeigt :literal:`would_deny` eine festgestellte
Policyverletzung. Dazu gehört eine Redirect-Antwort, die der Modus
:literal:`enforce` ablehnen würde: Sie wird mit :literal:`redirect_forbidden`
gemeldet. Ob die Anfrage dem Redirect folgt, entscheidet Guzzle; es kann
den Request weiterhin beenden, etwa bei der Höchstzahl der Redirects. Ein
folgender Request wird für sich bewertet. Der Modus :literal:`observe`
behält die Redirect-Vorgaben von Guzzle und des TYPO3 Core;
:ref:`security-redirects` beschreibt, was er meldet, wo der Modus
:literal:`enforce` andere Vorgaben setzt. Versionen bis 0.1.5 melden in
diesem Modus keine Redirects. :literal:`unverifiable` bedeutet,
dass sich die Bindung der Verbindung an geprüfte Adressen oder die
Auflösung nicht überprüfen lässt. Diese Ereignisse belegen keine
erzwungene sichere Verbindung.

.. _operations-rollback:

Rollback
========

Für einen Rollback die vorherige Policy, die Extension und den
Dependency-Lock gemeinsam wiederherstellen, danach die Caches neu
aufbauen, die Worker neu starten und die Funktions- und Auditprüfungen
wiederholen. Alternativ ausdrücklich :literal:`observe` oder
:literal:`disabled` ausrollen. In beiden Modi entfällt der zusätzliche
Schutz; sie sind im Betrieb als ungeschützt auszuweisen.
:literal:`doctor` meldet einen solchen Modus mit dem Exitcode 2, sofern
kein anderer Fehler den Exitcode 3 auslöst.

Eine hohe Ablehnungsrate löst keinen automatischen Rollback aus. Zuerst
die Ursache, den betroffenen Pfad, den Ursachencode und die Profilbindung
untersuchen. Bestehende Vault-Kontrollen werden durch einen solchen
Moduswechsel nicht entfernt. Die eigenen Abläufe für Deployment, Caches
und Worker im Pilotbetrieb überprüfen.

.. toctree::
    :maxdepth: 1

    Cli
    DecisionEvents
    Reasons
