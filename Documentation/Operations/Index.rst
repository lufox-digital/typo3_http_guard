.. _operations:

==========
Operations
==========

.. _operations-diagnostics:

Diagnostic commands
===================

All commands output JSON. :literal:`config-check`, :literal:`doctor`
and :literal:`legacy-report` send neither target HTTP nor DNS requests.
:literal:`policy-check` may use DNS but sends no target HTTP. With
:literal:`--no-dns`, that command also remains offline.

.. code-block:: bash
    :caption: Composer project; replace the CLI path for classic projects

    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor
    vendor/bin/typo3 http-guard:legacy-report
    vendor/bin/typo3 http-guard:policy-check https://www.example.org --no-dns
    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443 --endpoint erp-orders

.. list-table:: Diagnostics and their meaning
    :header-rows: 1

    * - Command
      - Result
    * - :literal:`config-check`
      - Schema, mode, place and revision of the policy, fingerprint of the
        :ref:`key for hosts <configuration-logging>`, number of endpoint and
        connection profiles and :ref:`warnings <operations-warnings>`; for an
        invalid policy every mistake.
    * - :literal:`doctor`
      - Actual versions, registry, cURL, proxy variable names and declared
        coverage, the same warnings and a check of the
        :ref:`HTTP settings of TYPO3 <operations-http-settings>`.
        :literal:`protected` applies only in supported enforce mode, and only if
        no proxy and no setting makes every request fail. The clients of TYPO3's
        client factory must also contain the handlers of the guard, and TYPO3
        must have built its service container from the present files; see
        :ref:`installation-update`.
    * - :literal:`legacy-report`
      - Inventory of existing HTTP contexts, host lists and options.
        Does not create profiles or automatic permissions.
    * - :literal:`policy-check <url>`
      - Current diagnostic evaluation as GET, optionally with a named
        profile. Does not grant a transferable transport permission. The
        HTTP setting :literal:`force_ip_resolve` of TYPO3 applies, as for every
        request.
        :literal:`decision` is :literal:`allow`, :literal:`deny`, in observe
        mode :literal:`would_deny`, or :literal:`unverifiable` if the addresses
        or the transport cannot be verified. A missing profile is
        :literal:`deny` in every mode, because no mode creates a client for it.

.. list-table:: Exit codes
    :header-rows: 1

    * - Code
      - Meaning
    * - 0
      - Successful check or allowed policy decision.
        :literal:`config-check` alone says nothing about protected sends.
    * - 2
      - Refusal by the policy, also in a mode that only reports it, or, for
        :literal:`doctor`, an explicitly unprotected mode.
    * - 3
      - Invalid configuration or registry, unsupported transport or proxy, or,
        for :literal:`doctor`, HTTP settings with which every request fails. The
        policy is not silently disabled.
    * - 4
      - Resolution cannot be verified, for example a DNS host without a
        static entry when using :literal:`policy-check --no-dns`.
    * - 5
      - :literal:`config-check` and :literal:`doctor` with
        :literal:`--fail-on-warning`: the check was successful, but there is a
        warning.

The actual JSON payload is authoritative. :literal:`httpSent=false`
means the diagnostic command sent no target HTTP; it does not mean
that an application will subsequently be protected automatically.

.. _operations-warnings:

Check a policy before a deployment
----------------------------------

For a valid policy, :literal:`config-check` and :literal:`doctor` output
:literal:`warnings`. Each of them is a list of the entries concerned, or
:literal:`true` or :literal:`false`. Endpoint profiles and
:ref:`connection profiles <connections-configuration>` have separate lists:

.. list-table:: Names of the warnings
    :header-rows: 1

    * - Name
      - Meaning
    * - :literal:`expiredEndpoints`, :literal:`expiredConnections`
      - Profiles whose :literal:`expiresAt` has passed. In :literal:`enforce`
        mode all requests and connections of their clients are refused.
    * - :literal:`expiringEndpoints`, :literal:`expiringConnections`
      - Profiles that expire within the next 30 days.
    * - :literal:`overdueEndpointReviews`, :literal:`overdueConnectionReviews`
      - Profiles whose :literal:`reviewAfter` has passed. They stay valid.
    * - :literal:`ineffectiveEndpoints`, :literal:`ineffectiveConnections`
      - Contradictions in a profile, each with the option and the reason. The
        profile can send nothing, because its networks are refused or do not
        contain the address of its host, or it expires before the warning
        about its review. A name that only DNS resolves is not checked.
    * - :literal:`misplacedPolicies`
      - Places below :php:`$GLOBALS['TYPO3_CONF_VARS']` that HTTP Guard does not
        read, although they hold options of a policy under the name of the
        extension or a similar one.
    * - :literal:`refusedHttpSettings`
      - Only for :literal:`doctor`: HTTP settings of TYPO3 with which every
        request fails in :literal:`enforce` mode, see
        :ref:`operations-http-settings`.
    * - :literal:`tlsVerificationPolicyNotRequired`
      - :literal:`tls.requireVerification` is :literal:`false`, which is the
        default.

With the option :literal:`--fail-on-warning`, both commands end with exit code 5
instead of 0 if there is a warning. The name of a warning restricts the option
to it, and the option can be repeated. Other exit codes stay as they are.

.. code-block:: bash
    :caption: Stop at any warning, or only at profiles that expire

    vendor/bin/typo3 http-guard:config-check --fail-on-warning
    vendor/bin/typo3 http-guard:config-check \
        --fail-on-warning=expiredEndpoints --fail-on-warning=expiringEndpoints

.. _operations-http-settings:

Check the HTTP settings of TYPO3
--------------------------------

TYPO3 applies the settings in :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']` to each
request. HTTP Guard or Guzzle refuses some of them, for example
:literal:`debug`, :literal:`stream`, a proxy, an unknown option, or a value of
:literal:`allow_redirects.max` above :literal:`redirects.max` of the policy. See
:ref:`api-refused-options` for the list. Every request that does not override
such a setting fails.

:literal:`doctor` passes the settings through the same checks as a request, but
sends nothing. In :literal:`enforce` mode, it ends with exit code 3 if a setting
is refused. :literal:`reasonCode` is the reason for which HTTP Guard refuses the
requests, and :literal:`message` names the settings and what is expected:

.. code-block:: text
    :caption: Message for the setting debug, without line breaks in the output

    No request can pass with these HTTP settings of TYPO3: HTTP.debug must be
    false. They are in $GLOBALS['TYPO3_CONF_VARS']['HTTP'], usually in
    config/system/settings.php or config/system/additional.php.

If Guzzle refuses a setting before HTTP Guard does, the requests fail with an
exception of Guzzle instead.

In the modes :literal:`observe` and :literal:`disabled`, HTTP Guard does not
stop these requests. There, only the warning :literal:`refusedHttpSettings`
names the settings, so that they can be corrected before the mode changes to
:literal:`enforce`. A proxy leads to exit code 3 in every mode, and so does a
setting with which Guzzle creates no client at all, for example a malformed
:literal:`base_uri`.

The command reads files such as the one in :literal:`HTTP.verify` as the user of
the command line. PHP-FPM can have other permissions. If the environment of the
command names a proxy, the settings are not checked, and
:literal:`refusedHttpSettings` is :literal:`null`.

.. _operations-invalid-configuration:

Find the cause of configuration_invalid
---------------------------------------

An invalid policy or registration stops TYPO3 with an exception. Its message
names the cause and what is expected. The TYPO3 log contains it, and the
commands above and :ref:`http-guard:connection-check
<connections-operations-diagnostics>` output it as :literal:`message`:

.. code-block:: text
    :caption: Message for a wrong mode, without line breaks in the output

    The policy of HTTP Guard is invalid: mode must be enforce, observe or
    disabled. The policy is in
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'], usually in
    config/system/additional.php.

The message names up to three mistakes of a policy. All of these commands
except :literal:`legacy-report` also output :literal:`problems`, a list of all
of them:

.. code-block:: json
    :caption: problems for a wrong mode and two wrong profile fields

    [
        "mode must be enforce, observe or disabled",
        "endpoints.erp-orders.allowedCidrs#2 must be /24 or narrower for IPv4 and /64 or narrower for IPv6",
        "endpoints.erp-orders.owner is missing and must be a text of 1 to 120 characters in UTF-8 without line breaks or other control characters"
    ]

If the list is empty, the policy is valid. Then :literal:`message` names what
else is wrong, for example a handler in :literal:`HTTP.handler` that is not
callable, or the class or service of another extension that takes the place of
TYPO3's request factory.

:literal:`allowedCidrs#2` is the second entry of the list. Static hosts,
profiles with an invalid ID and unknown keys that do not look like the name of
an option are also named by their position, because they could contain a value.
Apart from names of options, profiles, handlers, classes and services, the texts
repeat nothing from the configuration.

Clients of endpoint profiles and of Public Fetch also check the order of their
handlers when they are created. If a message lists these handlers, one of them
is at a wrong place, for example because another extension decorates the service
:php:`GuzzleClientFactory` of TYPO3 and adds a handler at the end. The commands
create no client and do not show this.

.. _operations-recovery:

TYPO3 does not start after a policy change
------------------------------------------

With an invalid policy or registration, the frontend, the backend and most
commands end with an error. The browser shows "Oops, an error occurred!", and
the command line shows the message of the exception. The diagnostic commands
of HTTP Guard and :literal:`cache:flush` still start, also under an abbreviated
name such as :literal:`http-guard:doc`. There, every request of TYPO3's clients
and every request and connection of the clients of HTTP Guard is refused with
:literal:`configuration_invalid`.

1. Run :literal:`http-guard:config-check`. Its :literal:`message` names the
   cause; see :ref:`operations-invalid-configuration`.
2. Correct the cause and repeat the command until it ends with exit code 0.
3. Run :literal:`cache:flush`. Before the correction it flushes the caches as
   well, but it then ends with exit code 1 and the message, so that a
   deployment stops.

Without a command line, read the message in the TYPO3 log and replace the file
that contains the policy, for example with SFTP or a new deployment. The
install tool neither shows nor changes the policy. It opens, but its functions
that load the extensions, such as flushing the caches, end with the same error.

If the policy cannot be corrected at once, replace the whole policy with an
empty one at the end of :file:`config/system/additional.php`. The defaults then
apply, and requests to public targets remain possible and protected:

.. code-block:: php
    :caption: Emergency policy without any option

    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [];

The policy :php:`['mode' => 'disabled']` also lets TYPO3 start, but it protects
nothing. Neither of the two contains a profile, so every client that is bound to
one fails with :literal:`grant_invalid`. Neither helps if the message names a
handler or a class of another extension, because these stop TYPO3 in every
mode.

.. _operations-rollout:

Rollout in an operator project
=============================

1. Inventory outbound HTTP paths: Core RequestFactory, bound PSR-18
   clients, Vault, external SDKs, direct Guzzle or cURL calls and early
   bootstrap connections. Map each path to its actual integration.
2. Run schema, registry, legacy and transport diagnostics in staging.
   Check Core contexts and existing restrictions.
3. Explicitly select :literal:`observe` if needed. Observations support
   investigation; observed requests do not automatically become permitted
   profiles. This mode provides no enforced pin binding.
4. Justify internal integrations individually. Configure exact origins,
   methods, owners, narrow networks and suitable expiry dates. Bind
   clients to profiles in trusted service code.
5. Enable :literal:`enforce` in a controlled pilot. Test allowed and
   denied targets, redirects, cancellation, OAuth legs and log redaction
   using actual target counters.
6. Approve the policy, package revision, dependency lock and evidence
   together.

The project includes technical evidence and reproducible fixtures.
They do not replace independent human security review or a pilot
with the operator's actual endpoints.

.. _operations-changes:

Changing or revoking policy
==========================

