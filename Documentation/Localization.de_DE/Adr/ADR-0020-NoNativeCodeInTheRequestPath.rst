.. _adr-0020:

=======================================================
ADR-0020: Der Anfragepfad bleibt PHP, ohne nativen Code
=======================================================

:Status: Angenommen
:Datum: 2026-12-23
:Bezug: Betrifft ADR-0009, ADR-0015 und ADR-0017; ändert keinen davon.

.. _adr-0020-context:

Kontext
=======

Zu klären war, ob HTTP Guard rechenintensive Arbeit in Rust ausführen und aus
PHP über FFI oder auf einem anderen nativen Weg aufrufen soll. Der Kern parst
Ziele, klassifiziert Adressen und dekodiert DNS-Antworten in PHP; siehe
:ref:`adr-0009` und :ref:`adr-0017`. Der Transport ist die cURL-Extension von
PHP. Die Extension ist ein Paket aus PHP-Quelltext ohne Build-Schritt; siehe
:ref:`adr-0015`.

Ein Prototyp wurde gebaut und am 6. Dezember 2026 auf einer gemeinsam genutzten
virtuellen Maschine mit PHP 8.3.6 gemessen. Die Werte sind explorativ. Den
Ausschlag geben:

* Eine geschützte Anfrage über Loopback dauerte 656 bis 715 µs. Davon entfielen
  20,5 bis 24,2 µs auf die Policyprüfung, darin etwa 3 µs auf die
  Klassifikation der IPv4-Adresse.
* Bei gleichen Ergebnissen klassifizierte, dekodierte und gruppierte der
  Prototyp 3,3- bis 8,3-mal so schnell wie PHP. Bei einem Host mit einer
  Adresse spart die native Klassifikation weniger als 1 % der CPU-Zeit einer
  geschützten Anfrage. Bei einem Host mit 64 Adressen, dem Höchstwert einer
  Auflösung, liegt die Schätzung ohne DNS je nach Adressen bei 19,5 bis 26,7 %.
  Löst DNS den Host auf, liegt sie bei 15,8 bis 16,3 %, zusammen mit nativer
  Dekodierung bei 21,6 bis 22,4 %; gemessen mit IPv6-Adressen einer Form, ohne
  Cache und mit einer zweiten Abfrage über TCP.
* Mit den Vorgaben von PHP funktioniert FFI in Webaufrufen nur aus
  vorgeladenem Code. Wird es allgemein eingeschaltet, erhält jedes PHP-Skript
  des Servers Zugriff auf C-Funktionen.
* Nativer Code braucht ein Binary je CPU-Architektur und C-Bibliothek, eine
  PHP-Extension zusätzlich eines je PHP-Minor-Version und
  Thread-Safety-Modus.

.. _adr-0020-decision:

Entscheidung
============

#. Der Anfragepfad bleibt PHP: Policyprüfung, DNS-Dekodierung und Steuerung
   des Transfers. Der Transport bleibt die cURL-Extension von PHP.
#. Die Extension enthält keinen nativen Code, lädt keinen und verlangt nie
   :literal:`ffi.enable=true`.
#. Leistungsverbesserungen am Anfragepfad finden in PHP statt.

.. _adr-0020-alternatives:

Verworfene Alternativen
=======================

* **Rust über FFI im Anfragepfad:** spart bei gewöhnlichen Hosts fast nichts,
  braucht Preloading oder eine weiter gefasste FFI-Freigabe auf dem Server und
  fügt eine zweite Implementierung sicherheitskritischen Parsens hinzu.
* **Eine in Rust geschriebene PHP-Extension:** vermeidet die Grenzen von FFI,
  braucht aber ein Binary für jede Kombination aus PHP-Version,
  Thread-Safety-Modus, Architektur und C-Bibliothek, ohne einen Gewinn, der das
  rechtfertigt.
* **Ein HTTP-Client in Rust:** Die Protokollarbeit von cURL ist bereits nativ.
  Eine zweite Implementierung von HTTP und TLS müsste die Prüfung des
  Transports erneut durchlaufen.
* **Nativer Code zum Erzeugen von Anfrage-Bodys oder zum Lesen von Antworten:**
  kein Teil dieser Extension. Die Encoder von PHP sind C-Code, und Reader über
  FFI verlieren den größten Teil ihres Gewinns, wenn PHP das Ergebnis als
  Arrays braucht.

.. _adr-0020-consequences:

Konsequenzen
============

Die Extension bleibt aus dem Quelltext installierbar, ohne Compiler, Binary,
Änderung an der :file:`php.ini` oder Neustart. Der gemessene Aufwand des Guards
bleibt bestehen, bis er in PHP verringert wird. Der Prototyp wird nicht
gepflegt.

.. _adr-0020-verification:

Quellen und Nachweis
====================

Prototyp, Messberichte, Methode und Auswertung liegen auf dem Branch
`research/rust-ffi-2026-12
<https://github.com/lufox-digital/typo3_http_guard/tree/research/rust-ffi-2026-12>`_,
im Stand von Commit `f64bd50
<https://github.com/lufox-digital/typo3_http_guard/blob/f64bd5055b36d9830d610014f985b862e4e6d1b5/Documentation/Localization.de_DE/Development/NativeCode.rst>`_.
Sie sind kein Teil der Extension, und deren CI baut sie nicht und führt sie
nicht aus. PHP-FPM, threadsicheres PHP, aarch64 und musl wurden nicht
gemessen, und keine echte Anfrage wurde daraufhin untersucht, in wie viele
Adressen sein Host auflöst.

.. _adr-0020-reassessment-trigger:

Anlass für Neubewertung
=======================

Die Entscheidung wird in einem dieser Fälle mit einem neuen ADR wieder
geöffnet:

* **Anfragepfad:** Ein Profil geschützter Anfragen, wie eine echte
  Installation sie sendet, aufgenommen nach der Arbeit in PHP, zeigt eine
  CPU-gebundene Stufe des Kerns, auf die mindestens 20 % der CPU-Zeit dieser
  Anfragen entfallen. Nativer Code muss dann die CPU-Zeit dieser ganzen
  Anfragen um mindestens 20 % senken, Ende zu Ende gemessen und auf einer
  zweiten Maschine bestätigt. Seine Form ist eine PHP-Extension, nicht FFI.
* **Offline-Arbeit auf der Kommandozeile:** Eine echte Aufgabe dauert in der
  besten PHP-Implementierung, gebaut und gemessen, länger als zehn Sekunden,
  und ein eigenständiges natives Programm ist Ende zu Ende mindestens fünfmal
  so schnell, Dekodierung und Umwandlung eingeschlossen.

Diese Schwellen sind Festlegungen und folgen nicht aus den Messungen. In beiden
Fällen ist der native Teil optional, stimmt auf jeder unterstützten Plattform
in einem Differenzialtest mit dem PHP-Kern überein, besteht
abdeckungsgesteuertes Fuzzing, kommt als reproduzierbar gebautes, signiertes
Binary mit benannten Verantwortlichen und fällt nie still auf eine schwächere
Prüfung zurück.
