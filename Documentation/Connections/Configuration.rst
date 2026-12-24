.. _connections-configuration:

===================
Connection profiles
===================

A connection profile names one reviewed destination that is not HTTP: its
protocol, host and port, the networks its addresses must lie in, and who is
responsible for it. Without a profile there is no connection. Profiles live
under the root key :literal:`connections` of
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']`, next to the
options described in :ref:`configuration-options`.

.. confval:: connections
    :name: connections-root
    :type: map<string, array>
    :default: []

    At most 128 named connection profiles. An ID has 1 to 64 ASCII characters:
    letters, digits, dots, underscores and hyphens, starting with a letter or
    digit. An ID such as :literal:`2024` is not accepted, because PHP turns
    such an array key into an integer. An ID that is also used under
    :literal:`endpoints` makes the configuration invalid.

.. _connections-configuration-example:

Example
=======

Replace hosts, addresses and the host key with the approved production
values. Never derive a profile ID from user fields, records, URL parameters
or request headers. The example assigns the key :literal:`connections`
only. Assigning the whole array of the guard instead would replace the
mode, the endpoint profiles, :literal:`deniedCidrs` and every other option
configured elsewhere, and the result would still be a valid configuration.
Put the lines after the assignment of the whole array: a later assignment of
the whole array removes the profiles without an error.

.. literalinclude:: _ConnectionPolicy.php
    :language: php
    :caption: Project configuration with three bound connections

.. _connections-configuration-fields:

Fields
======

.. confval:: target
    :name: connections-target
    :type: string
    :default: no default; required

    Scheme, host and optional port, for example
    :literal:`ftpes://files.erp.internal.example` or
    :literal:`tls://events.erp.internal.example:6514`. Nothing else is
    accepted: no user name, path, query or fragment. The scheme is one of
    :literal:`ftp`, :literal:`ftpes`, :literal:`ftps`, :literal:`sftp`,
    :literal:`ssh`, :literal:`tcp` and :literal:`tls`; see
    :ref:`connections-schemes`. The host is a DNS name in ASCII form or an IP
    literal; IPv6 literals require square brackets. Default ports are 21 for
    :literal:`ftp` and :literal:`ftpes`, 990 for :literal:`ftps` and 22 for
    :literal:`sftp` and :literal:`ssh`. :literal:`tcp` and :literal:`tls`
    have no default port and need an explicit one.

.. confval:: allowedCidrs
    :name: connections-allowedCidrs
    :type: list<string>
    :default: no default; required

    Non-empty list. IPv4 networks must be no broader than /24, IPv6 networks
    no broader than /64. Specify single addresses as /32 or /128. Every
    resolved address of the host must match one of these networks, also for
    a host that resolves publicly. Operator restrictions from
    :literal:`deniedCidrs` and the fixed restrictions for metadata and
    special-purpose addresses take precedence.

.. confval:: allowLoopback
    :name: connections-allowLoopback
    :type: boolean
    :default: false

    A loopback address requires :literal:`true` and an entry for exactly
    that address: /32 for IPv4, /128 for IPv6. Broader loopback networks are
    invalid.

.. confval:: hostPublicKeys
    :name: connections-hostPublicKeys
    :type: list<string>
    :default: []

    Required for :literal:`sftp` and :literal:`ssh`, with one to eight
    entries; forbidden for every other scheme. Each entry is a public key of
    the server in OpenSSH notation, :literal:`<key type> <base64>`, without a
    comment. Accepted key types are :literal:`ssh-ed25519`,
    :literal:`ssh-rsa` with a modulus of 2048 to 16384 bits and
    :literal:`ecdsa-sha2-nistp256`, :literal:`ecdsa-sha2-nistp384` and
    :literal:`ecdsa-sha2-nistp521`. A fingerprint, a certificate or a
    known-hosts line is not accepted. Public keys are not secrets. The SSH
    library, not the guard, chooses which of the server's keys is used, so
    pin every key the server offers. See :ref:`connections-ssh-host-keys`
    for obtaining and rotating them.

.. confval:: caFile
    :name: connections-caFile
    :type: string|null
    :default: null

    Allowed for :literal:`ftpes`, :literal:`ftps` and :literal:`tls` only.
    Absolute path, in UTF-8, of a PEM file with certificate authorities, for
    a server whose certificate was issued by an internal CA. The file is not
    a pin: depending on how PHP and libcurl were built and configured,
    authorities of the system store can remain trusted in addition. Without
    it, the default store applies. The path is not read when the
    configuration is loaded; a missing or unreadable file makes the
    connection fail with :literal:`tls_failed`. There is no option that
    turns certificate or host-name verification off.

