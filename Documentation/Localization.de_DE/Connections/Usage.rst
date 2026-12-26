.. _connections-usage:

=====================================
Dateiübertragungen und Sockets nutzen
=====================================

Die öffentlichen Schnittstellen liegen im Namespace
:php:`Netresearch\HttpGuard` und werden als TYPO3-Services bereitgestellt,
wie die HTTP-Clients in :ref:`api`. In eigenen Services
:php:`ConnectionClientFactoryInterface` injizieren; die Clients nicht selbst
erzeugen. Die Beispiele dieses Kapitels wurden zuletzt am 26. Dezember 2026
mit dem Code des Commits :literal:`a2c7cf3` ausgeführt, unter TYPO3 13.4.42
und 14.3.14 und gegen lokale Testserver für FTPS, SFTP und TLS.

.. php:class:: Netresearch\HttpGuard\ConnectionClientFactoryInterface

    .. php:method:: fileTransfer(string $configuredConnectionId, TransferCredentials $credentials, int $connectTimeoutMs = 10000, int $timeoutMs = 300000)
        :returntype: Netresearch\HttpGuard\FileTransferClientInterface

        Erzeugt einen Client für ein Profil mit dem Schema :literal:`ftp`,
        :literal:`ftpes` oder :literal:`ftps`. Der Verbindungs-Timeout
        nimmt 1 bis 600000 Millisekunden an, der Timeout einer ganzen
        Operation 1 bis 86400000 Millisekunden. Der Verbindungs-Timeout
        begrenzt, auf ganze Sekunden aufgerundet, auch das Warten auf jede
        Antwort des Servers; bei einem Server, der langsam antwortet, etwa
        nach einem großen Upload, ist er zu erhöhen.

    .. php:method:: openSocket(string $configuredConnectionId, int $connectTimeoutMs = 10000)
        :returntype: Netresearch\HttpGuard\GuardedSocket

        Verbindet zu einem Profil mit dem Schema :literal:`tcp` oder
        :literal:`tls` und liefert den verbundenen Stream.

    .. php:method:: openSshSocket(string $configuredConnectionId, Closure $keyExchange, int $connectTimeoutMs = 10000)
        :returntype: Netresearch\HttpGuard\GuardedSocket

        Verbindet zu einem Profil mit dem Schema :literal:`ssh` oder
        :literal:`sftp`. :php:`$keyExchange` erhält den verbundenen Stream,
        führt den Schlüsselaustausch der SSH-Bibliothek aus und gibt den
        öffentlichen Host-Schlüssel zurück, den die Bibliothek geprüft
        hat. Der Socket wird nur geliefert, wenn dieser Schlüssel im Profil
        gepinnt ist; siehe :ref:`connections-ssh`.

Die Profil-ID gehört in vertrauenswürdigen Servicecode oder in die
Dependency-Injection-Konfiguration. Eine unbekannte ID, auch die ID eines
Endpunktprofils, wird mit :literal:`grant_invalid` abgelehnt. Ein
Profil der anderen Clientart wird mit :literal:`endpoint_mismatch`
abgelehnt.

.. _connections-usage-files:

Dateiübertragungen
==================

Der folgende Service nutzt das Profil :literal:`erp-files` aus
:ref:`connections-configuration-example`:

.. code-block:: php
    :caption: Classes/Service/ErpFileExchange.php in einem Sitepackage

    <?php

    declare(strict_types=1);

    namespace Vendor\SitePackage\Service;

    use InvalidArgumentException;
    use Netresearch\HttpGuard\ConnectionClientFactoryInterface;
    use Netresearch\HttpGuard\FileTransferClientInterface;
    use Netresearch\HttpGuard\OutboundConnectionException;
    use Netresearch\HttpGuard\TransferCredentials;
    use Psr\Log\LoggerInterface;

    final readonly class ErpFileExchange
    {
        private const FILE_NAME = '/^[A-Za-z0-9_-]{1,64}\.csv$/D';

        private FileTransferClientInterface $files;

        public function __construct(ConnectionClientFactoryInterface $connections, private LoggerInterface $logger)
        {
            // Die Profil-ID ist eine Konstante dieses Service. Das Konto stammt aus dem Deployment.
            $this->files = $connections->fileTransfer(
                'erp-files',
                new TransferCredentials((string) getenv('ERP_FILES_USER'), (string) getenv('ERP_FILES_SECRET')),
            );
        }

        /** @return list<string> */
        public function pendingExports(): array
        {
            // Eintragsnamen meldet der Server: wie nicht vertrauenswürdige Eingaben behandeln.
            return array_values(array_filter(
                $this->files->listDirectory('/export'),
                static fn (string $name): bool => preg_match(self::FILE_NAME, $name) === 1,
            ));
        }

        public function fetchExport(string $name): string
        {
            if (preg_match(self::FILE_NAME, $name) !== 1) {
                throw new InvalidArgumentException('Unexpected export file name.');
            }

            // Scheitert mit size_limit_exceeded, sobald mehr als 10 MiB ankommen.
            return $this->files->download('/export/' . $name, 10 * 1024 * 1024);
        }

        public function deliver(string $name, string $csv): bool
        {
            if (preg_match(self::FILE_NAME, $name) !== 1) {
                throw new InvalidArgumentException('Unexpected import file name.');
            }
            try {
                $this->files->upload('/import/' . $name, $csv);
            } catch (OutboundConnectionException $failure) {
                // Der Transfer war erlaubt, ist aber gescheitert. Die Kategorie ist ein fester Wert ohne Secrets.
                $this->logger->warning('ERP delivery failed', ['category' => $failure->category()]);

                return false;
            }

            // Eine Policy-Ablehnung wird hier nicht gefangen: Sie darf nicht mit einem anderen Client beantwortet werden.
            return true;
        }
    }

Der Konstruktor dieses Beispiels erzeugt den Client. Er wirft
:literal:`option_forbidden`, wenn der Benutzername leer ist, etwa weil dem
Prozess die Umgebungsvariable fehlt, und :literal:`grant_invalid`, wenn es das
Profil nicht gibt. Dann schlägt jede Seite fehl, die den Service benötigt, auch
wenn sie nichts überträgt. Wo das stört, den Client erst in den Methoden
erzeugen und die Exception dort fangen.

.. php:class:: Netresearch\HttpGuard\FileTransferClientInterface

    .. php:method:: download(string $path, int $maxBytes)
        :returntype: string

        Liefert die Datei. Scheitert mit :literal:`size_limit_exceeded`,
        sobald mehr als :php:`$maxBytes` eintreffen oder der Server eine
        höhere Dateigröße nennt.

    .. php:method:: downloadTo(string $path, $sink, int $maxBytes)
        :returntype: int

        Schreibt die Datei in einen geöffneten Stream und liefert die Zahl
        der geschriebenen Bytes. Nach einem Fehler kann der Stream die
        bis dahin eingetroffenen Bytes enthalten.

    .. php:method:: upload(string $path, string $contents)
        :returntype: void

        Legt die Datei an oder ersetzt sie. Fehlende Verzeichnisse werden
        nicht angelegt.

    .. php:method:: uploadFrom(string $path, $source, int $bytes)
        :returntype: void

        Legt die Datei mit genau :php:`$bytes` Bytes aus einem geöffneten
        Stream an oder ersetzt sie. Endet der Stream früher, scheitert der
        Upload mit :literal:`transfer_failed`.

    .. php:method:: listDirectory(string $path, int $maxBytes = 1048576)
        :returntype: list<string>

        Liefert die Eintragsnamen, die der Server für ein Verzeichnis
        meldet. Die Liste kann auch leer sein, weil das Konto das
        Verzeichnis zwar betreten, aber nicht lesen darf: vsftpd und
        ProFTPD zum Beispiel melden dann keinen Fehler. Leer ist sie auch,
        wenn der Server sie mit dem Code 450 verweigert, wie es ProFTPD tut,
        wenn seine Konfiguration die Liste verbietet; mit TLS kann das
        stattdessen mit :literal:`transfer_failed` enden. Ein Verzeichnis, das
        das Konto nicht betreten darf, endet mit :literal:`remote_denied`.

    .. php:method:: delete(string $path)
        :returntype: void

        Löscht eine Datei.

