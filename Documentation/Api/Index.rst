.. _api:

==========
Client API
==========

The public interfaces use the :php:`Netresearch\HttpGuard` namespace and
are provided through TYPO3 services. Applications should inject bound
PSR-18 clients or Public Fetch. The Guzzle client behind them is internal and
not a public API.

This page is the reference of the API for HTTP requests. For a guided start
with complete examples, see :ref:`developer-guide`; for task-oriented
recipes, see :ref:`developer-howto`. The clients for FTP, SSH and sockets are
described in :ref:`connections-usage`.

.. _api-core:

Ordinary Core requests
======================

The registered Core path uses the public default policy. Existing
supported Core middleware and context restrictions remain effective
in addition. An ordinary call can look like this:

.. code-block:: php
    :caption: Public retrieval with TYPO3 RequestFactory

    $response = $requestFactory->request(
        'https://www.example.org/document.json',
        'GET',
        ['timeout' => 10, 'http_errors' => false],
    );

:php:`$requestFactory` is an injected
:php:`TYPO3\CMS\Core\Http\RequestFactory`. For public content from
untrusted URLs, :ref:`api-public-fetch` provides a narrower API.
Configuring an endpoint profile does not grant internal access to
RequestFactory requests.

.. _api-endpoint:

Bound integration clients
=========================

.. php:class:: Netresearch\HttpGuard\EndpointClientFactoryInterface

    .. php:method:: forEndpoint(string $configuredEndpointId)
        :returntype: Psr\Http\Client\ClientInterface

        Creates a client bound to a configured endpoint profile.
        An unknown profile ID is rejected with :literal:`grant_invalid` in every
        mode, an expired profile in :literal:`enforce` mode only.

The profile ID belongs in trusted service code or dependency injection
configuration. It is not taken from the current user request. The
following example uses the profile from :ref:`configuration-example`:

.. code-block:: php
    :caption: Send a request with a bound client

    use GuzzleHttp\Psr7\Request;

    $client = $endpointClientFactory->forEndpoint('erp-orders');
    $response = $client->sendRequest(
        new Request('GET', 'https://erp.internal.example:8443/orders'),
    );

:ref:`developer-first-integration` shows a complete service. Its configuration
creates the client only at the first request, so that a missing profile does
not break pages that send nothing.

The client checks the origin, method and all resolved addresses on
every send. PSR-18 :php:`sendRequest()` does not follow redirects and
returns HTTP error responses such as 404 or 500 as response objects.
Network errors and policy denials remain exceptions. Never bypass a
policy error with an unprotected replacement client.

.. _api-public-fetch:

Public Fetch
============

.. php:class:: Netresearch\HttpGuard\PublicFetchClientInterface

    .. php:method:: fetch(Psr\Http\Message\UriInterface $uri, string $method = 'GET')
        :returntype: Psr\Http\Message\ResponseInterface

        Accepts only GET or HEAD and creates its own public request
        without inherited credentials or a body.

Public Fetch does not inherit authentication, cookies, client certificates,
SSL keys, custom headers, bodies or query defaults from another client.
Its fixed header list consists of :literal:`Accept`,
:literal:`Accept-Encoding` and :literal:`User-Agent`. The query of an
accepted target URI remains part of that URI and is not logged.
Permitted public redirects can reach another origin without forwarding
the secrets of an original integration request.

.. code-block:: php
    :caption: Validate the raw URL before constructing a PSR-7 object

    use GuzzleHttp\Psr7\Uri;
    use Netresearch\HttpGuard\TargetNormalizer;

    (new TargetNormalizer())->assertRawUri($rawUrl);
    $response = $publicFetchClient->fetch(new Uri($rawUrl));

:ref:`developer-howto-untrusted` shows a complete service with error handling
and a size check.

No endpoint ID is accepted for a user-driven fetch. Private targets
remain blocked even when the project has an internal endpoint profile
with the same host name.

.. _api-raw-uri:

Raw URLs and PSR-7
==================

The method :php:`assertRawUri(string $rawUri)` of
:php:`TargetNormalizer` checks forbidden syntax while the original
string is still available. It is an instance method; call it on a
:php:`TargetNormalizer` object. Reject fragments, including an empty
:literal:`#`, backslashes, control characters and invalid raw forms
before constructing a URI object.

A PSR-7 URI object may already have discarded an empty fragment marker
or encoded input. A later PSR-18 client cannot reconstruct that
information. The guarded :php:`RequestFactory` therefore checks raw
strings before Guzzle. Custom PSR-18 applications validate the original
URL themselves, as shown in the Public Fetch example. The same boundary
applies to raw Vault resource URLs before constructing a
RequestInterface object.

.. _api-errors:

Handling policy errors
======================

:php:`PolicyException` implements
:php:`OutboundPolicyExceptionInterface`. Its :php:`reasonCode()` method
returns a stable code from :ref:`operations-reasons`. Exception messages
contain no URLs, credentials or request bodies. Applications can use
the code for an understandable error message; do not include secrets
or complete requests in supplementary error logs.

.. _api-sdk-options:

Request options and streaming
=============================

The table applies to :php:`RequestFactory` and to every client that TYPO3's
:php:`GuzzleClientFactory` creates. Bound clients and Public Fetch accept no
request options.

