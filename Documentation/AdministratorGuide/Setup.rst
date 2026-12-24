.. _admin-setup:

========================================
Setup: from installation to enforce mode
========================================

This chapter describes a staged rollout of HTTP Guard: take stock of the
outbound connections, observe, evaluate the decisions, permit internal
endpoints with profiles and finally enforce. Small installations without
internal integrations can skip the observation phase and start directly
in :literal:`enforce` mode on a staging system.

.. important::
    The extension enforces as soon as it is active. A missing
    configuration means :literal:`enforce`, not :literal:`observe`. An
    observation phase therefore needs a policy with
    :literal:`'mode' => 'observe'` that is deployed **together with** the
    extension.

.. list-table:: The rollout at a glance
    :header-rows: 1
    :widths: 8 32 60

    * - Step
      - Action
      - Result
    * - 1
      - :ref:`Take stock <admin-setup-inventory>`
      - List of outbound connections and their owners.
    * - 2
      - :ref:`Install in observe mode <admin-setup-observe>`
      - Decisions are logged. A denied request is sent anyway, apart
        from two calls that fail in every mode.
    * - 3
      - :ref:`Evaluate the decisions <admin-setup-evaluate>`
      - List of the targets and options that enforce mode would deny.
    * - 4
      - :ref:`Create endpoint profiles <admin-setup-profiles>`
      - Internal integrations use bound clients.
    * - 5
      - :ref:`Switch to enforce <admin-setup-enforce>`
      - :literal:`http-guard:doctor` reports :literal:`"protected":true`.
    * - 6
      - :ref:`Operate <admin-setup-after>`
      - Monitoring, reviews and updates are in place.

.. _admin-setup-inventory:

Step 1: take stock of outbound connections
==========================================

HTTP Guard cannot list the outbound connections of an installation in
advance. Collect them from three sources.

**Legacy host lists.** The report counts the entries of TYPO3's
:literal:`HTTP.allowed_hosts` setting. It prints counts, no host names,
and creates no permissions:

.. code-block:: bash
    :caption: Count existing allowed_hosts entries

    vendor/bin/typo3 http-guard:legacy-report

**Source code.** Search the project's own extensions for HTTP clients:

.. code-block:: bash
    :caption: Find HTTP clients in project code; adjust the directory

    grep -rnE --include='*.php' \
        -e 'RequestFactory|GeneralUtility::getUrl|GuzzleClientFactory|ClientInterface' \
        -e 'GuzzleHttp.Client|curl_init|curl_multi_init|fsockopen|stream_socket_client|SoapClient' \
        packages/

Hits for :php:`RequestFactory`, :php:`GeneralUtility::getUrl()` and
TYPO3's :php:`GuzzleClientFactory` are guarded paths. So is a client
that the container injects as :php:`GuzzleHttp\ClientInterface` or
:php:`Psr\Http\Client\ClientInterface`, unless the service configuration
of the project assigns another client to these interfaces. A client
created with :php:`new \GuzzleHttp\Client()`, cURL functions, sockets
and :php:`SoapClient` are connections that HTTP Guard does **not**
cover.

PHP stream functions open HTTP URLs as well and are not covered either.
A second search lists the common ones:

.. code-block:: bash
    :caption: Find PHP stream functions in project code; adjust the directory

    grep -rnE --include='*.php' \
        -e '(^|[^A-Za-z0-9_>:$])(file_get_contents|fopen|readfile|file|copy)[[:space:]]*\(' \
        -e '(^|[^A-Za-z0-9_>:$])(get_headers|getimagesize|simplexml_load_file)[[:space:]]*\(' \
        packages/

A hit matters only where the argument can be a URL. The pattern names
common functions, not all of them: the PHP setting
:literal:`allow_url_fopen`, enabled by default, lets many more file
functions open a URL.

**Knowledge of the teams.** Ask for scheduler tasks, imports, webhooks,
payment, search, e-mail and single sign-on integrations. Record for each
connection the target origin, the purpose, the owner and whether the
target is public or internal.

.. _admin-setup-observe:

Step 2: install in observe mode
===============================

Deploy the extension together with this policy to a staging system that
resembles production:

.. literalinclude:: _ObservePolicy.php
    :language: php
    :caption: config/system/additional.php during the observation phase

Route the events to their own log file, so that allowed decisions are
kept as well. TYPO3's default configuration only writes warnings:

.. literalinclude:: _LogRouting.php
    :language: php
    :caption: config/system/additional.php: log routing for decision events

Both examples belong in the same file. Keep :literal:`<?php` and
:php:`declare(strict_types=1);` once at the top and append the second
example without them; see :ref:`configuration`.

