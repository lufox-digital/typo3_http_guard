.. _security:

================================
SSRF protection model and limits
================================

This page tells security officers, architects and administrators what HTTP
Guard protects TYPO3's HTTP client against, what it does not cover and how to
audit an installation. The details for reviewers at the end describe how name
resolution, address rules, redirects, TLS and proxies are handled. The
:ref:`glossary` explains the terms.

.. contents:: On this page
    :local:

.. _security-protection:

What HTTP Guard protects against
================================

In server-side request forgery (SSRF), an attacker makes the server send a
request to a target of the attacker's choice, for example through a URL in a
form or an import. HTTP Guard acts on the guarded paths as follows:

.. list-table:: Attacks and mistakes in enforce mode
    :header-rows: 1
    :widths: 44 34 22

    * - Attack or mistake
      - Result
      - Reason code
    * - A URL points to an internal host, to :literal:`127.0.0.1` or to a
        cloud metadata address.
      - Denied before a connection is opened.
      - :literal:`address_forbidden`
    * - A public host name resolves to an internal address, or to a public
        and an internal one.
      - Denied before a connection is opened.
      - :literal:`address_forbidden`
    * - The host name gets another address between the check and the
        connection (DNS rebinding).
      - The connection goes to the checked addresses only.
      - None
    * - The target answers with a redirect to another origin.
      - The redirect is not followed. Public Fetch follows it to another
        public origin and denies an internal one.
      - :literal:`redirect_forbidden`; Public Fetch:
        :literal:`address_forbidden`
    * - The URL uses :literal:`file://`, :literal:`ftp://` or another scheme.
      - Denied.
      - :literal:`scheme_forbidden`
    * - The URL contains credentials, a backslash or an unusual spelling of an
        IPv4 address such as :literal:`127.1`.
      - Denied.
      - :literal:`invalid_target`

An endpoint profile opens one internal origin for the client that is bound to
it; for every other request that origin stays closed. Versions up to 0.1.5
judge fewer redirects; see :ref:`security-versions`. For FTP, FTPS, SSH, SFTP,
TCP and TLS connections HTTP Guard provides clients of their own; each is bound
to a :ref:`connection profile <connections>`.

.. _http-guard-scope:
.. _security-coverage:

What HTTP Guard does not cover
==============================

After activation, HTTP Guard checks the requests of :php:`RequestFactory` and of
every other client that TYPO3's HTTP client factory creates, and the requests of
bound clients and Public Fetch. One of these clients is the one that TYPO3
offers in its service container as :php:`Psr\Http\Client\ClientInterface` and
:php:`GuzzleHttp\ClientInterface`. All services of a PHP process share it. It
keeps the handlers that are registered when it is created, but looks up those of
the guard with each request. HTTP Guard also checks the connections that code
obtains from the connection factory for a connection profile. Restrictions of
TYPO3 itself apply in addition. An entry in :literal:`HTTP.allowed_hosts`,
including a flat host list for nr-vault, gives no access to internal addresses.

If one of the two guard middlewares is missing in :literal:`HTTP.handler` or not
at its position there, HTTP requests on these paths are denied with
:literal:`configuration_invalid`. The latter happens when another extension adds
a handler before or behind them after TYPO3 has booted. The modes
:literal:`observe` and :literal:`disabled` have an exception: the HTTP client of
the container then sends without the guard, and so does :php:`RequestFactory`
when both middlewares are missing. Mode :literal:`observe` reports each of these
requests as :literal:`would_deny`. When both are missing, other clients can be
unguarded in every mode; the list below names them. If the installed Guzzle or
cURL version is not supported, requests are denied in :literal:`enforce` mode.

HTTP Guard does not replace a network firewall: it cannot stop PHP code that
opens its own connections. The following paths are not covered. They need an
integration of their own or a network control:

