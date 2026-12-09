.. _adr-0020:

====================================================================
ADR-0020: PHP bleibt der Request-Pfad; nativer Code nur nach Messung
====================================================================

:Status: Vorgeschlagen
:Datum: 2026-12-06
:Bezug: Betrifft ADR-0009, ADR-0015 und ADR-0017; ändert keines davon.

.. _adr-0020-context:

Kontext
=======

Die Frage ist, ob HTTP Guard rechenintensive Operationen, Transformationen
oder Clients in Rust ausführen und aus PHP über FFI oder auf einem anderen
nativen Weg aufrufen soll.

Der Sicherheitskern parst Ziele, klassifiziert Adressen und dekodiert
DNS-Antworten in PHP; siehe :ref:`adr-0009` und :ref:`adr-0017`. Sein
Transport ist die cURL-Erweiterung von PHP. Die Extension wird als ein
installierbares Paket aus PHP-Quelltext ohne Build-Schritt ausgeliefert; siehe
:ref:`adr-0015`.

Ein Forschungsprototyp implementiert Adressklassifikation, das Dekodieren von
DNS-Antworten und eine Gruppierung von Zeilen in Rust hinter einer
C-Schnittstelle. Er wurde auf einer Maschine mit dem PHP-Kern verglichen und
gemessen. :ref:`native-code-evaluation` hält Methode, alle Werte und ihre
Grenzen fest. Jede Spanne dieser ersten Studie umfasst die drei
aufeinanderfolgenden Läufe einer Messreihe, der ersten, wenn keine andere
genannt ist; ein späterer Lauf unter anderer Last lag außerhalb mehrerer
Spannen der ersten Messreihe. In Kürze:

* Im Differenzialtest seines aktuellen Stands, mit 305.587 Vergleichen auf
  135.210 verschiedenen deterministischen Eingaben, lieferte der Prototyp
  dasselbe wie der PHP-Kern. Bei gleichem Ergebnis klassifizierte, dekodierte
  und gruppierte er 3,3- bis 8,3-mal so schnell.
  Der Aufbau der Regeltabellen gewann 1,1× nur ohne die Schemaprüfung des
  PHP-Konstruktors; mit ihr war der native Aufbau langsamer.
* Ein geschützter Request über Loopback dauerte 656–715 µs. Seine
  Policyprüfung dauerte 20,5–24,2 µs, die Klassifikation seiner Adresse etwa
  3 µs. Die cURL-Erweiterung von PHP brauchte bei direktem Aufruf 45,1–58,6 µs
  für denselben Request. Der Rest vergeht im PHP-Prozess rund um den Transfer.
  Der spätere Lauf ergab 512 µs für den geschützten Request und 78,5 µs für
  den direkten Aufruf.
* Die Einsparung einer nativen Klassifikation wächst mit der Zahl der
  Adressen, auf die ein Host auflöst, und hängt von den Adressen ab. Bei
  einer Adresse beträgt sie weniger als 1 % der CPU-Zeit des geschützten
  Requests. Bei 64 Adressen, so vielen, wie eine Auflösung höchstens trägt,
  schätzt die dritte Messreihe 24,8–26,7 % für öffentliche IPv6-Adressen in
  den /12-Blöcken der regionalen Vergabestellen, mit einem Anteil der
  Klassifikation in PHP von 28,7–30,9 %, und 19,5–21,5 % für Adressen, die
  der PHP-Klassifikator im ersten Durchlauf findet, mit einem Anteil von
  23,6–26,0 %. Für einen Host, den DNS auflöst, würden native Klassifikation
  und natives Dekodieren zusammen geschätzt 21,6–22,4 % einsparen. Requests
  mit vielen Adressen wurden nicht Ende zu Ende gemessen.
* Der Klassifikator baut seine Tabellen in 401–434 µs auf. Die
  Service-Verdrahtung erzeugt ihn beim Start von TYPO3. Ein bloßes
  :literal:`require` der Tabellen als vorkompilierte PHP-Datei dauerte mit
  Opcode-Cache 53–95 ns, in zwei Einzelläufen.
