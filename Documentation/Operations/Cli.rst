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
outputs on this page are real outputs, last compared on 2026-12-24 with the
code of commit :literal:`e8ffb14`; version numbers and revisions differ per
installation.

In a Composer project the commands are started with
:file:`vendor/bin/typo3`, in a classic installation usually with
:file:`typo3/sysext/core/bin/typo3`.

The commands also run when the extension could not register because of
an invalid configuration; they then report the reason instead of failing
during boot. With an unsupported Guzzle or cURL runtime or a configured
proxy the extension registers, and :literal:`doctor` reports the reason
with exit code 3. An unsupported TYPO3 version stops TYPO3 earlier, when
the extension is loaded; no command runs then.

.. _operations-cli-exit-codes:

Exit codes
==========

.. list-table:: Exit codes of all commands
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
    * - 4
      - :literal:`policy-check`, :literal:`connection-check`: the host
        name could not be resolved verifiably
        (:literal:`resolution_unverified`).

.. _operations-cli-doctor:

http-guard:doctor
=================

Reports whether this process is protected: versions, proxy settings,
mode, registration and warnings. It takes no arguments and performs no
DNS query.

.. code-block:: bash
    :caption: Synopsis

    vendor/bin/typo3 http-guard:doctor

.. code-block:: json
    :caption: Output on a protected system, exit code 0

    {"eventVersion":1,"versions":{"php":"8.3.6","curl":"8.5.0","guzzlehttp/guzzle":"8.8.1","guzzlehttp/promises":"3.2.0","guzzlehttp/psr7":"3.7.0","typo3/cms-core":"14.3.14"},"proxy":{"processVariablesPresent":[],"serverHttpProxyPresent":false,"valuesRedacted":true},"coverage":{"coreRequestFactoryAfterRegistration":true,"incomingPsr15":false,"vaultAutomaticallyCovered":false,"rawGuzzleAutomaticallyCovered":false,"requestHandlerOverrideCovered":false,"proxySupported":false,"streamHandlerSupported":false,"earlyBootstrapCallsCovered":false},"mode":"enforce","policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","registryValid":true,"warnings":{"overdueEndpointReviews":[],"overdueConnectionReviews":[],"tlsVerificationPolicyNotRequired":true},"protected":true,"reasonCode":null}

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
    * - :literal:`mode`, :literal:`policyRevision`
      - Active mode and revision of the loaded policy.
    * - :literal:`registryValid`
      - Whether both guard middlewares and the RequestFactory decoration
        are registered consistently.
    * - :literal:`warnings.overdueEndpointReviews`,
        :literal:`warnings.overdueConnectionReviews`
      - IDs of the endpoint and connection profiles whose
        :literal:`reviewAfter` date has passed.
    * - :literal:`warnings.tlsVerificationPolicyNotRequired`
      - :literal:`true` while :literal:`tls.requireVerification` is
        :literal:`false`.
    * - :literal:`protected`
      - :literal:`true` only in :literal:`enforce` mode with a supported
        runtime and without a proxy.
    * - :literal:`reasonCode`
      - :literal:`null`, :literal:`proxy_unsupported`,
        :literal:`transport_unsupported` or
        :literal:`configuration_invalid`.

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
    * - Invalid policy or registration
      - :literal:`"registryValid":false,"protected":false,"reasonCode":"configuration_invalid"`
      - 3

:literal:`doctor` describes the process that runs it. It cannot see the
environment variables of PHP-FPM or another web server process.

.. _operations-cli-config-check:

http-guard:config-check
=======================

Validates the policy and prints its mode, its revision, the number of
endpoint and connection profiles and warnings. It takes no arguments.

.. code-block:: bash
    :caption: Synopsis

    vendor/bin/typo3 http-guard:config-check

.. code-block:: json
    :caption: Output for the default policy, exit code 0

    {"schemaVersion":1,"mode":"enforce","policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","endpointCount":0,"connectionCount":0,"warnings":{"overdueEndpointReviews":[],"overdueConnectionReviews":[],"tlsVerificationPolicyNotRequired":true},"httpSent":false}

.. code-block:: json
    :caption: Output for an invalid policy, exit code 3

    {"decision":"deny","reasonCode":"configuration_invalid","httpSent":false,"diagnosticOnly":true}

This output does not name the faulty entry; :ref:`configuration-recovery`
shows how to find it. An overdue review of an endpoint profile appears as
:literal:`"overdueEndpointReviews":["erp-orders"]`, that of a connection
profile under :literal:`overdueConnectionReviews`. The exit code stays 0, so a
pipeline that should stop on overdue reviews must evaluate the JSON.
Exit code 0 confirms a valid policy. It says nothing about the mode or
the transport; use :literal:`doctor` for that.

.. _operations-cli-policy-check:

http-guard:policy-check
=======================

Evaluates one URL against the active policy as a :literal:`GET` request
without opening a connection to the target. The command checks the URL
syntax, the scheme, the endpoint profile, the name resolution and the
address rules. It does not check proxy settings, request options such
as :literal:`verify` or redirects. A request to a URL that the command
reports as :literal:`allow` can therefore still be denied with
:literal:`proxy_unsupported`, :literal:`option_forbidden` or
:literal:`redirect_forbidden`.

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

    {"decision":"deny","reasonCode":"resolution_unverified","httpSent":false,"diagnosticOnly":true}

.. list-table:: Values of decision
    :header-rows: 1
    :widths: 25 75

    * - Value
      - Meaning
    * - :literal:`allow`
      - The policy permits the request.
    * - :literal:`deny`
      - The policy denies the request.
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
    reports none, for example with an invalid URL, an unknown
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
