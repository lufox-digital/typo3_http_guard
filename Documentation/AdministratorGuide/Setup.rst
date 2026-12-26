.. _operations-rollout:
.. _admin-setup:

==========================================
Rollout: from installation to enforce mode
==========================================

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
        from two calls that fail in every mode. The clients for connection
        profiles still refuse some operations; see
        :ref:`connections-operations-modes`.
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

The paths in this guide are those of a Composer project. A classic
installation reads :file:`typo3conf/system/additional.php` instead of
:file:`config/system/additional.php`, writes its log files to
:file:`typo3temp/var/log/` instead of :file:`var/log/` and usually
starts the commands with :literal:`php typo3/sysext/core/bin/typo3`
instead of :literal:`vendor/bin/typo3`; see :ref:`installation-classic`.
In such an installation, use these paths in the commands of the following
steps.

.. _admin-setup-inventory:

Step 1: take stock of outbound connections
==========================================

HTTP Guard cannot list the outbound connections of an installation in
advance. Collect them from three sources.

**Host lists in TYPO3.** The setting :literal:`HTTP.allowed_hosts` names
the hosts that a project permits for certain requests, for example for
webhooks. These targets belong in the inventory. Look them up in the
configuration files:

.. code-block:: bash
    :caption: Find existing allowed_hosts entries

    grep -rn -A 8 "allowed_hosts" config/system/

No output means that the project has no such list. HTTP Guard does not
turn an entry into a permission.

**Source code.** Search the project's own extensions for HTTP, FTP and SSH
clients and for sockets:

.. code-block:: bash
    :caption: Find clients in project code; adjust the directory

    grep -rnE --include='*.php' \
        -e 'RequestFactory|GeneralUtility::getUrl|GuzzleClientFactory|ClientInterface' \
        -e 'GuzzleHttp.Client|curl_init|curl_multi_init|fsockopen|stream_socket_client|SoapClient' \
        -e 'ftp_connect|ftp_ssl_connect|ssh2_connect|phpseclib' \
        packages/

Then search the installed third-party extensions. The command takes their
names from :file:`composer.lock`; in a classic installation, search
:file:`typo3conf/ext/` instead:

.. code-block:: bash
    :caption: Find clients in installed extensions

    grep -rnE --include='*.php' \
        -e 'RequestFactory|GeneralUtility::getUrl|GuzzleClientFactory|ClientInterface' \
        -e 'GuzzleHttp.Client|curl_init|curl_multi_init|fsockopen|stream_socket_client|SoapClient' \
        -e 'ftp_connect|ftp_ssl_connect|ssh2_connect|phpseclib' \
        $(jq -r '.packages[] | select(.type == "typo3-cms-extension" and .name != "lufox/lf-http-guard") | "vendor/" + .name' composer.lock)

The search does not cover PHP libraries that an extension uses, for
example the SDK of a payment provider.

Hits for :php:`RequestFactory` and TYPO3's :php:`GuzzleClientFactory` are
guarded paths. So is a client that the container injects as
:php:`GuzzleHttp\ClientInterface` or :php:`Psr\Http\Client\ClientInterface`,
unless the service configuration of the project assigns another client to these
interfaces. The exception is a hit for :php:`GuzzleClientFactory` in an
:file:`ext_localconf.php`: a client that is created there keeps the handlers of
that moment and stays unguarded; see :ref:`security-coverage`.
:php:`GeneralUtility::getUrl()` is guarded only if the URL begins with
:literal:`http` or :literal:`https` in lower-case letters. TYPO3 passes every
other URL, such as :literal:`HTTP://` or :literal:`compress.zlib://http://`, to
:php:`file_get_contents()`; see :ref:`admin-pitfalls-coverage`.

A client created with :php:`new \GuzzleHttp\Client()`, cURL functions,
sockets, FTP and SSH functions and :php:`SoapClient` open connections that
HTTP Guard does **not** cover. Code for FTP, FTPS, SFTP, SSH, TCP or TLS can
be changed to a client with a connection profile; see :ref:`connections`.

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
functions open a URL. If no extension needs that, switch the setting off:
PHP's file functions then open no HTTP or FTP URL at all.

**Knowledge of the teams.** Ask for scheduler tasks, imports, webhooks,
payment, search, e-mail and single sign-on integrations. Record for each
connection the target origin, the purpose, the owner and whether the
target is public or internal.

.. _admin-setup-observe:

Step 2: install in observe mode
===============================

Use a staging system that resembles production. Add this policy first:

.. literalinclude:: _ObservePolicy.php
    :language: php
    :caption: config/system/additional.php during the observation phase

Route the events to their own log file, so that allowed decisions are
kept as well. TYPO3's default configuration only writes warnings:

.. literalinclude:: _LogRouting.php
    :language: php
    :caption: config/system/additional.php: log routing for decision events