* Requests before the guard is registered at the end of TYPO3's boot process. In
  :literal:`enforce` mode, the :php:`RequestFactory` and the HTTP client of the
  container refuse them with :literal:`configuration_invalid`. In
  :literal:`observe` mode they are sent and reported as :literal:`would_deny`,
  in :literal:`disabled` mode they are sent without an event. The guard
  registers its handlers in a listener for
  :php:`TYPO3\CMS\Core\Core\Event\BootCompletedEvent`. A listener of another
  extension for the same event may run before it: give one that sends requests
  the entry :literal:`after: 'lf-http-guard/register'`.
* Requests that TYPO3 sends from its failsafe container, with which the install
  tool and some commands start. TYPO3 loads no extension there, so its own
  :php:`RequestFactory` sends them.
* Independent Guzzle clients, for example a client created with
  :php:`new \GuzzleHttp\Client()`, third-party libraries with their own HTTP
  stack and direct cURL or socket calls.
* PHP stream functions that are given a URL, such as
  :php:`file_get_contents()`, :php:`fopen()` or :php:`copy()`. TYPO3's
  :php:`GeneralUtility::getUrl()` calls :php:`file_get_contents()` for every
  URL whose scheme is not written in lower-case letters, such as
  :literal:`HTTP://`, and for a URL behind a stream wrapper, such as
  :literal:`compress.zlib://http://`.
* The option :literal:`sink` with the URL of another stream wrapper, for example
  :literal:`sftp://` of phpseclib or :literal:`ssh2.sftp://`. Guzzle opens it
  like a file. In :literal:`enforce` mode the guard refuses only FTP URLs there.
* SOAP clients and other libraries with their own transport.
* With Guzzle 7, a request that passes its own :literal:`handler` option:
  the option replaces the whole handler stack. Guzzle 8 rejects this option
  itself.
* Clients that code creates with TYPO3's :php:`GuzzleClientFactory` while no
  guard middleware is registered: before the end of the boot process, or after
  project code has assigned a new array to
  :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']`, for example in
  :file:`ext_tables.php` or in an event listener. Such a client keeps the
  handlers of that moment. The same applies to a client that a project puts into
  the container with a factory of its own or with an expression.
* A client from whose stack code has removed the last handler of the guard with
  :php:`remove('lf/http-guard-terminal')`. It sends without the guard in every
  mode. For the client of the container, this affects every service of the
  process.
* A :php:`RequestFactory` of the Core's own class. Code gets it from
  :php:`new RequestFactory()` and from a subclass of its own at any time, and
  from :php:`GeneralUtility::makeInstance()` with an argument before TYPO3 loads
  HTTP Guard, for example in an :file:`ext_localconf.php`. Only the registered
  middlewares guard it. In every mode it sends without the guard before the
  registration, after an extension has replaced the whole array
  :literal:`HTTP.handler`, and always with a client factory that leaves the
  middlewares out.
* A class that a project puts in place of the Core's
  :php:`GuzzleClientFactory` in the container. The guard trusts it. When its
  clients leave out the handlers that TYPO3 configures, nothing judges the
  requests of the :php:`RequestFactory` and of the client in the container, in
  any mode; :literal:`http-guard:doctor` then reports
  :literal:`configuration_invalid`.
* Connections for e-mail, databases, LDAP or Redis, and FTP, SSH and socket
  code that does not use a client of a :ref:`connection profile <connections>`.
  In an HTTP client a URL with another scheme than HTTP or HTTPS is denied with
  :literal:`scheme_forbidden`.
* Incoming PSR-15 middleware and other processing unrelated to outbound HTTP.
* The extension nr-vault without the optional adapter patch; see
  :ref:`api-vault`.

Apart from the early requests in the first point, requests on these paths leave
no decision event. :ref:`admin-pitfalls-coverage` describes how to close these
gaps.

In :literal:`enforce` mode the last handler of the guard sends the request
itself, so a handler behind it does not run, and neither does one that code sets
with :php:`setHandler()`. Code that adds a handler to the
stack of a client with :php:`push()`, for example to sign or to log each
request, puts it there. In :literal:`observe` and :literal:`disabled` mode such
a handler runs, and it can change the request after the guard has judged it. Add
it with :php:`before('lf/http-guard-terminal', ...)` or :php:`unshift()`
instead.