Ein Download ist vollständig, oder er scheitert mit :literal:`transfer_failed`:
Der Client fragt den Server nach der Größe der Datei und vergleicht sie mit den
eingetroffenen Bytes. Eine Datei, die sich während der Übertragung ändert, kann
aus diesem Grund scheitern. Über :literal:`ftps` und :literal:`ftpes` scheitert
ein Download auch, wenn der Server die Datenverbindung ohne die TLS-Meldung zum
Verbindungsende schließt, selbst wenn alle Bytes angekommen sind. In diesen
Fällen kann der Client eine unvollständige Datei nicht erkennen:

*   Der Server nennt keine Größe oder 0 und bestätigt eine abgebrochene
    Übertragung als beendet. Für eine Verzeichnisliste wird nie eine Größe
    genannt.
*   libcurl ist älter als 7.87.0, zum Beispiel unter Ubuntu 22.04, Debian 11 und
    RHEL 9. Eine solche Version beendet einen Download bei der Größe, die der
    Server beim Öffnen der Übertragung nennt. Folgen weitere Bytes, weil die
    Datei wächst oder diese Größe falsch ist, können sie fehlen.
*   libcurl bemerkt nicht, dass die TLS-Meldung zum Verbindungsende fehlt. Dann
    zeigt nur die Größe, dass ein Download abgebrochen wurde, wie über
    :literal:`ftp`. Das gilt für libcurl 7.87.0 bis 8.14.0 mit OpenSSL 3, zum
    Beispiel unter Ubuntu 24.04 und Debian 12, für jede Version vor 8.15.0 mit
    OpenSSL 1.1.1, zum Beispiel unter Debian 11 und RHEL 8, und für das Paket
    von RHEL 9.

Richtet eine unvollständige Datei Schaden an, den Server auch eine Prüfsumme
bereitstellen lassen und sie nach dem Download vergleichen.

Jeder Aufruf ist eine eigene Policyentscheidung und eine eigene Verbindung mit
neuer Anmeldung; keine Verbindung wird gehalten oder wiederverwendet. Im Modus
:literal:`enforce` wird der Host für jeden Aufruf erneut aufgelöst; folgen
Aufrufe kurz aufeinander, verwendet der Resolver sein zwischengespeichertes
Ergebnis. Es gibt kein Umbenennen, kein Anlegen von Verzeichnissen und keinen
atomaren Upload. Viele Server leeren die Zieldatei, sobald der Upload-Befehl
eintrifft, bevor Daten fließen. Ein Upload, der danach scheitert oder
unterbrochen wird, hinterlässt eine leere oder unvollständige Datei, und eine
vorhandene Datei dieses Namens verliert ihren bisherigen Inhalt. Das gilt auch
für einen Upload, den der Client wegen des Zertifikats der Datenverbindung
ablehnt: Er sendet keine Dateidaten, aber der Upload-Befehl hat den Server
erreicht, bevor der Client dieses Zertifikat prüft. Kommt es auf die bisherige
Fassung an, jedem Upload einen neuen Namen geben, etwa mit Datum oder
laufender Nummer. Dürfen Leser nie eine unvollständige oder leere Datei sehen,
ist mit dem Betreiber des Servers eine Markerdatei oder ein serverseitiger
Mechanismus zu vereinbaren.

.. _connections-usage-paths:

Pfade
-----

