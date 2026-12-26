.. _changelog:

=========
Changelog
=========

.. _changelog-unreleased:

Unreleased
==========

After an update without Composer, reload PHP-FPM, flush all caches and then run
:literal:`extension:setup`, which creates the table of the
:ref:`control-center`; :ref:`installation-update` names all steps. Until the
flush the site keeps running with the service container of the former release,
and the guard judges as that release did. On the way back to a version without
the control center, the website and the backend answer with HTTP 500 until the
flush. The command :literal:`cache:flush` and the Install Tool still work then.

On the 8.x line of Guzzle, Composer installs 8.5.5 or later. Guzzle 8.0.0 to
8.5.4 can send a request to another host or port than an application has read
from the URI of another PSR-7 library
(`GHSA-2g6w-c7gx-fxj8 <https://github.com/advisories/GHSA-2g6w-c7gx-fxj8>`_).
The guard is not bypassed, because it judges the finished request, but a check
of the application itself is. Without Composer, an update of TYPO3 to 13.4.42 or
14.3.14 brings a corrected Guzzle. See :ref:`installation-requirements`.

Enforce mode refuses a URL in the request options :literal:`verify`,
:literal:`cert` and :literal:`ssl_key` and an FTP URL in :literal:`sink` with
:literal:`option_forbidden`. To look at such a file, PHP logs in to the server
of an :literal:`ftp://` URL, and nothing had judged that server. An extension
that takes one of these options from foreign input could reach an internal
server that way. No such URL ever worked there: libcurl reads certificates from
local files only, and Guzzle cannot write to an FTP server.

Guarded sockets open on 32-bit PHP. :php:`openSocket()` and
:php:`openSshSocket()` failed there with a :php:`TypeError` before the first
connection attempt.

The command :literal:`language:update` runs as a scheduler task. On TYPO3 13.4,
and on 14.3 before 14.3.8, it stopped with :literal:`configuration_invalid`,
because the Core boots a second container in the same process for it and the
guard refused the handlers of the first one. The guard recognizes the handlers
that the same process registered for the same policy.

A URL with an anchor, such as
:literal:`https://www.example.org/page#prices`, is accepted in a request, a
redirect and :literal:`http-guard:policy-check`. The guard refused it, so the
link validator of TYPO3 reported working links as broken. The fragment is not
part of the target: the guard removes it before the check and requests exactly
what it checked. :php:`TargetNormalizer::assertRawUri()` still refuses every
:literal:`#`; the new method :php:`TargetNormalizer::withoutFragment()` returns
the part that it accepts. See :ref:`api-raw-uri`.

Each client sends only its own requests. TYPO3 creates a client for almost
every request, and all of them shared one list of waiting requests. When code
dropped the promise of a :php:`requestAsync()` call, for example because an
exception left the method before :php:`wait()`, the next guarded request of any
other code sent the dropped one as well. Requests that several clients send
with :php:`requestAsync()` no longer progress at the same time; use one client
for requests that should run in parallel. See :ref:`api-concurrency`.

The names of all waiting requests are resolved before the first of them is
sent. The lookup for the second of two parallel requests ran while the first
one was already waiting for its answer, so a slow name server let the first
request fail with a timeout, although its server had answered.

The guard accepts four options that it refused before. Guzzle's retry middleware
sets :literal:`delay` for every further attempt, so no retry worked; a delayed
request is resolved and judged when it is sent. The setting
:literal:`allowed_hosts` in a client that an extension builds from the complete
:literal:`HTTP` settings, the :literal:`sink` of the caller during a digest
login with Guzzle 8 and :literal:`multiplex` with the value :literal:`none`
cannot change the route of a request. See :ref:`api-sdk-options`.

The package can be installed next to packages that still need
:literal:`psr/http-message` 1.1, as TYPO3 13.4 and 14.3 permit. It insisted on
version 2.0 before, so Composer refused the installation.

The log writers are not called for each decision on a request that a log writer
sends while it writes an event of the guard, whether it waits for the answer or
not. Such decisions are only counted, except for one refusal per minute. Every
entry about a refusal caused a second one when the policy refused the log
server. When the guard cannot tell whose request it is, because a promise
callback gets a value made from the answer, such as a token, it logs a refusal
once a minute for each server and reason. A decision reporter of your own
recognizes the requests of the log writer by the new property :php:`nested` of
:php:`DecisionEvent`. See :ref:`api-nested-requests-send`.

A refusal of the application is logged also while a log writer sends an entry,
for example in a pool of requests. The log missed it when a promise callback
started the request to the server named in that entry and the policy refused it
for the same reason. See :ref:`api-nested-requests-send`.

The number :php:`1.0` is accepted as HTTP version, as with Guzzle alone. With
:literal:`HTTP.version` set to it, :php:`send()`, :php:`sendRequest()`, bound
clients and Public Fetch failed with :literal:`option_forbidden`.

All events that one request causes carry the same correlation ID in the
decision log. So do the events of one file transfer operation or one socket
call. Every event had an ID of its own, so nobody could tell that an
:literal:`allow` and a later refusal of the redirect belong to one request. See
:ref:`operations-logging`.

:php:`PolicyEngine::hostAllowed()`,
:php:`OutboundPolicyEvaluatorInterface` and
:php:`GuardedClientFactory::publicClient()` are removed. Nothing in this package
used them, and no page of this manual named them. The historical reference patch
for nr-vault calls the first; see :ref:`api-vault`.

Observe mode reports every request that enforce mode refuses because of a
middleware between the two handlers of the guard: another host, port or scheme
(:literal:`authority_mismatch`), replaced options or an option reserved for the
guard (:literal:`grant_invalid`), and a method, body or header that Public
Fetch does not permit (:literal:`option_forbidden`). It reported such requests
as allowed before, or an option as :literal:`unverifiable`, so they failed only
after the switch to enforce mode. The requests are still sent. See
:ref:`operations-logging`.

