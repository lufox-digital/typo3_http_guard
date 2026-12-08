.. _native-code-evaluation:

=========================================
Bewertung: nativer Code und Rust über FFI
=========================================

Diese Seite enthält die Messungen und die Begründung zum Vorschlag in
:ref:`adr-0020`. Die Frage war, ob HTTP Guard rechenintensive Operationen,
Transformationen oder Clients nach Rust verlagern und aus PHP über FFI oder
auf einem anderen nativen Weg aufrufen soll. Eine zweite Studie,
:ref:`native-code-payload`, stellt dieselbe Frage für die Arbeit rund um einen
Request: Request-Bodys bauen und Antworten lesen.

Die Extension enthält keinen nativen Code. Sie baut, liefert und lädt den hier
beschriebenen Prototyp nicht, und ihr Laufzeitverhalten ist unverändert. Der
Prototyp und seine Skripte sind Forschungsmaterial unter
:file:`Build/Research/RustFfi/`; dieses Verzeichnis gehört zu keinem Paketweg.
Alle Zahlen sind explorative Messungen auf einer Maschine. Sie sind kein
Qualifikationsnachweis im Sinne von :ref:`verification-report`.

.. _native-code-summary:

Ergebnisse in Kürze
===================

* **Der Prototyp stimmt mit dem PHP-Kern überein und ist schneller.** Im
  Differenzialtest seines aktuellen Stands, mit 305.587 Vergleichen auf 135.210
  verschiedenen deterministischen Eingaben, lieferte er dasselbe wie der
  Sicherheitskern in PHP. Bei gleichem Ergebnis, einschließlich der Umwandlung
  in PHP-Werte, klassifizierte, dekodierte und gruppierte er 3,3- bis 8,3-mal
  so schnell. Der Aufbau der Regeltabellen war nur deshalb 1,1× so schnell,
  weil der native Aufbau die Schemaprüfung des PHP-Konstruktors ausließ; mit
  dieser Prüfung war er langsamer.
* **Der Gewinn hängt von der Zahl der Adressen ab und von den Adressen.** Ein
  geschützter Request über Loopback dauerte 656–715 µs. Seine Policyprüfung
  dauerte 20,5–24,2 µs, die Klassifikation seiner Adresse etwa 3 µs. Eine
  native Klassifikation würde davon bei einer IPv4-Adresse 1,99–2,70 µs
  einsparen und in der ersten Messreihe bei einer öffentlichen IPv6-Adresse
  4,33–5,34 µs; die dritte Messreihe ergab 3,15 µs und 4,21–4,28 µs für ihre
  beiden IPv6-Adressformen. Das sind weniger als 1 % der CPU-Zeit des Requests.
  Ein Host kann auf bis zu 64 Adressen auflösen. Für 64 öffentliche
  IPv6-Adressen aus den /12-Blöcken der regionalen Vergabestellen schätzt die
  dritte Messreihe den Anteil der Klassifikation in PHP auf 28,7–30,9 % der
  CPU-Zeit und die Einsparung einer nativen Klassifikation auf 24,8–26,7 %; für
  Adressen, die der PHP-Klassifikator im ersten Durchlauf findet, auf
  23,6–26,0 % und 19,5–21,5 %. Löst DNS einen solchen Host auf, würden native
  Klassifikation und natives Dekodieren zusammen geschätzt 21,6–22,4 %
  einsparen; siehe :ref:`native-code-request-share`.
* **Die Zeit vergeht im PHP-Prozess rund um den Transfer.** Die
  cURL-Erweiterung von PHP brauchte bei direktem Aufruf 45,1–58,6 µs für
  denselben Request. Der Rest entfällt auf Guzzle und die Transfersteuerung
  des Guards. Davon sind nur die zwei Prüfungen der Laufzeitumgebung je
  Request gemessen, 15,6–17,7 µs; der Rest ist nicht aufgeschlüsselt. Ob er
  sich in PHP verringern lässt, muss erst ein Profil zeigen.
* **Ein fester Aufwand entfällt ohne nativen Code.** Der Klassifikator baut
  seine Tabellen in 401–434 µs auf. Die Service-Verdrahtung erzeugt ihn beim
  Start von TYPO3, also zahlt jeder Request dafür, mit oder ohne ausgehendes
  HTTP. Ein :literal:`require` derselben Tabellen als vorkompilierte PHP-Datei
  dauerte mit Opcode-Cache 53–95 ns. Dieser Wert stammt aus zwei Einzelläufen
  und misst allein das :literal:`require`.
* **PHP FFI ist für Web-Requests standardmäßig gesperrt.** Die Web-SAPI lehnte
  :literal:`FFI::cdef()` und :literal:`FFI::scope()` ab. Beide funktionieren
  aus vorgeladenem Code, was Änderungen an :file:`php.ini` und einen Neustart
  verlangt. Request-Code darf danach C-Funktionen aufrufen und C-Daten
  verwenden, die vorgeladener Code angelegt hat, aber selbst keine C-Daten
  anlegen. Ein vorgeladener Helfer mit zwei Methoden genügte, damit
  Request-Code die Bibliothek nutzen konnte, und er dient jedem Skript des
  Servers gleichermaßen. Der andere Weg ist :literal:`ffi.enable=true`, was
  jedem PHP-Skript dieses Servers direkten Zugriff auf die C-Bibliothek gibt.
* **Eine Binärdatei verändert, was die Extension ist.** Heute dienen dieselben
  Quelldateien jeder Plattform. Nativer Code braucht eine Binärdatei je
  CPU-Architektur und C-Bibliothek, jede reproduzierbar gebaut, signiert und
  mit der PHP-Referenz verglichen.
* **Arbeit an Nutzdaten bringt wenig, und das Mittel entscheidet.**
  Request-Bodys zu bauen bringt nichts: Die Kodierer von PHP sind C-Code. Beim
  Lesen von Antworten zahlt FFI für jedes Ergebnis, das PHP als Arrays braucht,
  ein :literal:`json_decode()`, ein Drittel der Zeit des eigenen XML-Lesers von
  PHP. Dieselben Rust-Leser als PHP-Erweiterung lasen XML 2,0- bis 2,5-mal so
  schnell wie das schnellste PHP und CSV 2,4- bis 3,8-mal so schnell wie ein
  :literal:`preg_match_all()`, das schnellste dafür gefundene PHP. Ganze
  Aufgaben ändern sich weniger: Der Import der Extensionliste durch TYPO3 Core,
  mit den Transaktionen des Core und seinen 50 Zeilen je Anweisung für einen
  Datenbankserver, lief über FFI 1,00- bis 1,08-mal und mit der Erweiterung
  1,26- bis 1,40-mal so schnell. Bei TextDB machte das Bündeln der
  Schreibvorgänge in die Datenbank Importe 18- und 33-mal so schnell; siehe
  :ref:`native-code-payload`.

Die Empfehlung lautet: Der Request-Pfad bleibt in PHP und wird zuerst dort
optimiert. Dieser ADR öffnet nativen Code nur für Offline-Massenverarbeitung
auf der Kommandozeile, sobald die festgelegten Kriterien erfüllt sind. Im
Request-Pfad bleibt nativer Code über Phase 3 und einen neuen ADR möglich,
eine Frage, die die Schätzungen für Hosts mit vielen Adressen offenhalten.
Die Einzelheiten stehen in :ref:`native-code-plan`. Für Importe und andere
Arbeit an Nutzdaten gilt die Reihenfolge: die Schreibvorgänge in die
Datenbank bündeln, die C-Funktionen von PHP nutzen und erst dann einen Leser
als PHP-Erweiterung in einem getrennten Paket erwägen; siehe
:ref:`native-code-payload-verdict`.

.. _native-code-method:

Methode und Umgebung
====================

Vier Skripte lieferten die Zahlen:

* :file:`measure-php-baseline.php` misst allein den PHP-Kern, einschließlich
  Requests über Loopback. Es braucht keinen nativen Code.
* :file:`compare-native.php` führt einen Differenzialtest des PHP-Kerns gegen
  den Prototyp aus und misst danach beide.
* :file:`measure-like-for-like.php` misst die Vergleiche, in denen beide
  Seiten dieselben PHP-Werte liefern, und die Bestandteile der Schätzung in
  :ref:`native-code-request-share`.
* :file:`web-sapi-probe.php` zeigt, was ein Web-Request mit FFI tun darf.

Ein Messwert ist der Median aus sieben Runden nach einem Aufwärmlauf. Die
beiden Messskripte liefen dreimal hintereinander, in einer Sitzung auf einer
geteilten virtuellen Maschine. Die Tabellen nennen den niedrigsten und den
höchsten der drei Mediane; ein einzelner Wert bedeutet, dass alle drei nach
Rundung übereinstimmen. Eine solche Spanne zeigt die Streuung innerhalb dieser
Sitzung. Sie ist kein Konfidenzintervall: Ein späterer Lauf unter anderer Last
ergab mehrere Werte außerhalb der Spannen; siehe :ref:`native-code-rerun`. Die
Werte von :file:`measure-php-baseline.php` enthalten je Operation einen
Closure-Aufruf, der 11–18 ns dauerte.

Eine spätere Messreihe mit dem aktuellen Stand des Prototyps führte
:file:`measure-php-baseline.php --end-to-end` und
:file:`measure-like-for-like.php` am selben Tag zwischen 11:11 und 11:18 UTC
dreimal abwechselnd aus. Das zweite Skript führt alle seine Varianten in
denselben 21 Runden aus, in einer Reihenfolge, die von Runde zu Runde
weiterrückt, und erfasst die CPU-Zeit des Prozesses
(:literal:`getrusage()`) und die Wanduhrzeit. Es prüft jedes Ergebnis gegen
den PHP-Kern, bevor es misst. Seine Werte sind Mediane der CPU-Zeit. Die
1-Minuten-Last lag zu Beginn dieser Läufe bei 1,6–3,8. Zwei der drei Läufe
wurden wiederholt, weil die CPU-Zeit des geschützten Requests zwischen ihrer
schnellsten und ihrer langsamsten Runde um den Faktor 1,43 und 1,83 abwich;
über 1,25 gilt ein Lauf als zu unruhig. Beide Wiederholungen ergaben für den
geschützten Request eine höhere CPU-Zeit, 705 µs statt 513 µs und 808 µs
statt 661 µs, was jeden daraus berechneten Anteil senkt. Die Messreihen der
Nutzdatenstudie aus :ref:`native-code-payload` liefen zur selben Zeit auf
derselben Maschine: die Messreihe mit JIT, ihr Datenbankanteil und die zweite
einfache Messreihe, nacheinander von 11:08 bis 11:18 UTC. Beide Wiederholungen
liefen, während die zweite einfache Messreihe lief. Die spätere Messreihe und
jeder Vergleich mit ihr tragen diese Last. Die Läufe der ersten
Messreihe wurden nicht wiederholt, obwohl zwei von ihnen dieselbe Grenze
überschreiten: Ihre Quotienten betrugen 1,089, 1,318 und 1,251.

Eine dritte Messreihe führte dieselben beiden Skripte zwischen 13:55 und
14:02 UTC dreimal abwechselnd aus. Ihr Stand von
:file:`measure-like-for-like.php` ergänzt eine zweite Adressform, einen Host,
den ein DNS-Server auf Loopback auflöst, und das erste Laden der Bibliothek
in einem neuen Prozess; siehe :ref:`native-code-request-share`. Das Skript
wendet die Grenze selbst an: Über 1,25 schreibt es seinen Bericht und endet
mit Status 3. Zwei Läufe wurden deshalb wiederholt, bei 1,32 und 1,38, und
diesmal ergaben die Wiederholungen für den geschützten Request eine
niedrigere CPU-Zeit, 639 µs statt 648 µs und 545 µs statt 631 µs. Die
veröffentlichten Läufe hatten Quotienten von 1,19–1,22, und die
1-Minuten-Last lag zu ihrem Beginn bei 2,0–2,7. Die ersetzten Berichte beider
Messreihen sind ebenfalls veröffentlicht.

Differenzen, Anteile und Faktoren werden innerhalb jedes Laufs berechnet und
dann als niedrigstes und höchstes der drei Ergebnisse angegeben. Aus den Enden
zweier veröffentlichter Spannen lassen sie sich nicht nachrechnen. Als
Schätzung bezeichnete Werte sind aus Messungen abgeleitet und wurden nicht
selbst gemessen. Die Berichte aller zitierten Läufe liegen in
:file:`Build/Research/RustFfi/measurements/`, zusammen mit den Formeln der
abgeleiteten Werte.

.. list-table:: Messumgebung am 2026-12-06
    :header-rows: 1

    * - Merkmal
      - Wert
    * - Quellstand
      - Branch :literal:`main` bei Commit :literal:`417121d`. Die beiden
        späteren Messreihen liefen auf dem Branch dieses Vorschlags, der den
        PHP-Kern dieses Commits unverändert lässt.
    * - Maschine
      - KVM-Gast mit 4 virtuellen CPUs, Intel Xeon mit 2,30 GHz, 16 GB
        Arbeitsspeicher. Auf derselben Maschine liefen andere Aufgaben; die
        1-Minuten-Last lag zu Beginn der sechs Läufe zwischen 3,0 und 4,3.
    * - Betriebssystem
      - Linux 6.18.44 auf x86-64, glibc 2.39
    * - PHP
      - 8.3.6, Kommandozeile, nicht threadsicher; Opcode-Cache für die
        Kommandozeile aus und JIT aus, sofern nicht anders angegeben;
        :literal:`ffi.enable=preload`
    * - Transport
      - libcurl 8.5.0; TYPO3 Core 14.3.12, Guzzle 8.6.2, Promises 3.2.0, PSR-7
        3.6.0
    * - Rust
      - rustc 1.97.0 und cargo 1.97.0; Release-Profil mit
        Link-Time-Optimierung, einer Codegen-Einheit, Unwinding bei Panics und
        Überlaufprüfungen
    * - Prototyp, wie gemessen
      - :file:`libhttp_guard_native.so`, 469.792 Bytes, SHA-256
        :literal:`b8c088360ef979d6162d247fcca788d811403058b7b3118ced882f1acd4eef43`,
        gebaut aus dem ersten Stand des Prototyps
    * - Prototyp, aktueller Stand
      - 472.352 Bytes, SHA-256
        :literal:`e5d6c0a96f7915ffb027ed57eee63d1059fec7ca5b879a3eb46cf98d31735420`.
        Dieser Stand prüft mehr an der Grenze; siehe
        :ref:`native-code-boundary`. Der Differenzialtest wurde mit ihm
        wiederholt. Von den Zeitmessungen verwendeten ihn nur die beiden
        späteren Messreihen.

.. code-block:: bash
    :caption: Befehle der Messreihe, ausgeführt im Verzeichnis der Extension

    (cd Build/Research/RustFfi && cargo build --release --locked)
    php Build/Research/RustFfi/compare-native.php
    env -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u NO_PROXY \
        -u http_proxy -u https_proxy -u all_proxy -u no_proxy \
        php Build/Research/RustFfi/measure-php-baseline.php --end-to-end
    php -d opcache.enable_cli=1 Build/Research/RustFfi/measure-php-baseline.php
    php -d opcache.enable_cli=1 -d opcache.jit_buffer_size=64M -d opcache.jit=tracing \
        Build/Research/RustFfi/measure-php-baseline.php
    php Build/Scripts/benchmark-policy.php

.. code-block:: bash
    :caption: Erste Reihe der späteren Messung; die beiden anderen schrieben baseline-5 und like-for-like-2, baseline-6 und like-for-like-3

    env -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u NO_PROXY \
        -u http_proxy -u https_proxy -u all_proxy -u no_proxy \
        php Build/Research/RustFfi/measure-php-baseline.php --end-to-end \
        --report=Build/Research/RustFfi/measurements/baseline-4.json
    php Build/Research/RustFfi/measure-like-for-like.php --rounds=21 \
        --baseline=Build/Research/RustFfi/measurements/baseline-4.json \
        --report=Build/Research/RustFfi/measurements/like-for-like-1.json

Die dritte Messreihe führte dieselben beiden Befehle aus und schrieb
:file:`baseline-7.json` bis :file:`baseline-9.json` und
:file:`like-for-like-4.json` bis :file:`like-for-like-6.json`.

Der Vergleich und die Basismessung mit :literal:`--end-to-end` liefen dreimal,
die beiden Varianten der Basismessung mit Opcode-Cache je einmal und die
Policy-Referenz dreimal. Der Lauf mit Opcode-Cache auf der Kommandozeile
änderte die Werte je Aufruf kaum: 2,90 µs für eine öffentliche IPv4-Adresse
statt 3,07–3,41 µs. Der Lauf mit dem Tracing-JIT steht unter
:ref:`native-code-alternatives`.

.. _native-code-rerun:

Streuung zwischen Sitzungen
---------------------------

Beide Messskripte liefen um 02:42 UTC noch einmal auf derselben Maschine, etwa
80 Minuten nach der Messreihe, während einer automatisierten Prüfung dieses
Vorschlags. Die Last lag dabei bei 2,3. Der Differenzialtest meldete dieselben
Zahlen und keinen Unterschied. Mehrere Zeiten liegen außerhalb der Spannen der
Messreihe:

