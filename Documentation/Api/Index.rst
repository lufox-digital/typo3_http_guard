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

.. literalinclude:: _Services.yaml
    :language: yaml
    :caption: Services for it in Configuration/Services.yaml of the sitepackage

:literal:`lazy` lets the container create the client only for its first request.
Keep this line: :php:`forEndpoint()` fails with :literal:`grant_invalid` if the
policy has no such profile and, in :literal:`enforce` mode, if the profile has
expired. Without :literal:`lazy`, that happens as soon as TYPO3 creates the
service. If a frontend middleware needs the service, for example, every page
then ends with HTTP 500, also the pages that send nothing to the ERP system.
With :literal:`lazy`, only the request fails, and the code that sends it can
catch the exception. Its message names the profile. A service that calls
:php:`forEndpoint()` itself should do so just before it sends, not in its
constructor.

.. warning::
    Do not leave out the entry below :literal:`arguments`. The general client of
    TYPO3 has the same type, so TYPO3 injects that one without a message. The
    guard then checks the requests against the public default policy: internal
    systems stay blocked, but the methods, the origin and the expiry date of the
    profile do not apply. In a test, send a request to another public origin. A
    bound client refuses it with :literal:`endpoint_mismatch`.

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

.. literalinclude:: _PublicDocument.php
    :language: php
    :caption: Validate the raw URL before constructing a PSR-7 object