Ein Pfad ist absolut auf dem Server, wie das Konto ihn sieht, und wird
wörtlich genommen. Nichts darin wird interpretiert: :literal:`%41` wird
nicht dekodiert, und :literal:`*` ist kein Platzhalter. Folgendes wird
mit :literal:`invalid_target` abgelehnt, bevor eine Verbindung geöffnet
wird:

*   ein Pfad, der nicht mit :literal:`/` beginnt, leer oder länger als 4096
    Bytes ist oder ein Segment mit mehr als 255 Bytes enthält;
*   Steuerzeichen, einschließlich CR, LF, NUL und Tabulator, DEL und der
    Backslash;
*   ungültiges UTF-8;
*   leere Segmente (:literal:`//`) sowie die Segmente :literal:`.` und
    :literal:`..`;
*   ein Segment, das mit :literal:`~` beginnt oder mit einem Leerzeichen
    beginnt oder endet;
*   ein abschließender Slash an einem Dateipfad. Ein Verzeichnispfad darf
    mit einem Slash enden; :literal:`/` ist das Wurzelverzeichnis.

Diese Regeln verhindern, dass ein Pfad einen Protokollbefehl beendet und
einen weiteren beginnt oder vom Server auf eine zweite Weise gelesen wird.
Sie beschränken nicht, *welche* Dateien das Konto erreicht: Das legt das
Konto auf dem Server fest. Pfade aus festen Präfixen und geprüften Namen
bilden, wie im Beispiel, und Namen aus :php:`listDirectory()` als nicht
vertrauenswürdige Eingabe behandeln.

.. _connections-usage-credentials:

Zugangsdaten
------------

:php:`new TransferCredentials($username, $password)` enthält die Zugangsdaten
eines Clients. Der Benutzername hat 1 bis 255 Bytes, das Passwort höchstens
1024; ein Steuerzeichen in einem von beiden wird mit :literal:`option_forbidden`
abgelehnt. Das Objekt hält beide Werte außerhalb seiner Eigenschaften:
Dumps, Umwandlungen in ein Array und :php:`var_export()` zeigen keinen von
beiden, und es lässt sich weder serialisieren noch klonen. Die Werte
erscheinen weder in Entscheidungsereignissen noch in Exception-Meldungen.

Pfade, Upload-Inhalte und Zugangsdaten sind im Client als sensible Parameter
markiert. In den Frames des Clients zeigt ein Stack-Trace für sie einen
Platzhalter, auch wenn PHP Argumente erfasst
(:literal:`zend.exception_ignore_args=Off`). Die Markierung reicht nicht bis
zu den PHP-Funktionen, die der Client aufruft. Wird PHP in einer davon
unterbrochen, kann der Trace einen Pfad, einen Teil eines Uploads oder das
Passwort als Argument dieser Funktion zeigen. Das geschieht, wenn
:literal:`max_execution_time` abläuft und :literal:`fatal_error_backtraces` an
ist, die Vorgabe ab PHP 8.5, oder wenn ein Signal-Handler eine Exception
wirft. Dagegen hilft :literal:`zend.exception_ignore_args=On`, wie in
:file:`php.ini-production`: PHP erfasst dann gar keine Argumente. Ohne
:file:`php.ini` ist die Einstellung aus.

In den Frames des eigenen Codes verbirgt ein Stack-Trace nur Werte, deren
Parameter dort mit :php:`#[\SensitiveParameter]` markiert sind. Ein
Fehler, den der eigene Stream in :php:`downloadTo()` oder :php:`uploadFrom()`
wirft, wird nicht weitergereicht: Die Operation endet mit der Kategorie
:literal:`transfer_failed`.

Zugangsdaten gehören nicht in die Policy-Konfiguration und nicht ins
Repository. Der eigene Code liest sie zur Laufzeit aus dem Secret-Speicher
oder der Umgebung des Deployments. Mit dem Schema :literal:`ftp` laufen sie
unverschlüsselt über das Netz.