.. list-table:: Die Messreihe aus drei Läufen und der spätere Lauf
    :header-rows: 1

    * - Wert
      - Drei Läufe
      - Späterer Lauf
    * - Geschützter Request über Loopback
      - 656–715 µs
      - 512 µs
    * - Guzzle-Client ohne den Guard
      - 192–349 µs
      - 169 µs
    * - Was der Guard einem Guzzle-Request hinzufügt
      - 344–464 µs
      - 344 µs
    * - cURL-Erweiterung von PHP, direkt aufgerufen
      - 45,1–58,6 µs
      - 78,5 µs
    * - Anteil des direkten cURL-Aufrufs am geschützten Request
      - 7–8 %
      - 15 %
    * - Policyprüfung für diesen Request
      - 20,5–24,2 µs
      - 19,4 µs
    * - Anteil der Policyprüfung am geschützten Request
      - 3,0–3,4 %
      - 3,8 %
    * - Start eines Hilfsprozesses
      - 816–912 µs
      - 732 µs
    * - Eine öffentliche IPv6-Adresse in PHP klassifizieren
      - 5,01–6,07 µs
      - 4,75 µs
    * - Beschleunigung dieser Klassifikation
      - 7,3–8,3×
      - 6,9×
    * - 200.000 Textzeilen in PHP gruppieren
      - 325–369 ms
      - 235 ms
    * - Beschleunigung der Gruppierung
      - 3,6–4,1×
      - 3,7×
    * - Beschleunigung bei gleichem Ergebnis, niedrigste und höchste
      - 3,3–8,3×
      - 3,7–6,9×

Die meisten Zeiten des späteren Laufs sind niedriger; der direkte cURL-Aufruf
ist höher. Die Ergebnisse hängen nicht davon ab, welcher Lauf zugrunde liegt:
Die Policyprüfung macht wenige Prozent des geschützten Requests aus, der
größte Teil des Requests vergeht im PHP-Prozess rund um den Transfer, und die
Gruppierung bleibt unter dem Faktor fünf. Anteile, die diese Seite auf
Zehntelprozent angibt, beschreiben die drei Läufe und nicht mehr. Die spätere
Messreihe mit dem aktuellen Stand, siehe :ref:`native-code-method`, ergab für
den geschützten Request 625–858 µs Wanduhrzeit und 607–808 µs CPU-Zeit und
für den direkten cURL-Aufruf 46,1–82,5 µs; die dritte Messreihe ergab
568–668 µs, 545–639 µs und 77,5–82,4 µs.

.. _native-code-php-cost:

Wo der PHP-Kern Zeit verbraucht
===============================

.. list-table:: Fester Aufwand
    :header-rows: 1

    * - Operation
      - Zeit
    * - :literal:`GuardConfig::fromArray()` mit der Standardkonfiguration
      - 97–101 µs
    * - :literal:`GuardConfig::fromArray()` mit 128 Endpoints
      - 3,38–3,74 ms
    * - :literal:`new AddressClassifier()`
      - 401–434 µs
    * - davon Lesen von :file:`address-rules.json` (26 KB)
      - 3,11–3,19 µs
    * - davon :literal:`json_decode()`
      - 75,7–76,7 µs
    * - davon 129 Aufrufe von :literal:`Cidr::parse()` für 93 Netze
      - 246–258 µs
    * - Was wäre, wenn: :literal:`require` der vorkompilierten Tabellen ohne
        Opcode-Cache
      - 165–186 µs
    * - Was wäre, wenn: dasselbe mit Opcode-Cache (zwei Einzelläufe)
      - 53–95 ns

Die beiden Was-wäre-wenn-Zeilen messen ein bloßes :literal:`require` einer
PHP-Datei, die die beiden Nachschlagetabellen des Klassifikators zurückgibt.
Die Zeile mit Opcode-Cache nennt zwei Einzelläufe auf der Kommandozeile: 95 ns
mit Opcode-Cache und 53 ns zusätzlich mit dem Tracing-JIT. Ein Klassifikator,
der eine solche Datei lädt, wurde nicht gebaut.

Mit PHP-FPM, dem PHP-Modul von Apache oder CGI behält PHP zwischen
Web-Requests keine Objekte. Die Extension registriert ihre Middleware, sobald
TYPO3 gestartet ist: :literal:`RegisterGuardListener` behandelt
:literal:`BootCompletedEvent` und löst die Policy-Engine auf, deren Factory
den Klassifikator erzeugt und die geprüfte Konfiguration braucht. Nach dieser
Verdrahtung zahlt jeder TYPO3-Request und jedes Kommando den festen Aufwand
einmal, ob er HTTP sendet oder nicht. Das wurde aus dem Code gelesen. In einer
laufenden TYPO3-Instanz wurde es nicht gemessen. Ein Server, der die
gestartete Anwendung in einem langlebigen Worker hält, würde den festen
Aufwand einmal je Worker zahlen; ein solcher Aufbau wurde nicht untersucht.

.. list-table:: Aufwand je Aufruf
    :header-rows: 1

    * - Operation
      - Zeit
    * - :literal:`AddressClassifier::classify()`, öffentliche IPv4-Adresse
      - 3,07–3,41 µs
    * - :literal:`AddressClassifier::classify()`, private IPv4-Adresse
      - 2,89–2,94 µs
    * - :literal:`AddressClassifier::classify()`, öffentliche IPv6-Adresse
      - 5,17–5,57 µs
    * - :literal:`AddressClassifier::classify()`, IPv4-gemappte IPv6-Adresse
      - 3,16–3,35 µs
    * - :literal:`Cidr::address()`, IPv4
      - 1,02–1,10 µs
    * - davon :literal:`inet_pton()` selbst
      - 44–52 ns
    * - :literal:`inet_pton()` innerhalb von
        :literal:`NativeOperation::attempt()`
      - 578–592 ns
    * - :literal:`AddressClassifier::contains()`
      - 1,02–1,12 µs
    * - :literal:`Cidr::parse()`
      - 2,77–3,75 µs
    * - :literal:`TargetNormalizer::normalize()`
      - 6,52–6,74 µs
    * - :literal:`DnsPacketCodec::query()`
      - 0,97–1,21 µs
    * - :literal:`DnsPacketCodec::decode()`, CNAME, zwei A-Records und OPT
      - 10,3–11,9 µs
    * - :literal:`hash_hmac('sha256', …)` eines Hostnamens
      - 1,10–1,20 µs
    * - :literal:`DecisionReporter::report()` mit gehashtem Host und einer
        Logzeile
      - 3,31–3,49 µs
    * - :literal:`RuntimeSupport::assertSupported()`
      - 7,78–8,85 µs

.. list-table:: Policyprüfung mit 128 Endpoint-Profilen; ohne DNS, Netzwerk und Logziel
    :header-rows: 1

    * - Aufgelöste Adressen
      - :literal:`PolicyEngine::evaluate()`
    * - 1
      - 21,4–23,7 µs
    * - 4
      - 43,5–45,3 µs
    * - 16
      - 124–148 µs
    * - 64
      - 434–473 µs

Eine Auflösung trägt höchstens 64 Adressen; das ist der Standardwert und die
Obergrenze von :literal:`resolver.maxAddresses`. Die Policy-Referenz des
Repositorys, :file:`Build/Scripts/benchmark-policy.php`, verwendet diesen
ungünstigsten Fall. Drei lokale Läufe ergaben einen Median von 0,40–0,41 ms
und ein 95. Perzentil von 0,44–0,48 ms bei einer Grenze von 2 ms. Die
dokumentierte GitHub-Referenz ist ein 95. Perzentil von 0,604912 ms, gemessen
mit PHP 8.5.11 auf anderer Hardware; siehe :ref:`assessment-reconciliation`.

.. list-table:: Ein HTTP-Request über Loopback, neue Verbindung je Request
    :header-rows: 1

    * - Client
      - Gesamtzeit
      - CPU-Zeit des PHP-Prozesses
    * - cURL-Erweiterung von PHP, direkt aufgerufen
      - 45,1–58,6 µs
      - 28,3–35,9 µs
    * - Guzzle-Client ohne Guard
      - 192–349 µs
      - 162–297 µs
    * - Guzzle-Client ohne Guard, für jeden Request mit neuem Multi-Handler
        neu aufgebaut
      - 287–370 µs
      - 247–329 µs
    * - Geschützter Endpoint-Client
      - 656–715 µs
      - 601–647 µs
    * - Geschützter Endpoint-Client, für jeden Request neu erzeugt
      - 0,65–1,09 ms
      - 0,60–1,00 ms

Der Server ist der eingebaute Webserver von PHP auf derselben Maschine. Es
gibt kein TLS, und ein fester Resolver antwortet anstelle von DNS. Ein echter
Request fügt jeder Zeile Netzwerklatenz, einen TLS-Handshake und DNS-Abfragen
hinzu. Ein geschützter Request baute einen Verbindungsplan: Das Skript zählte
ein Entscheidungsereignis und einen Resolver-Aufruf.
:literal:`PolicyEngine::evaluate()` dauerte für diesen Request 20,5–24,2 µs.

Was die Zahlen zeigen:

* Die Policyprüfung machte 3,0–3,4 % eines geschützten Requests aus und
  4,4–6,1 % dessen, was der Guard einem Guzzle-Request hinzufügt. Im späteren
  Lauf waren es 3,8 % und 5,6 %. Die Klassifikation einer IPv4-Adresse macht
  etwa 0,4 % des geschützten Requests aus.
* Die Protokollarbeit ist bereits nativ. Der direkte cURL-Aufruf machte in den
  drei Läufen 7–8 % des geschützten Requests aus und im späteren Lauf 15 %.
  Der Rest vergeht im PHP-Prozess rund um den Transfer: PSR-7-Objekte,
  Promises und Middleware in Guzzle, danach Optionsprüfungen, die
  Transferlease und ihr eigener Multi-Handler im Guard. Diese Messungen
  schlüsseln diesen Teil nicht weiter auf.
* Ein Teil davon ist bekannt. :literal:`RuntimeSupport::assertSupported()`
  lief je geschütztem Request zweimal; das sind 15,6–17,7 µs. Die Aufrufe
  wurden einmalig mit einer instrumentierten Kopie der Klasse gezählt; diese
  Prüfung ist nicht Teil des Repositorys.
* Der feste Aufwand ist größer als der Policy-Aufwand eines Requests. Der
  Aufbau des Klassifikators kostet so viel wie 17–20 Policyprüfungen mit einer
  Adresse.
* Erst viele Adressen ergeben eine Summe, die sich einzusparen lohnt. Mit
  64 Adressen der Form :literal:`2001:4860:abcd:1::n` dauert die Prüfung
  434–473 µs; davon entfallen 246–289 µs auf ihre Klassifikation. Öffentliche
  IPv6-Adressen in den /12-Blöcken der regionalen Vergabestellen kosten PHP
  mehr; :ref:`native-code-request-share` setzt beides ins Verhältnis zu einem
  ganzen Request.

.. _native-code-prototype:

Der PHP-Kern im Vergleich mit dem Rust-Prototyp
===============================================

Der Prototyp ist eine Rust-Bibliothek ohne Abhängigkeiten außer der
Standardbibliothek. Er implementiert Adressklassifikation, das Dekodieren von
DNS-Antworten und eine Gruppierung von Textzeilen hinter 12 C-Funktionen. PHP
bleibt der einzige Leser des Regelkorpus und übergibt die Regeln über die
C-Schnittstelle. :file:`NativeKernel.php` wandelt native Ergebnisse in die
Werte zurück, die der PHP-Kern liefert, damit beide bei gleichem Ergebnis
verglichen und gemessen werden können.

.. _native-code-differential:

Differenzialtest
----------------

Jeder Lauf vergleicht dieselben deterministischen Eingaben, erzeugt mit einem
festen Startwert. Die Messreihe machte 171.701 Vergleiche, einen je Fall, mit
130.205 verschiedenen Eingaben; die übrigen Fälle wiederholen eine Eingabe, in
anderer Form oder mit einem anderen Parameter.

* 73.002 Adresstexte, davon 68.869 verschiedene: die Fälle des Korpus, die
  erste und letzte Adresse jedes Korpusnetzes und ihre Nachbarn in mehreren
  Schreibweisen, handgeschriebene Syntax-Grenzfälle, zufällige Adressen und
  zufällige Mutationen. Der PHP-Kern akzeptiert 39.356 und lehnt 33.646 ab.
* 33.467 gepackte Adressen, klassifiziert in einem Aufruf je Adressfamilie.
  Sie sind die kanonischen Adressen der akzeptierten Texte in binärer Form
  und bringen keine eigene Eingabe hinzu.
* 65.196 DNS-Antworten, davon 61.324 verschiedene: gültige, jedes ihrer
  Präfixe, Bitkipper in jedem Byte, Zeigerketten rund um die Grenze,
  übergroße Pakete und zufällige Mutationen. Der PHP-Codec liefert für 8.670
  Records, meldet 6 als abgeschnitten und lehnt den Rest mit
  :literal:`resolution_unverified` (54.824) oder :literal:`resolution_limit`
  (1.696) ab.
* 36 Gruppierungen: 12 Eingaben, darunter 200.000 erzeugte Ereigniszeilen,
  jede mit drei Werten für die Zahl der ausgegebenen Einträge. Der Kern hat
  keine Gruppierung; die Referenz ist eine für den Test geschriebene
  PHP-Implementierung in :file:`inputs.php`.

Alle drei Läufe meldeten keinen Unterschied. Als einmalige Prüfung des Tests
selbst wurden nacheinander 20 absichtliche Fehler in den Rust-Code eingebaut.
Der Test meldete 19. Die verbleibende Änderung ließ das Verhalten unverändert,
weil eine zweite Prüfung dieselbe Eingabe ablehnt. Diese Prüfung ist nicht
automatisiert und nicht Teil des Repositorys.

Eine automatisierte Prüfung fand danach Pfade, die der Test nicht erreichte.
Der Test des aktuellen Stands vergleicht deshalb auch die Adressfamilie jedes
Textergebnisses, klassifiziert jede IPv4-Adresse im Batch-Aufruf noch einmal
als IPv4-gemappte IPv6-Adresse, klassifiziert jede gepackte Adresse mit einem
eigenen Aufruf, macht zwei ungültige Batch-Aufrufe und legt nacheinander 256
Adapter mit je acht Proben an. Fünf weitere Fehler in diesen Pfaden und einer
im Adapter wurden nacheinander eingebaut: eine gemappte Adresse mit
vertauschten Bytes, ein einzelner gepackter Aufruf, der seine Eingabe
ignoriert, eine falsche Adressfamilie, ein falsches Flag-Bit im
Batch-Eintrag, ein falscher Record-Typ für AAAA-Antworten und eine eigene
Bindung für jeden Adapter. Der Test meldete jeden mit 344 bis 55.344
Unterschieden, und die Rust-Unit-Tests erkannten die fünf Fehler in Rust.

Eine spätere Prüfung fand, dass kein Adresstext ein Byte ab 0x80 enthielt,
sodass ein Parser, der solche Bytes verwarf, den Test und die Rust-Unit-Tests
bestand. Der Test enthält jetzt 5.023 solche Texte mit einem eigenen
Startwert: 23 von Hand geschriebene (Leer- und unsichtbare Zeichen,
vollbreite Ziffern, Buchstaben, Doppelpunkt und Punkt, einzelne Bytes) und
5.000 Abwandlungen gültiger Schreibweisen. Die Adresstexte enthalten 40
Bytewerte unter 0x80 und 127 der 128 ab 0x80. Der Test des aktuellen Stands
hat 227.563 Fälle mit 135.210 verschiedenen Eingaben und macht 305.587
Vergleiche: Jeder Text wird zweimal verglichen, als Drop-in-Ergebnis und als
Datensatz, die zwei ungültigen Batch-Aufrufe einmal. Er fand keinen
Unterschied; :file:`measurements/differential-current.json` ist sein Bericht.
Ein Parser, der jedes Byte ab 0x80 verwirft, ergab 9.430 Unterschiede und
fiel durch einen neuen Rust-Unit-Test. Die Fehler wurden in Kopien eingebaut;
auch diese Prüfungen sind nicht Teil des Repositorys.

Der Test belegt Übereinstimmung für diese Eingaben mit einer C-Bibliothek. Er
ist kein abdeckungsgesteuertes Fuzzing und kein Äquivalenzbeweis.

.. _native-code-timings:

Messwerte
---------

.. list-table:: Eine Operation je Aufruf
    :header-rows: 1

    * - Operation
      - PHP-Kern
      - Nativ, nur Aufruf
      - Nativ, gleiches PHP-Ergebnis
      - Faktor
    * - Öffentliche IPv4-Adresse klassifizieren
      - 2,81–3,24 µs
      - 261–264 ns
      - 527–538 ns
      - 5,3–6,0×
    * - Private IPv4-Adresse klassifizieren
      - 2,76–2,88 µs
      - 243–371 ns
      - 513–885 ns
      - 3,3–5,4×
    * - Öffentliche IPv6-Adresse klassifizieren
      - 5,01–6,07 µs
      - 407–411 ns
      - 683–733 ns
      - 7,3–8,3×
    * - IPv4-gemappte IPv6-Adresse klassifizieren
      - 2,95–3,77 µs
      - 295–300 ns
      - 561–578 ns
      - 5,3–6,7×
    * - DNS-Antwort mit CNAME, zwei A-Records und OPT dekodieren
      - 9,9–11,4 µs
      - 1,41–1,46 µs
      - 2,70–2,88 µs
      - 3,6–3,9×
    * - DNS-Antwort mit CNAME, 64 AAAA-Records und OPT dekodieren
      - 150–166 µs
      - 9,8–10,0 µs
      - 35,8–37,7 µs
      - 4,0–4,6×

„Nur Aufruf“ ist der FFI-Aufruf, der das Ergebnis in eine C-Struktur schreibt.
„Gleiches PHP-Ergebnis“ baut zusätzlich das Objekt oder Array auf, das der
PHP-Kern liefert; der Faktor vergleicht diese Spalte mit PHP.

