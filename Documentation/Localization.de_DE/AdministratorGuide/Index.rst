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
die im Betrieb wichtig sind. Alle Befehle des Leitfadens wurden zuletzt
am 24. Dezember 2026 mit dem Code des Commits :literal:`e8ffb14`
ausgeführt, unter TYPO3 13.4.42 mit Guzzle 7.19.1 und unter TYPO3 14.3.14
mit Guzzle 8.8.1, mit gleichen Ergebnissen.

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
    Anfragen an interne Adressen, an Adressen für besondere Zwecke und an
    Metadatenadressen ab.
*   Sie stellt dem Code eines Projekts einen Client für FTP, FTPS, SSH, TCP
    und TLS bereit, der sich nur für ein konfiguriertes Verbindungsprofil
    verbindet; siehe :ref:`connections`.
*   Sie schreibt ein bereinigtes Entscheidungsereignis mit einem stabilen
    Ursachencode in das Logging-Framework von TYPO3.
*   Sie stellt fünf Diagnosebefehle bereit, die keine Anfrage senden und
    keine Verbindung zu einem Ziel öffnen; siehe :ref:`operations-cli`.
*   Ihr Backend-Modul zeigt Administratoren, welche Anfragen gegen die Policy
    verstießen und welche Extension sie gesendet hat, sobald die Aufzeichnung
    eingeschaltet ist; siehe :ref:`control-center`.
*   Sie lehnt im Fehlerfall ab (fail closed): Bei einer ungültigen Policy
    oder einer nicht unterstützten Laufzeitumgebung werden Anfragen
    abgelehnt und nicht ungeschützt gesendet.

.. _admin-guide-limits:

Was die Extension nicht leistet
===============================

Diese Grenzen gehören in das Betriebskonzept, damit sich niemand auf eine
Funktion verlässt, die es nicht gibt:

*   Ihre Policy lässt sich nicht im Backend ändern. Sie ist PHP-Konfiguration,
    und das Modul zeigt nur an. Im Backend einstellbar ist allein die
    Aufzeichnung der Schaltzentrale; siehe :ref:`control-center-settings`.
*   Sie hat weder ein Dashboard-Widget noch einen Metrik-Endpunkt. Ein
    Monitoringsystem wertet das Entscheidungsprotokoll aus; siehe
    :ref:`admin-auditing`.
*   Sie unterstützt keine HTTP-Proxys. Ein Proxy in der Umgebung lässt
    geschützte Anfragen fehlschlagen.
*   Sie erfasst keine Verbindungen, die den HTTP-Client von TYPO3 und die
    Clients von HTTP Guard umgehen, zum Beispiel für E-Mail und Datenbanken
    oder aus dem FTP-Code einer anderen Bibliothek; siehe
    :ref:`security-coverage`.
*   Sie ersetzt weder eine Netzwerk-Firewall noch Egress-Filter noch
    eine Netzsegmentierung. Sie wird zusätzlich dazu eingesetzt.
*   Version 0.1.5 ist eine Alpha-Version zur Evaluierung. Weder eine
    unabhängige menschliche Sicherheitsprüfung noch ein Pilotbetrieb bei
    einem Betreiber ist abgeschlossen; siehe :ref:`security-alpha`.

.. toctree::
    :maxdepth: 1

    Setup
    SecureConfiguration
    Auditing
    Pitfalls
    IncidentResponse
