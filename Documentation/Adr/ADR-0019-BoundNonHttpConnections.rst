.. _adr-0019:

==================================================================
ADR-0019: Bound clients for outbound connections that are not HTTP
==================================================================

:Status: Accepted
:Date: 2026-12-06
:Relation: Extends the scope of ADR-0001 to explicitly integrated non-HTTP
    clients. Applies ADR-0004, ADR-0005, ADR-0006, ADR-0012 and ADR-0017 to
    them. The HTTP transports of ADR-0007 are unchanged.

.. _adr-0019-context:

Context
=======

Applications also open outbound connections that are not HTTP: file exchange
over FTP, FTPS or SFTP, remote commands over SSH and other protocols on plain
TCP or TLS sockets. A host name taken from a record, an import or a
configuration form can direct such a connection at an internal service just
as a URL can. The guarded HTTP path does not see these connections.
:ref:`adr-0001` names direct sockets as outside its scope, and the kernel
rejects every non-HTTP URL with :literal:`scheme_forbidden`.

The address policy itself does not depend on HTTP: host normalization,
controlled resolution (:ref:`adr-0017`), classification of every resolved
address, operator restrictions, bound profiles (:ref:`adr-0006`), pinning of
the connection to the approved addresses (:ref:`adr-0005`), the three modes
(:ref:`adr-0004`) and decision events (:ref:`adr-0012`). What had to be
decided is which non-HTTP transports can be bound to that policy without
weakening it, because each protocol has its own ways around an address check.

.. list-table:: Protocols considered and their risks beyond the destination address
    :header-rows: 1
    :widths: 24 76

    * - Protocol
      - Risk
    * - FTP
      - A second connection carries the data. In passive mode the server
        names an address (PASV) that can point the client at a third host;
        in active mode (PORT, EPRT) the server connects back to the client.
        Commands are text lines: CR, LF or NUL in a path or credential ends
        one command and starts another. Credentials and data are cleartext.
        libcurl also honours :literal:`ftp_proxy`, :literal:`all_proxy` and
        :file:`.netrc`.
    * - FTPS with explicit TLS (AUTH TLS)
      - As FTP. In addition a server reply must not be able to cancel the
        required upgrade or to carry replies across it (CVE-2021-22946,
        CVE-2021-22947), and CCC must not return the control connection to
        cleartext.
    * - FTPS with implicit TLS
      - As FTP for commands and data connections. TLS starts before the
        first protocol byte.
    * - SFTP, SCP, SSH command execution
      - The host key is the only server identity: without a pinned key, a
        redirected connection receives the credentials. SSH libraries may
        read user configuration, known-hosts files, agents and default
        identities that change the destination or the accepted keys.
        Commands for exec and SCP are interpreted by a remote shell, and an
        SSH session can open forwarded connections from the server.
    * - SMTP, IMAP, LDAP, databases, Redis
      - Each has its own injection rules, upgrade commands, referrals (LDAP)
        and authentication exchange.

.. _adr-0019-decision:

Decision
========

Non-HTTP connections are **bound only**. A connection needs a reviewed
connection profile under the new root key :literal:`connections`: scheme,
host, port, permitted networks, purpose, owner and optional review and expiry
dates. No method accepts a host, a port or a URL, and no default reaches an
unconfigured destination, whether public or private. Connection and endpoint
identifiers are disjoint, and each kind has its own context type; a
connection profile cannot be used through the HTTP factory or the reverse.
The HTTP configuration and its behavior are unchanged, and an installation
without connection profiles keeps its policy revision.

The kernel has a second planning entry, :php:`PolicyEngine::planConnection()`.
It accepts only a context issued by the registry for a connection profile,
resolves the host of that profile with the configured resolver, checks every
address against operator restrictions, address classes and the profile's
networks, and returns the approved address literals.
:php:`evaluateConnection()` provides the diagnostic decision and
:php:`assertCurrentConnection()` repeats the binding and expiry check
immediately before the network call. Decisions use the existing event format
and the existing reason codes; no reason code was added.

Two transports consume that plan:

* **File transfer for FTP, explicit FTPS and implicit FTPS** through libcurl,
  with one single-use handle per operation: download with a size limit,
  upload, name listing and delete. :literal:`FileTransferOptions` writes out
  the complete option set. The approved addresses are pinned with
  :literal:`CURLOPT_RESOLVE`. Only the profile's protocol is enabled and no
  redirect protocol. Proxies are disabled, and process proxy variables are
  rejected first. Transfers are passive only with
  :literal:`CURLOPT_FTP_SKIP_PASV_IP`, so the data connection goes to the
  address of the control connection; :literal:`PORT` and :literal:`EPRT` are
  never sent. libcurl hands each server reply to its header callback before it
  acts on it. In enforce mode the callback ends the transfer when a PASV reply
  names another address than the control connection reached, when an EPSV
  reply carries an address, when either names a port outside
  :literal:`dataPorts` of the profile (1024 to 65535 unless given), or when it
  is written in a form that the check does not read exactly as libcurl does.
  No data connection exists at that point. The refusal is reported as
  :literal:`endpoint_mismatch`. In observe mode the same replies are reported
  as :literal:`would_deny` and the transfer goes on; in disabled mode replies
  are not checked. :literal:`dataPorts` is therefore a limit in enforce mode
  only. Connections are fresh, without reuse, DNS cache or :file:`.netrc`.
  This includes the process-wide DNS cache that PHP 8.2 and 8.3 switch on for
  every handle: in it, libcurl 7.60.x keeps an address that an earlier handle
  cached and ignores the pin, so the client switches it off. Both FTPS forms
  require TLS 1.2 or newer for control and data connections with certificate
  and host-name verification and without :literal:`CCC`. Paths are absolute
  lists of literal segments; a path or credential with a control character is
  refused before a handle exists. In enforce mode the connected peer must be
  one of the approved addresses before a data connection opens and again after
  the transfer. The other modes connect without a pin and do not compare the
  peer. libcurl does not rely on the size a server states, because it would
  end a download there and could report success. The client asks for the size
  itself, reads it from the opening reply otherwise, and fails a download that
  delivers another number of bytes than a stated size above 0. libcurl before
  7.87.0 still ends a download at the size in the opening reply. An upload
  over TLS stays at TLS 1.2 with libcurl before 8.9.0: such a release closes a
  data connection in TLS 1.3 before the session tickets of the server have
  arrived, and the reset that follows can cut the file. Downloads and listings
  stay at TLS 1.2 with libcurl before 7.63.0: such a release does not resume
  a session in TLS 1.3, which many servers demand of a data connection.
  A libcurl with wolfSSL keeps TLS 1.3 in all these cases, because libcurl
  offers no highest version for it.
* **A guarded socket** for :literal:`tcp`, :literal:`tls`, :literal:`ssh` and
  :literal:`sftp` profiles. In enforce mode the connector dials approved IP
  literals only and accepts the stream only when the connected peer is the
  literal it dialled. In every mode, for :literal:`tls` it performs a TLS 1.2
  or 1.3 handshake itself and verifies the certificate against the configured
  host.
  It also requires a dNSName entry of the certificate for a host name and an
  iPAddress entry for an IP literal (RFC 9525), because PHP's name check alone
  would accept the common name and, for an address, a DNS name that spells it.
  The caller speaks its protocol over the returned stream. A profile for SSH
  must pin at least one server public key and is served by
  :php:`openSshSocket()` only. That method runs the key exchange of the
  caller's SSH library in a callback on the connected stream and returns a
  socket only when the server key the callback reports is one of the pinned
  keys. Any other result closes the stream and raises the failure category
  :literal:`host_key_rejected` in every mode; in :literal:`enforce` and
  :literal:`observe` mode it is also reported as a :literal:`deny` decision
  with the reason :literal:`endpoint_mismatch`. :php:`openSocket()` refuses an
  SSH profile. There is no trust-on-first-use.

The extension ships no SSH implementation. SFTP and remote commands use an
SSH library that accepts an open stream, such as phpseclib 3, over the
guarded socket; see :ref:`connections-ssh`.

Missing capabilities fail closed with :literal:`transport_unsupported`:
libcurl older than 7.60.0, a build without FTP or, for FTPS, without TLS
support, and explicit FTPS on libcurl older than 7.79.0, the first release
with the fixes for the two CVEs above. A distribution backport of those fixes
cannot be detected and is not assumed. Two further cases are refused: FTPS
to an IP literal on libcurl 8.5.0 to 8.6.x built with mbedTLS, which does not
check the certificate of such a host (CVE-2024-2466), and a pin that
contains an IPv6 address on a libcurl without IPv6 support, because releases
before 7.78.0 skip such a pin and resolve the name themselves.

