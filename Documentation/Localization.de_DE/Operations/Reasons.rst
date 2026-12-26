.. _operations-reasons:

=============
Ursachencodes
=============

Jede Ablehnung von HTTP Guard hat einen von dreizehn stabilen Ursachencodes.
Der Code erscheint in der Meldung der Exception
(:literal:`Outbound HTTP policy: <code>`), wo ein Satz danach die Ursache
erklären kann, in :php:`OutboundPolicyExceptionInterface::reasonCode()`, in
Entscheidungsereignissen und in der Ausgabe der Diagnosebefehle. Diese
Referenz nennt zu jedem Code die Ursache und die Abhilfe. Die Tabelle gilt für
HTTP-Anfragen; was die Codes bei einer Verbindung über FTP, SSH oder einen
Socket auslöst, nennt :ref:`connections-operations-reasons`.

Ursachencodes sind feste technische Werte. Die Zuordnung dient der
Untersuchung; eine abgelehnte Anfrage nie automatisch über einen anderen
HTTP-Client senden.

.. list-table:: Codes der PolicyException
    :header-rows: 1
    :widths: 25 38 37

    * - Code
      - Auslöser
      - Nächste Prüfung
    * - :literal:`invalid_target`
      - Ungültige URI, verbotene Syntax in der Roh-URL oder Userinfo;
        eine relative URL, auch zusammen mit :literal:`base_uri`;
        ein Hostname mit Unterstrich oder Nicht-ASCII-Zeichen; eine nicht
        kanonische IPv4-Schreibweise; ein ungültiger Port oder ein ungültiges
        Methoden-Token; die Methode :literal:`CONNECT`.
      - Den ursprünglichen String prüfen, aus dem das PSR-7-Objekt entsteht.
        Internationalisierte Namen in ihrer :literal:`xn--`-Form
        schreiben.
    * - :literal:`scheme_forbidden`
      - Anderes Schema als HTTP oder HTTPS.
      - Die URL im aufrufenden Code korrigieren.
    * - :literal:`authority_mismatch`
      - Der Host-Header passt nicht zur kanonischen Authority der URI,
        oder eine Middleware hat den Origin einer Anfrage nach ihrer
        Prüfung geändert.
      - Host- oder Port-Überschreibungen aus dem aufrufenden Code oder
        der Middleware entfernen.
    * - :literal:`address_forbidden`
      - Verbotene Adressklasse, ein Netz in
        :literal:`deniedCidrs` oder eine nicht öffentliche Adresse ohne
        gebundenen Client. Loopback ohne :literal:`allowLoopback`.
      - Das Ereignis nennt die Adressklasse und den Port, den Host nur mit
        :literal:`logging.hostMode` :literal:`plain` oder mit einem
        Schlüssel; siehe :ref:`admin-auditing-hosts`. Den aufrufenden Code
        finden (:ref:`admin-auditing-caller`) und dessen URL mit
        :literal:`http-guard:policy-check` bewerten. Interne Ziele benötigen
        ein Endpunktprofil und dessen gebundenen Client.
    * - :literal:`resolution_unverified`
      - DNS unvollständig, ungültig, leer, nicht erreichbar oder nicht
        überprüfbar; keine Adresse der Familie, die
        :literal:`force_ip_resolve` wählt; kein statischer Eintrag bei der
        Offline-Diagnose.
      - Die Konfiguration der DNS-Server, die statischen Hostdaten und diese
        Option prüfen.
    * - :literal:`resolution_limit`
      - Adress- oder CNAME-Grenze überschritten oder ein Zyklus.
      - Die DNS-Kette korrigieren; die Adressliste nicht einfach kürzen.
    * - :literal:`endpoint_mismatch`
      - Origin oder Methode weichen vom gebundenen Profil ab, oder eine
        aufgelöste Adresse liegt außerhalb der :literal:`allowedCidrs`
        des Profils.
      - Service-Bindung, Zielport, Methode und aufgelöste Adressen mit
        dem Profil vergleichen.
    * - :literal:`grant_invalid`
      - Unbekannte, fremde oder abgelaufene Bindung.
      - Die Meldung lesen: Sie nennt ein fehlendes oder abgelaufenes Profil.
        Das Profil oder die ID korrigieren und den Client neu erzeugen. Ein
        Worker behält die geladene Policy, bis
        er neu gestartet wird: Er wendet entfernte Profile weiter an und
        meldet nach einer Verlängerung diesen Code weiter für ein Profil,
        das in seiner Policy abgelaufen ist.
    * - :literal:`transport_unsupported`
      - cURL oder cURL-Multi fehlt, eine Dependency mit nicht unterstützter
        Hauptversion oder zu alter Version, eine inkompatible API von TYPO3
        oder Guzzle, ein Host mit ausschließlich IPv6-Adressen bei einem libcurl
        ohne IPv6-Unterstützung oder eine Verbindung zu einer anderen als den
        geprüften Adressen.
      - :literal:`http-guard:doctor` ausführen und Versionen, APIs und
        PHP-Funktionen mit :ref:`compatibility-runtime` vergleichen.
    * - :literal:`proxy_unsupported`
      - Ausdrückliche Proxyoption, TYPO3-Einstellung
        :literal:`HTTP.proxy` oder eine tatsächliche Proxyvariable des
        Prozesses.
      - Die Umgebung des PHP-Prozesses prüfen und mit den Verantwortlichen
        für den Server klären, ob ein Proxy nötig ist.
    * - :literal:`option_forbidden`
      - Eine Anfrageoption, die der Guard nicht unterstützt;
        :literal:`verify=false`, während die Policy die Prüfung
        verlangt; eine nicht lesbare Zertifikats-, Schlüssel- oder
        CA-Datei; Public Fetch mit einer anderen Methode als GET oder
        HEAD.
      - Scheitert jede Anfrage, nennt :literal:`doctor` die HTTP-Einstellung
        von TYPO3; siehe :ref:`operations-http-settings`. Die Ablehnung eines
        einzelnen Aufrufs nennt die Option nicht: Die Optionen des Aufrufs mit
        :ref:`api-sdk-options` vergleichen.
    * - :literal:`redirect_forbidden`
      - Verbotener Redirect-Origin, Downgrade oder ungültige
        Redirectoption; ein Redirect-Limit über :literal:`redirects.max`.
      - Den tatsächlichen Header :literal:`Location` und die Profilregeln
        prüfen. Die Option :literal:`allow_redirects` weglassen oder ihren
        Wert :literal:`max` höchstens auf :literal:`redirects.max` setzen;
        :literal:`true` zählt als fünf. Scheitert jede Anfrage, nennt
        :literal:`doctor` die Einstellung von TYPO3; siehe
        :ref:`operations-http-settings`.
    * - :literal:`configuration_invalid`
      - Eine ungültige Policy, eine fehlende oder falsch platzierte
        Guard-Middleware, eine Anfrage der :php:`RequestFactory` oder des
        HTTP-Clients aus dem Container, bevor der Guard registriert ist,
        eine andere Extension, die die :php:`RequestFactory` ersetzt, oder
        eine Request-Factory, die Code mit einer eigenen Client-Factory-Klasse
        erzeugt hat. Nur von :literal:`doctor`: Die Client-Factory im Container
        erzeugt Clients ohne die Handler des Guards oder gar keine, oder der
        Service-Container stammt noch aus den Dateien von 0.2.0 oder früher.
      - Die Meldung lesen: Sie nennt die Ursache; siehe
        :ref:`operations-invalid-configuration`. Eine Anfrage, die zu früh
        kommt, erst nach dem Start von TYPO3 senden; :ref:`security-coverage`
        nennt den Eintrag, den ein Listener für das :php:`BootCompletedEvent`
        braucht. Scheitert nur :literal:`typo3 setup`, ist bis Version 0.1.5
        HTTP Guard selbst die Ursache; siehe :ref:`installation-composer`. In
        späteren Versionen prüfen, ob eine :file:`ext_localconf.php` es nicht
        verträgt, zweimal zu laufen, zum Beispiel weil sie das ganze Array
        :literal:`HTTP.handler` zuweist, statt einen Schlüssel zu ergänzen, oder
        die Policy beim zweiten Lauf mit :php:`array_merge_recursive()`
        verändert. Erscheint der Code direkt nach dem Aktivieren einer
        Extension, hat entweder die neue Extension einen Handler hinter dem
        Guard ergänzt, was ab dem nächsten Webaufruf oder dem nächsten Befehl
        funktioniert, oder eine aktive Extension ersetzt das ganze Array
        :literal:`HTTP.handler`. Diese muss stattdessen einen eigenen Schlüssel
        ergänzen, und zwar nur, während TYPO3 startet, zum Beispiel in ihrer
        :file:`ext_localconf.php`. Ein Schlüssel, der erst später an das Array
        angehängt wird, steht hinter dem letzten Handler des Guards. Die
        RequestFactory, gebundene Clients und Public Fetch lehnen dann in jedem
        Modus jede Anfrage ab, der HTTP-Client des Containers nur im Modus
        :literal:`enforce`. Zwischen seinen beiden eigenen Handlern akzeptiert
        der Guard auch einen späteren, aber bereits vorhandene Clients verwenden
        ihn nicht.

