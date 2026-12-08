.. _installation:

============
Installation
============

Nach Installation und Aktivierung schützt die Extension bestehende Aufrufe
über die registrierte :literal:`RequestFactory` von TYPO3 automatisch. Der
Standardmodus :literal:`enforce` sperrt private Adressen, Loopback,
Cloud-Metadatenziele und besondere Netze, auch bei URLs aus Benutzereingaben,
Importen oder externen Daten. Dafür sind weder Änderungen an der Anwendung
noch eine Endpunktkonfiguration erforderlich.

.. important::
    Der Schutz beginnt im Modus :literal:`enforce`, sobald die Extension
    aktiv ist. Bestehende Integrationen, die interne Hosts aufrufen,
    Redirects auf einen anderen Origin folgen, einen HTTP-Proxy benötigen
    oder nicht unterstützte Anfrageoptionen verwenden, werden dann
    abgelehnt. Zuerst auf einem Staging-System installieren und
    :ref:`admin-setup` folgen, wenn eine Beobachtungsphase erforderlich ist.

Dieses Kapitel behandelt die Installation selbst. :ref:`compatibility` nennt
die unterstützten Versionen, :ref:`developer-guide` erklärt die Konzepte für
Entwicklerinnen und Entwickler, und :ref:`admin-guide` beschreibt Einführung,
sichere Konfiguration und Auditing.

.. _installation-composer:

Mit Composer
============

Die veröffentlichte 0.1-Reihe aus
`Packagist <https://packagist.org/packages/netresearch/nr-http-guard>`_
installieren:

.. code-block:: bash
    :caption: Installation im TYPO3-Projekt

    composer require netresearch/nr-http-guard:^0.1
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

Composer registriert die Extension automatisch. Nach dem Neuaufbau der
Caches gilt für gewöhnliche RequestFactory-Aufrufe der geschützte
Standardmodus. Version 0.1.4 ist eine Alpha-Version zur Evaluierung. Die
aufgelösten Dependencies sind vor dem Deployment mit
:ref:`installation-requirements` abzugleichen. Die Extension benötigt kein
zusätzliches Paket :literal:`netresearch/http-guard`.

.. _installation-classic:

Klassisch ohne Composer
=======================

:literal:`nr_http_guard` aus dem
`TYPO3 Extension Repository
<https://extensions.typo3.org/extension/nr_http_guard>`_ installieren.
Anschließend die Extension im Extension Manager aktivieren
und die Caches neu aufbauen. Damit gilt der Standardschutz ohne eigene
Policy.

Das TER-Paket enthält die Extension-Dateien direkt auf der Archivebene.
Die Quellarchive aus den
`GitHub-Releases <https://github.com/lufox-digital/typo3_http_guard/releases>`_
enthalten einen Ordner :file:`nr-http-guard/`. Beide Archive enthalten kein
zusätzliches Vendor-Verzeichnis. Die offizielle TYPO3-Installation stellt
Guzzle, PSR-Komponenten und Symfony bereit.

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
   :file:`composer.json` bleibt dabei erhalten: TYPO3 benötigt ihre Metadaten
   auch ohne eine Composer-Projektinstallation und registriert beide
   enthaltenen PHP-Namespaces selbst.
4. Die Diagnose ausführen. Für öffentliche Anfragen ist keine eigene Policy
   erforderlich; interne Integrationen benötigen Clients, die ausdrücklich
   an ein Endpunktprofil gebunden sind.
   Für klassische Projekte lautet der CLI-Einstieg im Regelfall
   :file:`typo3/sysext/core/bin/typo3`. Der Pfad hängt von der Core-Verknüpfung
   des Projekts ab.

.. code-block:: bash
    :caption: Diagnose einer klassischen Installation

    php typo3/sysext/core/bin/typo3 cache:flush
    php typo3/sysext/core/bin/typo3 http-guard:config-check
    php typo3/sysext/core/bin/typo3 http-guard:doctor

Die offiziellen Anleitungen erläutern die
`klassische TYPO3-Installation mit Archiven
<https://docs.typo3.org/m/typo3/reference-coreapi/14.3/en-us/Administration/Installation/ClassicMode/TarballZip.html>`_
und die auch klassisch benötigte
`composer.json einer Extension
<https://docs.typo3.org/permalink/t3coreapi:ext-composer-json-classic-compatible>`_.

