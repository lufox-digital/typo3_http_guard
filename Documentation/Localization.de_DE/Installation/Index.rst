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

Die veröffentlichte 0.1-Reihe aus `Packagist
<https://packagist.org/packages/netresearch/nr-http-guard>`_ installieren:

.. code-block:: bash
    :caption: Installation im TYPO3-Projekt

    composer require netresearch/nr-http-guard:^0.1
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

Composer registriert die Extension automatisch. Nach dem Neuaufbau der
Caches gilt für gewöhnliche RequestFactory-Aufrufe der geschützte
Standardmodus. Version 0.1.5 ist eine Alpha-Version zur Evaluierung. Vor dem
Deployment die aufgelösten Dependencies mit
:ref:`installation-requirements` abgleichen. Die Extension benötigt kein
zusätzliches Paket :literal:`netresearch/http-guard`.

.. note::
    In einem neuen Projekt zuerst :literal:`typo3 setup` ausführen und HTTP
    Guard danach installieren. Mit Versionen bis 0.1.5 bricht der Befehl mit
    :literal:`Outbound HTTP policy: configuration_invalid` ab, solange die
    Extension installiert ist. Der abgebrochene Lauf hat dann schon
    :file:`config/system/settings.php` geschrieben und Datenbanktabellen
    angelegt. Die Einrichtung ohne die Extension wiederholen. Sie braucht
    eine leere Datenbank, und :literal:`--force` überschreibt die
    Einstellungsdatei:

    .. code-block:: bash
        :caption: Eine abgebrochene Einrichtung wiederholen

        composer remove netresearch/nr-http-guard
        vendor/bin/typo3 setup --force
        composer require netresearch/nr-http-guard:^0.1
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

1. Eine unterstützte klassische TYPO3-Version installieren oder bereitstellen.
   Die geprüften offiziellen Archive 13.4.36 und 14.3.8 enthalten Guzzle
   8.2.0, Promises 3.0.2 und PSR-7 3.1.0 innerhalb der erlaubten Bereiche.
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
    :caption: Diagnose einer klassischen Installation

    php typo3/sysext/core/bin/typo3 cache:flush
    php typo3/sysext/core/bin/typo3 http-guard:config-check
    php typo3/sysext/core/bin/typo3 http-guard:doctor

Die offiziellen Anleitungen erläutern die :ref:`klassische TYPO3-Installation
mit Archiven <t3coreapi:manual-archive-installation>` und die auch im
klassischen Modus benötigte :ref:`composer.json einer Extension
<t3coreapi:ext-composer-json-classic-compatible>`.

.. _installation-requirements:

Voraussetzungen
===============

Die Composer-Anforderungen der Extension erlauben TYPO3
:literal:`^13.4.12 || ^14.3` und PHP :literal:`^8.2`. Core 13.4.12 ist das
erste 13.4-Release, dessen :literal:`RequestFactory::request()` das von der
geschützten Factory benötigte Argument :literal:`$context` annimmt. Versionen
bis 0.1.4 benötigen TYPO3 :literal:`^13.4.36 || ^14.3.8`, und ihre
Laufzeitprüfung lehnt ältere Core-Patch-Releases ab; siehe
:ref:`compatibility-releases`. PHP muss zusätzlich die Anforderungen des
eingesetzten Core erfüllen. Kompatible Updates innerhalb dieser Bereiche
benötigen keine neue HTTP-Guard-Version. Die Laufzeitprüfung kontrolliert die
echte Core-Elternklasse und die SDK-Fähigkeiten; inkompatible APIs werden vor
einem nativen Sendeversuch abgelehnt.

.. list-table:: Unterstützte Versionsbereiche des Transports
    :header-rows: 1

    * - Guzzle
      - Promises
      - PSR-7
    * - :literal:`^7.15.2`
      - :literal:`^2.5.1`
      - :literal:`^2.13.0`
    * - :literal:`^8.2`
      - :literal:`^3.0.2`
      - :literal:`^3.1`

Diese Untergrenzen stellen die benötigten Transport-APIs bereit. Composer
muss innerhalb der unterstützten Hauptversionen einen vollständigen,
kompatiblen Satz von Dependencies finden. Jede Transfer-Lease darf höchstens
ein natives Handle erzeugen. Verdeckte SDK-Wiederholungen können die
Policyprüfung pro Versuch dadurch nicht umgehen.

Die festen Core-/SDK-Fixtures dokumentieren reproduzierbare Prüfungen mit
konkreten Versionen. Sie begrenzen nicht die installierbaren Dependencies. Die
aktuellen Kompatibilitätsprüfungen stehen unter
:ref:`verification-semantic-support`. Die historische Kernmatrix deckt PHP
8.2–8.5 ab; künftige kompatible PHP-Versionen sind erlaubt, aber noch nicht
geprüft. Die klassischen Extension-Metadaten erlauben TYPO3 13.4.12–14.3.99
und PHP 8.2.0–8.99.99. Die klassische TYPO3-Obergrenze ist enger als die
Composer-Bereiche und bezieht sich derzeit auf die LTS-Zweige 13.4/14.3. Die
zusammenhängende TER-Spanne kann die getrennte Core-14-Untergrenze nicht
ausdrücken: Die Laufzeitprüfung lehnt Core 14.0–14.2 ab. Die
Core-Anforderungen an PHP und dieselben Laufzeitprüfungen gelten auch dort.