.. _connections-usage-sockets:

Sockets
=======

:php:`openSocket()` liefert ein :php:`Netresearch\HttpGuard\GuardedSocket`.
Der Guard hat die Gegenstelle gewählt und geprüft; alles, was über den
Stream gesprochen wird, ist das Protokoll des aufrufenden Codes.

.. code-block:: php
    :caption: Eine Zeile über einen geprüften TLS-Stream senden und die Bestätigung lesen

    $socket = $connections->openSocket('erp-events', 5000);
    try {
        $stream = $socket->stream();
        stream_set_timeout($stream, 10);
        $pending = $line . "\n";
        while ($pending !== '') {
            // Ein Schreibvorgang mit Zeitüberschreitung liefert die Zahl der bisher gesendeten Bytes.
            $written = fwrite($stream, $pending);
            if ($written === false || $written === 0) {
                throw new \RuntimeException('The event could not be written.');
            }
            $pending = substr($pending, $written);
        }
        // Erst die Antwort des Servers zeigt, dass die ganze Zeile angekommen ist.
        if (fgets($stream, 1024) !== "OK\n") {
            throw new \RuntimeException('The server did not confirm the event.');
        }
    } finally {
        $socket->close();
    }

Das Beispiel setzt einen Server voraus, der jede Zeile mit :literal:`OK`
beantwortet. Sendet der Server keine Bestätigung, wie bei Syslog üblich, tritt
ein geordnetes Ende an die Stelle des Lesens:

.. code-block:: php
    :caption: Einen TLS-Stream zu einem Server beenden, der keine Bestätigung sendet

    // Dem Server mitteilen, dass nichts mehr folgt, und warten, bis auch er die Verbindung schließt.
    stream_socket_enable_crypto($stream, false);
    stream_socket_shutdown($stream, STREAM_SHUT_WR);
    stream_get_contents($stream);

Alles Geschriebene kommt dann beim Server an, solange die Verbindung hält. Ob er
die Nachricht verarbeitet hat, zeigt das nicht. Hält der Server die Verbindung
offen, wartet der letzte Aufruf bis zum Zeitlimit für das Lesen.

.. php:class:: Netresearch\HttpGuard\GuardedSocket

    .. php:method:: stream()
        :returntype: resource

        Der geöffnete, blockierende Stream. Wirft nach :php:`close()` eine
        :php:`LogicException`.

    .. php:method:: close()
        :returntype: void

        Schließt den Stream. Der Destruktor tut dasselbe.

Die öffentlichen, nur lesbaren Eigenschaften :php:`$connectionId`,
:php:`$scheme`, :php:`$host`, :php:`$port`, :php:`$peerAddress`,
:php:`$pinned`, :php:`$encrypted` und :php:`$hostKeyFingerprint`
beschreiben die Verbindung. :php:`$pinned` ist nur im Modus
:literal:`enforce` wahr; :php:`$encrypted` ist nur bei einem
:literal:`tls`-Profil wahr. :php:`$hostKeyFingerprint` ist der
SHA-256-Fingerabdruck des Host-Schlüssels, den :php:`openSshSocket()`
angenommen hat, in der Schreibweise von :literal:`ssh-keygen -l`, und
:php:`null` bei :literal:`tcp` und :literal:`tls`.

Zu beachten:

*   Das Socket-Objekt besitzt den Stream und schließt ihn, wenn es zerstört
    wird. Das Objekt muss so lange gehalten werden, wie der Stream genutzt
    wird.
*   Der Verbindungs-Timeout gilt für den TCP-Verbindungsaufbau. Bei
    mehreren freigegebenen Adressen erhält jede der Reihe nach einen
    gleichen Anteil der verbleibenden Zeit und die letzte den ganzen Rest,
    sodass eine Adresse, die nicht antwortet, der nächsten Zeit lässt. Bei
    einem :literal:`tls`-Profil hat der Handshake noch einmal die Zeit
    seines Verbindungsversuchs. Timeouts für spätere Lese- und
    Schreibvorgänge setzt der aufrufende Code mit
    :php:`stream_set_timeout()`.
