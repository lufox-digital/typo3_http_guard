.. _installation:

============
Installation
============

Nach Installation und Aktivierung schützt die Extension bestehende Aufrufe
über die registrierte :literal:`RequestFactory` von TYPO3 automatisch. Der
Standardmodus :literal:`enforce` sperrt private Adressen, Loopback-Adressen,
Cloud-Metadatenziele und Adressbereiche für besondere Zwecke, auch bei URLs aus
Benutzereingaben, Importen oder externen Daten. Dafür sind weder Änderungen an
der Anwendung noch eine Endpunktkonfiguration erforderlich.

.. important::
    Der Schutz beginnt im Modus :literal:`enforce`, sobald die Extension
    aktiv ist. Bestehende Integrationen, die interne Hosts aufrufen,
    Redirects auf einen anderen Origin folgen, einen HTTP-Proxy benötigen
    oder nicht unterstützte Anfrageoptionen verwenden, funktionieren dann
    nicht mehr: Der Guard lehnt ihre Anfragen ab. Zuerst auf einem
    Staging-System installieren und :ref:`admin-setup` folgen, wenn eine
    Beobachtungsphase erforderlich ist.

Dieses Kapitel behandelt die Installation selbst. :ref:`compatibility` nennt
die unterstützten Versionen, :ref:`developer-guide` erklärt die Konzepte für
Entwicklerinnen und Entwickler, und :ref:`admin-guide` beschreibt Einführung,
sichere Konfiguration und Auditing.

.. _installation-composer:

Mit Composer
============

Die veröffentlichte 0.2-Reihe aus `Packagist
<https://packagist.org/packages/netresearch/nr-http-guard>`_ installieren:

.. code-block:: bash
    :caption: Installation im TYPO3-Projekt

    composer require netresearch/nr-http-guard:^0.2
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

Composer registriert die Extension automatisch. :literal:`extension:setup` legt
die Tabelle der :ref:`control-center` an. Nach dem Neuaufbau der Caches gilt für
gewöhnliche RequestFactory-Aufrufe der geschützte Standardmodus. Version 0.2.0
ist eine Alpha-Version zur Evaluierung. Vor dem Deployment die aufgelösten
Dependencies mit
:ref:`installation-requirements` abgleichen. Die Extension benötigt kein
zusätzliches Paket :literal:`netresearch/http-guard`.

.. note::
    In einem neuen Projekt brechen Versionen bis 0.1.5 den Befehl
    :literal:`typo3 setup` mit
    :literal:`Outbound HTTP policy: configuration_invalid` ab. Der abgebrochene
    Lauf hat dann schon :file:`config/system/settings.php` geschrieben und
    Datenbanktabellen angelegt. Die Einrichtung ohne die Extension wiederholen.
    Dafür muss die Datenbank leer sein, und :literal:`--force` überschreibt die
    Einstellungsdatei:

    .. code-block:: bash
        :caption: Eine abgebrochene Einrichtung wiederholen

        composer remove netresearch/nr-http-guard
        vendor/bin/typo3 setup --force
        composer require netresearch/nr-http-guard:^0.2
        vendor/bin/typo3 cache:flush

.. _installation-classic:

Klassisch ohne Composer
=======================

:literal:`nr_http_guard` aus dem `TYPO3 Extension Repository
<https://extensions.typo3.org/extension/nr_http_guard>`_ installieren.
Anschließend die Extension im Extension Manager aktivieren und die Caches neu
aufbauen. Damit gilt der Standardschutz ohne eigene Policy.

Das TER-Paket enthält die Extension-Dateien direkt auf der obersten Ebene des
Archivs. Die Quellarchive aus den `GitHub-Releases
<https://github.com/lufox-digital/typo3_http_guard/releases>`_ enthalten einen
Ordner :file:`nr-http-guard/`. Keines der Archive enthält ein zusätzliches
Vendor-Verzeichnis. Die offizielle TYPO3-Installation stellt Guzzle,
PSR-Komponenten und Symfony bereit.