The guard decides where a request may connect. Only
:ref:`Public Fetch <api-public-fetch-limits>` limits the size of an HTTP
response and the total duration of a request. For all other requests, set
:literal:`timeout` and :literal:`connect_timeout`; see
:ref:`admin-pitfalls-network`. The :ref:`control-center` records nothing until
an administrator switches it on. It then stores counters without URL, resolved
IP address or content, and by default without the destination.

A PSR-7 URI object can differ from the original URL, for example because it
encodes characters. Code that receives raw URLs has to check them first; see
:ref:`api-raw-uri`. A long-running worker keeps the policy it started with; see
:ref:`admin-pitfalls-processes`. Neither observe mode nor a diagnostic command
nor an agent review replaces the enforcement at the actual transport.

.. _security-alpha:

Alpha status
============

Version 0.2.0 is an alpha for evaluation. During the alpha phase,
development and merging require independent agent review, resolved
findings and green applicable checks. No additional human approval or
operator pilot is required. Neither a human security review nor an
operator pilot has been completed; both are still recommended when
assessing production use. :ref:`assessment-reconciliation` describes the
exact state of the checks and the limits of external publication.

.. _security-audit:

Audit an installation in five steps
===================================

1.  **State.** Run :literal:`http-guard:doctor` on every server. The expected
    result is :literal:`"mode":"enforce"` and :literal:`"protected":true`; see
    :ref:`operations-cli-doctor`.
2.  **Policy.** Run :literal:`http-guard:config-check` on every server. The
    :literal:`policyRevision` is the same everywhere,
    :literal:`endpointCount` and :literal:`connectionCount` equal the numbers
    of approved profiles, and the lists under :literal:`warnings` are empty;
    see :ref:`operations-warnings`.
3.  **Permissions.** Read the profiles under :literal:`endpoints` and
    :literal:`connections` in the policy. Each one names its purpose, its owner
    and the narrowest network; see :ref:`admin-configuration-profiles`.
4.  **Gaps.** Search the code for clients that HTTP Guard does not see;
    :ref:`admin-setup-inventory` contains the commands.
5.  **Effect.** Trigger a forbidden request through the website and find its
    event in the log; see :ref:`developer-testing-staging`. Only this step
    checks the processes of the web server.

.. _http-guard-how:

How a request is checked
========================

1.  **Register.** When TYPO3 has booted, the extension places one guard
    middleware before and one after the project's Guzzle middlewares and
    decorates :php:`RequestFactory`.
2.  **Normalize.** Every request target is parsed strictly. Only HTTP and
    HTTPS are accepted; credentials in the URL, backslashes, control
    characters and non-canonical IPv4 notations such as :literal:`127.1` are
    rejected. A fragment is removed, because no client sends it. Other
    spellings of an IPv6 address and one trailing dot are normalized before
    the check.
3.  **Resolve and classify.** The host name is resolved by the guard's own
    DNS resolver or from static policy entries. Every resulting address is
    classified with versioned address rules. One forbidden address rejects
    the whole request.
4.  **Pin and send.** An allowed request is sent with cURL and bound to
    the verified addresses. There is no fallback to another transport.
5.  **Re-check and report.** Redirect hops and new attempts pass the same
    checks again. Decisions are reported as redacted events with a stable
    reason code; see :ref:`operations-events`.

.. _security-versions:

Differences in versions up to 0.2.0
===================================

This manual describes the current state of the repository. The two lists below
name the most important differences of the published versions, which have the
former name :literal:`nr_http_guard`; :ref:`rename-lufox` describes the switch.
The :ref:`changelog` describes every change.

.. _security-versions-020:

Versions up to 0.2.0
--------------------

These points apply to every published version:

*   **Names behind traffic managers.** These versions ask for A, AAAA and CNAME
    records and require the answers to agree. They therefore
    refuse names whose provider can name another server in every answer, such as
    :literal:`login.microsoftonline.com`, :literal:`graph.microsoft.com` or
    :literal:`www.paypal.com`, with :literal:`resolution_unverified`, often or
    every time. They send a DNS question only once, so that one lost packet can
    cost the request, and they refuse aliases with an underscore. No setting
    changes this.
