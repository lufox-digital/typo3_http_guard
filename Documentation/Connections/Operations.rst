.. _connections-operations:

===========================
Operating bound connections
===========================

This page is for administrators who run integrations with connection profiles.
It says what PHP and libcurl have to provide, how to check a profile before its
first use, what the log shows and which limits to plan for.

.. contents:: On this page
    :local:

.. _connections-operations-requirements:

Runtime requirements
====================

*   **File transfers** need PHP's cURL extension with libcurl 7.60.0 or
    later and FTP support. In 7.59.0, the first release with the pin for
    several addresses, a server reply could corrupt memory in the FTP code
    (CVE-2018-1000300). :literal:`ftps` and :literal:`ftpes` also need FTPS
    support and a TLS backend in libcurl. :literal:`ftpes` needs libcurl
    7.79.0 or later: in older releases a server reply could cancel the
    required TLS upgrade (CVE-2021-22946, CVE-2021-22947). A distribution
    that carries a fix in an older release cannot be recognised and is
    refused as well.
*   :literal:`ftps` and :literal:`ftpes` to a profile whose host is an IP
    address are refused on libcurl 8.5.0 to 8.6.x built with mbedTLS: those
    releases do not check the certificate of such a host (CVE-2024-2466).
*   An upload over :literal:`ftps` or :literal:`ftpes` uses TLS 1.2 when
    libcurl is older than 8.9.0, for example on Ubuntu 22.04 and 24.04,
    Debian 11 and 12 and RHEL 8 and 9. Over TLS 1.3, such a libcurl closes
    the data connection too early, and a server such as vsftpd then keeps
    only a part of the file. A download or a directory list over
    :literal:`ftps` uses TLS 1.2 when libcurl is older than 7.63.0, for
    example on RHEL 8. Such a libcurl does not resume a session in TLS 1.3,
    and by default vsftpd and ProFTPD refuse a data connection that does
    not. If the server accepts only TLS 1.3, these operations end with
    :literal:`tls_failed` before the login. The same happens with a server
    that offers no TLS 1.2 for its certificate. An example is vsftpd 3.0.5
    on Alpine Linux 3.22 with an ECDSA certificate and without the setting
    :literal:`ssl_ciphers`. Each of these changes solved it in a test with
    this server: set :literal:`ssl_ciphers=HIGH`, use an RSA certificate, or
    run PHP with a newer libcurl (tested with 8.14.1).
*   With libcurl 8.6.0, a download or a directory list over :literal:`ftps`
    or :literal:`ftpes` can stall and end with :literal:`timeout`, for
    example with vsftpd. That is a fault of this libcurl release alone.
*   A profile whose approved addresses include an IPv6 address needs a
    libcurl with IPv6 support for file transfers. Releases before 7.78.0
    skip a pin they cannot use and resolve the name themselves, so the
    client refuses instead. :literal:`http-guard:connection-check` applies
    the same check to the addresses it approves.
*   **Sockets** need PHP's stream socket functions. A :literal:`tls` profile
    needs the OpenSSL extension.

A missing capability is reported as :literal:`transport_unsupported`. There
is no fallback to an unpinned or unencrypted connection.

.. _connections-operations-diagnostics:

Diagnostic command
==================

:literal:`http-guard:connection-check` writes JSON, like the commands in
:ref:`operations-diagnostics`. It never opens a connection to the target and
sends no credentials. With a profile ID it resolves the host; with
:literal:`--no-dns` it stays offline.

.. code-block:: bash
    :caption: Composer project; replace the CLI path for classic projects

    vendor/bin/typo3 http-guard:connection-check
    vendor/bin/typo3 http-guard:connection-check erp-files
    vendor/bin/typo3 http-guard:connection-check erp-archive --no-dns

Without an ID the command lists all profiles and exits with 0:

.. list-table:: Fields of an inventory entry
    :header-rows: 1
    :widths: 28 72

    * - Field
      - Meaning
    * - :literal:`id`, :literal:`target`
      - Profile ID and its scheme, host and effective port.
    * - :literal:`client`
      - :literal:`fileTransfer`, :literal:`socket` or :literal:`sshSocket`:
        the factory method that accepts this profile, :php:`fileTransfer()`,
        :php:`openSocket()` or :php:`openSshSocket()`.
    * - :literal:`transportSecurity`
      - :literal:`tls`, :literal:`ssh` or :literal:`none`. :literal:`ssh`
        means that pinned host keys exist; the SSH library must still
        verify them, see :ref:`connections-ssh`. :literal:`none` marks
        :literal:`ftp` and :literal:`tcp`.
    * - :literal:`dataPorts`
      - First and last port the FTP server may name for the data connection;
        :literal:`null` for every other scheme.
    * - :literal:`hostKeyFingerprints`
      - SHA-256 fingerprints of the pinned SSH host keys.
    * - :literal:`reviewOverdue`, :literal:`expired`
      - :literal:`reviewAfter` has passed; :literal:`expiresAt` has passed.

