.. _security:

================================
SSRF protection model and limits
================================

This chapter describes how HTTP Guard protects TYPO3's HTTP client against
server-side request forgery (SSRF). It is written for security reviewers,
architects and administrators and explains how a connection attempt is
evaluated, how DNS, address rules, redirects, TLS and proxies are handled,
which paths the extension does not cover and what the alpha status means.

.. _security-attempt:

A connection attempt
====================

The outer boundary checks authority, context, permitted options and
registry position. Every new SDK leaf attempt then reaches the final
guard terminal, where the policy is evaluated afresh. One invalid
candidate rejects the entire address set. The native transfer is
constructed only when send progress starts. After DNS and body
preparation, profile validity and the plan are checked again.

All approved addresses are bound to the host using
:literal:`CURLOPT_RESOLVE`. URL authority and hostname remain intact
for the Host header, TLS SNI and certificate verification. Failed
pinning or connection establishment never falls back to an unbound
DNS, stream or default handler.

Each native attempt owns a cURL-multi handler and a cURL factory without
a retained easy-handle pool. Fresh connections, forbidden reuse,
disabled native DNS caching, fixed protocols and the absence of
external sharing handles prevent reuse of previous routing or
connection state. A hidden SDK rewind retry cannot bypass the terminal.

Each native handle also leaves the process-wide DNS cache of libcurl,
which PHP 8.2 and 8.3 without thread safety switch on for every handle.
With libcurl 7.59.x and 7.60.x, which the guard accepts, an address that
other curl code of the same process had cached for the host and port
took the place of the pin. A handle on which the option cannot be set is
refused with :literal:`transport_unsupported`. libcurl 7.61.0 replaces
such an entry with the pin, from 7.62.0 the option no longer enables a
shared cache, and PHP 8.4 ignores it. Versions up to 0.1.5 leave the cache
on; see :ref:`security-versions`.

Cancellation, callback errors and transport errors clean up resources
owned by the affected attempt. A policy error cancels that call even
if an external retry decision would otherwise resend it. Ordinary
network retries require a new policy plan.

.. _security-dns:

DNS and static resolution
=========================

The default resolver queries A, AAAA and CNAME records for the exact
absolute FQDN. It uses neither NSS, search-domain expansion nor
:file:`/etc/hosts` as an implicit fallback. Static hosts are only the
explicit policy entries.

The DNS wire backend uses numeric, trusted nameservers from
:file:`/etc/resolv.conf`. The file is read lazily on the first DNS
request. Up to three nameservers are permitted. Known directives
such as :literal:`search`, :literal:`domain`, :literal:`options` and
:literal:`sortlist` are recognized without adopting their search or
NSS behavior. Unknown server configuration is rejected.

UDP responses are checked for transaction ID, question, RCODE, types,
lengths and compression boundaries. A set TC bit repeats the same
query over length-prefixed TCP within the same query deadline.
Repeatedly truncated, inconsistent, empty or incomplete responses
are not accepted. The complete CNAME chain is followed to its
terminal address and constrained by limits.

The default deadline is one second per nameserver and query. With
three nameservers, nine names in a maximum-length CNAME chain and
three query types, sequential resolution can theoretically take up
to 81 seconds plus local overhead. This is not a guaranteed total
deadline for the application and HTTP. SDK timeouts do not provide
a general resolver cancellation contract. A custom resolver is a
trusted internal extension and must preserve the same complete,
bounded and verifiable response semantics.

Positive DNS memo entries last at most five seconds and never longer
than the smallest remaining TTL in the chain. A memo hit still passes
the address, operator, profile and expiry checks of the policy
snapshot in use.

.. _security-addresses:

Address rules
=============

Addresses are evaluated in binary form, including CIDR boundaries
and IPv4-mapped IPv6. Non-public and special networks are blocked
by the default policy. The rules use versioned IANA registries and
additional fixed, documented metadata restrictions. No endpoint
profile can permit link-local, multicast, documentation or reserved
ranges or metadata targets.

