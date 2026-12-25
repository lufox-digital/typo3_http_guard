.. _glossary:

========
Glossary
========

The terms of this manual in alphabetical order. Parentheses give the
term of the German manual or, for an abbreviation, its expansion.

Adapter (Adapter)
    Code that connects TYPO3, another extension or a library to the security
    core, so that its requests are checked as well. For nr-vault there is a
    reference patch; see :ref:`api-vault`.

Address class (Adressklasse)
    The category that HTTP Guard assigns to an IP address from the
    address rules shipped with the extension, for example
    :literal:`ordinary_global_unicast`, :literal:`private_ipv4`,
    :literal:`loopback` or :literal:`metadata_hard_deny`. The class
    decides whether an address is reachable at all and whether a
    profile can permit it. See
    :ref:`operations-events-address-classes`.

Bound client (gebundener Client)
    A PSR-18 client created by
    :php:`EndpointClientFactoryInterface::forEndpoint()`. It is bound to
    exactly one endpoint profile and can only send requests that match
    this profile. See :ref:`api-endpoint`.

Canonical host (kanonischer Host)
    The normalized form of a host name: lower case, without a trailing
    dot and, for IPv6, without square brackets. Decisions and log hashes
    use this form.

CIDR
    The notation for a network as address and prefix length, for example
    :literal:`10.23.4.0/24`. HTTP Guard accepts canonical CIDR values
    only; see :ref:`configuration-options`.

Cloud metadata address (Cloud-Metadatenadresse)
    An address under which cloud platforms offer instance data and
    credentials to a virtual machine, for example
    :literal:`169.254.169.254`. HTTP Guard always denies these addresses;
    no profile can permit them.

Connection profile (Verbindungsprofil)
    A named entry in :literal:`connections` that describes one connection
    without HTTP: protocol, host, port, permitted networks, purpose, owner
    and dates. Only the clients for FTP, SSH and sockets use it. See
    :ref:`connections-configuration`.

Control center (Schaltzentrale)
    The backend module :guilabel:`System > HTTP Guard`. It shows the counters of
    the policy decisions per extension, destination and profile. See
    :ref:`control-center`.

Controlled transport (kontrollierter Transport)
    The cURL-based sending path of the extension. It connects only to
    the addresses that the decision verified and uses a new connection
    for every request.

Decision event (Entscheidungsereignis)
    The log entry that HTTP Guard writes for an evaluated request or
    connection. It contains the decision, the reason code and redacted target
    data. See :ref:`operations-events`.

Decision reporter (Decision-Reporter)
    The component that counts every decision and writes the decision events
    to the log. See :ref:`operations-events-counters`.

Deny list (Sperrliste)
    The networks in :literal:`deniedCidrs`. They are denied for every
    request, also for bound clients, and for every connection profile.

DNS rebinding
    An attack in which a host name resolves to a harmless address when
    it is checked and to an internal address when the connection is
    opened. HTTP Guard prevents this by connecting to the checked
    addresses only; see :ref:`security-dns`.

Endpoint profile (Endpunktprofil)
    A named entry in :literal:`endpoints` that describes one internal
    integration: origin, permitted networks, methods, redirect rule,
    purpose, owner and dates. See :ref:`configuration-endpoints`.

Enforce mode (Durchsetzungsmodus)
    The default mode :literal:`enforce`. Requests that violate the
    policy are denied, and permitted connections are bound to the
    verified addresses.

Fail closed
    The principle that an error leads to a denial and not to an
    unguarded request. An invalid policy, an unsupported runtime or an
    unverifiable DNS answer deny requests.

Grant (Freigabe)
    The permission that results from an endpoint profile and that a
    bound client carries. It is tied to the client and to the policy
    with which the client was created.

Guard middlewares (Guard-Middlewares)
    The two Guzzle middlewares that the extension registers as the first
    and the last entry of TYPO3's HTTP handler stack. The first one, the
    boundary, checks the request and each redirect; the last one, the
    terminal, makes sure that only a checked request reaches the
    transport.

nr-vault, Vault
    A separate TYPO3 extension that stores API keys, credentials and other
    secrets. HTTP Guard does not need it and does not check its requests
    automatically; see :ref:`api-vault`.

Observe mode (Beobachtungsmodus)
    The mode :literal:`observe`. Requests are evaluated and logged with
    the decisions :literal:`would_deny` or :literal:`unverifiable`, but
    a denied request is sent anyway, and a redirect that the rules forbid
    is followed. This mode does not protect.

Origin (Origin)
    The combination of scheme, host and port of a URL, for example
    :literal:`https://erp.internal.example:8443`.

Pinning (Pinning)
    Connecting to exactly the IP addresses that were evaluated, instead
    of resolving the host name a second time for the connection.

Policy (Policy)
    The validated configuration of HTTP Guard under
    :php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']`
    together with the built-in address rules.

Policy revision (Policyrevision)
    A SHA-256 value over the validated policy and the address rules. It
    appears in every decision event and in the successful output of
    :literal:`doctor`, :literal:`config-check`, :literal:`policy-check` and
    :literal:`connection-check`, and identifies the policy that a process
    uses. See :ref:`admin-auditing-revision`.

Policy snapshot (Policy-Snapshot)
    The unchanged copy of the policy with which a PHP process works. A changed
    configuration takes effect only in a new process: a worker that is already
    running also creates its new clients with the old policy; see
    :ref:`admin-pitfalls-processes`.

Public Fetch
    The client :php:`PublicFetchClientInterface` for URLs from untrusted
    input. It sends GET and HEAD requests without credentials to public
    targets and limits the size and the time of the answer. See
    :ref:`api-public-fetch`.

Reason code (Ursachencode)
    One of thirteen fixed values that name the cause of a denial, for
    example :literal:`address_forbidden`. See :ref:`operations-reasons`.

Registry (Registry)
    The object that holds the validated policy in a PHP process and accepts
    only the bound clients that were created from it. The field
    :literal:`registryValid` of :literal:`http-guard:doctor` means something
    else: whether the guard is registered correctly in TYPO3; see
    :ref:`operations-cli-doctor`.

Security core (Sicherheitskern)
    The part of the extension in :file:`Classes/HttpGuard/` that evaluates
    targets and sends the requests. It does not depend on TYPO3 and has its
    own license; see :ref:`licenses`. The development pages also call it
    kernel.

SSRF (server-side request forgery)
    An attack in which a server is made to send requests to targets of
    the attacker's choice, typically internal systems. HTTP Guard exists
    to prevent this for TYPO3's HTTP client.

Static host (statischer Host)
    An entry in :literal:`resolver.staticHosts` that assigns fixed IP
    addresses to a host name. The guard then does not query DNS for this
    name.