*   **Observe mode.** These versions do not announce everything that enforce
    mode refuses. A request that an extension sends before the guard is
    registered, for example in its :file:`ext_localconf.php`, causes no event.
    If a middleware between the two guard handlers sends a request to another
    permitted target or with a completely new set of options, these versions
    count it as permitted, and with the default settings the log does not
    mention it. If such a middleware sets an option that is reserved for the
    guard, the event only says :literal:`unverifiable`. With
    :literal:`redirects.max` from 1 to 4 these versions also report every
    RequestFactory request that keeps TYPO3's default as :literal:`unverifiable`
    with :literal:`redirect_forbidden`, although enforce mode sends it.
*   **Request factories of other packages.** If an extension points the service
    :php:`Psr\Http\Message\RequestFactoryInterface` to a factory of its own,
    such as :php:`GuzzleHttp\Psr7\HttpFactory`, TYPO3 does not start: every page
    and almost every command ends with :literal:`configuration_invalid`, in
    every mode.
*   **Fragments.** These versions refuse a URL with a fragment such as
    :literal:`#prices` with :literal:`invalid_target`, and a redirect to such a
    URL with :literal:`redirect_forbidden`.
*   **URLs in options that name a file.** When :literal:`verify`,
    :literal:`cert`, :literal:`ssl_key` or :literal:`sink` holds an
    :literal:`ftp://` URL, PHP logs in to its server to look at the file. These
    versions do not judge that server. Do not take these options from foreign
    input.
*   **Public Fetch.** These versions limit neither the size nor the time of the
    answer, and :php:`fetch()` has no parameter for limits. Set a finite
    :literal:`HTTP.timeout` and check the size after the transfer.
*   **Parallel and repeated requests.** A wait for one request also sends the
    waiting requests of other clients, for example one whose promise was
    dropped. A slow lookup for one of several waiting requests uses up the time
    limit of those sent before it. The option :literal:`delay` is refused, and
    with it every further attempt of Guzzle's retry middleware.
*   **Events.** Every event has a :literal:`correlationId` of its own. When the
    guard middlewares or the transport refuse a request, its event names no
    server, and the event for an expired endpoint profile names no profile. For
    a name with several addresses, :literal:`addressClass` and the reason code
    can depend on the order of the DNS answer.
*   **Log writers that send over HTTP.** The guard also decides about the
    request with which a log writer sends an entry. If it logs this decision, it
    calls the writer once more for the entry: when the policy refuses the log
    server, and with :literal:`logging.allowedSampleRate` above 0 also when it
    permits the server. While the writer sends, the log can miss a refusal: a
    promise callback of the application starts a request to the server and port
    that the entry names, and the policy refuses it for the same reason. The
    request is refused and counted.
*   **Diagnosis.** With an invalid policy these versions report only
    :literal:`configuration_invalid`, without the faulty option, and
    :literal:`cache:flush` fails. :literal:`config-check` and :literal:`doctor`
    do not check :literal:`expiresAt` or the place of the policy, and they have
    no option :literal:`--fail-on-warning`. Of the HTTP settings of TYPO3,
    :literal:`doctor` checks only :literal:`HTTP.proxy`, and from version 0.2.0
    on whether Guzzle can create a client with them.
*   **Language packs.** On TYPO3 13.4, and on 14.3 before 14.3.8, a scheduler
    task that runs :literal:`language:update` ends with
    :literal:`configuration_invalid`. Run the command directly, for example
    from the cron table of the system. The policy judges its requests there as
    well.
*   **Control center.** These versions contain neither the backend module nor
    :literal:`http-guard:statistics-prune`, and they store no counters.

.. _security-versions-015:

Versions up to 0.1.5
--------------------

Version 0.2.0 repairs these points.

*   **Address family.** With :literal:`force_ip_resolve` set for a request or
    in the HTTP settings of TYPO3, and with libcurl 7.86.0 to 8.19.0, these
    versions can send to an address that the policy never approved: when the
    DNS answer holds only addresses of the other family, libcurl drops the pin
    and asks the system resolver. The check of the connected address refuses
    the request only after it was sent. Do not set the option with these
    versions.