.. list-table:: Viele Operationen
    :header-rows: 1

    * - Arbeitslast
      - PHP-Kern
      - Nativ
      - Faktor
    * - 64 IPv6-Adressen, ein nativer Aufruf je Adresse
      - 246–289 µs
      - 42,3–59,5 µs
      - 4,9–5,9×
    * - 64 IPv6-Adressen, ein nativer Aufruf für alle, einschließlich Packen,
        ohne kanonischen Text
      - 246–289 µs
      - 19,8–20,2 µs
      - 12,3–14,3×
    * - 10.000 IPv4-Adressen, ein nativer Aufruf für alle, Eingabe bereits
        gepackt
      - 30,0–37,4 ms
      - 1,96–2,09 ms
      - 14,7–19,1×
    * - 200.000 Textzeilen gruppieren und die 20 häufigsten ausgeben
      - 325–369 ms
      - 89,6–90,4 ms
      - 3,6–4,1×
    * - Regeltabellen aus dem Korpus aufbauen
      - 387–388 µs
      - 351–353 µs
      - 1,1×

Drei Zeilen vergleichen nicht Gleiches mit Gleichem:

* Mit einem nativen Aufruf für 64 Adressen liefert der Adapter Arrays ohne
  den kanonischen Text, den :literal:`PolicyEngine` liest. Mit denselben
  Objekten wie der PHP-Kern war ein Aufruf für alle nicht schneller als ein
  Aufruf je Adresse: 5,6–5,7× gegenüber 5,7–5,8× in der späteren Messreihe.
* Die Zeile mit 10.000 Adressen: PHP klassifiziert Adresstexte, während der
  native Aufruf dieselben Adressen als gepackte Bytes erhält, so wie ein
  Werkzeug sie hätte, das binäre Datensätze liest.
* Der Tabellenaufbau: Der native Aufbau lässt die Schemaprüfung aus, die
  :literal:`new AddressClassifier()` vornimmt. Mit dieser Prüfung dauerte der
  native Aufbau in der späteren Messreihe 406–421 µs gegenüber 357–367 µs in
  PHP, also 0,87–0,88×.

Bei gleichem Ergebnis betragen die Faktoren der Messreihe deshalb 3,3–8,3×.

.. list-table:: Die Grenze selbst
    :header-rows: 1

    * - Operation
      - Zeit
    * - Leerer Schleifendurchlauf
      - 2 ns
    * - Aufruf einer eingebauten PHP-Funktion (:literal:`abs()`)
      - 8 ns
    * - Aufruf einer PHP-Closure
      - 15–17 ns
    * - FFI-Aufruf einer Funktion, die ihr Argument zurückgibt
      - 53–56 ns
    * - :literal:`FFI::cdef()`: Deklarationen parsen, Bibliothek laden und
        entladen
      - 46,2–47,8 µs
    * - Dasselbe mit Versionsprüfung und Pufferanlage
      - 53,8–55,3 µs

Was die Zahlen zeigen:

* Kompilierter Code ist bei diesen Operationen um ein Mehrfaches schneller.
  Das PHP-Handbuch warnt: „it makes no sense to use the FFI extension for
  speed“. Dieser Satz bezieht sich auf das Lesen von FFI-Datenstrukturen; er
  beschreibt keine Aufrufe in kompilierten Code, der die Arbeit erledigt.
* Etwa die Hälfte der verbleibenden Zeit ist wieder PHP: Der Aufruf allein
  dauert 261–264 ns, dasselbe Ergebnis als PHP-Objekt 527–538 ns.
* Schätzung für einen Request: Für einen Host mit einer Adresse würde ein
  nativer Klassifikator 3,18–3,59 µs einer Prüfung einsparen, die
  21,4–23,7 µs dauert. Beide Werte gelten für Adressen der Form
  :literal:`2001:4860:abcd:1::n`, die die Prüfung verwendet; die Einsparung
  ist ein Vierundsechzigstel der Differenz in der Zeile mit einem nativen
  Aufruf je Adresse. Bei einer IPv4-Adresse beträgt die Einsparung
  1,99–2,70 µs, bei der öffentlichen IPv6-Adresse der Tabelle oben
  4,33–5,34 µs. In der Engine wurde das nicht gemessen, weil
  :literal:`PolicyEngine` nur die finale PHP-Klasse annimmt.
* Schätzung für 64 Adressen: Nach den Tabellen oben würde eine native
  Klassifikation 203–230 µs einer Prüfung einsparen, die 434–473 µs dauert,
  etwa die Hälfte. Das gilt für die Form :literal:`2001:4860:abcd:1::n`, die
  der PHP-Klassifikator im ersten von sieben Durchläufen über die vergebenen
  Präfixe findet. Öffentliche IPv6-Adressen in den /12-Blöcken der regionalen
  Vergabestellen brauchen alle sieben. In der dritten Messreihe dauerte die
  Prüfung von 64 Adressen für die erste Form 415–423 µs, wovon eine native
  Klassifikation 202 µs einsparen würde, und für die Form
  :literal:`2600:4860:abcd:1::n` 488–494 µs, wovon sie 269–274 µs einsparen
  würde.
* Ohne Preloading wird die Bibliothek vor ihrem ersten Aufruf geladen. Auf
  der Kommandozeile dauerte das erste Laden in einem neuen Prozess in der
  dritten Messreihe 229–248 µs CPU-Zeit, jedes weitere Laden in diesem
  Prozess 56–58 µs; die 53,8–55,3 µs der Tabelle sind solche weiteren
  Ladevorgänge. Das erste Laden kostet so viel, wie eine native
  Klassifikation bei 73–79 Adressen der ersten Form und bei 54–59 der
  zweiten einspart. In einem Web-Request mit :literal:`ffi.enable=true`
  dauerte das erste :literal:`FFI::cdef()` des Requests 112–230 µs, so viel,
  wie 21–116 Klassifikationen zu je 1,99–5,34 µs einsparen; siehe
  :ref:`native-code-ffi`.
* Der Aufbau der Tabellen über die C-Schnittstelle ist nicht schneller. Die
  1,1× der Tabelle gelten nur ohne die Schemaprüfung des PHP-Konstruktors;
  mit ihr war der native Aufbau langsamer. Lesen, Prüfen und Parsen des
  Korpus bleiben bewusst in PHP, und danach überquert jede Regel die Grenze
  einzeln.
* Massenverarbeitung zeigt die größten Faktoren, aber kleine Summen: 10.000
  Adressen kosten PHP 30,0–37,4 ms. Hochgerechnet aus dem Wert der Gruppierung
  braucht PHP zehn Sekunden für etwa 5–6 Millionen Zeilen.

.. _native-code-request-share:

Native Klassifikation in einem geschützten Request
--------------------------------------------------

Was eine native Klassifikation einsparen könnte, hängt davon ab, auf wie viele
Adressen der Host eines Requests auflöst und welche Adressen das sind. Der
Anteil an der CPU-Zeit eines geschützten Requests für :literal:`n` Adressen
ist eine Schätzung:

.. code-block:: text

    share(n) = n × Δ / (G + E(n) − E(1))

* Δ ist die je Adresse eingesparte CPU-Zeit: die PHP-Zeit für 64 Adressen
  einer Form, etwa :literal:`2001:4860:abcd:1::1` bis :literal:`::40`,
  abzüglich der Zeit eines nativen Aufrufs je Adresse, der die Objekte des
  Kerns liefert, geteilt durch 64.
* G ist die CPU-Zeit eines geschützten Requests über Loopback, dessen Host
  auf eine Adresse auflöst, aus
  :file:`measure-php-baseline.php --end-to-end`. Dort antwortet ein fester
  Resolver, G enthält also keine DNS-Arbeit.
* E(n) ist die CPU-Zeit von :literal:`PolicyEngine::evaluate()` mit
  :literal:`n` Adressen derselben Form und 128 Endpoint-Profilen, mit
  demselben festen Resolver. G + E(n) − E(1) schätzt einen geschützten
  Request, dessen Host auf :literal:`n` Adressen auflöst.

Der Anteil der Klassifikation in PHP verwendet statt Δ die PHP-Zeit je
Adresse. :file:`measure-like-for-like.php` berechnet beide aus seinem Bericht
und dem Bericht der Basismessung, den es erhält.

Der PHP-Klassifikator sucht eine globale IPv6-Adresse in sieben Durchläufen
unter den vergebenen Präfixen, die längsten zuerst. Die ersten beiden
Messreihen verwendeten die Form :literal:`2001:4860:abcd:1::n`, die er im
ersten Durchlauf in :literal:`2001:4800::/23` findet. Öffentliche Adressen in
den /12-Blöcken der regionalen Vergabestellen, etwa
:literal:`2606:2800:220:1:248:1893:25c8:1946` aus der Vergleichstabelle, findet
er erst im siebten Durchlauf, wie :literal:`2600:4860:abcd:1::n` in
:literal:`2600::/12`. Die dritte Messreihe maß beide Formen. In PHP dauerte die
zweite Form je Adresse 1,06–1,13 µs länger; der native Aufruf dauerte bei
beiden 0,66–0,67 µs.

.. list-table:: Dritte Messreihe, Adressen der Form 2001:4860:abcd:1::n
    :header-rows: 1

    * - Aufgelöste Adressen
      - Geschätzte CPU-Zeit des Requests
      - Klassifikation in PHP
      - Eingespart durch native Klassifikation
    * - 1
      - 545–639 µs
      - 0,6–0,7 %
      - 0,5–0,6 %
    * - 4
      - 566–660 µs
      - 2,3–2,7 %
      - 1,9–2,2 %
    * - 16
      - 642–736 µs
      - 8,3–9,5 %
      - 6,9–7,9 %
    * - 64
      - 0,94–1,03 ms
      - 23,6–26,0 %
      - 19,5–21,5 %

.. list-table:: Dritte Messreihe, Adressen der Form 2600:4860:abcd:1::n
    :header-rows: 1

    * - Aufgelöste Adressen
      - Geschätzte CPU-Zeit des Requests
      - Klassifikation in PHP
      - Eingespart durch native Klassifikation
    * - 1
      - 545–639 µs
      - 0,8–0,9 %
      - 0,7–0,8 %
    * - 4
      - 569–663 µs
      - 3,0–3,4 %
      - 2,6–3,0 %
    * - 16
      - 658–754 µs
      - 10,5–11,9 %
      - 9,1–10,2 %
    * - 64
      - 1,01–1,11 ms
      - 28,7–30,9 %
      - 24,8–26,7 %

In der dritten Messreihe betrug Δ für die erste Form 3,15 µs von 3,82 µs je
Adresse und für die zweite 4,21–4,28 µs von 4,88–4,96 µs. Ein nativer Aufruf
für alle 64 Adressen mit denselben Objekten sparte so viel wie ein Aufruf je
Adresse. Die beiden ersetzten Läufe der Messreihe ergaben bei 64 Adressen
19,2 % und 19,7 % für die erste Form und 24,2 % und 24,7 % für die zweite.

Die spätere Messreihe, nur mit der ersten Form, ergab Δ 2,99–3,07 µs von
3,62–3,72 µs je Adresse und einen geschützten Request von 607–808 µs
CPU-Zeit. Für 1, 4, 16 und 64 Adressen schätzte sie Einsparungen von
0,4–0,5 %, 1,5–1,9 %, 5,3–6,8 % und 16,3–19,5 %, mit einem Anteil der
Klassifikation in PHP von 19,7–23,6 % bei 64; ihre beiden ersetzten Läufe
ergaben 22,0 % und 19,1 % bei 64. Dieselbe Formel ergibt für die Messreihe
des ersten Stands 0,5–0,6 % bei einer Adresse und 18,6–22,7 % bei 64, mit
einem Anteil der Klassifikation von 22,4–28,6 %. Mit dem einen nativen
Aufruf jener Messreihe, der keinen kanonischen Text liefert, läge die
Einsparung bei 64 Adressen bei 20,6–26,6 %.

Ein Host, den DNS auflöst, kostet mehr. Der Resolver der Standardverdrahtung
fragt nach A-, AAAA- und CNAME-Einträgen und dekodiert und prüft jede Antwort
in PHP. In der dritten Messreihe fragte er einen DNS-Server auf Loopback, der
mit einem oder 64 AAAA-Einträgen der zweiten Form und einer TTL von 0
antwortete, sodass nichts zwischengespeichert wurde. Die Antwort mit
64 Einträgen hat 1.830 Byte. Die Anfrage trägt kein EDNS, deshalb passt diese
Antwort nicht in eine UDP-Antwort, und der Resolver fragt über TCP erneut.
Der Request ist dann G + E_dns(n) − E(1), wobei E_dns(n) die Prüfung mit
diesem Resolver ist und E(1) zur zweiten Form gehört. Die Auflösung ist
E_dns(n) − E(n), und das Dekodieren ist die PHP-Zeit für die drei Antworten
einer Auflösung mit einem Eintrag und die vier mit 64.

.. list-table:: Dritte Messreihe, ein Host, den DNS auf Adressen der Form 2600:4860:abcd:1::n auflöst
    :header-rows: 1

    * - Merkmal
      - 1 Eintrag
      - 64 Einträge
    * - Geschätzte CPU-Zeit des Requests
      - 706–803 µs
      - 1,66–1,74 ms
    * - Auflösung, Dekodieren eingeschlossen
      - 20,4–22,9 %
      - 36,2–39,3 %
    * - Dekodieren in PHP
      - 1,1–1,2 %
      - 8,0–8,4 %
    * - Klassifikation in PHP
      - 0,6–0,7 %
      - 18,3–18,9 %
    * - Eingespart durch native Klassifikation
      - 0,5–0,6 %
      - 15,8–16,3 %
    * - Eingespart durch natives Dekodieren
      - 0,6–0,7 %
      - 5,8–6,1 %
    * - Eingespart durch beides
      - 1,1–1,3 %
      - 21,6–22,4 %

Natives Dekodieren der vier Antworten mit 64 Einträgen dauerte 37,5–37,8 µs
gegenüber 138,7–139,2 µs in PHP, mit denselben PHP-Werten, und sparte
101–102 µs; mit einem Eintrag sparte es 4,7–4,8 µs. Die einzelne Antwort mit
CNAME, 64 AAAA-Einträgen und OPT aus der Vergleichstabelle dauerte in der
ersten Messreihe in PHP 150–166 µs, wovon nativer Code 113–130 µs einsparte.
In den ersetzten Läufen der dritten Messreihe sparte beides zusammen bei
64 Einträgen 21,1 %.

Geschützte Requests an Hosts mit vielen Adressen wurden nicht Ende zu Ende
gemessen: Der Loopback-Server antwortete unter einer Adresse, und die Prüfungen
mit :literal:`n` Adressen liefen ohne Request über das Netzwerk. Bei einer
Adresse ist der Gewinn vernachlässigbar, und bei 16 oder weniger bleibt er
unter 11 %. Bei 64 Adressen erreichen die Schätzungen beide Schwellen von Phase
3 in :ref:`native-code-plan`, eine Stufe von mindestens 20 % und einen Gewinn
von mindestens 20 %, in jedem Lauf nur für öffentliche Adressen in den
/12-Blöcken mit dem festen Resolver: Dort beansprucht die Klassifikation in PHP
28,7–30,9 % der CPU-Zeit, und eine native Klassifikation würde sie um
24,8–26,7 % senken. Für die erste Form beträgt die Stufe 23,6–26,0 %, und
der Gewinn liegt um 20 %: 19,5–21,5 %, 19,2 % und 19,7 % in den ersetzten
Läufen, 16,3–19,5 % in der späteren Messreihe. Löst DNS den Host auf, wie es die
Standardverdrahtung tut, beträgt die Klassifikation allein 18,3–18,9 %, unter
der Schwelle der Stufe, und würde 15,8–16,3 % einsparen; native Klassifikation
und natives Dekodieren zusammen würden 21,6–22,4 % einsparen. Die Requests
liefen über Loopback ohne TLS; ein TLS-Handshake fügt jedem Request CPU-Zeit
hinzu und senkt jeden Anteil. Ob echte Requests auf so viele Adressen auflösen,
soll das Profil aus Phase 1 zeigen; Phase 3 entscheidet mit Messungen solcher
Requests.

.. _native-code-ffi:

Was PHP FFI voraussetzt
=======================

Das `PHP-Handbuch zur FFI-Konfiguration
<https://www.php.net/manual/en/ffi.configuration.php>`_ dokumentiert
:literal:`ffi.enable` mit dem Standardwert :literal:`preload`: Die FFI-API
steht nur der Kommandozeile und vorgeladenen Dateien zur Verfügung. Die
Einstellung lässt sich nur in :file:`php.ini` oder der Serverkonfiguration
ändern (:literal:`INI_SYSTEM`), nicht zur Laufzeit durch eine Extension. Die
`Einführung in FFI <https://www.php.net/manual/en/book.ffi.php>`_ nennt FFI
gefährlich, „since it allows to interface with the system on a very low
level“, und nennt :literal:`ffi.enable` als Mittel, dieses Risiko zu
begrenzen. `Preloading
<https://www.php.net/manual/en/opcache.preloading.php>`_ wird unter Windows
nicht unterstützt, und vorgeladener Code bleibt geladen, bis der PHP-Prozess
neu startet.

.. list-table:: Beobachtet mit PHP 8.3.6 und seinem eingebauten Webserver, 15 Requests je Konfiguration
    :header-rows: 1

    * - Konfiguration
      - Request-Skript
      - Vorgeladener Code
    * - Standard
      - :literal:`FFI::cdef()` und :literal:`FFI::scope()` werden abgelehnt
        mit
        :literal:`FFI API is restricted by "ffi.enable" configuration directive`.
      - Es gibt keinen.
    * - :literal:`ffi.enable=false`
      - Ebenso abgelehnt.
      - Es gibt keinen.
    * - :literal:`ffi.enable=true`
      - :literal:`FFI::cdef()` funktioniert. Der erste Aufruf eines Requests
        dauerte 112–230 µs, jeder weitere 46–115 µs.
      - Es gibt keinen.
    * - Standard, mit einem Preload-Skript, das die Bibliothek bindet
      - Weiterhin abgelehnt, auch :literal:`FFI::scope()`.
      - Eine vorgeladene Klasse darf :literal:`FFI::scope()` aufrufen. Der
        erste Aufruf eines Requests dauerte 1,05–1,54 µs, jeder weitere
        47–71 ns. Request-Code darf danach C-Funktionen auf dem
        zurückgegebenen Objekt aufrufen und sonst nichts damit tun; siehe
        unten.

