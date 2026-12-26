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

.. contents:: On this page
    :local:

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

Some code creates the factory itself and passes the one argument of the Core's
class:

.. code-block:: php
    :caption: A factory that is not a service of the container

    GeneralUtility::makeInstance(RequestFactory::class, $guzzleClientFactory);

It gets a guarded factory as well, which sends with the client factory it was
given. If that client factory is a class of its own, and not the one that the
container uses, enforce mode refuses every request with
:literal:`configuration_invalid`, because such a class can leave out the
handlers of the guard. Observe mode reports :literal:`would_deny` and sends the
request.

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

    .. php:method:: fetch(Psr\Http\Message\UriInterface $uri, string $method = 'GET', Netresearch\HttpGuard\PublicFetchLimits $limits = new PublicFetchLimits())
        :returntype: Psr\Http\Message\ResponseInterface

        Accepts only GET or HEAD and creates its own public request
        without inherited credentials or a body.

Public Fetch does not inherit authentication, cookies, client certificates, SSL
keys, custom headers, bodies or query defaults from another client. In observe
and disabled mode, the native options in
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['curl']` apply to it all the same, as
to every request of TYPO3, including a login that is set there. Enforce mode
refuses a request with such options. Its fixed header list consists of
:literal:`Accept`, :literal:`Accept-Encoding` and :literal:`User-Agent`. The
query of an accepted target URI remains part of that URI and is not logged.
Permitted public redirects can reach another origin without forwarding the
secrets of an original integration request.

.. code-block:: php
    :caption: Validate the raw URL before constructing a PSR-7 object

    use GuzzleHttp\Psr7\Uri;
    use Netresearch\HttpGuard\TargetNormalizer;

    $url = TargetNormalizer::withoutFragment($rawUrl);
    (new TargetNormalizer())->assertRawUri($url);
    $response = $publicFetchClient->fetch(new Uri($url));

:ref:`developer-howto-untrusted` shows a complete service with error handling
and limits of its own.

No endpoint ID is accepted for a user-driven fetch. Private targets
remain blocked even when the project has an internal endpoint profile
with the same host name.

.. _api-public-fetch-limits:

Limits for size and time
------------------------

The server behind the URL decides how much it sends and how long that takes. A
small compressed answer can become very large, and an answer can go on without
end. Every fetch therefore has limits, in every mode of the guard:

.. list-table:: Arguments of :php:`PublicFetchLimits`
    :header-rows: 1

    * - Argument
      - Default
      - What it limits
    * - :php:`maxBytes`
      - 10485760 (10 MiB)
      - The body, counted after it was decompressed
    * - :php:`seconds`
      - 30
      - The whole fetch with its name lookups, redirects and repeated requests
    * - :php:`connectSeconds`
      - 10
      - Establishing one connection

A shorter :literal:`timeout` or :literal:`connect_timeout` in the HTTP settings
of TYPO3 stays in force. The transfer stops at the limit, and nothing above it
is stored. Only a name lookup is not interrupted: if the time ends during a
lookup, the fetch ends after it. :ref:`security-dns` states how long a lookup of
the guard can take. In :literal:`observe` and :literal:`disabled` mode, libcurl
also looks up the name itself, with the resolver of the system.

An answer that is compressed more than once is refused. Unpacking a few
kilobytes of it can take minutes, and nothing can interrupt libcurl meanwhile.
In :literal:`enforce` mode, the guard checks each header line for this. In the
other modes it only has the response that Guzzle creates from them. Guzzle
before 7.17.4 and 8.6.4 can lose lines on the way, so a server can hide there
how often its answer is compressed: use a newer version of Guzzle. These modes
also refuse an answer that is compressed once when the server itself sends the
header :literal:`X-Encoded-Content-Encoding`, with which Guzzle names a
compression that it has removed.

The header lines of an answer have limits of their own, which include the lines
after the body and those of interim answers. In :literal:`enforce` mode, they
are 256 KiB and 2000 lines. In the other modes Guzzle sends the request, and
only libcurl sets limits: 300 KiB before the body from version 8.3.0 on, and
5000 lines from version 8.14.0 on. With an older libcurl, many thousand short
lines keep Guzzle 8 busy for longer than the time allows.

The limits depend on the options :literal:`sink` and :literal:`on_headers` of
Guzzle. A handler of your own must not replace them.

Pass other limits with the call:

.. code-block:: php
    :caption: Tighter limits for a link preview

    use Netresearch\HttpGuard\PublicFetchLimits;

    $response = $publicFetchClient->fetch(
        new Uri($url),
        limits: new PublicFetchLimits(maxBytes: 2_097_152, seconds: 5),
    );

.. _api-public-fetch-errors:

Exceptions of a fetch
---------------------

An error status such as 404 is a response. Every other failure is an exception
that implements :php:`Psr\Http\Client\ClientExceptionInterface`:

*   :php:`OutboundPolicyExceptionInterface`: the policy refuses the URL, one of
    its addresses, a redirect or the method. In :literal:`enforce` mode, it also
    refuses a redirect to an invalid URL and a host name that the guard cannot
    resolve. The reason code of the latter is :literal:`resolution_unverified`.
    A typing error in the host name causes it, but also a DNS server that fails
    for a moment, so a later attempt can succeed.
*   :php:`PublicFetchLimitException`: the answer is too large or compressed more
    than once, or the fetch takes too long.
*   An exception of Guzzle: the server breaks off its answer or redirects too
    often, or it cannot be reached, or not within :php:`connectSeconds`. The
    same applies when the answer cannot be stored, for example because the disk
    is full, and in :literal:`observe` and :literal:`disabled` mode to a
    redirect to an invalid URL and to a host name without an address. Without a
    connection, the exception also implements
    :php:`Psr\Http\Client\NetworkExceptionInterface`. Its message can contain
    the URL, so do not show it to visitors.

Catch the first one before :php:`ClientExceptionInterface`, because it
implements that interface as well.

.. _api-raw-uri:

Raw URLs and PSR-7
==================

The method :php:`assertRawUri(string $rawUri)` of
:php:`TargetNormalizer` checks forbidden syntax while the original
string is still available. It is an instance method; call it on a
:php:`TargetNormalizer` object. Reject backslashes, control characters, bytes
that are not valid UTF-8 and invalid raw forms before constructing a URI
object. A URI object can be created from every URL that passes this check.

A fragment such as :literal:`#prices` is for the browser that shows the page.
No client sends it, so it is not part of the target. The guard removes it from
the URL of a :php:`RequestFactory` call, from a PSR-7 request and from the
:literal:`Location` of a redirect, and judges and requests the rest.
:php:`assertRawUri()` refuses every :literal:`#`. For a link that may have an
anchor, call the static method
:php:`TargetNormalizer::withoutFragment(string $url)` first, check its result
and use only this result.