With :literal:`redirects.max` from 1 to 4, observe mode reports only the
requests beyond that maximum. Before, every request caused an additional
:literal:`unverifiable` event with :literal:`redirect_forbidden`, although
enforce mode lowers the default of TYPO3 and Guzzle itself and sends the
request. See :ref:`security-redirects`.

The reported reason and address class are the same for every order of the
addresses in a DNS answer. The check stopped at the first refused address, so
the same name was reported once as :literal:`private_ipv4` and once as
:literal:`mixed`, and with an endpoint profile once as
:literal:`endpoint_mismatch` and once as :literal:`address_forbidden`. The
decision itself did not depend on the order.

When a server breaks off its answer within the headers, this no longer counts as
a refusal. Guzzle before 7.17.3 and 8.6.3 repeats such a request itself. The
guard permits one attempt for each decision, so in enforce mode it failed with
:literal:`transport_unsupported`, although the policy allows the server. It now
fails with an exception of Guzzle that names this cause, as it does with a newer
Guzzle, and is still sent once. In observe and disabled mode, Guzzle repeats it
as before.

Names behind traffic managers and content networks now resolve, such as
:literal:`login.microsoftonline.com`, :literal:`graph.microsoft.com` and
:literal:`www.paypal.com`. The resolver asked for A, AAAA and CNAME records of
every name in an alias chain and required the answers to agree. These services
can name another server in every answer, so their names were refused with
:literal:`resolution_unverified`, often or every time. The resolver now asks
for A and AAAA once each, judges every answer on its own and asks again only
for an alias that the answer leaves without an address. As before, every
address is checked, one forbidden address or one question without a valid
answer refuses the request, and only checked addresses are used for the
connection. The longest possible resolution falls from 81 to 54 seconds. An
implementation of :php:`DnsQueryInterface` of your own must name the aliases
in its answers for A and AAAA, as a name server does.

A DNS question is sent again when its datagram or the answer is lost: after a
quarter and after three quarters of the second that each name server has, on
the same socket. A single loss cost this second and, with one name server, the
request. A signal that the process handles, such as SIGTERM in a queue worker
with :php:`pcntl_async_signals(true)`, no longer ends the wait for a DNS
answer. Names inside DNS records may contain an underscore, such as an alias
to :literal:`_edge.provider.example`, and a DNAME record is accepted beside
the alias that follows from it. The signal and such answers had the request
refused with :literal:`resolution_unverified`. The host of a URL must still
not contain an underscore. See :ref:`security-dns`.

The diagnostic commands start with an invalid policy although another extension
needs the :literal:`RequestFactory`,
:literal:`EndpointClientFactoryInterface`,
:literal:`ConnectionClientFactoryInterface` or
:literal:`PublicFetchClientInterface` while TYPO3 boots, for example in a
listener for :literal:`BootCompletedEvent`. The container could not build the
service of that extension, so :literal:`http-guard:doctor` and
:literal:`http-guard:config-check` ended with exit code 1 and plain text
instead of exit code 3 and JSON. These services are now also built with an
invalid policy, and they refuse every request and connection with
:literal:`configuration_invalid`.

When HTTP Guard stops TYPO3 with :literal:`configuration_invalid`, the message
of the exception says what is wrong. It names the option of the policy and
what is expected there, and where the policy is. For an invalid registration
it names the handler in :literal:`HTTP.handler` by its key, the class that
replaces the request factory in :literal:`SYS.Objects`, or the service that
another extension defines or decorates. The diagnostic commands output the
same text as :literal:`message` and, except for
:literal:`http-guard:legacy-report`, every mistake of the policy as
:literal:`problems`. Until now every one of these causes had the same message.
Apart from names of options, profiles, handlers, classes and services, no text
repeats anything from the configuration. See
:ref:`operations-invalid-configuration`.

A request that an extension sends in its :file:`ext_localconf.php` with the
:php:`RequestFactory` of TYPO3 no longer fixes the policy, nor the log writers
for the decisions of the guard, until the process ends. Settings that a later
file made had no effect, and nothing said so. When an extension uses a service of
HTTP Guard that early, such as a connection client, and the policy changes
afterwards, TYPO3 stops with :literal:`configuration_invalid`. **This is a
breaking change:** the decisions followed the policy from before the change. See
:ref:`configuration`.

Observe mode reports a request that an extension sends before the guard is
registered, for example in its :file:`ext_localconf.php`, as
:literal:`would_deny` with :literal:`configuration_invalid`. Enforce mode
refuses such a request of the :php:`RequestFactory` or of the HTTP client of the
container, and nothing in observe mode announced that. See
:ref:`security-coverage`.

The command :literal:`cache:flush` starts with an invalid policy or
registration, so that a correction can be put into effect. It stopped after it
had removed only a part of the caches. It now flushes all of them, refuses
every outbound request, and still ends with exit code 1 and the reason, so
that a deployment stops. With an invalid configuration, all other commands
still stop, except the diagnostic commands. See
:ref:`operations-recovery`.

The diagnostic commands start with an invalid policy also under an abbreviated
name that the console accepts, such as :literal:`http-guard:doc`, and after
:literal:`help`. They ended with exit code 1 and the exception instead of the
JSON report.

:literal:`http-guard:policy-check` prints the decision of the mode for every
refusal: :literal:`would_deny` in observe mode and :literal:`unverifiable` for a
host name with :literal:`--no-dns`, always with mode, profile and policy
revision. A refusal before the evaluation, for example of the URL, was printed
as :literal:`deny` without them. A missing profile stays :literal:`deny` in
every mode, because no mode creates a client for it, and :literal:`message` says
that it is missing. With :literal:`--no-dns`, a missing or expired profile now
leads to :literal:`grant_invalid` and exit code 2 also if only DNS can resolve
the host; that was :literal:`resolution_unverified` with exit code 4.