1. TYPO3 13.4.34 oder neuer oder 14.3.6 oder neuer verwenden. Die offiziellen
   Pakete dieser Releases enthalten als erste eine unterstützte
   Guzzle-Version. In einem älteren Release ab 13.4.12 oder 14.3.0 lässt sich
   HTTP Guard aktivieren, aber :literal:`http-guard:doctor` endet mit dem
   Exitcode 3, und im Modus :literal:`enforce` wird jede Anfrage über die
   :php:`RequestFactory` mit :literal:`transport_unsupported` abgelehnt. In
   TYPO3 14.0 bis 14.2 die Extension nicht aktivieren, obwohl der
   Versionsbereich in :file:`ext_emconf.php` es erlaubt: Die Aktivierung bricht
   mit demselben Code ab, und TYPO3 startet erst wieder, wenn der Eintrag
   :literal:`nr_http_guard` aus :file:`typo3conf/PackageStates.php` entfernt
   ist. Getestet ist der Guard mit den offiziellen Paketen von 13.4.42 und
   14.3.14, beide mit Guzzle 8.6.0, Promises 3.2.0 und PSR-7 3.6.0. Die Pakete
   von 13.4.36 bis 13.4.40 und 14.3.8 bis 14.3.12 enthalten eine Guzzle-Version
   mit einer Schwachstelle; siehe :ref:`compatibility-guzzle`.
2. Die Extension aus dem TER installieren oder das dort heruntergeladene
   ZIP im Extension Manager importieren. Für eine manuelle Installation
   aus einem GitHub-Release das Quellarchiv entpacken und den **Inhalt**
   seines Ordners :file:`nr-http-guard/` nach
   :file:`typo3conf/ext/nr_http_guard/` kopieren. Die
   :file:`composer.json` der Extension muss direkt in diesem Zielordner
   liegen. Anschließend die Extension im Extension Manager aktivieren.
3. System- und Dependency-Injection-Caches neu aufbauen. Die mitgelieferte
   :file:`composer.json` nicht entfernen: TYPO3 benötigt ihre Metadaten
   auch ohne eine Composer-Projektinstallation und registriert beide
   enthaltenen PHP-Namespaces selbst.
4. Die Diagnose ausführen. Für öffentliche Anfragen ist keine eigene Policy
   erforderlich; interne Integrationen benötigen Clients, die ausdrücklich an
   ein Endpunktprofil gebunden sind. In klassischen Projekten ist der
   CLI-Einstieg meist :file:`typo3/sysext/core/bin/typo3`. Der Pfad hängt von
   der Core-Verknüpfung des Projekts ab.

.. code-block:: bash
    :caption: Tabelle der Schaltzentrale und Diagnose im klassischen Projekt

    php typo3/sysext/core/bin/typo3 cache:flush
    php typo3/sysext/core/bin/typo3 extension:setup
    php typo3/sysext/core/bin/typo3 http-guard:config-check
    php typo3/sysext/core/bin/typo3 http-guard:doctor

Die offiziellen Anleitungen erläutern die :ref:`klassische TYPO3-Installation
mit Archiven <t3coreapi:manual-archive-installation>` und die auch im
klassischen Modus benötigte :ref:`composer.json einer Extension
<t3coreapi:ext-composer-json-classic-compatible>`.

.. _installation-requirements:

Voraussetzungen
===============

*   TYPO3 13.4 ab 13.4.12 oder TYPO3 14 ab 14.3.0; ohne Composer ab 13.4.34
    oder 14.3.6, siehe :ref:`installation-classic`. Versionen bis 0.1.4
    benötigen TYPO3 13.4.36 oder 14.3.8.
*   PHP 8.2 oder neuer. Die eingesetzte TYPO3-Version kann mehr verlangen.
*   Guzzle 7 ab 7.15.2 oder Guzzle 8 ab 8.5.5. Composer wählt eine passende
    Version. Ohne Composer nimmt HTTP Guard das Guzzle des TYPO3-Pakets ab 8.2.0
    an; siehe :ref:`compatibility-guzzle`.
*   Die PHP-Extension :literal:`curl` mit der Funktion
    :literal:`curl_multi_exec` und libcurl 7.59.0 oder neuer.
*   DNS-Server, die die PHP-Prozesse erreichen, oder statische Hosteinträge;
    siehe :ref:`configuration-resolver`.
*   Kein HTTP-Proxy für ausgehende Anfragen; siehe die Warnung unten.

Die genauen Versionsbereiche, die Folgen einer nicht erfüllten Voraussetzung
und die getesteten Kombinationen nennt :ref:`compatibility`. Kompatible Updates
von TYPO3, PHP oder Guzzle innerhalb dieser Bereiche benötigen kein neues
Release von HTTP Guard.