A PSR-7 URI object may already have encoded input. A later PSR-18 client
cannot reconstruct that information. The guarded :php:`RequestFactory`
therefore checks raw
strings before Guzzle. Custom PSR-18 applications validate the original
URL themselves, as shown in the Public Fetch example. The same boundary
applies to raw Vault resource URLs before constructing a
RequestInterface object.

.. _api-errors:

Handling policy errors
======================

:php:`PolicyException` implements
:php:`OutboundPolicyExceptionInterface`. Its :php:`reasonCode()` method
returns a stable code from :ref:`operations-reasons`. The class has a constant
for each code, for example :php:`PolicyException::ADDRESS_FORBIDDEN`. After the
code, the message can explain the cause, for example which option of the policy
is wrong. The wording can change; evaluate the code. Exception messages
contain no URLs, credentials or request bodies. Applications can use
the code for an understandable error message; do not include secrets
or complete requests in supplementary error logs.

In most cases, a refusal comes before anything was sent. The server may have
processed the request when its answer was a redirect that the policy does not
permit, or when the last check found another address behind the connection than
the approved ones. Do not repeat a request that must not arrive twice.

The exception extends :php:`GuzzleHttp\Exception\TransferException`. Code that
is prepared for an unreachable server and catches this class or
:php:`GuzzleException` therefore handles a refusal in the same way:
:php:`GeneralUtility::getUrl()` returns :php:`false`, and the page error
handler of the Core answers with its own message and status 404 when the
configured error page is refused. To tell a refusal from other failures, catch
:php:`OutboundPolicyExceptionInterface` before the exceptions of Guzzle. The
guard judges only those URLs of :php:`getUrl()` whose scheme is written in lower
case; see :ref:`security-coverage`.