Weitere Beobachtungen:

* Request-Code ist auf Aufrufe und auf C-Daten beschränkt, die er erhält. Mit
  dem vorgeladenen Objekt konnte ein Request-Skript C-Funktionen aufrufen und
  C-Daten lesen und schreiben, die vorgeladener Code angelegt hatte.
  :literal:`$ffi->new()`, :literal:`$ffi->type()`, :literal:`$ffi->cast()`,
  :literal:`FFI::addr()`, :literal:`FFI::string()` und
  :literal:`FFI::sizeof()` wurden mit der in der Tabelle zitierten Meldung
  abgelehnt.
* Diese Grenze ist schmal. Jede nützliche Funktion des Prototyps braucht einen
  Puffer oder einen Ausgabeparameter, aber ein Array mit einem Element dient
  als der Zeiger, den :literal:`FFI::addr()` liefern würde, und das Lesen der
  Bytes einzeln ersetzt :literal:`FFI::string()`. Das Preload-Skript des
  Forschungsverzeichnisses hat eine Klasse mit zwei Methoden: Eine liefert den
  Scope, die andere legt C-Daten eines angegebenen Typs an. Mit nichts sonst
  baute ein nicht vorgeladenes Request-Skript einen Klassifikator auf,
  klassifizierte vier Adressen, las ihren kanonischen Text, führte einen
  Batch-Aufruf aus und gab den Klassifikator frei. Der Abschnitt
  :literal:`requestCodeWithHelper` von :file:`web-sapi-probe.php` tut das;
  :file:`measurements/web-sapi-helper.json` ist seine Antwort. Nur ein solcher
  Helfer muss vorgeladen werden. :file:`NativeKernel.php` ruft in seiner
  jetzigen Form die eingeschränkte API selbst auf und müsste als Ganzes
  vorgeladen werden. Ein Helfer gibt jedem Skript des Servers, das ihn
  erreicht, denselben Zugriff auf die Bibliothek.
* Als root verweigert der Webserver den Start mit einem Preload-Skript,
  solange :literal:`opcache.preload_user` nicht gesetzt ist; die Kommandozeile
  nicht. Die Zeiten in der Tabelle wurden als root mit
  :literal:`opcache.preload_user=root` gemessen.
* :literal:`FFI::load()` im Preload-Skript funktionierte nicht, wenn der
  Server als root startete und als anderer Benutzer vorlud. Mit
  :literal:`opcache.preload_user=nobody` brach PHP beim Start ab mit
  :literal:`FFI::load() doesn't work in conjunction with "opcache.preload_user". Use "ffi.preload" instead.`
  Die Bibliothek über :literal:`ffi.preload` und einen Header zu binden, der
  den Scope und die Bibliothek nennt, funktionierte in dieser Konfiguration.
  Wurde PHP als unprivilegierter Benutzer und ohne
  :literal:`opcache.preload_user` gestartet, funktionierte
  :literal:`FFI::load()`. Diese Fälle wurden auf Funktion geprüft und nicht
  gemessen.
* Der Preload-Benutzer muss das Preload-Skript lesen können, nicht die
  Bibliothek oder den Header. Mit :literal:`opcache.preload_user=nobody` und
  :literal:`ffi.preload` funktionierte die Bindung, während Header und
  Bibliothek in einem Verzeichnis lagen, das nur root lesen konnte. PHP liest
  beide als der Benutzer, mit dem es gestartet wurde.
* Eine vorgeladene Bibliothek behält ihren Zustand zwischen Requests.
  Klassifikator-Handles, die Requests nie freigaben, sammelten sich an: 16
  Requests erhielten ein Handle und die folgenden keines, weil der Prototyp 16
  Klassifikatoren zulässt. Eine echte Komponente braucht für solchen Zustand
  einen ausdrücklichen Lebenszyklus.
* Mit :literal:`ffi.enable=true` erreicht die FFI-API die C-Bibliothek aus
  jedem Skript. Eine Probe mit :literal:`disable_functions=system,…`,
  :literal:`open_basedir=/tmp` und :literal:`memory_limit=16M` führte über
  :literal:`system()` der C-Bibliothek einen Shell-Befehl aus, las eine Datei
  außerhalb von :literal:`open_basedir` und beschrieb 256 MiB nativen
  Speicher, während PHP einen Spitzenwert von 2 MiB meldete. Die Probe lief
  auf der Kommandozeile, wo FFI standardmäßig aktiv ist; sie zeigt, was die
  Einstellung Web-Skripten in die Hand gibt. Die Probe ist nicht Teil des
  Repositorys.

Folgen:

* Die Extension darf nie :literal:`ffi.enable=true` verlangen. Das würde den
  Host schwächen, um einen Guard zu beschleunigen.
* Der Preload-Weg braucht die FFI-Erweiterung, einen Opcode-Cache, einen
  vorgeladenen Helfer, der den Scope und C-Daten herausgibt, eine Änderung an
  :file:`php.ini` und einen Neustart bei jeder Aktualisierung der Bibliothek,
  ihrer Deklarationen oder des Helfers. Der Rest eines Adapters kann
  gewöhnlicher Request-Code sein. Wo der Server als root startet und als
  anderer Benutzer vorlädt, braucht er außerdem einen Header für
  :literal:`ffi.preload`. Ein Betreiber ohne Zugriff auf :file:`php.ini` und
  auf Neustarts kann das nicht bereitstellen, und keiner der beiden
  Installationswege einer TYPO3-Extension hat einen Schritt dafür.
* Der Helfer ist keine Grenze. Jedes Skript des Servers, das die vorgeladene
  Klasse erreicht, kann über sie die Bibliothek aufrufen, wie es die
  Extension könnte.
* Auf der Kommandozeile funktioniert FFI mit den Standardwerten. Nur dort
  könnte ein optionales natives Hilfsprogramm laufen, ohne Servereinstellungen
  zu berühren.
* Getestet wurde nur der eingebaute Webserver. PHP-FPM und Apache wurden nicht
  getestet; das Handbuch beschreibt die Einschränkung für alles außer der
  Kommandozeile.

.. _native-code-distribution:

Eine Binärdatei bauen, ausliefern und ihr vertrauen
===================================================

Plattformen
-----------

Die Extension ist PHP-Quelltext. Sie deklariert PHP 8.2 oder neuer und weder
eine CPU-Architektur noch eine C-Bibliothek. Eine native Bibliothek muss für
jede Kombination aus beiden vorliegen, mindestens für x86-64 und aarch64
jeweils mit glibc und mit musl. Die im Projekt dokumentierten PHP-Testimages
sind Alpine-Images, die musl verwenden; siehe
:ref:`dependency-report-platform`.

Hier beobachtet:

* Die auf glibc 2.39 gebaute Bibliothek verlangt Symbolversionen bis
  :literal:`GLIBC_2.34`. Systeme mit einer älteren glibc können sie nicht
  laden. Sie hängt von :file:`libc.so.6`, :file:`libgcc_s.so.1` und dem
  dynamischen Lader ab und exportiert 12 Funktionen.
* Für das Ziel :literal:`x86_64-unknown-linux-musl` meldete der Compiler, dass
  er den Crate-Typ :literal:`cdylib` verwirft; dieses Ziel linkt standardmäßig
  statisch. Der Build brach danach ab, weil die Standardbibliothek dieses
  Ziels hier nicht installiert ist. Eine dynamische Bibliothek für musl
  braucht eine dynamisch gelinkte C-Laufzeit; die `Rust-Referenz
  <https://doc.rust-lang.org/reference/linkage.html#static-and-dynamic-c-runtimes>`__
  nennt dafür :literal:`-C target-feature=-crt-static`. Das wurde nicht
  versucht, musl ist deshalb ungetestet.
* aarch64, macOS und Windows wurden nicht gebaut.

Paketierung
-----------

TER und Composer liefern dieselben Quelldateien aus, und keiner von beiden
führt für eine Extension einen Build-Schritt aus. `Composer führt nur die
Skripte des Root-Pakets aus
<https://getcomposer.org/doc/articles/scripts.md>`_, und ein `Composer-Plugin
muss vom Projekt erlaubt werden
<https://getcomposer.org/doc/06-config.md#allow-plugins>`_. Eine Bibliothek
müsste deshalb für jede Plattform im einen Paket mitgeliefert oder vom
Betreiber über einen anderen Kanal installiert werden. Das Erste bläht das
Paket auf und legt ausführbaren Code in ein PHP-Quellarchiv. Das Zweite gibt
den einen Installationsschritt auf.

Der Paket-Builder dieses Repositorys schreibt jede Datei mit dem Modus 0644.
Ein ausführbares Programm könnte im Paket, wie es heute gebaut wird, nicht
ausgeliefert werden.

Reproduzierbarkeit und Herkunft
-------------------------------

Drei saubere Builds in verschiedenen Verzeichnissen auf dieser Maschine
erzeugten bitidentische Bibliotheken. Das gilt für eine Toolchain auf einem
Host. Die Binärdatei enthält keinen Pfad des Build-Verzeichnisses. Builds mit
einer anderen Compiler-Version oder auf einem anderen Host wurden nicht
verglichen. Die Toolchain ist nicht festgelegt: :file:`Cargo.toml` nennt 1.97
als ältesten Compiler, mit dem das Crate gebaut wurde, und nichts schreibt den
genauen vor.

Der Release-Nachweis deckt heute Quellarchive ab: ein signiertes Tag, zwei
Archive, zwei SBOMs, Prüfsummen, Signaturen und Provenance für die Archive;
siehe :ref:`release-provenance`. Jede Binärdatei bräuchte dasselbe: eine
festgelegte Toolchain, einen unabhängigen Nachbau, eine Signatur und eine
Provenance-Aussage im Sinne von `SLSA <https://slsa.dev/spec/v1.0/>`_ sowie
einen SBOM-Eintrag. Renovate beobachtet nur Composer und GitHub Actions, und
CodeQL analysiert nur Workflows und Python. Für Rust müsste beides erweitert
werden.

Der Prototyp hat keine Abhängigkeiten von Dritten. Für einen Client gilt das
nicht. Die Auflösung am 2026-12-06 ergab 51 Pakete in der Lock-Datei für ureq
3.6.0 und 172 für reqwest 0.13.5, jeweils mit Standard-Features. Davon sind 26
und 94 normale Abhängigkeiten für diese Plattform, also ohne Build- und
Entwicklungsabhängigkeiten.
:file:`Build/Research/RustFfi/measurements/README.md` nennt die Befehle. Ein
direkt auf hyper gebauter Client wurde nicht gezählt, weil die Zahl von den
gewählten Features abhängt.

.. _native-code-boundary:

Die Grenze
----------

* **Panics.** Eine Panic, die eine :literal:`extern "C"`-Funktion verlässt,
  beendet den PHP-Prozess; in einem Test, der nicht Teil des Repositorys ist,
  endete PHP mit Status 134. Mit :literal:`panic = "abort"` geschieht das auch
  dann, wenn der Code die Panic abzufangen versucht. Der Prototyp behält
  deshalb Unwinding bei und fängt Panics in jeder Funktion ab, die
  fehlschlagen kann. Neun der zwölf Funktionen geben dann Status -128 zurück,
  den Aufrufer als Ablehnung behandeln; :literal:`hg_classifier_new` gibt das
  ungültige Handle 0 zurück, und :literal:`hg_abi_version` und
  :literal:`hg_noop` können nicht fehlschlagen. Eine abgefangene Panic macht
  außerdem den Klassifikator ungültig, auf dem sie lief. Die Sperre um die
  Klassifikatoren wird gehalten, während die Panic abgefangen wird, und wird
  durch sie nicht vergiftet. Wäre sie vergiftet, gäbe jeder spätere
  Aufruf -128 zurück, bis der Prozess endet.
  Die `Rust-Referenz
  <https://doc.rust-lang.org/reference/panic.html#unwinding-across-ffi-boundaries>`_
  beschreibt die Regeln.
* **Speicher.** Der Prototyp gibt keine Zeiger heraus. Aufrufer übergeben
  Puffer mit ausdrücklichen Längen, und Klassifikatoren werden über geprüfte
  ganzzahlige Handles benannt, sodass ein veraltetes Handle kein
  Use-after-free ist. Abgewiesen wird es aber nicht immer. Handles sind kleine
  prozessweite Zahlen und vorhersagbar: Das erste einer Ladung ist
  :literal:`0x100000000`. Jeder Code im Prozess, der die Bibliothek aufrufen
  darf, kann sie verwenden. Die 32-Bit-Generation eines Platzes läuft nach
  2^32 − 1 Erzeugungen auf diesem Platz über; ein so lange zuvor
  freigegebenes Handle benennt dann den Klassifikator, der den Platz gerade
  hält. Eine Funktion prüft zudem ihre übrigen Argumente vor dem Handle,
  sodass ein freigegebenes Handle mit ungültigem Text :literal:`-2` liefert,
  nicht :literal:`-1`.
  Die Tabelle der Klassifikatoren gehört zur geladenen Bibliothek und wird
  nicht freigegeben, wenn PHP sie entlädt. Eine erneut geladene Bibliothek
  beginnt ihre Nummerierung von vorn; ein Handle von vorher benennt dann
  einen Klassifikator der neuen Ladung, und nicht freigegebene
  Klassifikatoren bleiben belegt. Nativer Speicher liegt außerhalb von
  :literal:`memory_limit`, und Rust beendet den Prozess standardmäßig, wenn
  eine Allokation fehlschlägt.
* **Bindungen.** PHP speichert die Suche nach einem Strukturfeld im Opcode,
  der es liest, und vergleicht nur die Adresse des C-Typs. Eine Bindung, die
  nach der Freigabe einer früheren entsteht, kann ihren Typ an derselben
  Adresse erhalten; Feldzugriffe über sie lieferten dann andere Felder, an
  denen der Adapter mit einer Ausnahme scheiterte. Mit PHP 8.3.6 geschah das
  bei 1.096 von 6.000 nacheinander angelegten Adaptern mit je eigener Bindung
  und mit Allokationen wechselnder Größe dazwischen, wie
  :file:`compare-native.php` sie vornimmt. In einer späteren Wiederholung
  dieser Probe war ohne diese Allokationen kein Adapter betroffen, mit ihnen
  1.123. Die Probe war ein Skript eines Reviews und ist nicht Teil des
  Repositorys; der Differenzialtest behält den Fall mit 256 Adaptern.
  :file:`NativeKernel.php` teilt deshalb eine Bindung je Bibliothek und
  Deklarationen für die Lebensdauer des Prozesses; das hält die Bibliothek
  auch geladen.
* **Regeln.** Der aktuelle Stand lehnt Regeln ab, die der PHP-Kern anders
  lesen würde oder die nie greifen könnten: eine 16-Byte-Regel innerhalb von
  :literal:`::ffff:0:0/96`, weil die Bibliothek gemappte Adressen wie der Kern
  als IPv4 klassifiziert, und Klassenkennungen über 65535, die nicht in die
  zwei Bytes eines Batch-Eintrags passen. Ein kanonischer Text, der nicht in
  die Ergebnisstruktur passt, ist ein interner Fehler und wird nie
  abgeschnitten.
* **Behauptete Größen.** Der erste Stand des Prototyps reservierte den
  Ergebnispuffer des Batch-Aufrufs für die behauptete Anzahl, bevor er das
  Handle geprüft hatte. Ein Aufruf mit unbekanntem Handle und einer Anzahl von
  2^60 beendete PHP mit Status 134. Der aktuelle Stand prüft zuerst Handle und
  Kapazität und reserviert Speicher mit einem Aufruf, der fehlschlagen kann;
  ein Unit-Test und der Differenzialtest decken beide Ablehnungen ab. Eine
  automatisierte Prüfung fand den Fehler. Der Differenzialtest hatte ihn nicht
  gefunden, weil er keine ungültigen Aufrufe machte.
* **Unsicherer Code.** Jede exportierte Funktion muss den Zeigern und Längen
  vertrauen, die PHP übergibt. Der Prototyp beschränkt :literal:`unsafe` auf
  die Einstiegspunkte; die Logikmodule verbieten es.
* **Zwei Implementierungen.** Ein zweiter Parser für Adressen und
  DNS-Antworten ist eine zweite Stelle für einen Sicherheitsfehler. Das
  Adressparsing von PHP delegiert an :literal:`inet_pton()` der C-Bibliothek;
  die Referenz selbst kann sich also zwischen glibc und musl unterscheiden.
  Der Vergleich lief nur mit glibc.
* **Fuzzing.** Ein produktiver Parser in Rust braucht zusätzlich zum
  Differenzialtest abdeckungsgesteuertes Fuzzing, zum Beispiel mit `cargo-fuzz
  <https://rust-fuzz.github.io/book/cargo-fuzz.html>`_. Der Prototyp wurde
  nicht gefuzzt, und die CI führt keines von beiden aus.

.. _native-code-open-points:

Nicht untersucht
----------------

Die folgenden Punkte betreffen jede native Komponente. Keiner davon wurde hier
untersucht oder getestet. Ein späterer Vorschlag muss sie beantworten.

