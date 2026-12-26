.. _api:

=============
Using clients
=============

The public interfaces use the :php:`Netresearch\HttpGuard` namespace and
are provided through TYPO3 services. Applications should inject bound
PSR-18 clients or Public Fetch. The internal Guzzle client and its
progress and cancellation driver belong together; they do not provide
an additional public credential API.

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

.. literalinclude:: _PublicDocument.php
    :language: php
    :caption: Validate the raw URL before constructing a PSR-7 object

No endpoint ID is accepted for a user-driven fetch. Private targets
remain blocked even when the project has an internal endpoint profile
with the same hostname.

.. _api-raw-uri:

Raw URLs and PSR-7
=================

:php:`TargetNormalizer::assertRawUri(string $uri)` checks forbidden syntax
while the original string is still available. Reject fragments,
including an empty :literal:`#`, backslashes, control characters and
invalid raw forms before constructing a URI object.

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

SDK options and streaming
=========================

Ordinary request bodies, headers and supported authentication remain
available in the controlled RequestFactory and SDK path.
:literal:`timeout` and :literal:`connect_timeout` accept finite,
non-negative numbers, including zero. :literal:`verify` accepts a
boolean or a readable CA bundle, subject to the TLS policy. Readable
client certificates and SSL keys enable mTLS. :literal:`sink` can
write to a file path, resource or PSR-7 stream without creating an
additional response copy inside the guard. Enforce mode refuses a URL other
than :literal:`file://` in place of a certificate, a key or a CA bundle, and
an FTP URL in
:literal:`sink`: to look at such a file, PHP would connect to that server.

Supported callbacks such as :literal:`on_headers`, :literal:`on_stats`
and :literal:`progress` remain available; exceptions terminate the
associated transfer. HTTP 1.0, 1.1 and 2 are qualified; HTTP/3 is not.
The IP-family option :literal:`force_ip_resolve` accepts :literal:`v4` or
:literal:`v6`. It selects among the approved addresses and does not expand
address permissions: every address of the answer is still checked. Without
an approved address of the chosen family, enforce mode refuses the request
with :literal:`resolution_unverified`; observe mode reports this reason as
:literal:`unverifiable` and sends the request.

A callback, resolver, decision reporter or log writer may send another
guarded request through the same client. That nested request runs as its
own attempt. The transfer that triggered it is neither prepared nor sent
a second time, and it continues once the nested request has finished.
The nested request uses the same resolver and decision reporter. One of these
that sends a request for every call has to skip the calls that its own request
causes; otherwise the requests nest without end.
A promise callback may also wait for another pending transfer of the same
client, unless that transfer is being prepared or inside one of its
callbacks at that moment, as described below.

A log writer of TYPO3 that sends each entry with such a client is called once
more, for the decision about its own request, but not for the decision about the
request with which it sends this second entry, whether or not it waits for the
answers. A request that it sends later, such as from a promise callback or at
the end of the web request, counts as one of the application, so each logged
decision about it causes the next entry. For such a writer, the policy has to
permit the log server, an internal one with an endpoint profile, and
:literal:`logging.allowedSampleRate` has to stay 0.

While a log writer sends an entry with any Guzzle client, waiting promise
callbacks of the application can run. When such a callback starts a request to
the same server and port as the one in the entry, and the policy refuses it for
the same reason, the log misses this refusal, also when the guard decides only
after the writer has returned. A single request is enough, and a pool that sends
many requests to one server is the common case. No log writer gets the missing
entry, a file writer beside it included. The request is refused and counted as
usual.

A log writer that sends the log entries to a server in the internal network
needs the client that is bound to an endpoint profile, see
:ref:`api-endpoint`. This client exists only after TYPO3 has booted, in every
mode: ask for it when an entry is written, not in the constructor of the writer.
An entry can also come earlier, for example for a PHP warning in an
:file:`ext_localconf.php`; :php:`forEndpoint()` then throws. TYPO3 passes every
exception of a writer on to the code that writes the log entry, and while TYPO3
boots, an uncaught one stops it. Therefore catch the exceptions of both calls:

.. literalinclude:: _LogServerWriter.php
    :language: php
    :caption: Classes/Log/LogServerWriter.php in a sitepackage

