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
Grenzen fest. Die Spannen unten sind die dreier aufeinanderfolgender Läufe;
ein späterer Lauf unter anderer Last lag außerhalb mehrerer davon. In Kürze:

* Der Prototyp lieferte für 171.701 deterministische Eingaben dasselbe wie der
  PHP-Kern. Bei gleichem Ergebnis klassifizierte, dekodierte und gruppierte er
  3- bis 14-mal so schnell. Der Aufbau der Regeltabellen gewann nur 1,1×.
* Ein geschützter Request über Loopback dauerte 656–715 µs. Seine
  Policyprüfung dauerte 20,5–24,2 µs, die Klassifikation seiner Adresse etwa
  3 µs. Die cURL-Erweiterung von PHP brauchte bei direktem Aufruf 45,1–58,6 µs
  für denselben Request. Der Rest vergeht im PHP-Prozess rund um den Transfer.
  Der spätere Lauf ergab 512 µs für den geschützten Request und 78,5 µs für
  den direkten Aufruf.
* Der Klassifikator baut seine Tabellen in 401–434 µs auf. Die
  Service-Verdrahtung erzeugt ihn beim Start von TYPO3. Ein bloßes
  :literal:`require` der Tabellen als vorkompilierte PHP-Datei dauerte mit
  Opcode-Cache 53–95 ns, in zwei Einzelläufen.
* Mit dem PHP-Standardwert :literal:`ffi.enable=preload` lehnte die Web-SAPI
  FFI ab. FFI funktioniert aus vorgeladenem Code nach einer Änderung an
  :file:`php.ini` und einem Neustart. Request-Code darf danach C-Funktionen
  aufrufen, aber keine C-Daten anlegen; der ganze Adapter muss also vorgeladen
  werden. :literal:`FFI::load()` schlug fehl, wo der Server als root startete
  und als anderer Benutzer vorlud; :literal:`ffi.preload` funktionierte dort.
  Der andere Weg ist :literal:`ffi.enable=true`, was jedem PHP-Skript des
  Servers direkten Zugriff auf die C-Bibliothek gibt.
* Nativer Code braucht eine Binärdatei je CPU-Architektur und C-Bibliothek.
  Der Release-Nachweis deckt Quellarchive ab.

.. _adr-0020-decision:

Entscheidung
============

Dieser Datensatz schlägt Folgendes vor. Außer dem Forschungsmaterial ist
nichts davon umgesetzt.

#. Die installierbare Extension enthält keinen nativen Code und lädt keinen.
   Policyprüfung, DNS-Dekodierung und Transfersteuerung bleiben PHP. Der
   Transport bleibt die cURL-Erweiterung von PHP.
#. Performance-Arbeit am Request-Pfad geschieht zuerst in PHP: einen
   geschützten Request profilieren, den Klassifikator erst bei Bedarf erzeugen
   oder seine Tabellen vorkompiliert laden, eine unveränderte Konfiguration
   nicht erneut validieren und prüfen, was sich je Request wiederholt.
#. Nativer Code darf nur für Offline-Massenverarbeitung auf der Kommandozeile
   vorgeschlagen werden, und nur wenn jedes Kriterium in
   :ref:`native-code-plan` erfüllt ist. Das Mittel ist ein optionales,
   eigenständiges Programm, das PHP als Prozess startet und das außerhalb des
   Pakets der Extension verteilt wird. Unter den Kriterien: Die
   PHP-Implementierung braucht für eine realistische Eingabe mehr als zehn
   Sekunden, und die native ist Ende zu Ende mindestens fünfmal so schnell.
   Die hier gemessene Gruppierung erreichte 3,6–4,1× und würde das nicht
   erfüllen.
#. Nativer Code im Request-Pfad braucht einen neuen Entscheidungsdatensatz. Er
   verlangt ein nach den PHP-Optimierungen erstelltes Profil, das eine
   CPU-gebundene Stufe des Kerns mit mindestens 20 % eines geschützten
   Requests zeigt, eine gemessene Senkung der CPU-Zeit dieses Requests um
   mindestens 20 % und eine PHP-Erweiterung statt FFI als Mittel.
#. Die Schwellen in den beiden vorstehenden Punkten sind Festlegungen. Sie
   sagen, wie viel Gewinn die Kosten einer Binärdatei rechtfertigt, und sind
   nicht aus den Messungen abgeleitet.
#. Jede native Komponente ist Opt-in. Der PHP-Kern bleibt die Referenz und die
   einzige Implementierung, die Policy-Entscheidungen trifft. Eine fehlende,
   inkompatible oder fehlschlagende Komponente macht ihre Funktion nicht
   verfügbar. Nichts fällt stillschweigend auf eine schwächere Prüfung zurück.
   Die Extension verlangt nie :literal:`ffi.enable=true`.
