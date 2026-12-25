.. _developer-troubleshooting:

==========================
Troubleshooting by symptom
==========================

This page maps typical symptoms of HTTP Guard to their causes and to the
check that confirms the cause. Start with the symptom you see. The
reason codes are explained in :ref:`operations-reasons`, the commands in
:ref:`operations-cli`.

.. contents:: On this page
    :local:

.. _developer-troubleshooting-first:

First checks
============

.. code-block:: bash
    :caption: Three commands that answer most questions

    vendor/bin/typo3 http-guard:doctor
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:policy-check <url> [--endpoint <profile-id>]

:literal:`doctor` describes the process in which it runs. A command-line
process and PHP-FPM can have different environment variables. When a
problem appears only in web requests, compare the environment of the
PHP-FPM process with the command line.

.. _developer-troubleshooting-symptoms:

Symptoms
========

.. _developer-troubleshooting-policy-exception:

A request fails with "Outbound HTTP policy: ..."
------------------------------------------------

The text after the colon is the reason code. HTTP Guard denied the
request, usually before a connection was opened. A sentence after the code
explains the cause of :literal:`configuration_invalid` and
:literal:`grant_invalid`.

.. list-table:: Most frequent reason codes in application code
    :header-rows: 1
    :widths: 28 72

    * - Reason code
      - Typical cause
    * - :literal:`address_forbidden`
      - The host resolves to an internal or special address and the
        request was not sent through a bound client.
    * - :literal:`endpoint_mismatch`
      - The bound client was used for another origin, port, method or
        address than its profile permits.
    * - :literal:`redirect_forbidden`
      - The target answered with a redirect to another origin, or the
        request's :literal:`allow_redirects` option is invalid or permits
        more redirects than :literal:`redirects.max`; then nothing was
        sent.
    * - :literal:`invalid_target`
      - The URL is relative, also together with :literal:`base_uri`, or
        contains credentials, whitespace, an underscore in the host name or
        a non-canonical IPv4 notation such as :literal:`127.1`.
    * - :literal:`option_forbidden`
      - The request uses an unsupported option such as
        :literal:`stream`, :literal:`curl` or :literal:`debug`. The denial
        does not name it; compare the options of the call with
        :ref:`api-sdk-options`.

.. _developer-troubleshooting-all-requests-fail:

Every outbound request fails after the deployment
-------------------------------------------------

Run :literal:`http-guard:doctor` and read :literal:`reasonCode`.

*   :literal:`proxy_unsupported`: the process environment contains a
    proxy variable, listed by name under
    :literal:`proxy.processVariablesPresent`, or TYPO3's
    :literal:`HTTP.proxy` is set. HTTP Guard does not support proxies.
*   :literal:`transport_unsupported`: :literal:`ext-curl`, libcurl or the
    installed Guzzle version is outside the supported range; see
    :ref:`compatibility-runtime`. An unsupported TYPO3 version stops
    TYPO3 with this reason code when the extension is loaded, before any
    command runs.
*   :literal:`option_forbidden`, :literal:`redirect_forbidden`: a setting in
    TYPO3's :literal:`HTTP` makes every request fail. :literal:`message` names
    it; see :ref:`operations-http-settings`.

.. _developer-troubleshooting-configuration-invalid:

TYPO3 stops with configuration_invalid
--------------------------------------

The extension fails closed when its policy or its registration is not valid.
Web requests and commands then end with
:literal:`Outbound HTTP policy: configuration_invalid`. The message continues
with the cause; the TYPO3 log contains it. The five diagnostic commands still
run and print it, except when code sends a request before TYPO3 has booted.
These are the possible causes:

*   The policy in :literal:`EXTCONF.lf_http_guard` is invalid: an unknown
    key, a wrong type or a value outside its range. The message names the
    option; :ref:`configuration-recovery` describes how to restore the website.
*   The former key :literal:`nr_http_guard` holds options that the policy lacks
    or sets differently; see :ref:`rename-lufox-refusal`.
*   Another extension replaces
    :php:`TYPO3\CMS\Core\Http\RequestFactory` through
    :php:`$GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects']`. HTTP Guard does
    not overwrite a foreign mapping and does not run beside it.
