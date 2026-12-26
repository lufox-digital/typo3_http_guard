.. _connections-usage:

==================================
Using file transfers and sockets
==================================

The public interfaces use the :php:`Netresearch\HttpGuard` namespace and
are provided through TYPO3 services, like the HTTP clients in :ref:`api`.
Inject :php:`ConnectionClientFactoryInterface`; do not construct the clients
yourself. The examples of this chapter were last executed on 2026-12-26 with
the code of commit :literal:`a2c7cf3`, on TYPO3 13.4.42 and 14.3.14, against
local test servers for FTPS, SFTP and TLS.

.. php:class:: Netresearch\HttpGuard\ConnectionClientFactoryInterface

    .. php:method:: fileTransfer(string $configuredConnectionId, TransferCredentials $credentials, int $connectTimeoutMs = 10000, int $timeoutMs = 300000)
        :returntype: Netresearch\HttpGuard\FileTransferClientInterface

        Creates a client for a profile with the scheme :literal:`ftp`,
        :literal:`ftpes` or :literal:`ftps`. The connect timeout accepts 1
        to 600000 milliseconds, the timeout of a whole operation 1 to
        86400000 milliseconds. The connect timeout, rounded up to whole
        seconds, also limits the wait for each reply of the server; raise it
        for a server that answers slowly, for example after a large upload.

    .. php:method:: openSocket(string $configuredConnectionId, int $connectTimeoutMs = 10000)
        :returntype: Netresearch\HttpGuard\GuardedSocket

        Connects to a profile with the scheme :literal:`tcp` or
        :literal:`tls` and returns the connected stream.

    .. php:method:: openSshSocket(string $configuredConnectionId, Closure $keyExchange, int $connectTimeoutMs = 10000)
        :returntype: Netresearch\HttpGuard\GuardedSocket

        Connects to a profile with the scheme :literal:`ssh` or
        :literal:`sftp`. :php:`$keyExchange` receives the connected stream,
        runs the key exchange of your SSH library and returns the server
        public key the library verified. The socket is returned only when
        that key is pinned in the profile; see :ref:`connections-ssh`.

The profile ID belongs in trusted service code or dependency injection
configuration. An unknown ID, including the ID of an HTTP endpoint profile,
is rejected with :literal:`grant_invalid`. A profile of the other client
type is rejected with :literal:`endpoint_mismatch`.

.. _connections-usage-files:

File transfers
==============

The following service uses the profile :literal:`erp-files` from
:ref:`connections-configuration-example`:

.. literalinclude:: _ErpFileExchange.php
    :language: php
    :caption: Classes/Service/ErpFileExchange.php in a sitepackage

The constructor of this example creates the client. It throws
:literal:`option_forbidden` when the user name is empty, for example because
the process does not have the environment variable, and
:literal:`grant_invalid` when the profile does not exist. Every page that needs
the service then fails, even if it transfers nothing. Where that matters,
create the client in the methods and catch the exception there.

.. php:class:: Netresearch\HttpGuard\FileTransferClientInterface

    .. php:method:: download(string $path, int $maxBytes)
        :returntype: string

        Returns the file. Fails with :literal:`size_limit_exceeded` as soon
        as more than :php:`$maxBytes` arrive or the server states a larger
        size.

    .. php:method:: downloadTo(string $path, $sink, int $maxBytes)
        :returntype: int

        Writes the file to an open stream and returns the number of bytes
        written. After a failure, the stream may hold the bytes that arrived
        before it.

    .. php:method:: upload(string $path, string $contents)
        :returntype: void

        Creates or replaces the file. Missing directories are not created.

    .. php:method:: uploadFrom(string $path, $source, int $bytes)
        :returntype: void

        Creates or replaces the file with exactly :php:`$bytes` bytes read
        from an open stream. A source that ends earlier fails with
        :literal:`transfer_failed`.

    .. php:method:: listDirectory(string $path, int $maxBytes = 1048576)
        :returntype: list<string>

        Returns the entry names the server reports for a directory. The
        list can also be empty because the account may enter the directory
        but not read it: vsftpd and ProFTPD, for example, report no error
        then. It is also empty when the server refuses it with the code 450,
        as ProFTPD does when its configuration forbids the list; with TLS,
        this can end with :literal:`transfer_failed` instead. A directory that
        the account may not enter ends with :literal:`remote_denied`.

    .. php:method:: delete(string $path)
        :returntype: void

        Deletes one file.

A download is complete or it fails with :literal:`transfer_failed`: the client
asks the server for the size of the file and compares it with the bytes that
arrived. A file that changes while it is transferred can fail for this reason.
Over :literal:`ftps` and :literal:`ftpes` a download also fails when the server
ends the data connection without the TLS closure alert, even if every byte
arrived. The client cannot notice an incomplete file in these cases:

*   The server states no size, or 0, and confirms a transfer that was cut
    short. A directory listing never has a stated size.
