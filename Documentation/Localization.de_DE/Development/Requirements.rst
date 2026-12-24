.. _development-requirements:

========================================
Anforderungen und Sicherheitsinvarianten
========================================

Dieses Kapitel verbindet den ursprünglichen Entwurf mit dem heutigen
Ein-Extension-Paket. Die Originaltexte, Statusangaben und Messungen bleiben
in der unveränderten Git-Historie; diese Übersicht erklärt die aktuellen
Zusagen und den Aufbau der Tests. Die historischen IDs bedeuten nicht, dass
alle 84 alten Szenarien mit dem heutigen Quellstand erneut erfolgreich
gelaufen sind. Aktuelle Läufe und der jeweils geprüfte Quellstand stehen
unter :ref:`verification-report` und :ref:`assessment-reconciliation`.

Der Entwurf enthält acht Invarianten, 45 IDs HG-001–HG-045 und
84 Szenarien T001–T084 (74 P0, zehn P1). HG-006 entspricht heute einem
frameworkunabhängigen Kern innerhalb einer Extension; die aktualisierte
Verpackungsentscheidung steht unter :ref:`decision-single-extension`.

.. _development-requirements-invariants:

Aktuelle Sicherheitszusagen
===========================

* **INV-01:** Jede Verbindung nutzt ausschließlich die geprüften IPs des
  aktuellen Plans.
* **INV-02:** Der Plan ist an Schema, Host, Port, Methode, Endpunktprofil und
  Policyrevision gebunden; jede Änderung macht ihn ungültig.
* **INV-03:** Bei ungültigen Zielen, fehlenden IP-Adressen oder unsicheren
  Laufzeitbedingungen schlägt die Anfrage im Modus :literal:`enforce` fehl,
  bevor das Ziel kontaktiert wird.
* **INV-04:** Interne Freigaben benötigen einen ausdrücklich gebundenen Client
  und Endpunkt.
* **INV-05:** Redirects und Retries werden erneut geprüft; eine URL ist keine
  dauerhafte Freigabe.
* **INV-06:** Policyregeln wirken gemeinsam; Sperren haben Vorrang vor
  Freigaben.
* **INV-07:** Freigaben, Pins und Verbindungen dürfen keine Grenze zwischen
  Anfragen, Clients oder Policys überschreiten.
* **INV-08:** Für ungeschützte Modi und nicht integrierte Pfade wird kein
  Schutz zugesagt.

.. _development-requirements-ids:

Übersicht der ursprünglichen IDs
================================

Kurzthemen und Zuordnung stammen aus dem unveränderten
Anforderungsverzeichnis. Die Spalte mit den Szenarien übernimmt dessen
Zuordnung ohne neue Statusangaben.

