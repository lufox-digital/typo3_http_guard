.. _configuration-options:

===============
General options
===============

This reference describes every general policy option of HTTP Guard with
its type, default, permitted range, effect and an example. All paths are
relative to :literal:`EXTCONF.lf_http_guard`. Missing fields use the
defaults below. A value outside the stated type or range is rejected
with :literal:`configuration_invalid`; values are never converted or
clamped. The options of a single endpoint profile are described in
:ref:`configuration-endpoints`, those of a connection profile for FTP, SSH or
a socket in :ref:`connections-configuration`.

.. literalinclude:: _Defaults.php
    :language: php
    :caption: All general options with their default values

.. _configuration-mode:

Mode and addresses
==================

.. confval:: schemaVersion
    :name: schemaVersion
    :type: integer
    :default: 1

    Only schema version 1 is accepted. Any other value, including the
    string :literal:`"1"`, is invalid.

.. confval:: mode
    :name: mode
    :type: string
    :default: 'enforce'

    Permitted values: :literal:`enforce`, :literal:`observe` and
    :literal:`disabled`.

    :literal:`enforce` controls the transport and blocks denied requests.
    :literal:`observe` evaluates and reports decisions but does not block
    additional requests or provide verified transport binding. A redirect
    response that :literal:`enforce` would refuse is reported as
    :literal:`would_deny` with :literal:`redirect_forbidden` and followed.
    Clients keep the redirect defaults of Guzzle and of the TYPO3 Core; see
    :ref:`security-redirects`. Versions up to 0.1.5 do not report redirects in
    this mode. :literal:`disabled` disables the additional protection. The
    mode never changes automatically on error. Checks of TYPO3 itself, such as
    :literal:`HTTP.allowed_hosts`, and of other extensions stay in effect in
    every mode.

    Two HTTP calls fail in every mode without sending a request:
    :php:`forEndpoint()` with a profile ID that the active policy does
    not contain throws :literal:`grant_invalid`, and Public Fetch with a
    method other than :literal:`GET` or :literal:`HEAD` throws
    :literal:`option_forbidden`. The clients for FTP, SSH and sockets refuse
    more in every mode; see :ref:`connections-operations-modes`.

    .. list-table:: Effect of the three modes
        :header-rows: 1
        :widths: 25 25 25 25

        * - Behavior
          - enforce
          - observe
          - disabled
        * - Denied request
          - Fails with :php:`PolicyException`.
          - Is sent anyway, except with an invalid policy or registration
            (:literal:`configuration_invalid`). With an invalid registration,
            some clients send without the guard, which is reported; see
            :ref:`security-coverage`.
          - Is sent anyway, except with an invalid policy or registration
            (:literal:`configuration_invalid`). With an invalid registration,
            some clients send without the guard; see :ref:`security-coverage`.
        * - Connection bound to verified addresses
          - Yes.
          - No.
          - No.
        * - :literal:`resolver.staticHosts` used for the connection
          - Yes.
          - No.
          - No.
        * - Redirect that the rules forbid
          - Fails with :php:`PolicyException`.
          - Is reported as :literal:`would_deny` and followed; versions
            up to 0.1.5 do not report it.
          - Is followed.
        * - Decision events
          - :literal:`allow`, :literal:`deny`. Only
            :literal:`http-guard:policy-check` and
            :literal:`http-guard:connection-check` also log
            :literal:`unverifiable`.
          - :literal:`allow`, :literal:`would_deny`,
            :literal:`unverifiable`. For HTTP requests, :literal:`deny` only
            with :literal:`configuration_invalid`; the clients for connection
            profiles report what they refuse in every mode as :literal:`deny`,
            see :ref:`connections-operations-events`.
          - None for requests, except :literal:`deny` with
            :literal:`configuration_invalid`; see
            :ref:`operations-events-missing`.
        * - Exit code of :literal:`http-guard:doctor`
          - 0 when supported
          - 2
          - 2

    Example: :php:`'mode' => 'observe'`. See :ref:`admin-setup` for the
    use of the observation mode during rollout.

.. confval:: deniedCidrs
    :name: deniedCidrs
    :type: list<string>
    :default: []

    Further IPv4 or IPv6 networks to block (deny list). These
    networks remain denied even with a valid endpoint profile. An empty
    value does not remove built-in restrictions. IPv4-mapped IPv6 CIDRs
    are not accepted; configure the corresponding IPv4 CIDR instead.

    Every entry is a CIDR in canonical notation: the network address with
    a prefix length, without set host bits and, for IPv6, in lower-case
    compressed form. :literal:`10.99.0.0/16` is valid;
    :literal:`10.99.0.5/16`, :literal:`10.99.0.0` and
    :literal:`FD12:3456:789A::/48` are invalid. A matching address is
    denied with :literal:`address_forbidden`.

    Example: :php:`'deniedCidrs' => ['10.99.0.0/16', 'fd12:3456:789a::/48']`.

