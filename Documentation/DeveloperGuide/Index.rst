.. _developer-guide:

===============
Developer guide
===============

This guide explains HTTP Guard to developers who write or maintain TYPO3
extensions and site packages that send outbound HTTP requests. It
describes the mental model in plain language, shows which API fits which
task and leads through a first integration. All examples of the guide were
last executed on 2026-12-26 with the code of commit :literal:`a2c7cf3`, on
TYPO3 13.4.42 with Guzzle 7.19.1 and on TYPO3 14.3.14 with Guzzle 8.8.1,
with equal results.

.. _developer-mental-model:

The mental model
================

HTTP Guard answers one question for the requests that TYPO3's HTTP client
sends: *may this code open a connection to this address?* It does not see
other requests; :ref:`security-coverage` lists them. The answer does not
depend on the URL text alone. It depends on the IP addresses the host name
really resolves to, because a harmless looking host name can point to
:literal:`127.0.0.1`, to an internal service or to a cloud metadata address.
This attack is called server-side request forgery (SSRF).

Three ideas are sufficient to work with the extension:

**One guarded path.**
    TYPO3 builds its HTTP clients from the handler list in
    :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']`. HTTP Guard adds
    one middleware in front of this list and one behind it. Middlewares of
    the project stay in between. The first one checks the request and each
    redirect; the last one resolves the host name, checks every address
    and sends the request with cURL bound to exactly these addresses.

**Three kinds of clients.**
    An ordinary :php:`RequestFactory` call may reach public internet
    addresses only. A *bound client* reaches only the one endpoint that
    an administrator approved in an endpoint profile; this endpoint may be
    internal. *Public Fetch* retrieves a public document from an untrusted URL
    without sending any credentials.

**Deny instead of fallback.**
    When the policy denies a request in :literal:`enforce` mode, the
    request fails with an exception that carries a stable reason code.
    HTTP Guard never retries through an unguarded transport, and
    application code should not either.

.. _developer-which-api:

Which API for which task
========================

.. list-table:: Choosing the client
    :header-rows: 1
    :widths: 34 33 33

    * - Task
      - Use
      - Remember
    * - Call a public API or download from a fixed public URL.
      - :php:`TYPO3\CMS\Core\Http\RequestFactory`, as before.
      - Redirects are followed within the same origin only. With Guzzle 7,
        versions up to 0.1.5 also follow redirects with status codes other
        than 301, 302, 303, 307 and 308 to another origin; see
        :ref:`security-versions`.
    * - Call an internal system such as an ERP, a search server or an
        internal microservice.
      - A PSR-18 client from
        :php:`EndpointClientFactoryInterface::forEndpoint()`.
      - Needs an endpoint profile. Never follows redirects; returns 4xx
        and 5xx responses instead of throwing.
    * - Fetch a URL that a user, an editor or an import supplied.
      - :php:`PublicFetchClientInterface::fetch()`.
      - GET and HEAD only; no credentials, cookies or custom headers;
        may follow redirects to other public origins.
    * - Transfer files over FTP or FTPS, or open an SSH, TCP or TLS
        connection.
      - A client from :php:`ConnectionClientFactoryInterface`.
      - Needs a connection profile; see :ref:`connections`. For SFTP and
        SSH the project adds an SSH library.
    * - Check a URL without sending a request.
      - The command :literal:`http-guard:policy-check`.
      - Diagnostic only; see :ref:`operations-cli-policy-check`.

The complete API reference is in :ref:`api`.

.. _developer-first-integration:

A first integration in four steps
=================================

The example connects a site package to an internal ERP system at
:literal:`https://erp.internal.example:8443`.

**Step 1: add the endpoint profile.** The profile belongs to the project
configuration and is usually reviewed by an administrator. It names the
origin, the permitted methods and the narrow network of the ERP system.
The full example is shown in :ref:`configuration-example`.

Set the time limits in the same file. A bound client takes them only from
TYPO3's global settings, and TYPO3's default for :literal:`timeout` is no
limit:

.. code-block:: php
    :caption: config/system/additional.php: limits for TYPO3's HTTP clients

    $GLOBALS['TYPO3_CONF_VARS']['HTTP']['timeout'] = 30;
    $GLOBALS['TYPO3_CONF_VARS']['HTTP']['connect_timeout'] = 5;

**Step 2: bind a client in the service configuration.** The profile ID is
written once in the dependency injection configuration. It is never taken
from a request.

.. literalinclude:: _Services.yaml
    :language: yaml
    :caption: Configuration/Services.yaml of the site package

.. warning::
    Do not leave out the last entry below :literal:`arguments`. The general
    client of TYPO3 has the same type, so TYPO3 injects that one without a
    message. The guard then checks the requests against the public default
    policy: internal systems stay blocked, but the methods, the origin and the
    expiry date of the profile do not apply. In a test, send a request to
    another public origin. A bound client refuses it with
    :literal:`endpoint_mismatch`.

**Step 3: use the client.** The service receives an ordinary PSR-18
client. It handles the two failure types separately: a denial by the
policy and a network error.

.. literalinclude:: _ErpOrderService.php
    :language: php
    :caption: Classes/Service/ErpOrderService.php

**Step 4: verify the decision.** After flushing the caches, the diagnostic
command evaluates the policy for the URL without contacting the ERP
system:

.. code-block:: bash
    :caption: Evaluate the bound endpoint without sending HTTP

    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders --endpoint erp-orders

