.. _connections-ssh:

===================================================
SFTP und SSH-Befehle über einen geschützten Socket
===================================================

HTTP Guard liefert keine SSH-Implementierung. Für SFTP und entfernte Befehle
stellt die Extension die Verbindung bereit: einen TCP-Stream zu einer
freigegebenen Adresse eines :literal:`ssh`- oder :literal:`sftp`-Profils und
die im Profil festgelegten Host-Schlüssel des Servers. Den Rest übernimmt
eine SSH-Bibliothek, die auf einem bereits geöffneten Stream arbeiten kann.
`phpseclib <https://github.com/phpseclib/phpseclib>`__ 3 ist eine solche
Bibliothek; sie ist keine Abhängigkeit dieser Extension und muss im Projekt
selbst eingebunden werden, wenn sie genutzt wird.

.. _connections-ssh-phpseclib:

SFTP mit phpseclib 3
====================

Der folgende Service nutzt das Profil :literal:`erp-archive` aus
:ref:`connections-configuration-example`:

.. literalinclude:: _ErpArchive.php
    :language: php
    :caption: Classes/Service/ErpArchive.php in einem Sitepackage

Die Reihenfolge der Aufrufe ist die Sicherheitseigenschaft:

1.  :php:`openSocket()` löst den Host auf, prüft jede Adresse und verbindet.
    An phpseclib wird der **Stream** übergeben, nie der Hostname: Mit einem
    Hostnamen würde phpseclib eine eigene, ungeschützte Verbindung öffnen.
2.  :php:`getServerPublicHostKey()` führt den Schlüsselaustausch aus und
    lässt phpseclib prüfen, dass der Server den privaten Schlüssel besitzt.
    phpseclib führt diese Prüfung nur in dieser Methode aus, und
    :php:`login()` ruft sie nicht auf. Ohne den Aufruf ist der Server
    überhaupt nicht authentifiziert.
3.  :php:`assertHostKey()` vergleicht diesen Schlüssel mit den im Profil
    festgelegten Schlüsseln. Bei einer Abweichung schließt die Methode den
    Stream und wirft; bis dahin wurde kein Zugangsdatum gesendet.
4.  Erst danach folgt :php:`login()`.

Entfernte Befehle folgen denselben Schritten mit
:php:`phpseclib3\Net\SSH2` und :php:`exec()` statt :php:`SFTP` und
:php:`put()`.

Diese Abfolge ergibt sich aus dem Lesen der Quellen von phpseclib 3.0. Sie
wurde in der Entwicklungsumgebung dieser Extension nicht gegen einen
SSH-Server ausgeführt; vor dem Einsatz ist sie gegen den eigenen Server zu
testen.

.. _connections-ssh-host-keys:

Host-Schlüssel
==============

Ein Profil für :literal:`ssh` oder :literal:`sftp` muss mindestens einen
öffentlichen Schlüssel des Servers festlegen. Es gibt kein Vertrauen beim
ersten Kontakt und keine known-hosts-Datei: Ein Server mit einem anderen
Schlüssel wird abgelehnt, bis die Konfiguration geändert ist.

Der Schlüssel kommt vom Betreiber des Servers, oder er wird vom Server
gelesen und über einen zweiten Kanal bestätigt:

.. code-block:: bash
    :caption: Host-Schlüssel lesen und Fingerabdruck zum Vergleich anzeigen

    ssh-keyscan -t ed25519 archive.erp.internal.example > hostkey.txt
    ssh-keygen -lf hostkey.txt

Ein über das Netz gelesener Schlüssel ist nur so vertrauenswürdig wie dieser
Netzwerkpfad. Der Fingerabdruck ist mit dem zu vergleichen, den der
Betreiber nennt, bevor der Schlüssel konfiguriert wird. Als Eintrag dienen
Schlüsseltyp und base64-Wert der Zeile, ohne den führenden Hostnamen.

:literal:`http-guard:connection-check` gibt die SHA-256-Fingerabdrücke der
festgelegten Schlüssel in der Schreibweise von :literal:`ssh-keygen -l` aus,
sodass ein Review sie vergleichen kann, ohne die Schlüssel zu dekodieren.

