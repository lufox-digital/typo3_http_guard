.. _configuration-endpoints:

=================
Endpoint profiles
=================

An endpoint profile is a named permission for exactly one internal
integration. It binds an approved integration to its origin, methods and
narrow networks. Without a profile, HTTP Guard denies every destination
that is not a public internet address.

The client obtains its binding through
:php:`EndpointClientFactoryInterface::forEndpoint()`, which the service
container calls with the profile ID from the service configuration. Never
derive the profile ID from user fields, URL parameters or request headers.

.. list-table:: What a profile does and does not do
    :header-rows: 1
    :widths: 50 50

    * - A profile does
      - A profile does not
    * - Permit one origin, that is one scheme, host and port.
      - Restrict paths or query parameters below that origin.
    * - Permit the listed HTTP methods.
      - Add credentials, headers or certificates to the request.
    * - Permit the listed narrow networks for the resolved addresses.
      - Permit ordinary RequestFactory calls or Public Fetch to reach the
        internal destination.
    * - Apply to clients created with :php:`forEndpoint()` for its ID.
      - Apply to other profiles, other clients or redirect targets on
        another origin.

Profiles are entries of the :literal:`endpoints` map. The key is the
profile ID: at most 64 ASCII characters from letters, digits, dots,
underscores and hyphens, starting with a letter or digit. PHP stores an
array key that consists of a decimal integer, such as :literal:`'42'`,
:literal:`'2027'` or :literal:`'0'`, as an integer. Such an ID is
rejected with :literal:`configuration_invalid`; use an ID that contains
at least one letter. A policy holds at most 128 profiles. A complete
example is shown in :ref:`configuration-example`.

.. _configuration-endpoint-fields:

Fields
======

.. confval:: origin
    :name: origin
    :type: string
    :default: no default; required

    Exact HTTP or HTTPS origin comprising scheme, host and optional port.
    No path, trailing slash, query, fragment or credentials are allowed.
    For example: :literal:`https://erp.internal.example:8443`.
    IPv6 literals require square brackets. A stated default port makes no
    difference: :literal:`https://erp.internal.example:443` and
    :literal:`https://erp.internal.example` are the same origin.

    A request of the bound client must match the origin exactly. Another
    port, another scheme or another host name is denied with
    :literal:`endpoint_mismatch`.

.. confval:: allowedCidrs
    :name: allowedCidrs
    :type: list<string>
    :default: no default; required

    Non-empty list. IPv4 networks must be no broader than /24; IPv6 networks
    no broader than /64. Specify individual addresses as /32 or /128
    respectively. All resolved addresses must match these networks, even
    for an endpoint resolving publicly. :literal:`deniedCidrs` and the fixed
    denial of metadata addresses take precedence.

    The notation follows the same canonical form as
    :literal:`deniedCidrs`. A resolved address outside these networks is
    denied with :literal:`endpoint_mismatch`.

    Example: :php:`'allowedCidrs' => ['10.23.4.12/32']`.

.. confval:: methods
    :name: methods
    :type: list<string>
    :default: no default; required

    Non-empty list of valid HTTP method tokens. Comparison is exact and
    case sensitive. Standard names such as :literal:`GET` and
    :literal:`POST` are uppercase. :literal:`CONNECT` is always excluded.

    A method that is not listed is denied with
    :literal:`endpoint_mismatch`. Each token contains at most 64
    characters.

    Example: :php:`'methods' => ['GET', 'POST']`.

.. confval:: redirects
    :name: redirects
    :type: string
    :default: 'none'

    Permitted values: :literal:`none` and :literal:`same-origin`.

    :literal:`none` forbids redirects. :literal:`same-origin` permits them
    within the same origin, subject to the general redirect limit.
    A redirect does not grant permission to access another endpoint.

    The client returned by :php:`forEndpoint()` is a PSR-18 client. It
    never follows redirects itself and returns a 3xx response to the
    caller, whatever this field says. The field only matters for code
    that follows redirects through the guard's internal Guzzle client,
    which is not part of the public API.

.. confval:: allowLoopback
    :name: allowLoopback
    :type: boolean
    :default: false

    Loopback requires both :literal:`true` and loopback entries that are
    single addresses: /32 for IPv4 or /128 for IPv6. A profile may list
    several such entries. The entire :literal:`127.0.0.0/8`
    network remains invalid. This setting does not permit other special
    or metadata addresses.

    Example: :php:`'allowLoopback' => true` together with
    :php:`'allowedCidrs' => ['127.0.0.1/32']`.