.. confval:: endpoints
    :name: endpoints
    :type: map<string, array>
    :default: []

    At most 128 named profiles. All profile fields are documented in
    :ref:`configuration-endpoints`.

.. _configuration-resolver:

Resolver
========

.. confval:: resolver.staticHosts
    :name: resolver-staticHosts
    :type: map<string, list<string>>
    :default: []

    Exact canonical host names with complete, non-empty IP lists.
    Wildcards, IP hosts as keys and operating system search domains are
    forbidden. Static responses pass the same address and endpoint checks
    as DNS responses. A static entry grants no permission by itself.

    A list contains at most :literal:`resolver.maxAddresses` IPv4 or IPv6
    addresses. Host names are compared without regard to letter case. In
    :literal:`enforce` mode a static entry replaces the DNS lookup for
    that name. In :literal:`observe` mode the connection itself still
    uses the operating system's resolver.

    Example: :php:`'staticHosts' => ['erp.internal.example' =>
    ['10.23.4.12']]`.

.. confval:: resolver.cacheTtlSeconds
    :name: resolver-cacheTtlSeconds
    :type: integer
    :default: 5

    Range: 0 to 5 seconds. Zero disables DNS memoization. Entries never
    exceed the smallest remaining TTL in the complete response and CNAME
    chain. Negative or incomplete responses are not cached as positive
    results.

    The cache lives in the resolver instance and therefore in one PHP
    process. It is not shared between web requests or servers. It holds
    addresses, not decisions: a changed policy takes effect when the process
    restarts, not when an entry expires.

    Example: :php:`'cacheTtlSeconds' => 0`.

.. confval:: resolver.cacheMaxHosts
    :name: resolver-cacheMaxHosts
    :type: integer
    :default: 32

    Range: 1 to 1024. Maximum positive host entries per resolver instance.
    When the cache is full, its oldest entry is evicted.

    Example: :php:`'cacheMaxHosts' => 128`.

.. confval:: resolver.maxAddresses
    :name: resolver-maxAddresses
    :type: integer
    :default: 64

    Range: 1 to 64. Larger responses are rejected in full rather than
    truncated to their first permitted candidates. The reason code is
    :literal:`resolution_limit`.

    Example: :php:`'maxAddresses' => 16`.

.. confval:: resolver.maxCnameHops
    :name: resolver-maxCnameHops
    :type: integer
    :default: 8

    Range: 0 to 8. Cycles and longer chains are rejected. Zero prohibits
    following a CNAME redirect. The reason code is
    :literal:`resolution_limit`.

    Example: :php:`'maxCnameHops' => 4`.

.. _configuration-redirect-tls:

Redirects and TLS
=================

.. confval:: redirects.max
    :name: redirects-max
    :type: integer
    :default: 5

    Range: 0 to 10. Upper limit for supported redirect paths. Endpoint
    profiles may additionally forbid redirects entirely. PSR-18
    :php:`sendRequest()` never follows redirects, regardless of this value.
    With 0, Public Fetch and, in :literal:`enforce` mode, clients built by the
    security core and TYPO3 Core clients that do not set
    :literal:`allow_redirects` themselves follow no redirect, and a redirect
    response reaches the caller unchanged; versions up to 0.1.5 differ, see
    :ref:`security-versions`.

    The value limits the :literal:`allow_redirects` request option: a
    larger :literal:`max` is rejected with :literal:`redirect_forbidden`
    before the request is sent. :literal:`true` and an array without
    :literal:`max` count as five redirects; the TYPO3 extension
    :literal:`linkvalidator`, for example, passes
    :php:`['strict' => true]`. With a value below 5, such calls therefore
    fail in :literal:`enforce` mode. In :literal:`enforce` mode, TYPO3's
    default :literal:`HTTP.allow_redirects` setting is replaced by a limit
    of the smaller of 5 and this value; zero disables redirects for
    ordinary RequestFactory calls. A project-specific
    :literal:`HTTP.allow_redirects` array is kept and must respect the
    limit. TYPO3's setting :php:`false` or :php:`null` for
    :literal:`HTTP.allow_redirects` switches redirects off, as without the
    guard. Public Fetch follows at most this number of redirects.

    In :literal:`observe` mode, requests keep following TYPO3's default
    of five redirects. Whether this default and calls that pass
    :literal:`true` or an array without :literal:`max` produce an event
    depends on this value:

    *   From 5 up, neither produces an event.
    *   From 1 to 4, a call that passes :literal:`true` or an array without
        :literal:`max` produces an :literal:`unverifiable` event with
        :literal:`redirect_forbidden`. A request that keeps TYPO3's default
        produces it only when it follows more redirects than this value.
    *   With 0, only requests that set :literal:`allow_redirects` themselves or
        keep a project-specific :literal:`HTTP.allow_redirects` that permits
        redirects produce that event.

    Up to version 0.2.0 each RequestFactory request that keeps TYPO3's default
    produces this event as well when the value is from 1 to 4, up to version
    0.1.5 also when it is 0.

    To find such calls before enforcement, set the lower value during the
    observation phase. An observation shows only code that ran: also search
    the installed code, including :file:`vendor/`, for
    :literal:`allow_redirects`.

    Example: :php:`'redirects' => ['max' => 3]`.