Such a writer suits few entries. Each entry waits for the answer of the log
server, several entries of one page add up, and the PHP processes that wait are
missing for all other visitors. For more entries, write a file and let a log
shipper send it.

The client takes its time limits only from the HTTP settings of TYPO3, and the
default of :literal:`HTTP.timeout` is no limit. A log server that accepts the
connection but does not answer can then stop the whole website. Set
:literal:`HTTP.timeout` and :literal:`HTTP.connect_timeout` to one or two
seconds. These values apply to every HTTP client of TYPO3 that sets none of its
own.

Configure a file writer of TYPO3 beside it: it keeps the entries that the guard
writes but that do not reach the log server. It does not name the cause when the
profile is missing or, in enforce mode, has expired: :php:`forEndpoint()`
refuses it before there is a request, so there is no decision to log. When the
log server gets nothing, check the profile:

.. code-block:: bash
    :caption: In a classic installation, replace the path of the command

    vendor/bin/typo3 http-guard:policy-check \
        https://logs.internal.example/entries --endpoint log-server

:literal:`grant_invalid` means that the profile is missing or has expired. The
command checks a GET request, so it answers :literal:`endpoint_mismatch` for a
profile that permits only :literal:`POST`. This confirms that the profile
exists and has not expired. A wrong scheme, host or port in the profile gives
the same answer, and the command resolves no address then. Compare the three and
:literal:`allowedCidrs` with the log server, and test the writer with a real log
entry.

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
is never sent. Three cases are outside this check. A second :php:`wait()` on
a promise that is already being awaited makes the promise library reject
that promise with a :php:`RejectionException`, which every wait for it then
throws, the first one included. This does not stop the transfer: if the code
that waited catches the exception and carries on, the request is still sent
and its response is discarded. The guard itself always catches the
exceptions of a decision reporter. A caller that repeats the request after
this failure may therefore send it twice. A wait from a method of a caller-supplied
body or sink stream that the native handler calls while it runs, to stream
the request body or to write the response, is not detected and does not
return; a request body that is read while the transfer is prepared, as
Guzzle does with a body of known size below 1,000,000 bytes, is covered by
the check. On Guzzle 8 the same applies to a wait from a caller-supplied
PSR-17 :literal:`response_factory` and from the response it creates, because
the native handler calls them while it runs.

Versions of :literal:`guzzlehttp/promises` before 2.6.2 and 3.1.2, which
Composer still allows, let the failure of a promise callback that cancels
or waits for its own promise escape from the promise queue; the library
fixed this in those versions. Such a failure ends the transfer that the
guard is driving or awaiting at that moment, which need not be the one
whose callback failed. The guard rejects that transfer and stops it, and a
synchronous wait for it throws the library's :php:`LogicException`.

Raw :literal:`curl` or cURL-multi options, :literal:`stream_context`,
Unix sockets, proxy routes, custom handlers, transport sharing,
delayed transport sends, debug dumps, unknown options and
:literal:`stream=true` are rejected in the protected path. A response
sink file does not provide an alternative stream HTTP handler.
Guzzle-internal Digest and NTLM control options, inspected at source
level for Guzzle 7, are distinguished from arbitrary raw cURL options.

Cancellation and incremental streaming require an adapter that uses
the associated internal progress driver. The recorded nr-vault reference
adapter does this for its existing APIs. Returning an arbitrary Guzzle client
alone does not guarantee that lifecycle binding.

.. _api-vault:

Optional nr-vault migration
==========================

The extension does not read Vault secrets or automatically integrate
Vault. The historical reference patch targets its recorded nr-vault
source revision and requires deliberate integration in that project. Resource and
OAuth token origins require their own bound clients and, where
needed, their own profiles. A private token origin does not inherit
a public resource permission, or vice versa.

Secret retrieval, auditing, masking, size limits and Vault's existing
cancellation and streaming semantics remain the adapter's responsibility.
The `reference migration and recorded evidence
<https://github.com/lufox-digital/t3x-lf-http-guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/integrations/nr-vault/EVIDENCE.md>`_
remain attached to that historical revision. This extension ships no Vault
overlay and does not deploy or freshly qualify nr-vault. Ordinary TYPO3
RequestFactory protection requires no Vault migration.
