.. _developer-howto:

========================
How do I ...? Recipes
========================

Task-oriented recipes for developers who use HTTP Guard in a TYPO3
extension or site package. Every recipe uses only the three public
interfaces and, to check raw URLs, the method
:php:`TargetNormalizer::assertRawUri()` described in
:ref:`api-raw-uri`. The PHP and YAML examples were executed and the
outputs are quoted from those runs; :ref:`developer-guide` names the
versions.

.. _developer-howto-public:

How do I keep calling a public API?
===================================

Nothing has to change. Inject :php:`TYPO3\CMS\Core\Http\RequestFactory`
as before. The call is guarded automatically and may reach public
addresses only. Catch the policy exception before the Guzzle exception,
because a denial is not a :php:`GuzzleException`.

.. literalinclude:: _PublicApiClient.php
    :language: php
    :caption: Classes/Service/PublicApiClient.php

Set :literal:`timeout` and :literal:`connect_timeout` explicitly. TYPO3's
default :literal:`HTTP.timeout` is :literal:`0`, which means no limit, and
HTTP Guard does not add one.

.. _developer-howto-internal:

How do I call an internal system?
=================================

Use a client that is bound to an endpoint profile. The three parts are
shown in :ref:`developer-first-integration`: the profile in the project
configuration, the factory call in :file:`Configuration/Services.yaml`
and the service that receives a PSR-18 client.

The bound client checks every request against the profile:

.. list-table:: What the bound client of the profile erp-orders decides
    :header-rows: 1
    :widths: 60 40

    * - Request
      - Result
    * - :literal:`POST https://erp.internal.example:8443/orders`
      - Allowed, if all resolved addresses are in
        :literal:`allowedCidrs`.
    * - :literal:`DELETE https://erp.internal.example:8443/orders/1`
      - :literal:`endpoint_mismatch`, the method is not listed.
    * - :literal:`GET https://erp.internal.example:9443/orders`
      - :literal:`endpoint_mismatch`, another port is another origin.
    * - :literal:`GET https://www.example.org/`
      - :literal:`endpoint_mismatch`, the client is bound to one origin.

The path below the origin is not restricted. A response with status 404
or 500 is returned as a response object; PSR-18 clients do not throw for
HTTP error statuses. A 3xx response is returned as well, because the
bound client never follows redirects.

.. _developer-howto-several:

How do I use several internal systems?
======================================

Create one profile and one client service per origin. A client cannot be
bound to two profiles, and a profile cannot cover two origins.