Also add the lines from :ref:`admin-auditing-caller`: with them, every
denial names the code that sent the request. All three examples belong in
the same file. Keep :literal:`<?php` and :php:`declare(strict_types=1);`
once at the top and append the other examples without them; see
:ref:`configuration`.

Then install the extension and check the state. In the reverse order the
extension starts in :literal:`enforce` mode:

.. code-block:: bash
    :caption: Install the extension after the policy

    composer require lufox/lf-http-guard:^0.3
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor
    vendor/bin/typo3 http-guard:legacy-report

:literal:`doctor` reports :literal:`"mode":"observe"`,
:literal:`"protected":false` and exit code 2 in this phase. That is
correct: the observation mode does not protect. :literal:`legacy-report`
counts the entries that TYPO3 loads from :literal:`HTTP.allowed_hosts`;
compare the number with the lists from step 1.

If you prefer the backend to the command line, also switch on the recording of
the :ref:`control-center <control-center-setup>` now. With the policy above it
shows the host names as well. One kind of denial stands only in the log; step 3
names it.

.. warning::
    In :literal:`observe` mode a denied request is sent anyway,
    connections are not bound to verified addresses and
    :literal:`resolver.staticHosts` entries are not used for the
    connection. Do not run the observation phase longer than necessary
    and never treat it as a protected state.

Deploy a profile no later than the code that binds a client to it, and remove
the profile only after that code: without the profile, :php:`forEndpoint()`
fails in every mode; see :ref:`configuration-mode`.

.. _admin-setup-evaluate:

Step 3: evaluate the decisions
==============================

Exercise the system: run the scheduler tasks and imports, submit forms,
use the backend functions that fetch remote data. Then list the denials
with their targets and the code that sent the requests:

.. literalinclude:: _ListDenials.sh
    :language: bash
    :caption: Which requests would enforce mode deny?

.. code-block:: text
    :caption: Example result, columns aligned and paths shortened

    2  would_deny    redirect_forbidden  feed.example.org      443   …/FeedImport.php:16
    1  would_deny    address_forbidden   erp.internal.example  8443  …/ErpExport.php:17
    1  unverifiable  option_forbidden    feed.example.org      443   …/FeedImport.php:21

The columns show the number of events, the decision, the reason code, the
host, the port and the calling code. The command reads only the events of the
current policy. No output means that enforce mode would deny none of the
requests, provided that requests were logged at all; to count the events, run
:literal:`grep -c "Outbound HTTP policy decision" var/log/typo3_*.log`.
If the control center records, its view :guilabel:`Policy violations` also shows
the decisions for each extension, but for the whole selected period: violations
from before a change of the policy stay in the list. It does not show requests
that an extension sends before TYPO3 has booted: only the command lists them, as
:literal:`would_deny configuration_invalid`.

Every line needs a decision before the switch to enforce:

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
        add a static host entry; see :ref:`admin-pitfalls`. An internal
        name also needs an endpoint profile and a bound client: with the
        static entry alone, the next denial is
        :literal:`address_forbidden`.
    * - :literal:`unverifiable` with :literal:`option_forbidden` or
        :literal:`proxy_unsupported`
      - The request uses options or a proxy that the controlled
        transport does not support. It will fail in enforce mode.
        :ref:`api-sdk-options` lists the accepted options.
    * - :literal:`would_deny configuration_invalid`
      - The code sent the request before TYPO3 had booted, or an extension has
        changed the list of handlers. Enforce mode refuses such a request, and
        TYPO3 may then not start at all. Correct the code before the switch; see
        :ref:`developer-troubleshooting-configuration-invalid`. If the file is
        :file:`ext_localconf_<hash>.php` in TYPO3's cache, the comment above the
        line names the extension. Versions up to 0.1.5 do not report this event;
        version 0.2.0 reports it only for requests after TYPO3 has booted.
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
        permits, or follows more of them. A project-specific
        :literal:`HTTP.allow_redirects` value or a request option above the
        limit fails in enforce mode before anything is sent; the option
        :literal:`true` and an array without :literal:`max` count as five.
        With the default :literal:`redirects.max` of 5 only values above five
        produce the event; the option :literal:`true` and an array without
        :literal:`max` then stay invisible; see step 5. Up to version 0.2.0
        each RequestFactory request that keeps TYPO3's default produces the
        event as well when the value is from 1 to 4, up to version 0.1.5 also
        when it is 0.

.. warning::
    Observe mode shows only the redirects that targets answered with during
    the observation. Versions up to 0.1.5 show none: check the redirects of
    the targets by hand before the switch, for example with
    :literal:`curl -sI <url>`. With :literal:`redirects.max` set to 0 it also
    omits the redirects of requests that do not set :literal:`allow_redirects`
    themselves: enforce mode returns such a redirect response to the calling
    code, which must be able to handle it. Test integrations that follow
    redirects in enforce mode on a staging system before the switch. See
    :ref:`security-redirects`.

