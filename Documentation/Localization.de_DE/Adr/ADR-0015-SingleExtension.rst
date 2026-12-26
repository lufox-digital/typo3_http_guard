.. _decision-single-extension:
.. _adr-0015:

=======================================
ADR-0015: Eine installierbare Extension
=======================================

:Status: Angenommen
:Datum: 2026-10-09
:Ablösung: ADR-0002, Paket- und Veröffentlichungsvorschlag

.. _decision-single-extension-context:

Anlass
======

Die Extension soll alle Laufzeitkomponenten und ihr vollständiges Handbuch
enthalten und sich in klassischen TYPO3-Projekten ohne Composer-Aufruf
installieren lassen. Ein zusätzlich erforderliches Bibliothekspaket würde
diesen Installationsweg von einer eigenen Verwaltung der Abhängigkeiten
abhängig machen. Die Trennung zwischen Policy- und Transportcode auf der einen
und TYPO3-Integration auf der anderen Seite bleibt für isolierte Tests und die
Entwicklung von Adaptern nötig.

.. _decision-single-extension-choice:

Entscheidung
============

Geliefert wird eine einzige TYPO3-Extension,
:literal:`netresearch/nr-http-guard`, mit dem Schlüssel
:literal:`nr_http_guard`. Der Sicherheitskern liegt unter
:file:`Classes/HttpGuard/`, seine Laufzeitdaten unter
:file:`Resources/Private/HttpGuard/data/`. Die öffentlichen PHP-Namespaces
und APIs bleiben erhalten. TYPO3 registriert beide Produktionsnamespaces
aus den mitgelieferten PSR-4-Metadaten.

Die Extension enthält keine zweite Vendor-Kopie. Klassische Projekte nutzen
die Dependencies des offiziellen Core-Archivs; Composer-Projekte ihre
Projekt-Locks. Die Produktionsconstraints verwenden semantische Bereiche
mit ausdrücklichen Untergrenzen und Hauptversionen. Laufzeitprüfungen
kontrollieren die echte Elternklasse, SDK-Fähigkeiten und Middleware-Struktur.
Eine Factory über das öffentliche cURL-Interface begrenzt jede Lease auf
höchstens einen Aufruf der delegierten Factory, unabhängig von privaten
SDK-Wiederholungszählern.
Feste Core-/SDK-Fixtures bleiben reproduzierbare Teststände. Die aktuell
geprüften offiziellen Core-Archive liefern den Guzzle-8-Graphen.

Das vollständige Handbuch, die Anforderungsübersicht und die angenommenen
Entscheidungen liegen unter :file:`Documentation/`; gepflegte Tests und
Build-Werkzeuge unter :file:`Tests/` und :file:`Build/`. Die nummerierten
historischen ADRs stehen weiterhin unter :ref:`adr-index`. Originale
Markdown-Spezifikationen, Rohprotokolle und das optionale fremde Vault-Overlay
bleiben in unveränderter Git-Historie und einem geprüften externen Archiv
erhalten. Sie bilden kein weiteres installierbares Paket.
Original-IDs und heutige Zuordnung stehen
unter :ref:`development-requirements`.

Die umgesetzte Prüfung an der öffentlichen RequestFactory des Core, das
kontrollierte DNS-Wire-Backend und die nur einmal verwendbare SDK-Factory
werden in :ref:`adr-0016`, :ref:`adr-0017` und :ref:`adr-0018` begründet.

.. _adr-0015-alternatives:

Betrachtete Alternativen
========================

Die in :ref:`adr-0002` vorgeschlagenen separaten Bibliotheks- und
Adapterpakete müssten in klassischen TYPO3-Projekten zusätzlich installiert und
gepflegt werden. Die einzelne Extension ermöglicht den gewünschten
Installationsweg über das TER und behält die interne Trennung zwischen
Sicherheitskern und Adapter bei. Eine weitere Vendor-Kopie würde die
Dependencies des Core duplizieren, und es wäre unklar, wer sie pflegt; die
Extension nutzt die Dependencies des installierten Core.

.. _decision-single-extension-consequences:

Folgen
======

Die Ladepfade zur Laufzeit und die Testkonfigurationen ändern sich, die
Policyregeln und APIs bleiben unverändert. Der zusätzliche Matrixeintrag für
die klassische Installation erweitert nur den reproduzierbaren Prüfumfang.
Kompatible Patch- und Minor-Updates innerhalb der semantischen Versionsbereiche
benötigen keine neue Extension-Version. Echte API-Inkompatibilitäten und nicht
unterstützte Hauptversionen werden abgelehnt (fail closed). Native
Matrixeinträge der CI mit festen und mit frei aufgelösten Versionen prüfen
Core-, Wire- und mutationsrelevantes Verhalten. Jeder aufgezeichnete Lauf gilt
nur für seinen Quellstand und Dependency-Lock.

Das Paket ist eine Extension unter GPL-2.0-or-later und enthält die
MIT-Hinweise des eingebetteten Kerns. Der interne, vom Framework unabhängige
Aufbau erlaubt getrennte Tests des Kerns, verspricht aber kein zweites
veröffentlichtes Composer-Paket. Alpha-Version **0.1.1 ist auf TER und
Packagist veröffentlicht**, mit einem importierbaren Extension-ZIP. Das belegt
weder einen Pilotbetrieb bei einem Betreiber noch die Bereitstellung des
historischen nr-vault-Referenzpatches. In der Alpha-Phase sind Entwicklung und
Merges nach wiederholter unabhängiger Prüfung und erfolgreichen einschlägigen
Prüfungen ohne zusätzliche menschliche Freigabe zulässig.
