.. _adr-0018:

=============================================================
ADR-0018: Höchstens ein natives cURL-Handle je Transfer-Lease
=============================================================

:Status: Angenommen
:Datum: 2026-10-10
:Bezug: Ergänzt ADR-0003, ADR-0007 und ADR-0010.

.. _adr-0018-context:

Kontext
=======

Eine neue native Verbindung darf die abschließende Policyprüfung nicht
umgehen. Ein SDK kann beim Abschluss eines fehlgeschlagenen Transfers intern
eine Wiederholung anfordern; auch Callbacks bei der Vorbereitung des Bodys
können erneut ein Handle anfordern. Private Retry-Zähler des SDK sind keine
verlässliche Grenze für diese Versuche.

Die Transfer-Lease aus :ref:`adr-0010` braucht deshalb eine eigene Sperre, die
unmittelbar vor der Erzeugung des nativen Handles nur einen Versuch zulässt.
Die Entscheidung betrifft den kontrollierten Transport aus :ref:`adr-0003` und
:ref:`adr-0007`; andere cURL-Aufrufe im PHP-Prozess schränkt sie nicht ein.

Um die Reihenfolge von Boundary und Terminal zu prüfen, braucht der Guard
zusätzlich eine Liste der installierten Middlewares. Das SDK stellt sie derzeit
nur über die private Eigenschaft :literal:`HandlerStack.stack` bereit. An
dieser Abhängigkeit vom SDK ändert die einmal verwendbare Factory nichts.

.. _adr-0018-decision:

Entscheidung
============

:literal:`SingleUseCurlFactory` implementiert das öffentliche
:literal:`CurlFactoryInterface` und dekoriert :literal:`CurlFactory(0)`. Noch
vor der ersten Delegation markiert sie sich als verbraucht. Jeder zweite Aufruf
von :literal:`create()` auf derselben Instanz scheitert mit
:literal:`transport_unsupported`, bevor die delegierte Factory ein weiteres
Handle erzeugt. Das gilt auch, wenn die Vorbereitung des Bodys fehlschlägt oder
erneut aufgerufen wird. :literal:`release()` delegiert das Freigeben, setzt die
verbrauchte Instanz aber nicht zurück.

:literal:`TransferLease` erzeugt für jeden Versuch eine neue, einmal
verwendbare Factory und einen eigenen :literal:`CurlMultiHandler`. Unabhängige
Leases übernehmen weder Verbindungen noch DNS-Zustand voneinander. Eine frische
Verbindung, das Verbot der Wiederverwendung und der abgeschaltete native
DNS-Cache ergänzen das Pinning. Nach der DNS-Auflösung und der Vorbereitung des
Bodys prüft der Guard erneut, ob die Policy noch gilt, bevor die Übertragung
beginnt.

:literal:`RuntimeSupport` prüft vor dem geschützten Transfer die tatsächlich
verwendeten SDK-Versionen und die öffentlichen Verträge von Factory und
Handler. Die Sperre liest oder verändert keine privaten Retry-Zähler des SDK.
Wiederholt der Aufrufer eine Anfrage tatsächlich, sind dafür eine neue
Policyprüfung und eine neue Lease nötig; nach einem Policyfehler gibt es keinen
automatischen Retry.

Guzzle wiederholt manche gescheiterten Anfragen selbst, zum Beispiel wenn ein
Server seine Antwort innerhalb der Header abbricht. Die Sperre würde den zweiten
Versuch ablehnen und den Fehler des Servers verdecken. Die Lease setzt deshalb
die private Option :literal:`_curl_retries`, in der Guzzle seine Versuche zählt;
Guzzle gibt dann auf und meldet diesen Fehler. Guzzle schreibt dabei von drei
Versuchen und nennt den Body der Anfrage als Ursache; die Lease setzt an die
Stelle dieses Textes die wirkliche Ursache. Die Sperre hängt nicht von dieser
Option ab: Ignoriert eine Version von Guzzle sie, wird das zweite Handle wie
beschrieben abgelehnt.

:literal:`RuntimeSupport::assertTransportContracts()` prüft zusätzlich die
Form der privaten Middleware-Liste :literal:`HandlerStack.stack` mit einem
einzelnen bekannten Eintrag. :literal:`GuardedClientFactory` liest die geprüfte
Liste über Reflection und kontrolliert damit, dass Boundary und Terminal an der
richtigen Stelle und nur einmal eingetragen sind. Wird die Liste später
geändert oder hat sie eine unbekannte Form, lehnt der Guard die Anfrage vor dem
geschützten Transfer ab. Diese Abhängigkeit vom SDK bleibt ausdrücklich Teil
der Kompatibilitätsprüfung.