* Mit dem PHP-Standardwert :literal:`ffi.enable=preload` lehnte die Web-SAPI
  FFI ab. FFI funktioniert aus vorgeladenem Code nach einer Änderung an
  :file:`php.ini` und einem Neustart. Request-Code darf danach C-Funktionen
  aufrufen und C-Daten verwenden, die vorgeladener Code angelegt hat, aber
  selbst keine C-Daten anlegen. Ein vorgeladener Helfer mit zwei Methoden
  genügte, damit Request-Code die Bibliothek nutzen konnte; er dient jedem
  Skript des Servers gleichermaßen. :literal:`FFI::load()` schlug fehl, wo der
  Server als root startete und als anderer Benutzer vorlud;
  :literal:`ffi.preload` funktionierte dort.
  Der andere Weg ist :literal:`ffi.enable=true`, was jedem PHP-Skript des
  Servers direkten Zugriff auf die C-Bibliothek gibt.
* Nativer Code braucht eine Binärdatei je CPU-Architektur und C-Bibliothek.
  Der Release-Nachweis deckt Quellarchive ab.

Eine zweite Studie fragte dasselbe für die Arbeit rund um einen Request:
JSON-, XML- oder Formular-Bodys aus Arrays, Tabellenzeilen oder CSV bauen und
JSON-, XML- oder HTML-Antworten, Fehlerantworten eingeschlossen, in Arrays
oder Zeilen lesen. Sie las 165 Flüsse in TYPO3 Core, im Code des TER, in
Community-Extensions und in öffentlichen Repositorys, maß einen zweiten
Prototyp am schnellsten PHP jeder Arbeitslast und las die Rust-Arbeit, die
das Repository von TextDB festhält. :ref:`native-code-payload` hält Methode,
Werte und ihre Grenzen fest. Ihre Spannen umfassen die dort genannten
Messreihen, meist die fünf einfachen Messreihen der Arbeitslasten, und die
genannten Arbeitslasten und Größen; die Werte von TextDB sind zwei Importe
jenes Repositorys. In Kürze:

* Request-Bodys zu bauen bringt nichts: Die Kodierer für JSON, Formulare und
  XML sind C-Code, und den String zu erzeugen ist die Arbeit. Die Ausnahme,
  CSV, das gelesen und als NDJSON geschrieben wird, lief über FFI
  2,56–6,82× so schnell wie das schnellste PHP, ein
  :literal:`preg_match_all()` über den Text, und 8,25–11,2× so schnell wie
  :literal:`fgetcsv()`.
* FFI kann keine PHP-Arrays anlegen. Jedes Ergebnis, das PHP als Arrays
  braucht, kostet ein :literal:`json_decode()`, daher erreichten XML-Leser
  über FFI 0,97–1,35× und CSV-Zeilen 0,83–1,48× gegenüber dem regulären
  Ausdruck. Dieselben Rust-Leser als PHP-Erweiterung erreichten 2,0–2,5×
  für XML und 2,39–3,81× für CSV, schneller als FFI, wo immer beide
  gemessen wurden. simdjson, eine vorhandene Erweiterung, dekodierte großes
  JSON 1,5- bis 2,8-mal so schnell wie :literal:`json_decode()`.
* Ganze Aufgaben ändern sich weniger. Mit Dekomprimierung und einem aus der
  Bytezahl berechneten Transfer bei 100 Mbit/s machte der beste native Leser
  JSON- und XML-Aufgaben 1,03–1,35× so schnell. Der Import des
  Extension-Index durch den Core, mit den Transaktionen des Core und seinen
  50 Zeilen je Anweisung für einen Datenbankserver, lief
  über FFI 1,00–1,08× und mit der Erweiterung 1,26–1,40× so schnell.
* In den Aufzeichnungen von TextDB kam jeder große Gewinn vom Bündeln der
  Schreibvorgänge in die Datenbank, 18× und 33× in PHP. In seinem ganz in
  Rust geschriebenen Import war das Parsen 1,5–4,0 % der Zeit.
* Ein Durchlauf über die 213 Label-Dateien des Core dauerte in PHP 16,9 ms.
  Native Leser würden davon 6,5–10,8 ms sparen, und nur, solange der
  Label-Cache kalt ist.

.. _adr-0020-decision:

Entscheidung
============