.. confval:: purpose
    :name: purpose
    :type: string
    :default: no default; required

    Non-empty UTF-8 purpose with at most 200 characters and no ASCII
    control characters (U+0000 to U+001F, U+007F). Describe the actual
    connection, such as ERP order synchronization.

.. confval:: owner
    :name: owner
    :type: string
    :default: no default; required

    Non-empty responsible team or role, at most 120 UTF-8 characters,
    without ASCII control characters (U+0000 to U+001F, U+007F). Do not
    include credentials or personal secrets.

.. confval:: reviewAfter
    :name: reviewAfter
    :type: string|null
    :default: null

    Actual calendar date in :literal:`YYYY-MM-DD` format. After that date,
    :literal:`config-check` and :literal:`doctor` report an overdue review;
    the profile is not disabled automatically.

    The profile ID appears under
    :literal:`warnings.overdueEndpointReviews` from the day after the
    stated date. The exit code of the commands does not change without
    :literal:`--fail-on-warning`; see :ref:`operations-warnings`.

    Example: :php:`'reviewAfter' => '2027-01-15'`.

.. confval:: expiresAt
    :name: expiresAt
    :type: string|null
    :default: null

    Actual timestamp with timezone, for example
    :literal:`2027-04-01T00:00:00Z`. Optional fractional seconds have at most
    six digits. A date without time or an implicit server timezone is not
    accepted. In :literal:`enforce` mode, every new attempt after the expiry
    is denied with :literal:`grant_invalid`, including redirects, retries and
    sends after secret or body preparation. Transfers already in progress are
    not immediately revoked. :php:`forEndpoint()` fails with the same reason
    code when it is called for an expired profile. :literal:`config-check` and
    :literal:`doctor` warn 30 days before; see :ref:`operations-warnings`.

    In :literal:`observe` mode such a request is reported as
    :literal:`would_deny` and still sent; in :literal:`disabled` mode the
    date has no effect. To withdraw a permission in every mode, remove the
    profile; see :ref:`operations-changes`.

    Example: :php:`'expiresAt' => '2027-04-01T00:00:00+02:00'`.

.. _configuration-endpoint-networks:

Address classes and revocation
==============================

A bound permission can allow narrow RFC1918, ULA and CGNAT networks.
Loopback entries must additionally be single addresses. Link-local and
multicast addresses, documentation networks, reserved special-purpose
ranges and known metadata addresses cannot be permitted by a profile.

.. list-table:: Which addresses a profile can permit
    :header-rows: 1
    :widths: 40 60

    * - Address class
      - Treatment
    * - Public internet addresses
      - Permitted for every client; a bound client additionally requires
        a match in :literal:`allowedCidrs`.
    * - Private IPv4 (:literal:`10.0.0.0/8`, :literal:`172.16.0.0/12`,
        :literal:`192.168.0.0/16`), shared address space
        (:literal:`100.64.0.0/10`) and unique local IPv6
        (:literal:`fc00::/7`)
      - Only for a bound client whose profile lists a matching narrow
        network.
    * - Loopback (:literal:`127.0.0.0/8`, :literal:`::1`)
      - Only for a bound client with :literal:`allowLoopback` and
        permitted single addresses (/32 or /128).
    * - Link-local, multicast, documentation, benchmark, reserved,
        translation and other special-purpose ranges, and IPv6 addresses
        outside the allocated global unicast prefixes
      - Always denied.
    * - Cloud metadata and platform addresses
        (:literal:`169.254.169.254`, :literal:`fd00:ec2::254`,
        :literal:`100.100.100.200`, :literal:`168.63.129.16`)
      - Always denied.
    * - Networks in :literal:`deniedCidrs`
      - Always denied.

IPv4-mapped IPv6 targets are classified as their embedded IPv4 address
and compared with IPv4 networks. A configuration such as
:literal:`::ffff:10.23.4.12/128` is invalid; use
:literal:`10.23.4.12/32` instead.

Web requests use a changed profile after a few seconds or, if OPcache does not
check file timestamps, after a reload of PHP-FPM. A worker or a command that is
already running keeps the old profile, also for the clients that it creates
later. To withdraw or extend a permission at once, reload PHP-FPM and restart
the workers. A hit in the DNS cache bypasses neither the checks of the profile
nor :literal:`expiresAt`.