* **Lizenz.** Der Sicherheitskern steht unter der MIT-Lizenz; der
  TYPO3-Adapter und dieser Prototyp stehen unter GPL-2.0-or-later. Ein nativer
  Teil des Kerns braucht eine Lizenzentscheidung. Eine PHP-Erweiterung wird
  gegen die Header von PHP und die Zend-API gebaut, deren Lizenzbedingungen
  ebenfalls zu prüfen sind.
* **Mounts und Sicherheitsrichtlinien.** Das Laden einer Bibliothek braucht
  eine Datei, die der Prozess als ausführbar einblenden darf. Ein mit
  :literal:`noexec` eingehängtes Dateisystem, ein schreibgeschütztes Image und
  Regeln von SELinux oder AppArmor für den Webserver können das jeweils
  verhindern.
* **Threadsicheres PHP.** Der Prototyp hält seine Klassifikatoren hinter einer
  prozessweiten Sperre, die sich alle Threads eines threadsicheren Builds
  teilen würden.
* **Langlebige Worker.** Ein Server, der PHP-Worker und ihren Zustand zwischen
  Requests behält, ändert, wie oft der feste Aufwand anfällt und wie lange
  nativer Zustand lebt. Handles, die nie freigegeben werden, sammeln sich dort
  an, wie beim Preloading beobachtet.
* **PIE.** `PIE <https://github.com/php/pie>`__ installiert PHP-Erweiterungen.
  Es ist ein möglicher Kanal für eine PHP-Erweiterung, nicht für eine
  FFI-Bibliothek oder ein Hilfsprogramm. Ob es eine in Rust geschriebene
  Erweiterung bauen oder ausliefern kann, wurde nicht untersucht.

.. _native-code-payload:

Nutzdaten: Request-Bodys und Antworten
======================================

Die Messungen oben betreffen den eigenen Kern des Guards. Rund um einen
ausgehenden Request leistet eine Anwendung weitere CPU-Arbeit: Sie baut einen
JSON-, XML- oder Formular-Body aus Objekten, Arrays, Tabellenzeilen oder CSV,
und sie macht aus JSON-, XML- oder HTML-Antworten, Fehlerantworten
eingeschlossen, Arrays, Objekte oder Tabellenzeilen. Eine zweite Studie
fragte, ob sich nativer Code dort lohnt. Sie hat drei Teile: eine Erhebung
dessen, was echter Code sendet und empfängt, einen zweiten Prototyp, gemessen
am schnellsten PHP, das dieselbe Arbeit leistet, und die Rust-Arbeit, die
TextDB früher festgehalten hat. Der Prototyp, seine Skripte und alle Tabellen
liegen in :file:`Build/Research/RustFfi/payload/`; seine :file:`RESULTS.md`
liest die Messreihen Arbeitslast für Arbeitslast.

.. _native-code-payload-survey:

Was echter Code sendet und empfängt
-----------------------------------

Die Erhebung hat am 2026-12-06 im Code von acht Gruppen 165 Flüsse gelesen.
Ein Fluss ist ein Inhalt, den ein Stück Code baut oder liest, mit seinem
Auslöser, seinem Übertragungsformat, den PHP-Funktionen auf beiden Seiten und
Größen, wo Code, Fixtures oder Dokumentation sie angeben. Der Code wurde
gelesen, nicht ausgeführt. 83 Flüsse lesen einen Inhalt, 24 bauen einen und
58 tun beides. Nicht jeder Fluss ist ein ausgehender HTTP-Austausch: Auch die
XLIFF-Importe von TextDB, JSON, das TER in seiner Datenbank ablegt, seine
Mails, l10nmgr über FTP und in2publish über SSH sind Flüsse. Die Liste der
Flüsse ist eine Arbeitsaufzeichnung der Erhebung und nicht Teil des
Repositorys; die Zählungen dieser Seite lassen sich daher nicht aus dem
Repository nachprüfen, die unten zitierten Quellen bei den genannten Commits
schon.

.. list-table::
    :header-rows: 1

    * - Gruppe
      - Gelesener Code
      - Flüsse
    * - TYPO3 Core
      - :literal:`TYPO3/typo3`, Branch main bei :literal:`9da8f0d`
        (15.0.0-dev)
      - 16
    * - Der Code des TYPO3 Extension Repository (TER)
      - :literal:`extensions.typo3.org/ter` auf git.typo3.org, Branch develop
        bei :literal:`99ab26f`; das Upload-Werkzeug :literal:`TYPO3/tailor`;
        das TER aus der SOAP-Zeit
      - 25
    * - Suche und Import
      - ext-solr, ext-tika, ke_search, external_import mit svconnector,
        news mit news_importicsxml, kitodo.presentation
      - 25
    * - API-Clients
      - powermail, tt_address, deepltranslate-core, sentry_client,
        rx-shariff, recaptcha, typo3-matomo-widgets, cart, oauth2,
        aus_driver_amazon_s3, tinyimg, filefill, varnish und die SDKs, die
        sie aufrufen
      - 20
    * - Crawling und Rendering
      - crawler, typo3-warming mit cache-warmup, staticfilecache, Yoast SEO,
        in2publish_core, web2pdf, l10nmgr, t3monitoring_client
      - 22
    * - TYPO3-Extensions und Anwendungen unter :literal:`lufox-digital`
      - 20 öffentliche Repositorys, darunter nr-llm, nr-vault, Universal
        Messenger und timetracker
      - 25
    * - PHP-SDKs unter :literal:`lufox-digital`
      - 12 öffentliche PHP-SDKs und ein TypeScript-Monorepo
      - 21
    * - TextDB und seine XLIFF-Bibliothek, ebenfalls unter
        :literal:`lufox-digital`
      - :literal:`t3x-nr-textdb` auf fünf Branches und
        :literal:`t3x-nr-xliff-streaming`
      - 11

Der Code des TER liegt auf
`git.typo3.org <https://git.typo3.org/services/t3o-sites/extensions.typo3.org/ter>`__;
jedes andere Repository ist öffentlich auf GitHub, außer rx-shariff und
varnish, die auf GitLab liegen.

.. list-table:: Arbeitslastklassen der Erhebung
    :header-rows: 1

    * - Klasse
      - Wo, zum Beispiel
      - Größe in den Quellen
      - Hier gemessen als
    * - JSON in beide Richtungen, als Arrays oder Objekte
      - Die Clients des Core für die TER-API und FAIR, oEmbed, die
        Versionsprüfung; sechs geplante JSON-Abrufe und die REST-API des
        TER; 26 PSR-18-Aufrufstellen in den SDKs; LLM- und API-Clients in
        Extensions
      - 0,3–122 kB; Agentenverläufe bis etwa 1 MB (abgeleitet)
      - JSON zu Arrays, ein Wert, Fehlerantworten
    * - Seitenweise Listen zu Zeilen
      - Jira und Personio in timetracker, OAI-PMH in kitodo.presentation
      - etwa 10 kB bis 1 MB je Seite (abgeleitet)
      - Einige Felder jedes Objekts
    * - Eine große XML-Datei zu Zeilen
      - Der Import der TER-Extensionliste im Core; die XLIFF-Importe von
        TextDB
      - mehrere MB gzip; XLIFF von 1,7–130 MB mit 10.000–419.428 Einheiten
      - Extension-Index, XLIFF, Importe mit Datenbank
    * - Ein XML-Dokument zu Objekten
      - SOAP in sdk-eu-vat, METS in kitodo.presentation, RSS im Dashboard
        des Core, S3-Listen in aus_driver_amazon_s3, Sitemaps in
        cache-warmup
      - SOAP 57 kB bis 1,6 MB, METS 43–176 kB, RSS bis 1,07 MB, bis
        1.000 Schlüssel je S3-Seite, bis 45.920 URLs je Sitemap-Datei
      - XML zu Zeilen; die Objekt-Mapper wurden nicht gemessen
    * - HTML zu Text oder ausgezeichnetem XML
      - Yoast SEO, ext-solr, deepltranslate-core, nr-llm
      - Seiten bis 5 MiB; Rich-Text-Felder bis 128 KiB je Request
      - HTML zu Feldern
    * - Zeilen zu einem Inhalt
      - Die Webhooks des Core, eine pages-Zeile als signiertes JSON; die
        Solr-Dokumente von ext-solr und kitodo.presentation; der
        Extension-Index des TER, eine Datei, die der Core herunterlädt, kein
        Request
      - Solr etwa 14 kB je Dokument und höchstens 20 je Request; der
        TER-Index etwa 92 MB XML aus etwa 50.000 Zeilen (abgeleitet)
      - Arrays zu JSON, Zeilen zu XML, Formular- und Multipart-Bodys, CSV zu
        NDJSON
    * - Binärdaten als base64 in JSON oder XML
      - Bilder und PDFs in nr-llm, Versandetiketten in den Paket-SDKs; das
        TER kodiert hochgeladene Dateien intern, der Upload selbst ist
        Multipart mit einem binären Dateiteil
      - bis 27 MB für ein Bild von 20 MB; TER-Uploads bis 30 MiB
      - Nicht gemessen: base64, Hashing und zlib sind in PHP C-Code
    * - Viele kleine Label-Dateien zu Arrays, lokal
      - Der Label-Cache des Core, Sprachpakete, jede Extension
      - Core: 213 Label-Dateien mit einem Median von 1,8 kB und 117 Dateien
        mit ISO-Listen
      - Label-Dateien

Quellen, als Repository, Commit, Datei und Zeilen:

* JSON: :literal:`TYPO3/typo3` :literal:`9da8f0d`,
  :file:`typo3/sysext/extensionmanager/Classes/Remote/AbstractJsonApiClient.php`
  54–88; TER :literal:`99ab26f`,
  :file:`extensions/ter_rest/Classes/Middleware/RouteDispatcher.php` 63, das
  bei jedem Request das OpenAPI-Schema von 118.186 Bytes dekodiert.
* Seitenweise Listen: :literal:`lufox-digital/timetracker` :literal:`b1b401f`,
  :file:`src/Service/Integration/Jira/JiraOAuthApiService.php` 700–770.
* Große XML-Datei: :literal:`TYPO3/typo3` :literal:`9da8f0d`,
  :file:`typo3/sysext/extensionmanager/Classes/Parser/ExtensionXmlParser.php`
  149–236 und
  :file:`typo3/sysext/extensionmanager/Classes/Domain/Repository/BulkExtensionRepositoryWriter.php`
  173–252.
* XML-Dokument: :literal:`lufox-digital/sdk-eu-vat` :literal:`8b1c2ac`,
  :file:`src/Client/SoapVatRetrievalClient.php` 189;
  :literal:`andersundsehr/aus_driver_amazon_s3` :literal:`b33689f`,
  :file:`Classes/Driver/AmazonS3Driver.php` 1571–1632;
  :literal:`eliashaeussler/cache-warmup` :literal:`2bcb1b2`,
  :file:`src/Xml/SitemapXmlParser.php` 98–136.
* HTML: :literal:`web-vision/deepltranslate-core` :literal:`4885d0b`,
  :file:`Classes/Service/HtmlXmlConverter.php` 83–145;
  :literal:`TYPO3-Solr/ext-solr` :literal:`6a47e45`,
  :file:`Classes/HtmlContentExtractor.php` 120–139.
* Zeilen zu einem Body: :literal:`TYPO3/typo3` :literal:`9da8f0d`,
  :file:`typo3/sysext/webhooks/Classes/Message/PageModificationMessage.php`
  43–63; :literal:`kitodo/kitodo-presentation` :literal:`88e8872`,
  :file:`Classes/Common/Indexer.php` 120–170; TER :literal:`99ab26f`,
  :file:`extensions/ter_fe2/Classes/Service/ExtensionIndexService.php` 67.
* Base64: :literal:`lufox-digital/t3x-nr-llm` :literal:`ccd3b07`,
  :file:`Classes/Specialized/Document/DocumentAnalysisService.php` 268–330;
  TER :literal:`99ab26f`,
  :file:`extensions/ter_fe2/Classes/Utility/ArchiveUtility.php` 172.
* Label-Dateien: :literal:`TYPO3/typo3` :literal:`9da8f0d`,
  :file:`typo3/sysext/core/Classes/Localization/Loader/XliffLoader.php`
  71–191 und :file:`typo3/sysext/core/Classes/Localization/CacheWarmer.php`
  37–79.

Was die Erhebung zeigt:

* **Nach Anzahl überwiegen kleine Austausche.** In den SDKs und in den
  API-Clients senden die meisten Flüsse wenige Parameter oder ein kleines
  JSON-Objekt und dekodieren eine JSON-Antwort in Arrays oder Objekte, oft
  über einen Mapper. Die ausgehenden Flüsse des Core sind meist GETs binärer
  oder XML-Dokumente, dazu drei kleine JSON-Clients. Die SDKs haben 26
  PSR-18-Aufrufstellen gegenüber sechs
  SOAP-Aufrufstellen; elf der zwanzig Flüsse der API-Clients senden flache
  Parameter oder ein kleines JSON-Objekt und lesen wenige Schlüssel der
  Antwort.
* **Nach Gewicht überwiegen Massenaufgaben.** Indexierungsschleifen, Importe
  und Exporte laufen im Scheduler oder auf der Kommandozeile und verarbeiten
  je Lauf eine ganze Quelle. 61 der 88 Massenflüsse lesen aus einer
  Datenbank oder schreiben in eine.
* **TYPO3 Core** hat 15 ausgehende Flüsse und einen eingehenden. Die einzige
  Massentransformation einer HTTP-Nutzlast ist der Import der
  TER-Extensionliste: gzip-komprimiertes XML durch den SAX-Parser von
  ext/xml, je 4 kB, in Zeilen mit 25 Spalten, 50 je INSERT auf MySQL und
  PostgreSQL und 39 auf SQLite, dessen Grenze von 999 gebundenen Parametern
  der Core einhält. Jede Installation parst außerdem lokal Label-Dateien; die
  Erhebung führte das als Lücke, und diese Studie hat es gemessen.
* **Der Code des TER** sendet wenig HTTP. Seine schwere Arbeit baut den
  Extension-Index, etwa 92 MB XML aus jeder Versionszeile (DOM, gzip auf
  Stufe 9), und verarbeitet Uploads bis 30 MiB (base64, md5, serialize,
  gzcompress, SHA).
* **Messungen sind selten.** Neben TextDB und seiner XLIFF-Bibliothek hält ein
  untersuchtes Repository fest, wie lange eine Transformation selbst dauert:
  TYPO3 Core hat bei :literal:`9da8f0d` in seiner HTML-Transformation
  masterminds/html5 durch PHPs natives :literal:`Dom\HTMLDocument` ersetzt und
  hält fest, dass Parsen und Serialisieren von etwa 510 KB HTML auf PHP 8.5
  etwa 8 ms statt etwa 130 ms dauerte, 12- bis 16-mal so schnell
  (:file:`typo3/sysext/core/Documentation/Changelog/15.0/Important-111440-HtmlTransformationUsesNativeHtml5Parser.rst`
  29–32). deepltranslate-core parst weiterhin mit masterminds/html5. Die
  Release Notes von ext-solr nennen 493,9 s und später 431,3 s für 59 Seiten,
  ohne Rendering und Transformation zu trennen.

.. _native-code-payload-method:

Der zweite Prototyp und wie er gemessen wurde
---------------------------------------------

* **Nativer Code.** Eine Rust-Bibliothek hinter einer C-Schnittstelle mit
  einem Leser für XML-Datensätze (quick-xml), einem CSV-Leser, einer
  Projektion von JSON-Feldern, einer Umwandlung von JSON in XML, einer
  HTML-Extraktion (html5ever) und Funktionen, die nur die Grenze messen. PHP
  ruft sie über FFI auf. Sie gibt Strings zurück, JSON, wo PHP Arrays braucht.
* **Dieselben Leser als PHP-Erweiterung**, gebaut mit ext-php-rs 0.17.1, die
  PHP-Arrays zurückgibt, und die Erweiterung simdjson eines Dritten für JSON.
  Eine TYPO3-Extension kann keine von beiden installieren; sie zeigen, was
  derselbe native Code ohne die FFI-Grenze erreicht.
* **PHP.** Für jede Arbeitslast die schnellste PHP-Implementierung, deren
  Ergebnis dem nativen gleicht, einschließlich Portierungen des Parsers des
  Core für den Extension-Index und seines XLIFF-Loaders. Für CSV hatten die
  Messreihen vom 2026-12-06 nur :literal:`fgetcsv()`; ein verankertes
  :literal:`preg_match_all()` über den ganzen Text, das dieselben Zeilen
  liefert, ist 2,3- bis 4,4-mal so schnell und wurde in drei späteren
  Messreihen gemessen.
* **Eingaben.** Aus einem festen Seed erzeugt und nach der Erhebung bemessen,
  außer den Label-Dateien von TYPO3 Core. Der Extension-Index ist
  synthetisch, weil sich der echte hier nicht herunterladen ließ.
* **Zeitmessung.** CPU-Zeit des Prozesses je Aufruf, die Implementierungen
  Runde für Runde verschränkt, zwischengespeicherter Speicher vor jedem Block
  an das System zurückgegeben. Fünf einfache Messreihen der Arbeitslasten und
  drei des Datenbankanteils, beide noch einmal mit OPcache und Tracing-JIT,
  eine Messreihe ohne Rückgabe von Speicher, eine des Spitzenspeichers, eine
  der Bytes auf der Leitung und drei der Label-Dateien, zwischen 11:01 und
  12:41 UTC am 2026-12-06, mit PHP 8.3.6 auf der oben beschriebenen Maschine.
  Die CSV-Arbeitslasten mit dem regulären Ausdruck, ihr Datenbankanteil, ihr
  Spitzenspeicher und das erste Laden der Bibliothek in einem neuen Prozess
  wurden am 2026-12-08 auf einer anderen Maschine gemessen, einem Xeon mit
  2,10 GHz, während andere Aufgaben darauf liefen; genutzt werden nur
  Verhältnisse innerhalb dieser Messreihen.
