.. _admin-pitfalls:

=======================
Pitfalls and checklists
=======================

This chapter collects the points that cause most surprises when HTTP
Guard is operated, grouped by topic, and ends with checklists for the
go-live, for policy changes and for updates. Every statement describes
the behavior in :literal:`enforce` mode, the default, unless it names
another mode. The table in :ref:`configuration-mode` lists what
:literal:`observe` and :literal:`disabled` do differently.

.. contents:: On this page
    :local:

.. _admin-pitfalls-deployment:

Activation and deployment
=========================

**The extension enforces immediately.** Without configuration the mode
is :literal:`enforce`. Requests to internal systems that worked before
fail from the first request after activation. Test on a staging system
first or deploy an observe policy together with the extension; see
:ref:`admin-setup`.

**An invalid policy stops TYPO3.** An unknown key, a wrong type or a
non-canonical network makes the frontend, the backend and almost every
command fail with :literal:`configuration_invalid`. :literal:`typo3 list`,
:literal:`cache:flush` and the five diagnostic commands of HTTP Guard still
start. The diagnostic commands name the faulty option;
:ref:`configuration-recovery` describes the way back. Run
:literal:`http-guard:config-check` in the deployment pipeline before the
release receives traffic.

**Other RequestFactory replacements conflict.** An XCLASS or a second
service decoration of TYPO3's :php:`RequestFactory`, and a non-callable
entry in :literal:`HTTP.handler`, also end in
:literal:`configuration_invalid`. Check this when another extension
changes TYPO3's HTTP client. Both errors stop TYPO3 in every mode, also in
:literal:`observe` and :literal:`disabled`.

**Exit code 2 is not a success.** :literal:`http-guard:doctor` returns
exit code 2 in the modes :literal:`observe` and :literal:`disabled`. A
production pipeline must treat every exit code other than zero as a
failure.

.. _admin-pitfalls-network:

Network environment
===================