.. code-block:: json
    :caption: Output for the profile from the configuration example

    {"mode":"enforce","decision":"allow","reasonCode":null,"profileId":"erp-orders","policyRevision":"3194bd8c64fdd4c2f5c55d1e60658ae876064f2b60f87bf83fee8b2a85804fde","httpSent":false,"diagnosticOnly":true}

The same URL without :literal:`--endpoint` is denied with
:literal:`address_forbidden`: the profile does not open the internal
address for ordinary requests. The value of :literal:`policyRevision`
depends on the policy.

.. _developer-existing-code:

What changes for existing code
==============================

Existing :php:`RequestFactory` calls to public destinations continue to
work without changes. In :literal:`enforce` mode the following
differences to an unguarded TYPO3 are visible to application code:

.. list-table:: Behavior of guarded RequestFactory calls
    :header-rows: 1
    :widths: 40 60

    * - Situation
      - Result
    * - The host resolves to a private, loopback, link-local, metadata or
        other non-public address.
      - :literal:`address_forbidden`
    * - The URL is relative, also together with :literal:`base_uri`,
        contains credentials (:literal:`user:pass@`), whitespace, control
        characters or a backslash, or is longer than 8192 bytes.
      - :literal:`invalid_target`
    * - The URL ends with a fragment such as :literal:`#prices`.
      - Accepted. The guard removes the fragment, because no client sends it.
    * - The host name contains an underscore or non-ASCII characters, or
        the IP address is written as a single decimal number, in octal or in
        hexadecimal form.
      - :literal:`invalid_target`. Write internationalized domain names
        in their :literal:`xn--` form.
    * - The scheme is not :literal:`http` or :literal:`https`.
      - :literal:`scheme_forbidden`
    * - A redirect points to another scheme, host or port. This includes
        the upgrade from HTTP to HTTPS and a redirect from
        :literal:`example.org` to :literal:`www.example.org`.
      - :literal:`redirect_forbidden`. Request the final URL directly or
        use Public Fetch for public documents.
    * - The request sets a :literal:`Host` header that differs from the
        URL.
      - :literal:`authority_mismatch`
    * - The request uses :literal:`proxy`, or a proxy variable is set in
        the process environment.
      - :literal:`proxy_unsupported`
    * - The request uses :literal:`stream`, :literal:`curl`,
        :literal:`debug` or an unknown option.
      - :literal:`option_forbidden`. :ref:`api-sdk-options` lists all
        options.

Four further points are easy to overlook:

*   :php:`PolicyException` extends Guzzle's :php:`TransferException` and
    implements the PSR-18 :php:`ClientExceptionInterface`. A
    :php:`catch (GuzzleException $e)` block therefore catches a denial as well,
    like a server that cannot be reached. To treat a denial differently, catch
    :php:`OutboundPolicyExceptionInterface` before it.
*   An allowed decision means that the policy permitted the attempt. The
    request can still fail with a connection, TLS or timeout error. A
    DNS failure is different in :literal:`enforce` mode: the guard
    resolves the name itself, so the failure arrives as a
    :php:`PolicyException` with :literal:`resolution_unverified`.
*   Only :ref:`Public Fetch <api-public-fetch-limits>` limits the size of an
    HTTP response and the total duration of a request. Set the options
    :literal:`timeout` and :literal:`connect_timeout` in a RequestFactory call.
    Bound clients accept no options; they use the global settings
    :literal:`HTTP.timeout` and :literal:`HTTP.connect_timeout`. Check the sizes
    of their responses in the application.
*   :php:`GeneralUtility::getUrl()` returns :php:`false` for a denial, as for a
    connection error or an error status. The reason is only in the log; to get
    it in the code, send the request with :php:`RequestFactory` and catch the
    exception.

    For a URL that comes from others, call :php:`RequestFactory` instead:
    :php:`getUrl()` passes a URL whose scheme is not in lower-case letters,
    such as :literal:`HTTP://`, or that is behind a stream wrapper, to
    :php:`file_get_contents()`, past the guard; see
    :ref:`admin-pitfalls-coverage`.

Guzzle clients that TYPO3's :php:`GuzzleClientFactory` creates use the same
handler list and are evaluated as well. Only the decorated :php:`RequestFactory`
also checks the unchanged URL string strictly. If other code replaces the
handler list after TYPO3 has booted, a client that is created afterwards with
:php:`GuzzleClientFactory` sends unchecked, while :php:`RequestFactory` and the
HTTP client of the container refuse their requests in :literal:`enforce` mode;
see :ref:`admin-pitfalls-coverage`. :php:`RequestFactory` therefore remains the
recommended entry point.

A client created with :php:`new \GuzzleHttp\Client()` and third-party
SDKs with their own HTTP stack are outside the guard. The same applies to
a request that passes its own :literal:`handler` request option with
Guzzle 7: the option replaces the whole handler list. Guzzle 8 rejects this
request option itself. See :ref:`security-coverage` for the complete list.
:ref:`developer-howto-migrate` shows how to bring an existing Guzzle client
under the guard.

.. _developer-next:

Continue reading
================

.. toctree::
    :maxdepth: 1

    HowTo
    /Api/Index
    Testing
    Troubleshooting

:ref:`developer-howto` contains recipes for typical tasks,
:ref:`developer-testing` shows how to test an integration and
:ref:`developer-troubleshooting` maps symptoms to causes. To work on
HTTP Guard itself, read :ref:`development`.
