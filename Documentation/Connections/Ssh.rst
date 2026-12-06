.. _connections-ssh:

===========================================
SFTP and SSH commands over a guarded socket
===========================================

HTTP Guard ships no SSH implementation. For SFTP and remote commands it
provides the connection: a TCP stream to an approved address of an
:literal:`ssh` or :literal:`sftp` profile, and the server host keys pinned
in that profile. An SSH library that can work on an already open stream does
the rest. `phpseclib <https://github.com/phpseclib/phpseclib>`__ 3 is such a
library; it is not a dependency of this extension, so require it in your
project if you use it.

.. _connections-ssh-phpseclib:

SFTP with phpseclib 3
=====================

The following service uses the profile :literal:`erp-archive` from
:ref:`connections-configuration-example`:

.. literalinclude:: _ErpArchive.php
    :language: php
    :caption: Classes/Service/ErpArchive.php in a sitepackage

.. literalinclude:: _ErpArchiveException.php
    :language: php
    :caption: Classes/Service/ErpArchiveException.php in a sitepackage

An :literal:`ssh` or :literal:`sftp` profile is served by
:php:`openSshSocket()` only; :php:`openSocket()` refuses it with
:literal:`endpoint_mismatch`. The method takes a callback and enforces the
order of the steps:

1.  In :literal:`enforce` mode the guard resolves the host, checks every
    address and connects to an approved one. In :literal:`observe` and
    :literal:`disabled` mode it connects by host name; see
    :ref:`connections-operations-modes`.
2.  The guard calls your callback with the connected **stream**. Pass the
    stream to phpseclib, never the host name: a host name would make
    phpseclib open its own, unguarded connection. In the callback, call
    :php:`getServerPublicHostKey()` and return its result. That call runs the
    key exchange and makes phpseclib verify that the server holds the private
    key. phpseclib performs this verification only in this method;
    :php:`login()` does not call it.
3.  The guard compares the returned key with the keys pinned in the profile.
    If it is not one of them, or if the callback returns anything that is not
    a key, the guard closes the stream and throws
    :php:`OutboundConnectionException` with the category
    :literal:`host_key_rejected`. This holds in every mode. In
    :literal:`enforce` and :literal:`observe` mode the guard also reports a
    decision event with the decision :literal:`deny` and the reason
    :literal:`endpoint_mismatch`; :literal:`disabled` mode reports no event.
4.  Only a server with a pinned key yields a socket. Call :php:`login()`
    after :php:`openSshSocket()` has returned.

The callback must do nothing but the key exchange. Do not log in inside it,
and return the value of the library's host-key call unchanged: the guard
compares what the callback returns and cannot check how the library obtained
it. An error that the library throws inside the callback reaches your code
unchanged, after the guard has closed the stream; it produces no decision
event. :php:`$socket->hostKeyFingerprint` names the key that was accepted.

Remote commands follow the same steps with :php:`phpseclib3\Net\SSH2` and
:php:`exec()` instead of :php:`SFTP` and :php:`put()`.

This sequence follows from reading the phpseclib 3.0 sources. During the
review of this feature it ran with phpseclib 3.0.59 against a local test
server based on libssh 0.10.6, for a remote command; SFTP and other servers
were not tried, and no automated test of this extension runs it. Test it
against your server before relying on it.

.. _connections-ssh-host-keys:

Host keys
=========

A profile for :literal:`ssh` or :literal:`sftp` must pin at least one
public key of the server. There is no trust-on-first-use and no known-hosts
file: a server with another key is refused until the configuration changes.

Pin every host key the server offers. A server usually has several, for
example an Ed25519, an ECDSA and an RSA key, and the SSH library, not the
guard, chooses which of them the key exchange uses: phpseclib 3 prefers
Ed25519, then ECDSA, then RSA. If only the RSA key of such a server is
pinned, phpseclib negotiates the Ed25519 key, and every connection is
refused with :literal:`host_key_rejected` and reported like a server that
presents a foreign key. If you can pin only some of the keys, restrict the
library to their types in the callback, before the key exchange:

.. code-block:: php
    :caption: In the callback, when only the RSA key of the server is pinned

    $sftp->setPreferredAlgorithms([
        'hostkey' => ['rsa-sha2-512', 'rsa-sha2-256'],
    ]);

Obtain the keys from the server operator, or read them from the server and
confirm them through a second channel:

.. code-block:: bash
    :caption: Read the host keys and show their fingerprints for comparison

    ssh-keyscan archive.erp.internal.example > hostkeys.txt
    ssh-keygen -lf hostkeys.txt

A key read over the network is only as trustworthy as that network path.
Compare the fingerprints with the ones the operator gives you before you
configure the keys. Use the key type and the base64 value of each line as
an entry, without the leading host name.

:literal:`http-guard:connection-check` prints the SHA-256 fingerprints of the
pinned keys in the notation of :literal:`ssh-keygen -l`, so a review can
compare them without decoding the keys.

To rotate a key, pin the old and the new key together, deploy, let the server
switch and remove the old key afterwards. A profile accepts up to eight keys.
Certificates issued by an SSH certificate authority are not supported.

.. _connections-ssh-scope:

What the guard does and does not protect
========================================

The guard protects the destination of the connection:

*   Only the host and port of the profile can be reached. In
    :literal:`enforce` mode the host is resolved by the controlled resolver,
    and every address must lie inside the profile's networks; operator
    restrictions and the fixed address restrictions apply.
    :literal:`observe` mode reports a violation without refusing it; see
    :ref:`connections-operations-modes`.
*   In :literal:`enforce` mode the stream is connected to an approved IP
    literal, and the connected peer is checked before the stream is returned.
*   Expiry, decision events and the diagnostic command work as for the other
    connection types.
*   The profile must carry host keys. In every mode, no socket of such a
    profile exists before the key that the library reported was found among
    them. In :literal:`enforce` and :literal:`observe` mode a refused key is
    also reported as a decision event.

It does not protect what happens on the stream:

*   The guard compares the key that your callback returns. It cannot verify
    that the library proved possession of that key, and it cannot stop a
    callback that logs in before it returns. A callback that returns a fixed
    key, or the key of a library call that does not verify the server's
    signature, authenticates nothing: a machine that answers on the approved
    address, or anyone on the network path, could then pose as the server.
*   The connect timeout ends with the TCP connect. The key exchange inside
    the callback runs under the timeouts of the library.
*   Key exchange, ciphers, authentication and channels are the library's.
    Keep it updated.
*   A command passed to :php:`exec()` is interpreted by a shell on the
    server. Never build it from untrusted input; pass fixed commands and
    validated arguments.
*   SFTP paths are passed to the server by the library. The path rules of
    the FTP client in :ref:`connections-usage-paths` do not apply; validate
    names yourself.
*   An SSH session can open forwarded connections from the server to other
    hosts. The guard does not see them. Do not expose forwarding or a shell
    to untrusted input.
*   Private keys and passwords are yours to store and load. Do not put them
    into the policy configuration.
*   Read and write timeouts after the connect belong to the library, for
    example :php:`setTimeout()` in phpseclib.

.. _connections-ssh-other:

Other SSH and FTP libraries
===========================

*   **PHP's SSH2 extension:** :php:`ssh2_connect()` takes a host and a port
    and opens its own connection. It cannot use the guarded stream, so a
    connection made with it does not pass the guard.
*   **cURL with** :literal:`sftp://` **or** :literal:`scp://`: not offered by
    this extension. Host-key pinning depends on the SSH backend cURL was
    built with; see :ref:`adr-0019`.
*   **PHP's FTP extension:** opens its own connection as well. Use the file
    transfer client in :ref:`connections-usage-files` instead.

A library is suitable when it accepts an open stream resource and reports
the server's public host key before authentication.