.. list-table:: Request options in enforce mode
    :header-rows: 1
    :widths: 48 52

    * - Option
      - Result
    * - :literal:`headers`, :literal:`query`, :literal:`body`,
        :literal:`json`, :literal:`form_params`, :literal:`multipart`
      - Accepted. A :literal:`Host` header that differs from the URL ends
        with :literal:`authority_mismatch`.
    * - :literal:`auth`
      - Accepted: basic and :literal:`digest` authentication, with Guzzle 7
        also :literal:`ntlm`. Guzzle 8 ignores :literal:`ntlm`: the request is
        sent without credentials. The :literal:`curl` option that Guzzle names
        as a replacement is refused, so NTLM needs Guzzle 7.
    * - :literal:`timeout`, :literal:`connect_timeout`
      - Accepted: numbers from 0. The value 0 means no limit for
        :literal:`timeout`.
    * - :literal:`cookies`
      - Accepted: a cookie jar object.
    * - :literal:`http_errors`, :literal:`decode_content`,
        :literal:`expect`
      - Accepted.
    * - :literal:`allow_redirects`
      - Accepted: :php:`false`, :php:`true` or an array. More redirects than
        :literal:`redirects.max` permits end with
        :literal:`redirect_forbidden`; see
        :ref:`configuration-redirect-tls`.
    * - :literal:`verify`
      - Accepted: :php:`true` or a readable file with CA certificates;
        :php:`false` only while :literal:`tls.requireVerification` is off.
    * - :literal:`cert`, :literal:`ssl_key`
      - Accepted: readable files for a client certificate (mTLS). A file
        that cannot be read ends with :literal:`option_forbidden`.
    * - :literal:`sink`, :literal:`on_headers`, :literal:`on_stats`,
        :literal:`progress`
      - Accepted. An exception from a callback ends the transfer.
    * - :literal:`version`
      - Accepted: :literal:`1.0`, :literal:`1.1`, :literal:`2` and
        :literal:`2.0`; not HTTP/3.
    * - :literal:`force_ip_resolve`
      - Accepted: :literal:`v4` or :literal:`v6`. The option does not permit
        additional addresses.
    * - :literal:`stream`, :literal:`debug`, :literal:`idn_conversion` with
        :php:`true`; :literal:`delay` above 0; :literal:`curl`, also an empty
        array; :literal:`read_timeout`; :literal:`stream_context`;
        :literal:`crypto_method`
      - :literal:`option_forbidden`
    * - :literal:`proxy` with a value
      - :literal:`proxy_unsupported`
    * - :literal:`base_uri`, :literal:`synchronous`, :literal:`protocols`,
        :literal:`on_trailers`, :literal:`cert_type`, :literal:`ssl_key_type`,
        :literal:`multiplex`, :literal:`retries` and the PSR-17 factories of
        Guzzle 8, for example :literal:`response_factory`
      - Accepted; :literal:`protocols` only with :literal:`http` and
        :literal:`https`. :php:`RequestFactory` requires an absolute URL even
        with :literal:`base_uri`.
    * - Any other name, for example an option for a middleware of the
        project
      - :literal:`option_forbidden`

The denial does not name the option. Compare the options of the call with
this table. A value of the wrong type can end with Guzzle's own exception
instead; see :ref:`operations-reasons`.

:literal:`sink` can write to a file path, resource or PSR-7 stream without
creating an additional response copy inside the guard.

Do not wait synchronously for a transfer inside one of its own callbacks; see
:ref:`api-nested-requests`.

Unix sockets, transport sharing and raw cURL-multi options are refused as
well. Guzzle 8 rejects a :literal:`handler` request option itself. With
Guzzle 7 this option replaces the stack, and the request is sent without the
guard; see :ref:`security-coverage`. The option :literal:`sink` only determines
where the body is written; it does not enable Guzzle's stream handler.
Guzzle-internal Digest and NTLM control options, inspected at source level for
Guzzle 7, are distinguished from arbitrary raw cURL options.

Bound clients and Public Fetch return a response when it is complete.
Cancelling a transfer or reading a response while it arrives needs an adapter
that drives the internal transfer, as the reference patch for nr-vault does for
its own APIs; passing on a Guzzle client is not enough.

.. _api-vault:

Optional nr-vault migration
===========================

nr-vault is a separate TYPO3 extension that stores API keys, credentials and
other secrets. HTTP Guard does not read them and does not check the requests
of nr-vault automatically. The historical reference patch targets its recorded
nr-vault source revision and requires deliberate integration in that project.
Resource and OAuth token origins require their own bound clients and, where
needed, their own profiles. A private token origin does not inherit a public
resource permission, or vice versa.

Secret retrieval, auditing, masking, size limits and Vault's existing
cancellation and streaming semantics remain the adapter's responsibility.
The `reference migration and recorded evidence
<https://github.com/lufox-digital/typo3_http_guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/integrations/nr-vault/EVIDENCE.md>`_
remain attached to that historical revision. This extension ships no Vault
overlay and does not deploy or freshly qualify nr-vault. Ordinary TYPO3
RequestFactory protection requires no Vault migration.

.. toctree::
    :maxdepth: 1

    NestedRequests