*   Bei :literal:`tls` hat der Guard einen Handshake in TLS 1.2 oder 1.3
    abgeschlossen und das Zertifikat gegen den Host des Profils geprüft; ein
    IP-Literal muss im Zertifikat als IP-Adress-Eintrag stehen, siehe
    :ref:`connections-configuration-resolution`. Bei :literal:`tcp`,
    :literal:`ssh` und :literal:`sftp` ist der Stream unverschlüsseltes TCP;
    Verschlüsselung und Serverauthentifizierung sind Aufgabe des Protokolls
    darauf. :ref:`connections-ssh` zeigt die nötigen Schritte für SSH.
*   :php:`fwrite()` übergibt die Bytes nur an das Betriebssystem. Vor dem
    Schließen des Streams ist die Bestätigung des Servers zu lesen oder der
    Stream wie oben gezeigt geordnet zu beenden. Sonst kann das Ende einer
    längeren Nachricht ohne Fehler verloren gehen. Das geschieht vor allem mit
    TLS 1.3: Der Server sendet nach dem Handshake Session-Tickets, und eine
    Verbindung, die geschlossen wird, bevor sie gelesen sind, wird
    zurückgesetzt.
*   Nicht vertrauenswürdige Eingaben nie ohne die Maskierung senden, die ein
    zeilenorientiertes Protokoll verlangt.

.. _connections-usage-errors:

Fehler
======

Diese Clients werfen zwei Arten von Exceptions:

*   :php:`Netresearch\HttpGuard\OutboundPolicyExceptionInterface`
    (:php:`PolicyException`): Der Guard hat abgelehnt. :php:`reasonCode()`
    liefert einen der festen Codes; :ref:`connections-operations-reasons`
    erklärt sie für Verbindungen. Eine Ablehnung darf nicht mit einem
    ungeschützten Client beantwortet werden.
*   :php:`Netresearch\HttpGuard\OutboundConnectionException`: Die
    Verbindung war erlaubt, ist aber gescheitert, oder die Gegenseite hat
    eine Prüfung nicht bestanden. :php:`category()` liefert einen festen
    Wert aus :ref:`connections-operations-failures`; :php:`nativeCode()`
    liefert die libcurl-Fehlernummer einer gescheiterten Übertragung oder
    0.

Beide Klassen haben für jeden ihrer Werte eine Konstante, zum Beispiel
:php:`PolicyException::GRANT_INVALID` und
:php:`OutboundConnectionException::TIMEOUT`.

Eine Exception, die der Callback von :php:`openSshSocket()` beim
Schlüsselaustausch wirft, erreicht den aufrufenden Code unverändert, nachdem
der Guard die Verbindung geschlossen hat. Auf ihre Meldung hat der Guard
keinen Einfluss. Auch die Exceptions der SSH-Bibliothek sind zu behandeln,
siehe :ref:`connections-ssh`.

Keine Meldung des Guards enthält Host, Pfad, Serverantwort oder Zugangsdaten.

.. _connections-usage-modes:

Modi
====

Der globale :literal:`mode` gilt auch für diese Clients. In den Modi
:literal:`observe` und :literal:`disabled` wird eine Verbindung über den
Hostnamen und ohne Pin geöffnet; siehe :ref:`connections-operations-modes`.
Unbekannte Profil-IDs, die falsche Clientart, ungültige Pfade und
Zugangsdaten, fehlende Laufzeitvoraussetzungen, gescheiterte TLS-Prüfung und
ein SSH-Host-Schlüssel, der nicht gepinnt ist, werden in jedem Modus
abgelehnt. Ein abgelaufenes Profil wird nur im Modus :literal:`enforce`
abgelehnt.