* **Die Gesamtaufgabe.** Jede Transformation steht neben der Dekompression
  und dem Transfer der komprimierten Bytes bei 100 Mbit/s und bei 1 Gbit/s.
  Die Transferzeit ist aus der Bytezahl berechnet, ohne Latenz, TLS oder
  Serverzeit; jeder Anteil der Transformation ist deshalb eine obere
  Schätzung. Zwei Importe wurden Ende zu Ende in SQLite im selben Prozess
  gemessen.

.. _native-code-payload-results:

Ergebnisse
----------

Die Beschleunigung ist die CPU-Zeit des schnellsten PHP geteilt durch die des
nativen Wegs, als Spanne über die Messreihen. Der Faktor der Gesamtaufgabe
wendet die Änderung auf Transformation, Dekompression und den berechneten
Transfer bei 100 Mbit/s an. Die CSV-Zeilen geben die Spannen der drei
Messreihen vom 2026-12-08 gegenüber dem regulären Ausdruck und die vom
2026-12-06 gegenüber :literal:`fgetcsv()`.

.. list-table::
    :header-rows: 1

    * - Arbeit
      - Schnellstes PHP
      - Nativer Weg, Beschleunigung
      - Wirkung auf die Gesamtaufgabe
    * - Arrays zu JSON, 288 Bytes bis 20 MB
      - :literal:`json_encode()`, C-Code
      - Keiner gebaut: Den String zu erzeugen ist die Arbeit
      - Das Kodieren ist 2–4 % der Gesamtaufgabe
    * - Zeilen zu XML, 10.000 und 100.000 Zeilen
      - :literal:`XMLWriter` oder Verkettung, je nachdem, was in der Serie
        schneller war
      - FFI mit :literal:`json_encode()` 0,72–0,99×, einmal 1,03× gegen
        :literal:`XMLWriter`; aus vorhandenem JSON-Text 1,37–1,54×
      - 0,98–1,03×
    * - Formular-Body mit 14 Feldern; mit 1.000 Positionen
      - :literal:`http_build_query()`
      - FFI-Untergrenze 0,44–0,49×; 1,54–1,58×
      - Der Body ist 1–2 % der Gesamtaufgabe
    * - Multipart-Body mit einer Datei von 1 oder 10 MiB
      - Verkettung mit :literal:`file_get_contents()`
      - PHP kommt bis auf 1,1–1,5× an die FFI-Untergrenze heran
      - 1,00×
    * - CSV zu NDJSON, 10.000 und 200.000 Datensätze
      - Ein :literal:`preg_match_all()` und :literal:`json_encode()` je
        Datensatz, in einen String oder eine Datei
      - FFI 2,56–6,82×; gegenüber :literal:`fgetcsv()` 8,25–11,2×
      - 1,08–1,28×, bei 1 Gbit/s 1,53–2,88×
    * - Fehlerantwort von 288 Bytes
      - :literal:`json_decode()`, 840 ns
      - Ein FFI-Aufruf, der sie nur kopiert, dauert 537 ns;
        :literal:`FFI::cdef()` dauert 148 µs erneut in einem Prozess,
        beim ersten Mal 2,0- bis 3,9-mal so lange
      - Unter 0,1 % einer Gesamtaufgabe mit 1 ms Round Trip
    * - JSON zu Arrays, 20 kB bis 20 MB
      - :literal:`json_decode()`
      - FFI kann keine Arrays zurückgeben; simdjson 1,5–2,8×
      - simdjson 1,08–1,11×
    * - Ein Feld eines JSON-Dokuments
      - :literal:`json_decode()` und Array-Zugriff
      - simdjson 4,8–10×
      - 1,04–1,19×
    * - 3 von 30 Feldern jedes Objekts, 5.000 und 50.000 Objekte
      - :literal:`json_decode()` und :literal:`array_column()`
      - FFI 2,5–3,1×; Spitzenspeicher 31 MiB statt 294 MiB
      - 1,13–1,16×
    * - Extension-Index zu Zeilen, 3.200 und 32.000 Versionen
      - ext/xml mit SAX-Handlern, wie im Core
      - FFI mit :literal:`json_decode()` 0,97–1,13×; Erweiterung 2,0–2,5×
      - Erweiterung 1,22–1,26×
    * - XLIFF zu Zeilen, 10.000 und 419.428 Einheiten
      - ext/xml mit SAX-Handlern
      - FFI 1,25–1,35×; Erweiterung 2,2–2,4×
      - Erweiterung 1,30–1,35×
    * - Die 213 Label-Dateien des Core, ein Durchlauf
      - Portierung des XLIFF-Loaders des Core mit SimpleXML, 16,9 ms
      - FFI 1,67–1,76×; Erweiterung 2,52–2,67×
      - Spart 6,5–10,8 ms je kaltem Label-Cache; das Schreiben in den Cache
        dauert 22,7 ms
    * - CSV zu Zeilen, 10.000 und 200.000 Datensätze
      - Ein :literal:`preg_match_all()`, 2,3- bis 4,4-mal so schnell wie
        :literal:`fgetcsv()`
      - FFI 0,83–1,48×; Erweiterung 2,39–3,81×; gegenüber
        :literal:`fgetcsv()` FFI 2,9–3,7×, Erweiterung 7,5–11×
      - FFI 0,94–1,18×, Erweiterung 1,23–1,53×
    * - HTML zu Feldern, Seiten von 101 kB und 1 MB
      - Reguläre Ausdrücke und :literal:`strip_tags()`, kein Parser
      - html5ever über FFI 0,22–0,26×; gegenüber :literal:`DOMDocument`
        2,0–3,3×
      - 0,59–0,61× gegenüber regulären Ausdrücken

Neben der Tabelle:

* **Importe mit Datenbank**, Ende zu Ende in SQLite im selben Prozess. Der Core
  schreibt den Extension-Index ohne explizite Transaktion, jede Anweisung wird
  also einzeln festgeschrieben; dort beanspruchte die Datenbank etwa die Hälfte
  des Imports. FFI machte den Import 1,00–1,08× so schnell, die Erweiterung
  1,26–1,40×, und ein Parser, der gar keine Zeit bräuchte, käme auf 1,75–2,18×.
  Mit einer Transaktion um den Import ist das Parsen zwei Drittel bis vier
  Fünftel davon: Die Erweiterung erreichte 1,5–1,9× für den Index. Für eine
  CSV-Tabelle erreichte sie 2,2–3,3× und FFI 1,8–2,3× gegenüber
  :literal:`fgetcsv()`, gegenüber einem Leser mit :literal:`preg_match_all()`
  aber die Erweiterung 0,98–1,65× und FFI 0,76–1,06× in einer Transaktion. Die
  Zeit in der Datenbank unterschied sich zwischen Wegen, die dieselben
  Anweisungen absetzen, um bis zu 23 %; die oberen Enden dieser Spannen
  enthalten also Rauschen der Datenbank, und manche gemessenen Faktoren
  übersteigen, was Parsen ohne Zeitbedarf erlauben würde. Ein Datenbankserver
  kostet je Anweisung mehr als SQLite im Prozess; diese Anteile des Parsens
  sind deshalb obere Schätzungen.
* **Speicher.** Der FFI-Weg zu Arrays hält den JSON-Text und die Arrays
  gleichzeitig und liegt in der Spitze über den eigenen Lesern von PHP:
  162 MiB gegenüber 112 MiB für den Extension-Index, 375 MiB gegenüber
  291 MiB für CSV. Die Erweiterung liegt darunter, bei 91 MiB und 239 MiB.
  Der CSV-Leser mit :literal:`preg_match_all()` lag am höchsten, bei
  441 MiB.
  Speicher, den libxml2 oder eine native Bibliothek belegt, zählt nicht gegen
  :literal:`memory_limit`: SimpleXML hielt das XLIFF-Dokument von 102 MB in
  949 MiB, wovon PHP 272 MiB sah.
* **Die Label-Dateien des Core.** Eine Label-Datei wird nur geparst, wenn ihr
  Eintrag im Label-Cache fehlt: nach dem Leeren der Caches, in
  :literal:`typo3 cache:warmup` und für eine Sprache und Datei, die seitdem
  niemand angefordert hat. Für die 213 Label-Dateien dauerte das Schreiben
  der Ergebnisse in den Cache länger als das native Parsen, 22,4–23,7 ms je
  Durchlauf, und der Core baut aus jeder Datei zusätzlich einen
  Nachrichtenkatalog, der nicht gemessen wurde.

.. _native-code-payload-vehicles:

Was entscheidet: das Mittel
---------------------------

* **FFI, ein Aufruf je Dokument.** Ein String gelangt ohne Kopie in die
  Bibliothek, und ein Ergebnis kommt als eine Kopie zurück. Ein Aufruf kostet
  41 ns; das Laden der Bibliothek kostet 148 µs erneut in einem
  Prozess und beim ersten Mal 2,0- bis 3,9-mal so viel. FFI kann keine
  PHP-Arrays erzeugen; jedes Ergebnis, das PHP als Arrays braucht, kostet
  also ein :literal:`json_decode()`, 0,30–0,38 der Zeit, die der eigene
  XML-Leser von PHP für dieselben Datensätze brauchte, während der native
  Leser davor nur 1,6- bis 2,2-mal so schnell war wie dieser Leser. Über
  FFI gewann nativer Code am meisten, wo sein Ergebnis Text ist oder viel
  kleiner als seine Eingabe: CSV zu NDJSON (2,56–6,82× gegenüber dem
  schnellsten PHP), wenige Felder einer JSON-Liste (2,5–3,1×). Wo PHP Arrays
  braucht, gewann er weniger: CSV-Zeilen 0,83–1,48× gegenüber dem
  schnellsten PHP, XML-Zeilen 0,97–1,35×, die Felder einer HTML-Seite
  2,0–3,3× gegenüber :literal:`DOMDocument`.
* **FFI für viele kleine Dokumente.** Die Kosten des Aufrufs sind gegenüber
  einem Parsen klein: Eine Label-Datei über FFI hin und zurück zu kopieren
  dauerte 0,8 µs, sie in PHP zu parsen 79 µs. Es bleiben der JSON-Text der
  Zeilen und sein :literal:`json_decode()`, 3,2–3,4 ms der 9,8 ms, die ein
  Durchlauf über die Labels des Core über FFI dauerte.
* **Eine PHP-Erweiterung** baut die Arrays selbst. Dieselben Rust-Leser waren
  für XML 2,0–2,5× so schnell wie PHP, für CSV 2,39–3,81× und für die
  Label-Dateien 2,52–2,67×, und schneller als FFI, wo immer beide gemessen
  wurden. Eine Erweiterung braucht eine Binärdatei für jede PHP-Minor-Version,
  jeden Thread-Safety-Modus, jede CPU-Architektur und jede C-Bibliothek, einen
  Betreiber, der sie installiert, und einen Kanal außerhalb von TER und
  Composer; siehe :ref:`native-code-alternatives`.
* **Eine vollständig native Pipeline**, wie auf dem TextDB-Branch unten,
  übergibt der Bibliothek einen Dateipfad und die Zugangsdaten der Datenbank;
  sie parst und schreibt über einen eigenen Verbindungspool. Es entsteht kein
  PHP-Array, aber der Import verlässt die Datenbankschicht von TYPO3, ihre
  Verbindungseinstellungen und ihre Transaktionen, und die Bibliothek bringt
  einen eigenen Datenbank-Client mit.
* **In einem Web-Request** braucht FFI einen vorgeladenen Helfer oder
  :literal:`ffi.enable=true`; siehe :ref:`native-code-ffi`. Importe und
  Index-Builds laufen im Scheduler oder auf der Kommandozeile, wo FFI mit den
  Standardwerten funktioniert.

.. _native-code-payload-failures:

Was scheiterte und wo die Implementierungen abweichen
-----------------------------------------------------

* Ein Aufruf von :literal:`xml_parse()` mit einem ganzen Dokument von mehr
  als 10.000.000 Bytes scheitert unter PHP 8.3 mit „No memory“, nachdem die
  Handler das ganze Dokument gesehen haben. libxml2 lehnt einen solchen Block
  ohne :literal:`XML_PARSE_HUGE` ab, das ext/xml erst ab PHP 8.4 als
  :literal:`XML_OPTION_PARSE_HUGE` anbietet. Der Core füttert seinen Parser
  mit je 4 kB und ist nicht betroffen; die Messungen tun dasselbe.
* :literal:`str_getcsv()` je Zeile, eine verbreitete Abkürzung, kann kein CSV
  lesen, dessen Felder in Anführungszeichen Zeilenumbrüche enthalten.
* Bei 46 von 120 kleinen Eingaben liefert mindestens eine PHP-Implementierung
  etwas anderes als der native Weg: Entitäten einer DOCTYPE-Deklaration,
  ISO-8859-1 und Steuerzeichen in XML; Escapes, Byte Order Marks und
  Zeilenenden in CSV; Float-Formatierung und ungültiges UTF-8, wenn Zeilen zu
  XML werden; Zeichensätze und Parse-Regeln in HTML. Jede Abweichung braucht
  eine Entscheidung, bevor ein nativer Leser einen PHP-Leser ersetzen darf.
* Für die Label-Dateien des Core ist die native Abbildung enger als der
  Loader des Core: Sie lehnt Plural-Gruppen und Einheiten in Gruppen ab; sie
  liefert den Text aller Nachfahren von :literal:`source` und
  :literal:`target`, wo SimpleXML nur den eigenen Text des Elements liefert;
  sie nimmt :literal:`xml:space` nur von der Einheit, wo der Core es zuerst
  an :literal:`source` oder :literal:`target` liest; und sie liest die
  Einheiten jedes :literal:`file`-Elements, wo der Core nur das erste liest.
  Keine Datei des Core enthält etwas davon, also waren die Ergebnisse für alle
  330 Dateien gleich. Label-Dateien anderer Extensions können abweichen.
* Die nativen Leser wurden weder gefuzzt noch geprüft. Der XML-Leser ist kein
  konformer XML-Prozessor: Er liest UTF-8 ohne DTD und löst keine
  Namensräume auf.
* Eine automatisierte Prüfung nach den Messreihen fand Fehler im Prototyp,
  am 2026-12-08 nachvollzogen und mit ihren Eingaben unter "Known defects" in
  :file:`Build/Research/RustFfi/payload/README.md` aufgeführt: Eine
  HTML-Seite von 37 kB ließ den HTML-Baum 614 MiB belegen, und eine größere
  beendete den PHP-Prozess; wiederholte Namen werden mit jedem früheren Namen
  verglichen, sodass ein XML-Datensatz mit 40.000 verschiedenen Kindern oder
  ein CSV-Kopf mit 40.000 Namen 2–3 s dauerte; die Erweiterung bemisst jede
  Zeile nach der breitesten Zeile davor, sodass ein Dokument von 29 kB
  39 MiB PHP-Speicher belegte; die Dateivariante des CSV-Lesers hält den
  längsten Datensatz im Speicher; derselbe Pfad als Quelle und Ziel leert die
  Quelle; und Zeichenreferenzen in Attributwerten werden nicht geprüft. Sie
  sind nicht behoben, weil eine Korrektur den Code ändert, dessen Zeiten
  veröffentlicht sind; die erzeugten Eingaben haben diese Formen nicht.

.. _native-code-payload-textdb:

Frühere Rust-Arbeit: TextDB
---------------------------

Die TYPO3-Extension TextDB importiert XLIFF-Dateien in eine
Übersetzungstabelle. Ihr öffentliches Repository `lufox-digital/t3x-nr-textdb
<https://github.com/lufox-digital/t3x-nr-textdb>`__ hält auf Branches mehrere
Ansätze fest, mit eigenen Messungen des Repositorys auf anderen Maschinen und
Datenbanken. Sie sind so zitiert, wie sie festgehalten sind, und wurden hier
nicht wiederholt.

* **Main liefert PHP aus.** Der Import liest die Datei mit dem XLIFF-Loader
  des Core und schreibt die Übersetzungen in Blöcken von 1.000 Einträgen ohne
  Extbase, in einer Datenbanktransaktion. Für eine Datei von 10 MB mit
  48.500 Einheiten hält das Repository 10 s auf SQLite, 44 s auf
  MariaDB 10.11 und 31 s auf PostgreSQL 16 fest, gegenüber 33 s, 175 s und
  270 s vor den Massenschreibvorgängen. Von den 44 s eines Uploads im Backend
  auf MariaDB waren 25 s CPU-Zeit, nicht weiter aufgeschlüsselt
  (:file:`Documentation/KnownProblems/Index.rst` und :file:`CHANGELOG.md` auf
  main bei :literal:`8124fde`).
* **Bündeln in PHP** brachte die größten Faktoren: Aus 19,9 s wurden 1,1 s
  für eine Datei von 1 MB und aus 188,9 s wurden 5,8 s für 10 MB, 18× und
  33×, und 6,18× und 24,18× in einer zweiten Umgebung
  (:file:`Documentation/TechnicalAnalysis/ADR-001-DBAL-Bulk-Import.rst` auf
  dem Branch :literal:`feature/async-import-queue`).
