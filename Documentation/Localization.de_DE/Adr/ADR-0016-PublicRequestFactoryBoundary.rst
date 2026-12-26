.. _adr-0016:

========================================================
ADR-0016: Die öffentliche RequestFactory als URI-Grenze
========================================================

:Status: Angenommen
:Datum: 2026-10-10
:Bezug: Ergänzt ADR-0003; dessen Middleware- und Transportgrenzen bleiben.

.. _adr-0016-context:

Kontext
=======

Ein PSR-7-URI-Objekt kann Informationen aus der ursprünglichen Zeichenfolge
bereits verloren haben. Eine Prüfung erst in der Middleware kann solche
Eingaben nicht rückwirkend unterscheiden. Der registrierte TYPO3-Pfad muss
deshalb die rohe URI vor der Core-Verarbeitung prüfen. Die öffentliche
:literal:`TYPO3\CMS\Core\Http\RequestFactory` ist dafür der Einstieg;
die interne :literal:`GuzzleClientFactory` wird nicht ersetzt.

Core 13 und Core 14 unterscheiden sich bei :literal:`readonly`. Eine
Versionsnummer allein belegt keine passende Elternklasse. Auch eine fremde
Objektregistrierung oder unterschiedliche Factory-Instanzen würden die
nachgewiesene Grenze verändern.

.. _adr-0016-decision:

Entscheidung
============

:file:`ext_localconf.php` registriert die zur tatsächlichen Core-Form passende
:literal:`GuardedRequestFactory13` oder :literal:`GuardedRequestFactory14`,
sofern noch keine fremde Registrierung vorliegt. Die Registrierung wird
vor jedem Aufruf überprüft, auch in Disabled; ein Konflikt wird nicht
überschrieben oder still akzeptiert. Die Core-Factory muss die erwartete
Instanz liefern, ebenso der PSR-17-Alias
:php:`Psr\Http\Message\RequestFactoryInterface`, solange er zu einer Factory des
Core gehört. Ein anderes Paket darf diesen Alias mit einer eigenen Factory
übernehmen: Sie erzeugt nur Anfrage-Objekte und sendet nichts.

Solange TYPO3 die Dateien :file:`ext_localconf.php` lädt, kann die Registrierung
für eine Extension noch fehlen, die TYPO3 vor HTTP Guard lädt. Die Modi
:literal:`observe` und :literal:`disabled` senden deren Anfrage wie jede andere
Anfrage vor der Registrierung des Guards, und der Modus :literal:`observe`
meldet sie; der Modus :literal:`enforce` lehnt sie ab. Eine Factory, die eine
solche Extension mit einem Argument erzeugt, ist die Klasse des Core und sendet
in jedem Modus; siehe :ref:`security-coverage`. Ist der Guard registriert,
lehnen seine Handler eine Anfrage ohne die Registrierung in jedem Modus ab.
Führt auch kein Weg mehr durch diese Handler, lehnt der Modus :literal:`enforce`
die Anfrage ab, :literal:`observe` sendet sie und meldet :literal:`would_deny`,
und :literal:`disabled` sendet sie.

:literal:`RequestFactoryCompatibility` prüft unterstützte Version,
Sichtbarkeit, Vererbbarkeit, Rückgabetyp, Parameter und Konstruktor vor dem
Laden der Ersatzklasse. Die Form mit :literal:`readonly` muss zum Core-Zweig
passen. Die öffentliche Aufrufsignatur bleibt erhalten.

:literal:`RawRequestGuardTrait` prüft die rohe URI in Enforce vor der
PSR-7-Verarbeitung. Observe meldet eine Ablehnung, delegiert aber weiterhin;
Disabled überspringt die rohe Policyprüfung. In Enforce müssen außerdem die
beiden Handler des Guards an ihrem Platz sein, als erster und letzter in
:literal:`HTTP.handler`. Dieses Array ist global, und eine Extension kann es
nach dem Boot ersetzen. Jeder Handler fragt bei jedem Request die Registry,
die ihn registriert hat; die Factory vergleicht deshalb keine Instanzen: Ein
zweiter Container desselben Prozesses, wie ihn Core zum Aktivieren einer
Extension nutzt, sendet über die Handler des ersten. Anschließend delegiert
die Ersatzklasse an die ursprüngliche Core-Factory. Die Middlewareordnung,
Core-Kontextregeln und der kontrollierte terminale Transport aus
:ref:`adr-0003` bleiben zusätzliche Grenzen.

.. _adr-0016-callers:

Ergänzung: Code, der die Factory bereits verwendet
==================================================

Ergänzt am 2026-12-24. Der TYPO3 Core und Extensions verwenden die Factory auf
Arten, die mit der ersten Fassung dieser Grenze nicht mehr funktionierten. Die
folgenden Entscheidungen erhalten diese Aufrufe, ohne einen Weg um die Policy
herum zu öffnen.