Guzzle prüft einen Teil der Eingaben selbst, bevor der Guard läuft. Guzzle 8
lehnt Optionen mit falschem Typ, zum Beispiel :php:`'max' => '3'`,
:php:`'timeout' => '5'` oder :php:`'proxy' => false`, unbekannte Werte von
:literal:`force_ip_resolve` und ungültige Methoden-Token mit einer
:php:`InvalidArgumentException` ab. Guzzle 7 tut das bei einem String in
:literal:`allow_redirects` und bei einer leeren Methode. Diese Anfragen
werden nicht gesendet und haben weder einen Ursachencode noch ein Ereignis.

Mehrere Arten von DNS-Fehlern haben denselben Code
:literal:`resolution_unverified`. Ein Ursachencode ersetzt keine Diagnose des
Netzwerks und enthält bewusst keine Secrets.

.. _operations-reasons-exit:

Ursachencodes und Exitcodes
===========================

:literal:`http-guard:policy-check` bildet den Ursachencode auf seinen
Exitcode ab: :literal:`configuration_invalid` und
:literal:`transport_unsupported` ergeben den Exitcode 3,
:literal:`resolution_unverified` ergibt den Exitcode 4, und jede andere
Ablehnung ergibt den Exitcode 2. Der Befehl bewertet keine
Proxyeinstellungen und meldet :literal:`proxy_unsupported` nie; einen
Proxy meldet :literal:`http-guard:doctor` mit dem Exitcode 3. Siehe
:ref:`operations-cli-exit-codes`.