For a refused redirect the command shows the server that sent it, not the target
of the redirect. In versions up to 0.2.0, events of HTTP requests about request
options, a proxy or redirects carry no host; there the file and line of the
caller show which request they belong to. After every change of the policy,
exercise the system again: the command then shows only decisions under the new
policy.

.. _admin-setup-profiles:

Step 4: create endpoint profiles
================================

For every legitimate internal integration, add one profile with the
exact origin, the methods and the narrowest network; see
:ref:`configuration-endpoints` and :ref:`admin-configuration-profiles`.
A developer then binds a client to the profile; see
:ref:`developer-first-integration`. If a third-party extension sends the
request, see :ref:`developer-howto-third-party`. A profile without a bound
client has no effect.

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

1.  Replace the observation policy by the production policy, first on the
    staging system; :ref:`admin-configuration` shows a reviewed example.
    Set :literal:`'mode' => 'enforce'` or remove the key, provide the
    :ref:`key for hashed host names <admin-setup-hmac>` and remove the
    lines from :ref:`admin-auditing-caller`. A :literal:`redirects.max`
    below 5 makes calls fail that pass :literal:`allow_redirects` as
    :literal:`true` or without :literal:`max`. The observation phase shows
    them only if it used the same value; see
    :ref:`configuration-redirect-tls`.
2.  Deploy, rebuild the caches and restart PHP-FPM and all long-running
    workers.
3.  Run :literal:`http-guard:doctor`. The expected result is
    :literal:`"mode":"enforce"`, :literal:`"protected":true` and exit
    code 0.
4.  Test one permitted public request, one bound internal request and
    one forbidden request through the application; see
    :ref:`developer-testing-staging`. The event of the forbidden request
    must contain a :literal:`host` field. If it does not, the PHP-FPM
    processes cannot read the key; none of the commands shows this.
5.  Repeat on production. Compare the :literal:`policyRevision` of all
    servers; see :ref:`admin-auditing-revision`.

.. _admin-setup-hmac:

Provide the key for hashed host names
-------------------------------------

The production policy stores host names as keyed hashes; see
:ref:`admin-auditing-hosts`. Provide the key as an environment variable of
the PHP processes, for example :literal:`HTTP_GUARD_LOG_HMAC_KEY`, with a
random value of at least 32 bytes from the secret store of the platform;
:literal:`openssl rand -hex 32` creates such a value. HTTP Guard reads the
key only from the environment of the PHP process itself:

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

.. _operations-rollback:

Roll back
---------

Many denials are a reason to look for the cause, not to switch off the
protection: find the reason code and the affected integration first, as
described in :ref:`admin-incident`. HTTP Guard never changes its mode by
itself.

To return to the last working state, restore the previous policy, the extension
and the dependency lock together. A version before 0.2.0 rejects a policy with
:literal:`connections` and does not have
:php:`ConnectionClientFactoryInterface`; :ref:`installation-update` names what
to change first. Rebuild the caches, restart PHP-FPM and all long-running
workers and repeat the three test requests from step 5. In an installation
without Composer, stop the cron job of the TYPO3 scheduler and replace the whole
folder of the extension. The website can answer with HTTP 500 then until the
caches are flushed; see :ref:`installation-update`. The way back to the former
name of the extension has an order of its own; see :ref:`rename-lufox-back`.

Changing only the mode to :literal:`observe` or :literal:`disabled` is possible
as well, but removes the protection: treat the system as unprotected until the
next switch. :literal:`http-guard:doctor` then ends with exit code 2, or with 3
when something else is invalid. The mode does not change the controls of other
extensions, for example of nr-vault.

.. _admin-setup-after:

Step 6: operate
===============

*   Reduce :literal:`logging.allowedSampleRate` to a small value or zero.
*   Alert on denials; see :ref:`admin-auditing-analysis` and
    :ref:`admin-incident`.
*   Run :literal:`http-guard:config-check --fail-on-warning` in a daily
    scheduled job. From 30 days before a profile expires, and once a review is
    overdue, it ends with exit code 5. With the default value of
    :literal:`tls.requireVerification` it always ends with this code; restrict
    the option to single warnings then, see :ref:`operations-warnings`.
*   Renew a profile before its :literal:`expiresAt`, then restart all workers: a
    running worker keeps the date that it read at its start. In :literal:`enforce`
    mode an expired endpoint profile makes :php:`forEndpoint()` throw without
    a decision event; see :ref:`admin-incident-classify`. Alert on
    :literal:`grant_invalid` in the TYPO3 log as well.
*   Run :literal:`http-guard:config-check` and
    :literal:`http-guard:doctor` in every deployment.
*   If the control center records, run :literal:`http-guard:statistics-prune`
    every day; see :ref:`control-center-retention`.
*   Repeat the inventory when extensions are added or updated.