*   **IPv6 addresses.** With a libcurl before 7.78.0 that was built without IPv6
    support, a request whose approved addresses are all IPv6 addresses loses its
    pin in the same way. The section on cURL in the output of :literal:`php -i`
    shows whether IPv6 is supported.
*   **Redirect status codes.** These versions judge only 301, 302, 303, 307
    and 308. With Guzzle 7 they follow any other 3xx response with a Location
    header, for example 300 or 304, also to another origin or from HTTPS to
    HTTP. The address policy still applies to the next request, and bound
    PSR-18 clients never follow redirects.
*   **Redirects switched off.** With :literal:`redirects.max` 0 these
    versions still refuse some redirect responses with
    :literal:`redirect_forbidden` instead of returning them. Public Fetch,
    for example, refuses one that leads from HTTPS to HTTP.
*   **Redirects in observe mode.** These versions report no redirect in
    :literal:`observe` mode. With :literal:`redirects.max` 0 they report every
    RequestFactory request that keeps TYPO3's default as
    :literal:`unverifiable` with :literal:`redirect_forbidden`.
*   **Proxy variables.** Under PHP-FPM these versions also count the
    variables of the current request. An incoming :literal:`Proxy` header or
    a FastCGI parameter :literal:`HTTPS_PROXY` or :literal:`NO_PROXY` can make
    every guarded request of this web request fail with
    :literal:`proxy_unsupported`. An empty parameter can hide a proxy
    variable of the PHP process from the check. See
    :ref:`admin-pitfalls-network`.
*   **DNS cache of libcurl.** These versions leave the process-wide DNS cache
    on. With PHP 8.2 or 8.3 without thread safety and libcurl 7.59.x or
    7.60.x, an entry that an earlier curl request of the same process left there
    for the host and port displaces the pin. The request is then refused only
    after it was sent. Use libcurl 7.61.0 or later.
*   **Refusal after the connection.** When the connected address is not one
    of the checked addresses, the request fails with
    :literal:`transport_unsupported`, but the log shows only its
    :literal:`allow` event.
*   **Nested requests and waits.** When a resolver, a decision reporter or a
    log writer sends its own guarded request, the waiting transfer is prepared
    a second time and can be sent twice. The same happens with a synchronous
    wait during preparation. A synchronous wait from a callback of a running
    transfer can run without end. Avoid all three with these versions.
*   **A replaced handler list.** When project code replaces the array
    :literal:`HTTP.handler` after TYPO3 has booted, :php:`RequestFactory` in
    these versions sends without any policy, without an error and without an
    event, in :literal:`enforce` mode too. An extension has to add its own key
    to the array.
*   **Requests while TYPO3 loads the extensions.** What happens to a request of
    :php:`RequestFactory` in an :file:`ext_localconf.php` depends on the loading
    order in these versions, in every mode: when TYPO3 loads the extension after
    HTTP Guard, the request is sent without any policy; before HTTP Guard, it is
    refused with :literal:`configuration_invalid`.
*   **HTTP client of the container.** TYPO3 keeps one HTTP client for all
    services of a PHP process. If code takes it before the guard is registered,
    for example in an :file:`ext_localconf.php` that builds an API client, all
    services use it without the guard until the process ends, in
    :literal:`enforce` mode too. With these versions, take
    :php:`Psr\Http\Client\ClientInterface` and
    :php:`GuzzleHttp\ClientInterface` from the container only after TYPO3 has
    booted.
*   **Log files.** These versions create the log writers while TYPO3 boots. If
    the configured log file cannot be opened, TYPO3 stops for every web request
    and almost every command, :literal:`http-guard:doctor` included.
*   **Other protocols.** These versions have no connection profiles and no
    :literal:`http-guard:connection-check`. They refuse a policy that contains
    the key :literal:`connections` with :literal:`configuration_invalid`.