* **Alles in Rust**, auf dem Branch
  :literal:`feature/rust-ffi-bulk-optimization` bei :literal:`014969e`: Ein
  FFI-Aufruf übergibt den Dateipfad und die Zugangsdaten der Datenbank an eine
  Rust-Bibliothek, die mit quick-xml parst und über einen eigenen
  Verbindungspool schreibt: Mit den Voreinstellungen des Crates mysql 25.0.1,
  das die eingecheckte Bibliothek enthält, öffnet der Pool zehn
  MySQL-Verbindungen, und der Import nutzt eine davon
  (:file:`Build/Rust/src/db_import.rs` 486–501). Für 100 MB mit 419.428
  Datensätzen hält es 68,21 s mit einem UPDATE je Datensatz fest, wovon das
  Parsen 1,05 s und die Datenbank 66,54 s beanspruchten, und 11,88 s, nachdem
  aus den 419.428 UPDATEs 839 gebündelte geworden waren: Parsen 0,48 s (4,0 %),
  Umwandlung 0,18 s, Datenbank 11,19 s (94,2 %)
  (:file:`PERFORMANCE_OPTIMIZATION_JOURNEY.md`).
* **Ein Streaming-Parser** in PHP, die XMLReader-Bibliothek
  :literal:`t3x-nr-xliff-streaming`, wurde auf dem Branch
  :literal:`feature/streaming-xliff-parser` integriert und einen Tag später
  zurückgenommen. Die Rücknahme, Commit :literal:`e33b424`, hält 1,23 s für
  SimpleXML und 7,13 s für den Streaming-Parser bei einer Datei von 130 MB
  fest, und „XML parsing is NOT the bottleneck“. Die Bibliothek selbst hält
  0,42 s für SimpleXML gegenüber 3,96 s für Streaming bei 56,6 MB fest.

Was die Aufzeichnungen lehren:

* Jeder große Gewinn kam vom Bündeln der Schreibvorgänge in die Datenbank:
  18× und 33× in PHP und 68,21 s zu 11,88 s in Rust, wo die Datenbankzeit
  von 66,54 s auf 11,19 s fiel.
* Das Parsen war ein kleiner Teil, 1,5–4,0 % des Rust-Imports. Neben dessen
  11,19 s in der Datenbank machen die Werte dieser Studie für dieselbe Zahl
  von Datensätzen (1,20 s für den SAX-Leser von PHP, 0,52 s für die
  Erweiterung, 0,96 s für FFI mit :literal:`json_decode()`) das Parsen in PHP
  zu etwa einem Zehntel dieses Imports; die Erweiterung würde ihn um etwa
  5 % verkürzen, FFI um etwa 2 %. Zwei Maschinen und zwei Datenbanken: eine
  Größenordnung, nicht mehr.
* Das „~25x faster“ des Journey-Dokuments setzt die gemessenen 11,88 s gegen
  eine geschätzte Ausgangsbasis. Ein PHP-Lauf derselben Datei mit gebündelten
  Schreibvorgängen ist nicht festgehalten.
* Kein Branch erreichte main, das den PHP-Schreiber mit Blöcken ausliefert.

.. _native-code-payload-gaps:

Nicht gemessen
--------------

* **E-Mail.** Formular-Mails und Newsletter sind MIME-Nachrichten, die in PHP
  gebaut werden: Fluid-Rendering, CSS-Inlining mit einem CSS-Parser in PHP,
  HTML, das mit regulären Ausdrücken zu Text wird, und der MIME-Aufbau;
  base64 ist C-Code. Die Schleife über die Empfänger eines Newsletters ist
  das Muster vieler kleiner Aufrufe, das die Kosten je FFI-Aufruf bestrafen.
* **Protobuf und CBOR**, genutzt vom OpenTelemetry-Export, einem Protokoll
  des AWS SDK und einem Format von Solarium, werden meist im PHP-Userland
  kodiert. Für Protobuf gibt es außerdem eine C-Erweiterung, ein fertiger
  Vergleich von Userland- und nativem Code, der nicht ausgeführt wurde.
* **Massen-Bodys aus Tausenden Dokumenten**, etwa NDJSON für Elasticsearch
  oder OpenSearch und gepufferte Solr-Updates. In der Erhebung trägt ein
  Request höchstens 20 Solr-Dokumente, 30 Sendungen, 50 Texte oder
  128 Dokumente zum Reranking. Aus PHP-Arrays ist die Kodierung
  :literal:`json_encode()`; gemessen wurde nur CSV zu NDJSON.
* **Tabellenkalkulationen.** Die XLSX-Exporte von powermail und timetracker
  nutzen PhpSpreadsheet, das ein Objekt je Zelle hält und ZIP-gepacktes XML
  im Userland schreibt: eine der wenigen reinen Userland-Transformationen,
  bei denen ein nativer Schreiber klar gewinnen könnte, während das Ergebnis
  Bytes bleibt.
* **E-Rechnungen** nach EN 16931, XRechnung als UBL oder CII und ZUGFeRD
  oder Factur-X in PDF/A-3. Keine untersuchte Gruppe deckt sie ab, und die
  Erhebung hat keine Größenangaben.
* **TYPO3 als Erzeuger**: Headless-JSON, JSON-LD, Sitemaps und Feeds im
  Frontend-Pfad. Das wurde bewusst ausgelassen: Es liegt außerhalb der
  ausgehenden Requests, um die es auf dieser Seite geht.
* **Zwischengespeicherte Ergebnisse.** Mehrere untersuchte Clients, darunter
  der TER-Client und das RSS-Widget des Core, speichern das dekodierte
  Ergebnis zwischen und lesen es bei jedem Treffer zurück; die gemessenen
  Transformationen laufen also bei einem Cache-Fehlschlag, nicht bei jedem
  Request. rx-shariff speichert den JSON-Text und dekodiert ihn bei jedem
  Treffer neu. Was TYPO3 zwischenspeichert, muss ein PHP-Wert sein, und ein
  natives Handle lässt sich nicht zwischenspeichern; zwischenspeicherbare
  Ergebnisse enden also ohnehin als Arrays.
* Ein echtes Netzwerk, ein Datenbankserver, der echte Extension-Index,
  PHP 8.4 mit :literal:`Dom\HTMLDocument` und
  :literal:`XML_OPTION_PARSE_HUGE`, ein Webserver und eine andere Maschine.

.. _native-code-payload-verdict:

Urteil je Klasse
----------------

* **Request-Bodys bauen: nichts zu gewinnen.** Die Kodierer für JSON, Formulare
  und XML sind C-Code. Über FFI müssen die Daten zuerst ein String werden, und
  diesen String zu erzeugen ist die Arbeit. Die Ausnahme ist CSV, das gelesen
  und als NDJSON geschrieben wird: 2,56–6,82× über FFI gegenüber dem
  schnellsten PHP, was die Gesamtaufgabe bei 100 Mbit/s 1,08–1,28× so schnell
  macht.
* **Kleines JSON und Fehlerantworten: Die Kosten des Aufrufs überwiegen.**
  Ein FFI-Aufruf, der ein Problemdokument nur kopiert, kostet zwei Drittel
  seines Dekodierens, und das Laden der Bibliothek kostet so viel wie
  175 Dekodiervorgänge erneut in einem Prozess und 350–700 beim ersten Mal.
* **Große CSV- und XML-Importe: zuerst die Schreibvorgänge in die Datenbank
  bündeln.** Mit einem Commit je Anweisung, wie der Core schreibt, beanspruchte
  die Datenbank etwa die Hälfte des Index-Imports, und die Erweiterung machte
  ihn 1,26–1,40× so schnell, FFI 1,00–1,08×. CSV zuerst mit einem
  :literal:`preg_match_all()` statt mit :literal:`fgetcsv()` lesen: Das allein
  machte das Lesen 2,3- bis 4,4-mal so schnell. Danach kommt ein Leser als
  PHP-Erweiterung in einem getrennten Paket in Betracht: 1,5–1,9× für den
  Index-Import in einer Transaktion und 0,98–1,65× für den CSV-Import gegenüber
  dem regulären Ausdruck. FFI half keinem der beiden Importe gegenüber dem
  schnellsten PHP, weil seine Zeilen erneut dekodiert werden müssen.
* **Großes JSON zu Arrays: eine vorhandene Erweiterung.** FFI kann keine
  Arrays liefern. simdjson, eine vorhandene Erweiterung, dekodierte 1,5- bis
  2,8-mal so schnell wie :literal:`json_decode()` und machte die
  Gesamtaufgabe 1,08–1,11× so schnell; für ein Feld eines Dokuments
  4,8–10×, die Gesamtaufgabe 1,04–1,19×.
* **Seitenweise Listen, von denen wenige Felder gebraucht werden:
  Projektion.** 3 von 30 Feldern aus jedem Objekt über FFI zu wählen war
  2,5- bis 3,1-mal so schnell wie :literal:`json_decode()` mit
  :literal:`array_column()`, die Gesamtaufgabe 1,13–1,16×, bei einer
  Spitze von 31 MiB statt 294 MiB.
* **Viele kleine Label-Dateien: ein Faktor ohne Gewicht.** 2,52–2,67× mit
  einer Erweiterung und 1,67–1,76× über FFI, was 6,5–10,8 ms je Durchlauf
  spart, und nur, solange der Label-Cache kalt ist.
* **HTML: zuerst Korrektheit.** Reguläre Ausdrücke sind am schnellsten, aber
  kein Parser, und :literal:`DOMDocument` nutzt den HTML-4-Parser von
  libxml2, der andere Bäume baut als Browser. Was zählt, ist ein
  HTML5-Parser: html5ever über FFI war 2,0–3,3× so schnell wie
  :literal:`DOMDocument`, und PHP 8.4 bringt einen eigenen HTML5-Parser mit.
* **Nichts davon gehört in diese Extension.** HTTP Guard entscheidet, ob ein
  Request hinausgehen darf; Bodys transformiert er nicht. Ein nativer Leser
  oder Schreiber gehört in ein getrenntes Paket mit Kriterien wie denen von
  :ref:`native-code-plan`.

.. _native-code-candidates:

Kandidaten und Urteile
======================

Primitive des Policy-Kerns in Rust
----------------------------------

Normalisierung, Adressklassifikation und CIDR-Vergleich.

* **Nutzen:** 3,3–8,3× je Klassifikation, das sind je nach Adresse
  1,99–5,34 µs. Bei einer Adresse sind das weniger als 1 % der CPU-Zeit
  eines geschützten Requests. Bei 64 Adressen, so vielen, wie eine Auflösung
  höchstens trägt, schätzt die dritte Messreihe 19,5–21,5 % für Adressen, die
  der PHP-Klassifikator im ersten Durchlauf findet, und 24,8–26,7 % für
  öffentliche IPv6-Adressen in den /12-Blöcken der regionalen Vergabestellen;
  siehe :ref:`native-code-request-share`.
* **Kosten:** FFI ist für Web-Requests standardmäßig gesperrt. Für jede
  Plattform werden Binärdateien gebraucht, und :literal:`PolicyEngine` braucht
  eine Nahtstelle für einen anderen Klassifikator.
* **Risiko:** zwei Implementierungen der Regeln, die entscheiden, ob eine
  Adresse kontaktiert werden darf.
* **Urteil:** nein, nicht über FFI. Ein Teil dieser Zeit ist in PHP zu holen:
  Allein der Wrapper um :literal:`inet_pton()` macht 527–548 ns jeder
  Klassifikation aus, und die sechs weiteren Durchläufe der Präfixschleife
  die 1,06–1,13 µs, die eine Adresse in einem /12-Block mehr kostet. Erst
  Hosts mit vielen Adressen bringen die Einsparung in die Nähe der Schwellen
  von Phase 3, über beide nur für öffentliche Adressen in den /12-Blöcken
  mit dem festen Resolver; ob echte Requests sie haben, soll das Profil aus
  Phase 1 zeigen, und das Mittel wäre eine PHP-Erweiterung.

DNS-Wire-Codec oder Resolver in Rust
------------------------------------

* **Nutzen:** 3,6–4,6× beim Dekodieren, das sind 7,16–8,49 µs für eine
  gewöhnliche Antwort und 113–130 µs für die Antwort mit 64 AAAA-Einträgen aus
  der Vergleichstabelle. Für einen Host, der auf 64 Adressen auflöst, sparte
  natives Dekodieren in der dritten Messreihe 101–102 µs, geschätzt 5,8–6,1 %
  der CPU-Zeit des Requests, und zusammen mit einer nativen Klassifikation
  21,6–22,4 %; siehe :ref:`native-code-request-share`. Ein Resolver selbst
  wartet auf das Netzwerk; seine Socket-Aufrufe sind in PHP bereits C-Code.
* **Kosten und Risiko:** wie oben, für einen Parser nicht vertrauenswürdiger
  Netzwerkeingaben, dessen Annahmeregeln Teil von :ref:`adr-0017` sind.
* **Urteil:** nein, nicht für sich allein. Sein Gewinn zählt nur bei Hosts
  mit vielen Adressen und zusammen mit dem Klassifikator, er gehörte also in
  denselben Vorschlag unter Phase 3.

Massen- und Offline-Auswertung von Entscheidungslogs
----------------------------------------------------

Große Mengen aufgezeichneter Entscheidungen außerhalb eines Requests
klassifizieren oder gruppieren, für Berichte oder Audits.

* **Nutzen:** 3,6–4,1× für die Gruppierung, unter dem Faktor fünf, den
  :ref:`native-code-plan` verlangt. Die Klassifikation vieler Adressen
  erreichte bei gleichem Ergebnis in der ersten Messreihe 4,9–5,9× und in den
  beiden späteren 5,7–5,8×; bei gleichem Ergebnis liegt der Faktor also um
  fünf. Für gepackte Eingaben ohne PHP-Wert je Adresse erreichte sie
  14,7–19,1×, doch diese Zeile lässt das Parsen und die Umwandlung aus, die
  Kriterium 2 einschließt, und vergleicht nicht mit der besten
  PHP-Implementierung; sie belegt Kriterium 2 nicht. Heute entscheidet das
  erste Kriterium: Die Extension hat keine solche Arbeitslast, und PHP
  klassifiziert 10.000 Adressen in 30,0–37,4 ms. Die Summen bleiben klein, bis
  Eingaben Millionen von Datensätzen erreichen. Die Kommandozeile darf FFI mit
  den Standardwerten nutzen.
* **Kosten:** eine getrennt gebaute und verteilte Binärdatei; das Paket der
  Extension kann heute kein ausführbares Programm enthalten. Echte Ereignisse
  müssen dekodiert werden, bevor sie gruppiert werden können, und das erledigt
  PHP bereits in C.
* **Risiko:** gering für den Guard, weil der Pfad keine Policy-Entscheidungen
  trifft.
* **Urteil:** zurückstellen. Es ist der einzige Ort, den dieser ADR für
  nativen Code öffnet, und nur als getrenntes, optionales Hilfsprogramm für
  die Kommandozeile, sobald die Kriterien in :ref:`native-code-plan` erfüllt
  sind. Nativer Code im Request-Pfad braucht Phase 3 und einen neuen ADR.
  Ein eigenständiges Programm ist einer FFI-Bibliothek vorzuziehen: Der Start
  eines Prozesses dauerte in den veröffentlichten Läufen 732–923 µs, was für
  eine Aufgabe, die Sekunden läuft, unerheblich ist.

Rechenintensive Transformationen ohne Bezug zur Policy
------------------------------------------------------

Request-Bodys bauen und Antworten lesen; Bild-, Dokument-, Kompressions-,
Hash- oder Serialisierungsarbeit.

* **Nutzen:** für Request- und Response-Bodys in :ref:`native-code-payload`
  gemessen. Einen Body zu bauen bringt nichts, weil die Kodierer von PHP C-Code
  sind. XML und CSV in Zeilen zu lesen war über FFI 0,83–1,48× so schnell wie
  das schnellste PHP und mit denselben Lesern als PHP-Erweiterung 2,0–3,81×.
  Mit gzip und einem berechneten Transfer bei 100 Mbit/s machte der beste
  native Leser JSON- und XML-Aufgaben 1,03–1,35× so schnell. Bilder, Dokumente,
  Kompression und Hashing wurden nicht gemessen; Hashing, Kompression, JSON und
  reguläre Ausdrücke sind in PHP bereits C-Code, und das Hashen eines
  Hostnamens dauerte 1,10–1,20 µs. Diese Extension hat keine solche
  Arbeitslast.
* **Kosten und Risiko:** Ein allgemeiner nativer Werkzeugkasten in einer
  Sicherheits-Extension vergrößert ihre Angriffsfläche und ihren
  Release-Prozess für etwas, das nicht ihr Zweck ist. Über FFI wird jedes
  Ergebnis, das PHP als Arrays braucht, ein zweites Mal dekodiert; eine
  PHP-Erweiterung braucht eine Binärdatei für jede Plattform.
* **Urteil:** nein, nicht hier. Ein konkreter Bedarf gehört in ein getrenntes
  Paket und muss dieselben Kriterien erfüllen; bei Importen kommen
  gebündelte Schreibvorgänge in die Datenbank zuerst.

Ein Rust-HTTP- oder API-Client über FFI
---------------------------------------

Nicht gebaut und nicht gemessen.

* **Nutzen:** höchstens die Zeit, die im PHP-Prozess rund um den Transfer
  vergeht. Diese Zeit ist keine Protokollarbeit: Die cURL-Erweiterung von PHP
  braucht 45,1–58,6 µs der 656–715 µs. Ein Client hinter der RequestFactory
  von TYPO3 muss weiterhin Guzzle-Optionen annehmen und PSR-7-Objekte
  zurückgeben; diese Schichten blieben also.
* **Kosten:** eine zweite HTTP- und TLS-Implementierung mit eigenem
  Vertrauensspeicher, eigenem Protokollverhalten und eigenem
  Abhängigkeitsbaum, bei den gängigen asynchronen Clients eine Runtime in
  PHP-Worker-Prozessen sowie Request- und Response-Bodys, die über die Grenze
  kopiert oder gestreamt werden.
* **Risiko:** Die Garantien des Guards beruhen auf Funktionen von libcurl: mit
  :literal:`CURLOPT_RESOLVE` festgelegte Adressen und eine Prüfung der
  tatsächlich kontaktierten Adresse. Ein neuer Client braucht diese
  Qualifikation erneut. Ein Client, der die Policy nicht implementiert, ist
  ein ungeschützter Ausgang; dasselbe gilt für darauf aufbauende API-Clients.