With an ID the command evaluates the profile as a client in
:literal:`enforce` mode would, up to the point where a connection would be
opened. In :literal:`observe` and :literal:`disabled` mode, a negative result
does not prove that a client stops: it also tries to connect when the profile
has expired, the policy refuses the address, the host is unverified or a proxy
variable is set; see :ref:`connections-operations-modes`. In these two modes the
command does not check whether libcurl can use an approved IPv6 address.

.. code-block:: json
    :caption: Output for a permitted profile (policy revision shortened)

    {
        "mode": "enforce",
        "decision": "allow",
        "reasonCode": null,
        "profileId": "erp-files",
        "policyRevision": "99826ccff46c…",
        "target": "ftpes://files.erp.internal.example:21",
        "client": "fileTransfer",
        "transportSecurity": "tls",
        "dataPorts": [1024, 65535],
        "hostKeyFingerprints": [],
        "reviewOverdue": false,
        "expired": false,
        "connectionOpened": false,
        "diagnosticOnly": true
    }

.. list-table:: Exit codes of :literal:`http-guard:connection-check`
    :header-rows: 1
    :widths: 12 88

    * - Code
      - Meaning
    * - 0
      - Inventory, or the policy allows the profile and the runtime can
        enforce it.
    * - 2
      - Refusal: :literal:`deny`, or :literal:`would_deny` in
        :literal:`observe` mode. This includes an expired profile. An unknown
        ID is :literal:`deny` in every mode, and :literal:`message` names it.
    * - 3
      - Invalid configuration (:literal:`deny`), or :literal:`unverifiable`: a
        missing runtime capability (:literal:`transport_unsupported`) or a
        proxy variable in the process (:literal:`proxy_unsupported`).
    * - 4
      - :literal:`unverifiable`: the host could not be verified. DNS failed, or
        :literal:`--no-dns` was used for a DNS name without a static entry.

:literal:`connectionOpened=false` means what it says: the command did not
contact the server. It does not test reachability, credentials, the server
certificate or the SSH host key. Run it as the user and in the environment
of the web or worker process; proxy variables and resolver results of
another shell say nothing about that process.

.. _connections-operations-events:

Decision events
===============

In :literal:`enforce` and :literal:`observe` mode, every operation of a file
transfer client and every :php:`openSocket()` or :php:`openSshSocket()` call
produces one policy decision. The diagnostic command reports its evaluation as
well, in every mode, except when :literal:`--no-dns` ends it because the host is
a DNS name without a static entry. A server key that is not pinned in an SSH
profile produces a second event with the decision :literal:`deny` and the reason
:literal:`endpoint_mismatch`. A refused passive reply of an FTP server does
the same; in :literal:`observe` mode its decision is :literal:`would_deny`,
and the transfer continues. The clients report no event in :literal:`disabled`
mode. An unknown or removed profile ID produces no event in any mode: the
factory refuses it with :literal:`grant_invalid` before a client exists, so
only the exception in the calling code shows it.

Events are reported through the same reporter, with the same log channel,
message and fields as HTTP decisions; see :ref:`operations-logging`. For a
connection, :literal:`profileId` is the connection profile ID,
:literal:`scheme` the scheme of the profile and :literal:`port` its port.
All events of one operation or one socket call carry the same correlation ID.
Host logging follows :literal:`logging.hostMode`. Paths, file names, user
names, passwords and server replies are never part of an event.

As for HTTP, permitted decisions are not logged unless
:literal:`logging.allowedSampleRate` is raised. Refusals by the client
itself, for example an invalid path, are reported as :literal:`deny` events
with their reason code and are subject to
:literal:`logging.denyRateLimitPerMinute` like all refusals.

The backend module counts these events together with those of HTTP requests
once recording is switched on, but not the evaluations of
:literal:`http-guard:connection-check`; see :ref:`control-center`.

A connection that was permitted but failed is **not** a decision event. The
client throws :php:`OutboundConnectionException`; log its
:php:`category()` in your service, as the examples in
:ref:`connections-usage` do.