A refusal is no :php:`ConnectException`, because retry middleware commonly
repeats that one, and no :php:`RequestException`. Code that catches only these
two does not catch it. A middleware that repeats after every
:php:`GuzzleException` has to leave out
:php:`OutboundPolicyExceptionInterface`: repeating a refused request changes
nothing. :php:`getRequest()` returns an empty request and
:php:`getHandlerContext()` an empty array, so that a log of the exception holds
no address, headers or body.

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
      - Accepted: a list of user name, password and, optionally,
        :literal:`basic` or :literal:`digest`, with Guzzle 7 also
        :literal:`ntlm`. Guzzle 8 ignores :literal:`ntlm`: the request is sent
        without credentials. The :literal:`curl` option that Guzzle names as a
        replacement is refused, so NTLM needs Guzzle 7.
    * - :literal:`timeout`, :literal:`connect_timeout`
      - Accepted: numbers from 0. The value 0 means no limit for
        :literal:`timeout`.
    * - :literal:`delay`
      - Accepted: a number of milliseconds; see :ref:`api-concurrency`.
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
      - Accepted: :php:`true` or a readable local file with CA certificates;
        :php:`false` only while :literal:`tls.requireVerification` is off.
    * - :literal:`cert`, :literal:`ssl_key`
      - Accepted: readable local files for a client certificate (mTLS), also as
        an array with a passphrase. A file that cannot be read, or an array
        without a passphrase, ends with :literal:`option_forbidden`.
    * - :literal:`sink`, :literal:`on_headers`, :literal:`on_stats`,
        :literal:`progress`
      - Accepted. An exception from a callback ends the transfer.
    * - :literal:`version`
      - Accepted: :literal:`1.0`, :literal:`1.1`, :literal:`2` and
        :literal:`2.0`; not HTTP/3.
    * - :literal:`force_ip_resolve`
      - Accepted: :literal:`v4` or :literal:`v6`. The option selects among the
        approved addresses: every address of the answer is still checked.
        Without an approved address of the chosen family, :literal:`enforce`
        mode refuses the request with :literal:`resolution_unverified`;
        :literal:`observe` mode reports it as :literal:`unverifiable` and sends
        it.
    * - :literal:`stream`, :literal:`debug`, :literal:`idn_conversion` with
        any value except :php:`false`
      - :literal:`option_forbidden`
    * - :literal:`curl`, :literal:`curl_multi`, :literal:`stream_context`,
        :literal:`transport_sharing`, also as an empty array;
        :literal:`read_timeout`, :literal:`crypto_method`,
        :literal:`crypto_method_max`
      - :literal:`option_forbidden`. Digest and NTLM logins of Guzzle 7 set
        :literal:`curl` themselves; the guard recognizes exactly these two
        settings.
    * - :literal:`proxy` with a value
      - :literal:`proxy_unsupported`. An empty string, an empty array and
        :php:`null` are accepted.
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

The denial does not name the option. Compare the options of the call with this
table. The type of a value counts: :literal:`http_errors` accepts
:php:`false`, but not :php:`0`. Guzzle 8 rejects a value of the wrong type
itself, with an :php:`InvalidArgumentException`. Guzzle 7 converts a number
that is given as text, such as :php:`'5'` for :literal:`timeout`; Guzzle 8
rejects it. See also :ref:`operations-reasons`.

