.. _operations-diagnostics:
.. _operations-cli:

=================
Command reference
=================

HTTP Guard provides five diagnostic commands for the TYPO3 command line:
:literal:`http-guard:doctor`, :literal:`http-guard:config-check`,
:literal:`http-guard:policy-check`, :literal:`http-guard:connection-check` and
:literal:`http-guard:legacy-report`. Every command prints one line of JSON and
reports its result through the exit code. A call with invalid arguments or
options is answered by the console instead, with an error text and exit
code 1. None of the commands sends an HTTP request to a target, opens a
connection to one or changes the policy. Only :literal:`policy-check` and
:literal:`connection-check` send DNS queries. The fields
:literal:`"httpSent":false` and :literal:`"connectionOpened":false` say this
about the command, not about later requests of an application. The sample
outputs on this page are real outputs, last compared on 2026-12-26 with the
code of commit :literal:`a2c7cf3`; version numbers and revisions differ per
installation.

A sixth command, :literal:`http-guard:statistics-prune`, belongs to the
:ref:`control-center`: it deletes counters from the database; see
:ref:`operations-cli-statistics-prune`. What this page says about all commands
applies to the five diagnostic commands.

In a Composer project the commands are started with
:file:`vendor/bin/typo3`, in a classic installation usually with
:file:`typo3/sysext/core/bin/typo3`.

The commands also start with an invalid policy or registration, even under an
abbreviated name such as :literal:`http-guard:doc`, and then name the cause;
see :ref:`operations-invalid-configuration`. With an unsupported Guzzle or
cURL runtime or a configured proxy the extension registers, and
:literal:`doctor` reports the reason with exit code 3. An unsupported TYPO3
version stops TYPO3 earlier, when the extension is loaded; no command runs
then.

.. contents:: On this page
    :local:

.. _operations-cli-exit-codes:

Exit codes
==========

.. list-table:: Exit codes of the diagnostic commands
    :header-rows: 1
    :widths: 10 90

    * - Code
      - Meaning
    * - 0
      - The check succeeded, or :literal:`policy-check` or
        :literal:`connection-check` returned :literal:`allow`.
    * - 1
      - Usage error: a missing :literal:`<url>`, an option without its
        value, an unknown option or a surplus argument. The console
        prints an error text instead of JSON.
    * - 2
      - :literal:`policy-check`, :literal:`connection-check`: the request
        or connection is denied or would be denied. :literal:`doctor`: the
        mode is :literal:`observe` or :literal:`disabled`.
    * - 3
      - Invalid configuration or registration, a configured proxy or an
        unsupported runtime (:literal:`configuration_invalid`,
        :literal:`proxy_unsupported`, :literal:`transport_unsupported`).
        :literal:`doctor` in :literal:`enforce` mode: also an HTTP setting of
        TYPO3 with which every request fails.
    * - 4
      - :literal:`policy-check`, :literal:`connection-check`: the host
        name could not be resolved verifiably
        (:literal:`resolution_unverified`).
    * - 5
      - :literal:`config-check`, :literal:`doctor` with
        :literal:`--fail-on-warning`: the check succeeded, but there is a
        warning.

.. _operations-warnings:

Warnings: check a policy before a deployment
============================================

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
to it, and the option can be repeated. Other exit codes stay as they are. The
default policy causes the warning :literal:`tlsVerificationPolicyNotRequired`:
without a name, the option therefore needs
:literal:`tls.requireVerification` set to :literal:`true`.

.. code-block:: bash
    :caption: Stop at any warning, or only at profiles that expire

    vendor/bin/typo3 http-guard:config-check --fail-on-warning
    vendor/bin/typo3 http-guard:config-check \
        --fail-on-warning=expiredEndpoints --fail-on-warning=expiringEndpoints

.. _operations-invalid-configuration:

Find the cause of configuration_invalid
=======================================

An invalid policy or registration stops TYPO3 with an exception. Its message
names the cause and what is expected. The TYPO3 log contains it, and the
commands of this page output it as :literal:`message`:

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
callable, the class or service of another extension that takes the place of
TYPO3's request factory, or a service container that TYPO3 built from the files
of 0.2.0 or earlier; see :ref:`installation-update`.

