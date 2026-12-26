.. _installation:

============
Installation
============

Nach Installation und Aktivierung schützt die Extension bestehende Aufrufe
über die registrierte :literal:`RequestFactory` von TYPO3 automatisch. Der
Standardmodus :literal:`enforce` sperrt private Adressen, Loopback,
Cloud-Metadatenziele und besondere Netze, auch bei URLs aus Benutzereingaben,
Importen oder externen Daten. Dafür sind weder Änderungen an der Anwendung
noch eine Endpoint-Konfiguration erforderlich.

.. _installation-composer:

Mit Composer
============

Die veröffentlichte 0.2-Reihe aus
`Packagist <https://packagist.org/packages/netresearch/nr-http-guard>`_
installieren:

.. code-block:: bash
    :caption: Installation im TYPO3-Projekt

    composer require netresearch/nr-http-guard:^0.2
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

:literal:`extension:setup` legt die Tabelle der :ref:`control-center` an und ist
auch nach jedem Update auszuführen. Composer registriert die Extension
automatisch. Nach dem Neuaufbau der
Caches gilt für gewöhnliche RequestFactory-Aufrufe der geschützte
Standardmodus. Version 0.2.0 ist eine Alpha-Version zur Evaluierung. Die
aufgelösten Dependencies sind vor dem Deployment mit
:ref:`installation-requirements` abzugleichen. Die Extension benötigt kein
zusätzliches :literal:`netresearch/http-guard`.

.. _installation-classic:

Klassisch ohne Composer
======================

:literal:`nr_http_guard` aus dem
`TYPO3 Extension Repository
<https://extensions.typo3.org/extension/nr_http_guard>`_ installieren.
Anschließend die Extension im Extension Manager aktivieren
und die Caches neu aufbauen. Der Standardmodus schützt öffentliche Anfragen
ohne eigene Policy-Konfiguration.

Das TER-Paket enthält die Extension-Dateien direkt auf der Archivebene.
Die Quellarchive aus den
`GitHub-Releases <https://github.com/lufox-digital/typo3_http_guard/releases>`_
enthalten einen Ordner :file:`nr-http-guard/`. Beide Archive enthalten kein
zusätzliches Vendor-Verzeichnis. Die offizielle TYPO3-Installation stellt
Guzzle, PSR-Komponenten und Symfony bereit.

1. Eine unterstützte klassische TYPO3-Version installieren oder bereitstellen.
   Die geprüften offiziellen Archive 13.4.36 und 14.3.8 enthalten Guzzle
   8.2.0, Promises 3.0.2 und PSR-7 3.1.0. Die Laufzeitprüfung nimmt diese
   Versionen an; der Composer-Bereich für Guzzle beginnt später, siehe
   :ref:`installation-requirements`.
2. Die Extension aus dem TER installieren oder das dort heruntergeladene
   ZIP im Extension Manager importieren. Für eine manuelle Installation
   aus einem GitHub-Release das Quellarchiv entpacken und den **Inhalt**
   seines Ordners :file:`nr-http-guard/` nach
   :file:`typo3conf/ext/nr_http_guard/` kopieren. Die
   :file:`composer.json` der Extension muss direkt in diesem Zielordner
   liegen. Anschließend die Extension im Extension Manager aktivieren.
3. System- und Dependency-Injection-Caches neu aufbauen. Das mitgelieferte
   :file:`composer.json` bleibt dabei erhalten: TYPO3 benötigt seine Metadaten
   auch ohne eine Composer-Projektinstallation und registriert beide
   enthaltenen PHP-Namespaces selbst.
4. Die Diagnose ausführen. Für öffentliche Anfragen ist keine eigene Policy
   erforderlich; interne Integrationen benötigen ausdrücklich gebundene
   Endpoint-Clients.
   Für klassische Projekte lautet der CLI-Einstieg im Regelfall
   :file:`typo3/sysext/core/bin/typo3`. Der Pfad hängt von der Core-Verknüpfung
   des Projekts ab.

.. code-block:: bash
    :caption: Tabelle der Schaltzentrale und Diagnose im klassischen Projekt

    php typo3/sysext/core/bin/typo3 cache:flush
    php typo3/sysext/core/bin/typo3 extension:setup
    php typo3/sysext/core/bin/typo3 http-guard:config-check
    php typo3/sysext/core/bin/typo3 http-guard:doctor