Dieser ADR schlägt Folgendes vor. Außer dem Forschungsmaterial ist nichts
davon umgesetzt.

#. Die installierbare Extension enthält keinen nativen Code und lädt keinen.
   Policyprüfung, DNS-Dekodierung und Transfersteuerung bleiben PHP. Der
   Transport bleibt die cURL-Erweiterung von PHP.
#. Performance-Arbeit am Request-Pfad geschieht zuerst in PHP: einen
   geschützten Request profilieren, den Klassifikator erst bei Bedarf erzeugen
   oder seine Tabellen vorkompiliert laden, eine unveränderte Konfiguration
   nicht erneut validieren und prüfen, was sich je Request wiederholt.
#. Nativer Code für Offline-Massenverarbeitung auf der Kommandozeile darf nur
   vorgeschlagen werden, wenn jedes Kriterium der Phase 2 in
   :ref:`native-code-plan` erfüllt ist. Das Mittel ist ein optionales,
   eigenständiges Programm, das PHP als Prozess startet und das außerhalb des
   Pakets der Extension verteilt wird. Unter den Kriterien: eine echte
   Offline-Arbeitslast, für die die PHP-Implementierung mehr als zehn Sekunden
   braucht, und eine native Implementierung, die Ende zu Ende mindestens
   fünfmal so schnell ist. Heute gibt es keine solche Arbeitslast, also wird
   kein Hilfsprogramm gebaut. Von den hier gemessenen Arbeitslasten erreichte
   die Gruppierung 3,6–4,1× und würde den Faktor verfehlen; die
   Klassifikation vieler Adressen erreichte bei gleichem Ergebnis 4,9–5,9×.
#. Nativer Code im Request-Pfad braucht einen neuen ADR und muss jedes
   Kriterium der Phase 3 in :ref:`native-code-plan` erfüllen. Ein nach den
   PHP-Optimierungen erstelltes Profil, das eine CPU-gebundene Stufe des
   Kerns mit mindestens 20 % der CPU-Zeit geschützter Requests zeigt, ist der
   Anlass, einen solchen zu schreiben. Entscheidend ist eine gemessene
   Senkung dieser CPU-Zeit um mindestens 20 %, Ende zu Ende, für Requests,
   wie eine echte Installation sie sendet, einschließlich der Zahl der
   Adressen, auf die ihre Hosts auflösen. Das Mittel ist eine
   PHP-Erweiterung statt FFI.
#. Die Schwellen in den beiden vorstehenden Punkten sind Festlegungen. Sie
   sagen, wie viel Gewinn die Kosten einer Binärdatei rechtfertigt, und sind
   nicht aus den Messungen abgeleitet.
#. Nativer Code zum Bauen von Request-Bodys oder Lesen von Antworten ist kein
   Teil dieser Extension. Für Importe großer Dokumente gilt die Reihenfolge:
   die Schreibvorgänge in die Datenbank bündeln, das schnellste PHP nutzen,
   etwa ext/xml mit SAX-Handlern, ein :literal:`preg_match_all()` für CSV und
   :literal:`json_decode()`, und erst dann einen Leser als PHP-Erweiterung in
   einem getrennten Paket erwägen, etwa simdjson für JSON, unter Kriterien
   wie denen von :ref:`native-code-plan`. Für Ergebnisse, die PHP als Arrays
   braucht, ist das Mittel eine PHP-Erweiterung, nicht FFI: Die Erweiterung
   schlug FFI, wo immer beide gemessen wurden, die Gewinne von FFI gegenüber
   dem schnellsten PHP blieben für Zeilen klein (0,83–1,48× für CSV,
   0,97–1,35× für XML), und FFI ist für Web-Requests standardmäßig
   geschlossen. Diese Reihenfolge folgt aus den Messungen von
   :ref:`native-code-payload` und setzt keine eigene Schwelle.
#. Jede native Komponente ist Opt-in, und der PHP-Kern bleibt die Referenz.
   Eine Offline-Komponente trifft keine Policy-Entscheidungen. Eine native
   Stufe im Request-Pfad würde an ihnen mitwirken; Phase 3 legt fest, was sie
   dafür zeigen muss. Eine fehlende, inkompatible oder fehlschlagende
   Komponente macht ihre Funktion nicht verfügbar. Nichts fällt
   stillschweigend auf eine schwächere Prüfung zurück. Die Extension verlangt
   nie :literal:`ffi.enable=true`.