The paths in this guide are those of a Composer project. A classic
installation reads :file:`typo3conf/system/additional.php` instead of
:file:`config/system/additional.php`, writes its log files to
:file:`typo3temp/var/log/` instead of :file:`var/log/` and usually
starts the commands with :literal:`php typo3/sysext/core/bin/typo3`
instead of :literal:`vendor/bin/typo3`; see :ref:`installation-classic`.
Use these paths in the commands of the following steps.

Provide the HMAC key for host names as an environment variable of the PHP
processes, for example :literal:`HTTP_GUARD_LOG_HMAC_KEY`, with a random value
of at least 32 bytes from the secret store of the platform. HTTP Guard reads
the key only from the environment of the PHP process itself:

*   **PHP-FPM.** PHP-FPM removes the variables of its service from the
    processes of a pool unless the pool passes them on;
    :literal:`clear_env = yes` is the default. Add the line
    :literal:`env[HTTP_GUARD_LOG_HMAC_KEY] = $HTTP_GUARD_LOG_HMAC_KEY`
    to the pool configuration. It copies the variable from the
    environment of the PHP-FPM service, for example from the systemd
    unit or the container. :literal:`clear_env = no` works as well, but
    passes every variable of the service to the pool, proxy variables
    included. Restart PHP-FPM afterwards.
*   **Web server.** Values that the web server passes with each
    request, such as :literal:`fastcgi_param` in nginx or
    :literal:`SetEnv` in Apache, are not read. Neither are values that
    a :file:`.env` loader writes only into :php:`$_ENV` or
    :php:`$_SERVER`.
*   **Command line.** The commands and the scheduler read the key from
    the environment of the shell, cron job or systemd unit that starts
    them.

Then rebuild the caches and check the state:

.. code-block:: bash
    :caption: Verify the observation setup

    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

:literal:`doctor` reports :literal:`"mode":"observe"`,
:literal:`"protected":false` and exit code 2 in this phase. That is
correct: the observation mode does not protect.

None of these commands shows whether the PHP-FPM processes can read the
HMAC key. Trigger an outgoing request through the website or the backend
and check that its event in the log file contains a :literal:`host`
field.

.. warning::
    In :literal:`observe` mode a denied request is sent anyway,
    connections are not bound to verified addresses and
    :literal:`resolver.staticHosts` entries are not used for the
    connection. Do not run the observation phase longer than necessary
    and never treat it as a protected state.

Two calls fail in every mode, also in :literal:`observe` and
:literal:`disabled`, and write no decision event: :php:`forEndpoint()`
with a profile ID that the active policy does not contain throws
:literal:`grant_invalid`, and Public Fetch with a method other than
:literal:`GET` or :literal:`HEAD` throws :literal:`option_forbidden`.
Deploy a profile no later than the code that binds a client to it, and
remove the profile only after that code.

.. _admin-setup-evaluate:

Step 3: evaluate the decisions
==============================

Exercise the system: run the scheduler tasks and imports, submit forms,
use the backend functions that fetch remote data. Then summarize the
events by decision, reason code and profile:

.. code-block:: bash
    :caption: Summary of all decisions in the observation log

    sed -n 's/^.*Outbound HTTP policy decision - //p' var/log/typo3_http_guard_*.log \
        | jq -r '[.decision, (.reasonCode // "-"), (.profileId // "-")] | @tsv' \
        | sort | uniq -c | sort -rn

.. code-block:: text
    :caption: Example result

          5 would_deny address_forbidden -
          4 allow - -
          1 unverifiable resolution_unverified -

Every line that is not :literal:`allow` needs a decision before the
switch to enforce:

.. list-table:: How to handle observed decisions
    :header-rows: 1
    :widths: 32 68

    * - Observation
      - Action
    * - :literal:`would_deny address_forbidden`
      - A request to an internal address. If the integration is
        legitimate, create a profile in step 4. If nobody knows the
        connection, investigate it: this is what the extension is for.
    * - :literal:`would_deny invalid_target` or
        :literal:`scheme_forbidden`
      - The calling code builds a URL that enforce mode rejects. Correct
        the code. A RequestFactory call usually logs this event twice in
        :literal:`observe` mode. For a URL that parsing repairs, for
        example one with a backslash or a space, the second event is the
        decision for the repaired URL, such as
        :literal:`would_deny address_forbidden` for an internal address;
        see :ref:`operations-events-decisions`.
    * - :literal:`unverifiable resolution_unverified`
      - The guard's resolver could not resolve the name. Check DNS or
        add a static host entry; see :ref:`admin-pitfalls`.
    * - :literal:`unverifiable` with :literal:`option_forbidden` or
        :literal:`proxy_unsupported`
      - The request uses options or a proxy that the controlled
        transport does not support. It will fail in enforce mode.
    * - :literal:`would_deny redirect_forbidden`
      - The target answered with a redirect that enforce mode refuses,
        and the request followed it. An ordinary RequestFactory request
        must stay on the same scheme, host and port: a redirect from
        :literal:`http://` to :literal:`https://` or to a
        :literal:`www.` host is refused as well. Correct the URL in the
        calling code or its configuration to the final address. Versions up
        to 0.1.5 do not report this event.
    * - :literal:`unverifiable redirect_forbidden`
      - The request asks for more redirects than :literal:`redirects.max`
        permits. With a value from 1 to 4, TYPO3's default of five redirects
        makes every RequestFactory request that keeps it produce this event in
        observe mode. It disappears in enforce mode, where the guard lowers
        TYPO3's default. A project-specific :literal:`HTTP.allow_redirects`
        value or a request option above the limit fails there; the option
        :literal:`true` and an array without :literal:`max` count as five.
        Such calls produce the same event here and none at all with the
        default :literal:`redirects.max`; see step 5. With 0, only requests
        that set their own redirects produce it; versions up to 0.1.5 produce
        it for every RequestFactory request that does not switch redirects off
        itself.

