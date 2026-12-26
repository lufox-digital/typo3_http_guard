.. _glossary:

=======
Glossar
=======

Die Begriffe dieses Handbuchs in alphabetischer Reihenfolge. In Klammern
steht der Begriff des englischen Handbuchs oder, bei einer Abkürzung,
ihre Langform. Die Architekturentscheidungen ADR-0001 bis ADR-0014 geben
ihren ursprünglichen Wortlaut wieder und verwenden teilweise ältere
Begriffe: „Endpointprofil“ für das Endpunktprofil, „Endpoint-Grant“ für die
Freigabe und „Reason-Code“ für den Ursachencode.

Adapter (adapter)
    Code, der TYPO3, eine andere Extension oder eine Bibliothek an den
    Sicherheitskern anbindet, damit auch deren Anfragen geprüft werden. Für
    nr-vault gibt es einen Referenzpatch; siehe :ref:`api-vault`.

Adressklasse (address class)
    Die Kategorie, die HTTP Guard einer IP-Adresse anhand der mit der
    Extension ausgelieferten Adressregeln zuweist, zum Beispiel
    :literal:`ordinary_global_unicast`, :literal:`private_ipv4`,
    :literal:`loopback` oder :literal:`metadata_hard_deny`. Die Klasse
    entscheidet, ob eine Adresse überhaupt erreichbar ist und ob ein
    Profil sie freigeben kann. Siehe
    :ref:`operations-events-address-classes`.

Beobachtungsmodus (observe mode)
    Der Modus :literal:`observe`. Anfragen werden bewertet und mit den
    Entscheidungen :literal:`would_deny` oder :literal:`unverifiable`
    protokolliert, aber eine abgelehnte Anfrage wird trotzdem gesendet,
    und der Client folgt auch einem Redirect, den die Regeln verbieten.
    Dieser Modus schützt nicht.

CIDR
    Die Schreibweise für ein Netz aus Adresse und Präfixlänge, zum
    Beispiel :literal:`10.23.4.0/24`. HTTP Guard akzeptiert nur
    kanonische CIDR-Werte; siehe :ref:`configuration-options`.

Cloud-Metadatenadresse (cloud metadata address)
    Eine Adresse, unter der Cloud-Plattformen einer virtuellen Maschine
    Instanzdaten und Zugangsdaten anbieten, zum Beispiel
    :literal:`169.254.169.254`. HTTP Guard lehnt diese Adressen immer ab;
    kein Profil kann sie freigeben.

Decision-Reporter (decision reporter)
    Die Komponente, die jede Entscheidung zählt und die
    Entscheidungsereignisse in das Log schreibt. Siehe
    :ref:`operations-events-counters`.

DNS-Rebinding
    Ein Angriff, bei dem ein Hostname bei der Prüfung auf eine harmlose
    Adresse und beim Verbindungsaufbau auf eine interne Adresse auflöst.
    HTTP Guard verhindert das, indem die Verbindung nur zu den geprüften
    Adressen aufgebaut wird; siehe :ref:`security-dns`.

Durchsetzungsmodus (enforce mode)
    Der Standardmodus :literal:`enforce`. Anfragen, die gegen die Policy
    verstoßen, werden abgelehnt, und erlaubte Verbindungen werden an die
    geprüften Adressen gebunden.

Endpunktprofil (endpoint profile)
    Ein benannter Eintrag in :literal:`endpoints`, der eine interne
    Integration beschreibt: Origin, erlaubte Netze, Methoden,
    Redirect-Regel, Zweck, verantwortliche Stelle und Termine. Siehe
    :ref:`configuration-endpoints`.

Entscheidungsereignis (decision event)
    Der Logeintrag, den HTTP Guard für eine bewertete Anfrage oder Verbindung
    schreibt. Er enthält die Entscheidung, den Ursachencode und bereinigte
    Zieldaten. Siehe :ref:`operations-events`.

Fail closed
    Der Grundsatz, dass ein Fehler zu einer Ablehnung führt und nicht zu
    einer ungeschützten Anfrage. Bei einer ungültigen Policy, einer nicht
    unterstützten Laufzeitumgebung oder einer nicht überprüfbaren
    DNS-Antwort lehnt der Guard Anfragen ab.

Freigabe (grant)
    Die Berechtigung, die ein gebundener Client durch sein Endpunktprofil
    erhält. Sie ist an den Client und an die Policy gebunden, mit der der
    Client erzeugt wurde.

Gebundener Client (bound client)
    Ein PSR-18-Client, den
    :php:`EndpointClientFactoryInterface::forEndpoint()` erzeugt. Er ist
    an genau ein Endpunktprofil gebunden und kann nur Anfragen senden,
    die zu diesem Profil passen. Siehe :ref:`api-endpoint`.

