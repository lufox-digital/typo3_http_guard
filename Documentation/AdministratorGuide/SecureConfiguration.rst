.. _admin-configuration:

====================
Secure configuration
====================

This chapter recommends a value for every security-relevant setting of
HTTP Guard and explains the reason. The reference with all types and
ranges is :ref:`configuration-options`. The defaults already deny every
internal destination; the recommendations tighten the points that the
defaults leave to the operator.

.. literalinclude:: _HardenedPolicy.php
    :language: php
    :caption: Example of a reviewed production policy with one endpoint

.. _admin-configuration-options:

Policy options
==============

.. list-table:: Recommended values for security-relevant options
    :header-rows: 1
    :widths: 28 22 50

    * - Option
      - Recommendation
      - Reason
    * - :literal:`mode`
      - :literal:`enforce`
      - Only this mode blocks and binds connections to verified
        addresses. :literal:`observe` and :literal:`disabled` are
        unprotected states.
    * - :literal:`tls.requireVerification`
      - :literal:`true`
      - Prevents application code and TYPO3's :literal:`HTTP.verify`
        setting from switching off certificate verification.
    * - :literal:`deniedCidrs`
      - Networks that TYPO3 must never reach
      - Remains effective even when somebody later adds an endpoint
        profile for an address in these networks. Typical entries are
        management, database and backup networks.
    * - :literal:`redirects.max`
      - As low as the integrations allow, for example :literal:`3`
      - Every hop is another request to a URL that the target
        chose. Below 5, calls that pass :literal:`allow_redirects` as
        :literal:`true` or without :literal:`max` fail in
        :literal:`enforce` mode, for example in the TYPO3 extension
        :literal:`linkvalidator`; test them before lowering the value,
        see :ref:`configuration-redirect-tls`.
    * - :literal:`resolver.staticHosts`
      - For internal names of bound endpoints
      - The decision then does not depend on a DNS answer. The entry
        must be maintained when the address changes.
    * - :literal:`resolver.maxAddresses`,
        :literal:`resolver.maxCnameHops`
      - Defaults, or lower
      - Lower values reject unusually large DNS answers earlier.
    * - :literal:`logging.hostMode`
      - :literal:`hash` with a key
      - Host names stay comparable without being stored in clear text.
        Without a key, events contain no host at all.
    * - :literal:`logging.allowedSampleRate`
      - :literal:`0` to :literal:`0.01` in production
      - Denials are reported whatever this value is, up to
        :literal:`logging.denyRateLimitPerMinute` per process. The
        :ref:`control-center` counts allowed decisions whatever this value
        is.
    * - :literal:`logging.denyRateLimitPerMinute`
      - Default
      - Limits log volume. It never limits enforcement.

.. _admin-configuration-profiles:

Endpoint profiles
=================

A profile is a firewall exception written in PHP. Treat it like one.

*   **One profile per integration.** Do not reuse a profile for a second
    purpose; :literal:`purpose` and :literal:`owner` must describe one
    responsibility.
*   **Narrowest network.** Use :literal:`/32` or :literal:`/128` for a
    single server. The schema rejects IPv4 networks wider than
    :literal:`/24` and IPv6 networks wider than :literal:`/64`.
*   **Only the methods in use.** A read-only integration gets
    :literal:`['GET']`.
*   **HTTPS.** Use an :literal:`https://` origin wherever the target
    supports it, together with :literal:`tls.requireVerification`.
*   **Review and expiry.** Set :literal:`reviewAfter` for every profile
    and :literal:`expiresAt` for temporary integrations. An expired
    profile denies requests with :literal:`grant_invalid`; plan the
    renewal before that date. :literal:`http-guard:config-check` with the
    option :literal:`--fail-on-warning` ends with exit code 5 from 30 days
    before.
*   **No loopback in production** unless a local service really is the
    target. :literal:`allowLoopback` permits single addresses only
    (/32 or /128), never a loopback network.
*   **Profile IDs are not secrets,** but they must never come from user
    input. They belong in :file:`Configuration/Services.yaml`.

A profile restricts neither paths nor query parameters. If the target
system offers functions that the integration must not call, restrict
them on the target system with its own authorization.

The same rules apply to a connection profile for FTP, SSH or a socket, apart
from the methods. It also names what identifies the server: the CA file or
the SSH host keys. See :ref:`connections-configuration-fields`.

.. _admin-configuration-typo3:

TYPO3 HTTP settings
===================