:literal:`allowedCidrs#2` is the second entry of the field
:literal:`allowedCidrs`. Static hosts, profiles with an invalid ID and unknown
keys that do not look like the name of an option are also named by their
position, because they could contain a value. Apart from names of options,
profiles, handlers, classes and services, the texts repeat nothing from the
configuration.

Clients of endpoint profiles and of Public Fetch also check the order of their
handlers when they are created. If a message lists these handlers, one of them
is at a wrong place, for example because another extension decorates the service
:php:`GuzzleClientFactory` of TYPO3 and adds a handler at the end. The commands
create no client and do not show this.

.. _operations-cli-doctor:

http-guard:doctor
=================

Reports whether this process is protected: versions, proxy settings, HTTP
settings of TYPO3, mode, registration and warnings. It performs no DNS query.
Its only option is :literal:`--fail-on-warning`; see
:ref:`operations-warnings`.

.. code-block:: bash
    :caption: Synopsis

    vendor/bin/typo3 http-guard:doctor [--fail-on-warning[=<warning>]]

.. code-block:: json
    :caption: Output on a protected system, exit code 0

    {"eventVersion":1,"versions":{"php":"8.3.6","curl":"8.5.0","guzzlehttp/guzzle":"8.8.1","guzzlehttp/promises":"3.2.0","guzzlehttp/psr7":"3.7.0","typo3/cms-core":"14.3.14"},"proxy":{"processVariablesPresent":[],"serverHttpProxyPresent":false,"valuesRedacted":true},"coverage":{"coreRequestFactoryAfterRegistration":true,"incomingPsr15":false,"vaultAutomaticallyCovered":false,"rawGuzzleAutomaticallyCovered":false,"requestHandlerOverrideCovered":false,"proxySupported":false,"streamHandlerSupported":false,"earlyBootstrapCallsCovered":false},"statistics":{"enabled":false,"tableAvailable":true},"mode":"enforce","policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","registryValid":true,"warnings":{"overdueEndpointReviews":[],"overdueConnectionReviews":[],"tlsVerificationPolicyNotRequired":true,"expiredEndpoints":[],"expiredConnections":[],"expiringEndpoints":[],"expiringConnections":[],"ineffectiveEndpoints":[],"ineffectiveConnections":[],"misplacedPolicies":[],"refusedHttpSettings":[]},"protected":true,"reasonCode":null}

.. list-table:: Fields of the doctor output
    :header-rows: 1
    :widths: 32 68

    * - Field
      - Meaning
    * - :literal:`versions`
      - Installed PHP, libcurl, Guzzle, Promises, PSR-7 and TYPO3 Core
        versions.
    * - :literal:`proxy.processVariablesPresent`
      - Names of proxy variables in the process environment. Values are
        never printed.
    * - :literal:`proxy.serverHttpProxyPresent`
      - Whether :php:`$_SERVER['HTTP_PROXY']` is set in this process.
    * - :literal:`coverage`
      - Fixed statements about what the extension covers. They do not
        depend on the installation.
    * - :literal:`statistics`
      - Whether the :ref:`control-center` records (:literal:`enabled`) and
        whether its table is complete (:literal:`tableAvailable`). Neither
        changes the exit code.
    * - :literal:`mode`, :literal:`policyRevision`
      - Active mode and revision of the loaded policy.
    * - :literal:`registryValid`
      - Whether both guard middlewares and the RequestFactory decoration
        are registered consistently.
    * - :literal:`warnings`
      - Profiles and settings that need attention; see
        :ref:`operations-warnings`.
    * - :literal:`protected`
      - :literal:`true` only in :literal:`enforce` mode with a supported
        runtime, without a proxy and without an HTTP setting that makes every
        request fail. The clients of TYPO3's client factory must also contain
        the handlers of the guard, and TYPO3 must have built its service
        container from the present files; see :ref:`installation-update`.
    * - :literal:`reasonCode`
      - :literal:`null`, :literal:`proxy_unsupported`,
        :literal:`transport_unsupported`, :literal:`configuration_invalid` or,
        for a refused HTTP setting, the reason code of the requests:
        :literal:`option_forbidden` or :literal:`redirect_forbidden`.
    * - :literal:`message`, :literal:`problems`
      - Only if something is wrong: the cause in one sentence and, for an
        invalid policy, a list of all mistakes; see
        :ref:`operations-invalid-configuration`.

