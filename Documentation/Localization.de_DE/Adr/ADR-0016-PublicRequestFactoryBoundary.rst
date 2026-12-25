.. _adr-0016:

=======================================================
ADR-0016: Die öffentliche RequestFactory als URI-Grenze
=======================================================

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
vor jedem Aufruf überprüft, auch im Modus :literal:`disabled`; ein Konflikt
wird weder überschrieben noch still akzeptiert. Core-Factory und PSR-Factory
müssen dieselbe erwartete Instanz liefern.

:literal:`RequestFactoryCompatibility` prüft die unterstützte Version,
Vererbbarkeit, Sichtbarkeit und Rückgabetyp, Namen, Typen und Vorgabewerte der
Parameter sowie den Konstruktor, bevor die Ersatzklasse geladen wird. Die Form
mit :literal:`readonly` muss zum Core-Zweig passen. Die öffentliche
Aufrufsignatur bleibt erhalten.

:literal:`RawRequestGuardTrait` prüft die rohe URI im Modus :literal:`enforce`
vor der PSR-7-Verarbeitung. Der Modus :literal:`observe` meldet eine
Ablehnung, delegiert aber weiterhin; im Modus :literal:`disabled` entfällt die
Policyprüfung der rohen URI. Im Modus :literal:`enforce` müssen außerdem die
beiden Handler des Guards an ihrem Platz sein, als erster und letzter in
:literal:`HTTP.handler`. Dieses Array ist global, und eine Extension kann es
nach dem Start von TYPO3 ersetzen. Jeder Handler fragt bei jeder Anfrage die
Registry, die ihn registriert hat. Die Factory vergleicht deshalb keine
Instanzen: Ein zweiter Container desselben Prozesses, wie ihn der Core zum
Aktivieren einer Extension verwendet, sendet über die Handler des ersten.
Anschließend delegiert die Ersatzklasse an die ursprüngliche Core-Factory und
gibt Methode, Optionen und Kontext unverändert weiter. Die Reihenfolge der
Middlewares, die Core-Kontextregeln und der kontrollierte terminale Transport
aus :ref:`adr-0003` bleiben zusätzliche Grenzen.

.. _adr-0016-alternatives:

Verworfene Alternativen
=======================

* **Nur PSR-7-Middleware:** kann zuvor verlorene Rohinformationen nicht prüfen.
* **Interne GuzzleClientFactory ersetzen:** bindet die Extension unnötig
  an eine interne Core-API und ersetzt mehr als die benötigte URI-Grenze.
* **Eine Ersatzklasse für beide Core-Zweige:** ignoriert unterschiedliche
  Vererbungsregeln bei :literal:`readonly`.
* **Nur Versionsnummer oder jede fremde Registrierung akzeptieren:** belegt
  weder die tatsächliche ABI noch die aktive Factory-Identität.

.. _adr-0016-consequences:

Konsequenzen
============

Die registrierte Core-Factory prüft die URI damit früher, ohne dass ein zweiter
HTTP-Stack nötig ist. Eine inkompatible ABI oder eine widersprüchliche
Registrierung führt zu einem kontrollierten Fehler. Projekte, die die Factory
selbst ersetzen, brauchen eine ausdrückliche Integration. Frühe
Bootstrap-Aufrufe, unabhängige Clients und direkte Sockets erfasst diese Grenze
nicht.
Bei bereits erzeugten PSR-18-Requests bleibt die Verantwortung für die rohe
URI beim Aufrufer, siehe :ref:`api-raw-uri` und :ref:`security-coverage`.

.. _adr-0016-verification:

Quellen und Nachweis
====================

Die aktuelle Umsetzung steht unter :file:`Classes/Http/` in
:file:`RequestFactoryCompatibility.php`, :file:`RawRequestFactoryRegistration.php`,
:file:`RawRequestGuardTrait.php` und den beiden Ersatzklassen; die
Service-Konfiguration steht in :file:`Configuration/Services.yaml` und
:file:`ext_localconf.php`.

:file:`Tests/Unit/RequestFactoryCompatibilityTest.php`,
:file:`Tests/Unit/RequestFactoryAbiContractTest.php`,
:file:`Tests/Unit/RawRequestFactoryModeTest.php` und
:file:`Tests/Unit/CoreConfigurationShapeTest.php` prüfen Kompatibilität, Modi
und Konfiguration. Der Test mit echtem Core-Bootstrap in
:file:`Tests/Functional/production-bootstrap.php` prüft, ob die erwartete
Factory-Instanz aktiv ist und ob unzulässige rohe URIs abgelehnt werden; die
Kontakte zählt er getrennt. Früher ausgeführte Ergebnisse stehen unter
:ref:`verification-report`. Für diesen ADR wurde nur der aktuelle Quellcode
gelesen, kein Test neu ausgeführt und keine neue native Mutationsmessung
erstellt.

.. _adr-0016-reassessment-trigger:

Anlass für Neubewertung
=======================

Ändern sich die öffentliche Core-Signatur, die Vererbung, die
Objektregistrierung oder der PSR-Alias, sind ABI und Bootstrap erneut zu
prüfen. Eine erweiterte Schutzzusage braucht Nachweise für jeden zusätzlichen
Pfad.