#. Jede native Komponente wird auf jeder unterstützten Plattform durch einen
   Differenzialtest mit der PHP-Referenz verglichen, wird gefuzzt, wird mit
   festgelegter Toolchain reproduzierbar gebaut und trägt je Binärdatei eine
   Signatur und Provenance.
#. Die Prototypen bleiben als Beleg unter :file:`Build/Research/RustFfi/`,
   der der Studie zu Nutzdaten in :file:`Build/Research/RustFfi/payload/`.
   Kein Paket enthält sie. Die CI prüft ihre PHP-Skripte auf Syntax und
   Coding-Style, und die statische Analyse und die Secret-Suche des
   Security-Workflows erfassen sie; elf Befunde der Analyse sind im Code mit
   Begründung unterdrückt, drei in :file:`measure-php-baseline.php`, zwei in
   :file:`measure-like-for-like.php` und sechs in den Skripten der Studie zu
   Nutzdaten. Die CI baut nichts davon und führt nichts davon aus.

.. _adr-0020-alternatives:

Verworfene Alternativen
=======================

* **Rust-Policy-Primitive über FFI im Request-Pfad:** würde bei einer Adresse
  weniger als 1 % der CPU-Zeit eines geschützten Requests sparen und bei 64 in
  der dritten Messreihe geschätzt 19,5–26,7 %, je nach Adressen, läuft mit den
  PHP-Standardwerten nicht in Web-Requests und fügt eine zweite Implementierung
  sicherheitskritischen Parsings hinzu.
* **Rust-DNS-Codec oder -Resolver:** würde 7,16–8,49 µs je gewöhnlicher Antwort
  sparen und 113–130 µs bei einer Antwort mit 64 Einträgen. In der dritten
  Messreihe würde er bei der Auflösung eines Hosts mit 64 Adressen 101–102 µs
  sparen, geschätzt 5,8–6,1 % eines solchen Requests. Der Resolver selbst
  wartet auf das Netzwerk. Sein Gewinn zählt nur zusammen mit dem
  Klassifikator.
* **Rust-HTTP- oder API-Client über FFI:** Die Protokollarbeit ist bereits
  nativ. Eine zweite HTTP- und TLS-Implementierung braucht die
  Transportqualifikation erneut, und ein Client, der die Policy nicht
  implementiert, ist ein ungeschützter Ausgang.
* **ffi.enable=true verlangen:** gibt jedem PHP-Skript des Servers die
  C-Bibliothek, vorbei an :literal:`disable_functions`,
  :literal:`open_basedir` und :literal:`memory_limit`.
* **Eine PHP-Erweiterung in Rust, jetzt:** umgeht die Grenzen von FFI, braucht
  aber eine Binärdatei für jede PHP-Minor-Version, jeden Thread-Safety-Modus,
  jede CPU-Architektur und jede C-Bibliothek, ohne einen Nutzen, der das
  rechtfertigt.
* **Ein Sidecar oder Egress-Proxy anstelle des Guards:** Infrastruktur des
  Betreibers. Er ist eine nützliche zusätzliche Verteidigungsebene, aber der
  Guard lehnt Proxyrouten heute ab, und die Extension kann ihn nicht liefern.
* **Ein Hilfsprozess je Request:** Einen Prozess zu starten und auf ihn zu
  warten, dauerte in den veröffentlichten Läufen 732–923 µs Wanduhrzeit, das
  0,95- bis 1,48-Fache der Wanduhrzeit eines ganzen geschützten Requests im
  selben Lauf (512–858 µs), länger in acht von zehn Läufen.
* **WebAssembly:** PHP bringt keine Runtime dafür mit; zuerst müsste also eine
  native Runtime geladen werden.