.. _connections-operations-reasons:

Reason codes for connections
============================

The codes are the fixed values from :ref:`operations-reasons`. The following
table lists what triggers them for connection profiles.

.. list-table:: Reason codes of a refused connection
    :header-rows: 1
    :widths: 26 40 34

    * - Code
      - Trigger
      - Next step
    * - :literal:`grant_invalid`
      - Unknown or removed profile ID, the ID of an HTTP endpoint profile,
        or an expired profile. An unknown or removed ID is refused without
        an event.
      - Check the ID and :literal:`expiresAt`. The message of the exception
        names the profile.
    * - :literal:`endpoint_mismatch`
      - A resolved address lies outside :literal:`allowedCidrs`, the profile
        belongs to the other client type, an SSH server showed a host key that
        is not pinned in :literal:`hostPublicKeys` (only in the event; the
        code receives :literal:`host_key_rejected`), or the passive reply of
        an FTP server names another address or a port outside
        :literal:`dataPorts`.
      - Compare the complete address list of the host with the profile; use
        the factory method named in :literal:`client`. For a host key that is
        not pinned, ask the operator of the server to confirm the new key
        before changing the profile; see :ref:`connections-ssh-host-keys`. For
        an FTP server behind address translation, configure its passive
        address and port range so that its replies name the address the client
        connects to.
    * - :literal:`address_forbidden`
      - An address matches :literal:`deniedCidrs` or a fixed restriction,
        or is a loopback address without :literal:`allowLoopback`.
      - Review the address with the operator. A fixed restriction cannot
        be lifted by a profile.
    * - :literal:`resolution_unverified`
      - DNS returned nothing usable or could not be reached.
      - Check DNS and :literal:`resolver.staticHosts`.
    * - :literal:`resolution_limit`
      - The host resolves to more addresses than the resolver accepts, its
        CNAME chain is too long, or the chain contains a cycle.
      - Correct the DNS data; the resolver never shortens the address list.
    * - :literal:`invalid_target`
      - A remote path violates the rules in
        :ref:`connections-usage-paths`.
      - Correct the calling code; do not work around the path rules.
    * - :literal:`option_forbidden`
      - A timeout or size limit outside its range, an empty user name, for
        example because the process does not have the environment variable,
        credentials with control characters or excess length, or a sink or
        source that is not a stream. Refused credentials leave no event.
      - Check the environment of the web or worker process, then correct the
        calling code.
    * - :literal:`transport_unsupported`
      - A runtime requirement is missing, the transfer could not be
        configured, or the connected peer was not an approved address.
      - Check :ref:`connections-operations-requirements`. A peer mismatch
        on a supported runtime is a defect: report it.
    * - :literal:`proxy_unsupported`
      - One of :literal:`http_proxy`, :literal:`https_proxy`,
        :literal:`all_proxy`, :literal:`no_proxy`, :literal:`ftp_proxy` and
        :literal:`ftps_proxy`, in any letter case, has a value in the
        environment of the process (:literal:`enforce` mode). This refuses
        every connection type, sockets included.
      - Look for these variables in the environment of the web or worker
        process; neither the refusal nor
        :literal:`http-guard:connection-check` names them, and
        :literal:`http-guard:doctor` lists only the first four.
        Remove the variable for this process. Connections through a proxy
        are not supported.
    * - :literal:`configuration_invalid`
      - The configuration, including a connection profile, is invalid.
      - Run :literal:`http-guard:config-check`, which names every mistake.

.. _connections-operations-failures:

Failure categories
==================

:php:`OutboundConnectionException::category()` returns one of the following
fixed values. The message of the exception contains nothing else.

