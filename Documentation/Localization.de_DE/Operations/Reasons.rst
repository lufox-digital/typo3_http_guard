.. _operations-reasons:

========================
Ablehnungsgründe verstehen
========================

Reason-Codes sind feste technische Werte. Die folgende Zuordnung beschreibt
die Untersuchung; sie erlaubt keinen automatischen Ersatztransport.

.. list-table:: Codes von PolicyException
    :header-rows: 1
    :widths: 25 38 37

    * - Code
      - Auslöser
      - Nächster Prüfschritt
    * - :literal:`invalid_target`
      - Ungültige URI, verbotene rohe Syntax oder Userinfo.
      - Ursprünglichen String vor PSR-7-Erstellung untersuchen.
    * - :literal:`scheme_forbidden`
      - Anderes Scheme als HTTP/HTTPS.
      - Tatsächlichen Anwendungspfad korrigieren.
    * - :literal:`authority_mismatch`
      - Host-Header passt nicht zur kanonischen URI-Authority, oder eine
        Middleware hat den Origin eines Requests nach seiner Prüfung geändert.
      - Host-/Port-Overrides im aufrufenden Code oder in der Middleware
        entfernen.
    * - :literal:`address_forbidden`
      - Verbotene Adressklasse, Betreiber-Sperre oder Kandidat außerhalb
        eines gebundenen Netzes.
      - Vollständige IP-Liste und exaktes Profil prüfen.
    * - :literal:`resolution_unverified`
      - DNS unvollständig, ungültig, leer, nicht erreichbar oder nicht
        überprüfbar; keine Adresse der Familie, die
        :literal:`force_ip_resolve` wählt; bei Offline-Diagnose kein
        statischer Eintrag.
      - DNS-Serverkonfiguration, statische Hostdaten und diese Option prüfen.
    * - :literal:`resolution_limit`
      - Adress-/CNAME-Grenze oder Zyklus.
      - DNS-Kette beheben; keine Kandidaten abschneiden.
    * - :literal:`endpoint_mismatch`
      - Origin oder Methode entspricht nicht dem gebundenen Profil.
      - Servicebindung, Zielport und Methode abgleichen.
    * - :literal:`grant_invalid`
      - Unbekannte, fremde oder abgelaufene Bindung.
      - Die Meldung lesen, sie nennt ein fehlendes oder abgelaufenes Profil. Das
        Profil prüfen und den Client korrekt neu erzeugen.
    * - :literal:`transport_unsupported`
      - Fehlendes cURL/cURL-multi, nicht unterstützte Hauptversion oder
        Untergrenze, inkompatible Core-/SDK-API, ein Host nur mit IPv6-Adressen
        bei einem libcurl ohne IPv6-Unterstützung, zweiter nativer Versuch
        derselben Lease oder Verbindung zu einer anderen als den geprüften
        Adressen.
      - :literal:`doctor`, Versionsbereiche, APIs und PHP-Funktionen prüfen.
    * - :literal:`proxy_unsupported`
      - Explizite Proxyoption oder echte Proxy-Prozessvariable.
      - Deployment-Umgebung und Proxyanforderung mit Betreiber klären.
    * - :literal:`option_forbidden`
      - Unbekannte oder unkontrollierte SDK-/Transportoption.
      - RequestFactory-Defaults und Requestoptionen prüfen. Scheitert jede
        Anfrage, nennt :literal:`doctor` die Einstellung von TYPO3, siehe
        :ref:`operations-http-settings`.
    * - :literal:`redirect_forbidden`
      - Verbotene Redirect-Origin, Downgrade oder ungültige Redirectoption.
      - Tatsächliche Location und Profilregeln untersuchen. Scheitert jede
        Anfrage, nennt :literal:`doctor` die Einstellung von TYPO3, siehe
        :ref:`operations-http-settings`.
    * - :literal:`configuration_invalid`
      - Schemafehler, widersprüchliche Registry oder Middlewareposition, eine
        Request-Factory, die Code mit einer eigenen Client-Factory-Klasse
        erzeugt hat, oder ein Request der RequestFactory oder des HTTP-Clients
        im Container, bevor der Guard registriert ist. Nur von
        :literal:`doctor`: Die Client-Factory im Container erzeugt Clients ohne
        die Handler des Guards oder gar keine, oder der Service-Container stammt
        noch aus den Dateien von 0.2.0 oder früher.
      - Die Meldung lesen, sie nennt die Ursache, siehe
        :ref:`operations-invalid-configuration`. Scheitert nur
        :literal:`typo3 setup`, ist zu prüfen, ob eine
        :file:`ext_localconf.php` es nicht verträgt, zweimal zu laufen, zum
        Beispiel weil sie das ganze Array :literal:`HTTP.handler` zuweist,
        statt einen Schlüssel zu ergänzen, oder die Policy beim zweiten Lauf
        mit :php:`array_merge_recursive()` verändert. Tritt der Grund direkt
        nach dem Aktivieren einer Extension auf, hat entweder die neue
        Extension einen Handler hinter dem Guard ergänzt, was ab dem
        nächsten Request funktioniert, oder eine aktive Extension ersetzt
        das ganze Array :literal:`HTTP.handler`. Diese muss stattdessen
        einen eigenen Schlüssel ergänzen, und zwar nur, während TYPO3 bootet,
        zum Beispiel in ihrer :file:`ext_localconf.php`. Ein Schlüssel,
        der erst später an das Array angehängt wird, steht hinter dem letzten
        Handler des Guards. Die RequestFactory, gebundene Clients und Public
        Fetch lehnen dann in jedem Modus jeden Request ab, der HTTP-Client des
        Containers nur im Modus enforce. Zwischen seinen beiden eigenen
        Handlern akzeptiert der Guard auch einen späteren, aber bereits
        vorhandene Clients verwenden ihn nicht. Einen Request, den Code während
        des Starts von TYPO3 sendet, später senden; :ref:`security-coverage`
        nennt den Eintrag, den ein Listener für das :php:`BootCompletedEvent`
        braucht.

Interne DNS-Fehler werden an der Resolvergrenze gegebenenfalls als
:literal:`resolution_unverified` zusammengefasst. Ein Reason-Code ist kein
vollständiger Netzwerkdiagnosebericht und enthält absichtlich keine Secrets.