* **Transformationen von Nutzdaten über FFI:** Request-Bodys gewinnen nichts,
  weil die Kodierer von PHP C-Code sind. Leser verlieren den größten Teil
  ihres Gewinns an das :literal:`json_decode()` ihres Ergebnisses und
  erreichten 0,97–1,35× für XML-Zeilen und 0,83–1,48× für CSV-Zeilen
  gegenüber dem schnellsten PHP. Ergebnisse, die Text bleiben oder kleiner
  werden, gewannen mehr: CSV zu NDJSON 2,56–6,82×, eine Projektion von
  JSON-Listen 2,5–3,1× und die Felder einer HTML-Seite 2,0–3,3× gegenüber
  :literal:`DOMDocument`. Eine Erweiterung, simdjson für JSON oder dieselben
  Leser als Erweiterung gebaut, gewann mehr, wo immer sie gemessen wurde.
* **Ein ganz in nativem Code geschriebener Import**, wie auf einem Branch
  von TextDB: Die Bibliothek parst und schreibt über einen eigenen
  Verbindungspool, mit den Voreinstellungen ihres Datenbank-Crates zehn
  MySQL-Verbindungen. Sie verlässt die Datenbankschicht von TYPO3, deren
  Verbindungseinstellungen und Transaktionen und bringt einen eigenen
  Datenbank-Client mit; im aufgezeichneten Import war das Parsen 1,5–4,0 %
  der Zeit, und das Bündeln der Schreibvorgänge brachte den Gewinn.

.. _adr-0020-consequences:

Konsequenzen
============

Die Extension bleibt aus dem Quelltext installierbar, ohne Compiler,
Binärdatei, Änderung an :file:`php.ini` oder Neustart. Unterstützte
Plattformen und der Release-Nachweis bleiben unberührt.

Der gemessene Overhead des Guards bleibt vorerst bestehen. Die
PHP-Optimierungen sind Folgearbeit mit eigenen Änderungen und Messungen;
dieser ADR verspricht dafür keine Ergebnisse.

Der Prototyp zeigt, dass sich die Primitive des Kerns in Rust nachbilden
lassen, und zu welchem Preis. Er wird nicht als zweite Implementierung
gepflegt und kann entfernt werden, sobald dieser Vorschlag abgelehnt oder
ersetzt ist.

Für Arbeit an Nutzdaten legt der ADR eine Reihenfolge statt einer Komponente
fest: zuerst gebündelte Schreibvorgänge in die Datenbank, dann die
C-Funktionen von PHP, zuletzt ein Leser als PHP-Erweiterung in einem
getrennten Paket. :ref:`native-code-payload-verdict` gibt das Urteil für die
gemessenen Klassen von Arbeitslasten, darunter großes JSON (simdjson) und
seitenweise Listen (eine Projektion).

Die Annahme dieses ADR schließt nativen Code nicht für immer aus. Sie legt
fest, was ein späterer Vorschlag zeigen muss.

.. _adr-0020-verification:

Quellen und Nachweis
====================

:ref:`native-code-evaluation` enthält die Messungen, das beobachtete Verhalten
von PHP FFI, die Analyse von Paketierung und Lieferkette, das Urteil zu jedem
Kandidaten und den stufenweisen Plan. Der Prototyp liegt in
:file:`Build/Research/RustFfi/src/`, seine C-Deklarationen in
:file:`Build/Research/RustFfi/http_guard_native.h`.
:file:`Build/Research/RustFfi/compare-native.php` ist der Differenzialtest und
der Vergleich, :file:`Build/Research/RustFfi/measure-php-baseline.php` die
PHP-Basismessung, und :file:`Build/Research/RustFfi/README.md` nennt die
Befehle.