.. _operations-reasons-first-step:

Womit beginnen
==============

.. list-table:: Erster Schritt nach Gruppe von Ursachencodes
    :header-rows: 1
    :widths: 40 60

    * - Ursachencodes
      - Erster Schritt
    * - :literal:`configuration_invalid`,
        :literal:`transport_unsupported`, :literal:`proxy_unsupported`
      - :literal:`http-guard:doctor` ausführen. Meldet der Befehl den
        Code, liegt der Fehler in der Installation. Meldet er keinen
        Fehler, gehört der Code zu einer einzelnen Anfrage oder zu einem
        anderen Prozess: :literal:`proxy_unsupported` zu einer Anfrage
        mit eigener Option :literal:`proxy`,
        :literal:`transport_unsupported` zum Beispiel zu einem
        Transfer, dessen verbundene Adresse nicht zu den geprüften
        Adressen passte. :literal:`doctor` beschreibt den Prozess, der
        ihn ausführt, nicht den Webserver; siehe
        :ref:`operations-cli-doctor`.
    * - :literal:`address_forbidden`, :literal:`endpoint_mismatch`,
        :literal:`grant_invalid`
      - Den aufrufenden Code finden; siehe :ref:`admin-auditing-caller`.
        :literal:`http-guard:policy-check` für dessen URL mit und ohne
        :literal:`--endpoint` ausführen und mit dem Profil vergleichen.
    * - :literal:`resolution_unverified`, :literal:`resolution_limit`
      - DNS vom PHP-Host aus prüfen; siehe :ref:`security-dns`.
    * - :literal:`invalid_target`, :literal:`scheme_forbidden`,
        :literal:`authority_mismatch`, :literal:`option_forbidden`,
        :literal:`redirect_forbidden`
      - Den aufrufenden Code und die Anfrageoptionen prüfen; siehe
        :ref:`developer-troubleshooting`.