*   libcurl is older than 7.87.0, for example on Ubuntu 22.04, Debian 11 and
    RHEL 9. It ends a download at the size that the server names when it opens
    the transfer. If more bytes follow, because the file grows or that size is
    wrong, they can be missing.
*   libcurl does not notice that the closure alert is missing. Then only the
    size shows that a download was cut short, as over :literal:`ftp`. This
    applies to libcurl 7.87.0 to 8.14.0 with OpenSSL 3, for example on Ubuntu
    24.04 and Debian 12, to every version before 8.15.0 with OpenSSL 1.1.1, for
    example on Debian 11 and RHEL 8, and to the package of RHEL 9.

If an incomplete file would do harm, let the server also provide a checksum and
compare it after the download.

Every call is one policy decision and one connection of its own with a new
login; no connection is kept or reused. In :literal:`enforce` mode the host is
resolved again for every call; for calls in quick succession the resolver uses
the result it has cached. There is no rename, no directory creation and no
atomic upload. Many servers empty the target file when the upload command
arrives, before any data flows. An upload that fails or is interrupted after
that point leaves an empty or partial file, and an existing file of that name
loses its previous contents. This includes an upload that the client refuses
for the certificate of the data connection: it sends no file data, but the
upload command has reached the server before the client checks that
certificate. Where the previous version matters, give every upload a new name,
for example with a date or a sequence number. If readers must never see a
partial or empty file, agree on a marker file or a server-side mechanism with
the operator of the server.

.. _connections-usage-paths:

Paths
-----

A path is absolute on the server as the account sees it and is taken
literally. Nothing in it is interpreted: :literal:`%41` stays those three
characters and :literal:`*` is not a wildcard. The following is rejected with
:literal:`invalid_target` before any connection is opened:

*   a path that does not start with :literal:`/`, is empty or longer than
    4096 bytes, or has a segment longer than 255 bytes;
*   control characters, including CR, LF, NUL and tab, DEL and the backslash;
*   invalid UTF-8;
*   empty segments (:literal:`//`) and the segments :literal:`.` and
    :literal:`..`;
*   a segment that starts with :literal:`~` or that starts or ends with a
    space;
*   a trailing slash on a file path. A directory path may end with one
    slash; :literal:`/` is the root directory.

These rules prevent a path from ending one protocol command and starting
another, and from being read by the server in a second way. They do not
restrict *which* files the account may reach: that is defined by the account
on the server. Build paths from fixed prefixes and validated names, as in the
example, and treat names returned by :php:`listDirectory()` as untrusted
input.

.. _connections-usage-credentials:

Credentials
-----------

:php:`new TransferCredentials($username, $password)` holds the account of one
client. The user name has 1 to 255 bytes, the password at most 1024; a
control character in either is rejected with :literal:`option_forbidden`.
The object keeps both values outside its properties: dumps, casts to an
array and :php:`var_export()` show neither, and it cannot be serialized or
cloned. The values do not appear in decision events or exception messages.

Paths, upload contents and credentials are marked as sensitive parameters in
the client. In the frames of the client, a stack trace shows a placeholder
for them, also when PHP collects arguments
(:literal:`zend.exception_ignore_args=Off`). The marking does not reach the
functions of PHP that the client calls. If PHP is interrupted inside one of
them, the trace can show a path, a part of an upload or the password as an
argument of that function. This happens when :literal:`max_execution_time` runs
out while :literal:`fatal_error_backtraces` is on, its default from PHP 8.5, or
when a signal handler throws. Set :literal:`zend.exception_ignore_args=On`, as
:file:`php.ini-production` does: PHP then records no arguments at all. Without
a :file:`php.ini` the setting is off.

In the frames of your own code, a stack trace hides only values whose
parameters you mark with :php:`#[\SensitiveParameter]`. An error
thrown by your stream in :php:`downloadTo()` or :php:`uploadFrom()` is not
passed on: the operation ends with the category :literal:`transfer_failed`.

Keep credentials out of the policy configuration and out of the repository.
Read them at run time from your deployment's secret store or environment.
With the scheme :literal:`ftp` they cross the network unencrypted.

.. _connections-usage-sockets:

Sockets
=======

:php:`openSocket()` returns a :php:`Netresearch\HttpGuard\GuardedSocket`.
The guard has chosen and verified the peer address; everything spoken over
the stream is your protocol.

.. code-block:: php
    :caption: Sending one line over a verified TLS stream and reading the confirmation

    $socket = $connections->openSocket('erp-events', 5000);
    try {
        $stream = $socket->stream();
        stream_set_timeout($stream, 10);
        $pending = $line . "\n";
        while ($pending !== '') {
            // A write that times out returns the number of bytes sent so far.
            $written = fwrite($stream, $pending);
            if ($written === false || $written === 0) {
                throw new \RuntimeException('The event could not be written.');
            }
            $pending = substr($pending, $written);
        }
        // Only the answer of the server shows that the whole line has arrived.
        if (fgets($stream, 1024) !== "OK\n") {
            throw new \RuntimeException('The server did not confirm the event.');
        }
    } finally {
        $socket->close();
    }