:literal:`http-guard:config-check` and :literal:`http-guard:doctor` warn about
endpoint and connection profiles: profiles that have expired or expire within
the next 30 days, and contradictions, such as an address outside the networks of
its profile or a review date after the end of the profile. With
:literal:`--fail-on-warning`, for all or for named warnings, both commands end
with exit code 5 instead of 0 if there is a warning, so that a deployment can
stop. See :ref:`operations-warnings`.

When a client of a missing or expired endpoint or connection profile is refused
with :literal:`grant_invalid`, the message of the exception names the profile.
The log entry of an expired endpoint profile names it as well; it had no profile
ID. :ref:`developer-howto-several` shows how to create a bound client only for
its first request, so that a missing or expired profile stops only the request
and not every page that TYPO3 creates the service for.

The event of every HTTP request names scheme, host and port if the guard can
read the URL. They were missing when the guard refused a redirect, an option, a
request that a middleware had changed, an expired endpoint profile, a connection
to an address that was not checked or the request factory of TYPO3. The event of
a refused redirect names the server that sent it. See :ref:`operations-logging`.

:literal:`http-guard:config-check` prints in :literal:`policySource` where the
policy comes from. This command and :literal:`http-guard:doctor` warn about a
policy in a place that HTTP Guard does not read, for example
:literal:`EXTENSIONS.nr_http_guard` or a key with a typing error. Such a policy
had no effect, and nothing said so.

:literal:`http-guard:config-check` prints a fingerprint of the key for hosts as
:literal:`hostKeyFingerprint`, never the key itself. Servers with different keys
log different pseudonyms for the same host, and no command showed it. All
servers of a website need the same key, see :ref:`configuration-logging`.

:literal:`http-guard:doctor` passes the HTTP settings of TYPO3 through the same
checks as a request. In :literal:`enforce` mode, the command ends with exit code
3 and names the settings with which every request fails, for example
:literal:`HTTP.debug`, :literal:`HTTP.stream`, an unreadable file in
:literal:`HTTP.verify` or a value of :literal:`HTTP.allow_redirects.max` above
the limit of the policy. In the other modes it warns about them. The command
reported protected requests instead, also with :literal:`HTTP.proxy` set to
:literal:`false`, which Guzzle 8 or HTTP Guard refuses for every request; this
value now leads to exit code 3 in every mode. See
:ref:`operations-http-settings`.

When HTTP Guard refuses with :literal:`configuration_invalid` to create the
client of an endpoint profile or of Public Fetch because of the order of its
handlers, the message of the exception lists these handlers. This happens, for
example, if another extension decorates the service
:literal:`GuzzleClientFactory` of TYPO3 and adds a handler at the end. The
message only had the reason code.

Every Public Fetch has limits for size and time, in all three modes. The server
of a URL that somebody else supplied decided alone how much it sent: 300 KB of
compressed data became 300 MB on disk, and an answer could go on without end. By
default, the body may have 10 MiB after it was decompressed, the fetch with its
name lookups and redirects may take 30 seconds, and establishing a connection
may take 10 seconds. In :literal:`enforce` mode, an answer may have 2000 header
lines with 256 KiB. An answer that is compressed more than once is refused,
because unpacking a few kilobytes of it could take minutes; in the other modes,
that needs Guzzle 7.17.4 or 8.6.4, because a server can hide it from an older
version. A fetch that exceeds a limit ends with
:php:`PublicFetchLimitException`; a server that does not accept a connection in
time causes an exception of Guzzle that implements
:php:`Psr\Http\Client\NetworkExceptionInterface`, as an unreachable one does.
**This is a breaking change:** code that retrieves larger documents or waits
longer has to pass :php:`PublicFetchLimits` to :php:`fetch()`, and a class of
your own that implements :php:`PublicFetchClientInterface`, such as a test
double, needs the new third parameter. See :ref:`api-public-fetch-limits`.

The setting :literal:`HTTP.stream` of TYPO3 no longer applies to a Public Fetch.
In :literal:`enforce` mode it made the guard refuse every fetch.

In :literal:`observe` and :literal:`disabled` mode, a redirect to an invalid URL
ends a Public Fetch with an exception of Guzzle, and in every mode an answer
does that cannot be stored, for example because the disk is full. With Guzzle 7,
it was an :php:`InvalidArgumentException` or a :php:`RuntimeException`, which
code for :php:`ClientExceptionInterface` does not catch.

The code marks the types of the public API with :php:`@api` and all other
classes with :php:`@internal`. Nothing said which classes an extension may use.
:php:`PolicyException` has a constant for each reason code, and
:php:`OutboundConnectionException` one for each category. The service
container no longer injects the internal classes :php:`GuardedClientFactory` and
:php:`GuardedConnectionFactory` into other extensions. Instead of the first, ask
for :php:`EndpointClientFactoryInterface` or
:php:`PublicFetchClientInterface`, and instead of the second for
:php:`ConnectionClientFactoryInterface`. See :ref:`api-stability`.

:php:`TargetNormalizer::assertRawUri()` refuses a URL with bytes that are not
valid UTF-8. It accepted such a URL, and creating the URI object from it then
failed with an exception of Guzzle whose message contains the URL. See
:ref:`api-raw-uri`.

Downloads and directory lists over :literal:`ftps` work with libcurl before
7.63.0, for example on RHEL 8. In 0.2.0, each of them ended with
:literal:`transfer_failed` when the server was vsftpd or ProFTPD in its default
setting, because this libcurl does not resume a session in TLS 1.3. These
operations use TLS 1.2 there now. See
:ref:`connections-operations-requirements`.