.. warning::
    Observe mode shows only the redirects that targets answered with during
    the observation. Versions up to 0.1.5 show none: check the redirects of
    the targets by hand before the switch, for example with
    :literal:`curl -sI <url>`. With :literal:`redirects.max` set to 0 it also
    omits the redirects of requests that set no redirects of their own:
    enforce mode returns such a redirect response to the calling code, which
    must be able to handle it. Test integrations that follow redirects in
    enforce mode on a staging system before the switch. See
    :ref:`security-redirects`.

For decisions about a target, the log shows which host is affected; see
:ref:`admin-auditing-hosts` for hashed host names. Events about request
options, a proxy or redirects carry no host; correlate them by time and
:literal:`profileId`. The log does not show which extension sent a request.
Use the inventory from step 1 and the time of the event to find the caller.

.. _admin-setup-profiles:

Step 4: create endpoint profiles
================================

For every legitimate internal integration, add one profile with the
exact origin, the methods and the narrowest network; see
:ref:`configuration-endpoints` and :ref:`admin-configuration-profiles`.
A developer then binds a client to the profile; see
:ref:`developer-first-integration`. A profile without a bound client has
no effect.

Check every profile without contacting the target:

.. code-block:: bash
    :caption: Evaluate a profile

    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders --endpoint erp-orders

In :literal:`observe` mode the output shows :literal:`"mode":"observe"`
and :literal:`"decision":"allow"` for a correct profile. The command
evaluates the request as :literal:`GET`: if the profile does not permit
:literal:`GET`, it reports :literal:`endpoint_mismatch` and ends with exit
code 2 even though the profile is correct, and the run logs that event.
Verify such a profile with a real request on the staging system instead,
and do not add :literal:`GET` to the profile only to pass the check.
Repeat step 3 until only expected denials remain.

.. _admin-setup-enforce:

Step 5: switch to enforce
=========================

1.  Set :literal:`'mode' => 'enforce'` or remove the key, first on the
    staging system. Use the remaining values of the production policy
    there as well: a :literal:`redirects.max` below 5 makes calls fail
    that pass :literal:`allow_redirects` as :literal:`true` or without
    :literal:`max`, and the observation phase does not show them; see
    :ref:`configuration-redirect-tls`.
2.  Deploy, rebuild the caches and restart PHP-FPM and all long-running
    workers.
3.  Run :literal:`http-guard:doctor`. The expected result is
    :literal:`"mode":"enforce"`, :literal:`"protected":true` and exit
    code 0.
4.  Test one permitted public request, one bound internal request and
    one forbidden request through the application; see
    :ref:`developer-testing-staging`.
5.  Repeat on production. Compare the :literal:`policyRevision` of all
    servers; see :ref:`admin-auditing-revision`.

An example of a reviewed production policy is shown in
:ref:`admin-configuration`.

.. _admin-setup-after:

Step 6: operate
===============

*   Reduce :literal:`logging.allowedSampleRate` to a small value or zero.
*   Alert on denials; see :ref:`admin-auditing-analysis` and
    :ref:`admin-incident`.
*   Evaluate :literal:`warnings.overdueEndpointReviews` from
    :literal:`http-guard:config-check` regularly, for example in a
    scheduled pipeline.
*   Check :literal:`expiresAt` of every profile before it is reached.
    :literal:`config-check` and :literal:`doctor` do not evaluate it,
    and in :literal:`enforce` mode an expired profile makes
    :php:`forEndpoint()` throw without a decision event; see
    :ref:`admin-incident-classify`. Set :literal:`reviewAfter` before
    :literal:`expiresAt` so that the review warning appears in time,
    and alert on the message
    :literal:`Outbound HTTP policy: grant_invalid` in the TYPO3 log.
*   Run :literal:`http-guard:config-check` and
    :literal:`http-guard:doctor` in every deployment.
*   Repeat the inventory when extensions are added or updated.
