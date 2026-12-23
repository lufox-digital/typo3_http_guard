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

.. code-block:: php
    :caption: Classes/Service/ErpArchive.php in einem Sitepackage

    <?php

    declare(strict_types=1);

    namespace Vendor\SitePackage\Service;

    use InvalidArgumentException;
    use Netresearch\HttpGuard\ConnectionClientFactoryInterface;
    use phpseclib3\Crypt\PublicKeyLoader;
    use phpseclib3\Net\SFTP;

    final readonly class ErpArchive
    {
        public function __construct(private ConnectionClientFactoryInterface $connections) {}

        public function store(string $name, string $pdf): void
        {
            if (preg_match('/^[A-Za-z0-9_-]{1,64}\.pdf$/D', $name) !== 1) {
                throw new InvalidArgumentException('Unexpected archive file name.');
            }
            $sftp = null;
            // Der Guard löst den Host auf, prüft jede Adresse, verbindet und ruft den Callback auf.
            // Einen Socket liefert er nur, wenn der Schlüssel aus dem Callback im Profil gepinnt ist.
            // $socket behalten, solange $sftp genutzt wird.
            $socket = $this->connections->openSshSocket(
                'erp-archive',
                static function ($stream) use (&$sftp): string|false {
                    // phpseclib übernimmt den offenen Stream, statt selbst zu verbinden.
                    $sftp = new SFTP($stream);
                    $sftp->setTimeout(30);

                    // Führt den Schlüsselaustausch aus und prüft die Signatur des Servers. Zugangsdaten werden nicht gesendet.
                    return $sftp->getServerPublicHostKey();
                },
            );
            try {
                if (!$sftp instanceof SFTP) {
                    throw new ErpArchiveException('The archive connection was not set up.');
                }
                $key = PublicKeyLoader::load((string) file_get_contents((string) getenv('ERP_ARCHIVE_KEY_FILE')));
                if (!$sftp->login((string) getenv('ERP_ARCHIVE_USER'), $key)) {
                    throw new ErpArchiveException('The archive server refused the login.');
                }
                if (!$sftp->put('/incoming/' . $name, $pdf)) {
                    throw new ErpArchiveException('The archive upload failed.');
                }
            } finally {
                $sftp?->disconnect();
                $socket->close();
            }
        }
    }

.. code-block:: php
    :caption: Classes/Service/ErpArchiveException.php in einem Sitepackage

    <?php

    declare(strict_types=1);

    namespace Vendor\SitePackage\Service;

    use RuntimeException;

    final class ErpArchiveException extends RuntimeException {}

Ein Profil mit :literal:`ssh` oder :literal:`sftp` bedient nur
:php:`openSshSocket()`; :php:`openSocket()` lehnt es mit
:literal:`endpoint_mismatch` ab. Die Methode nimmt einen Callback an und
erzwingt die Reihenfolge der Schritte:

1.  Im Modus :literal:`enforce` löst der Guard den Host auf, prüft jede
    Adresse und verbindet zu einer freigegebenen. In den Modi
    :literal:`observe` und :literal:`disabled` verbindet er über den
    Hostnamen; siehe :ref:`connections-operations-modes`.
2.  Der Guard ruft den Callback mit dem verbundenen **Stream** auf. An
    phpseclib wird der Stream übergeben, nie der Hostname: Mit einem
    Hostnamen würde phpseclib eine eigene, ungeschützte Verbindung öffnen.
    Der Callback ruft :php:`getServerPublicHostKey()` auf und gibt das
    Ergebnis zurück. Dieser Aufruf führt den Schlüsselaustausch aus und
    lässt phpseclib prüfen, dass der Server den privaten Schlüssel besitzt.
    phpseclib führt diese Prüfung nur in dieser Methode aus;
    :php:`login()` ruft sie nicht auf.
3.  Der Guard vergleicht den zurückgegebenen Schlüssel mit den im Profil
    gepinnten Schlüsseln. Ist er keiner davon oder gibt der Callback etwas
    zurück, das kein Schlüssel ist, schließt der Guard den Stream und wirft
    :php:`OutboundConnectionException` mit der Kategorie
    :literal:`host_key_rejected`. Das gilt in jedem Modus. In den Modi
    :literal:`enforce` und :literal:`observe` meldet der Guard zusätzlich
    ein Entscheidungsereignis mit der Entscheidung :literal:`deny` und dem
    Grund :literal:`endpoint_mismatch`; der Modus :literal:`disabled`
    meldet kein Ereignis.
4.  Nur ein Server mit einem gepinnten Schlüssel ergibt einen Socket.
    :php:`login()` folgt, nachdem :php:`openSshSocket()` zurückgekehrt ist.

Der Callback darf nur den Schlüsselaustausch ausführen. In ihm wird nicht
angemeldet, und er gibt den Wert des Host-Schlüssel-Aufrufs der Bibliothek
unverändert zurück: Der Guard vergleicht, was der Callback zurückgibt, und
kann nicht prüfen, wie die Bibliothek dazu gekommen ist. Ein Fehler, den die
Bibliothek im Callback wirft, erreicht den aufrufenden Code unverändert,
nachdem der Guard den Stream geschlossen hat; er erzeugt kein
Entscheidungsereignis. :php:`$socket->hostKeyFingerprint` nennt den
angenommenen Schlüssel.