A file that the server refuses over :literal:`ftps` or :literal:`ftpes` is
reported as :literal:`remote_not_found` or :literal:`remote_denied` also when
the server closes the data connection together with its refusal, as ProFTPD
does. With libcurl 7.87.0 or later, 0.2.0 reported the download of a missing
file as :literal:`tls_failed`, and a refused upload or a directory list refused
with the code 550 as :literal:`transfer_failed`. See
:ref:`connections-operations-failures`.

The timeout of a file transfer holds when the server sends the lines of a reply
without end. With libcurl before 8.6.0, such a server could hold the client in
0.2.0 for as long as it sent, at full processor load.

The command :literal:`http-guard:doctor` reports a service container that comes
from the files of 0.2.0 or earlier, with :literal:`protected: false` and
:literal:`configuration_invalid`. After an update from 0.1.5 without Composer,
0.2.0 could answer :literal:`protected: true` until the flush although nothing
judged the requests of the HTTP client in the container. This state also stayed
after the flush when PHP-FPM built the new container from PHP files that OPcache
still held. :ref:`installation-update` names the order of the steps after an
update.

Another package may take over the service
:php:`Psr\Http\Message\RequestFactoryInterface` with a PSR-17 factory of its
own. Until now TYPO3 did not start then: every page and almost every command
ended with :literal:`configuration_invalid`, in all three modes, although such a
factory only creates request objects. See :ref:`adr-0016-decision`.

When the TYPO3 setting :literal:`HTTP.allow_redirects` is :php:`null`, no
redirect is followed, as without the guard. Enforce mode replaced the value by a
limit of five redirects.

The manual and the repository documents were restructured and extended in
English and German. New chapters are a developer guide with recipes, testing
and troubleshooting, an administrator guide with rollout, secure
configuration, auditing, pitfalls and incident response, references for
commands, decision events and compatibility, a FAQ and a glossary. The option,
endpoint profile and reason code references were rewritten from the code. New
recipes cover a check with two real requests, the move of an existing Guzzle
client to the guard, extensions of other vendors, the rollback and the removal
of the extension. :ref:`security-versions` lists what differs in versions up
to 0.2.0. :ref:`compatibility-constraints` names 13.4.34 and 14.3.6 as the
first TYPO3 packages that work without Composer. The descriptions for
Packagist and the TYPO3 Extension Repository name SSRF protection, and the
documentation link of the Composer package leads to docs.typo3.org. The
documentation work does not change HTTP protection.

.. _changelog-unreleased-control-center:

Control center
--------------

The backend module :guilabel:`HTTP Guard` shows administrators how the guard
decided on outbound HTTP requests and on the connections of connection profiles:
what to check first, the policy violations with their causes and a remedy, and
the figures per extension, destination and profile. Violations, extensions and
destinations have a risk level with its reasons, profiles have a status. Lists
can be searched, filtered and sorted and exported as CSV files, one of them for
Excel. The module needs TYPO3 13.4 or 14.3 with the optional packages
:literal:`typo3/cms-backend` and :literal:`typo3/cms-fluid`. See
:ref:`control-center`.

Recording is off by default. After an administrator switched on the extension
setting :literal:`statisticsEnabled`, every policy decision is counted in
hourly, aggregated counters in the new table
:literal:`tx_nrhttpguard_decision_stat`. No URL, path, header, body or resolved
address is stored; destinations follow :literal:`logging.hostMode`. In the
default configuration, the mode :literal:`hash` without a key, no destination is
recorded, as in the decision log. The counters are bounded per process, per hour
and by a retention period of 30 days, separately for allowed decisions and for
all other decisions. **Run** :literal:`vendor/bin/typo3 extension:setup` **after
installing this version**: it creates the table. If recording is on without the
table, each process that sends a request logs a warning and counts nothing;
requests are not affected. If the counters cannot be read, the module and its
export say so instead of showing figures of zero. Also run
:literal:`http-guard:statistics-prune` daily.

New are the extension settings :literal:`statisticsEnabled`,
:literal:`statisticsRecordDestinations`,
:literal:`statisticsDeriveDestinationKey`,
:literal:`statisticsRetentionDays` and
:literal:`statisticsMaxRowsPerHour`, the command
:literal:`http-guard:statistics-prune`, which removes expired counters or,
with :literal:`--all`, all of them, and :ref:`adr-0021`. The output of
:literal:`http-guard:doctor` has the new entry :literal:`statistics` with
:literal:`enabled` and :literal:`tableAvailable`.

The control center changes no policy decision, no entry of the decision log and
nothing in the security core. The module only sees requests that pass through
the guard; it cannot detect connections that bypass it.

.. _changelog-020:

Version 0.2.0 (2026-12-26)
==========================

This release closes ways around the policy and binds FTP, FTPS and socket
connections through connection profiles. It contains breaking changes, which
are marked below. Unless a paragraph names a narrower range, the ways around the
policy that it describes affect every release from 0.1.0 to 0.1.5. The extension
remains an alpha for evaluation.

A Composer project with a constraint such as :literal:`^0.1` does not get this
version, and :literal:`composer update` does not say so. Run
:literal:`composer require netresearch/nr-http-guard:^0.2`. After an update
without Composer, flush all caches at once. Until then TYPO3 keeps the service
container of the former release, and the guard judges the HTTP client in the
container only as that release did. See :ref:`installation-update`.

A refused request now fails like an unreachable server for code that catches
the exceptions of Guzzle, because :php:`PolicyException` extends
:php:`GuzzleHttp\Exception\TransferException`. Before, a refusal passed the
error handling of the TYPO3 Core. With a configured error page that the policy
refuses, or whose host does not resolve, every missing page answered with
status 500 instead of 404. The reports module answered with 500 when
:literal:`get.typo3.org` did not resolve, and
:php:`GeneralUtility::getUrl()` threw instead of returning :php:`false`. This
change is breaking for code that catches :php:`GuzzleException` or
:php:`TransferException` and expects no refusal there. See
:ref:`api-errors`.

