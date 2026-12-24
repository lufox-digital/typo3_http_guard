.. _connections:

===========================================================
Weitere ausgehende Verbindungen: FTP, FTPS, SSH und Sockets
===========================================================

HTTP Guard kann ausgehende Verbindungen, die kein HTTP sprechen, an dieselbe
Adresspolicy binden wie HTTP-Anfragen: Dateiübertragungen per FTP und FTPS
sowie TCP- oder TLS-Streams, die eigener Code oder eine SSH-Bibliothek für
SFTP, Befehle über SSH oder ein anderes Protokoll nutzt. Im Modus
:literal:`enforce`, dem Standard, löst der Guard den Host selbst auf, prüft
jede gefundene Adresse und öffnet die Verbindung nur zu einer freigegebenen
Adresse. Die anderen Modi melden nur das Ergebnis dieser Prüfung oder
lassen sie aus und verbinden über den Hostnamen; siehe
:ref:`connections-operations-modes`.

Diese Verbindungen gibt es **nur für konfigurierte Verbindungsprofile**. Eine
Installation ohne solche Profile verhält sich exakt wie zuvor. Versionen bis
0.1.5 kennen keine Verbindungsprofile und lehnen eine Policy mit dem Schlüssel
:literal:`connections` ab. Nichts in diesem Kapitel gilt für Verbindungen, die
Code selbst mit cURL, :php:`fsockopen()`, der FTP-Extension oder einer anderen
Bibliothek öffnet.

.. _connections-schemes:

Unterstützte Verbindungsarten
=============================

.. list-table:: Schemas eines Verbindungsprofils
    :header-rows: 1
    :widths: 16 18 66

    * - Schema
      - Client
      - Was der Guard tut
    * - :literal:`ftp`
      - Dateiübertragung
      - Steuerverbindung zu einer freigegebenen Adresse, passive
        Datenverbindung zur selben Adresse, geprüfte Pfade und
        Zugangsdaten. Nichts ist verschlüsselt: nur verwenden, wenn dem
        Netzwerkpfad vertraut wird.
    * - :literal:`ftpes`
      - Dateiübertragung
      - Wie :literal:`ftp`, mit explizitem TLS (AUTH TLS). Das Upgrade ist
        Pflicht und wird geprüft, bevor Zugangsdaten gesendet werden;
        Datenverbindungen sind verschlüsselt.
    * - :literal:`ftps`
      - Dateiübertragung
      - Wie :literal:`ftp`, mit implizitem TLS ab dem ersten Byte;
        Datenverbindungen sind verschlüsselt.
    * - :literal:`tcp`
      - Socket
      - TCP-Stream zu einer freigegebenen Adresse. Das Protokoll darauf
        liegt beim aufrufenden Code.
    * - :literal:`tls`
      - Socket
      - TCP-Stream zu einer freigegebenen Adresse mit abgeschlossenem
        Handshake in TLS 1.2 oder 1.3, geprüft gegen den konfigurierten
        Host.
    * - :literal:`ssh`, :literal:`sftp`
      - Socket
      - TCP-Stream zu einer freigegebenen Adresse für eine SSH-Bibliothek,
        zusammen mit den im Profil gepinnten Host-Schlüsseln des
        Servers. Beide Schemas verhalten sich gleich; das Schema
        wählen, das die Nutzung benennt.

.. _connections-differences:

Unterschiede zum HTTP-Pfad
==========================

*   Es gibt keinen automatischen Schutz und keinen Zugriff auf beliebige
    öffentliche Ziele. Der registrierte TYPO3-HTTP-Client wird automatisch
    geschützt; eine Nicht-HTTP-Verbindung ist nur geschützt, wenn der Code
    seinen Client von der HTTP-Guard-Factory bezieht.
*   Aufrufender Code nennt eine Profil-ID. Er kann weder Host noch Port
    noch URL übergeben.
*   Jede aufgelöste Adresse muss in den Netzen des Profils liegen, auch
    wenn der Host zu öffentlichen Adressen auflöst. Im Modus
    :literal:`enforce` wird eine Verbindung sonst abgelehnt; der Modus
    :literal:`observe` meldet sie nur.
*   Eine ID darf nur einmal vorkommen, als Verbindungsprofil oder als
    Endpunktprofil; sonst ist die Konfiguration ungültig. Ein
    Verbindungsprofil lässt sich nicht über
    :php:`EndpointClientFactoryInterface::forEndpoint()` verwenden, und ein
    Endpunktprofil liefert keinen Client für andere Verbindungen.

.. _connections-first-steps:

Erste Schritte
==============

1.  Administration: ein Verbindungsprofil anlegen, siehe
    :ref:`connections-configuration`.
2.  Administration: das Profil prüfen, ohne eine Verbindung zu öffnen:

    .. code-block:: bash
        :caption: Composer-Projekt; für klassische Projekte CLI-Pfad ersetzen

        vendor/bin/typo3 http-guard:connection-check erp-files

    Ausgabe und Exitcodes beschreibt :ref:`connections-operations`.
3.  Entwicklung:
    :php:`Netresearch\HttpGuard\ConnectionClientFactoryInterface` in einen
    Service injizieren und dort das Profil nennen, siehe
    :ref:`connections-usage`. SFTP und Befehle über SSH beschreibt
    :ref:`connections-ssh`.
4.  Eine erlaubte Operation und eine Ablehnung über den echten Codepfad
    testen, wie es :ref:`admin-setup-enforce` für HTTP-Anfragen beschreibt.

.. _connections-not-covered:

Nicht abgedeckt
===============

*   SFTP oder SCP über cURL, PHPs SSH2-Extension und PHPs FTP-Extension.
    Verbindungen damit laufen nicht durch den Guard.
*   Fertige Clients für SMTP, IMAP, LDAP, Datenbanken oder Redis. Eigener
    Code kann ein solches Protokoll über einen Socket mit :literal:`tcp` oder
    :literal:`tls` sprechen; für Befehle, Upgrades und Authentifizierung ist
    er dann selbst verantwortlich.
*   Proxys. Im Modus :literal:`enforce` wird jede Verbindungsart abgelehnt,
    solange eine der Variablen :literal:`http_proxy`,
    :literal:`https_proxy`, :literal:`all_proxy`, :literal:`no_proxy`,
    :literal:`ftp_proxy` oder :literal:`ftps_proxy`, in beliebiger Groß- und
    Kleinschreibung, in der Umgebung des Prozesses einen Wert hat.
*   Umbenennen, Anlegen von Verzeichnissen und atomare Uploads auf
    FTP-Servern.

IPv6-Adressen werden in der Konfiguration, in den cURL-Optionen und beim
Vergleich der verbundenen Adresse berücksichtigt; das prüfen Unit-Tests. Kein
Test der Entwicklungsumgebung hat eine Verbindung über IPv6 aufgebaut.
:ref:`adr-0019` beschreibt die Entscheidung, ihre Alternativen und ihre
Grenzen.

.. toctree::
    :maxdepth: 1

    Configuration
    Usage
    Ssh
    Operations