.. _installation-requirements:

Voraussetzungen
===============

Composer unterstützt TYPO3 :literal:`^13.4.12 || ^14.3` und PHP
:literal:`^8.2`. Core 13.4.12 ist das erste 13.4-Release, dessen
:literal:`RequestFactory::request()` das von der geschützten Factory benötigte
Argument :literal:`$context` annimmt. Diese Bereiche und die klassischen
Metadaten weiter unten gelten für den noch nicht veröffentlichten
main-Branch. Das veröffentlichte Release 0.1.4 verlangt TYPO3
:literal:`^13.4.36 || ^14.3.8` (klassische Metadaten 13.4.36–14.3.99), und
seine Laufzeitprüfung lehnt ältere Core-Patch-Releases ab; siehe
:ref:`compatibility-releases`. PHP muss zusätzlich die Anforderungen des
eingesetzten Core erfüllen. Kompatible Updates innerhalb dieser Bereiche benötigen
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
    * - :literal:`^8.2`
      - :literal:`^3.0.2`
      - :literal:`^3.1`

Diese Untergrenzen stellen die benötigten Transport-APIs bereit. Composer
muss einen kompatiblen vollständigen Dependency-Graph innerhalb der
unterstützten Hauptversionen auflösen. Jede Transfer-Lease darf höchstens
ein natives Handle erzeugen. Verdeckte SDK-Wiederholungen können die
Policyprüfung pro Versuch dadurch nicht umgehen.

Die festen Core-/SDK-Fixtures dokumentieren reproduzierbare Prüfungen mit
konkreten Versionen. Sie begrenzen nicht die installierbaren Dependencies.
Die aktuellen Kompatibilitätsprüfungen stehen unter
:ref:`verification-semantic-support`.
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

:literal:`config-check` prüft das Schema und meldet die Policyrevision.
:literal:`doctor` prüft den Modus, die Registry, die Versionen von Core und
SDK, die cURL-Fähigkeiten und die Proxyeinstellungen. Beide Befehle senden
kein HTTP an ein Ziel. Der Exitcode 0 von :literal:`doctor` bestätigt den
unterstützten geschützten Modus. Der Exitcode 2 kennzeichnet einen
ausdrücklich ungeschützten Modus; der Exitcode 3 eine ungültige
Konfiguration, einen konfigurierten Proxy oder eine nicht unterstützte
Fähigkeit. Alle Befehle, Argumente und Exitcodes beschreibt
:ref:`operations-cli`.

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

Nach Aktivierung ist zunächst ein kontrolliertes öffentliches Ziel zu prüfen,
dann ein verbotenes internes Ziel mit unveränderten TCP-/HTTP-Zählern am Ziel.
Die Projektprüfung muss den tatsächlich verwendeten RequestFactory- oder
gebundenen Client aufrufen. Ein erfolgreicher Diagnosebefehl beweist keinen
beliebigen SDK-Pfad.

.. _installation-update:

Updates und Deinstallation
==========================

Der Dependency-Lock des Projekts wird innerhalb der unterstützten Bereiche
aktualisiert. Ein kompatibles Patch- oder Minor-Update benötigt keine neue
Extension-Version. Änderungen an Extension und Adressregeln werden geprüft,
wenn diese Komponenten aktualisiert werden.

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
aktivierter Option zum Überschreiben der vorhandenen Extension. Danach die
Caches neu aufbauen und die Diagnose wie unter :ref:`installation-classic`
ausführen.

Nach jeder Policy- oder Paketänderung sind Caches neu aufzubauen und
langlebige Worker neu zu starten. Bereits erzeugte Clients behalten ihren
unveränderlichen Konfigurationsstand bis zum Austausch.

Vor einer Deinstallation müssen gebundene Clients und Service-Aliases im
Projekt angepasst werden. Nach Deaktivierung entfällt die zusätzliche
Kontrolle des TYPO3-HTTP-Pfads. Deployment- und Rollback-Schritte stehen unter
:ref:`operations-rollout` und :ref:`operations-rollback`.

.. toctree::
    :maxdepth: 1

    Compatibility