:literal:`sink` can write to a file path, resource or PSR-7 stream without
creating an additional response copy inside the guard.

Enforce mode refuses a URL in :literal:`verify`, :literal:`cert` or
:literal:`ssl_key` and an FTP URL in :literal:`sink` with
:literal:`option_forbidden`: to look at such a file, PHP would connect to that
server.

Do not wait synchronously for a transfer inside one of its own callbacks; see
:ref:`api-nested-requests`.

Guzzle 8 rejects a :literal:`handler` request option itself. With Guzzle 7
this option replaces the stack, and the request is sent without the guard; see
:ref:`security-coverage`. The option :literal:`sink` only determines where the
body is written; it does not enable Guzzle's stream handler.

Bound clients and Public Fetch return a response when it is complete.
Cancelling a transfer or reading a response while it arrives needs an adapter
that drives the internal transfer, as the reference patch for nr-vault does for
its own APIs; passing on a Guzzle client is not enough.

.. _api-concurrency:

Several requests at the same time
=================================

The requests of one client progress together, as with Guzzle. This holds for
:php:`requestAsync()`, :php:`GuzzleHttp\Pool` and
:php:`GuzzleHttp\Promise\Utils::settle()`: a wait for one promise also drives
the other requests of the same client. Each client drives only its own
requests, also when TYPO3 creates several clients. A request whose promise was
dropped, for example because an exception left the method before
:php:`wait()`, is therefore not sent by other code.

A lookup blocks the PHP process. The guard resolves the names of all waiting
requests before it sends the first of them. When a pool adds a request later,
its lookup still counts against the :literal:`timeout` of the requests that are
running then. Choose a longer :literal:`timeout` for a pool with many
different host names; :ref:`security-dns` names the time that a lookup can take.

The option :literal:`delay` holds a request back for a number of milliseconds.
Guzzle's retry middleware sets it for every further attempt. The guard resolves
and judges the request after the delay, so a permission that has expired
meanwhile refuses it.

.. _api-stability:

What stays stable
=================

The public API consists of these types. The code marks them with
:php:`@api`:

*   :php:`Netresearch\HttpGuard\EndpointClientFactoryInterface`
*   :php:`Netresearch\HttpGuard\PublicFetchClientInterface`,
    :php:`Netresearch\HttpGuard\PublicFetchLimits` and
    :php:`Netresearch\HttpGuard\PublicFetchLimitException`
*   For :ref:`connections that are not HTTP <connections-usage>`:
    :php:`Netresearch\HttpGuard\ConnectionClientFactoryInterface`,
    :php:`Netresearch\HttpGuard\FileTransferClientInterface`,
    :php:`Netresearch\HttpGuard\TransferCredentials`,
    :php:`Netresearch\HttpGuard\GuardedSocket` and
    :php:`Netresearch\HttpGuard\OutboundConnectionException`
*   :php:`Netresearch\HttpGuard\OutboundPolicyExceptionInterface` and
    :php:`Netresearch\HttpGuard\PolicyException`
*   :php:`Netresearch\HttpGuard\TargetNormalizer`, but only its methods
    :php:`assertRawUri()` and :php:`withoutFragment()`

A change of these types that can break an extension is marked in the changelog
as breaking. Everything else is marked with :php:`@internal`, also the other
classes in the same namespace. It can change or disappear with every version: do
not create, extend or inject it.

.. _api-vault:

Optional nr-vault migration
===========================

nr-vault is a separate TYPO3 extension that stores API keys, credentials and
other secrets. HTTP Guard does not read them and does not check the requests
of nr-vault automatically. The historical reference patch targets its recorded
nr-vault source revision and requires deliberate integration in that project.
It also targets the HTTP Guard of that time: it calls
:php:`PolicyEngine::hostAllowed()`, which no longer exists. Resource and OAuth
token origins require their own bound clients and, where needed, their own
profiles. A private token origin does not inherit a public resource permission,
or vice versa.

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