Die offiziellen Anleitungen erläutern die
`klassische TYPO3-Installation mit Archiven
<https://docs.typo3.org/m/typo3/reference-coreapi/14.3/en-us/Administration/Installation/ClassicMode/TarballZip.html>`_
und das auch klassisch benötigte
`composer.json einer Extension
<https://docs.typo3.org/permalink/t3coreapi:ext-composer-json-classic-compatible>`_.

.. _installation-requirements:

Voraussetzungen
===============

Composer unterstützt TYPO3 :literal:`^13.4.12 || ^14.3` und PHP
:literal:`^8.2`. Core 13.4.12 ist das erste 13.4-Release, dessen
:literal:`RequestFactory::request()` das von der geschützten Factory benötigte
Argument :literal:`$context` annimmt. PHP muss zusätzlich die Anforderungen des eingesetzten
Core erfüllen. Kompatible Updates innerhalb dieser Bereiche benötigen
keine neue HTTP-Guard-Version. Die Laufzeitprüfung kontrolliert die echte
Core-Elternklasse und die SDK-Fähigkeiten; inkompatible APIs werden vor
einem nativen Sendeversuch abgelehnt.

.. list-table:: Unterstützte Versionsbereiche des Transports
    :header-rows: 1

    * - Guzzle
      - Promises
      - PSR-7
    * - :literal:`^7.15.2`
      - :literal:`^2.5.1`
      - :literal:`^2.13.0`
    * - :literal:`^8.5.5`
      - :literal:`^3.0.2`
      - :literal:`^3.1`

Guzzle 8.0.0 bis 8.5.4 kann an einen anderen Host senden, als eine Anwendung
aus der URI einer anderen PSR-7-Bibliothek gelesen hat
(`GHSA-2g6w-c7gx-fxj8 <https://github.com/advisories/GHSA-2g6w-c7gx-fxj8>`_).
Composer installiert deshalb 8.5.5 oder später. Der Guard beurteilt den Server,
den Guzzle kontaktiert, wiederholt aber keine Prüfung der Anwendung. Ohne
Composer liefert TYPO3 Guzzle mit; die Laufzeitprüfung nimmt es ab 8.2.0 an.

Die übrigen Untergrenzen stellen die benötigten Transport-APIs bereit. Composer
muss einen kompatiblen vollständigen Dependency-Graph innerhalb der
unterstützten Hauptversionen auflösen. Jede Transfer-Lease darf höchstens
ein natives Handle erzeugen. Verdeckte SDK-Wiederholungen können die
Policyprüfung pro Versuch dadurch nicht umgehen.

Die festen Core-/SDK-Fixtures dokumentieren reproduzierbare Prüfungen mit
konkreten Versionen. Sie begrenzen nicht die installierbaren Dependencies.
Die aktuellen Kompatibilitätsprüfungen stehen unter :ref:`development-unit`.
Die historische Kernmatrix deckt PHP 8.2–8.5 ab; künftig kompatible
PHP-Versionen sind erlaubt, aber damit noch nicht als geprüft ausgewiesen.
Die klassischen Extension-Metadaten erlauben TYPO3 13.4.12–14.3.99 und PHP
8.2.0–8.99.99. Die klassische TYPO3-Obergrenze ist enger als die
Composer-Bereiche und bezieht sich derzeit auf die LTS-Zweige 13.4/14.3.
Die zusammenhängende TER-Spanne kann die getrennte Core-14-Untergrenze
nicht ausdrücken: Die Laufzeitprüfung lehnt Core 14.0–14.2 ab. Die Core-Anforderungen an PHP und dieselben
Laufzeitprüfungen gelten auch dort.

Der kontrollierte Transport benötigt :literal:`ext-curl`, die Funktion
:literal:`curl_multi_exec` und funktional mindestens libcurl 7.59.0. Die
libcurl-Untergrenze bestätigt keinen Sicherheitsstand. Betriebssystem- und
PHP-Sicherheitsupdates sind nach den Hinweisen des jeweiligen Herstellers
zu installieren. Der Prozess benötigt Zugriff auf seine kontrollierten
DNS-Server oder ausdrücklich konfigurierte statische Hosteinträge.

.. warning::
    Prozessvariablen für HTTP-, HTTPS-, ALL- oder NO_PROXY werden unabhängig
    von ihrer Groß-/Kleinschreibung konservativ abgelehnt. Dies gilt auch für
    :literal:`NO_PROXY=*`. Ein Unternehmensproxy benötigt einen gesondert
    qualifizierten Adapter; diese Version enthält keinen Proxybetrieb.

.. _installation-check:

Installation prüfen
===================