Der kontrollierte Transport benötigt :literal:`ext-curl`, die Funktion
:literal:`curl_multi_exec` und mindestens libcurl 7.59.0. Diese Untergrenze
ist nur funktional begründet und sagt nichts über den Sicherheitsstand aus.
Sicherheitsupdates für Betriebssystem und PHP nach den Hinweisen des
jeweiligen Herstellers installieren. Der Prozess benötigt Zugriff auf seine
kontrollierten DNS-Server oder ausdrücklich konfigurierte statische
Hosteinträge.

.. warning::
    Hat eine der Prozessvariablen :literal:`HTTP_PROXY`,
    :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` oder :literal:`NO_PROXY`
    einen Wert, lehnt der Guard im Modus :literal:`enforce` jede geschützte
    Anfrage ab, unabhängig von der Groß- und Kleinschreibung des Namens. Das
    gilt auch für :literal:`NO_PROXY=*`. Ein Unternehmensproxy benötigt einen
    eigenen, dafür geprüften Adapter; diese Version unterstützt keinen
    Proxybetrieb.

.. _installation-check:

Installation prüfen
===================

:literal:`config-check` prüft das Schema und meldet die Policyrevision.
:literal:`doctor` prüft den Modus, die Registry, die Versionen von Core und
SDK, die cURL-Fähigkeiten und die Proxyeinstellungen. Beide Befehle senden
keine HTTP-Anfrage an ein Ziel. Der Exitcode 0 von :literal:`doctor` bestätigt
den unterstützten geschützten Modus. Der Exitcode 2 kennzeichnet einen
ausdrücklich ungeschützten Modus; der Exitcode 3 eine ungültige Konfiguration,
einen konfigurierten Proxy oder eine nicht unterstützte Fähigkeit. Alle
Befehle, Argumente und Exitcodes beschreibt :ref:`operations-cli`.

Eine fehlerfreie Standardinstallation meldet :literal:`"protected":true` und
keinen Ursachencode. Die folgende Ausgabe ist gekürzt; die Versionsnummern
hängen von der Installation ab:

.. code-block:: json
    :caption: Gekürzte Ausgabe von http-guard:doctor auf einem geschützten System

    {
        "eventVersion": 1,
        "versions": {"php": "8.3.6", "curl": "8.5.0", "guzzlehttp/guzzle": "8.6.2", "typo3/cms-core": "14.3.12"},
        "proxy": {"processVariablesPresent": [], "serverHttpProxyPresent": false, "valuesRedacted": true},
        "mode": "enforce",
        "registryValid": true,
        "warnings": {"overdueEndpointReviews": [], "tlsVerificationPolicyNotRequired": true},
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
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

Die Versionsbedingung :literal:`^0.1` aus :ref:`installation-composer`
erlaubt nur Releases der Reihe 0.1.x: Composer installiert damit weder
0.2.0 noch eine spätere Version und meldet eine solche beim Update nicht.
:literal:`composer outdated netresearch/nr-http-guard` zeigt, ob es eine
spätere Version gibt. Für einen Wechsel in eine andere Release-Reihe
zuerst deren Changelog lesen und dann die Versionsbedingung mit
:literal:`composer require` ändern.

In einer klassischen Installation wird die Extension im Extension Manager
aktualisiert, aus dem TER oder durch Hochladen des neuen Archivs mit
aktivierter Option :guilabel:`Overwrite` (vorhandene Extension
überschreiben). Danach die Caches neu aufbauen und die Diagnose wie unter
:ref:`installation-classic` ausführen.

Nach jeder Policy- oder Paketänderung die Caches neu aufbauen und langlebige
Worker neu starten. Bereits erzeugte Clients verwenden ihren unveränderlichen
Policy-Snapshot, bis sie ersetzt werden.

Die Schritte eines Updates nennt :ref:`admin-pitfalls-update-checklist`, den
Weg zurück beschreibt :ref:`operations-rollback`.

.. _installation-removal:

Die Extension entfernen
=======================

Ohne die Extension sendet der HTTP-Client von TYPO3 jede Anfrage ohne diese
Prüfungen. Zuerst den Code des Projekts vorbereiten:

1.  In der :file:`Configuration/Services.yaml` die Factory jedes gebundenen
    Clients durch die von TYPO3 ersetzen und dessen Zeile
    :literal:`arguments` löschen. Sonst kann TYPO3 seinen Service-Container
    nicht bauen und stoppt:

    .. code-block:: yaml
        :caption: Der gebundene Client des Entwicklerleitfadens nach der Änderung

        vendor.site_package.erp_client:
          class: Psr\Http\Client\ClientInterface
          lazy: Psr\Http\Client\ClientInterface
          factory: ['@TYPO3\CMS\Core\Http\Client\GuzzleClientFactory', 'getClient']

2.  Klassen, die :php:`PublicFetchClientInterface` oder
    :php:`TargetNormalizer` verwenden, benötigen einen eigenen Ersatz.
    :php:`catch`-Blöcke für :php:`OutboundPolicyExceptionInterface` dürfen
    bleiben.
3.  Schritt 1 zusammen mit dem Entfernen ausrollen: Solange die Extension
    noch aktiv ist, wird der geänderte Client mit
    :literal:`address_forbidden` abgelehnt. In einer klassischen Installation
    die Extension im Extension Manager deaktivieren; in einem
    Composer-Projekt diese Befehle ausführen:

    .. code-block:: bash
        :caption: Die Extension aus einem Composer-Projekt entfernen

        composer remove netresearch/nr-http-guard
        vendor/bin/typo3 cache:flush

.. toctree::
    :maxdepth: 1

    Compatibility
