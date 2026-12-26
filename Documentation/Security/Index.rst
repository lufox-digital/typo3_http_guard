.. _security:

=========================
Security model and limits
=========================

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

The request option :literal:`force_ip_resolve` selects among these
addresses. The guard applies it before it binds them and does not pass it
to libcurl, which from 7.86.0 to 8.19.0 drops a pin without an address of
the chosen family and asks the system resolver instead. Without an
approved address of that family, enforce mode refuses the request with
:literal:`resolution_unverified` before anything is sent. Observe mode reports
it as :literal:`unverifiable` and sends it. Both also hold for an IP address in
the URL.

With a libcurl that was built without IPv6 support, a request whose approved
addresses are all IPv6 addresses is refused with
:literal:`transport_unsupported`. Such a libcurl cannot connect to them, and a
release before 7.78.0 drops the pin and asks the system resolver instead.
Observe mode does not foresee this refusal and reports :literal:`allow`.

Each native attempt owns a cURL-multi handler and a cURL factory without
a retained easy-handle pool. Fresh connections, forbidden reuse,
disabled native DNS caching, fixed protocols and the absence of
external sharing handles prevent reuse of previous routing or
connection state. A hidden SDK rewind retry cannot bypass the terminal.

Each native handle also leaves the process-wide DNS cache of libcurl,
which PHP 8.2 and 8.3 without thread safety switch on for every handle.
With libcurl 7.59.x and 7.60.x, which the guard accepts, an entry that an
earlier curl request of the same process left there for the host and port
would displace the pin. A handle on which the option cannot be set is
refused with :literal:`transport_unsupported`. libcurl 7.61.0 replaces
such an entry with the pin, from 7.62.0 the option no longer enables a
shared cache, and PHP 8.4 ignores it.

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
a general resolver cancellation contract, and a lookup during a running
transfer counts against its timeouts; see :ref:`api-concurrency`. A
custom resolver is a trusted internal extension and must preserve the
same complete, bounded and verifiable response semantics.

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
additional fixed, documented metadata restrictions. Link-local,
multicast, documentation or reserved ranges and metadata targets
do not receive a general endpoint exception.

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
=============================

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

In :literal:`observe` mode the boundary judges the same responses but
refuses none: it reports each one that :literal:`enforce` mode would refuse
as :literal:`would_deny` with :literal:`redirect_forbidden`. Whether it is
followed is left to Guzzle, which can still stop the request, for example at
the maximum number of redirects or in a callback of the application. A request
that follows is evaluated on its own. Observe mode
keeps the redirect defaults of Guzzle and of the TYPO3 Core, which follow up
to five redirects. Where :literal:`enforce` mode installs a default that
follows none, for an endpoint profile without redirects or with
:literal:`redirects.max` set to 0, observe mode follows as before but
reports neither these redirects nor that default; a request that sets its
own redirects is judged. With :literal:`redirects.max` from 1 to 4,
:literal:`enforce` mode lowers the default to that maximum. Observe mode then
reports only the requests beyond the maximum, each as :literal:`unverifiable`
with :literal:`redirect_forbidden`. The redirect of
a request is not judged when observe mode has already reported that
:literal:`enforce` mode would not have sent the request, or when its target
cannot be verified. An :literal:`unverifiable` report
about an option, such as redirects that the caller sets with
:literal:`redirects.max` 0, does not have that effect: the redirect is judged
and can be reported in addition.

Public Fetch creates its own requests without integration secrets
and can permit public origin changes under the same address policy. It limits
the size and the time of the answer, see :ref:`api-public-fetch-limits`.
PSR-18 does not follow redirects.

TLS verification, CA bundles and mTLS remain transport options subject
to the additional TLS policy. HTTP Guard does not replace correct
certificate configuration, CA trust or secret management.

.. _security-proxy:

Proxies and incoming headers
===========================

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
setting, gets the option and the refusal. Under plain CGI every request header
is a variable of the PHP process. There the web server has to drop the
:literal:`Proxy` header; the guard cannot tell the two apart and refuses the
request.

.. _security-coverage:

Coverage and trust boundary
===========================

Protection covers the registered Core RequestFactory path after activation, the
HTTP client that TYPO3 offers in its container as
:php:`Psr\Http\Client\ClientInterface` and :php:`GuzzleHttp\ClientInterface`,
and the bound clients produced by guard factories. All services of a process
share the client of the container. It keeps the handlers that are registered
when it is created, but looks up those of the guard with each request. When
:literal:`HTTP.handler` lacks the handlers of the guard, enforce mode refuses a
request of the factory or of this client with :literal:`configuration_invalid`.
Observe and disabled mode send it, and observe mode reports it as
:literal:`would_deny`. When the TYPO3 setting :literal:`HTTP.allow_redirects`
changes after this client was created, for example because the guard adapts it
to the policy, a request that passes the former value itself gets the current
setting; the policy still limits and judges its redirects. The value
:literal:`false`, which :php:`sendRequest()` passes too, is never replaced: such
a request follows no redirect. A client that was created while the setting was
:literal:`false` therefore keeps following none. When another extension adds a
handler before or behind those of the guard after TYPO3 has booted, the factory
refuses each request in every mode; for the client of the container, this is the
same as missing handlers. ABI and version conflicts explicitly reject the
protected path. Existing Core context restrictions remain cumulative. A flat
legacy Vault host list does not grant private access to the public Core client.