The version rules follow one criterion. A release is refused when a stated
protection of the client silently does not hold in it (the pin, the required
TLS upgrade, the certificate check) and the case is recognisable from
:php:`curl_version()`, and 7.59.0 is refused because a server reply can
corrupt memory in its FTP code (CVE-2018-1000300). Where an option restores
the protection, the client sets the option instead of refusing the release:
the process-wide DNS cache of libcurl 7.60.x is switched off, as described
above. The rules do not assert a patch level.

In :literal:`observe` mode a connection is evaluated and reported, then
opened by host name without a pin. In :literal:`disabled` mode it is neither
evaluated nor reported. The properties of the clients themselves hold in
every mode: only a configured profile of the matching client type, path and
credential validation, passive mode with a data connection to the control
address only, TLS
verification, the pinned SSH host keys, no proxy and the capability checks.
An expired profile is refused in :literal:`enforce` mode only; removing the
profile revokes it in every mode.

.. _adr-0019-alternatives:

Alternatives considered
=======================

* **Allow unbound public destinations, as the public HTTP path does:**
  rejected. A file-transfer or shell account belongs to a known server. A
  public default would add an SSRF surface without a use case.
* **libcurl for SFTP and SCP:** not adopted now. In the libcurl 8.5.0 sources
  read for this decision, only the libssh2 backend compares
  :literal:`CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256`. The libssh backend evaluates
  the MD5 option and known-hosts files instead and parses the user's SSH
  configuration; the wolfSSH backend has no host-key option. A strict key pin
  would depend on the SSH backend of the installed libcurl, and no SSH server
  was available to qualify one.
* **PHP's FTP extension:** its connect functions take a host name and open
  their own socket. The API has no option to pin an approved address under a
  verified name and none for certificate verification.
  :literal:`FTP_USEPASVADDRESS` covers the PASV address only.
* **PHP's SSH2 extension:** :php:`ssh2_connect()` opens its own connection
  and cannot adopt the guarded stream; its documented fingerprint API offers
  MD5 and SHA-1 only. The extension was not installed where this decision was
  made. Connections made with it remain outside the guard.
* **Ship an SSH implementation or require phpseclib:** rejected. Every
  installation would carry a cryptographic dependency, including those that
  use HTTP only.
* **Hand an approved address to the caller:** rejected. The guard could then
  neither check the connected peer nor own the stream.

.. _adr-0019-consequences:

Consequences
============

Integrations for FTP, FTPS, SFTP, SSH and socket protocols can reuse the
reviewed address policy, its diagnostics and its decision events. Each one
needs a profile and trusted service code that names it.

The guard chooses and verifies the peer address. It does not parse what is
spoken over a guarded socket. For SSH this means: the library performs key
exchange, authentication and channel handling. The guard enforces that the
key the library reports is compared with the pinned keys before a socket
exists. It cannot verify that the library checked the server's signature
with that key, and it cannot stop a callback that sends credentials before
it returns. The caller must not build commands from untrusted input and must
not expose forwarding.

The following is deliberately not part of this decision and is future work:

* SFTP and SCP through libcurl, including a pin design per SSH backend.
* Rename, directory creation and atomic upload. An interrupted upload can
  leave a partial file on the server.
* A path restriction per profile. The server account defines what a path
  can reach.
* Protocol clients for SMTP, IMAP, LDAP, databases or Redis. They are
  possible only as caller-owned protocols over :literal:`tcp` or
  :literal:`tls` sockets.
* Proxy support. A process proxy variable is rejected in enforce mode.

Further limits: cleartext :literal:`ftp` exposes credentials and data to the
network path. Within :literal:`dataPorts` the server still chooses the port
of the data connection, for all three FTP schemes. With :literal:`ftp`, a
server or an on-path attacker can direct upload bytes to another service in
that range on the control address. With :literal:`ftps` and
:literal:`ftpes`, the service on that port receives a TLS handshake and no
file data unless it presents a certificate valid for the profile's host
name. The profile should therefore name the passive port range of the server.
A cleartext control connection carries no proof of the server's identity:
an on-path attacker can answer in its place, read the credentials and
replace the files, and no check of the client can detect that. The pin of
the approved addresses is what keeps credentials from another peer; the peer
check may run after the login, because libcurl 8.24.0 reports the address of
the control connection only then. Each approved address in turn gets an equal
share of the connect time that is left, the last one all of it. The
handshake of a :literal:`tls` profile has the time of its connect attempt
again, so opening one can take about twice the connect timeout.

