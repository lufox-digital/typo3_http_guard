.. _admin-guide:

========================
Administrationsleitfaden
========================

Dieser Leitfaden richtet sich an Administratorinnen und Administratoren,
DevOps-Teams und Sicherheitsverantwortliche, die HTTP Guard in einer
TYPO3-Installation betreiben. Er führt von der ersten Installation bis
zum Durchsetzungsmodus, erklärt die Konfiguration aller
sicherheitsrelevanten Optionen, zeigt die Auswertung ausgehender
Verbindungen anhand der Entscheidungsdaten und nennt die Stolperfallen,
die im Betrieb wichtig sind. Die Befehle und Ausgaben wurden mit HTTP
Guard 0.1.4 erzeugt.

.. list-table:: Kapitel des Administrationsleitfadens
    :header-rows: 1
    :widths: 35 65

    * - Kapitel
      - Beantwortete Frage
    * - :ref:`admin-setup`
      - Wie führe ich HTTP Guard schrittweise ein, ohne bestehende
        Integrationen zu unterbrechen?
    * - :ref:`admin-configuration`
      - Welche Werte sollten die sicherheitsrelevanten Optionen haben und
        warum?
    * - :ref:`admin-auditing`
      - Wohin gehen die Entscheidungsereignisse, was enthalten sie und
        wie werte ich sie aus?
    * - :ref:`admin-pitfalls`
      - Worauf muss ich achten, und wie sieht eine Checkliste für die
        Inbetriebnahme aus?
    * - :ref:`admin-incident`
      - Was tue ich, wenn die Ablehnungen plötzlich zunehmen?

.. _admin-guide-capabilities:

Was die Extension für den Betrieb leistet
=========================================

*   Sie bewertet jede geschützte ausgehende HTTP-Anfrage und lehnt
    Anfragen an interne Adressen, an Adressen besonderer Netze und an
    Metadatenadressen ab.
*   Sie schreibt ein bereinigtes Entscheidungsereignis mit einem stabilen
    Ursachencode in das Logging-Framework von TYPO3.
*   Sie stellt vier Diagnosebefehle bereit, die keine HTTP-Anfrage
    senden; siehe :ref:`operations-cli`.
*   Sie verhält sich im Fehlerfall ablehnend (fail closed): Eine
    ungültige Policy oder eine nicht unterstützte Laufzeitumgebung führt
    zur Ablehnung von Anfragen und nicht zu ungeschütztem Versand.

.. _admin-guide-limits:

Was die Extension nicht leistet
===============================

Diese Grenzen gehören in das Betriebskonzept, damit sich niemand auf eine
Funktion verlässt, die es nicht gibt:

*   Sie hat kein Backend-Modul, kein Dashboard und keinen Bericht.
    Policies sind PHP-Konfiguration; Auswertungen erfolgen anhand der
    Logdaten.
*   Sie speichert keine Statistiken. Zähler existieren nur im Speicher
    eines PHP-Prozesses; siehe :ref:`operations-events-counters`.
*   Sie unterstützt keine HTTP-Proxys. Ein Proxy in der Umgebung lässt
    geschützte Anfragen fehlschlagen.
*   Sie erfasst keine Verbindungen, die den HTTP-Client von TYPO3
    umgehen, und keine anderen Protokolle als HTTP und HTTPS; siehe
    :ref:`security-coverage`.
*   Sie ersetzt weder eine Netzwerk-Firewall noch Egress-Filter noch
    eine Netzsegmentierung. Sie wird zusätzlich dazu eingesetzt.
*   Die Version 0.1.4 ist eine Alpha-Version zur Evaluierung. Weder eine
    unabhängige menschliche Sicherheitsprüfung noch ein Pilotbetrieb bei
    einem Betreiber werden behauptet; siehe :ref:`security-alpha`.

.. toctree::
    :maxdepth: 1

    Setup
    SecureConfiguration
    Auditing
    Pitfalls
    IncidentResponse