*   :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']` contains an entry that
    is not callable, or an entry under one of the keys
    :literal:`lf/http-guard-boundary` and :literal:`lf/http-guard-terminal`. An
    entry that code adds after TYPO3 has booted, for example in
    :file:`ext_tables.php`, before the first or after the last guard entry makes
    every guarded request fail with this code; in the modes :literal:`observe`
    and :literal:`disabled` the HTTP client of the container then sends
    unchecked, which mode :literal:`observe` reports. When code replaces the
    whole array, requests fail in the same way, but more clients send unchecked;
    see :ref:`admin-pitfalls-coverage`.
*   In :literal:`enforce` mode, code sends a request with
    :php:`RequestFactory` or the HTTP client of the container before TYPO3 has
    booted, for example in :file:`ext_localconf.php`. Send it after the boot.
    Mode :literal:`observe` announces such a request as :literal:`would_deny`.
    If the code does not catch the refusal, no command starts, not even a
    diagnostic one, and the message does not name the extension. To find it, run
    :literal:`vendor/bin/typo3 cache:flush -v`: this command ends with the same
    message, but also prints the call stack with the file of the extension.
    Until the extension is corrected, mode :literal:`observe` lets TYPO3 start;
    this request then goes out without the guard.
*   Code creates a request factory of its own with
    :php:`GeneralUtility::makeInstance(RequestFactory::class, $clientFactory)`
    and passes a client factory class that the container does not use. In
    :literal:`enforce` mode such a factory refuses every request, because its
    clients can lack the handlers of the guard; see :ref:`api-core`.
*   A scheduler task runs :literal:`language:update` with a version up to 0.1.5;
    see :ref:`security-versions`.
*   The command was :literal:`typo3 setup` in a new project. Versions up to
    0.1.5 stop it while the extension is installed. By then the command has
    written :file:`config/system/settings.php` and created tables: remove the
    extension, empty the database, run :literal:`typo3 setup --force` and
    install the extension again.

.. _developer-troubleshooting-address-forbidden:

An internal host is denied with address_forbidden
-------------------------------------------------

Ordinary :php:`RequestFactory` calls and Public Fetch never reach
internal addresses. An endpoint profile alone does not change that. The
request must be sent with the client from
:php:`forEndpoint('<profile-id>')`; see
:ref:`developer-first-integration`. Addresses such as
:literal:`169.254.169.254` are denied for every client. If a third-party
extension sends the request, see :ref:`developer-howto-third-party`.

If the code already expects a bound client, check
:file:`Configuration/Services.yaml`: without the argument
:literal:`$erpClient` from the example, TYPO3 injects its ordinary client.
The container reports no error for this.

.. _developer-troubleshooting-endpoint-mismatch:

The bound client reports endpoint_mismatch
------------------------------------------

Compare the request with the profile field by field:

.. code-block:: bash
    :caption: The same URL with and without the profile

    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders --endpoint erp-orders
    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders

*   Scheme, host and port must equal :literal:`origin`. A missing port
    means 443 for HTTPS and 80 for HTTP.
*   The method must be listed in :literal:`methods` in the same letter
    case.
*   Every address the host resolves to must be inside
    :literal:`allowedCidrs`. A host with several A or AAAA records is
    denied when one of them is outside.

.. _developer-troubleshooting-grant-invalid:

The bound client reports grant_invalid
--------------------------------------

The message names the profile and which of these causes applies:

*   The profile ID does not exist. Check the spelling in
    :file:`Configuration/Services.yaml` and the policy.
*   The profile has passed its :literal:`expiresAt` timestamp.

A worker keeps the policy that it loaded until it is restarted. It keeps
applying removed profiles, and after a renewal it keeps reporting this
error for a profile that has expired in its policy. Restart PHP-FPM and
all long-running workers after every policy change.

In :literal:`enforce` mode the same code is reported when a request
passes one of the request options :literal:`lf_http_guard_context`,
:literal:`lf_http_guard_envelope`, :literal:`lf_http_guard_invocation`
or :literal:`lf_http_guard_grant`. These names are reserved for the
extension.

.. _developer-troubleshooting-redirect-forbidden:

A redirect ends with redirect_forbidden
---------------------------------------