.. list-table:: Categories of a failed connection
    :header-rows: 1
    :widths: 28 72

    * - Category
      - Meaning
    * - :literal:`connect_failed`
      - No TCP connection: refused, unreachable or, outside
        :literal:`enforce` mode, a host name that did not resolve.
    * - :literal:`timeout`
      - The connect timeout or the timeout of the whole operation was
        reached, or the server took longer than the connect timeout to answer
        one FTP command.
    * - :literal:`tls_failed`
      - The TLS handshake failed, the certificate was not accepted for the
        host or address of the profile, the CA file could not be used, or
        the server refused the required TLS upgrade. Before the login, it can
        also mean that the server accepts only TLS 1.3 and that libcurl is
        too old for it; see :ref:`connections-operations-requirements`. After
        a successful login the server may also have refused the file; see
        below the table.
    * - :literal:`authentication_failed`
      - The server refused the login.
    * - :literal:`host_key_rejected`
      - The key exchange in :php:`openSshSocket()` reported a server key
        that is not pinned in the profile, or no key. The stream is closed.
    * - :literal:`remote_not_found`
      - The server did not send the file or the listing: it does not exist,
        or the server refused to send it.
    * - :literal:`remote_denied`
      - The server refused an upload, a deletion or a change of directory,
        for example for missing permissions, or it reported a full disk
        during an upload with the code 552. A directory that does not exist is
        reported here for every operation, and so is every failed delete,
        including that of a file that does not exist.
    * - :literal:`size_limit_exceeded`
      - More bytes arrived than :php:`$maxBytes` allows, or the server
        states a larger size.
    * - :literal:`transfer_failed`
      - Everything else: an interrupted transfer, an unexpected server reply,
        a disk of the server that filled up during an upload and was reported
        with another code, or a local sink or source that failed.

For file transfers the category is derived from the libcurl error number,
which :php:`nativeCode()` returns. A server decides freely which reply it sends,
so do not derive security decisions from the difference between
:literal:`remote_not_found` and :literal:`remote_denied`. A certificate that
the client refuses on the data connection of :literal:`ftps` or
:literal:`ftpes` is reported as :literal:`tls_failed` or, depending on
timing, as :literal:`transfer_failed`: libcurl may first ask the server for
another data connection and then reports an unexpected reply to that
request. The refused connection carries no file data in either case.

Some servers, for example ProFTPD, also close the data connection of
:literal:`ftps` and :literal:`ftpes` when they refuse a file. libcurl can then
end with the broken handshake before it reads the refusal. A download of a file
that exists but that the account may not read is reported as
:literal:`tls_failed` in this case. If the same profile transfers other files,
check the permissions of the account before the certificate. An upload that such
a server refuses can end with the policy refusal :literal:`endpoint_mismatch`
when the server also names another address in its reply to :literal:`PASV`. Over
IPv6, an upload or a directory list that such a server refuses can be reported
as :literal:`transfer_failed`. Over IPv4 the same applies to a directory list
that ProFTPD refuses with the code 450, which can also mean a directory without
files.

If the TLS handshake of the data connection fails for another reason, two
settings of a server can still make it look like a refused file. When the server
refuses :literal:`SIZE` for every file, a download can be reported as
:literal:`remote_not_found`. When it accepts :literal:`EPSV` but refuses
:literal:`PASV`, an upload can be reported as :literal:`remote_denied` and a
directory list as :literal:`remote_not_found`. When a profile fails in this way
with every file, check the certificate and the TLS settings of the server first.

.. _connections-operations-modes:

Modes
=====

The clients follow the global :literal:`mode` from
:ref:`configuration-mode`. There is no mode per connection.

.. list-table:: Behaviour of the connection clients by mode
    :header-rows: 1
    :widths: 16 84

    * - Mode
      - Behaviour
    * - :literal:`enforce`
      - The host is resolved by the controlled resolver and every address
        is checked. The connection is opened to an approved address only,
        and the connected peer is compared with it. A proxy variable in the
        process leads to :literal:`proxy_unsupported`.
    * - :literal:`observe`
      - The same evaluation runs and is reported as :literal:`would_deny`
        or :literal:`unverifiable`, but the connection is then opened by
        host name through the system resolver, without a pin. A proxy
        variable is reported and not used.
    * - :literal:`disabled`
      - No evaluation and no event. The connection is opened by host name.

The following holds in every mode: only configured profiles can be used, the
client type must match, paths and credentials are validated, FTP runs in
passive mode and never connects to an address from the server's reply, TLS is
verified and required where the scheme says so, an SSH server key must be
pinned in the profile, and no proxy is used. These clients therefore never
behave like an unguarded client, but only :literal:`enforce` binds the
connection to the checked addresses.

.. _connections-operations-rollout:

Introducing a connection
========================

1.  Record purpose, owner and the exact server addresses. Add the profile
    with the narrowest networks, a :literal:`reviewAfter` date and, for a
    temporary integration, :literal:`expiresAt`.
2.  For :literal:`sftp` and :literal:`ssh`, obtain the host key through a
    trusted channel; see :ref:`connections-ssh-host-keys`.
3.  Run :literal:`http-guard:config-check` and
    :literal:`http-guard:connection-check <id>` in the target environment.
4.  Replace the existing connection code by the guarded client. A direct
    :php:`ftp_connect()`, :php:`fsockopen()` or cURL call that stays in the
    code is not affected by the profile.