Guarded clients inherit :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']`.
These settings are part of a secure configuration:

.. list-table:: TYPO3 HTTP settings that matter for HTTP Guard
    :header-rows: 1
    :widths: 28 22 50

    * - Setting
      - Recommendation
      - Reason
    * - :literal:`HTTP.timeout`
      - A finite value, for example :literal:`30`
      - TYPO3's default is :literal:`0`, which means no limit. HTTP Guard
        limits the duration and the size of an HTTP response only for
        :ref:`Public Fetch <api-public-fetch-limits>`. A log writer that sends
        over HTTP needs a much smaller value; see
        :ref:`api-nested-requests-send`.
    * - :literal:`HTTP.connect_timeout`
      - A few seconds
      - Bounds the time for connection attempts to all permitted
        addresses.
    * - :literal:`HTTP.verify`
      - :literal:`true` or the path of a CA bundle
      - :literal:`false` disables certificate verification for all
        requests, unless :literal:`tls.requireVerification` denies it.
    * - :literal:`HTTP.proxy`
      - Not set
      - Proxies are not supported; a value leads to
        :literal:`proxy_unsupported`.
    * - :literal:`HTTP.allowed_hosts`
      - Independent of HTTP Guard
      - HTTP Guard does not read this TYPO3 setting as a permission. An
        entry there never grants access to an internal destination.
    * - :literal:`HTTP.handler`
      - Callable middlewares only
      - A non-callable entry stops TYPO3 with
        :literal:`configuration_invalid`. Project middlewares run
        between the two guard middlewares. Register them under their own
        key in :file:`ext_localconf.php` or in
        :file:`config/system/additional.php`, and never assign a new array
        later; see :ref:`admin-pitfalls-coverage`.

.. _admin-configuration-environment:

Environment
===========

*   **No proxy variables.** Remove :literal:`HTTP_PROXY`,
    :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` and :literal:`NO_PROXY`
    in every letter case from the environment of PHP-FPM, the web server
    and the command line, including container images and systemd units.
    Let the web server drop a client's :literal:`Proxy` request header if
    PHP runs as plain CGI, or under PHP-FPM with a version up to 0.1.5;
    see :ref:`admin-pitfalls-network`.
*   **DNS.** The PHP processes need a readable :file:`/etc/resolv.conf`
    with one to three numeric name servers that they can reach with
    UDP and TCP on port 53. The file may contain only the directives
    :literal:`nameserver`, :literal:`search`, :literal:`domain`,
    :literal:`options` and :literal:`sortlist`; any other directive
    makes every lookup end in :literal:`resolution_unverified`. Use
    resolvers that the organization controls.
*   **HMAC key.** Provide the key named in
    :literal:`logging.hostHmacKeyEnv` as a real environment variable of
    every PHP process that sends requests. Under PHP-FPM the pool must
    pass it on, for example with an :literal:`env[…]` line. Values that
    the web server passes with each request are not read; see
    :ref:`admin-setup-hmac`. Verify the result: events of web
    requests must contain a :literal:`host` field. Never write the key
    into the policy or the repository.
*   **Clock.** :literal:`expiresAt` and :literal:`reviewAfter` use the
    server's clock. Keep it synchronized.
*   **Configuration as code.** Keep the policy in version control,
    review every change by a second person and run
    :literal:`http-guard:config-check` in the pipeline before a release
    receives traffic. An invalid policy stops TYPO3. With
    :literal:`--fail-on-warning`, the command also stops the pipeline for a
    policy in the wrong place or a profile that can send nothing.

.. _admin-configuration-avoid:

Settings to avoid
=================

.. list-table:: Risky settings and their consequence
    :header-rows: 1
    :widths: 35 65

    * - Setting
      - Consequence
    * - :literal:`'mode' => 'disabled'` as a quick fix
      - All protection is off and requests are no longer logged. Fix the
        cause or roll back the change instead; see :ref:`admin-incident`.
        The mode does not help when an invalid policy or a foreign class in
        place of the request factory stops TYPO3.
    * - :literal:`'mode' => 'observe'` in production without an end date
      - The system looks monitored but is unprotected.
    * - :literal:`'hostMode' => 'plain'`
      - Target host names are stored in clear text in every log
        destination. Decide deliberately and document it.
    * - :literal:`HTTP.verify` set to :literal:`false`
      - Every HTTPS connection accepts any certificate.
    * - A profile for an address that many services share
      - The bound client can reach every service on that address and
        port, whatever its path.
