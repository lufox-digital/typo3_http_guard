.. _api:

=============
Using clients
=============

The public interfaces use the :php:`Netresearch\HttpGuard` namespace and
are provided through TYPO3 services. Applications should inject bound
PSR-18 clients or Public Fetch. The internal Guzzle client and its
progress and cancellation driver belong together; they do not provide
an additional public credential API.

This chapter is the reference of the client APIs. For a guided start
with complete examples, see :ref:`developer-guide`; for task-oriented
recipes, see :ref:`developer-howto`.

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
        Unknown, foreign or expired bindings are rejected.

The profile ID belongs in trusted service code or dependency injection
configuration. It is not taken from the current user request. The
following example uses the profile from :ref:`configuration-example`:

.. literalinclude:: _ErpClient.php
    :language: php
    :caption: Classes/Service/ErpClient.php in a sitepackage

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

.. literalinclude:: _PublicDocument.php
    :language: php
    :caption: Validate the raw URL before constructing a PSR-7 object

No endpoint ID is accepted for a user-driven fetch. Private targets
remain blocked even when the project has an internal endpoint profile
with the same hostname.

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
information. The TYPO3 RequestFactory adapter therefore checks raw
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
      - Accepted: basic, :literal:`digest` and :literal:`ntlm`
        authentication.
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
    * - Any other name, for example an option for a middleware of the
        project
      - :literal:`option_forbidden`

The denial does not name the option. Compare the options of the call with
this table. A value of the wrong type can end with Guzzle's own exception
instead; see :ref:`operations-reasons`.

:literal:`sink` can write to a file path, resource or PSR-7 stream without
creating an additional response copy inside the guard.

A callback, resolver, decision reporter or log writer may send another
guarded request through the same client. That nested request runs as its
own attempt. The transfer that triggered it is neither prepared nor sent
a second time, and it continues once the nested request has finished.
The nested request uses the same resolver, decision reporter and log writer.
One of these that sends a request for every call has to skip the calls that
its own request causes; otherwise the requests nest without end. A promise
callback may also wait for another pending transfer of the same client, unless
that transfer is being prepared or inside one of its callbacks at that moment,
as the next paragraph describes. Versions up to 0.1.5 can send the waiting
transfer twice; see :ref:`security-versions`.

A transfer cannot progress while it is being prepared, which includes its
resolver, decision reporter and log writer, or while one of its
:literal:`on_headers`, :literal:`on_trailers`, :literal:`progress` or
:literal:`on_stats` callbacks runs. A synchronous wait for that transfer
during such a frame can never be satisfied, whether it comes from the frame
itself or from code that runs inside it. A promise callback of another
transfer, for example, runs inside it when the decision reporter or log
writer of the awaited transfer sends a nested request; whether it does
depends on timing. The guard fails the wait with a :php:`LogicException`,
rejects the transfer and stops it like a cancellation instead of blocking
the PHP process. A transfer that fails this way while it is being prepared
is never sent. Versions up to 0.1.5 have no such check; see
:ref:`security-versions`.

Three cases are outside this check:

*   A second :php:`wait()` on a promise that is already being awaited: the
    promise library rejects that promise with a :php:`RejectionException`,
    which every wait for it then throws, the first one included. This does
    not stop the transfer: if the code that waited catches the exception and
    carries on, the request is still sent and its response is discarded. A
    caller that repeats the request after this failure may therefore send it
    twice. The guard itself always catches the exceptions of a decision
    reporter.
*   A wait from a method of a caller-supplied body or sink stream that the
    native handler calls while it runs, to stream the request body or to
    write the response: it is not detected and does not return. A request
    body that is read while the transfer is prepared, as Guzzle does with a
    body of known size below 1,000,000 bytes, is covered by the check.
*   With Guzzle 8, a wait from a caller-supplied PSR-17
    :literal:`response_factory` or from the response it creates: the native
    handler calls them as well while it runs; the wait is not detected and
    does not return.

Versions of :literal:`guzzlehttp/promises` before 2.6.2 and 3.1.2, which
Composer still allows, let the failure of a promise callback that cancels
or waits for its own promise escape from the promise queue; the library
fixed this in those versions. Such a failure ends the transfer that the
guard is driving or awaiting at that moment, which need not be the one
whose callback failed. The guard rejects that transfer and stops it, and a
synchronous wait for it throws the library's :php:`LogicException`.

Unix sockets, transport sharing and raw cURL-multi options are refused as
well. Guzzle 8 rejects a :literal:`handler` request option itself. With
Guzzle 7 this option replaces the stack, and the request is sent without the
guard; see :ref:`security-coverage`. A response sink file does not provide an
alternative stream HTTP handler. Guzzle-internal Digest and NTLM control
options, inspected at source level for Guzzle 7, are distinguished from
arbitrary raw cURL options.

Cancellation and incremental streaming require an adapter that uses
the associated internal progress driver. The recorded nr-vault reference
adapter does this for its existing APIs. Returning an arbitrary Guzzle client
alone does not guarantee that lifecycle binding.

.. _api-vault:

Optional nr-vault migration
===========================

The extension does not read Vault secrets or automatically integrate Vault.
The historical reference patch targets its recorded nr-vault source revision
and requires deliberate integration in that project. Resource and OAuth token
origins require their own bound clients and, where needed, their own profiles.
A private token origin does not inherit a public resource permission, or vice
versa.

Secret retrieval, auditing, masking, size limits and Vault's existing
cancellation and streaming semantics remain the adapter's responsibility.
The `reference migration and recorded evidence
<https://github.com/lufox-digital/typo3_http_guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/integrations/nr-vault/EVIDENCE.md>`_
remain attached to that historical revision. This extension ships no Vault
overlay and does not deploy or freshly qualify nr-vault. Ordinary TYPO3
RequestFactory protection requires no Vault migration.