:literal:`config-check` prüft die Schemafelder und meldet die Policyrevision.
:literal:`doctor` prüft den Modus, die Registry, den Service-Container,
Core-/SDK-Versionen, cURL-Fähigkeiten und Proxyvariablen. Beide Befehle senden
kein Ziel-HTTP. Exitcode 0 von :literal:`doctor` bestätigt den unterstützten
geschützten Modus. Exitcode 2 kennzeichnet einen ausdrücklich ungeschützten
Modus; Exitcode 3 eine ungültige Konfiguration oder eine nicht unterstützte
Fähigkeit. Details stehen unter :ref:`operations-diagnostics`.

Nach Aktivierung ist zunächst ein kontrolliertes öffentliches Ziel zu prüfen,
dann ein verbotenes internes Ziel mit unveränderten TCP-/HTTP-Zählern am Ziel.
Die Projektprüfung muss den tatsächlich verwendeten RequestFactory- oder
gebundenen Client aufrufen. Ein erfolgreicher Diagnosebefehl beweist keinen
beliebigen SDK-Pfad.

.. _installation-update:

Updates und Deinstallation
=========================

Welche Versionen der Extension Composer installiert, entscheidet die
Versionsbedingung. Mit :literal:`^0.1`, das dieses Handbuch bis Version 0.1.5
nannte, bleibt :literal:`composer update` bei dieser Version und nennt keine
spätere; :literal:`composer outdated netresearch/nr-http-guard` nennt sie.
Zuerst den :ref:`changelog` lesen, dann die Versionsbedingung ändern:

.. code-block:: bash
    :caption: Von 0.1.x auf 0.2.x wechseln

    composer require netresearch/nr-http-guard:^0.2

Die anderen Pakete im Dependency-Lock des Projekts werden innerhalb der
unterstützten Bereiche aktualisiert. Ein kompatibles Patch- oder Minor-Update
benötigt keine neue Extension-Version. Änderungen an Extension und Adressregeln
werden geprüft, wenn diese Komponenten aktualisiert werden.
Nach jeder Policy- oder Paketänderung sind Caches neu aufzubauen und
langlebige Worker neu zu starten. Bereits erzeugte Clients behalten ihren
unveränderlichen Konfigurationsstand bis zum Austausch.

Ändern sich die Dateien der Extension in einer laufenden Installation, ist diese
Reihenfolge einzuhalten:

1.  PHP-FPM neu laden. OPcache kann noch die bisherigen PHP-Dateien enthalten.
    TYPO3 würde daraus seinen neuen Service-Container bauen und ihn bis zum
    nächsten Leeren der Caches behalten.
2.  Alle Caches mit dem Befehl :literal:`cache:flush` leeren.
3.  Prüft OPcache die Dateien nicht (:literal:`opcache.validate_timestamps=0`),
    PHP-FPM noch einmal neu laden. Es kann noch den bisherigen Service-Container
    enthalten.
4.  Eine Seite öffnen und :literal:`http-guard:doctor` ausführen. Antwortet die
    Seite mit HTTP 500 oder meldet der Befehl :literal:`protected: false` und
    :literal:`configuration_invalid`, weil der Service-Container noch aus den
    Dateien von 0.2.0 oder früher stammt, die Schritte wiederholen.
5.  :literal:`extension:setup` ausführen. Das legt die Tabelle der
    :ref:`control-center` an.

Wird der Ordner :file:`typo3conf/ext/nr_http_guard` von Hand ersetzt, zuerst den
Cronjob des TYPO3-Schedulers anhalten. Sind die Caches gerade erst geleert
worden, eine Seite aufrufen, bevor der alte Ordner entfernt wird. Bis der neue
Ordner vollständig ist, keinen Befehl ausführen und das Install Tool nicht
verwenden. Sonst kann TYPO3 die Extension dauerhaft aus
:file:`typo3conf/PackageStates.php` entfernen, und die Website läuft dann ohne
den Guard. Schritt 4 zeigt das, weil es den Befehl :literal:`http-guard:doctor`
dann nicht gibt. Der Extension Manager führt die Extension in diesem Zustand als
inaktiv.

Ohne Composer behält TYPO3 den bisherigen Service-Container, bis die Caches
geleert sind, auch nach einem Update im Extension Manager. Nach einem Update von
0.1.5 oder 0.2.x läuft die Website damit weiter, aber der Guard prüft den
HTTP-Client im Container dann nur wie die bisherige Version.