For FTPS, libcurl accepts the common name of a certificate that has no
alternative names at all. The client leaves that check to libcurl, as the HTTP
transports do.

:literal:`caFile` differs per client. A :literal:`tls` socket trusts only
that file unless :literal:`openssl.capath` is set. For FTPS the file
replaces the CA bundle file of libcurl, while the CA directory of the
libcurl build stays trusted, because PHP cannot unset it.

libcurl stays part of the trusted base. One known defect is documented and
not refused: libcurl 8.10.0 to 8.22.0 can loop without end when an FTP server
never completes a reply, and the transfer timeout does not end the loop
(CVE-2026-92387, fixed in 8.14.3, 8.16.2, 8.20.2 and 8.23.0). It affects
availability only, and a refusal would also hit distribution packages that
carry the fix.

Before PHP 8.6, an exception that a signal handler throws at the start of a
libcurl callback lets libcurl take the reply as accepted. A connection to a
port outside :literal:`dataPorts` on the control address can then be opened; it
carries no contents of an upload. Preventing it would mean taking over the
signal handling of the application for the time of a transfer.

Stack traces show placeholders for paths, contents and credentials in the
frames of the clients, but not in the frames of the PHP functions they call.
When PHP is interrupted inside such a function, by a time limit or by a signal
handler that throws, the trace can show the value unless
:literal:`zend.exception_ignore_args` is on. It is on in
:file:`php.ini-production` and off without a :file:`php.ini`.

The proxy check reads the process environment only;
under plain CGI, request headers are part of that environment, so the web
server must remove the :literal:`Proxy` header.

.. _adr-0019-verification:

Sources and evidence
====================

The policy entry points are in :file:`Classes/HttpGuard/PolicyEngine.php`,
:file:`Classes/HttpGuard/PolicyRegistry.php` and
:file:`Classes/HttpGuard/GuardConfig.php`. The transports are in
:file:`Classes/HttpGuard/Transport/CurlFileTransferClient.php`,
:file:`Classes/HttpGuard/Transport/FileTransferOptions.php`,
:file:`Classes/HttpGuard/Transport/SocketConnector.php` and
:file:`Classes/HttpGuard/Transport/ConnectionRuntime.php`.

:file:`Tests/HttpGuard/Unit/Connection/` holds the tests. They pin the
complete option arrays, the configuration and path rules, the policy
decisions and the capability floors. Wire tests run against fixtures on
loopback: a scripted FTP server process for cleartext, explicit TLS and
implicit TLS with a certificate generated at test time, and in-process TCP
and TLS listeners. On libcurl 8.18.0 with OpenSSL 3.5.5 they show that a PASV
reply naming another address and a data port outside the profile end the
transfer without a data connection; a control experiment with a
bare libcurl handle and the protection switched off does reach that address.

No automated test contacts a real FTP, SFTP or SSH server, and none uses IPv6
transport. The clients ran once by hand, on 24 December 2026, against
vsftpd 3.0.5 and OpenSSH 10.0p2 in local containers without access to other
networks: with libcurl 8.24.0 on PHP 8.4.29 and 8.6.1 and with libcurl 8.14.1
on PHP 8.4.29. For each of the three FTP schemes the run covered download,
upload, listing, deletion, the size limit, a missing file, a refused login
and a refused data port, and in addition a PASV reply with the address of the
server and with another one, a missing CA and a :literal:`tls` socket. With
phpseclib 3.0.60 it covered SFTP transfers, a remote command and refused host
keys. This record documents an agent-written design and
self-review. It is not a human security review.

.. _adr-0019-reassessment-trigger:

Reconsideration trigger
=======================

A further protocol or SSH integration, a need for unbound destinations or
proxies, or a libcurl change to the resolve pin, to passive-mode address
handling or to FTP TLS requirements needs a new decision and new wire
evidence. A dependency update alone does not establish that behavior.