**Proxies are not supported.** A non-empty proxy variable
(:literal:`HTTP_PROXY`, :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY`,
:literal:`NO_PROXY`, in any letter case) in the environment of the PHP
process or a value in TYPO3's :literal:`HTTP.proxy` setting makes every
guarded request fail with :literal:`proxy_unsupported`. An installation
that reaches the internet only through a forward proxy cannot use HTTP
Guard in :literal:`enforce` mode.

Only variables of the PHP process itself count. Under PHP-FPM a client's
:literal:`Proxy` request header, which reaches PHP as the FastCGI
parameter :literal:`HTTP_PROXY`, therefore has no effect. Under plain CGI
every request header is a variable of the process; there the web server
has to drop the :literal:`Proxy` header, or any client can make the
guarded requests of its own PHP request fail. Versions up to 0.1.5 count
that parameter under PHP-FPM as well: PHP-FPM 8.2 from 8.2.17, 8.3 from
8.3.4 and every release from 8.4 on pass it on. For these versions set it
to an empty value in the web server, for example with
:literal:`fastcgi_param HTTP_PROXY "";` in nginx. See
:ref:`security-proxy`.

**The guard has its own DNS resolver.** It reads the name servers from
:file:`/etc/resolv.conf` and needs one to three numeric name server
entries that answer on port 53 with UDP and TCP. It does not read
:file:`/etc/hosts`, does not use the name service switch of the
operating system and does not apply search domains. A short name such as
:literal:`printer` therefore ends in :literal:`resolution_unverified`.
:literal:`localhost` ends the same way, or in
:literal:`address_forbidden` when the DNS server answers it with a
loopback address. Use fully qualified names, or define the name in
:literal:`resolver.staticHosts`.

**Every address of a DNS answer counts.** If a name resolves to a public
and an internal address at the same time, the request is denied with
:literal:`address_forbidden`. This affects split DNS setups in which the
same name has internal and external records.

**Requests of TYPO3 itself can end at a redirect.** In :literal:`enforce` mode
the dashboard widgets with TYPO3 news show an error, and the Core update of an
installation without Composer fails, because typo3.org redirects to another
host. :ref:`faq-typo3-news` shows the way out.

**Timeouts are TYPO3's.** Except for
:ref:`Public Fetch <api-public-fetch-limits>`, HTTP Guard limits neither the
duration nor the size of an HTTP response. TYPO3's default for
:literal:`HTTP.timeout` is :literal:`0`, which means no limit. Set a finite
value.

.. _admin-pitfalls-coverage:

Coverage
========

**Of all HTTP clients, only TYPO3's is guarded.** Requests through
:php:`RequestFactory`, through clients of TYPO3's
:php:`GuzzleClientFactory`, through bound clients and through Public
Fetch are evaluated. A client that code creates itself with
:php:`new \GuzzleHttp\Client()`, direct cURL calls, PHP stream functions
such as :php:`file_get_contents()`, SOAP clients and libraries with
their own transport bypass the guard without any event.

**getUrl() is guarded only with a lower-case scheme.** TYPO3's
:php:`GeneralUtility::getUrl()` sends a URL that begins with :literal:`http` or
:literal:`https` in lower-case letters through :php:`RequestFactory`. It passes
any other spelling, such as :literal:`HTTP://`, and a URL behind a stream
wrapper, such as :literal:`compress.zlib://http://`, to
:php:`file_get_contents()`, which sends the request without the guard and
without an event. Code that receives URLs from others should call
:php:`RequestFactory`: it evaluates every spelling. If no extension needs URLs
in PHP's file functions, set :literal:`allow_url_fopen` to :literal:`0` in the
PHP configuration. This closes the gap for all of these functions.

**Other protocols only with a connection profile.** FTP, FTPS, SFTP, SSH,
TCP and TLS connections are checked when code opens them with the clients
from :ref:`connections`. HTTP Guard neither finds nor blocks FTP, SSH or
socket code that does not use these clients. Connections for e-mail,
databases, LDAP or Redis are not covered. Versions up to 0.1.5 have no
connection profiles.

**A request option can replace the handler stack.** With Guzzle 7, code
that passes its own :literal:`handler` request option sends the request
without the guard. Guzzle 8 rejects this option. Search project code for
this option when the installation uses Guzzle 7.

**A new handler list removes the guard.** Register project middlewares
under their own key in :file:`ext_localconf.php` or in
:file:`config/system/additional.php`. Never assign a new array to
:literal:`HTTP.handler` later, for example in :file:`ext_tables.php`: that
removes the guard. A client that code creates afterwards with TYPO3's
:php:`GuzzleClientFactory` sends unchecked and without an event. In
:literal:`enforce` mode all other clients of TYPO3 refuse their requests with
:literal:`configuration_invalid`. In the modes :literal:`observe` and
:literal:`disabled`, :php:`RequestFactory` and the HTTP client of the container
send unchecked as well; mode :literal:`observe` reports each of these requests
as :literal:`would_deny` with :literal:`configuration_invalid`. Bound clients,
Public Fetch and clients that code created before with
:php:`GuzzleClientFactory` refuse their requests there too. In versions up to
0.1.5, :php:`RequestFactory` sends unchecked in :literal:`enforce` mode too.

**A handler that is added too late stops the requests.** An extension that adds
its handler to :literal:`HTTP.handler` only after TYPO3 has booted, for example
in :file:`ext_tables.php` or in an event listener, puts it behind the last
handler of the guard. All clients of TYPO3 then refuse their requests with
:literal:`configuration_invalid`. Only the HTTP client of the container still
sends in the modes :literal:`observe` and :literal:`disabled`, unchecked; mode
:literal:`observe` reports that. The extension has to add the handler in its
:file:`ext_localconf.php`.

:literal:`http-guard:doctor` reports both cases with
:literal:`configuration_invalid` and exit code 3 when they also occur on the
command line. The box in the :ref:`control-center` shows them when they occur in
requests of the backend. Neither sees a change that is made only in the
frontend. The message of the exception, for example in the TYPO3 log, then names
the cause. Where a request is sent and only reported, search the extensions for
:literal:`['HTTP']['handler']`.

Close these gaps with network measures: egress filtering on the host or
the network, and no route from the web server to systems it does not
need. See :ref:`security-coverage`.

.. _admin-pitfalls-processes:

Processes, servers and caches
=============================

**A policy lives as long as its PHP process.** Web requests read the
policy at every request. Long-running workers and commands keep the
policy with which they started and keep applying it without any error.
A removed profile stays usable there, and a new
:literal:`deniedCidrs` entry has no effect, until the process restarts.
Restart workers after every policy change. To find stale workers,
compare the :literal:`policyRevision` in their events with the output
of :literal:`http-guard:doctor`; see :ref:`admin-auditing-revision`.

**OPcache can hide a change.** OPcache checks the timestamps of the files
only every few seconds, so web requests use a changed :file:`additional.php`
with a short delay. If it is configured not to check them at all, the change
only takes effect after PHP-FPM was reloaded.

**Every server has its own policy.** Compare the
:literal:`policyRevision` of all servers after a deployment; see
:ref:`admin-auditing-revision`. Also compare the
:literal:`hostKeyFingerprint` that :literal:`http-guard:config-check` prints:
servers with different keys log different pseudonyms for the same host.

**The command line is not the web server.** The diagnostic commands
describe the process in which they run. Proxy variables, the HMAC key,
:file:`/etc/resolv.conf` and the installed cURL can differ between the
command line and PHP-FPM, especially in containers. PHP-FPM, for
example, removes the variables of its service from the processes of a
pool unless the pool passes them on; see :ref:`admin-setup-hmac`.
Verify the web context with a real request through the application.

**configuration:show HTTP stops with an error.** This command of TYPO3 14.3
(EXT:lowlevel) cannot print the handlers of the guard and ends with "Objects are
not supported", as with every registered Guzzle middleware. Ask for a single
setting instead, for example :literal:`configuration:show HTTP/timeout`.

.. _admin-pitfalls-profiles:

Profiles and dates
==================

**A profile alone changes nothing.** Only a client that was bound to the
profile can use it. Existing :php:`RequestFactory` calls to the same
target stay denied until the code uses the bound client.

**A profile permits the whole origin.** Paths and query strings are not
restricted. Every path of the service on that address and port is
reachable with the permitted methods.

:literal:`expiresAt` **is a hard stop.** From that moment the integration
fails with :literal:`grant_invalid`. In :literal:`observe` mode the request is
still sent. Only its event, :literal:`would_deny` with :literal:`grant_invalid`,
the warnings of :literal:`http-guard:config-check` and
:literal:`http-guard:doctor` and the :ref:`control-center` then announce the
stop. Plan the review before the date: from 30 days before, the commands and the
control center point to the expiry; see :ref:`operations-warnings`.

:literal:`reviewAfter` **only warns.** An overdue review is visible in the
:ref:`control-center` and in the output of the commands: under
:literal:`warnings` of :literal:`http-guard:doctor` and
:literal:`http-guard:config-check`, for a connection profile also as
:literal:`reviewOverdue` of :literal:`http-guard:connection-check`. No request
is blocked and no event is logged. A scheduled job with
:literal:`--fail-on-warning` can report both the expiry and the overdue review.

**Static hosts become outdated.** The connection goes to the address in
:literal:`resolver.staticHosts`, whatever DNS says. When the target
moves, the entry must change too; otherwise requests fail or reach the
system that now uses the old address. In :literal:`observe` mode only
the evaluation uses the entry: the event names :literal:`static` as
:literal:`resolverSource`, but the connection follows the operating
system's resolver. Whether the static address is reachable therefore
shows only in :literal:`enforce` mode.

.. _admin-pitfalls-logging:

Logging
=======

**The default log drops allowed decisions.** TYPO3's default writer
starts at the level :literal:`warning`; allowed decisions have the level
:literal:`info`. Without a writer for the component, usage data is not
recorded, whatever the sample rate.

**A component writer replaces the global one.** With the routing example
from :ref:`admin-auditing-routing`, decision events no longer appear in
the general TYPO3 log file. Point the monitoring to the new file.

**No key, no host.** With :literal:`hostMode` :literal:`hash` and no
readable key, events contain no :literal:`host` field. The analysis by
host is then impossible afterwards. :literal:`http-guard:config-check` then
prints :literal:`"hostKeyFingerprint":null`.

**The rate limit is per process.** Under PHP-FPM a process handles one web
request at a time and the limit starts anew with each web request. It
bounds the events of one web request or worker, not the total log volume of
a busy site. Limit the volume in the log system as well.

**Sampling everything is expensive.** With
:literal:`logging.allowedSampleRate` :literal:`1` every outbound request
writes a log line. Use this value for the observation phase only.

.. _admin-pitfalls-checklist:

Go-live checklist
=================

1.  The inventory of outbound connections is complete and every internal
    integration has an owner; see :ref:`admin-setup-inventory`.
2.  The policy is in version control and was reviewed by a second
    person.
3.  :literal:`mode` is :literal:`enforce` and
    :literal:`tls.requireVerification` is :literal:`true`, or the
    deviation is documented.
4.  Every profile has the narrowest network, only the methods in use, a
    :literal:`purpose`, an :literal:`owner` and a
    :literal:`reviewAfter` date.
5.  No proxy variables exist in the environment of PHP-FPM and the
    command line, and :literal:`HTTP.proxy` is not set.
6.  :literal:`HTTP.timeout` has a finite value.
7.  :literal:`http-guard:config-check --fail-on-warning` returns exit code 0,
    or somebody has assessed the warnings that remain.
8.  :literal:`http-guard:doctor` returns exit code 0 and
    :literal:`"protected":true` on every server.
9.  A public request, a bound internal request and a forbidden request
    behave as expected through the web application.
10. Decision events arrive in the log system, contain a
    :literal:`host` field and carry the same
    :literal:`policyRevision` on all servers. The
    :literal:`hostKeyFingerprint` is the same as well.
11. An alert on denials exists and somebody receives it.
12. Egress filtering covers the connections that HTTP Guard cannot see.
13. The rollback is described and was tried on staging; see
    :ref:`operations-rollback`.
14. If the :ref:`control-center` records, :literal:`http-guard:doctor` reports
    :literal:`"tableAvailable":true`, :literal:`http-guard:statistics-prune`
    runs every day, and the privacy documentation names the counters; see
    :ref:`control-center-privacy`.

.. _operations-changes:
.. _admin-pitfalls-change-checklist:

Checklist for every policy change
=================================

1.  Change the policy in version control and have it reviewed.
2.  Run :literal:`http-guard:config-check` in the pipeline, with
    :literal:`--fail-on-warning=<warning>` for every warning that must stop a
    deployment.
3.  Evaluate new or changed profiles with
    :literal:`http-guard:policy-check <url> --endpoint <profile-id>`.
    The command tests :literal:`GET` only; a profile without
    :literal:`GET` answers with :literal:`endpoint_mismatch` and needs a
    request on the staging system instead. Evaluate a connection profile with
    :literal:`http-guard:connection-check <profile-id>`.
4.  Deploy, rebuild the caches and restart PHP-FPM and all workers.
5.  Compare the :literal:`policyRevision` of all servers.
6.  Watch the denials for the following hours.

To withdraw a permission at once, also stop the affected workers or block the
network path: a transfer that is already running is not interrupted.

.. _admin-pitfalls-update-checklist:

Checklist for extension updates
===============================

1.  Read the changelog; see :ref:`changelog`. A release can change the
    address rules, the defaults or the supported versions.
2.  Update on staging: in a Composer project with
    :literal:`composer update netresearch/nr-http-guard`, in a classic
    installation in the Extension Manager, from the TER or by uploading
    the new archive with the option :guilabel:`Overwrite`. Then reload
    PHP-FPM, flush all caches and run :literal:`http-guard:config-check`,
    :literal:`http-guard:doctor` and :literal:`extension:setup`;
    :ref:`installation-update` explains the order. In a classic
    installation the guard judges as the former version did until the flush.
    The constraint :literal:`^0.2` permits 0.2.x releases only.
3.  Expect a new :literal:`policyRevision` when the address rules
    changed, even with an unchanged policy.
4.  Repeat the three test requests of the go-live checklist.
5.  Update production in the same order and restart all workers.
6.  For a rollback, restore the extension, the dependency lock and the
    policy together; see :ref:`operations-rollback`.