Ordinary requests follow redirects only within the same scheme, host and port.
Request the final URL directly, or use Public Fetch for public documents. A
redirect from HTTPS to HTTP is denied for ordinary requests and Public Fetch.
A bound client follows no redirect and returns the 3xx response. See
:ref:`developer-howto-redirects`; for the news widgets and the Core update of
TYPO3 see :ref:`faq-typo3-news`. With Guzzle 7, versions up to 0.1.5 follow
redirects with status codes other than 301, 302, 303, 307 and 308 to another
origin without raising this code; see :ref:`security-versions`.

The same code is raised before the request is sent when its
:literal:`allow_redirects` option is invalid or permits more redirects
than :literal:`redirects.max`. :literal:`true` and an array without
:literal:`max`, such as :php:`['strict' => true]`, count as five
redirects. Omit the option or set :literal:`max` to at most the
configured :literal:`redirects.max`; see
:ref:`configuration-redirect-tls`. A value of the wrong type, such as
:php:`['max' => '3']`, ends with Guzzle 8 in Guzzle's own exception, without
a reason code; see :ref:`operations-reasons`.

.. _developer-troubleshooting-resolution-unverified:

Resolving a host name fails with resolution_unverified
------------------------------------------------------

The guard could not obtain a complete DNS answer.

*   The name exists only in :file:`/etc/hosts` or is completed by a
    search domain. Add it to :literal:`resolver.staticHosts`. An internal
    name also needs an endpoint profile and a bound client: with the static
    entry alone, the next denial is :literal:`address_forbidden`.
*   The PHP process cannot reach the name servers from
    :file:`/etc/resolv.conf` on port 53 with UDP and TCP.
*   :file:`/etc/resolv.conf` is missing, unreadable or larger than
    64 KiB, lists no or more than three name servers, names a server
    that is not a plain IP address, for example one with a zone ID, has
    a :literal:`nameserver` line with anything but exactly one address,
    or contains a directive other than :literal:`nameserver`,
    :literal:`search`, :literal:`domain`, :literal:`options` and
    :literal:`sortlist`.
*   The name does not exist or has neither an A nor an AAAA record.
*   The request or the HTTP settings of TYPO3 set :literal:`force_ip_resolve`,
    and the name has no address of that family.
*   The installed version is 0.1.5 or older, and the name belongs to a traffic
    manager or a content network, such as :literal:`graph.microsoft.com`. See
    :ref:`security-versions`.

.. _developer-troubleshooting-not-blocked:

Requests are not blocked at all
-------------------------------

*   The mode is :literal:`observe` or :literal:`disabled`.
    :literal:`http-guard:doctor` then reports
    :literal:`"protected":false` with exit code 2.
*   The request does not use a guarded path. Clients created with
    :php:`new \GuzzleHttp\Client()`, direct cURL calls and SDKs with
    their own HTTP stack are not covered; see :ref:`security-coverage`.

.. _developer-troubleshooting-no-events:

No decision events appear in the log
------------------------------------

*   Allowed decisions are logged only when
    :literal:`logging.allowedSampleRate` is greater than zero, and with
    the level :literal:`info`. TYPO3's default configuration writes
    warnings and above. See :ref:`admin-auditing-routing`.
*   Denials are written as warnings to TYPO3's log, by default
    :file:`var/log/typo3_<hash>.log` (in a classic installation
    :file:`typo3temp/var/log/typo3_<hash>.log`), with the component
    :literal:`Lufox.HttpGuard`.
*   A denial that is raised before the guard middleware, for example
    :literal:`grant_invalid` from :php:`forEndpoint()` with an unknown
    ID, produces no event; see :ref:`operations-events-missing`.

.. _developer-troubleshooting-slow-requests:

Requests are slow or hang
-------------------------

*   Each DNS query waits up to one second per name server. Unreachable
    name servers add up; see :ref:`security-dns`.
*   TYPO3's default :literal:`HTTP.timeout` is :literal:`0`, which means
    no limit. Set :literal:`timeout` and :literal:`connect_timeout`.

.. _developer-troubleshooting-report:

Reporting a problem
===================

Include the output of :literal:`http-guard:doctor`, the reason code and
the decision event in a report. These contain no URLs, credentials or
request bodies. Remove host names if :literal:`logging.hostMode` is
:literal:`plain`. Report suspected vulnerabilities privately as described
in the repository's :file:`SECURITY.md`.