.. list-table:: Ursprüngliche HG-/T-Zuordnung
    :header-rows: 1

    * - Anforderungs-ID und Kurzthema
      - Ursprüngliche Szenarien
    * - HG-001: Erweiterungspunkt für ausgehendes HTTP
      - T001
    * - HG-002: Guard vor jedem nativen Senden
      - T002, T003, T004, T083
    * - HG-003: Enforce und sichere Ablehnung als Standard
      - T005, T006
    * - HG-004: Keine impliziten internen Freigaben
      - T005
    * - HG-005: Getrennte unterstützte Core-Ziele
      - T001, T041, T082
    * - HG-006: Frameworkunabhängiger eingebetteter Kern
      - T007
    * - HG-007: Gemeinsame strenge URL-Normalisierung
      - T008, T010
    * - HG-008: Mehrdeutige Ziele und andere Protokolle als HTTP ablehnen
      - T009, T010, T011, T012
    * - HG-009: Effektive Authority binden
      - T004, T013
    * - HG-010: Binäre Adressklassifikation
      - T014, T015, T016, T020
    * - HG-011: Adressbereiche für besondere Zwecke sperren
      - T014, T015, T017, T018, T019, T020
    * - HG-012: Vorrang der CIDR-Sperren des Betreibers
      - T021
    * - HG-013: Jeden A-/AAAA-Kandidaten prüfen
      - T022, T023, T028
    * - HG-014: Verifizierte Auflösung verlangen
      - T024, T025, T026, T027
    * - HG-015: Nur geprüfte Verbindungspläne verwenden
      - T026, T027, T029, T030, T033, T084
    * - HG-016: Vollständige erlaubte Adressmenge pinnen
      - T030, T031, T032
    * - HG-017: Endpunkt und Client ausdrücklich binden
      - T025, T027, T034, T035, T036, T037, T038, T081
    * - HG-018: Keine nutzergesteuerten Freigaben
      - T034, T035, T036
    * - HG-019: Core- und Endpunktregeln gelten gemeinsam
      - T002, T004, T021, T039, T083
    * - HG-020: Unsichere Transportoptionen ablehnen
      - T040, T041
    * - HG-021: Kontrollierte cURL-Fähigkeiten
      - T042
    * - HG-022: Proxyrouten erkennen und ablehnen
      - T043, T044
    * - HG-023: Jeden Redirect neu prüfen
      - T045, T046, T048, T049, T051, T081
    * - HG-024: Zugangsdaten bei Redirects beschränken
      - T046, T047, T048, T050
    * - HG-025: Retries neu prüfen ohne implizites Budget
      - T052
    * - HG-026: DNS- und Verbindungscaches isolieren
      - T053, T054, T055, T084
    * - HG-027: Zwischenspeichern geprüfter DNS-Antworten begrenzen
      - T056, T057
    * - HG-028: Allgemeinen Streaming-Fallback ablehnen
      - T058
    * - HG-029: Streaming nur über einen ausdrücklich integrierten Adapter
      - T059, T060
    * - HG-030: Abbruch und Bereinigung
      - T060, T061
    * - HG-031: Typisierte synchrone und asynchrone Fehler
      - T062
    * - HG-032: Bereinigte und begrenzte Protokollierung
      - T063, T064
    * - HG-033: Observe-/Disabled-Grenzen anzeigen
      - T065, T066
    * - HG-034: Offline-Diagnose
      - T067
    * - HG-035: URL-Prüfung erteilt keine wiederverwendbare Freigabe
      - T068
    * - HG-036: Vault ausdrücklich extern integrieren
      - T069, T070
    * - HG-037: Externe Vault-Semantik erhalten
      - T059, T060, T070, T071, T072
    * - HG-038: Alte Allowlists geben keinen globalen Zugriff
      - T039, T073
    * - HG-039: Nachweis am Ziel, dass kein Kontakt stattfindet
      - T074
    * - HG-040: Parallelität und langlebige Worker isolieren
      - T053, T054, T075
    * - HG-041: Gemeinsamer Korpus mit klarem Integrationsumfang
      - T074, T076
    * - HG-042: Ungeschützte Pfade benennen
      - T003, T006, T077
    * - HG-043: Ausdrückliche versionierte Migration
      - T038, T066, T073, T080
    * - HG-044: Zeit- und Speichergrenzen dokumentieren
      - T028, T057, T078, T079, T082
    * - HG-045: Reproduzierbare und geprüfte Regressionstests
      - T076, T080

.. _development-requirements-tests:

Heutige Test- und Build-Einstiegspunkte
=======================================

Die Gruppen decken alle ursprünglichen Szenario-IDs ab und nennen die
heutigen Tests zu denselben Themen. Ergebnisse von Unit-, echten Core-, Wire-,
Mutations- und Performance-Tests bleiben getrennt; ein Dateiname belegt keinen
Lauf.
Die folgenden kurzen Testnamen beziehen sich auf :file:`Tests/Unit/`,
:file:`Tests/HttpGuard/Unit/Policy/` beziehungsweise
:file:`Tests/HttpGuard/Unit/Transport/`; die Dateinamen enden auf .php.