A request factory that code creates itself with the one argument of the Core's
class is guarded as well. Every such call ended with an
:php:`ArgumentCountError`, in all three modes; the extensions crawler and
powermail contain such calls. When an extension that TYPO3 loads before HTTP
Guard had already created a request factory in its :file:`ext_localconf.php`,
such calls got the factory of the Core instead, whose URLs were not checked
strictly and which sent without any policy when an extension had replaced the
array :literal:`HTTP.handler` or when the passed client factory left out the
handlers of the guard. This affects 0.1.0 to 0.1.5. See :ref:`api-core`.

In observe and disabled mode the TYPO3 request factory sends a request that an
extension makes in its :file:`ext_localconf.php`, also when TYPO3 loads this
extension before HTTP Guard. It refused such a request with
:literal:`configuration_invalid`, depending on the order in which TYPO3 loads
the extensions. In enforce mode the factory now refuses it in either order; up
to 0.1.5 it sent it without any policy when TYPO3 loaded the extension after
HTTP Guard. A request factory that code creates with an argument before TYPO3
loads HTTP Guard is the class of the Core. It sends without the guard until the
handlers of the guard are registered, and later when another extension has
replaced the array :literal:`HTTP.handler` or when its client factory leaves
the handlers out. See :ref:`security-coverage`.

A call of :php:`forEndpoint()` or :php:`fetch()` that comes before the guard is
registered no longer fixes the policy, for example a call from a log writer that
gets an entry while TYPO3 loads the :file:`ext_localconf.php` files. The guard
refused such a call before, too, but it kept the policy and the log writers of
that moment: what an :file:`ext_localconf.php` set afterwards had no effect
until the process ended.

TYPO3 also starts when a log writer for the decisions of the guard cannot be
created, for example because its log file belongs to another user. Every web
request and almost every command ended with that error, in every mode and in
every release from 0.1.0 to 0.1.5, because the guard created the log writers
while TYPO3 booted. They are now created for the first entry. While that fails,
the guard judges every request as usual but logs none of its decisions, and no
message says so: check after each change of the log configuration that a refusal
leaves an entry.

A refusal keeps its reason when a handler between the two handlers of the guard
repeats the request, such as retry middleware. The repeated request failed with
:literal:`grant_invalid` before and caused further events.

A request whose TYPO3 request factory is no longer the guarded one, for example
because an extension has replaced its entry in :literal:`SYS.Objects`, is still
refused in all three modes. The decision log now names it, as :literal:`deny`
with :literal:`configuration_invalid`.

The command :literal:`typo3 setup` completes in a new project that already
contains this extension. It stopped with :literal:`configuration_invalid`, in
every release from 0.1.0 to 0.1.5 and on TYPO3 13.4 and 14.3, because it
completes booting twice in one process and the guard took its own registration
for a foreign one. The guard keeps its registration on a repeated boot when
both of its handlers are the ones it registered, the policy is unchanged and
the other handlers and the request factory are valid. In every other case it
still refuses with :literal:`configuration_invalid`.

The guard boundary judges every redirect response that the installed Guzzle
major follows. Guzzle 7 follows each 3xx response with a Location header,
including 300, 304, 305 and unassigned codes, while the boundary judged only
301, 302, 303, 307 and 308. Such a response could leave the request origin,
downgrade HTTPS to HTTP or bypass an endpoint profile without redirects. The
address policy still applied to the following request. Guzzle 8 follows only
those five statuses and was not affected. When no redirect is followed because
the maximum is 0, as for Public Fetch and, in enforce mode, for clients built
by the kernel with :literal:`redirects.max` 0, the caller receives the
redirect response unjudged; previously the boundary refused such a 301, 302,
303, 307 or 308 response with :literal:`redirect_forbidden` when the profile
forbids redirects or when its Location was not a single usable URL,
downgraded HTTPS to HTTP or left the origin outside Public Fetch, although
Guzzle would not have followed it. In observe mode the boundary reports a
redirect response that enforce mode refuses as :literal:`would_deny` with
:literal:`redirect_forbidden` and leaves following to Guzzle; previously
observe mode judged no redirect, so such a redirect showed up only as allowed
requests. Observe mode keeps the redirect defaults of Guzzle and of the TYPO3
Core. Where enforce mode installs a default that follows no redirect, for an
endpoint profile without redirects or with :literal:`redirects.max` 0,
observe mode marks that default with an additional key, keeps its values and
follows as before; the redirects it follows by that default
are not reported, nor is the default itself. A request that sets its own
redirects is judged. The redirect of a request whose target the policy
refuses or cannot verify is not judged either, as enforce mode would not have sent the
request. See :ref:`security-redirects`.