.. confval:: tls.requireVerification
    :name: tls-requireVerification
    :type: boolean
    :default: false

    With :literal:`true`, callers cannot disable TLS verification.
    The default :literal:`false` does not disable verification itself:
    the transport normally uses :literal:`verify=true`, but permits a request
    that sets Guzzle's option :literal:`verify` to :literal:`false`.
    :literal:`doctor` warns when policy does not require verification.
    For internal HTTPS targets, use an appropriate CA bundle and
    :literal:`requireVerification=true`.

    With :literal:`true`, a request or TYPO3 :literal:`HTTP.verify`
    setting of :literal:`false` is denied with :literal:`option_forbidden`.
    A readable CA bundle path remains permitted.

    Example: :php:`'tls' => ['requireVerification' => true]`.

.. _configuration-logging:

Logging
=======

.. confval:: logging.allowedSampleRate
    :name: logging-allowedSampleRate
    :type: integer|float
    :default: 0

    A finite number from 0 to 1. Fraction of allowed decisions to log;
    the default is zero percent.

    :literal:`1` logs every allowed decision, :literal:`0.01` about one
    in a hundred. Allowed decisions are written with the log level
    :literal:`info`; TYPO3's default log configuration only writes
    warnings and above. See :ref:`admin-auditing-routing`.

    Example: :php:`'allowedSampleRate' => 0.01`.

.. confval:: logging.hostMode
    :name: logging-hostMode
    :type: string
    :default: 'hash'

    Permitted values: :literal:`hash` and :literal:`plain`.

    :literal:`hash` pseudonymizes the host using the configured HMAC key.
    Without a key, the host is omitted. :literal:`plain` logs the canonical
    host in clear text; choose it deliberately. Paths, queries
    and complete URLs are omitted in both modes.

    Example: :php:`'hostMode' => 'plain'`.

.. confval:: logging.hostHmacKeyEnv
    :name: logging-hostHmacKeyEnv
    :type: string|null
    :default: null

    Name of a real process environment variable containing the HMAC key.
    The name uses ASCII letters, digits and underscores, starts with a
    letter or underscore, and contains at most 128 characters.
    The key itself must not be part of a policy array or request. Use a long
    random value, for example from :literal:`openssl rand -hex 32`. Whoever can
    guess the key can also find out the hosts.

    All servers of a website need the same key, otherwise their logs have
    different pseudonyms for the same host. :literal:`http-guard:config-check`
    prints :literal:`hostKeyFingerprint` to compare them: the first 8 characters
    of a hash that depends on the key, or :literal:`null` without a key. The
    command reads the environment of the command line. That of PHP-FPM can
    differ.

    With :literal:`logging.hostMode` :literal:`hash`, the event field
    :literal:`host` holds the HMAC-SHA256 of the canonical host name. An
    unset or empty variable has the same effect as no key: events then carry
    no :literal:`host` field. See :ref:`admin-auditing-hosts` for the
    correlation of hashed hosts.

    HTTP Guard reads the variable with :php:`getenv($name, true)`, that
    is only from the environment of the PHP process. PHP-FPM passes it
    to the processes of a pool only with an :literal:`env[…]` line or
    :literal:`clear_env = no` in the pool configuration; values that the
    web server passes with each request are not read. See
    :ref:`admin-setup-hmac`.

    Example: :php:`'hostHmacKeyEnv' => 'HTTP_GUARD_LOG_HMAC_KEY'`.

.. confval:: logging.denyRateLimitPerMinute
    :name: logging-denyRateLimitPerMinute
    :type: integer
    :default: 60

    Range: 1 to 10000. Rate limits denial log events, never policy
    enforcement. The event format is documented in
    :ref:`operations-events`.

    The limit applies to all events other than :literal:`allow` within 60
    seconds in one PHP process. With PHP-FPM the count starts anew with every
    web request, so the limit bounds the events of a single request or
    long-running worker rather than the whole server.

    Events that the limit drops are still counted in the memory of the
    PHP process, but HTTP Guard does not expose these counters; see
    :ref:`operations-events-counters`.

    Example: :php:`'denyRateLimitPerMinute' => 120`.