Narrow private RFC1918, ULA and CGNAT networks and individually
approved loopback addresses can be permitted for bound clients.
Operator restrictions take precedence. See
:ref:`configuration-endpoints` for the exact exception configuration.

The supplied rules and source hash metadata are under
:file:`Resources/Private/HttpGuard/data/security-corpus/`.
Changing these rules is a policy update with a new revision and
renewed regression and wire testing; it is not a spontaneous
runtime permission change.

.. _security-redirects:

Redirects, credentials and TLS
==============================

Response middleware may rewrite a Location. The guard boundary checks
the resulting Location afterwards, before the SDK's next send.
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
clients built by the kernel that set no redirects of their own pass that
maximum as well, and follow no redirect for an endpoint whose profile
forbids redirects; with :literal:`redirects.max` set to 0 the TYPO3 Core
defaults switch redirects off. A redirect response then reaches the caller
unchanged.

In :literal:`observe` mode the boundary judges the same responses but refuses
none: it reports each one that :literal:`enforce` mode would refuse as
:literal:`would_deny` with :literal:`redirect_forbidden`. Whether it is
followed is left to Guzzle, which can still stop the request, for example at
the maximum number of redirects or in a callback of the application. A request
that follows is evaluated on its own. Observe mode keeps the redirect defaults
of Guzzle and of the TYPO3 Core, which follow up to five redirects. Where
:literal:`enforce` mode installs a default that follows none, for an endpoint
profile without redirects or with :literal:`redirects.max` set to 0, observe
mode follows as before but reports neither these redirects nor that default; a
request that sets its own redirects is judged. With :literal:`redirects.max`
from 1 to 4, the terminal reports the default maximum of five of a client that
keeps it as :literal:`unverifiable` with :literal:`redirect_forbidden`. The
redirect of a request is not judged when the policy evaluation of its target
refuses the request or cannot verify it: :literal:`enforce` mode would not
have sent that request, and its refusal has been reported. An
:literal:`unverifiable` report about an option, such as redirects that the
caller sets with :literal:`redirects.max` 0, does not have that effect: the
redirect is judged and can be reported in addition.

Versions up to 0.1.5 judge fewer redirects, and none in :literal:`observe`
mode; see :ref:`security-versions`.

Public Fetch creates its own requests without integration secrets
and can permit public origin changes under the same address policy.
PSR-18 does not follow redirects.

TLS verification, CA bundles and mTLS remain transport options subject
to the additional TLS policy. HTTP Guard does not replace correct
certificate configuration, CA trust or secret management.

.. _security-proxy:

Proxies and incoming headers
============================

Explicit proxy routes and actual HTTP, HTTPS, ALL and NO_PROXY process
variables are rejected, even when a NO_PROXY match is expected.
The guard reads process variables locally rather than trusting the
incoming :literal:`Proxy` HTTP header as proxy configuration.
PHP SAPIs may remove that header from :php:`$_SERVER`; SAPI sanitization
and the independent process check are different mechanisms.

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
effect and requests are sent without a proxy. A client built by the kernel
without a :literal:`proxy` option, or an installation that removed the
setting, gets the option and the refusal. Public Fetch is not affected and is
sent without a proxy. Under plain CGI every request header is a variable of the
PHP process. There the web server has to drop the :literal:`Proxy` header; the
guard cannot tell the two apart and refuses the request.

Versions up to 0.1.5 also count the variables of the current request that
PHP-FPM lists; see :ref:`security-versions`.

.. _security-coverage:

Coverage and trust boundary
===========================

Protection covers the registered Core RequestFactory path after activation and
the bound clients produced by guard factories. If one of the two guard
middlewares is missing or not at its position, or if an ABI or version
conflict exists, the protected path is rejected. If both are missing, the
guard is not called; see the list below. Existing Core context restrictions
remain cumulative. A flat legacy Vault host list does not grant private access
to the public Core client.

The extension cannot contain arbitrary PHP code execution. The
following paths are not covered. They require their own integration or
a network control:

* Early bootstrap calls before registration.
* Independent Guzzle clients, for example a client created with
  :php:`new \GuzzleHttp\Client()`, external SDKs with their own HTTP
  stack and direct cURL or socket calls.
* PHP stream functions that are given a URL, such as
  :php:`file_get_contents()`, :php:`fopen()` or :php:`copy()`.
* SOAP clients and other libraries with their own transport.
* With Guzzle 7, a request that passes its own :literal:`handler` option:
  the option replaces the whole handler stack. Guzzle 8 rejects this option
  itself.
* Requests after project code has removed both guard entries from
  :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']` once TYPO3 has
  booted, for example by assigning a new array in
  :file:`ext_tables.php` or in an event listener. :php:`RequestFactory`
  then sends without the guard and without a decision event.
* Connections with protocols other than HTTP and HTTPS, for example for
  e-mail, databases, FTP, SFTP, SSH, LDAP or Redis; on the guarded path
  a URL with another scheme is denied with :literal:`scheme_forbidden`.
* Incoming PSR-15 middleware and other processing unrelated to outbound HTTP.
* Vault without deliberate integration of the optional adapter patch.

Requests on these paths leave no decision event.
:ref:`admin-pitfalls-coverage` describes how to close these gaps.

The guard decides where a request may connect. It limits neither the
size of a response nor the total duration of a request; set
:literal:`timeout` and :literal:`connect_timeout`, see
:ref:`admin-pitfalls-network`. It keeps no statistics: counters exist
only in the memory of a PHP process; see
:ref:`operations-events-counters`.

Raw URI information may be lost before PSR-18; see
:ref:`api-raw-uri` for the caller's validation responsibility.
Policy snapshots do not update automatically in existing workers;
see :ref:`operations-changes`. Observe mode, offline diagnostics and
agent review do not substitute for enforcement at the actual transport.

.. _security-versions:

Differences in versions up to 0.1.5
===================================

The published versions up to 0.1.5 differ from this manual in the points
below. The :ref:`changelog` describes each change.

*   **Redirect status codes.** These versions judge only 301, 302, 303, 307
    and 308. With Guzzle 7 they follow any other 3xx response with a Location
    header, for example 300 or 304, also to another origin or from HTTPS to
    HTTP. The address policy still applies to the next request, and bound
    PSR-18 clients never follow redirects.
*   **Redirects switched off.** With :literal:`redirects.max` 0 these
    versions still refuse some redirect responses with
    :literal:`redirect_forbidden` instead of returning them. Public Fetch,
    for example, refuses one that leads from HTTPS to HTTP.
*   **Observe mode.** These versions report no redirect in
    :literal:`observe` mode. With :literal:`redirects.max` 0 they report
    every RequestFactory request that does not switch redirects off itself as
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
    7.60.x, an address from this cache can take the place of the pin. The
    request is then refused only after it was sent. Use libcurl 7.61.0 or
    later.
*   **Refusal after the connection.** When the connected address is not one
    of the checked addresses, the request fails with
    :literal:`transport_unsupported`, but the log shows only its
    :literal:`allow` event.
*   **Nested requests and waits.** When a resolver, a decision reporter or a
    log writer sends its own guarded request, the waiting transfer is prepared
    a second time and can be sent twice. The same happens with a synchronous
    wait during preparation. A synchronous wait from a callback of a running
    transfer can run without end. Avoid all three with these versions.
*   **New projects.** :literal:`typo3 setup` fails while the extension is
    installed; see :ref:`installation-composer`.

.. _security-alpha:

Alpha status
============

Version 0.1.5 is an alpha for evaluation. During the alpha phase,
development and merging require independent agent review, resolved
findings and green applicable checks. No additional human approval or
operator pilot is required. Neither a human security review nor an
operator pilot has been completed; both are still recommended when
assessing production use. :ref:`assessment-reconciliation` describes the
exact state of the checks and the limits of external publication.
