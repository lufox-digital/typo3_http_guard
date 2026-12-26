.. _configuration-endpoints:

===============
Endpunktprofile
===============

Ein Endpunktprofil ist eine benannte Freigabe für genau eine interne
Integration. Es bindet eine freigegebene Integration an ihren Origin,
ihre Methoden und enge Netze. Ohne Profil lehnt HTTP Guard jedes Ziel ab,
das keine öffentliche Internetadresse ist.

Der Client erhält seine Bindung über
:php:`EndpointClientFactoryInterface::forEndpoint()`. Der Service-Container
ruft diese Methode mit der Profil-ID aus der Service-Konfiguration auf. Die
Profil-ID darf nie aus Benutzereingaben, URL-Parametern oder Headern eines
Webaufrufs abgeleitet werden.

.. list-table:: Was ein Profil bewirkt und was nicht
    :header-rows: 1
    :widths: 50 50

    * - Wirkung eines Profils
      - Grenzen eines Profils
    * - Es erlaubt einen Origin, also ein Schema, einen Host und einen
        Port.
      - Es schränkt keine Pfade oder Query-Parameter unterhalb dieses
        Origins ein.
    * - Es erlaubt die aufgeführten HTTP-Methoden.
      - Es fügt der Anfrage keine Zugangsdaten, Header oder Zertifikate
        hinzu.
    * - Es erlaubt die aufgeführten engen Netze für die aufgelösten
        Adressen.
      - Es erlaubt gewöhnlichen RequestFactory-Aufrufen oder Public Fetch
        nicht, das interne Ziel zu erreichen.
    * - Es gilt für Clients, die mit :php:`forEndpoint()` für seine ID
        erzeugt wurden.
      - Es gilt nicht für andere Profile, andere Clients oder
        Redirect-Ziele auf einem anderen Origin.

Profile sind Einträge der Map :literal:`endpoints`. Der Schlüssel ist die
Profil-ID: höchstens 64 ASCII-Zeichen aus Buchstaben, Ziffern, Punkten,
Unterstrichen und Bindestrichen, beginnend mit einem Buchstaben oder
einer Ziffer. Einen Array-Schlüssel, der aus einer dezimalen Ganzzahl
besteht, etwa :literal:`'42'`, :literal:`'2027'` oder :literal:`'0'`,
speichert PHP als Ganzzahl. Eine solche ID wird mit
:literal:`configuration_invalid` abgelehnt; eine ID verwenden, die
mindestens einen Buchstaben enthält. Eine Policy enthält höchstens 128
Profile. Ein vollständiges Beispiel zeigt :ref:`configuration-example`.

.. _configuration-endpoint-fields:

Felder
======

.. confval:: origin
    :name: origin
    :type: string
    :default: kein Standardwert; Pflichtfeld

    Exakter HTTP- oder HTTPS-Origin aus Schema, Host und optionalem Port.
    Pfad, abschließender Schrägstrich, Query, Fragment und Zugangsdaten
    sind nicht erlaubt. Beispiel:
    :literal:`https://erp.internal.example:8443`. IPv6-Literale benötigen
    eckige Klammern. Ein angegebener Standardport macht keinen Unterschied:
    :literal:`https://erp.internal.example:443` und
    :literal:`https://erp.internal.example` sind derselbe Origin.

    Eine Anfrage des gebundenen Clients muss exakt zum Origin passen. Ein
    anderer Port, ein anderes Schema oder ein anderer Hostname wird mit
    :literal:`endpoint_mismatch` abgelehnt.

.. confval:: allowedCidrs
    :name: allowedCidrs
    :type: list<string>
    :default: kein Standardwert; Pflichtfeld

    Nicht leere Liste. Ein IPv4-Netz darf höchstens ein /24 umfassen, ein
    IPv6-Netz höchstens ein /64. Einzelne Adressen werden als /32
    beziehungsweise /128 angegeben. Alle aufgelösten Adressen müssen in
    diesen Netzen liegen, auch bei einem Endpunkt, dessen Host auf
    öffentliche Adressen auflöst. :literal:`deniedCidrs` und die feste Sperre
    der Metadatenadressen haben Vorrang.

    Die Schreibweise folgt derselben kanonischen Form wie bei
    :literal:`deniedCidrs`. Eine aufgelöste Adresse außerhalb dieser
    Netze wird mit :literal:`endpoint_mismatch` abgelehnt.

    Beispiel: :php:`'allowedCidrs' => ['10.23.4.12/32']`.