.. list-table:: Results of doctor
    :header-rows: 1
    :widths: 50 30 20

    * - Situation
      - Output
      - Exit code
    * - :literal:`enforce`, supported runtime, no proxy
      - :literal:`"protected":true`
      - 0
    * - :literal:`observe` or :literal:`disabled`
      - :literal:`"protected":false,"reasonCode":null`
      - 2
    * - Proxy variable or TYPO3 :literal:`HTTP.proxy` present
      - :literal:`"protected":false,"reasonCode":"proxy_unsupported"`
      - 3
    * - Unsupported cURL or Guzzle runtime
      - :literal:`"protected":false,"reasonCode":"transport_unsupported"`
      - 3
    * - HTTP setting with which every request fails, in :literal:`enforce`
      - :literal:`"protected":false`, the reason code of the requests and
        :literal:`message`; see :ref:`operations-http-settings`
      - 3
    * - Invalid policy or registration
      - :literal:`"registryValid":false,"protected":false,"reasonCode":"configuration_invalid"`
        and :literal:`message`
      - 3
    * - Clients without the handlers of the guard, or a service container from
        the files of 0.2.0 or earlier
      - :literal:`"registryValid":true,"protected":false,"reasonCode":"configuration_invalid"`
        and :literal:`message`
      - 3

:literal:`doctor` describes the process that runs it. It cannot see the
environment variables of PHP-FPM or another web server process.

.. _operations-http-settings:

Check the HTTP settings of TYPO3
--------------------------------

TYPO3 applies the settings in :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']` to each
request. HTTP Guard or Guzzle refuses some of them, for example
:literal:`debug`, :literal:`stream`, a proxy, an unknown option, or a value of
:literal:`allow_redirects.max` above :literal:`redirects.max` of the policy. See
:ref:`api-sdk-options` for the list. Every request that does not override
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

.. _operations-cli-config-check:

http-guard:config-check
=======================

Validates the policy and prints its mode, its place, its revision, a
fingerprint of the :ref:`key for hosts <configuration-logging>`, the number of
endpoint and connection profiles and warnings. Its only option is
:literal:`--fail-on-warning`; see :ref:`operations-warnings`.

.. code-block:: bash
    :caption: Synopsis

    vendor/bin/typo3 http-guard:config-check [--fail-on-warning[=<warning>]]

.. code-block:: json
    :caption: Output for the default policy, exit code 0

    {"schemaVersion":1,"mode":"enforce","policySource":"default","policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","hostKeyFingerprint":null,"endpointCount":0,"connectionCount":0,"warnings":{"overdueEndpointReviews":[],"overdueConnectionReviews":[],"tlsVerificationPolicyNotRequired":true,"expiredEndpoints":[],"expiredConnections":[],"expiringEndpoints":[],"expiringConnections":[],"ineffectiveEndpoints":[],"ineffectiveConnections":[],"misplacedPolicies":[]},"httpSent":false}

.. code-block:: json
    :caption: Output for a policy with a wrong mode, exit code 3

    {"decision":"deny","reasonCode":"configuration_invalid","httpSent":false,"diagnosticOnly":true,"message":"The policy of HTTP Guard is invalid: mode must be enforce, observe or disabled. The policy is in $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'], usually in config/system/additional.php.","problems":["mode must be enforce, observe or disabled"]}

:ref:`configuration-recovery` describes the way back from an invalid policy.
An overdue review of an endpoint profile appears as
:literal:`"overdueEndpointReviews":["erp-orders"]`, that of a connection
profile under :literal:`overdueConnectionReviews`. The exit code stays 0. A
pipeline that should stop uses
:literal:`--fail-on-warning=overdueEndpointReviews`.