In enforce mode the last handler of the guard sends the request itself, so a
handler behind it does not run. Code that adds a handler to the stack of a
client with :php:`push()`, for example to sign or to log each request, puts it
there. In observe and disabled mode such a handler runs, and it can change the
request after the guard has judged it. Add it with
:php:`before('nr/http-guard-terminal', ...)` or :php:`unshift()` instead.

The extension cannot contain arbitrary PHP code execution. These
paths require their own integration:

* Early bootstrap calls before registration. The guard registers its handlers
  in a listener for :php:`TYPO3\CMS\Core\Core\Event\BootCompletedEvent`. A
  listener of another extension for the same event may run before it: give one
  that sends requests the entry :literal:`after: 'nr-http-guard/register'`. In
  enforce mode the guarded RequestFactory and the HTTP client of the container
  refuse earlier calls with :literal:`configuration_invalid`. In observe and
  disabled mode they are sent, and observe mode reports them as
  :literal:`would_deny`.
* Requests that TYPO3 sends from its failsafe container, with which the install
  tool and some commands start. TYPO3 loads no extension there, so its own
  RequestFactory sends them.
* Clients that come neither from the RequestFactory nor from the container, such
  as one that code creates with the client factory of the Core. They keep the
  handlers that are registered at that time, so they are unguarded when they are
  created before the registration, or after an extension has replaced the whole
  array :literal:`HTTP.handler`. An extension has to add its own key to the
  array instead. The same applies to a client in the container that a project
  creates with a factory of its own or with an expression.
* A client from whose stack code has removed the last handler of the guard with
  :php:`remove('nr/http-guard-terminal')`. It sends without the guard and
  without a report, in enforce mode too. For the client of the container, this
  affects every service of the process.
* A RequestFactory of the Core's own class. Code gets it from
  :php:`new RequestFactory()` and from a subclass of its own at any time, and
  from :php:`GeneralUtility::makeInstance()` with an argument before TYPO3 loads
  HTTP Guard, for example in an :file:`ext_localconf.php`. Only the registered
  handlers guard it. In every mode it sends without the guard before the
  registration, after an extension has replaced the whole array
  :literal:`HTTP.handler`, and always with a client factory that leaves the
  handlers out.
* A class that a project puts in place of the Core's
  :php:`GuzzleClientFactory` in the container. The guard trusts it. When its
  clients leave out the handlers that TYPO3 configures, nothing judges the
  requests of the RequestFactory and of the client in the container, in any
  mode; :literal:`http-guard:doctor` then reports
  :literal:`configuration_invalid`.
* Independent Guzzle clients, external SDKs and direct cURL or socket calls.
* PHP functions that open a URL themselves, such as :php:`file_get_contents()`.
  TYPO3's :php:`GeneralUtility::getUrl()` calls this function for every URL
  whose scheme is not written in lower case, such as :literal:`HTTP://`, and for
  a URL behind a stream wrapper, such as :literal:`compress.zlib://http://`.
  Such a request is neither judged nor logged. Code that receives URLs from
  others calls the RequestFactory instead, which judges every spelling. If no
  extension needs URLs in the file functions of PHP, set
  :literal:`allow_url_fopen = 0` in the PHP configuration, which stops all of
  these requests.
* The request option :literal:`sink` with the URL of another stream wrapper, for
  example :literal:`sftp://` of phpseclib or :literal:`ssh2.sftp://`. Guzzle
  opens it like a file. In enforce mode the guard refuses only FTP URLs there.
* A request-specific Guzzle handler replacing the stack before the first
  middleware entry.
* Incoming PSR-15 middleware and other processing unrelated to outbound HTTP.
* Vault without deliberate integration of the optional adapter patch.

Connections that are not HTTP are covered only when code obtains them from
the connection factory for a configured connection profile; see
:ref:`connections`. Other FTP, SSH and socket code remains outside the guard.

Raw URI information may be lost before PSR-18; see
:ref:`api-raw-uri` for the caller's validation responsibility.
Policy snapshots do not update automatically in existing workers;
see :ref:`operations-changes`. Observe mode, offline diagnostics and
agent review do not substitute for enforcement at the actual transport.

.. _security-alpha:

Alpha acceptance
================

Version 0.2.0 is an alpha for evaluation. The user-authorized alpha
scope requires independent agent review, resolved findings and green
applicable checks; it adds no separate human approval or operator-pilot gate.
Neither activity is claimed completed. Both remain recommendations when
assessing production use. See :ref:`assessment-reconciliation` for exact
assessment dispositions and external publication limits.