.. code-block:: yaml
    :caption: Two bound clients in Configuration/Services.yaml

    services:
      vendor.site_package.erp_client:
        class: Psr\Http\Client\ClientInterface
        factory: ['@Netresearch\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
        arguments: ['erp-orders']

      vendor.site_package.search_client:
        class: Psr\Http\Client\ClientInterface
        factory: ['@Netresearch\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
        arguments: ['search-index']

:php:`forEndpoint()` throws a :php:`PolicyException` with the reason code
:literal:`grant_invalid` when no profile with this ID exists. With the
factory wiring above, this happens when the container creates the
service that uses the client, not at the first request.

.. _developer-howto-untrusted:

How do I fetch a URL that a user supplied?
==========================================

Use Public Fetch. It accepts no endpoint ID, sends no credentials and
denies every non-public address, even when a profile for the same host
exists. Check the unchanged string with the :php:`assertRawUri()` method
of a :php:`TargetNormalizer` object before a URI object is created.

.. literalinclude:: _RemoteDocumentFetcher.php
    :language: php
    :caption: Classes/Service/RemoteDocumentFetcher.php

.. list-table:: Results of the example for typical inputs
    :header-rows: 1
    :widths: 60 40

    * - Input
      - Reason code
    * - :literal:`http://169.254.169.254/latest/meta-data/`
      - :literal:`address_forbidden`
    * - :literal:`http://127.0.0.1/` or :literal:`http://10.0.0.5/`
      - :literal:`address_forbidden`
    * - :literal:`https://user:secret@www.example.org/`
      - :literal:`invalid_target`
    * - :literal:`https://www.example.org/page#section`
      - :literal:`invalid_target`
    * - :literal:`file:///etc/passwd` or :literal:`ftp://example.org/`
      - :literal:`scheme_forbidden`

Public Fetch may follow redirects to other public origins, including the
upgrade from HTTP to HTTPS. It never follows a redirect from HTTPS to
HTTP, and every hop passes the address checks again. A method other than
:literal:`GET` or :literal:`HEAD` is rejected with
:literal:`option_forbidden`.

.. _developer-howto-denial:

How do I handle a denied request?
=================================

Catch :php:`Netresearch\HttpGuard\OutboundPolicyExceptionInterface`. Its
method :php:`reasonCode()` returns one of the stable codes from
:ref:`operations-reasons`. The exception message has the form
:literal:`Outbound HTTP policy: <reason code>` and contains no URL.

*   Log the reason code, not the complete URL, when the URL may contain
    secrets in its path or query.
*   Show users a neutral message. The reason code is useful for
    administrators and should not be the only content of a user message.
*   Do not repeat the request through another HTTP client. A denial is a
    decision, not a transport failure.
*   Catch the policy exception before
    :php:`Psr\Http\Client\ClientExceptionInterface`: the policy exception
    implements that PSR-18 interface, so a broader catch block listed
    first would hide it.

.. _developer-howto-redirects:

How do I follow redirects?
==========================

.. list-table:: Redirect behavior by client
    :header-rows: 1
    :widths: 30 70

    * - Client
      - Redirects
    * - :php:`RequestFactory`
      - Followed within the same scheme, host and port, up to the
        configured limit. A redirect to another origin fails with
        :literal:`redirect_forbidden`. An :literal:`allow_redirects`
        option above :literal:`redirects.max` fails the same way before
        the request is sent; :literal:`true` and an array without
        :literal:`max` count as five. With Guzzle 7, versions up to 0.1.5
        judge only some status codes; see :ref:`security-redirects`.
    * - Bound PSR-18 client
      - Never followed. The 3xx response is returned; the application
        decides. A target on another origin needs its own profile and
        client.
    * - Public Fetch
      - Followed to public origins, never from HTTPS to HTTP.

When a public API redirects from :literal:`http://` to
:literal:`https://` or from a bare domain to :literal:`www.`, request the
final URL directly.

.. _developer-howto-credentials:

How do I send headers and credentials?
======================================

With a bound client, build the complete PSR-7 request: method, URL,
headers and body. Credentials belong in a header, for example
:literal:`Authorization`.

.. code-block:: php
    :caption: A request with a bearer token for a bound client

    $request = new \GuzzleHttp\Psr7\Request(
        'GET',
        'https://erp.internal.example:8443/orders/42',
        ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $accessToken],
    );
    $response = $erpClient->sendRequest($request);

Credentials in the URL (:literal:`https://user:secret@host/`) are
rejected with :literal:`invalid_target`. HTTP Guard does not store,
inject or rotate credentials.

Bound clients inherit the global TYPO3 settings from
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']`, for example
:literal:`timeout`, :literal:`connect_timeout`, :literal:`verify` and the
default headers including :literal:`User-Agent`. Public Fetch inherits
:literal:`timeout`, :literal:`connect_timeout` and :literal:`verify`, but
sends its own fixed :literal:`User-Agent` and no configured headers.
:php:`forEndpoint()` accepts no request
options. Options for a single endpoint, such as its own client
certificate, cannot be set through the public API of this version.

.. _developer-howto-local:

How do I reach a service on my development machine?
===================================================

A loopback address needs a profile with :literal:`allowLoopback`. Each
loopback entry must be a single address (/32 or /128):

.. code-block:: php
    :caption: Profile for a local service in a development context

    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']['endpoints']['local-mock'] = [
        'origin' => 'http://localhost:8025',
        'allowedCidrs' => ['127.0.0.1/32'],
        'methods' => ['GET', 'POST'],
        'allowLoopback' => true,
        'purpose' => 'Local mock of the notification service',
        'owner' => 'Development team',
    ];
    $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']['resolver']['staticHosts']['localhost'] = ['127.0.0.1'];

The guard resolves host names with DNS queries to the name servers from
:file:`/etc/resolv.conf`. It reads neither :file:`/etc/hosts` nor search
domains. A name that the operating system only knows from
:file:`/etc/hosts`, such as :literal:`localhost`, therefore needs a
:literal:`resolver.staticHosts` entry. Keep such profiles out of the
production configuration.

Development environments often export :literal:`HTTP_PROXY` or
:literal:`NO_PROXY`. These variables lead to :literal:`proxy_unsupported`
for every guarded request; remove them from the PHP process.

.. _developer-howto-check:

How do I check a URL without sending a request?
===============================================

On the command line, :literal:`http-guard:policy-check` evaluates a URL
as a :literal:`GET` request and sends no HTTP:

.. code-block:: bash
    :caption: Diagnostic evaluation of two URLs

    vendor/bin/typo3 http-guard:policy-check http://169.254.169.254/latest/meta-data/
    vendor/bin/typo3 http-guard:policy-check https://www.example.org --no-dns

In PHP, the :php:`assertRawUri()` method of a :php:`TargetNormalizer`
object validates the syntax of a URL string only. It does not resolve
the host and therefore cannot tell whether the destination is public.
There is no public PHP API that predicts the complete decision; send the
request and handle the exception.

.. _developer-howto-sdk:

How do I use a third-party SDK?
===============================

*   An SDK that accepts a PSR-18 client and talks to **one internal
    origin** can receive a bound client.
*   An SDK that creates its own Guzzle or cURL client is **not guarded**.
    Record it in the inventory of outbound paths and protect it with
    network controls; see :ref:`admin-setup-inventory`.
*   An SDK that sends requests through TYPO3's :php:`RequestFactory` is
    guarded like any other RequestFactory call.

.. _developer-howto-downloads:

How do I download large files?
==============================

The option :literal:`stream => true` is rejected with
:literal:`option_forbidden`, because the PHP stream handler is not a
controlled transport. Use the :literal:`sink` option of
:php:`RequestFactory` to write the response body to a file; see
:ref:`api-sdk-options`. HTTP Guard does not limit the size of a response.