Public Fetch hängt von einem weiteren Internum von Guzzle ab, und nur Public
Fetch. Seine Grenzen gelten für die Header-Zeilen einer Antwort, auch für die
nach dem Body und für die, die Guzzle in seiner Response auslässt. Nur die
Funktion, die Guzzle an libcurl übergibt, sieht sie alle.
:literal:`SingleUseCurlFactory` lässt sie sich deshalb von der privaten Methode
:literal:`CurlFactory::createHeaderFn()` geben und stellt ihr die Grenzen voran.
Fehlt einer Guzzle-Version diese Methode, wird Public Fetch mit
:literal:`transport_unsupported` abgelehnt; alle anderen Anfragen funktionieren
weiter. In den Modi :literal:`observe` und :literal:`disabled`, in denen Guzzle
die Anfrage ohne Lease sendet, setzt auch Public Fetch
:literal:`_curl_retries`: Guzzle wiederholt eine Anfrage dann nicht von sich aus
mit der ganzen Zeit.

.. _adr-0018-alternatives:

Verworfene Alternativen
=======================

* **Allein auf den privaten Retry-Zähler des SDK setzen:** hängt von internen
  SDK-Details ab.
* **Nur Middleware vor dem ersten Send:** begrenzt versteckte weitere
  Handle-Erzeugungen innerhalb desselben terminalen Versuchs nicht.
* **Factory nach dem Freigeben oder nach fehlgeschlagener Vorbereitung
  zurücksetzen:** öffnet die verbrauchte Lease für einen weiteren nativen
  Versuch.
* **Mehrere Versuche mit demselben Pool oder derselben Lease erlauben:**
  überträgt eine frühere Prüfung auf einen neuen Verbindungsversuch.

.. _adr-0018-consequences:

Konsequenzen
============

Eine Lease kann die delegierte Factory höchstens einmal zum Erzeugen eines
Handles aufrufen. Das begrenzt die Zahl der Versuche, sagt aber nichts über die
Zahl der Netzwerkpakete oder darüber, wie viele der gepinnten Adressen cURL
innerhalb eines Handles ausprobiert. Fehler in Callbacks und bei Retries des
SDK bleiben kontrollierte Fehler. Für Aufräumen und Abbruch ist weiterhin die
Lease zuständig; unabhängige Transfers haben eigene Ressourcen und verwenden
keine Verbindungen wieder.

Kompatible SDK-Patches innerhalb der unterstützten semantischen
Versionsbereiche brauchen nicht allein wegen ihrer Versionsnummer ein neues
Extension-Release. Eine geänderte öffentliche Schnittstelle oder eine nicht
unterstützte Hauptversion wird vor dem geschützten Transfer abgelehnt und muss
neu geprüft werden. Dasselbe gilt, wenn sich die Form der privaten
Middleware-Liste ändert: Eine kompatible öffentliche Factory allein belegt
nicht, dass die gesamte SDK-Integration kompatibel ist.

.. _adr-0018-verification:

Quellen und Nachweis
====================

Die Umsetzung steht in
:file:`Classes/HttpGuard/Transport/SingleUseCurlFactory.php`,
:file:`Classes/HttpGuard/Transport/TransferLease.php` und
:file:`Classes/HttpGuard/Transport/RuntimeSupport.php`. Die private
Middleware-Liste prüft zusätzlich
:file:`Classes/HttpGuard/Client/GuardedClientFactory.php`.

:file:`Tests/HttpGuard/Unit/Transport/SingleUseCurlFactoryTest.php` prüft
Erzeugen und Freigeben, fehlgeschlagene Vorbereitung und Wiedereintritt. Der
Vergleich mit Guzzles echtem öffentlichem :literal:`CurlFactory::finish()`-Pfad
zeigt dort, dass ohne Sperre ein zweites Handle entsteht und mit Sperre
abgelehnt wird. Dieser Test erzeugt Handles, führt aber keinen Handler-Tick und
kein Netzwerk-I/O aus.
:file:`Tests/HttpGuard/Unit/Transport/TransferLeaseLifecycleContractTest.php`
prüft Optionen und Aufräumen der Lease; getrennte Kontakt- und Retry-Tests
stehen in :file:`Tests/HttpGuard/Integration/ProductionTransportTest.php`.
:file:`Tests/HttpGuard/Unit/Transport/RuntimeSupportTest.php` prüft die
Ablehnung inkompatibler öffentlicher APIs und abweichender Formen der privaten
Middleware-Liste. Früher ausgeführte native Messungen und Kontaktnachweise
stehen unter :ref:`verification-report`; für diesen ADR wurde nur der Quellcode
gelesen, kein Test neu ausgeführt.

.. _adr-0018-reassessment-trigger:

Anlass für Neubewertung
=======================

Änderungen an den Verträgen von Factory oder Handler oder an der Form der
privaten Middleware-Liste, alternative Retry-Wege, Verbindungspooling oder neue
Transportschnittstellen erfordern erneute Prüfungen der Einmaligkeit, des
Lebenszyklus und der tatsächlichen Kontakte. Dass Composer eine Auflösung
findet, belegt diese Kompatibilität nicht.
