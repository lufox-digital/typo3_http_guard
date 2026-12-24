.. _connections:

======================================================
Other outbound connections: FTP, FTPS, SSH and sockets
======================================================

HTTP Guard can bind outbound connections that are not HTTP to the same
address policy as HTTP requests: file transfers over FTP and FTPS, and TCP or
TLS streams that your code or an SSH library uses for SFTP, remote commands
or another protocol. In :literal:`enforce` mode, the default, the guard
resolves the host itself, checks every resolved address and opens the
connection only to an approved address. The other modes report or skip that
check and connect by host name; see :ref:`connections-operations-modes`.

These connections exist **only for configured connection profiles**. An
installation without such profiles behaves exactly as before. Versions up to
0.1.5 have no connection profiles and reject a policy with the key
:literal:`connections`. Nothing in this chapter applies to connections that
code opens on its own with cURL, :php:`fsockopen()`, the FTP extension or
another library.

.. _connections-schemes:

Supported connection types
==========================

.. list-table:: Schemes of a connection profile
    :header-rows: 1
    :widths: 16 18 66

    * - Scheme
      - Client
      - What the guard does
    * - :literal:`ftp`
      - File transfer
      - Control connection to an approved address, passive data connection
        to the same address, validated paths and credentials. Nothing is
        encrypted: use it only where the network path is trusted.
    * - :literal:`ftpes`
      - File transfer
      - As :literal:`ftp`, with explicit TLS (AUTH TLS). The upgrade is
        required and verified before credentials are sent; data connections
        are encrypted.
    * - :literal:`ftps`
      - File transfer
      - As :literal:`ftp`, with implicit TLS from the first byte; data
        connections are encrypted.
    * - :literal:`tcp`
      - Socket
      - TCP stream to an approved address. The protocol on it is yours.
    * - :literal:`tls`
      - Socket
      - TCP stream to an approved address with a completed TLS 1.2 or 1.3
        handshake, verified against the configured host.
    * - :literal:`ssh`, :literal:`sftp`
      - Socket
      - TCP stream to an approved address for an SSH library, together with
        the server host keys pinned in the profile. Both schemes behave the
        same; choose the one that names the use.

.. _connections-differences:

Differences from the HTTP path
==============================

*   There is no automatic protection and no access to arbitrary public
    destinations. The registered TYPO3 HTTP client is guarded automatically; a
    non-HTTP connection is guarded only when your code obtains its client from
    the HTTP Guard factory.
*   Calling code names a profile ID. It cannot pass a host, a port or a URL.
*   Every resolved address must lie inside the networks of the profile, even
    when the host resolves to public addresses. In :literal:`enforce` mode a
    connection is refused otherwise; :literal:`observe` mode only reports it.
*   An ID may occur only once, as a connection profile or as an endpoint
    profile; otherwise the configuration is invalid. A
    connection profile cannot be used through
    :php:`EndpointClientFactoryInterface::forEndpoint()`, and an endpoint
    profile yields no connection client.

.. _connections-first-steps:

First steps
===========

1.  The administrator adds a connection profile:
    :ref:`connections-configuration`.
2.  The administrator checks it without opening a connection:

    .. code-block:: bash
        :caption: Composer project; replace the CLI path for classic projects

        vendor/bin/typo3 http-guard:connection-check erp-files

    See :ref:`connections-operations` for the output and exit codes.
3.  The developer injects
    :php:`Netresearch\HttpGuard\ConnectionClientFactoryInterface` into a
    service and names the profile there: :ref:`connections-usage`. For SFTP
    and remote commands continue with :ref:`connections-ssh`.
4.  Test one permitted operation and one denial through the real code path,
    as :ref:`admin-setup-enforce` describes for HTTP requests.

.. _connections-not-covered:

Not covered
===========

*   SFTP or SCP through cURL, PHP's SSH2 extension and PHP's FTP extension.
    Connections made with them do not pass the guard.
*   Ready-made clients for SMTP, IMAP, LDAP, databases or Redis. You can run
    such a protocol yourself over a :literal:`tcp` or :literal:`tls` socket;
    its commands, upgrades and authentication are then your responsibility.
*   Proxies. In :literal:`enforce` mode every connection type is refused
    while one of :literal:`http_proxy`, :literal:`https_proxy`,
    :literal:`all_proxy`, :literal:`no_proxy`, :literal:`ftp_proxy` or
    :literal:`ftps_proxy`, in any letter case, has a value in the
    environment of the process.
*   Renaming, creating directories and atomic uploads on FTP servers.

IPv6 addresses are handled in the configuration, in the cURL options and in
the comparison of the connected address; unit tests cover this. No test in the
development environment opened a connection over IPv6. See :ref:`adr-0019` for
the decision, its alternatives and its limits.

.. toctree::
    :maxdepth: 1

    Configuration
    Usage
    Ssh
    Operations