5.  Test one permitted operation and one refusal, for example with a
    profile whose networks do not contain the server address.
6.  Keep the egress rules of the firewall. The guard does not replace
    them; it adds a check inside the application.

.. _connections-operations-changes:

Changes and revocation
======================

A changed or removed profile takes effect like every configuration change: for
web requests after a few seconds or, if OPcache does not check file timestamps,
only after a reload of PHP-FPM; in long-lived workers after their restart. See
:ref:`operations-changes`. The factory and the clients it created keep the
configuration they were created with. In a worker that keeps running, they go
on using a profile that a deployment changed or removed, until the worker is
restarted. An operation that is already running is not interrupted.

To revoke a connection, remove its profile, deploy, rebuild the caches and
restart PHP-FPM and all workers. A removed profile is refused with
:literal:`grant_invalid` in every mode. Setting :literal:`expiresAt` to a
moment in the past refuses new operations in :literal:`enforce` mode only: in
:literal:`observe` mode the expired profile is reported as
:literal:`would_deny` and still connects, and in :literal:`disabled` mode it
connects without an event.
Changing a password or a key on the server is a separate step: the profile
holds no credentials.

.. _connections-operations-limits:

Limits to plan for
==================

*   The guard sees only connections made with its clients. It does not find
    or block other FTP, SSH or socket code in the installation.
*   :literal:`caFile` works differently per client and is not a pin. For a
    :literal:`tls` socket, PHP trusts only the authorities in that file,
    unless :literal:`openssl.capath` is set in :file:`php.ini`. For
    :literal:`ftps` and :literal:`ftpes`, the file replaces the CA bundle
    file of libcurl, and the CA directory that libcurl was built with stays
    trusted beside it; PHP offers no way to switch that directory off. On
    such a build, a certificate issued by an authority of the system store is
    accepted for the profile's host name as well.
*   In passive mode the FTP server names the port of the data connection.
    The client connects only to the address of the control connection and, in
    :literal:`enforce` mode, only to a port inside :literal:`dataPorts`.
    Within that range the server decides, for :literal:`ftp`, :literal:`ftpes`
    and :literal:`ftps`. With :literal:`ftp`, the bytes of an upload reach
    whatever service listens on the port. With :literal:`ftps` and
    :literal:`ftpes`, that service receives a TLS handshake and no file data,
    unless it presents a certificate that is valid for the profile's host
    name. Set :literal:`dataPorts` to the passive range of the server and keep
    other services out of it.
*   :literal:`ftp` cannot prove which server answers. Anyone on the network
    path can answer in its place, read the credentials, choose a port in
    :literal:`dataPorts` and read or replace the files. Use
    :literal:`ftpes`, :literal:`ftps` or :literal:`sftp` wherever the server
    offers one of them.
*   Before PHP 8.6, a signal handler that throws can end the check of a
    server reply. This needs :php:`pcntl_async_signals(true)` and a signal
    at the moment the reply arrives. libcurl then takes the reply as
    accepted: the transfer fails with the exception of the handler, but a
    connection to a port outside :literal:`dataPorts`, still on the address
    of the control connection, can be opened before that. It carries no
    contents of an upload, and no event reports it. Let such a handler set a
    flag instead of throwing.
*   The proxy check reads the environment of the PHP process. Under plain
    CGI the web server places request headers in that environment, so a
    request header :literal:`Proxy` becomes :literal:`HTTP_PROXY`; the check
    then refuses in :literal:`enforce` mode. Let the web server remove that
    header.
*   libcurl 8.10.0 to 8.22.0 can loop without end when an FTP server never
    completes a reply; the timeout of the operation does not end that loop
    (CVE-2026-92387, fixed in 8.14.3, 8.16.2, 8.20.2 and 8.23.0). The client
    does not refuse these releases, because a fixed distribution package
    cannot be told from an affected one. With a libcurl before 8.6.0, a server
    that sends one line without an end at several gigabits per second can also
    outlast the timeout. Keep libcurl patched, and give command-line jobs that
    transfer files an outer run-time limit.
*   After :php:`openSocket()` or :php:`openSshSocket()` returns, the
    protocol on the stream is outside the guard. For SSH the guard compares
    the server key your callback returned; the verification of the server's
    signature is the library's.
*   :literal:`ftp` and :literal:`tcp` are not encrypted. Credentials and
    content can be read and changed on the network path.
*   The controls were tested against local test servers only; see
    :ref:`adr-0019` for what was and was not exercised.