*   **Denials are no Guzzle exceptions.** In these versions a :php:`catch` for
    :php:`GuzzleException` does not catch a denial.
    :php:`GeneralUtility::getUrl()` throws instead of returning :php:`false`,
    and a page whose configured error page is denied ends with status 500
    instead of 404.
*   **A request factory of your own.** Code that calls
    :php:`GeneralUtility::makeInstance(RequestFactory::class, $clientFactory)`
    ends with an :php:`ArgumentCountError`, in every mode.
*   **Log writers that send over HTTP.** Such a log writer calls itself again for
    each of its own requests. In enforce mode one refused request of the
    application leads to up to 60 calls a minute, even if the policy permits the
    log server. In observe mode this happens only if the policy does not permit
    it. When the guard also logs permitted requests, the calls do not end.
*   **New projects.** :literal:`typo3 setup` fails while the extension is
    installed; see :ref:`developer-troubleshooting-configuration-invalid`.

.. _security-details:

Details for reviewers
=====================

This part describes the mechanics behind the five steps. Installing and
operating the extension does not require it.

.. _security-attempt:

A connection attempt
--------------------

The first guard middleware, the boundary, checks authority, context, permitted
options and the position of both middlewares. Every single request that Guzzle
sends then passes the last one, the terminal, where the policy is evaluated
afresh. One invalid address rejects the entire address set. The native
transfer is constructed only when sending starts. After the name resolution
and the preparation of the body, the validity of the profile and the decision
are checked again.

All approved addresses are bound to the host using
:literal:`CURLOPT_RESOLVE`. URL authority and host name remain intact
for the Host header, TLS SNI and certificate verification. Failed
pinning or connection establishment never falls back to an unbound
DNS, stream or default handler.

The request option :literal:`force_ip_resolve` selects among these addresses.
The guard applies it before it binds them and does not pass it to libcurl.
From 7.86.0 to 8.19.0, libcurl drops a pin without an address of the chosen
family and asks the system resolver instead. Without an approved address of
that family, :literal:`enforce` mode refuses the request with
:literal:`resolution_unverified` before anything is sent. :literal:`observe`
mode reports it as :literal:`unverifiable` and sends it. Both also hold for an
IP address in the URL.

With a libcurl that was built without IPv6 support, a request whose approved
addresses are all IPv6 addresses is refused with
:literal:`transport_unsupported`. Such a libcurl cannot connect to them, and a
release before 7.78.0 drops the pin and asks the system resolver instead.
Observe mode does not foresee this refusal and reports :literal:`allow`.

Each native attempt owns a cURL-multi handler and a cURL factory without
a retained easy-handle pool. Fresh connections, forbidden reuse,
disabled native DNS caching, fixed protocols and the absence of
external sharing handles prevent reuse of previous routing or
connection state. When Guzzle rewinds a body and repeats the attempt
internally, this retry cannot bypass the terminal.

Each native handle also leaves the process-wide DNS cache of libcurl,
which PHP 8.2 and 8.3 without thread safety switch on for every handle.
With libcurl 7.59.x and 7.60.x, which the guard accepts, an entry that an
earlier curl request of the same process left there for the host and port
would displace the pin. A handle on which the option cannot be set is
refused with :literal:`transport_unsupported`. libcurl 7.61.0 replaces
such an entry with the pin, from 7.62.0 the option no longer enables a
shared cache, and PHP 8.4 ignores it. Versions up to 0.1.5 leave the cache
on; see :ref:`security-versions`.

Cancellation, callback errors and transport errors clean up resources
owned by the affected attempt. A policy error cancels that call even
if an external retry decision would otherwise resend it. Ordinary
network retries require a new policy decision.

.. _security-dns:

DNS and static resolution
-------------------------

The default resolver queries A and AAAA records for the exact
absolute FQDN. It uses neither the name service switch of the operating
system nor search domains nor :file:`/etc/hosts` as an implicit fallback.
Static hosts are only the explicit policy entries.

The DNS wire backend uses numeric, trusted nameservers from
:file:`/etc/resolv.conf`. The file is read lazily on the first DNS
request. Up to three nameservers are permitted. Known directives
such as :literal:`search`, :literal:`domain`, :literal:`options` and
:literal:`sortlist` are recognized but do not change the name
resolution. Unknown server configuration is rejected.