Entfernte Befehle folgen denselben Schritten mit
:php:`phpseclib3\Net\SSH2` und :php:`exec()` statt :php:`SFTP` und
:php:`put()`.

Diese Abfolge ergibt sich aus dem Lesen der Quellen von phpseclib 3.0. Im
Review dieser Funktion lief sie mit phpseclib 3.0.59 gegen einen lokalen
Testserver auf Basis von libssh 0.10.6, für einen entfernten Befehl; SFTP
und andere Server wurden nicht erprobt, und kein automatisierter Test
dieser Extension führt sie aus. Vor dem Einsatz ist sie gegen den eigenen
Server zu testen.

.. _connections-ssh-host-keys:

Host-Schlüssel
==============

Ein Profil für :literal:`ssh` oder :literal:`sftp` muss mindestens einen
öffentlichen Schlüssel des Servers festlegen. Es gibt kein Vertrauen beim
ersten Kontakt und keine known-hosts-Datei: Ein Server mit einem anderen
Schlüssel wird abgelehnt, bis die Konfiguration geändert ist.

Jeder Host-Schlüssel, den der Server anbietet, ist zu pinnen. Ein Server hat
meist mehrere, etwa einen Ed25519-, einen ECDSA- und einen RSA-Schlüssel,
und welchen davon der Schlüsselaustausch verwendet, wählt die
SSH-Bibliothek, nicht der Guard: phpseclib 3 bevorzugt Ed25519, dann ECDSA,
dann RSA. Ist bei einem solchen Server nur der RSA-Schlüssel gepinnt,
handelt phpseclib den Ed25519-Schlüssel aus, und jede Verbindung wird mit
:literal:`host_key_rejected` abgelehnt und gemeldet wie ein Server, der
einen fremden Schlüssel vorlegt. Lassen sich nur einige der Schlüssel
pinnen, wird die Bibliothek im Callback vor dem Schlüsselaustausch auf
deren Typen beschränkt:

.. code-block:: php
    :caption: Im Callback, wenn nur der RSA-Schlüssel des Servers gepinnt ist

    $sftp->setPreferredAlgorithms([
        'hostkey' => ['rsa-sha2-512', 'rsa-sha2-256'],
    ]);

Die Schlüssel kommen vom Betreiber des Servers, oder sie werden vom Server
gelesen und über einen zweiten Kanal bestätigt:

.. code-block:: bash
    :caption: Host-Schlüssel lesen und Fingerabdrücke zum Vergleich anzeigen

    ssh-keyscan archive.erp.internal.example > hostkeys.txt
    ssh-keygen -lf hostkeys.txt

Ein über das Netz gelesener Schlüssel ist nur so vertrauenswürdig wie dieser
Netzwerkpfad. Die Fingerabdrücke sind mit denen zu vergleichen, die der
Betreiber nennt, bevor die Schlüssel konfiguriert werden. Als Eintrag
dienen Schlüsseltyp und base64-Wert jeder Zeile, ohne den führenden
Hostnamen.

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

*   Nur Host und Port des Profils sind erreichbar. Im Modus
    :literal:`enforce` wird der Host vom kontrollierten Resolver aufgelöst,
    und jede Adresse muss in den Netzen des Profils liegen;
    Betreiber-Sperren und die festen Adresssperren gelten. Der Modus
    :literal:`observe` meldet einen Verstoß, ohne ihn abzulehnen; siehe
    :ref:`connections-operations-modes`.
*   Im Modus :literal:`enforce` wird der Stream zu einem freigegebenen
    IP-Literal verbunden, und die verbundene Gegenstelle wird geprüft,
    bevor der Stream zurückgegeben wird.
*   Ablauf, Entscheidungsereignisse und der Diagnosebefehl funktionieren
    wie bei den anderen Verbindungsarten.
*   Das Profil muss Host-Schlüssel tragen. In jedem Modus entsteht ein
    Socket eines solchen Profils erst, nachdem der von der Bibliothek
    gemeldete Schlüssel unter ihnen gefunden wurde. In den Modi
    :literal:`enforce` und :literal:`observe` wird ein abgelehnter
    Schlüssel zusätzlich als Entscheidungsereignis gemeldet.

Er schützt nicht, was auf dem Stream geschieht:

*   Der Guard vergleicht den Schlüssel, den der Callback zurückgibt. Er
    kann nicht prüfen, ob die Bibliothek den Besitz dieses Schlüssels
    nachgewiesen bekam, und er kann keinen Callback aufhalten, der sich vor
    der Rückgabe anmeldet. Ein Callback, der einen festen Schlüssel
    zurückgibt oder den Schlüssel eines Bibliotheksaufrufs, der die
    Signatur des Servers nicht prüft, authentifiziert nichts: Eine
    Maschine, die auf der freigegebenen Adresse antwortet, oder jeder auf
    dem Netzwerkpfad könnte sich dann als Server ausgeben.
*   Der Verbindungs-Timeout endet mit dem TCP-Verbindungsaufbau. Der
    Schlüsselaustausch im Callback läuft unter den Timeouts der Bibliothek.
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