.. confval:: methods
    :name: methods
    :type: list<string>
    :default: kein Standardwert; Pflichtfeld

    Nicht leere Liste gültiger HTTP-Methoden-Token. Der Vergleich ist
    exakt und unterscheidet Groß- und Kleinschreibung. Standardnamen wie
    :literal:`GET` und :literal:`POST` stehen in Großbuchstaben.
    :literal:`CONNECT` ist immer ausgeschlossen.

    Eine nicht aufgeführte Methode wird mit :literal:`endpoint_mismatch`
    abgelehnt. Jedes Token enthält höchstens 64 Zeichen.

    Beispiel: :php:`'methods' => ['GET', 'POST']`.

.. confval:: redirects
    :name: redirects
    :type: string
    :default: 'none'

    Erlaubte Werte: :literal:`none` und :literal:`same-origin`.

    :literal:`none` verbietet Redirects. :literal:`same-origin` erlaubt
    sie innerhalb desselben Origins im Rahmen des allgemeinen
    Redirect-Limits. Ein Redirect ist keine Freigabe für einen anderen
    Endpunkt.

    Der von :php:`forEndpoint()` gelieferte Client ist ein PSR-18-Client.
    Er folgt Redirects selbst nie und gibt eine 3xx-Antwort an den
    Aufrufer zurück, unabhängig von diesem Feld. Das Feld ist nur für
    Code von Bedeutung, der Redirects über den internen Guzzle-Client des
    Guards folgt; dieser Client gehört nicht zur öffentlichen API.

.. confval:: allowLoopback
    :name: allowLoopback
    :type: boolean
    :default: false

    Loopback erfordert sowohl :literal:`true` als auch Loopback-Einträge, die
    einzelne Adressen sind: /32 für IPv4 oder /128 für IPv6. Ein Profil darf
    mehrere solche Einträge nennen. Das gesamte Netz :literal:`127.0.0.0/8`
    bleibt ungültig. Diese Einstellung erlaubt weder andere Adressen für
    besondere Zwecke noch Metadatenadressen.

    Beispiel: :php:`'allowLoopback' => true` zusammen mit
    :php:`'allowedCidrs' => ['127.0.0.1/32']`.

.. confval:: purpose
    :name: purpose
    :type: string
    :default: kein Standardwert; Pflichtfeld

    Zweck der Integration als nicht leerer UTF-8-Text mit höchstens 200
    Zeichen und ohne ASCII-Steuerzeichen (U+0000 bis U+001F, U+007F). Die
    tatsächliche Verbindung beschreiben, zum Beispiel den Abgleich von
    Bestellungen mit dem ERP.

.. confval:: owner
    :name: owner
    :type: string
    :default: kein Standardwert; Pflichtfeld

    Verantwortliches Team oder verantwortliche Rolle als nicht leerer
    UTF-8-Text mit höchstens 120 Zeichen und ohne ASCII-Steuerzeichen
    (U+0000 bis U+001F, U+007F). Keine Zugangsdaten oder persönlichen
    Geheimnisse eintragen.

.. confval:: reviewAfter
    :name: reviewAfter
    :type: string|null
    :default: null

    Gültiges Kalenderdatum im Format :literal:`YYYY-MM-DD`. Nach
    diesem Datum melden :literal:`config-check` und :literal:`doctor` ein
    überfälliges Review; das Profil wird nicht automatisch abgeschaltet.

    Die Profil-ID erscheint ab dem Tag nach dem angegebenen Datum unter
    :literal:`warnings.overdueEndpointReviews`. Der Exitcode der Befehle
    ändert sich ohne :literal:`--fail-on-warning` nicht; siehe
    :ref:`operations-warnings`.

    Beispiel: :php:`'reviewAfter' => '2027-01-15'`.