UDP responses are checked for transaction ID, question, RCODE, types,
lengths and compression boundaries. A query without a response is
sent again after a quarter and after three quarters of its deadline,
on the same socket; the first response that arrives decides. A set TC
bit repeats the same query over length-prefixed TCP within the same
query deadline. Repeatedly truncated, inconsistent, empty or
incomplete responses are not accepted.

Each response is evaluated on its own. Its CNAME chain is followed
from the queried name to the addresses. If the response holds no
address for the last alias, this alias is queried next, for the same
record type. Traffic managers and content networks can name another
server in every response, so the A and the AAAA response may hold
different chains. All addresses of both are checked, and only checked
addresses are used for the connection. The guard refuses the request
if one address is forbidden or if a query has no valid response.
Records outside the chain are not used. The length of a chain and the
number of addresses are limited. Names in DNS records may contain an
underscore, the host of a URL must not.

The default deadline is one second per nameserver and query. With three
nameservers, nine names in a maximum-length CNAME chain and two record types,
sequential resolution can theoretically take up to 54 seconds plus local
overhead. This is not a guaranteed total deadline for the application and HTTP.
The options :literal:`timeout` and :literal:`connect_timeout` do not limit the
name resolution, and a signal that the process handles does not end the wait.
Observe mode resolves every name as well, also for a request through a proxy, so
name servers that do not answer delay its requests by the same time. A lookup
during a running transfer counts against its timeouts; see
:ref:`api-concurrency`. A custom resolver is a trusted internal extension and
must preserve the same complete, bounded and verifiable response semantics.

Positive entries in the DNS cache last at most five seconds and never longer
than the smallest remaining TTL in the chains. A cache hit still passes
all checks of the policy in use: the address rules, the deny list, the
profile and its expiry.

.. _security-addresses:

Address rules
-------------

Addresses are evaluated in binary form, including CIDR boundaries
and IPv4-mapped IPv6. Non-public and special networks are blocked
by the default policy. The rules use versioned IANA registries and
additional fixed, documented metadata restrictions. No endpoint
profile can permit link-local, multicast, documentation or reserved
ranges or metadata targets.

Narrow private RFC 1918, ULA and CGNAT networks and individually
approved loopback addresses can be permitted for bound clients.
Networks in :literal:`deniedCidrs` take precedence. See
:ref:`configuration-endpoints` for the exact exception configuration.

The supplied rules and source hash metadata are under
:file:`Resources/Private/HttpGuard/data/security-corpus/`.
Changing these rules is a policy update with a new revision and
renewed regression and wire testing; it is not a spontaneous
runtime permission change.

.. _security-redirects:

Redirects, credentials and TLS
------------------------------

Response middleware may rewrite a Location. The guard boundary checks
the resulting Location afterwards, before Guzzle sends the next request.
Ordinary requests remain on the same origin and cannot downgrade
HTTPS to HTTP. This also applies to 307 and 308 responses preserving
method and body. A profile can forbid redirects altogether.

The boundary judges every response that the installed Guzzle major would
follow. Guzzle 7 follows each 3xx response that carries a Location header,
including 300, 304, 305 and unassigned 3xx codes. Guzzle 8 follows only
301, 302, 303, 307 and 308; it returns any other 3xx response to the
caller without a further request.

No response is judged when Guzzle follows no redirect at all: when
:literal:`allow_redirects` is off or its maximum is 0 or null. Public Fetch
passes :literal:`redirects.max` as its maximum. In :literal:`enforce` mode,
clients built by the security core that do not set :literal:`allow_redirects`
themselves pass that maximum as well, and follow no redirect for an endpoint
whose profile forbids redirects; with :literal:`redirects.max` set to 0 the
TYPO3 Core defaults switch redirects off. A redirect response then reaches the
caller unchanged.