* **Eine Ablehnung ist eine fehlgeschlagene Übertragung.**
  :php:`PolicyException` erweitert die :php:`TransferException` von Guzzle. Der
  Core fängt sie dort, wo ein Server nicht erreichbar sein kann: bei einer
  Fehlerseite, einem Bericht oder einem Sprachpaket, das sich nicht laden
  lässt. Sie ist keine :php:`ConnectException`, weil Retry-Middleware diese
  wiederholt, und sie enthält keine Kopie der abgelehnten Anfrage. Die
  Exception nur in der Request-Factory umzuwandeln, wurde verworfen: Der
  Fehlerseiten-Handler des Core erzeugt einen Client und sendet damit, ohne
  :php:`request()` aufzurufen.
* **Eine Factory, die Code mit** :php:`GeneralUtility::makeInstance()`
  **erzeugt, ist geschützt.** Der Konstruktor der Ersatzklasse nimmt das eine
  Argument der Core-Klasse an und bezieht den Guard aus dem Service des
  Containers. Eine Client-Factory, deren Klasse der Container nicht verwendet,
  lehnt der Modus :literal:`enforce` ab, denn nichts belegt, ob ihre Clients die
  Handler des Guards enthalten. TYPO3 ersetzt eine Klasse nur in dieser Methode:
  Eine Factory aus :php:`new RequestFactory()` oder einer eigenen Unterklasse
  bleibt die Klasse des Core, die nur die registrierten Handler schützen.
* **Ein zweiter Container im selben Prozess verwendet die registrierten
  Handler.** In TYPO3 13.4 und in 14.3 vor 14.3.8 bootet das Kommando
  :literal:`language:update` TYPO3 ein zweites Mal mit einem eigenen Container,
  wenn der Scheduler es ausführt. Der Guard erkennt die Handler, die dieser
  Prozess für dieselbe Policy registriert hat. Handler anderer Herkunft, einen
  fehlenden oder ersetzten Handler und eine geänderte Policy lehnt er weiterhin
  ab.
* **Ein Fragment gehört nicht zum Ziel.** RFC 9110, Abschnitt 7.1, schließt es
  aus, und kein Client sendet es. Der Guard entfernt alles ab dem ersten
  Rautezeichen, bevor er ein Ziel prüft, und fragt genau das an, was er geprüft
  hat. Der Parser selbst und sein Korpus sind unverändert und lehnen ein
  Rautezeichen weiterhin ab. So kann eine Anwendung nicht versehentlich eine
  Zeichenkette prüfen und eine andere anfragen.

.. _adr-0016-alternatives:

Verworfene Alternativen
=======================

* **Nur PSR-7-Middleware:** kann zuvor verlorene Rohinformationen nicht prüfen.
* **Interne GuzzleClientFactory ersetzen:** bindet die Erweiterung unnötig
  an eine interne Core-API und ersetzt mehr als die benötigte URI-Grenze.
* **Eine Ersatzklasse für beide Core-Zweige:** ignoriert unterschiedliche
  Vererbungsregeln bei :literal:`readonly`.
* **Nur Versionsnummer oder jede fremde Registrierung akzeptieren:** belegt
  weder die tatsächliche ABI noch die aktive Factory-Identität.

.. _adr-0016-consequences:

Konsequenzen
============

Die registrierte Core-Factory erhält eine frühere Validierungsgrenze ohne
einen zweiten HTTP-Stack. Inkompatible ABI oder widersprüchliche Registrierung
führen zum kontrollierten Fehler. Projekte mit eigener Factory-Ersetzung
brauchen eine ausdrückliche Integration; unabhängige Clients, auch solche, die
Code während des Boots erzeugt, und direkte Sockets bleiben außerhalb dieser
Grenze.
Bei bereits erzeugten PSR-18-Requests bleibt die Verantwortung für die rohe
URI beim Aufrufer, siehe :ref:`api-raw-uri` und :ref:`security-coverage`.

.. _adr-0016-verification:

Quellen und Nachweis
====================

Die aktuelle Umsetzung steht unter :file:`Classes/Http/` in
:file:`RequestFactoryCompatibility.php`, :file:`RawRequestFactoryRegistration.php`,
:file:`RawRequestGuardTrait.php` und den beiden Ersatzklassen; die Verdrahtung
steht in :file:`Configuration/Services.yaml` und :file:`ext_localconf.php`.

:file:`Tests/Unit/RequestFactoryCompatibilityTest.php`,
:file:`Tests/Unit/RequestFactoryAbiContractTest.php` und
:file:`Tests/Unit/RawRequestFactoryModeTest.php` prüfen ABI, Registrierung und
Modusgrenzen. Die echten Core-/Bootstrap-Nachweise stehen getrennt unter
:ref:`verification-report` und :file:`Tests/Functional/production-bootstrap.php`.
Dieser ADR dokumentiert die heute geprüften Quellen; seine Erstellung ist
kein neuer Lauf dieser Tests und keine neue Native-Messung.

.. _adr-0016-reassessment-trigger:

Anlass für Neubewertung
=======================

Eine Änderung der öffentlichen Core-Signatur, Vererbung, Registrierung oder
PSR-Aliasverdrahtung verlangt erneute ABI- und Bootstrap-Prüfung. Eine
erweiterte Abdeckungszusage braucht Nachweise für den zusätzlichen Pfad.