Code that runs while a transfer is prepared may send its own guarded request
through the same client: a resolver, a decision reporter, a log writer or a
request body stream that is read during preparation. The waiting transfer is
prepared and sent exactly once; previously the nested request re-entered it,
so it was resolved and prepared a second time. With a resolver, a decision
reporter or a log writer it could then be sent a second time, also after its
first send had finished; a request body stream was read twice, but the
transfer was sent once. Nested requests from :literal:`on_headers`,
:literal:`on_trailers`, :literal:`progress` and :literal:`on_stats` were not
affected. A transfer that is awaited synchronously while one of its
:literal:`on_headers`, :literal:`on_trailers`, :literal:`progress` or
:literal:`on_stats` callbacks is running is rejected with a
:php:`LogicException` and stopped instead of looping without progress. A
synchronous wait from its own preparation now fails the same way, and the
transfer is never sent. **This is a breaking change:** such a wait prepared the
transfer a second time, which could send it twice, and then returned its
response or, when the code waited on every call, failed with the
:php:`RejectionException` of the promise library. Handle the response in
:php:`$promise->then()`, or wait after the resolver, reporter, log writer or
body stream has returned; code there that needs an HTTP answer of its own can
send a separate guarded request. That request uses the same resolver and
reporter, so they must not send another one for it. A second wait on a promise that is already
awaited is outside this check: when the caller runs :php:`$promise->wait()` and
code inside that transfer waits for the same promise, the promise library ends
every such wait with a :php:`RejectionException`, as before, and the request
may still be sent. A wait from a method of a
caller-supplied body or sink stream that the native handler calls while it
runs is still not detected, nor, on Guzzle 8, a wait from a caller-supplied
PSR-17 :literal:`response_factory`; a request body that is read while the
transfer is prepared is covered.
A transfer stays registered until its cancellation has returned; previously,
when one of its callbacks ran during the cancellation and sent a guarded
request, the native handle was released inside the cancellation. When a
failure leaves the promise queue during a synchronous wait, the awaited
transfer is stopped; previously the wait threw the failure while the
transfer stayed registered with an open native handle until a later tick.
With :literal:`guzzlehttp/promises` before 2.6.2 and 3.1.2, which Composer
still allows, a promise callback that cancels or waits for its own promise
causes such a failure, and it ends the transfer that is driven or awaited at
that moment, which need not be the one whose callback failed. See
:ref:`api-nested-requests`.

A refusal that the guard raises inside the native handler is reported as
:literal:`deny`: the check of the connected address after a response, and the
refusal of a second native handle when Guzzle repeats a transfer. The request
failed with the :php:`PolicyException`, but only its :literal:`allow` decision
was reported. A :php:`PolicyException` that a callback of the caller throws
into a running transfer adds no event of that transfer. Before Guzzle 7.17.5
one from :literal:`progress`, a streamed request body or a sink left the native
tick, which gave a :literal:`deny`. A middleware between the two guard layers that waits
synchronously for the request can cause two log events for one refusal, for
the check of the resolved address as before.
A transfer that a policy refusal stops before it is sent,
such as one refused with :literal:`proxy_unsupported`, is settled before the
refusal is reported. When that report failed, for example in a
caller-supplied clock, the transfer stayed pending and the failure ended the
synchronous wait for whichever transfer the caller awaited. See
:ref:`operations-reasons`.

