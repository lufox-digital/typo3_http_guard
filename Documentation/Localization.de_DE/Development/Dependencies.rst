.. _dependency-report:

===================================
Abhängigkeiten und Sicherheitsstand
===================================

.. _dependency-report-current:

Gepatchte Core-Graphen
======================

Core 13.4.36 und 14.3.8 verlangen SVG-Sanitizer 1.0.0. Diese Version behebt
die drei aufgezeichneten SVG-Befunde. Bis November 2026 waren diese Patches
die Core-Untergrenzen. Der Composer-Bereich lautet jetzt
:literal:`^13.4.12 || ^14.3`. Core 13.4.12 ist das erste 13.4-Release, in dem
:literal:`RequestFactory::request()` vier Parameter hat; die geschützte
Factory benötigt diese Signatur. Wie bei anderen Lufox-Extensions ist der
Betreiber der Installation dafür verantwortlich, einen gepatchten Core
einzusetzen.
Die Extension nutzt, ersetzt oder verändert die Sanitizer-Abhängigkeit nicht.

In den vier dokumentierten vollständigen Core-/SDK-Graphen ist Sanitizer
1.0.0 installiert; das Audit meldet keine bekannten Sicherheitslücken.
Composer blockiert weiterhin Versionen mit bekannten Sicherheitslücken; die
aktuelle Fixture-Vorbereitung ignoriert keine Advisory-ID.
Die Produktions-Security-Jobs lösen getrennt den tatsächlichen Root-Graphen
für Core 13 und 14 auf. Sie prüfen die installierten APIs und erzeugen
je Graph Lock, Audit-JSON und CycloneDX-SBOM. Eine bekannte Sicherheitsmeldung
oder ein nicht erreichbarer Audit-Dienst lässt die Prüfung fehlschlagen.

Core 13 benötigt weiterhin das aufgegebene Upstream-Paket
:literal:`doctrine/annotations`. Die explizite Option
:literal:`--abandoned=report` zeigt diesen Wartungshinweis weiterhin an und
unterdrückt keine Sicherheitsmeldung. Beim damaligen Stand liefert das
Standard-Audit nur wegen dieses Hinweises den Exitcode 1; für Core 14 läuft
das Standard-Audit mit Exitcode 0 durch. Wartungsstatus und bekannte
Sicherheitslücken sind getrennte
Aussagen.

Die aktiven Fixture-Manifeste liegen unter :file:`Build/Fixtures/`. Seit
Dezember 2026 legen sie Core 13.4.42 und 14.3.14 mit Guzzle 7.19.1 und 8.8.1
fest: Sicherheitsmeldungen betreffen die beiden früheren Core-Versionen und
die damals verwendeten Guzzle-Versionen 7.15.5 und 8.2.0, und Composer
installiert sie nicht mehr. Die Ergebnisse auf dieser Seite gehören zu den
früheren Versionen.

Der dokumentierte Main-Security-Lauf `37964357280
<https://github.com/lufox-digital/typo3_http_guard/actions/runs/37964357280>`_
lief am Commit :literal:`e2e125f` für beide Produktionsgraphen erfolgreich
durch. Spätere Änderungen brauchen vor dem Merge neue einschlägige
Prüfergebnisse.

.. _dependency-report-composer:

Historische Graphen
===================

Der unveränderte
`Abhängigkeitsbericht am Commit 7a3a39b
<https://github.com/lufox-digital/typo3_http_guard/blob/7a3a39bbaa763eb876ff4c9cdc743b689c557590/docs/Abhaengigkeiten.md>`_
beschreibt Core 13.4.35 und 14.3.7 mit SVG-Sanitizer 0.22.0 und drei
Sicherheitsbefunden. Die anfangs 36 GitHub-Meldungen wiederholen dieselben
drei IDs in zwölf historischen Fixture-Locks. Manifeste und Locks bleiben
mit unveränderten Bytes, Originalpfaden und SHA256-Zuordnung in drei
gekennzeichneten ZIP-Archiven in der `Git-Historie
<https://github.com/lufox-digital/typo3_http_guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/evidence/packaging/composer-locks/README.md>`_
und im externen Quellarchiv erhalten. Sie sind keine Installationsquellen
und kein Audit der aktuellen Produktionsabhängigkeiten.

Die damaligen, eng begrenzten Testausnahmen erlaubten isolierte Core-Tests ohne
SVG-Verarbeitung. Sie belegen keine sichere SVG-Verarbeitung und gelten
nicht für eine aktuelle Produktionsinstallation.

.. _dependency-report-platform:

PHP, libcurl und Betriebssystem
===============================

Die libcurl-Untergrenze 7.59.0 ergibt sich daraus, dass
:literal:`CURLOPT_RESOLVE` erst ab dieser Version mehrere Adressen
unterstützt. Sie sagt nichts darüber aus, ob das Betriebssystem auf einem
sicheren Stand ist. Backports lassen sich nicht allein aus einer Versionsnummer
ablesen. PHP, libcurl, TLS-Bibliotheken und Betriebssystem müssen nach den
jeweiligen Herstellerhinweisen aktuell gehalten werden. Frühere Ubuntu-
und Alpine-Nachweise gelten nur für ihre tatsächlich aufgezeichneten
Paketrevisionen und Image-Digests.

.. _dependency-report-updates:

Updates
=======

Kompatible Updates des Transports lassen sich innerhalb der semantischen
Versionsbereiche ohne neue Extension-Version installieren. Die
:file:`composer.lock` des Projekts und die Sicherheitsupdates der Hersteller
aktuell halten.

In diesem Repository verwaltet Renovate die Composer- und Actions-Updates.
Core-/SDK- und Sicherheitsupdates benötigen eine Freigabe im
Renovate-Dashboard, einen Vergleich des Quellcodes und die betroffenen
Prüfungen; ihre automatische Übernahme ist abgeschaltet. Vier native
Matrixeinträge mit Core 13/14 und Guzzle 7/8 lösen bei Pull Requests und
wöchentlich die neuesten kompatiblen Versionen auf und prüfen sie. Feste
Matrixeinträge halten ihre reproduzierbaren Quellstände fest.

Neue Hauptversionen, Untergrenzen, Handler-APIs, Optionen oder Freigaben in
der Policy erfordern die einschlägigen Policy-, Wire-, Core- und
Mutationstests. Eine
erfolgreiche Composer-Auflösung allein belegt kein sicheres natives Senden.
Neue Adressdaten werden während der Entwicklung und für ein Release aus den
Primärquellen übernommen, geprüft und als versionierter Korpus ausgeliefert.
Beim Senden einer Anfrage lädt die Extension keine Sicherheitslisten aus dem
Internet nach. Der wöchentliche Security-Lauf vergleicht die
mitgelieferten IANA-Register mit den heutigen und schlägt fehl, wenn ein
Adressblock hinzugekommen, entfallen oder geändert ist.