Guard-Middlewares (guard middlewares)
    Die beiden Guzzle-Middlewares, die die Extension als ersten und als
    letzten Eintrag im HTTP-Handler-Stack von TYPO3 registriert. Die
    erste, die Boundary, prüft die Anfrage und jeden Redirect; die
    letzte, das Terminal, stellt sicher, dass nur eine geprüfte Anfrage
    den Transport erreicht.

Kanonischer Host (canonical host)
    Die normalisierte Form eines Hostnamens: Kleinbuchstaben, ohne
    abschließenden Punkt und bei IPv6 ohne eckige Klammern.
    Entscheidungen und Log-Hashes verwenden diese Form.

Kontrollierter Transport (controlled transport)
    Der auf cURL basierende Sendepfad der Extension. Er verbindet sich
    nur mit den Adressen, die für die Entscheidung geprüft wurden, und
    verwendet für jede Anfrage eine neue Verbindung.

nr-vault, Vault
    Eine eigenständige TYPO3-Extension, die API-Schlüssel, Zugangsdaten und
    andere Secrets speichert. HTTP Guard braucht sie nicht und prüft ihre
    Anfragen nicht automatisch; siehe :ref:`api-vault`.

Origin
    Die Kombination aus Schema, Host und Port einer URL, zum Beispiel
    :literal:`https://erp.internal.example:8443`.

Pinning
    Der Guard baut die Verbindung zu genau den IP-Adressen auf, die er
    bewertet hat, statt den Hostnamen für die Verbindung ein zweites Mal
    aufzulösen.

Policy
    Die validierte Konfiguration von HTTP Guard unter
    :php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']`
    zusammen mit den eingebauten Adressregeln.

Policyrevision (policy revision)
    Ein SHA-256-Wert über die validierte Policy und die Adressregeln. Er
    erscheint in jedem Entscheidungsereignis und in der erfolgreichen
    Ausgabe von :literal:`doctor`, :literal:`config-check`,
    :literal:`policy-check` und :literal:`connection-check` und identifiziert
    die Policy, die ein Prozess verwendet. Siehe
    :ref:`admin-auditing-revision`.

Policy-Snapshot (policy snapshot)
    Die unveränderte Kopie der Policy, mit der ein PHP-Prozess arbeitet. Eine
    geänderte Konfiguration wirkt erst in einem neuen Prozess: Ein bereits
    laufender Worker erzeugt auch neue Clients noch mit der alten Policy; siehe
    :ref:`admin-pitfalls-processes`.

Public Fetch
    Der Client :php:`PublicFetchClientInterface` für URLs aus nicht
    vertrauenswürdiger Eingabe. Er sendet GET- und HEAD-Anfragen ohne
    Zugangsdaten an öffentliche Ziele und begrenzt Größe und Dauer der
    Antwort. Siehe :ref:`api-public-fetch`.

Registry (registry)
    Das Objekt, das in einem PHP-Prozess die geprüfte Policy enthält und nur
    die gebundenen Clients annimmt, die daraus erzeugt wurden. Das Feld
    :literal:`registryValid` von :literal:`http-guard:doctor` meint etwas
    anderes: ob der Guard in TYPO3 richtig registriert ist; siehe
    :ref:`operations-cli-doctor`.

Schaltzentrale (control center)
    Das Backend-Modul :guilabel:`System > HTTP Guard`. Es zeigt die Zähler der
    Policy-Entscheidungen je Extension, Ziel und Profil. Siehe
    :ref:`control-center`.

Sicherheitskern (security core)
    Der Teil der Extension in :file:`Classes/HttpGuard/`, der die Ziele bewertet
    und die Anfragen sendet. Er hängt nicht von TYPO3 ab und hat eine eigene
    Lizenz; siehe :ref:`licenses`.

Sperrliste (deny list)
    Die Netze in :literal:`deniedCidrs`. Sie sind für jede Anfrage
    gesperrt, auch für gebundene Clients, und für jedes Verbindungsprofil.

SSRF (Server-Side Request Forgery)
    Ein Angriff, bei dem ein Server dazu gebracht wird, Anfragen an Ziele
    nach Wahl des Angreifers zu senden, typischerweise an interne
    Systeme. HTTP Guard soll das für den HTTP-Client von TYPO3
    verhindern.

Statischer Host (static host)
    Ein Eintrag in :literal:`resolver.staticHosts`, der einem Hostnamen
    feste IP-Adressen zuordnet. Für diesen Namen sendet der Guard dann
    keine DNS-Abfrage.

Ursachencode (reason code)
    Einer von dreizehn festen Werten, die die Ursache einer Ablehnung
    benennen, zum Beispiel :literal:`address_forbidden`. Siehe
    :ref:`operations-reasons`.

Verbindungsprofil (connection profile)
    Ein benannter Eintrag in :literal:`connections`, der eine Verbindung ohne
    HTTP beschreibt: Protokoll, Host, Port, erlaubte Netze, Zweck,
    verantwortliche Stelle und Termine. Nur die Clients für FTP, SSH und
    Sockets verwenden es. Siehe :ref:`connections-configuration`.