.. warning::
    Hat eine der Prozessvariablen :literal:`HTTP_PROXY`,
    :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` oder :literal:`NO_PROXY`
    einen Wert, lehnt der Guard im Modus :literal:`enforce` jede geschützte
    Anfrage ab, unabhängig von der Groß- und Kleinschreibung des Namens. Das
    gilt auch für :literal:`NO_PROXY=*`. Diese Version unterstützt keine
    Proxys; siehe :ref:`admin-pitfalls-network`.

.. _installation-check:

Installation prüfen
===================

:literal:`config-check` prüft die Policy und meldet ihre Revision.
:literal:`doctor` prüft den Modus, die Registrierung des Guards in TYPO3, die
Versionen von TYPO3 und Guzzle, cURL und die Proxyeinstellungen. Beide Befehle
senden keine HTTP-Anfrage an ein Ziel. Der Exitcode 0 von :literal:`doctor`
bestätigt den unterstützten geschützten Modus. Der Exitcode 2 kennzeichnet
einen ausdrücklich ungeschützten Modus; der Exitcode 3 eine ungültige
Konfiguration, einen konfigurierten Proxy, eine nicht unterstützte Fähigkeit
oder eine HTTP-Einstellung von TYPO3, mit der jede Anfrage scheitert.
:literal:`message` nennt dann die Ursache. Bei einer nicht unterstützten
Fähigkeit steht nur :literal:`transport_unsupported` in :literal:`reasonCode`;
dann die Werte in :literal:`versions` mit :ref:`compatibility-runtime`
vergleichen. Alle Befehle, Argumente und Exitcodes beschreibt
:ref:`operations-cli`.

Eine fehlerfreie Standardinstallation meldet :literal:`"protected":true` und
keinen Ursachencode. Die folgende Ausgabe ist gekürzt: Einige Felder und die
Warnungen ohne Eintrag fehlen. Die Versionsnummern hängen von der Installation
ab.

.. code-block:: json
    :caption: Gekürzte Ausgabe von http-guard:doctor auf einem geschützten System

    {
        "eventVersion": 1,
        "versions": {"php": "8.3.6", "curl": "8.5.0", "guzzlehttp/guzzle": "8.8.1", "typo3/cms-core": "14.3.14"},
        "proxy": {"processVariablesPresent": [], "serverHttpProxyPresent": false, "valuesRedacted": true},
        "mode": "enforce",
        "registryValid": true,
        "warnings": {"tlsVerificationPolicyNotRequired": true},
        "protected": true,
        "reasonCode": null
    }

Die Warnung :literal:`tlsVerificationPolicyNotRequired` ist mit der
Standardpolicy zu erwarten. Ist :literal:`tls.requireVerification` auf
:literal:`true` gesetzt, bleibt der Schlüssel in der Ausgabe, und sein
Wert wird :literal:`false`; siehe :ref:`configuration-redirect-tls` und
:ref:`admin-configuration`.

.. _installation-check-request:

Zwei echte Anfragen senden
--------------------------

Die Befehle oben senden keine Anfrage. Um den Schutz in Aktion zu sehen, zwei
Anfragen über die :php:`RequestFactory` von TYPO3 senden. In einem
Composer-Projekt diese Datei als :file:`check-http-guard.php` neben der
:file:`composer.json` speichern, :literal:`php check-http-guard.php` ausführen
und die Datei danach löschen:

.. code-block:: php
    :caption: check-http-guard.php

    <?php

    declare(strict_types=1);

    use TYPO3\CMS\Core\Core\Bootstrap;
    use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
    use TYPO3\CMS\Core\Http\RequestFactory;
    use TYPO3\CMS\Core\Utility\GeneralUtility;

    $classLoader = require __DIR__ . '/vendor/autoload.php';
    SystemEnvironmentBuilder::run(0, SystemEnvironmentBuilder::REQUESTTYPE_CLI);
    Bootstrap::init($classLoader);

    $requestFactory = GeneralUtility::makeInstance(RequestFactory::class);
    foreach (['https://www.example.org/', 'http://169.254.169.254/latest/meta-data/'] as $url) {
        try {
            $status = $requestFactory->request($url, 'GET', ['timeout' => 10])->getStatusCode();
            echo $url, ' -> HTTP ', $status, PHP_EOL;
        } catch (Throwable $exception) {
            echo $url, ' -> ', $exception->getMessage(), PHP_EOL;
        }
    }

.. code-block:: text
    :caption: Ausgabe einer geschützten Installation

    https://www.example.org/ -> HTTP 200
    http://169.254.169.254/latest/meta-data/ -> Outbound HTTP policy: address_forbidden

In einer klassischen Installation liegt kein Verzeichnis :file:`vendor/` neben
dem Skript. Die Datei dort außerhalb des Web-Roots speichern, die Bibliotheken
aus den TYPO3-Quellen laden und das Verzeichnis der Website angeben, in dem
:file:`typo3conf/` liegt:

.. code-block:: php
    :caption: check-http-guard.php, andere Zeile für eine klassische Installation

    $classLoader = require getenv('TYPO3_PATH_ROOT') . '/typo3_src/vendor/autoload.php';

.. code-block:: bash
    :caption: Das Skript für eine klassische Installation ausführen

    TYPO3_PATH_ROOT=/pfad/zur/website php check-http-guard.php

Ohne die Extension wird die zweite Anfrage gesendet. Das Skript prüft die
Kommandozeile; für den Webserver und den Code des Projekts siehe
:ref:`developer-testing-staging`. Über Clients außerhalb des HTTP-Pfads von
TYPO3 sagt es nichts aus; siehe :ref:`security-coverage`.

.. _installation-update:

Die Extension aktualisieren
===========================

Den Dependency-Lock des Projekts innerhalb der unterstützten Bereiche
aktualisieren. Ein kompatibles Patch- oder Minor-Update der Dependencies
benötigt keine neue Extension-Version. Updates der Extension und der
Adressregeln gesondert prüfen, wenn sich diese Komponenten ändern.

In einem Composer-Projekt wird die Extension so aktualisiert:

.. code-block:: bash
    :caption: Update innerhalb der installierten Release-Reihe

    composer update netresearch/nr-http-guard
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

Die Versionsbedingung :literal:`^0.2` aus :ref:`installation-composer`
erlaubt nur Releases der Reihe 0.2.x: Composer installiert damit weder
0.3.0 noch eine spätere Version und meldet eine solche beim Update nicht.
:literal:`composer outdated netresearch/nr-http-guard` zeigt, ob es eine
spätere Version gibt. Für einen Wechsel in eine andere Release-Reihe
zuerst deren Changelog lesen und dann die Versionsbedingung mit
:literal:`composer require` ändern.

Bis Version 0.1.5 nannte dieses Handbuch die Versionsbedingung :literal:`^0.1`.
Mit ihr installiert Composer 0.2.0 nie. In einem Projekt mit dieser
Versionsbedingung ist sie einmal zu ändern:

.. code-block:: bash
    :caption: Von 0.1.x auf 0.2.x wechseln

    composer require netresearch/nr-http-guard:^0.2

In einer klassischen Installation wird die Extension im Extension Manager
aktualisiert, aus dem TER oder durch Hochladen des neuen Archivs mit
aktivierter Option :guilabel:`Overwrite` (vorhandene Extension überschreiben).
:ref:`installation-classic` zeigt, wie die Befehle dort auszuführen sind.

Ändern sich die Dateien der Extension in einer laufenden Installation, enthalten
PHP-FPM und die Caches von TYPO3 noch den bisherigen Stand. Diese Reihenfolge
einhalten; mit Composer kann :literal:`extension:setup` auch wie oben zuerst
laufen:

1.  PHP-FPM neu laden. OPcache kann noch die bisherigen PHP-Dateien enthalten.
    TYPO3 würde daraus seinen neuen Service-Container bauen und ihn bis zum
    nächsten Leeren der Caches behalten.
2.  Alle Caches mit dem Befehl :literal:`cache:flush` leeren.
3.  Prüft OPcache die Dateien nicht (:literal:`opcache.validate_timestamps=0`),
    PHP-FPM noch einmal neu laden. Es kann noch den bisherigen Service-Container
    enthalten.
4.  Eine Seite öffnen und :literal:`http-guard:doctor` ausführen. Antwortet die
    Seite mit HTTP 500 oder meldet der Befehl, dass der Service-Container aus
    den Dateien von 0.2.0 oder früher stammt, die Schritte wiederholen.
5.  :literal:`extension:setup` ausführen. Das ergänzt die Tabelle der
    :ref:`control-center` um das, was eine neue Version braucht.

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
aktualisieren, die die neue Version braucht. Sendet diese Extension während
ihrer eigenen Einrichtung eine Anfrage mit dem HTTP-Client im Container, kann
die Installation mit dem Fehler :literal:`Call to undefined method` enden. Die
Anfrage wird dann nicht gesendet und die Website läuft weiter, aber die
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
auch :literal:`cache:flush`. Vor dem Entfernen des Schlüssels ist jeder Service
zu ändern oder abzuschalten, der :php:`ConnectionClientFactoryInterface`
verwendet, wie das Beispiel unter :ref:`connections-usage`. Ohne sein Profil
erhält ein Service keinen Client, und eine Version vor 0.2.0 kennt dieses
Interface nicht.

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
    Anfragen geschützt sind.

Endet Schritt 3 mit einem Fehler, hält OPcache noch bisherige PHP-Dateien, und
TYPO3 kann den Service-Container daraus nicht bauen. Dann so lange warten, wie
:literal:`opcache.revalidate_freq` angibt, ohne eigene Einstellung 2 Sekunden,
und :guilabel:`Flush cache` erneut wählen. Mit
:literal:`opcache.validate_timestamps=0` muss PHP dann neu geladen werden.
Öffnet sich das Install Tool nicht, ist der letzte Ausweg, den Ordner
:file:`typo3temp/var/cache/` zu löschen.

Nach jeder Policy- oder Paketänderung die Caches neu aufbauen und langlebige
Worker neu starten: Ein Client behält die Policy, mit der er erzeugt wurde.

Die Schritte eines Updates nennt :ref:`admin-pitfalls-update-checklist`, den
Weg zurück beschreibt :ref:`operations-rollback`.

.. _installation-removal:

Die Extension entfernen
=======================

Ohne die Extension sendet der HTTP-Client von TYPO3 jede Anfrage ohne diese
Prüfungen. Zuerst den Code des Projekts vorbereiten:

1.  In der :file:`Configuration/Services.yaml` bei jedem gebundenen Client die
    Factory durch die von TYPO3 ersetzen und die Zeile :literal:`arguments`
    löschen. Sonst kann TYPO3 seinen Service-Container nicht bauen und stoppt:

    .. code-block:: yaml
        :caption: Der gebundene Client des Entwicklerleitfadens nach der Änderung

        vendor.site_package.erp_client:
          class: Psr\Http\Client\ClientInterface
          lazy: Psr\Http\Client\ClientInterface
          factory: ['@TYPO3\CMS\Core\Http\Client\GuzzleClientFactory', 'getClient']

2.  Klassen, die :php:`EndpointClientFactoryInterface`,
    :php:`ConnectionClientFactoryInterface` oder
    :php:`PublicFetchClientInterface` injizieren oder :php:`TargetNormalizer`
    verwenden, benötigen einen eigenen Ersatz. Auch ein injiziertes Interface
    der Extension verhindert, dass TYPO3 seinen Service-Container baut. Auch
    :php:`before('nr/http-guard-terminal', ...)` ersetzen: Fehlt dieser Handler,
    wirft Guzzle eine Exception. :php:`catch`-Blöcke für
    :php:`OutboundPolicyExceptionInterface` dürfen bleiben.
3.  Hat die :ref:`control-center` Entscheidungen aufgezeichnet, ihre Zähler
    mit :literal:`http-guard:statistics-prune --all` löschen. Nach dem
    Entfernen bietet :guilabel:`Analyze Database Structure` im Wartungsmodul
    an, die Tabelle zu löschen. Auch die Scheduler-Tasks löschen, die einen
    Befehl :literal:`http-guard:*` ausführen: Ohne die Extension scheitern sie,
    oder TYPO3 schaltet sie ab.
4.  Die Schritte 1 und 2 zusammen mit dem Entfernen ausrollen: Solange die
    Extension noch aktiv ist, wird ein geänderter Client für eine interne
    Adresse mit :literal:`address_forbidden` abgelehnt. In einer klassischen
    Installation die Extension im Extension Manager deaktivieren; in einem
    Composer-Projekt diese Befehle ausführen:

    .. code-block:: bash
        :caption: Die Extension aus einem Composer-Projekt entfernen

        composer remove netresearch/nr-http-guard
        vendor/bin/typo3 cache:flush

.. toctree::
    :maxdepth: 1

    Compatibility