* **Urteil:** nein.

.. _native-code-alternatives:

Alternativen zu FFI
-------------------

* **Eine native PHP-Erweiterung in Rust.** `ext-php-rs
  <https://crates.io/crates/ext-php-rs>`_ stellt Bindings zur Zend-API bereit;
  Version 0.17.1 wurde am 2026-12-05 veröffentlicht, und das Projekt hat 1.0
  nicht erreicht. Eine Erweiterung umgeht :literal:`ffi.enable`, wird wie eine
  eingebaute Funktion aufgerufen und gibt PHP-Werte direkt zurück; ein Aufruf
  einer eingebauten Funktion dauerte hier 8 ns, ein FFI-Aufruf 53–56 ns. Sie
  braucht eine Binärdatei für jede PHP-Minor-Version, jeden
  Thread-Safety-Modus, jede CPU-Architektur und jede C-Bibliothek sowie einen
  Installationsweg außerhalb von TER und Composer. Die Studie zu Nutzdaten
  baute ihre Leser damit: Sie lieferten PHP-Arrays 2,0–2,5× so schnell wie
  der schnellste XML-Leser von PHP, wo derselbe Code über FFI 0,97–1,35×
  erreichte; siehe :ref:`native-code-payload-vehicles`. Urteil: das richtige
  Mittel, falls nativer Code im Request-Pfad je gerechtfertigt ist. Jetzt
  nicht.
* **Ein Sidecar oder Egress-Proxy.** Ein filternder Proxy wie `Smokescreen
  <https://github.com/stripe/smokescreen>`_ setzt Adressregeln außerhalb des
  PHP-Prozesses durch. Wird der gesamte ausgehende Verkehr über ihn gezwungen,
  erfasst er auch Clients, die den Guard umgehen. Er ist Infrastruktur, die
  ein Betreiber betreibt, und der Guard lehnt Proxyrouten heute ab; siehe
  :ref:`security-proxy`. Urteil: nützliche zusätzliche Verteidigungsebene auf
  Betreiberseite, kein Ersatz für den Guard und nicht Teil dieser Extension.
* **Ein Hilfsprozess.** Ein getrenntes Programm isoliert Abstürze und Speicher
  von PHP. Einen zu starten und auf ihn zu warten, dauerte in den
  veröffentlichten Läufen 732–923 µs Wanduhrzeit, das 0,95- bis 1,48-Fache
  der Wanduhrzeit eines ganzen geschützten Requests im selben Lauf
  (512–858 µs); länger war es in acht der zehn Läufe, und er funktioniert
  nicht, wo
  :literal:`proc_open()` deaktiviert ist. Urteil: nur für Offline-Arbeit
  geeignet.
* **WebAssembly.** Ein portables Modul würde die Plattformmatrix lösen. PHP
  bringt keine WebAssembly-Runtime mit; eine Runtime muss also als native
  Erweiterung oder über FFI geladen werden, und das Verteilungsproblem kehrt
  eine Ebene tiefer zurück. Nicht gemessen. Urteil: nein.
* **Der JIT von PHP.** Ein Lauf mit dem Tracing-JIT maß 2,14 µs für eine
  öffentliche IPv4-Adresse und 312 µs für die Prüfung mit 64 Adressen,
  gegenüber 3,07–3,41 µs und 434–473 µs ohne. Der JIT ist eine Einstellung des
  Betreibers und keine Abhängigkeit der Extension.
* **Den PHP-Code optimieren.** Das ist der empfohlene Weg; siehe unten.

.. _native-code-matrix:

Empfehlungsmatrix
-----------------

.. list-table::
    :header-rows: 1

    * - Kandidat
      - Nutzen
      - Kosten und Risiko
      - Urteil
    * - Policy-Primitive über FFI
      - Weniger als 1 % der CPU-Zeit eines Requests bei einer Adresse,
        geschätzt 19,5–26,7 % bei 64, je nach Adressen
      - Hoch
      - Nein
    * - DNS-Codec oder Resolver über FFI
      - 7,16–8,49 µs je gewöhnlicher Antwort; bei 64 Einträgen geschätzt
        5,8–6,1 % des Requests
      - Hoch
      - Nein
    * - Offline-Massenauswertung
      - Gruppierung 3,6–4,1×, unter dem verlangten Faktor fünf; Klassifikation
        bei gleichem Ergebnis 4,9–5,9×; heute keine Arbeitslast
      - Mittel
      - Zurückstellen; Kriterien unten
    * - Request-Bodys in nativem Code bauen
      - Keiner: Die Kodierer sind C-Code. CSV zu NDJSON 2,56–6,82× ist die
        Ausnahme
      - Hoch für diese Extension
      - Nein
    * - Antwort-Leser über FFI
      - Zeilen 0,83–1,48×, danach erneut mit :literal:`json_decode()`
        dekodiert; Index-Import des Core 1,00–1,08×
      - Hoch für diese Extension
      - Nein
    * - Antwort-Leser als PHP-Erweiterung
      - Zeilen 2,0–3,81×; Index-Import des Core 1,26–1,40× mit einem Commit je
        Anweisung; in einer Transaktion der Index-Import 1,5–1,9×, der
        CSV-Import 0,98–1,65×
      - Hoch: eine Binärdatei je Plattform, vom Betreiber installiert
      - Nicht hier; ein getrenntes Paket, nach dem Bündeln der
        Schreibvorgänge in die Datenbank
    * - Rust-HTTP- oder API-Client
      - Nicht gemessen; die Guzzle- und PSR-7-Schichten blieben
      - Sehr hoch
      - Nein
    * - Rust-PHP-Erweiterung
      - Wie bei den Primitiven, ohne die FFI-Grenzen
      - Hoch
      - Nur bei neuen Belegen
    * - Egress-Proxy
      - Erfasst ungeschützte Clients
      - Infrastruktur des Betreibers
      - Außerhalb dieser Extension
    * - Hilfsprozess
      - Isolation
      - 732–923 µs je Start
      - Nur offline
    * - WebAssembly
      - Portabilität
      - Braucht eine native Runtime
      - Nein
    * - Optimiertes PHP
      - Fester Aufwand; der Transfer-Overhead nach einem Profil
      - Gering
      - Ja, zuerst

.. _native-code-plan:

Stufenweiser und umkehrbarer Plan
=================================

Phase 0: nur Forschung
----------------------

Diese Änderung. Sie fügt den Vorschlag, diese Seite und das
Forschungsverzeichnis hinzu. Es wird kein Code ausgeliefert oder geladen. Ein
Revert entfernt nur Dokumentation und Forschungsdateien.

Phase 1: in PHP optimieren
--------------------------

Kein nativer Code. Jeder Schritt ist eine interne Änderung, die von den
bestehenden Unit-, Mutations- und Wire-Gates abgedeckt wird, und jeder lässt
sich einzeln zurücknehmen.

#. Geschützte Requests profilieren und festhalten, auf wie viele Adressen
   ihre Hosts auflösen. Der Guard fügt einem Guzzle-Request hier 344–464 µs
   hinzu, davon sind 20,5–24,2 µs Policyprüfung mit einer Adresse. Der größte
   Teil des Rests ist noch nicht aufgeschlüsselt.
#. Den Klassifikator erst erzeugen, wenn ein Request ihn braucht, oder seine
   Tabellen vorkompiliert laden: 401–434 µs gegenüber 53–95 ns für ein bloßes
   :literal:`require` mit Opcode-Cache. Der Korpus und seine Prüfung bleiben
   die Quelle; eine kompilierte Datei wird erzeugt und gegen sie geprüft.
#. Eine unveränderte Konfiguration nicht erneut validieren: 3,38–3,74 ms für
   128 Endpoints.
#. Prüfen, was sich je Request wiederholt, ohne zu ändern, was akzeptiert
   wird: :literal:`RuntimeSupport::assertSupported()` zweimal,
   :literal:`NativeOperation::attempt()` um :literal:`inet_pton()` und die
   Präfixschleife in :literal:`AddressClassifier::classify()`.

Jeder Schritt wird vorher und nachher mit den Skripten dieser Untersuchung
gemessen.

Phase 2: optionales Offline-Hilfsprogramm
-----------------------------------------

Die Schwellen dieser und der nächsten Phase (zehn Sekunden, Faktor fünf, 20 %)
sind Festlegungen. Sie sagen, wie viel Gewinn die Kosten einer Binärdatei
rechtfertigt, und sind nicht aus den Messungen abgeleitet. An ihnen gemessen
würde das Hilfsprogramm heute nicht gebaut, weil Kriterium 1 scheitert: Es
gibt keine Offline-Arbeitslast. Kriterium 2 allein würde das nicht
entscheiden. Die Gruppierung dieser Untersuchung war 3,6–4,1× so schnell wie
ihr PHP-Gegenstück, unter dem Faktor fünf; die Klassifikation vieler Adressen
erreichte bei gleichem Ergebnis 4,9–5,9× und für gepackte Eingaben
14,7–19,1×.

Das Hilfsprogramm ist ein eigenständiges Kommandozeilenprogramm, das PHP als
Prozess startet. Es wird getrennt vom Paket der Extension verteilt. Eine
FFI-Bibliothek ist nicht das Mittel.

Nur wenn alles Folgende zutrifft:

#. **Bedarf.** Es gibt eine echte Offline-Arbeitslast, und die
   PHP-Implementierung braucht für eine realistische Eingabe mehr als zehn
   Sekunden.
#. **PHP zuerst.** Die beste PHP-Implementierung wurde gebaut und gemessen,
   und die native ist Ende zu Ende mindestens fünfmal so schnell,
   einschließlich Dekodierung und Umwandlung.
#. **Übereinstimmung.** Der Differenzialtest meldet auf jeder unterstützten
   Plattform keinen Unterschied, x86-64 und aarch64 mit glibc und musl, und
   abdeckungsgesteuertes Fuzzing der nativen Parser hat innerhalb eines
   vereinbarten Budgets nichts gefunden.
#. **Opt-in.** Die Standardinstallation enthält und startet keinen nativen
   Code. Das Hilfsprogramm läuft auf der Kommandozeile mit den Standardwerten
   von PHP und braucht kein FFI.
#. **Fehlerfall.** Ein fehlendes, inkompatibles oder fehlschlagendes
   Hilfsprogramm macht die Funktion nicht verfügbar. Nichts fällt
   stillschweigend auf eine schwächere Prüfung zurück, und der PHP-Kern bleibt
   die einzige Implementierung, die Policy-Entscheidungen trifft.
#. **Lieferkette.** Festgelegte Toolchain, gesperrte Abhängigkeiten, ein
   reproduzierbarer Build, den ein unabhängiger Nachbau bestätigt, eine
   Signatur und Provenance je Binärdatei, ein SBOM-Eintrag sowie
   Abhängigkeitsaktualisierungen und statische Analyse für Rust in der CI.
#. **Verantwortung.** Benannte Maintainer, die Rust und die C-Schnittstelle
   prüfen.
#. **Offene Punkte.** Die Punkte unter :ref:`native-code-open-points` sind für
   die betroffenen Plattformen beantwortet.

Scheitert ein Kriterium, wird das Hilfsprogramm nicht gebaut. Es später zu
entfernen, entfernt die Funktion und sonst nichts.

Phase 3: nativer Code im Request-Pfad
-------------------------------------

Nur bei neuen Belegen und nur über einen neuen ADR. Anlass für einen solchen
ist ein Profil nach Phase 1, das eine CPU-gebundene Stufe des Kerns mit
mindestens 20 % der CPU-Zeit geschützter Requests zeigt. Diese Schwelle
entscheidet nicht: Eine Stufe mit dem Anteil :literal:`s`, die
:literal:`k`-mal so schnell wird, senkt die CPU-Zeit um
:literal:`s × (1 − 1/k)`; eine Stufe von genau 20 % ergibt also nie eine
Senkung um 20 %. Der Vorschlag muss alles Folgende erfüllen:

#. **Referenz-Requests.** Das Profil und jede Messung verwenden geschützte
   Requests, wie eine echte Installation sie sendet, und geben an, auf wie
   viele Adressen ihre Hosts auflösen und ob Verbindungen wiederverwendet
   werden. Zeiten sind CPU-Zeiten des PHP-Prozesses, Ende zu Ende gemessen.
   Bei einer Adresse macht die Klassifikation weniger als 1 % dieser Zeit
   aus; bei 64 Adressen schätzt die dritte Messreihe 18,3–30,9 %, je nach
   Adressen und danach, ob DNS den Host auflöst; siehe
   :ref:`native-code-request-share`.
#. **Gewinn.** Eine native Implementierung senkt die CPU-Zeit dieser Requests
   um mindestens 20 %, bestätigt auf einer zweiten Maschine. Diese Bedingung
   entscheidet.
#. **Mittel.** Eine PHP-Erweiterung, nicht FFI. Die Standardinstallation
   enthält und lädt keinen nativen Code. Der Betreiber installiert und
   aktiviert die Erweiterung, und ohne sie arbeitet der Guard wie heute.
#. **Übereinstimmung.** Der PHP-Kern bleibt die Referenz. Eine native Stufe
   im Request-Pfad wirkt an Policy-Entscheidungen mit; deshalb meldet der
   Differenzialtest auf jeder unterstützten Plattform keinen Unterschied,
   x86-64 und aarch64 mit glibc und musl, und abdeckungsgesteuertes Fuzzing
   der nativen Parser hat innerhalb eines vereinbarten Budgets nichts
   gefunden.
#. **Fehlerfall.** Eine fehlende oder inkompatible Erweiterung lässt den
   PHP-Kern zuständig, und der Guard meldet, welche Implementierung läuft. Ein
   fehlschlagender Aufruf lehnt den Request ab. Nichts fällt stillschweigend
   auf eine schwächere Prüfung zurück.
#. **Lieferkette, Verantwortung und offene Punkte.** Die Kriterien 6 bis 8
   der Phase 2 gelten für die Erweiterung.

.. _native-code-limits:

Grenzen dieser Belege
=====================

* Eine Maschine, eine PHP-Version, ein Compiler und eine C-Bibliothek. Die
  Maschine war geteilt, absolute Werte schwanken deshalb. Jede Spanne zeigt
  die Streuung dreier aufeinanderfolgender Läufe einer Messreihe; ein
  späterer Lauf lag außerhalb mehrerer Spannen der ersten Messreihe, siehe
  :ref:`native-code-rerun`.
* Die meisten Zeiten wurden mit dem ersten Stand des Prototyps gemessen. Der
  aktuelle Stand ergänzt Prüfungen an der Grenze und wurde nur in den beiden
  späteren Messreihen gemessen, für die Vergleiche mit denselben PHP-Werten,
  die Anteile an einem geschützten Request und, in der dritten, das erste
  Laden der Bibliothek.
* Die Ende-zu-Ende-Werte nutzen Loopback ohne TLS und ohne DNS; nur die
  Schätzung für einen Host, den DNS auflöst, verwendete einen DNS-Server auf
  Loopback. Sie zeigen CPU-Overhead, nicht die Latenz eines echten Requests.
* Die Einsparungen innerhalb von :literal:`PolicyEngine` und die Anteile an
  einem geschützten Request mit mehreren Adressen sind Schätzungen.
* Dass TYPO3 den Klassifikator beim Start erzeugt, wurde aus der
  Service-Verdrahtung gelesen und nicht in einer laufenden TYPO3-Instanz
  gemessen.
* PHP-FPM, Apache, threadsicheres PHP, langlebige Worker, aarch64, musl, macOS
  und Windows wurden nicht getestet. Die Punkte unter
  :ref:`native-code-open-points` wurden nicht untersucht.
* Es wurde kein HTTP-Client, kein Resolver und kein WebAssembly-Modul gebaut
  und keine PHP-Erweiterung des Policy-Kerns; die Studie zu Nutzdaten baute
  ihre Leser als eine. Die Urteile dazu beruhen auf den Messungen des
  bestehenden Pfads und auf der zitierten Dokumentation.
* Die Studie zu Nutzdaten nutzte erzeugte Eingaben außer den Label-Dateien
  des Core, darunter einen synthetischen Extension-Index. Ihre Transferzeiten
  sind aus Bytezahlen berechnet, und ihre Datenbank ist SQLite im selben
  Prozess, kein Datenbankserver. Die Erhebung las Code und führte keinen
  davon aus, und die Werte von TextDB sind die eigenen dieses Repositorys.
  :ref:`native-code-payload-gaps` nennt, was nicht gemessen wurde.
* Die CI prüft die PHP-Dateien des Forschungsverzeichnisses auf Syntax und
  Coding-Style, weil beide Prüfungen :file:`Build/` durchsuchen. Der
  Security-Workflow führt seine statische Analyse (Opengrep) und seine
  Secret-Suche (Betterleaks) für jeden Pull Request aus, und keine von beiden
  nimmt dieses Verzeichnis aus. Zehn Befunde der statischen Analyse sind im
  Code mit Begründung unterdrückt: in :file:`measure-php-baseline.php` zwei
  Prozessstarts und ein Löschen einer Datei, in
  :file:`measure-like-for-like.php` zwei Prozessstarts, in den Skripten der
  Studie zu Nutzdaten drei Prozessstarts, ein Löschen einer Datei und ein
  Aufruf von :literal:`unserialize()`, der keine Objekte zulässt, wie ihn der
  Parser des Extension-Index im Core macht. Die Skripte löschen Dateien nur in
  Arbeitsverzeichnissen, die sie selbst angelegt haben. Die CI baut die
  Prototypen nicht und führt weder die Rust-Tests noch die Forschungsskripte
  aus.