Der Extension Manager kann HTTP Guard zusammen mit einer anderen Extension
aktualisieren, die die neue Version benötigt. Sendet diese Extension während
ihrer eigenen Einrichtung einen Request mit dem HTTP-Client im Container, kann
die Installation mit dem Fehler :literal:`Call to undefined method` enden. Der
Request wird dann nicht gesendet und die Website läuft weiter, aber die
Einrichtung der anderen Extension ist unvollständig. Dann alle Caches leeren und
danach die andere Extension im Extension Manager deaktivieren und wieder
aktivieren, gemeinsam mit den Extensions, die von ihr abhängen. Der Befehl
:literal:`extension:setup` wiederholt nicht alle Schritte einer Aktivierung. Der
Fehler lässt sich vermeiden: HTTP Guard zuerst allein aktualisieren, die Caches
leeren und erst dann die andere Extension installieren.

Der Weg zurück zu einer Version ohne die Schaltzentrale braucht die Schritte 1
bis 4. Bis zum Leeren der Caches antworten Website und Backend mit HTTP 500. Der
Befehl :literal:`cache:flush` funktioniert auch in diesem Zustand. Dabei ist der
ganze Ordner :file:`typo3conf/ext/nr_http_guard` zu ersetzen: die frühere
Version im Extension Manager mit der Option :guilabel:`Overwrite` (vorhandene
Extension überschreiben) hochladen oder den Ordner löschen und die früheren
Dateien kopieren. Bleiben Dateien der neueren Version liegen, bleiben auch das
Modul der Schaltzentrale und sein Befehl. Sie zählen dann keine Entscheidung
mehr oder enden mit einem Fehler.

Enthält die Policy :ref:`Verbindungsprofile <connections>`, ist vor der Rückkehr
zu einer Version vor 0.2.0 der Schlüssel :literal:`connections` zu entfernen,
mit und ohne Composer. Eine solche Version weist den Schlüssel zurück: Jede
Seite und fast jeder Befehl endet dann mit :literal:`configuration_invalid`,
auch :literal:`cache:flush`. Vor dem Entfernen des Schlüssels ist jeder Service zu
ändern oder abzuschalten, der :php:`ConnectionClientFactoryInterface` verwendet,
wie das Beispiel unter :ref:`connections-usage`. Ohne sein Profil erhält ein
Service keinen Client, und eine Version vor 0.2.0 kennt dieses Interface nicht.

Ohne Kommandozeile oder ohne Zugriff auf PHP-FPM helfen das Backend und das
Install Tool:

1.  Im Cache-Menü oben im Backend :guilabel:`Alle Caches leeren` wählen. Das
    leert OPcache, aber nicht den Service-Container. Antwortet das Backend mit
    HTTP 500, geht es mit Schritt 2 weiter.
2.  Das Install Tool öffnen. Das geht auch, während die Website mit HTTP 500
    antwortet: die Datei :file:`typo3conf/ENABLE_INSTALL_TOOL` anlegen, in
    TYPO3 14.3 :literal:`/?__typo3_install` und in TYPO3 13.4
    :literal:`/typo3/install.php` öffnen und mit dem Passwort des Install Tools
    anmelden.
3.  Zweimal :guilabel:`Maintenance > Flush cache` wählen. Die Schaltfläche leert
    OPcache zuletzt, beim ersten Mal kann TYPO3 den Service-Container deshalb
    noch aus den bisherigen Dateien bauen.
4.  An die Stelle von :literal:`extension:setup` tritt dort
    :guilabel:`Analyze Database Structure`.
5.  Eine Seite und die :ref:`control-center` öffnen. Der Kasten oben sagt, ob
    Requests geschützt sind.

Endet Schritt 3 mit einem Fehler, hält OPcache noch bisherige PHP-Dateien, und
TYPO3 kann den Service-Container daraus nicht bauen. Dann so lange warten, wie
:literal:`opcache.revalidate_freq` angibt, ohne eigene Einstellung 2 Sekunden,
und :guilabel:`Flush cache` erneut wählen. Mit
:literal:`opcache.validate_timestamps=0` muss PHP dann neu geladen werden.
Öffnet sich das Install Tool nicht, ist der letzte Ausweg, den Ordner
:file:`typo3temp/var/cache/` zu löschen.

Vor einer Deinstallation müssen gebundene Clients und Service-Aliases im
Projekt angepasst werden. Nach Deaktivierung entfällt die zusätzliche
Kontrolle des TYPO3-HTTP-Pfads. Deployment- und Rollback-Schritte stehen unter
:ref:`operations-rollout` und :ref:`operations-rollback`.