.. confval:: expiresAt
    :name: expiresAt
    :type: string|null
    :default: null

    Gültiger Zeitstempel mit Zeitzone, zum Beispiel
    :literal:`2027-04-01T00:00:00Z`. Optionale Sekundenbruchteile haben
    höchstens sechs Stellen. Ein Datum ohne Uhrzeit oder eine implizite
    Serverzeitzone wird nicht akzeptiert. Im Modus :literal:`enforce` wird ab
    dem angegebenen Zeitpunkt jeder neue Versuch mit :literal:`grant_invalid`
    abgelehnt, auch ein Redirect, eine Wiederholung oder das Senden nach der
    Vorbereitung von Secrets oder Body. Bereits laufende Transfers werden
    nicht sofort abgebrochen. :php:`forEndpoint()` schlägt mit demselben
    Ursachencode fehl, wenn es für ein abgelaufenes Profil aufgerufen wird.
    :literal:`config-check` und :literal:`doctor` warnen 30 Tage vorher; siehe
    :ref:`operations-warnings`.

    Im Modus :literal:`observe` wird eine solche Anfrage als
    :literal:`would_deny` gemeldet und trotzdem gesendet; im Modus
    :literal:`disabled` hat das Datum keine Wirkung. Um eine Freigabe in jedem
    Modus zu entziehen, das Profil entfernen; siehe :ref:`operations-changes`.

    Beispiel: :php:`'expiresAt' => '2027-04-01T00:00:00+02:00'`.

.. _configuration-endpoint-networks:

Adressklassen und Widerruf
==========================

Eine gebundene Freigabe kann enge RFC1918-, ULA- und CGNAT-Netze
erlauben. Loopback-Einträge müssen zusätzlich einzelne Adressen sein.
Link-Local- und Multicast-Adressen, Dokumentationsnetze, reservierte
Adressbereiche für besondere Zwecke und bekannte Metadatenadressen lassen
sich nicht freigeben.

.. list-table:: Welche Adressen ein Profil erlauben kann
    :header-rows: 1
    :widths: 40 60

    * - Adressklasse
      - Behandlung
    * - Öffentliche Internetadressen
      - Für jeden Client erlaubt; ein gebundener Client benötigt
        zusätzlich einen Treffer in :literal:`allowedCidrs`.
    * - Privates IPv4 (:literal:`10.0.0.0/8`, :literal:`172.16.0.0/12`,
        :literal:`192.168.0.0/16`), Shared Address Space
        (:literal:`100.64.0.0/10`) und Unique Local IPv6
        (:literal:`fc00::/7`)
      - Nur für einen gebundenen Client, dessen Profil ein passendes
        enges Netz aufführt.
    * - Loopback (:literal:`127.0.0.0/8`, :literal:`::1`)
      - Nur für einen gebundenen Client mit :literal:`allowLoopback` und
        erlaubten einzelnen Adressen (/32 oder /128).
    * - Link-Local, Multicast, Dokumentation, Benchmark, reservierte
        Bereiche, Übersetzungsbereiche und andere Adressbereiche für
        besondere Zwecke sowie IPv6-Adressen außerhalb der zugewiesenen
        globalen Unicast-Präfixe
      - Immer abgelehnt.
    * - Cloud-Metadaten- und Plattformadressen
        (:literal:`169.254.169.254`, :literal:`fd00:ec2::254`,
        :literal:`100.100.100.200`, :literal:`168.63.129.16`)
      - Immer abgelehnt.
    * - Netze in :literal:`deniedCidrs`
      - Immer abgelehnt.

IPv4-gemappte IPv6-Ziele werden als ihre eingebettete IPv4-Adresse
klassifiziert und mit IPv4-Netzen verglichen. Eine Konfiguration wie
:literal:`::ffff:10.23.4.12/128` ist ungültig; stattdessen
:literal:`10.23.4.12/32` verwenden.

Webaufrufe verwenden ein geändertes Profil nach einigen Sekunden oder, wenn
OPcache die Zeitstempel der Dateien nicht prüft, nach einem Reload von PHP-FPM.
Ein bereits laufender Worker oder Befehl behält das alte Profil, auch für
Clients, die er später erzeugt. Um eine Freigabe sofort zu entziehen oder zu
verlängern, PHP-FPM neu laden und die Worker neu starten. Ein Treffer im
DNS-Cache umgeht weder die Prüfungen des Profils noch :literal:`expiresAt`.