:literal:`policySource` is :literal:`EXTCONF.nr_http_guard`, or
:literal:`default` without a policy in the right place.
:literal:`hostKeyFingerprint` is :literal:`null` without a key. Exit code 0
confirms a valid policy. It says nothing about the mode or the transport; use
:literal:`doctor` for that.

.. _operations-cli-policy-check:

http-guard:policy-check
=======================

Evaluates one URL against the active policy as a :literal:`GET` request
without opening a connection to the target. The command checks the URL syntax,
the scheme, the endpoint profile, the name resolution and the address rules,
and it applies the address family in :literal:`HTTP.force_ip_resolve`. It does
not check proxy settings, request options such as :literal:`verify` or
redirects. A request to a URL that the command reports as :literal:`allow` can
therefore still be denied with :literal:`proxy_unsupported`,
:literal:`option_forbidden` or :literal:`redirect_forbidden`.

.. code-block:: bash
    :caption: Synopsis

    vendor/bin/typo3 http-guard:policy-check <url> [--endpoint=<profile-id>] [--no-dns]

.. list-table:: Arguments and options
    :header-rows: 1
    :widths: 28 72

    * - Argument or option
      - Meaning
    * - :literal:`<url>`
      - Required. The absolute HTTP or HTTPS URL to evaluate. Quote it
        in the shell.
    * - :literal:`--endpoint=<profile-id>`
      - Evaluate as the bound client of this profile. Without the
        option, the URL is evaluated as an ordinary public request.
    * - :literal:`--no-dns`
      - Do not query DNS. A host name without a
        :literal:`resolver.staticHosts` entry then ends with
        :literal:`resolution_unverified` and exit code 4. IP literals
        and static hosts are evaluated normally.

.. code-block:: bash
    :caption: Examples

    vendor/bin/typo3 http-guard:policy-check http://169.254.169.254/latest/meta-data/
    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders --endpoint erp-orders
    vendor/bin/typo3 http-guard:policy-check https://www.example.org --no-dns

.. code-block:: json
    :caption: A denied metadata address, exit code 2

    {"mode":"enforce","decision":"deny","reasonCode":"address_forbidden","profileId":null,"policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","httpSent":false,"diagnosticOnly":true}

.. code-block:: json
    :caption: An allowed bound endpoint, exit code 0

    {"mode":"enforce","decision":"allow","reasonCode":null,"profileId":"erp-orders","policyRevision":"3194bd8c64fdd4c2f5c55d1e60658ae876064f2b60f87bf83fee8b2a85804fde","httpSent":false,"diagnosticOnly":true}

.. code-block:: json
    :caption: A host name with --no-dns and without a static entry, exit code 4

    {"mode":"enforce","decision":"unverifiable","reasonCode":"resolution_unverified","profileId":null,"policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","httpSent":false,"diagnosticOnly":true}

.. list-table:: Values of decision
    :header-rows: 1
    :widths: 25 75

    * - Value
      - Meaning
    * - :literal:`allow`
      - The policy permits the request.
    * - :literal:`deny`
      - The policy denies the request. An unknown :literal:`--endpoint` is
        :literal:`deny` in every mode, because no mode creates a client for it.
    * - :literal:`would_deny`
      - Mode :literal:`observe`: the request would be denied in
        :literal:`enforce` mode.
    * - :literal:`unverifiable`
      - The host name could not be resolved verifiably, so no decision
        about its addresses is possible.

Points to keep in mind:

*   The command evaluates only :literal:`GET`. A profile that lacks
    :literal:`GET` yields :literal:`endpoint_mismatch` although other
    methods are permitted.
*   Without :literal:`--no-dns`, host names are resolved with real DNS
    queries. No HTTP request is sent in any case.
*   The command also evaluates in :literal:`disabled` mode and then
    reports :literal:`"mode":"disabled"`. In that mode real requests are
    not evaluated at all.
*   Each run that reaches the evaluation reports one decision event,
    like a real request. It is visible in the log under the same
    conditions; see :ref:`operations-events`. A run that fails earlier
    reports none, for example with an invalid URL, an unknown or expired
    :literal:`--endpoint` or :literal:`--no-dns` without a static entry.