No endpoint ID is accepted for a user-driven fetch. Private targets
remain blocked even when the project has an internal endpoint profile
with the same hostname.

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

    $response = $client->fetch(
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
=================

:php:`TargetNormalizer::assertRawUri(string $uri)` checks forbidden syntax
while the original string is still available. Reject backslashes, control
characters, bytes that are not valid UTF-8 and invalid raw forms before
constructing a URI object. A URI object can be created from every URL that
passes this check.

A fragment such as :literal:`#prices` is for the browser that shows the page.
No client sends it, so it is not part of the target. The guard removes it from
the URL of a RequestFactory call, from a PSR-7 request and from the
:literal:`Location` of a redirect, and judges and requests the rest.
:php:`assertRawUri()` refuses every :literal:`#`. For a link that may have an
anchor, call :php:`TargetNormalizer::withoutFragment(string $url)` first, check
its result and use only this result.

A PSR-7 URI object may already have encoded input. A later PSR-18 client
cannot reconstruct that information. The TYPO3 RequestFactory adapter
therefore checks raw strings before Guzzle. Custom PSR-18 applications
validate the original URL themselves, as shown in the Public Fetch example.
The same boundary applies to raw Vault resource URLs before constructing a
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

SDK options and streaming
=========================

Ordinary request bodies, headers and supported authentication remain
available in the controlled RequestFactory and SDK path.
:literal:`timeout` and :literal:`connect_timeout` accept finite,
non-negative numbers, including zero. :literal:`verify` accepts a
boolean or a readable CA bundle, subject to the TLS policy. Readable
client certificates and SSL keys enable mTLS. :literal:`sink` can
write to a file path, resource or PSR-7 stream without creating an
additional response copy inside the guard. Enforce mode refuses a URL in
place of a certificate, a key or a CA bundle, and an FTP URL in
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
The nested request uses the same resolver, decision reporter and log writer.

The guard only counts the decisions on requests that a log writer sends while it
writes a decision event of the guard, and on the requests that follow from their
answers, such as a redirect. Otherwise each event would cause the next one. Once
a minute it logs a refusal of such a request, so that the log shows when the
policy refuses the log system.

A request with which a log writer sends an entry of other code is an ordinary
one. The log holds each refusal of it, up to
:literal:`logging.denyRateLimitPerMinute`. When a refused log system uses up
this limit, further refusals of that minute are missing in the log. Check the
address of the log system with :literal:`http-guard:policy-check` first.

While the log writer waits for its request, promise callbacks of the application
can send further requests. Their refusals are logged. The guard recognizes whose
request a callback sends when the callback gets the response or the failure
itself. It cannot tell when the callback gets a value made from them, such as a
token or the list of :php:`Utils::settle()`. Then it only counts a permission,
and it logs a refusal once a minute for each server and reason.

A log writer that collects its records and sends them later, for example at the
end of the process, sends requests like any other code: the guard logs the
decisions on them. The same holds for a request that such a callback sends after
the writer has returned. Such a writer should send once and not until nothing is
left, because with :literal:`logging.allowedSampleRate` set to 1 each request
causes the next record.

A decision reporter of your own that sends a request for every event has to skip
the events whose property :php:`nested` is :php:`true`. A resolver of your own
that sends a request for every call has to skip the calls that its own request
causes. Otherwise the requests nest without end. The events of other requests
that are judged in the meantime reach the reporter after it has returned.

A promise callback may also wait for another pending transfer of the same
client, unless that transfer is being prepared or inside one of its
callbacks at that moment, as described below.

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

.. _api-refused-options:

Options that the guard refuses
------------------------------

An option that could change the route of a request, or that the guard does not
know, is refused in enforce mode before the request is sent. The reason code is
:literal:`option_forbidden` unless the table names another one.

..  list-table::
    :header-rows: 1
    :widths: 35 65

    * - Option
      - Refused value
    * - :literal:`proxy`
      - Every proxy, with :literal:`proxy_unsupported`. An empty string, an
        empty array and :php:`null` are accepted.
    * - :literal:`curl`, :literal:`curl_multi`, :literal:`stream_context`,
        :literal:`transport_sharing`
      - Every value, also an empty array. Digest and NTLM logins of Guzzle 7
        set :literal:`curl` themselves; the guard recognizes exactly these two
        settings.
    * - :literal:`stream`, :literal:`debug`, :literal:`idn_conversion`
      - Every value except :php:`false`
    * - :literal:`read_timeout`, :literal:`crypto_method`,
        :literal:`crypto_method_max`
      - Every value
    * - :literal:`allow_redirects`
      - More redirects than :literal:`redirects.max`, with
        :literal:`redirect_forbidden`
    * - :literal:`verify`
      - :php:`false` when :literal:`tls.requireVerification` is set
    * - :literal:`auth`
      - Everything except a list of user name, password and, optionally,
        :literal:`basic`, :literal:`digest` or :literal:`ntlm`
    * - :literal:`cert`, :literal:`ssl_key`
      - A file that PHP cannot read, and an array without a passphrase
    * - Options that the guard does not know
      - Every value

The type of a value counts: :literal:`http_errors` accepts :php:`false`, but not
:php:`0`. Guzzle 8 rejects such a value itself, with an
:php:`InvalidArgumentException`. Guzzle 7 converts a number that is given as
text, such as :php:`'5'` for :literal:`timeout`; Guzzle 8 rejects it. A response
sink file does not provide an alternative stream HTTP handler.

Guzzle 8 also rejects a :literal:`handler` request option. With Guzzle 7 this
option replaces the handlers of the client, and the request is sent without the
guard.

.. _api-concurrency:

Several requests at the same time
---------------------------------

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
different host names; :ref:`security` names the time that a lookup can take.

The option :literal:`delay` holds a request back for a number of milliseconds.
Guzzle's retry middleware sets it for every further attempt. The guard resolves
and judges the request after the delay, so a permission that has expired
meanwhile refuses it.

Cancellation and incremental streaming require an adapter that uses
the associated internal progress driver. The recorded nr-vault reference
adapter does this for its existing APIs. Returning an arbitrary Guzzle client
alone does not guarantee that lifecycle binding.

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
==========================

The extension does not read Vault secrets or automatically integrate
Vault. The historical reference patch targets its recorded nr-vault
source revision and requires deliberate integration in that project. It also
targets the HTTP Guard of that time: it calls
:php:`PolicyEngine::hostAllowed()`, which no longer exists. Resource and
OAuth token origins require their own bound clients and, where
needed, their own profiles. A private token origin does not inherit
a public resource permission, or vice versa.

Secret retrieval, auditing, masking, size limits and Vault's existing
cancellation and streaming semantics remain the adapter's responsibility.
The `reference migration and recorded evidence
<https://github.com/lufox-digital/typo3_http_guard/blob/3f929ae8794ca04ab3dd25627e94d601a2db23e0/integrations/nr-vault/EVIDENCE.md>`_
remain attached to that historical revision. This extension ships no Vault
overlay and does not deploy or freshly qualify nr-vault. Ordinary TYPO3
RequestFactory protection requires no Vault migration.