The example expects a server that answers each line with :literal:`OK`. If your
server sends no confirmation, as is usual for syslog, replace the reading of
the answer by an orderly end:

.. code-block:: php
    :caption: Ending a TLS stream to a server that sends no confirmation

    // Tell the server that nothing follows, then wait until it closes the connection as well.
    stream_socket_enable_crypto($stream, false);
    stream_socket_shutdown($stream, STREAM_SHUT_WR);
    stream_get_contents($stream);

Everything that was written then reaches the server as long as the connection
holds. It does not show whether the server has processed the message. If the
server keeps the connection open, the last call waits until the read timeout.

.. php:class:: Netresearch\HttpGuard\GuardedSocket

    .. php:method:: stream()
        :returntype: resource

        The open, blocking stream. Throws a :php:`LogicException` after
        :php:`close()`.

    .. php:method:: close()
        :returntype: void

        Closes the stream. The destructor does the same.

The public read-only properties :php:`$connectionId`, :php:`$scheme`,
:php:`$host`, :php:`$port`, :php:`$peerAddress`, :php:`$pinned`,
:php:`$encrypted` and :php:`$hostKeyFingerprint` describe the connection.
:php:`$pinned` is true only in :literal:`enforce` mode; :php:`$encrypted` is
true only for a :literal:`tls` profile. :php:`$hostKeyFingerprint` is the
SHA-256 fingerprint of the server key that :php:`openSshSocket()` accepted,
in the notation of :literal:`ssh-keygen -l`, and :php:`null` for
:literal:`tcp` and :literal:`tls`.

Keep these points in mind:

*   The socket object owns the stream and closes it when it is destroyed.
    Keep the object for as long as the stream is in use.
*   The connect timeout covers the TCP connect. With several approved
    addresses, each in turn gets an equal share of the time that is left
    and the last one all of it, so an address that does not answer leaves
    time for the next. For a :literal:`tls` profile, the handshake has the
    time of its connect attempt again. Timeouts for later reads and writes
    are yours: set them with :php:`stream_set_timeout()`.
*   For :literal:`tls`, the guard has completed a TLS 1.2 or 1.3 handshake
    and verified the certificate against the profile's host; an IP literal
    must be listed in the certificate as an IP address entry, see
    :ref:`connections-configuration-resolution`. For :literal:`tcp`,
    :literal:`ssh` and :literal:`sftp` the stream is unencrypted TCP;
    encryption and server authentication are the job of the protocol you
    run on it. :ref:`connections-ssh` shows the required steps for SSH.
*   :php:`fwrite()` only hands the bytes to the operating system. Before you
    close the stream, read the confirmation of the server or end the stream
    in order, as shown above. Otherwise the end of a longer message can be
    lost without an error. This happens above all over TLS 1.3: the server
    sends session tickets after the handshake, and a connection that is
    closed before they are read is reset.
*   Never write untrusted input into a line protocol without the escaping
    that protocol requires.

.. _connections-usage-errors:

Errors
======

Two kinds of exception leave these clients:

*   :php:`Netresearch\HttpGuard\OutboundPolicyExceptionInterface`
    (:php:`PolicyException`): the guard refused. :php:`reasonCode()` returns
    one of the fixed codes; :ref:`connections-operations-reasons` explains
    them for connections. Do not answer a refusal with an unguarded client.
*   :php:`Netresearch\HttpGuard\OutboundConnectionException`: the connection
    was permitted but failed, or the remote side failed a check.
    :php:`category()` returns a fixed value from
    :ref:`connections-operations-failures`; :php:`nativeCode()` returns the
    libcurl error number of a failed transfer, or 0.

Both classes have a constant for each of their values, for example
:php:`PolicyException::GRANT_INVALID` and
:php:`OutboundConnectionException::TIMEOUT`.

An exception that the key exchange callback of :php:`openSshSocket()` throws
reaches your code unchanged, after the guard has closed the connection. The
guard does not control its message. Handle the exceptions of your SSH library
as well, see :ref:`connections-ssh`.

No message of the guard contains a host, a path, a server reply or a credential.

.. _connections-usage-modes:

Modes
=====

The global :literal:`mode` applies to these clients as well. In
:literal:`observe` and :literal:`disabled` mode a connection is opened by
host name without a pin; see :ref:`connections-operations-modes`. Unknown
profile IDs, the wrong client type, invalid paths and credentials, missing
runtime capabilities, failed TLS verification and an SSH server key that is
not pinned are refused in every mode. An expired profile is refused in
:literal:`enforce` mode only.