*   The result is diagnostic. It does not reserve or grant anything for
    a later request.

.. _operations-cli-connection-check:

http-guard:connection-check
===========================

Lists the :ref:`connection profiles <connections>` of the policy or, with the
ID of a profile, evaluates that profile like the client that is bound to it,
without opening a connection. An evaluation resolves the host. It also checks
that the installed PHP and libcurl can enforce the profile and that no proxy
variable is set in the process.

.. code-block:: bash
    :caption: Synopsis

    vendor/bin/typo3 http-guard:connection-check [<profile-id>] [--no-dns]

.. code-block:: json
    :caption: Output for a policy without connection profiles, exit code 0

    {"mode":"enforce","policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","connectionCount":0,"connections":[],"connectionOpened":false,"diagnosticOnly":true}

.. code-block:: json
    :caption: An allowed connection profile, exit code 0

    {"mode":"enforce","decision":"allow","reasonCode":null,"profileId":"erp-files","policyRevision":"b2cd53cdada0f1d20d7955e1b5b5b54a3947df589c2b1c393c641942655b663b","target":"ftpes://files.erp.internal.example:21","client":"fileTransfer","transportSecurity":"tls","dataPorts":[1024,65535],"hostKeyFingerprints":[],"reviewOverdue":false,"expired":false,"connectionOpened":false,"diagnosticOnly":true}

:ref:`connections-operations-diagnostics` explains the fields and the exit
codes.

.. _operations-cli-legacy-report:

http-guard:legacy-report
========================

Counts the entries of TYPO3's :literal:`HTTP.allowed_hosts` setting as
preparation for a migration. It takes no arguments, creates no endpoint
profiles and does not change the policy.

.. code-block:: bash
    :caption: Synopsis

    vendor/bin/typo3 http-guard:legacy-report

.. code-block:: json
    :caption: Output without legacy entries, exit code 0

    {"automaticGrantsCreated":0,"sources":[{"location":"HTTP.allowed_hosts","semantics":"flat Vault legacy entries","entries":0},{"location":"HTTP.allowed_hosts[context]","semantics":"Core context lists","contexts":0,"entries":0}],"invalidEntries":0,"requiredEndpointFields":["origin","allowedCidrs","methods","purpose","owner"],"missingLegacyFields":["scheme","port","addressRanges","methods","purpose","owner"],"policyChanged":false,"httpSent":false,"reasonCode":null}

.. list-table:: Fields of the legacy report
    :header-rows: 1
    :widths: 32 68

    * - Field
      - Meaning
    * - :literal:`sources`
      - Number of flat host entries and of context lists with their
        entries in :literal:`HTTP.allowed_hosts`.
    * - :literal:`invalidEntries`
      - Number of values that are not host strings: each top-level
        entry that is neither a string nor a list, each item inside a
        context list that is not a string, and 1 if
        :literal:`HTTP.allowed_hosts` itself is not an array. The valid
        hosts of a list with invalid items still count under
        :literal:`sources`.
    * - :literal:`requiredEndpointFields`
      - Fields that every endpoint profile needs.
    * - :literal:`missingLegacyFields`
      - Information that a host list does not contain and that must be
        decided for each profile.
    * - :literal:`automaticGrantsCreated`, :literal:`policyChanged`
      - Always :literal:`0` and :literal:`false`. The report never
        creates permissions.

The report lists counts only, no host names. It does not find outbound
connections in extension code; see :ref:`admin-setup-inventory` for the
complete inventory.

.. _operations-cli-statistics-prune:

http-guard:statistics-prune
===========================

Deletes counters of the :ref:`control-center`: without an option those that are
older than :confval:`statisticsRetentionDays
<control-center-statistics-retention-days>`, with :literal:`--all` every one.
The command changes the database, and unlike the diagnostic commands it does not
start with an invalid policy. :ref:`control-center-retention` says when to run
it and lists its exit codes.

.. code-block:: bash
    :caption: Synopsis

    vendor/bin/typo3 http-guard:statistics-prune [--days=<days> | --all]

.. code-block:: json
    :caption: Output, exit code 0

    {"status":"ok","retentionDays":30,"removedCounters":0}