In :literal:`observe` mode the boundary judges the same responses but refuses
none: it reports each one that :literal:`enforce` mode would refuse as
:literal:`would_deny` with :literal:`redirect_forbidden`. Whether it is
followed is left to Guzzle, which can still stop the request, for example at
the maximum number of redirects or in a callback of the application. A request
that follows is evaluated on its own.

Observe mode keeps the redirect defaults of Guzzle and of the TYPO3 Core,
which follow up to five redirects. Where :literal:`enforce` mode installs a
default that follows none, for an endpoint profile without redirects or with
:literal:`redirects.max` set to 0, observe mode follows as before but reports
neither these redirects nor that default; a request that sets
:literal:`allow_redirects` itself is judged. With :literal:`redirects.max`
from 1 to 4, :literal:`enforce` mode lowers the default to that maximum.
Observe mode then reports only the requests beyond the maximum, each as
:literal:`unverifiable` with :literal:`redirect_forbidden`.

The HTTP client in TYPO3's service container keeps the setting
:literal:`HTTP.allow_redirects` with which it was created. When the setting
changes afterwards, for example because the guard adapts it to the policy, the
requests of this client follow the current setting, even if they pass the former
value themselves. The value :literal:`false`, which :php:`sendRequest()` passes
too, is never replaced: such a request follows no redirect. A client that was
created while the setting was :literal:`false` therefore keeps following none.

The redirect of a request is not judged when observe mode has already reported
that :literal:`enforce` mode would not have sent the request, or when its target
cannot be verified. An
:literal:`unverifiable` report about an option, such as redirects that the
caller sets with :literal:`redirects.max` 0, does not have that effect: the
redirect is judged and can be reported in addition.

Versions up to 0.1.5 judge fewer redirects, and none in :literal:`observe`
mode; see :ref:`security-versions`.

Public Fetch creates its own requests without integration secrets
and can permit public origin changes under the same address policy. It limits
the size and the time of the answer; see :ref:`api-public-fetch-limits`.
PSR-18 does not follow redirects.

TLS verification, CA bundles and mTLS remain transport options subject
to the additional TLS policy. HTTP Guard does not replace correct
certificate configuration, CA trust or secret management.

.. _security-proxy:

Proxies and incoming headers
----------------------------

A proxy that is set explicitly and the process variables
:literal:`HTTP_PROXY`, :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` and
:literal:`NO_PROXY` lead to a denial, even when :literal:`NO_PROXY` would
exempt the target. The guard reads the process variables itself and does not
take the incoming HTTP header :literal:`Proxy` as proxy configuration. PHP
SAPIs can remove that header from :php:`$_SERVER`; that mechanism is separate
from the guard's own check of the process variables.

A variable counts only when the environment of the PHP process itself holds it
with a value that is not empty. PHP-FPM also lists the variables of the
current request. PHP-FPM 8.2 from 8.2.17, 8.3 from 8.3.4 and every release
from 8.4 on list an incoming :literal:`Proxy` header there as
:literal:`HTTP_PROXY`; earlier releases list a copy of :php:`$_SERVER` or
:php:`$_ENV`, from which PHP removes the header. Such an entry is not a proxy
variable, and it does not hide one of the process. A FastCGI parameter
:literal:`HTTPS_PROXY` or :literal:`NO_PROXY` that the web server sets acts
only through Guzzle, which reads both from :php:`$_SERVER` and turns them into
a proxy option for a client whose configuration has no :literal:`proxy` key.
The guard refuses that option with :literal:`proxy_unsupported`. TYPO3 passes
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['proxy']`, null by default, to each
client it creates, and the clients of this extension take that configuration
over. With that default Guzzle derives no option, the two parameters have no
effect and requests are sent without a proxy. A client built by the security
core without a :literal:`proxy` option, or an installation that removed the
setting, gets the option and the refusal. Public Fetch is not affected and is
sent without a proxy. Under plain CGI every request header is a variable of
the PHP process. There the web server has to drop the :literal:`Proxy` header;
the guard cannot tell the two apart and refuses the request.

Versions up to 0.1.5 also count the variables of the current request that
PHP-FPM lists; see :ref:`security-versions`.