#. Jede native Komponente wird auf jeder unterstützten Plattform durch einen
   Differenzialtest mit der PHP-Referenz verglichen, wird gefuzzt, wird mit
   festgelegter Toolchain reproduzierbar gebaut und trägt je Binärdatei eine
   Signatur und Provenance.
#. Der Prototyp bleibt als Beleg unter :file:`Build/Research/RustFfi/`. Kein
   Paket enthält ihn. Die CI prüft seine PHP-Skripte auf Syntax und
   Coding-Style; sie baut nichts davon und führt nichts davon aus.

.. _adr-0020-alternatives:

Verworfene Alternativen
=======================

* **Rust-Policy-Primitive über FFI im Request-Pfad:** würde geschätzt
  1,99–5,34 µs je Adresse sparen, in einem Request, der Hunderte Mikrosekunden
  dauert, läuft mit den PHP-Standardwerten nicht in Web-Requests und fügt eine
  zweite Implementierung sicherheitskritischen Parsings hinzu.
* **Rust-DNS-Codec oder -Resolver:** würde geschätzt 7,16–8,49 µs je
  gewöhnlicher Antwort sparen; der Resolver selbst wartet auf das Netzwerk.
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
* **Ein Hilfsprozess je Request:** Der Start eines Prozesses dauerte
  816–912 µs, in jedem Lauf mehr als ein geschützter Request.
* **WebAssembly:** PHP bringt keine Runtime dafür mit; zuerst müsste also eine
  native Runtime geladen werden.

.. _adr-0020-consequences:

Konsequenzen
============

Die Extension bleibt aus dem Quelltext installierbar, ohne Compiler,
Binärdatei, Änderung an :file:`php.ini` oder Neustart. Unterstützte
Plattformen und der Release-Nachweis bleiben unberührt.

Der gemessene Overhead des Guards bleibt vorerst bestehen. Die
PHP-Optimierungen sind Folgearbeit mit eigenen Änderungen und Messungen;
dieser Datensatz verspricht dafür keine Ergebnisse.

Der Prototyp zeigt, dass sich die Primitive des Kerns in Rust nachbilden
lassen, und zu welchem Preis. Er wird nicht als zweite Implementierung
gepflegt und kann entfernt werden, sobald dieser Vorschlag abgelehnt oder
ersetzt ist.

Die Annahme dieses Datensatzes schließt nativen Code nicht für immer aus. Sie
legt fest, was ein späterer Vorschlag zeigen muss.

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

Die Werte stammen aus drei aufeinanderfolgenden Läufen in einer Sitzung auf
einer geteilten virtuellen Maschine am 2026-12-06 mit PHP 8.3.6, glibc 2.39
und rustc 1.97.0, auf dem Branch :literal:`main` bei Commit
:literal:`417121d`. Ein späterer Lauf auf derselben Maschine ergab mehrere
Werte außerhalb ihrer Spannen. Die Berichte aller Läufe liegen in
:file:`Build/Research/RustFfi/measurements/`. Die Werte sind explorativ und
kein Qualifikationsnachweis. Die Zeiten wurden mit dem ersten Stand des
Prototyps gemessen. Eine automatisierte Prüfung fand, dass dessen Batch-Aufruf
den PHP-Prozess beenden konnte; der aktuelle Stand lehnt einen solchen Aufruf
ab und wurde erneut mit dem PHP-Kern verglichen, aber nicht gemessen. Der
Differenzialtest vergleicht deterministische Eingaben mit einer C-Bibliothek;
er ist kein Äquivalenzbeweis. Dass TYPO3 den Klassifikator beim Start erzeugt,
wurde aus der Service-Verdrahtung gelesen und nicht in einer laufenden Instanz
gemessen. PHP-FPM, threadsicheres PHP, langlebige Worker, aarch64 und musl
wurden nicht getestet. Lizenzfragen und Ladebeschränkungen wie
:literal:`noexec`-Mounts und SELinux wurden nicht untersucht; siehe
:ref:`native-code-open-points`. Es wurde kein HTTP-Client, kein Resolver und
keine PHP-Erweiterung gebaut. Die CI prüft die PHP-Skripte der Untersuchung
auf Syntax und Coding-Style; sie führt sie nicht aus und baut den Prototyp
nicht.

.. _adr-0020-reassessment-trigger:

Anlass für Neubewertung
=======================

Eine echte Offline-Arbeitslast oberhalb der genannten Schwellen, ein Profil
nach den PHP-Optimierungen, das eine CPU-gebundene Stufe des Kerns mit
mindestens 20 % eines geschützten Requests zeigt, eine Änderung der
FFI-Standardwerte von PHP oder ein Verteilungskanal für TYPO3-Extensions, der
Plattform-Binärdateien trägt, verlangt eine neue Bewertung anhand der
Kriterien dieses Datensatzes.