Die Werte der ersten Studie stammen aus Messreihen von je drei
aufeinanderfolgenden Läufen auf einer geteilten virtuellen Maschine am
2026-12-06 mit PHP 8.3.6, glibc 2.39 und rustc 1.97.0. Die erste Messreihe lief
auf dem Branch :literal:`main` bei Commit :literal:`417121d`. Die Skripte der
Untersuchung liegen auf dem Branch dieses Vorschlags, und die beiden späteren
Messreihen liefen dort, mit unverändertem PHP-Kern jenes Commits. Ein späterer
Lauf auf derselben Maschine ergab mehrere Werte außerhalb der Spannen der
ersten Messreihe, und die spätere Messreihe lief, während die Messreihen der
Nutzdatenstudie auf derselben Maschine liefen. Die Berichte aller Läufe liegen
in :file:`Build/Research/RustFfi/measurements/`. Die Werte sind explorativ und
kein Qualifikationsnachweis. Die meisten Zeiten wurden mit dem ersten Stand des
Prototyps gemessen. Eine automatisierte Prüfung fand, dass dessen Batch-Aufruf
den PHP-Prozess beenden konnte; der aktuelle Stand lehnt einen solchen Aufruf
ab. Er wurde erneut mit dem PHP-Kern verglichen und in zwei späteren Messreihen
am selben Tag für die Vergleiche mit denselben PHP-Werten und die Anteile an
einem geschützten Request gemessen, mit
:file:`Build/Research/RustFfi/measure-like-for-like.php`; die dritte Messreihe
ergänzte eine zweite Adressform, einen Host, den ein DNS-Server auf Loopback
auflöst, und das erste Laden der Bibliothek. Der Differenzialtest vergleicht
deterministische Eingaben mit einer C-Bibliothek; er ist kein Äquivalenzbeweis.
Dass TYPO3 den Klassifikator beim Start erzeugt, wurde aus der
Service-Verdrahtung gelesen und nicht in einer laufenden Instanz gemessen.
PHP-FPM, threadsicheres PHP, langlebige Worker, aarch64 und musl wurden nicht
getestet. Lizenzfragen und Ladebeschränkungen wie :literal:`noexec`-Mounts und
SELinux wurden nicht untersucht; siehe :ref:`native-code-open-points`. Es wurde
kein HTTP-Client und kein Resolver gebaut und keine PHP-Erweiterung des
Policy-Kerns; die Studie zu Nutzdaten baute ihre Leser als eine solche. Die CI
prüft die PHP-Skripte der Untersuchung auf Syntax und Coding-Style und
durchsucht sie mit der statischen Analyse und der Secret-Suche des
Security-Workflows; sie führt sie nicht aus und baut die Prototypen nicht.

Die Studie zu Nutzdaten liegt in :file:`Build/Research/RustFfi/payload/`.
Ihre :file:`RESULTS.md` liest die Messreihen; die Berichte sind die Dateien
:file:`payload-*.json` in :file:`Build/Research/RustFfi/measurements/`, und
:file:`payload-summary.md` dort fasst sie zusammen. Die Messreihen liefen
zwischen 11:01 und 12:41 UTC am 2026-12-06 auf derselben Maschine mit
PHP 8.3.6; die Berichte halten keinen Commit dieses Repositorys fest. Die
CSV-Messreihen gegenüber einem Leser mit :literal:`preg_match_all()`
(:file:`csv-pcre-*.json`) und das erste Laden der Bibliothek in einem neuen
Prozess (:file:`ffi-first-load-payload.json`) wurden am 2026-12-08 auf
einer anderen Maschine gemessen, einem Xeon mit 2,10 GHz, während andere
Aufgaben darauf liefen; genutzt werden nur Verhältnisse innerhalb dieser
Messreihen. Die
Eingaben sind erzeugt, außer den Label-Dateien von TYPO3 Core bei Commit
:literal:`9da8f0d`, und der Extension-Index ist synthetisch. Transferzeiten
sind aus Bytezahlen berechnet, und die Datenbank ist SQLite im selben
Prozess, kein Datenbankserver. Die Erhebung las Code bei den Commits, die sie
nennt, und führte keinen davon aus. Die Werte von TextDB sind die eigenen
dieses Repositorys und wurden nicht wiederholt.

.. _adr-0020-reassessment-trigger:

Anlass für Neubewertung
=======================

Eine echte Offline-Arbeitslast oberhalb der genannten Schwellen, ein Profil
nach den PHP-Optimierungen, das eine CPU-gebundene Stufe des Kerns mit
mindestens 20 % der CPU-Zeit geschützter Requests zeigt, wie eine echte
Installation sie sendet, eine Änderung der FFI-Standardwerte von PHP, ein
Verteilungskanal für TYPO3-Extensions, der Plattform-Binärdateien trägt, oder
Messungen von Arbeit an Nutzdaten mit echten Dokumenten, einem echten
Netzwerk oder einem Datenbankserver, die der genannten Reihenfolge
widersprechen, verlangt eine neue Bewertung anhand der Kriterien dieses ADR.