Für einen Schlüsselwechsel werden alter und neuer Schlüssel gemeinsam
festgelegt und ausgerollt; nach der Umstellung des Servers wird der alte
Schlüssel entfernt. Ein Profil nimmt bis zu acht Schlüssel an. Zertifikate
einer SSH-Zertifizierungsstelle werden nicht unterstützt.

.. _connections-ssh-scope:

Was der Guard schützt und was nicht
===================================

Der Guard schützt das Ziel der Verbindung:

*   Nur Host und Port des Profils sind erreichbar. Der Host wird vom
    kontrollierten Resolver aufgelöst, und jede Adresse muss in den Netzen
    des Profils liegen; Betreiber-Sperren und die festen Adresssperren
    gelten.
*   Im Modus :literal:`enforce` wird der Stream zu einem freigegebenen
    IP-Literal verbunden, und die verbundene Gegenstelle wird geprüft,
    bevor der Stream zurückgegeben wird.
*   Ablauf, Entscheidungsereignisse und der Diagnosebefehl funktionieren
    wie bei den anderen Verbindungsarten.
*   Das Profil muss Host-Schlüssel tragen, und der Vergleich steht als ein
    Aufruf bereit.

Er schützt nicht, was auf dem Stream geschieht:

*   Der Guard kann den Code nicht zwingen, :php:`getServerPublicHostKey()`
    und :php:`assertHostKey()` vor :php:`login()` aufzurufen. Ohne sie kann
    sich eine Maschine, die auf der freigegebenen Adresse antwortet, oder
    jeder auf dem Netzwerkpfad als Server ausgeben und erhält Passwörter
    und die Sitzung.
*   Schlüsselaustausch, Chiffren, Authentifizierung und Kanäle gehören der
    Bibliothek. Sie ist aktuell zu halten.
*   Ein an :php:`exec()` übergebener Befehl wird von einer Shell auf dem
    Server interpretiert. Er darf nie aus nicht vertrauenswürdiger Eingabe
    gebaut werden; übergeben werden feste Befehle und geprüfte Argumente.
*   SFTP-Pfade reicht die Bibliothek an den Server weiter. Die Pfadregeln
    des FTP-Clients aus :ref:`connections-usage-paths` gelten nicht; Namen
    sind selbst zu prüfen.
*   Eine SSH-Sitzung kann weitergeleitete Verbindungen vom Server zu
    anderen Hosts öffnen. Der Guard sieht sie nicht. Weiterleitung oder
    eine Shell dürfen nicht für nicht vertrauenswürdige Eingabe erreichbar
    sein.
*   Private Schlüssel und Passwörter speichert und lädt der aufrufende
    Code. Sie gehören nicht in die Policy-Konfiguration.
*   Lese- und Schreib-Timeouts nach dem Verbindungsaufbau gehören der
    Bibliothek, bei phpseclib beispielsweise :php:`setTimeout()`.

.. _connections-ssh-other:

Andere SSH- und FTP-Bibliotheken
================================

*   **PHPs SSH2-Extension:** :php:`ssh2_connect()` nimmt Host und Port und
    öffnet eine eigene Verbindung. Die Funktion kann den geschützten Stream
    nicht übernehmen, eine Verbindung damit läuft also nicht durch den
    Guard.
*   **cURL mit** :literal:`sftp://` **oder** :literal:`scp://`: wird von
    dieser Extension nicht angeboten. Die Bindung an einen Host-Schlüssel
    hängt vom SSH-Backend ab, mit dem cURL gebaut wurde; siehe
    :ref:`adr-0019`.
*   **PHPs FTP-Extension:** öffnet ebenfalls eine eigene Verbindung.
    Stattdessen ist der Client für Dateiübertragungen aus
    :ref:`connections-usage-files` zu verwenden.

Eine Bibliothek ist geeignet, wenn sie eine geöffnete Stream-Ressource
annimmt und den öffentlichen Host-Schlüssel des Servers vor der
Authentifizierung meldet.