The request option :literal:`force_ip_resolve` selects among the approved
addresses before the connection is pinned. When the host has no approved address
of the chosen family, the request is refused with
:literal:`resolution_unverified`. This also holds for an IP address in the URL.
Depending on the libcurl version, such a request went to an approved address of
the other family before. The option went to libcurl, which from 7.86.0 to 8.19.0 drops a :literal:`CURLOPT_RESOLVE` pin without an address of that
family and asks the system resolver instead. When the DNS answer held only the
other family, a guarded request could be sent to an address the policy never
approved; the check of the connected address refused it only after it was sent,
and only when the target answered. It now also covers a transfer without a
response when libcurl names the address. This affects 0.1.0 to 0.1.5 where the
option is set, for a request or for every request with
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['force_ip_resolve']`. Observe mode
reports such a request as :literal:`unverifiable`. See :ref:`security-attempt`.

A request whose approved addresses are all IPv6 addresses is refused with
:literal:`transport_unsupported` when the installed libcurl was built without
IPv6 support. Such a libcurl skips these addresses, and a release before 7.78.0
then drops the pin and asks the system resolver instead. A guarded request could
be sent to an address the policy never approved; the check of the connected
address refused it only after it was sent. This affects 0.1.0 to 0.1.5 with such
a build of libcurl; the range comes from reading the code, not from a test with
such a build. See :ref:`security-attempt`.

Each native handle switches the process-wide DNS cache of libcurl off. PHP
8.2 and 8.3 without thread safety switch it on for every handle, and libcurl
7.59.x and 7.60.x, which the guard accepts, then dropped the
:literal:`CURLOPT_RESOLVE` pin when the cache already held an entry for the
host and port from an earlier curl request of the same process, with or
without the guard. The connection used the address of an earlier guarded
request, or libcurl asked the system resolver. A guarded request could be
sent to an address the policy never approved; the check of the connected address
refused it only after it was sent. A handle on which the option cannot be set
is refused with :literal:`transport_unsupported`. libcurl 7.61.0 and later
were not affected. See :ref:`security-attempt`.

In enforce mode the TYPO3 request factory refuses a request with
:literal:`configuration_invalid` when the two handlers of the guard are not in
place. An extension that replaces the whole array :literal:`HTTP.handler` after
TYPO3 has booted also removes the handlers of the guard, for example when any
extension is activated and every :file:`ext_localconf.php` runs again. Until
that request or command ended, requests of the factory were then sent without
any policy and without an error, in every release from 0.1.0 to 0.1.5. A request
of the factory before the guard is registered while TYPO3 boots is refused as
well; it could be sent unguarded. **This is a breaking change:** if the code
that sends it catches neither :php:`GuzzleException` nor
:php:`TransferException`, TYPO3 does not start. :php:`ConnectException` and
:php:`RequestException`, which code commonly catches for an unreachable server,
do not cover a refusal. Send such a request after booting; a listener for the
:php:`BootCompletedEvent` that sends one needs the entry
:literal:`after: 'nr-http-guard/register'`. Observe and disabled mode send all
these requests; once TYPO3 has booted, observe mode reports a request without
the handlers of the guard as :literal:`would_deny` with
:literal:`configuration_invalid`. As before, the factory refuses its requests in
every mode when an extension adds a handler before or behind those of the guard
after booting. See :ref:`security-coverage`.

Every request of the HTTP client that TYPO3 keeps in its container is judged. In
enforce mode it is refused with :literal:`configuration_invalid` while the two
handlers of the guard are not in place. All services that ask the container for
:php:`Psr\Http\Client\ClientInterface` or :php:`GuzzleHttp\ClientInterface`
share this client, and it keeps the handlers that are registered when it is
created. When something needed it before the guard was registered, such as a
service that an :file:`ext_localconf.php` uses, an earlier listener for the
:php:`BootCompletedEvent` or a log writer, all its requests were sent without
any policy and without an error until the process ended, in every release from
0.1.0 to 0.1.5. The client now looks up the handlers of the guard with each
request, and so does every client that a project defines in the container with
the client factory of the Core. The other handlers are still those that were
registered when the client was created. A request before the registration is
refused as well; what the previous paragraph says about such a request applies
here too. Observe and disabled mode send a request without the handlers of the
guard, and once TYPO3 has booted, observe mode reports it as well. The guard now
also gets its logger with the first event instead of during the registration,
because TYPO3 creates the log writers together with the logger. Neither this
check nor the previous one covers a client that code creates with the client
factory of the Core, a request factory from :php:`new RequestFactory()` or of an
own subclass, one that code creates with an argument before TYPO3 loads HTTP
Guard, a client in the container that a project creates with a factory of its
own or with an expression, or the clients of a class that a project puts in
place of the client factory of the Core. See :ref:`security-coverage`.

The requests of a log writer that sends the log entries with the HTTP client of
the container are judged as well. **This is a breaking change:** such a writer
often created the client before the guard was registered, so its requests were
sent without any policy. In enforce mode a log server in the internal network
now needs an endpoint profile, and the writer has to use the bound client of
that profile. Each entry waits for the log server, and the client takes its time
limits only from :literal:`HTTP.timeout` and :literal:`HTTP.connect_timeout`:
without a short limit, a log server that does not answer can stop the website.
The guard logs its decisions about the requests of a writer too. It calls the
log writers of TYPO3 only once more for such a request, whether or not the
writer waits for the answer; up to 0.1.5 one refusal caused up to 60 entries
when the policy refused the log server, and an endless chain when the guard also
logged the permitted requests (:literal:`logging.allowedSampleRate` 1). A
request that the writer sends later, such as from a promise callback or at the
end of the web request, counts as one of the application. While the writer sends
an entry, the log misses a refusal when a promise callback of the application
starts a request to the server and port that the entry names, and the policy
refuses it for the same reason; the request is refused and counted. See
:ref:`api-nested-requests-send`.

A proxy variable counts only when the environment of the PHP process itself
holds it. Under PHP-FPM the check also saw the variables of the current
request, so an empty request variable hid a proxy variable of the process with
the same name. PHP-FPM 8.2 from 8.2.17, 8.3 from 8.3.4 and every release from
8.4 on also list an incoming :literal:`Proxy` header there as
:literal:`HTTP_PROXY`. A client that sent this header had every guarded
request of its web request refused with :literal:`proxy_unsupported`, unless
the web server dropped the header. Earlier PHP-FPM releases list a copy of
:php:`$_SERVER` or :php:`$_ENV`, from which PHP removes the header, so
:literal:`HTTP_PROXY` there is always that of the process. FastCGI parameters
no longer count as proxy variables. Guzzle still turns :literal:`HTTPS_PROXY`
and :literal:`NO_PROXY` from :php:`$_SERVER` into a proxy option, which the
guard refuses, but only for a client whose configuration has no
:literal:`proxy` key, such as one built by the kernel without that option.
TYPO3 passes its setting :literal:`HTTP.proxy`, null by default, to each
client it creates, and the clients of this extension take it over. With that
default the two parameters have no effect: a guarded request that was refused
with :literal:`proxy_unsupported` when the web server set one of them is now
sent without a proxy. :literal:`ALL_PROXY` and :literal:`http_proxy` as
FastCGI parameters, which neither libcurl nor Guzzle reads, are no longer
refused for any client. On Windows, where every spelling of a name finds the
same variable, the doctor names each proxy variable once instead of under up
to three spellings. See :ref:`security-proxy`.

A transfer that its caller awaits synchronously waits up to 10 ms for socket
activity instead of polling every millisecond, provided that no other transfer
of the client is pending when it is prepared. Every other transfer keeps the
1 ms poll. The interval is fixed at preparation, so a transfer that a callback
starts later is driven up to 10 ms later in each round. While the connection
of such an awaited transfer is idle, its :literal:`progress` callback runs
correspondingly less often. The address classifier parses each allocated IPv6
prefix once, and the internal native-warning marker is created only when a
native warning occurs. A single backslash in a host is detected at the
dedicated check; decisions are unchanged because later validation already
rejected such hosts.

Public Fetch names the current release line in its :literal:`User-Agent`,
:literal:`HTTP-Guard-PublicFetch/0.2`. The operator of a server may have a rule
for the former value :literal:`HTTP-Guard-PublicFetch/0.1`.

:literal:`http-guard:doctor` reports :literal:`configuration_invalid`, with
exit code 3, when a project has put a class of its own in place of the client
factory of the Core and its clients leave out the handlers of the guard. Nothing
judges the requests of the TYPO3 request factory and of the client in the
container then, but the doctor answered with :literal:`protected: true`. It
reports the same when Guzzle refuses the HTTP settings of TYPO3, such as a
malformed :literal:`base_uri`, and creates no client: every request then fails.

:literal:`http-guard:policy-check` applies the setting
:literal:`HTTP.force_ip_resolve` of TYPO3, as every request does. The command
printed :literal:`allow` for a host without an approved address of that family,
although its requests are refused with :literal:`resolution_unverified`.

.. _changelog-020-connections:

Bound non-HTTP connections
--------------------------

Connection profiles under the new :literal:`connections` configuration key
bind outbound connections that are not HTTP to the address policy.
:php:`ConnectionClientFactoryInterface` creates a file transfer client for
:literal:`ftp`, :literal:`ftpes` and :literal:`ftps` and guarded sockets for
:literal:`tcp`, :literal:`tls`, :literal:`ssh` and :literal:`sftp`. A socket
of an :literal:`ssh` or :literal:`sftp` profile is returned only after the
server key reported by the caller's SSH library matched a key pinned in the
profile. The clients reuse host normalization, controlled DNS resolution,
address classification, operator restrictions, address pinning, the three
modes and decision events. :literal:`http-guard:connection-check` lists the
profiles and evaluates one without opening a connection.

The data connection of an FTP transfer goes only to the address of the
control connection and, in enforce mode, to a port inside
:literal:`dataPorts` of the profile.
A :literal:`tls` profile needs its host name as a DNS entry of the
certificate; the common name does not count.
:literal:`http-guard:config-check` and :literal:`http-guard:doctor` list
connection profiles whose review is overdue, and :literal:`config-check`
counts the profiles.

Without connection profiles this feature changes neither the behavior nor the
policy revision of an installation. SFTP and SSH run through an SSH library on a guarded socket; HTTP
Guard ships no SSH implementation. No automated test contacts a real FTP or
SSH server; the clients ran by hand against vsftpd 3.0.5 and, with phpseclib
3.0.60, OpenSSH 10.0p2. To return to a release without connection profiles,
remove the :literal:`connections` key first: such a release rejects the
configuration. See
:ref:`connections` and :ref:`adr-0019`.

.. _changelog-015:

Version 0.1.5 (2026-12-09)
==========================

This alpha maintenance release publishes the company rename and accepts more
TYPO3 patch releases. HTTP protection behavior is unchanged.

The extension now supports every TYPO3 13.4 release from 13.4.12 and every
14.3 release: Composer requires ``typo3/cms-core`` ``^13.4.12 || ^14.3`` and
the classic metadata declares ``13.4.12-14.3.99``. Core 13.4.0 to 13.4.11
remain unsupported because their ``RequestFactory::request()`` lacks the
fourth parameter ``?string $context``. The runtime check of the Core parent
API is unchanged.

Lufox Digital GmbH, formerly Netresearch DTT GmbH, is named as author and
company in ``ext_emconf.php`` and ``composer.json``, with the contact address
typo3@lufox.de in ``ext_emconf.php`` and links to the ``lufox-digital`` GitHub
organisation. Package name, PHP namespaces and extension key are unchanged.
The extension icon and the heading underline of both manual languages follow
the Lufox design.

CI runs the test matrix on PHP 8.6 as well and qualifies TYPO3 13.4.40 and
14.3.12 with their Guzzle, Promises and PSR-7 releases. A DNS wire test retries
the responder port when its TCP bind collides. A bilingual policy explorer is
published through GitHub Pages; it is not part of the extension package.

.. _changelog-014:

Version 0.1.4 (2026-10-18)
==========================

This alpha maintenance release updates documentation and adds 102 unit test
cases for configuration and policy boundaries, DNS validation and resolver
fallback, TYPO3 registration, runtime checks and the transport lifecycle.
HTTP protection behavior and dependency constraints are unchanged.

A deterministic test verifies complete DNS-over-TCP responses when length-prefix
and payload fragments become readable separately within the existing deadline.
The project test runner is executable for direct invocation.

Both manual languages use Netresearch cards, teal accents and footer branding.
Links point to the published manuals; dated publication observations remain
available. The repository now includes :file:`.bestpractices.json` with
source-backed OpenSSF proposals and explanations for individual criteria.
Four static-analysis false positives are documented at the reviewed TYPO3
initialization calls in development and test fixtures.

.. _changelog-013:

Version 0.1.3 (2026-10-11)
==========================

This alpha patch aligns the canonical build and Git source archives with TER's
package boundary. The two documentation editor configuration files remain in
the repository and are excluded from installable archives.

Immutable source verification reads only their two explicit development-file
declarations as data. Historical releases retain their recorded package contents.

.. _changelog-012:

Version 0.1.2 (2026-10-11)
==========================

This alpha maintenance release tightens malformed input handling and the
transfer lifecycle. It rejects bracketed IPv4/DNS authorities and invalid
resolver records before connection planning, validates configuration and
transport options, and settles leases that lose a request or supported runtime.
Reporting remains bounded and redacted.

Development uses shared style, level 10 static analysis, architecture,
fuzz, policy-performance and whole-file mutation checks. Coverage reports use
measured repository paths; release verification uses supported provenance
options. Symfony Console 8 is permitted alongside 7.4 in compatible graphs.

All fourteen original numbered architecture proposals are restored in full
in English and German under :ref:`adr-index`. ADR-0015 through ADR-0018 record
the accepted package, public RequestFactory, controlled DNS wire and single-use
cURL choices and their relationships to those historical proposals. Their
restoration does not change runtime behavior or turn specified tests into runs.

Current requirements and decisions live in this manual, tests in Tests and
support tools in Build. Original drafts, obsolete runs and the foreign Vault
reference overlay remain in immutable Git history. The extension remains one
package with its embedded security core and English/German manual; the registered
RequestFactory path receives default protection without a Vault migration.

Version 0.1.1 (2026-10-09)
==========================

Corrected the shared DCO workflow's event selection for pull requests and main
pushes. Its recorded published artifacts and verification are described under
:ref:`release-provenance`.

Version 0.1.0 (2026-10-09)
==========================

Initial alpha source with the embedded security core, TYPO3 integration,
endpoint clients, controlled native transport and offline diagnostics.
The first tag's publisher was blocked before artifacts and TER publication;
version 0.1.1 retained the protection behavior and corrected that workflow.

The repository's `complete changelog
<https://github.com/lufox-digital/typo3_http_guard/blob/main/CHANGELOG.md>`_
keeps the original entries. Verification counts apply to their recorded source,
not automatically to a later version. Alpha status does not establish human
security review, an operator pilot, certification or external manual approval.