* T001–T007: CoreStackProviderContractTest, RequestFactoryAbiContractTest,
  GuardConfigurationBoundaryContractTest; echte Core-Pfade unter
  :file:`Tests/Functional/`, Vorbereitung unter :file:`Build/Fixtures/`.
* T008–T021: TargetAuthorityBoundaryContractTest,
  CidrMembershipBoundaryContractTest und AddressRulesBoundaryContractTest.
* T022–T033: ResolverAnswerBoundaryContractTest und
  PolicyPlanBoundaryContractTest; tatsächliches DNS und Pinning unter
  :file:`Tests/HttpGuard/Integration/DnsPolicyTransportTest.php`.
* T034–T044: ClientFactoryContractTest, OptionSanitizerContractTest und
  MiddlewareRegistryContractTest; native Options-/Proxygrenzen unter
  :file:`Tests/HttpGuard/Integration/ProductionTransportTest.php`.
* T045–T057: InvocationLifecycleTest und ResolverResidualCacheContractTest;
  Redirects, Retries und Isolation in ProductionTransportTest.php.
* T058–T064: TransferLeaseLifecycleContractTest,
  TransferLeaseRuntimeBoundaryContractTest und DecisionReporterContractTest.
  Die Vault-Anteile von T059–T061 sind nur durch externe historische Läufe
  belegt.
* T065–T073: DiagnosticsContractTest, CommandContractTest,
  ManagedAuthenticationContractTest und
  :file:`Tests/Functional/mode-bootstrap.php`. T070–T072 benötigen Vault;
  Kerntests ersetzen dessen vollständige Suite nicht.
* T074–T077: Integrationstests, die das Ausbleiben von Kontakten am Ziel und
  das Verhalten bei Parallelität prüfen, und der versionierte Korpus unter
  :file:`Resources/Private/HttpGuard/data/`. Der Vault-Teil von T076 bleibt
  historisch; T077 beschreibt Pfade, die der Guard nicht abdeckt.
* T078–T084: WireDnsQueryTest, ManagedAuthenticationContractTest und
  CoreStackProviderContractTest; Policy-Benchmark unter
  :file:`Build/Scripts/benchmark-policy.php`, Mutation über
  :file:`infection.native.json5` und :file:`.github/workflows/verification.yml`.

Die benannte Policy-Messung der CI zu T079 steht unter
:ref:`assessment-reconciliation`. Sie ist keine End-to-End-HTTP-Messung.
Historische gezielte Mutanten und globale Infection-MSI-Werte sind getrennte
Nachweise. Das optionale Vault-Beispiel unter :ref:`api-vault` ist kein
Bestandteil der produktiven Extension und belegt kein neu ausgeführtes
Release des externen Projekts.

Gepflegte Berichte mit Quellenbezug liegen unter
:file:`Build/Reports/Assessment/completion/reconciliation.json`; aktuelle
Tests unter :file:`Tests/`, Werkzeuge unter :file:`Build/`. Diese
Entwicklungsdateien sind keine Laufzeitabhängigkeiten des TER-Pakets.

.. _development-requirements-sources:

Unveränderte historische Quellen
================================

Die 28 ursprünglichen Spezifikationsdateien und Rohbelege bleiben am
Commit :literal:`3f929ae8794ca04ab3dd25627e94d601a2db23e0` sowie im
geprüften externen Quellarchiv erhalten (SHA-256 unten). Dieses Handbuch
übernimmt weder widersprüchliche alte API-Entwürfe noch frühere
Erfolgsmeldungen.

* `Originalspezifikationen und vorgeschlagene ADRs
  <https://github.com/lufox-digital/typo3_http_guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/specification/README.md>`_
* `Ursprüngliches Anforderungsverzeichnis mit der vollständigen Zuordnung
  (45 Anforderungen, 84 Szenarien)
  <https://github.com/lufox-digital/typo3_http_guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/verification/requirements-and-tests.md>`_

:literal:`2e417da29df5348e284a93f1db96b2a067426dc5ce4e7ee74f978375d6eb34c9`