.. confval:: dataPorts
    :name: connections-dataPorts
    :type: list<int>|null
    :default: null

    Allowed for :literal:`ftp`, :literal:`ftpes` and :literal:`ftps` only.
    First and last port the server may name for the data connection, for
    example :literal:`[50000, 50100]`. Without it, the ports 1024 to 65535 are
    accepted. Enter the passive port range configured in the FTP server: the
    narrower the range, the fewer other services on that address the server
    can direct a transfer to. Only :literal:`enforce` mode refuses another port;
    :literal:`observe` mode reports it, and :literal:`disabled` mode does not
    check it. See :ref:`connections-operations-limits`.

.. confval:: purpose
    :name: connections-purpose
    :type: string
    :default: no default; required

    Non-empty UTF-8 purpose with at most 200 characters and no control
    characters.

.. confval:: owner
    :name: connections-owner
    :type: string
    :default: no default; required

    Non-empty responsible team or role, at most 120 UTF-8 characters,
    without control characters. Do not include credentials.

.. confval:: reviewAfter
    :name: connections-reviewAfter
    :type: string|null
    :default: null

    Calendar date in :literal:`YYYY-MM-DD` format. After that date,
    :literal:`http-guard:connection-check` reports
    :literal:`reviewOverdue`, and :literal:`http-guard:config-check` and
    :literal:`http-guard:doctor` list the profile under
    :literal:`overdueConnectionReviews`; the profile keeps working.

.. confval:: expiresAt
    :name: connections-expiresAt
    :type: string|null
    :default: null

    Timestamp with time zone, for example :literal:`2027-04-01T00:00:00Z`.
    In :literal:`enforce` mode every new operation after that moment is
    denied with :literal:`grant_invalid`. A transfer already in progress is
    not interrupted. In :literal:`observe` mode an expired profile is
    reported as :literal:`would_deny` and the connection is still opened;
    in :literal:`disabled` mode the date has no effect. To revoke a
    connection in every mode, remove the profile; see
    :ref:`connections-operations-changes`.
    :literal:`http-guard:config-check` and :literal:`http-guard:doctor` warn
    30 days before, see :ref:`operations-warnings`.

.. _connections-configuration-validation:

Validation
==========

The configuration is validated as a whole when it is loaded. An unknown field,
a wrong type, an unsupported scheme, a missing port for :literal:`tcp` or
:literal:`tls`, an invalid network, a missing or malformed host key, an ID
that PHP turns into an integer or an ID shared with an endpoint profile
produces :literal:`configuration_invalid`. As for the HTTP options, an invalid
configuration is not replaced by a weaker one: an error in one connection
profile stops TYPO3 during boot. Web requests and almost all commands fail
until it is corrected; see :ref:`configuration-recovery`.
:literal:`http-guard:config-check` still starts and names every mistake with
its field, for example :literal:`connections.erp-files.allowedCidrs#2`. Run it
before the deployment.

A valid profile can still be useless, for example because its networks do not
contain the address of its host. :literal:`http-guard:config-check` and
:literal:`http-guard:doctor` name such a profile under
:literal:`ineffectiveConnections`, as far as the configuration alone shows it;
see :ref:`operations-warnings`.

Credentials are not part of a profile. Code passes them to the client at
run time; see :ref:`connections-usage-credentials`.

Connection profiles are part of the policy revision as soon as one exists.
An installation without profiles keeps the revision it had before. As with
endpoint profiles, a changed configuration reaches running workers only
after their restart; see :ref:`operations-changes`.

.. _connections-configuration-resolution:

Name resolution
===============

A DNS name in :literal:`target` is resolved by the same controlled resolver
as HTTP hosts, including :literal:`resolver.staticHosts`; see
:ref:`security-dns`. A static entry does not grant access by itself: its
addresses must still match :literal:`allowedCidrs`. An IP literal as host
needs no resolution and must match :literal:`allowedCidrs` as well.

For :literal:`ftpes`, :literal:`ftps` and :literal:`tls` the certificate is
verified against the host in :literal:`target`. Use the name the certificate
was issued for. An IP literal works only if the certificate lists that
address as an IP address entry of its subject alternative names (RFC 9525).
A host name must be listed as a DNS entry. For :literal:`tls` the guard checks
both itself, because PHP alone would also accept the common name and, for an
address, a DNS name that spells it. For :literal:`ftpes` and :literal:`ftps`
libcurl checks the certificate; it still accepts the common name when the
certificate has no alternative names at all.