Configuration, registry, engine and clients have an immutable snapshot.
After changes, rebuild TYPO3 system and DI caches and restart long-lived
workers in a controlled manner. Existing clients do not acquire a new
policy solely because a file changed. If an immediate operational stop
is necessary, also terminate the affected worker or network path.
A transfer already running is not retroactively revoked.

:literal:`expiresAt` is rechecked on every new attempt immediately
before starting the native connection. :literal:`reviewAfter` only
produces a warning. Clearing DNS memoization does not replace a
registry or client update.

.. _operations-logging:

Decision logs
=============

The TYPO3 integration uses the :literal:`Netresearch.HttpGuard` logging
channel. The reporter uses event version 1 with timestamp, mode,
decision, fixed reason code, profile ID, policy revision, address class,
scheme, port, resolver source and an internally generated correlation
ID. According to :ref:`configuration-logging`, the host can be omitted,
represented by an HMAC or explicitly logged in clear text. The profile ID is
also there when the profile has expired.

Scheme, host and port name the server of the request; for a refused redirect,
this is the server that sent it. They are missing if the guard cannot read the
URL.

Bodies, headers, cookies, credentials, queries, complete URLs,
certificate or key paths and request objects are not part of the event
format. The correlation ID is random and not taken from an incoming
header. All events that one request causes carry the same ID, for example
its :literal:`allow` and the later refusal of its redirect. A redirect that
is followed is a request of its own, with an ID of its own. The ID has 24
hexadecimal digits. The ID of a request that a log writer sends while it writes
such an event has 26, and one of 28 digits belongs to a request that may be one
of these, see :ref:`api-sdk-options`.

By default, allowed decisions are not sampled for logging. Denial events
are rate limited per reporter and time window; counters continue to record
every decision with bounded labels. These counters end with the PHP
process: :php:`DecisionReporter::metrics()` returns them to code of the
same process, and an evaluation over a longer time needs the log. Logger
failures do not change authorization. When a log writer cannot be created, for
example because its log file belongs to another user, the guard logs none of its
decisions, and no message names the cause: check after the setup that a refused
request leaves an entry. A middleware between the two guard layers that waits
synchronously for the request can cause two events for one refusal.

In :literal:`observe` mode, :literal:`would_deny` indicates a detected
policy violation. This includes a redirect response that
:literal:`enforce` mode would refuse: it is reported with
:literal:`redirect_forbidden`. Whether it is followed is left to Guzzle, which
can still stop the request, for example at the maximum number of redirects.
A request that follows is evaluated on its own. Observe mode keeps the redirect
defaults of Guzzle and of the TYPO3 Core; :ref:`security-redirects` lists
what it reports where :literal:`enforce` mode installs other defaults.
It also includes a request that a middleware between the two handlers of the
guard changes in a way that :literal:`enforce` mode refuses: another origin
(:literal:`authority_mismatch`), replaced options (:literal:`grant_invalid`),
or a method, body or header that Public Fetch does not permit
(:literal:`option_forbidden`). Such a request is reported once, with the
reason that :literal:`enforce` mode would report, and it is still sent.
:literal:`unverifiable` indicates missing verifiable transport binding or
resolution. These events do not prove an enforced safe connection.

.. _operations-rollback:

Rollback
========

For a deliberate rollback, restore the previous policy, extension and
dependency lock together. A version before 0.2.0 rejects a policy with
:literal:`connections`. Rebuild caches (without Composer as described in
:ref:`installation-update`), restart workers and repeat functional and audit
checks. Alternatively, explicitly deploy
:literal:`observe` or :literal:`disabled`. Both reduce the additional
protection and must be identified operationally as unprotected.
:literal:`doctor` reports the deliberately unprotected mode with exit
code 2 unless another invalid capability produces exit code 3.

A high denial rate does not trigger an automatic rollback. Investigate
the cause, affected path, reason code and profile binding first.
Existing Vault controls are not removed by changing the mode.
Verify the project's actual deployment, cache and worker procedures
in the pilot.

.. toctree::
    :maxdepth: 1

    Reasons
