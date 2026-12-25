# Changelog

All notable changes to HTTP Guard for TYPO3 are recorded here.

## [Unreleased]

### Added

- Add bound clients for outbound connections that are not HTTP. Connection profiles under the new `connections` configuration key name scheme, host, port and allowed networks. `ConnectionClientFactoryInterface` creates a file transfer client for `ftp`, `ftpes` and `ftps` and guarded sockets for `tcp`, `tls`, `ssh` and `sftp`. A socket of an `ssh` or `sftp` profile is returned only after the server key reported by the caller's SSH library matched a key pinned in the profile. The clients reuse host normalization, controlled DNS resolution, address classification, operator restrictions, address pinning, the three modes and decision events.
- The data connection of an FTP transfer goes only to the address of the control connection and, in enforce mode, to a port inside `dataPorts` of the profile. A `tls` profile needs its host name as a DNS entry of the certificate; the common name does not count.
- `http-guard:config-check` and `http-guard:doctor` list connection profiles whose review is overdue, and `config-check` counts the profiles.
- Add the `http-guard:connection-check` command, which lists connection profiles and evaluates one without opening a connection.
- Add ADR-0019 and a manual chapter on non-HTTP connections in English and German.
- Say what is wrong when HTTP Guard stops TYPO3 with `configuration_invalid`.
  The message of the exception, which the TYPO3 log contains, names the option
  of the policy and what is expected there, for example "The policy of HTTP
  Guard is invalid: mode must be enforce, observe or disabled", and says where
  the policy is. For an invalid registration it names the handler in
  `HTTP.handler` by its key, the class that replaces the request factory in
  `SYS.Objects`, or the service that another extension defines or decorates.
  `http-guard:config-check`, `http-guard:doctor`, `http-guard:policy-check`
  and `http-guard:connection-check` output the same text as `message` and
  every mistake of the policy as `problems`; `http-guard:legacy-report`
  outputs `message`. Until now every one of these causes had the same message.
  Apart from names of options, profiles, handlers, classes and services, no
  text repeats anything from the configuration.
- Warn about endpoint and connection profiles in `http-guard:config-check` and `http-guard:doctor`: profiles that have expired or expire within the next 30 days, and contradictions, such as an address outside the networks of its profile or a review date after the end of the profile. With `--fail-on-warning`, for all or for named warnings, both commands end with exit code 5 instead of 0 if there is a warning, so that a deployment can stop.
- Print in `http-guard:config-check` where the policy comes from (`policySource`), and warn in `http-guard:config-check` and `http-guard:doctor` about a policy in a place that HTTP Guard does not read, for example `EXTENSIONS.nr_http_guard` or a key with a typing error. Such a policy had no effect, and nothing said so.
- Print a fingerprint of the key for hosts in `http-guard:config-check` (`hostKeyFingerprint`), never the key itself. Servers with different keys log different pseudonyms for the same host, and no command showed it. The manual now says that all servers of a website need the same key.
- List the handlers of a client in the message of the exception when HTTP Guard refuses with `configuration_invalid` to create the client of an endpoint profile or of Public Fetch because of their order, for example because another extension decorates the service `GuzzleClientFactory` of TYPO3 and adds a handler at the end. The message only had the reason code.
- Limit the size and the time of every Public Fetch, in all three modes. The server of a URL that somebody else supplied decided alone how much it sent: 300 KB of compressed data became 300 MB on disk, and an answer could go on without end. A third argument of `fetch()`, `PublicFetchLimits`, sets the largest decompressed body (default 10 MiB), the time for the whole fetch with its name lookups and redirects (30 seconds) and the time to establish a connection (10 seconds). In `enforce` mode, an answer may have 2000 header lines with 256 KiB. An answer that is compressed more than once is refused, because unpacking a few kilobytes of it could take minutes. In the other two modes, Guzzle no longer repeats a Public Fetch on its own when the server breaks off its answer. A fetch that exceeds a limit ends with `PublicFetchLimitException`; a server that does not accept a connection in time causes an exception of Guzzle that implements `Psr\Http\Client\NetworkExceptionInterface`, as an unreachable one does. The setting `HTTP.stream` of TYPO3 no longer applies to a Public Fetch; in `enforce` mode it made the guard refuse every fetch.
- Mark the types of the public API with `@api` and all other classes with `@internal`, and list the public ones in the manual. Nothing said which classes an extension may use. The public interfaces now also name their exceptions.
- Offer every reason code as a constant of `PolicyException`, for example `PolicyException::ADDRESS_FORBIDDEN`, and every category of a failed connection as one of `OutboundConnectionException`, for example `OutboundConnectionException::TIMEOUT`.

Installations without connection profiles are not affected by these profiles
and keep their policy revision. SFTP and SSH run through an SSH library on a
guarded socket; HTTP Guard ships no SSH implementation. No automated test
contacts a real FTP or SSH server; the clients ran by hand against vsftpd
3.0.5 and, with phpseclib 3.0.60, OpenSSH 10.0p2. To return to a release
without connection profiles, remove the `connections` key first: such a
release rejects the configuration.

- Control center: the backend module **HTTP Guard** (System > HTTP Guard, administrators only, TYPO3 13.4 and 14.3) shows what to check first, the policy violations with their causes and a remedy, and the recorded decisions per extension, destination and profile. It covers HTTP requests and the connections of connection profiles. Violations, extensions and destinations have a risk level with its reasons, profiles have a status. Lists can be searched, filtered, sorted and exported as CSV, one variant for Excel. It needs `typo3/cms-backend` and `typo3/cms-fluid`, which stay optional.
- Decision statistics, off by default: after an administrator switched on the extension setting `statisticsEnabled`, every policy decision is counted in hourly, aggregated counters in the new table `tx_nrhttpguard_decision_stat`. No URL, path, header, body or resolved address is stored; destinations follow `logging.hostMode`. In the default configuration, the mode `hash` without a key, no destination is recorded, as in the decision log. The checks of `http-guard:policy-check` and `http-guard:connection-check` are not counted. Counters are bounded per process, per hour and by a retention period of 30 days, separately for allowed decisions and for all other decisions. **Run `vendor/bin/typo3 extension:setup` after installing this version** to create the table. If recording is on without the table, each process that sends a request logs a warning and counts nothing; requests are not affected. If the counters cannot be read, the module and its export say so instead of showing figures of zero.
- Extension settings `statisticsEnabled`, `statisticsRecordDestinations`, `statisticsDeriveDestinationKey`, `statisticsRetentionDays` and `statisticsMaxRowsPerHour`.
- `http-guard:doctor` reports `statistics` with `enabled` and `tableAvailable`.
- Command `http-guard:statistics-prune` to remove counters older than the retention period, or all of them with `--all`. Run it regularly: a request only removes a few expired hours in passing.
- Manual chapter "Control center" in English and German, including what the module cannot know, and ADR-0021.

The control center changes no policy decision, no entry of the decision log and nothing in the security core in `Classes/HttpGuard`. The module only sees requests that pass through the guard; it cannot detect connections that bypass it.

### Security

- Apply the request option `force_ip_resolve` to the approved addresses before the connection is pinned, and refuse the request with `resolution_unverified` when the host has no approved address of the chosen family. The option went to libcurl, which from 7.86.0 to 8.19.0 drops a `CURLOPT_RESOLVE` pin without an address of that family and asks the system resolver instead. When the DNS answer held only the other family, a guarded request could be sent to an address the policy never approved; the check of the connected address refused it only after it was sent, and only when the target answered; it now also covers a connection without an answer. This affects 0.1.0 to 0.1.5 where the option is set, for a request or for every request with `$GLOBALS['TYPO3_CONF_VARS']['HTTP']['force_ip_resolve']`. Observe mode reports such a request as `unverifiable`.
- Judge every redirect response that the installed Guzzle major follows. Guzzle 7 follows each 3xx response with a `Location` header, including 300, 304, 305 and unassigned codes, while the guard boundary judged only 301, 302, 303, 307 and 308. Such a response could leave the request origin, downgrade HTTPS to HTTP or bypass an endpoint profile without redirects. The address policy still applied to the following request. Guzzle 8 follows only those five statuses and was not affected.
- Prepare and send a transfer exactly once when code that runs while the transfer is prepared sends its own guarded request through the same client: a resolver, a decision reporter, a log writer or a request body stream that is read during preparation. The nested request re-entered the waiting transfer, which was then resolved and prepared a second time. With a resolver, a decision reporter or a log writer the transfer could then be sent a second time, also after its first send had finished; a request body stream was read twice, but the transfer was sent once. Nested requests from `on_headers`, `on_trailers`, `progress` and `on_stats` were not affected.
- Count a proxy variable only when the environment of the PHP process itself holds it. Under PHP-FPM the check also saw the variables of the current request, so an empty request variable hid a proxy variable of the process with the same name. PHP-FPM 8.2 from 8.2.17, 8.3 from 8.3.4 and every release from 8.4 on also list an incoming `Proxy` header there as `HTTP_PROXY`. A client that sent this header had every guarded request of its web request refused with `proxy_unsupported`, unless the web server dropped the header. Earlier PHP-FPM releases list a copy of `$_SERVER` or `$_ENV`, from which PHP removes the header, so `HTTP_PROXY` there is always that of the process. FastCGI parameters no longer count as proxy variables. Guzzle still turns `HTTPS_PROXY` and `NO_PROXY` from `$_SERVER` into a proxy option, which the guard refuses, but only for a client whose configuration has no `proxy` key, such as one built by the kernel without that option. TYPO3 passes its setting `HTTP.proxy`, null by default, to each client it creates, and the clients of this extension take it over. With that default the two parameters have no effect: a guarded request that was refused with `proxy_unsupported` when the web server set one of them is now sent without a proxy. `ALL_PROXY` and `http_proxy` as FastCGI parameters, which neither libcurl nor Guzzle reads, are no longer refused for any client.
- Switch the process-wide DNS cache of libcurl off on each native handle. PHP 8.2 and 8.3 without thread safety switch it on for every handle, and libcurl 7.59.x and 7.60.x, which the guard accepts, then kept an address that other curl code of the same process had cached for the host and port instead of the `CURLOPT_RESOLVE` pin. A guarded request could be sent to an address the policy never approved; the check of the connected address refused it only after it was sent. A handle on which the option cannot be set is refused with `transport_unsupported`. libcurl 7.61.0 and later were not affected.
- Refuse a request of the TYPO3 request factory in enforce mode with `configuration_invalid` when the two handlers of the guard are not in place. An extension that replaces the whole array `HTTP.handler` after TYPO3 has booted also removes the handlers of the guard, for example when any extension is activated and every `ext_localconf.php` runs again. Until that request or command ended, requests of the factory were then sent without any policy and without an error, in every release from 0.1.0 to 0.1.5. A request of the factory before the guard is registered while TYPO3 boots is refused as well; it could be sent unguarded. If the code that sends it does not catch the exceptions of Guzzle, TYPO3 does not start. Send such a request after booting; a listener for the `BootCompletedEvent` that sends one needs the entry `after: 'nr-http-guard/register'`. Observe and disabled mode are unchanged.
- Judge every request of the HTTP client that TYPO3 keeps in its container, and refuse it in enforce mode with `configuration_invalid` while the two handlers of the guard are not in place. All services that ask the container for `Psr\Http\Client\ClientInterface` or `GuzzleHttp\ClientInterface` share this client, and it keeps the handlers that are registered when it is created. When something needed it before the guard was registered, such as a service that an `ext_localconf.php` uses, an earlier listener for the `BootCompletedEvent` or a log writer, all its requests were sent without any policy and without an error until the process ended, in every release from 0.1.0 to 0.1.5. The client now looks up the handlers of the guard with each request, and so does every client that a project defines in the container with the client factory of the Core. The other handlers are still those that were registered when the client was created. A request before the registration is refused as well; what the previous entry says about such a request applies here too. Observe and disabled mode still send it. The guard now also gets its logger with the first event instead of during the registration, because TYPO3 creates the log writers together with the logger. Neither this check nor the previous one covers a client that code creates with the client factory of the Core, or one in the container that a project creates with a factory of its own or with an expression.
- Refuse a request with `transport_unsupported` when all its approved addresses are IPv6 addresses and the installed libcurl was built without IPv6 support. Such a libcurl skips these addresses, and a release before 7.78.0 then drops the pin and asks the system resolver instead. A guarded request could be sent to an address the policy never approved; the check of the connected address refused it only after it was sent. This affects 0.1.0 to 0.1.5 with such a build of libcurl.

### Fixed

- Let a refused request fail like an unreachable server for code that catches the exceptions of Guzzle. `PolicyException` now extends `GuzzleHttp\Exception\TransferException`. Before, a refusal passed the error handling of the TYPO3 Core: with a configured error page that the policy refuses, or whose host does not resolve, every missing page answered with status 500 instead of 404; `System > Reports` answered with 500 when `get.typo3.org` did not resolve; and `GeneralUtility::getUrl()` threw instead of returning `false`.
- Guard a request factory that code creates itself with the one argument of the Core's class, as `GeneralUtility::makeInstance(RequestFactory::class, $guzzleClientFactory)` does. Every such call ended with an `ArgumentCountError`, in all three modes; the crawler and powermail contain such calls. When an extension that TYPO3 loads before HTTP Guard had already created a request factory in its `ext_localconf.php`, they got the factory of the Core instead, whose URLs were not checked strictly. When the passed client factory is a class of its own that the container does not use, enforce mode refuses its requests with `configuration_invalid`, because such a class can leave out the handlers of the guard, and observe mode reports `would_deny`.
- Accept a PSR-17 request factory of another package. When an extension pointed the service `Psr\Http\Message\RequestFactoryInterface` to a factory of its own, such as `GuzzleHttp\Psr7\HttpFactory`, TYPO3 did not start: every page and almost every command ended with `configuration_invalid`, in all three modes. Such a factory only creates request objects. A `RequestFactory` of the Core that is not the guarded one is still refused there.
- Send a request that an extension makes in its `ext_localconf.php` in observe and disabled mode, also when TYPO3 loads this extension before HTTP Guard. The TYPO3 request factory refused it with `configuration_invalid`, depending on the order in which TYPO3 loads the extensions. Enforce mode still refuses every request before the guard is registered.
- Run the command `language:update` as a scheduler task. On TYPO3 13.4, and on 14.3 before 14.3.8, it stopped with `configuration_invalid` in all three modes, because the Core boots a second container in the same process for it and the guard refused the handlers of the first one. The guard now recognizes the handlers that the same process registered for the same policy.
- Accept a URL with an anchor, such as `https://www.example.org/page#prices`, in a request, a redirect and `http-guard:policy-check`. The guard refused it with `invalid_target` or `redirect_forbidden`, so the link validator of TYPO3 reported working links as broken. The fragment is not part of the target and never leaves the client. The guard removes it before the check and requests exactly what it checked. `TargetNormalizer::assertRawUri()` still refuses every `#`; the new method `TargetNormalizer::withoutFragment()` returns the part that it accepts.
- Send a request only for the code that made it. TYPO3 creates a client for almost every request, and all of them shared one list of waiting requests. When code dropped the promise of a `requestAsync()` call, for example because an exception left the method before `wait()`, the next guarded request of any other code sent the dropped one as well. Each client now drives only its own requests.
- Resolve the names of all waiting requests before the first of them is sent. The lookup for the second of two parallel requests ran while the first one was already waiting for its answer, so a slow name server let the first request fail with a timeout although its server had answered. A request that a pool adds later still counts against the timeouts of the requests that are running then.
- Accept the option `delay`, which Guzzle's retry middleware sets for every further attempt. No retry worked, because the guard refused the repeated request with `option_forbidden`. The guard resolves and judges a delayed request when it is sent, not when it was planned.
- Accept three options that were refused although they cannot change the route of a request: the setting `allowed_hosts` in a client that an extension builds from the complete `HTTP` settings, the `sink` of the caller during a digest login with Guzzle 8, and `multiplex` with the value `none`.
- Allow the installation next to packages that still need `psr/http-message` 1.1. TYPO3 13.4 and 14.3 accept 1.1 and 2.0, but this package insisted on 2.0, so Composer refused to install it there. CI runs the unit suite with both.
- Follow no redirect when the TYPO3 setting `HTTP.allow_redirects` is `null`, as without the guard. Enforce mode replaced the value by a limit of five redirects.
- Do not call the log writer for each decision on a request that the log writer itself sends, whether it waits for the answer or not. A writer that sends its records over HTTP to a log system that the policy refuses was called again for each refusal, until the limit of log entries per minute was reached; with `logging.allowedSampleRate` set to 1, a writer called itself without end. Such decisions are only counted now, except for one refusal per minute. A decision reporter of your own recognizes them by the new property `nested` of `DecisionEvent`. It receives the events of other requests that are judged while it runs after it has returned. Refusals of the application that happen while the log writer sends a record, for example in a pool of requests, are logged like all others, with the time of the decision.
- Keep the reason of a refusal when a handler between the two handlers of the guard repeats the request, such as retry middleware. The repeated request failed with `grant_invalid` instead of, for example, `address_forbidden`, and caused further events in the decision log.
- Accept the number `1.0` as HTTP version, as Guzzle does. With `HTTP.version` set to this number, every guarded request failed with `option_forbidden`; the text `'1.0'` and the number `1.1` worked.
- Report the refusal of a request whose TYPO3 request factory is no longer the guarded one, for example because an extension has replaced its entry in `SYS.Objects`, as `deny` with `configuration_invalid`. The request failed without an event, in all three modes.
- Report in observe mode every request that enforce mode refuses because of a middleware between the two handlers of the guard: another host, port or scheme (`authority_mismatch`), replaced options or an option reserved for the guard (`grant_invalid`), and a method, body or header that Public Fetch does not permit (`option_forbidden`). Observe mode reported such requests as allowed, or an option as `unverifiable`, so they failed only after the switch to enforce mode. The requests are still sent.
- Report the redirect default of TYPO3 and Guzzle in observe mode only for a request that enforce mode would not send. With `redirects.max` from 1 to 4, every request caused an additional `unverifiable` event with `redirect_forbidden`, although enforce mode lowers that default itself and sends the request. Observe mode now reports only the requests beyond the maximum.
- Report the same reason and the same address class for every order of the addresses in a DNS answer. The check stopped at the first refused address, so the same name was reported once as `private_ipv4` and once as `mixed`, and with an endpoint profile once as `endpoint_mismatch` and once as `address_forbidden`. The decision itself did not depend on the order.
- Complete `typo3 setup` in a new project that already contains this extension. The command stopped with "Outbound HTTP policy: configuration_invalid", in every release from 0.1.0 to 0.1.5 and on TYPO3 13.4 and 14.3, because it completes booting twice in one process and the guard took its own registration for a foreign one. The guard keeps its registration on a repeated boot when both of its handlers are the ones it registered, the policy is unchanged and the other handlers and the request factory are valid; in every other case it still refuses with `configuration_invalid`.
- Report a redirect response that enforce mode refuses as `would_deny` with `redirect_forbidden` in observe mode, and still follow it. Observe mode judged no redirect, so a redirect that left the origin, downgraded HTTPS to HTTP or ignored an endpoint profile without redirects showed up only as allowed requests. Observe mode keeps the redirect defaults of Guzzle and of the TYPO3 Core. Where enforce mode installs a default that follows no redirect, for an endpoint profile without redirects or with `redirects.max: 0`, the redirects that observe mode follows by that default are not reported, nor is the default itself; a request that sets its own redirects is judged. The redirect of a request that the policy refuses or cannot verify is not judged either, as enforce mode would not have sent the request.
- Return a redirect response to the caller unjudged when no redirect is followed because the maximum is 0, as for Public Fetch and, in enforce mode, for clients built by the kernel with `redirects.max: 0`. The boundary refused such a 301, 302, 303, 307 or 308 response with `redirect_forbidden` when the profile forbids redirects or when its `Location` was not a single usable URL, downgraded HTTPS to HTTP or left the origin outside Public Fetch, although Guzzle would not have followed it.
- Settle a transfer that a policy refusal stops before it is sent, such as one refused with `proxy_unsupported`, before the refusal is reported. When the report failed, for example in a caller-supplied clock, the transfer stayed pending and the failure ended the synchronous wait for whichever transfer the caller awaited. A failure of that report no longer leaves the transfer.
- Name each proxy variable once on Windows, where every spelling of a name finds the same variable. The doctor listed one variable under up to three spellings.
- Reject and stop a transfer with a `LogicException` when it is awaited synchronously while one of its `on_headers`, `on_trailers`, `progress` or `on_stats` callbacks is running, instead of looping without progress. This check does not see a second wait on a promise that is already awaited, such as when the caller runs `$promise->wait()` and a callback of that transfer waits for the same promise: the promise library ends every such wait with a `RejectionException`, as before, and the request may still be sent. A wait from a method of a caller-supplied body or sink stream that the native handler calls while it runs is still not detected, nor, on Guzzle 8, a wait from a caller-supplied PSR-17 `response_factory`.
- Stop an awaited transfer when a failure leaves the promise queue during its synchronous wait. The wait threw the failure while the transfer stayed registered with an open native handle until a later tick. With `guzzlehttp/promises` before 2.6.2 and 3.1.2, which Composer still allows, a promise callback that cancels or waits for its own promise causes such a failure, and it ends the transfer that is driven or awaited at that moment, which need not be the one whose callback failed.
- Keep a transfer registered until its cancellation has returned. Previously, when one of its callbacks ran during the cancellation and sent a guarded request, the native handle was released inside the cancellation.
- Report a refusal that the guard raises inside the native handler as `deny`: the check of the connected address after a response, and the refusal of a second native handle when Guzzle repeats a transfer. The request failed with the `PolicyException`, but only its `allow` decision was reported. A `PolicyException` that a callback of the caller throws into a running transfer adds no event of that transfer. Before Guzzle 7.17.5 one from `progress`, a streamed request body or a sink left the native tick, which gave a `deny`. A middleware between the two guard layers that waits synchronously for the request can cause two log events for one refusal, for the check of the resolved address as before.
- Detect a single backslash in a host at the dedicated check. Decisions are unchanged because later validation already rejected such hosts with `invalid_target`.
- Start the diagnostic commands with an invalid policy although another extension needs the `RequestFactory`, `EndpointClientFactoryInterface`, `ConnectionClientFactoryInterface` or `PublicFetchClientInterface` while TYPO3 boots, for example in a listener for `BootCompletedEvent`. The container could not build the service of that extension, so `http-guard:doctor` and `http-guard:config-check` ended with exit code 1 and plain text instead of exit code 3 and JSON. These services are now also built with an invalid policy, and they refuse every request and connection with `configuration_invalid`.
- Let `cache:flush` start with an invalid policy or registration, so that a correction can be put into effect. It stopped after it had removed only a part of the caches. It now flushes all of them, refuses every outbound request, and still ends with exit code 1 and the reason, so that a deployment stops. With an invalid configuration, all other commands still stop, except the diagnostic commands.
- Start the diagnostic commands with an invalid policy also under an abbreviated name that the console accepts, such as `http-guard:doc`, and after `help`. They ended with exit code 1 and the exception instead of the JSON report.
- Print the decision of the mode for every refusal in `http-guard:policy-check`: `would_deny` in observe mode and `unverifiable` for a host name with `--no-dns`, always with mode, profile and policy revision. A refusal before the evaluation, for example of the URL, was printed as `deny` without them. A missing profile stays `deny` in every mode, because no mode creates a client for it, and `message` says that it is missing.
- Name the endpoint or connection profile when a client of a missing or expired profile is refused with `grant_invalid`. The message of the exception did not name it, and the log entry of an expired endpoint profile had no profile ID. The manual now shows how to create a bound client only for its first request, so that a missing or expired profile stops only the request and not every page that TYPO3 creates the service for.
- Name scheme, host and port in the event of every HTTP request whose URL the guard can read. They were missing when the guard refused a redirect, an option, a request that a middleware had changed, an expired endpoint profile, a connection to an address that was not checked or the request factory of TYPO3, so the log did not say which server the request was meant for. The event of a refused redirect names the server that sent it.
- Let `http-guard:doctor` pass the HTTP settings of TYPO3 through the same checks as a request. In `enforce` mode, the command ends with exit code 3 and names the settings with which every request fails, for example `HTTP.debug`, `HTTP.stream`, an unreadable file in `HTTP.verify` or a value of `HTTP.allow_redirects.max` above the limit of the policy. In the other modes it warns about them. The command reported protected requests instead, also with `HTTP.proxy` set to `false`, which Guzzle 8 or HTTP Guard refuses for every request.
- Apply a policy that an `ext_localconf.php` sets after another one has sent a request with the TYPO3 request factory, and likewise the log writers for the decisions of the guard. The early request fixed both until the process ended, so the later settings had no effect and nothing said so.
- Apply the setting `HTTP.force_ip_resolve` of TYPO3 in `http-guard:policy-check`, as every request does. The command printed `allow` for a host without an approved address of that family, although its requests are refused with `resolution_unverified`.
- Refuse a URL with bytes that are not valid UTF-8 with `invalid_target` in `TargetNormalizer::assertRawUri()`. The check accepted it, and creating the URI object from it then failed with an exception of Guzzle whose message contains the URL.
- Resolve names behind traffic managers and content networks, such as `login.microsoftonline.com`, `graph.microsoft.com` and `www.paypal.com`. The resolver asked for A, AAAA and CNAME records of every name in an alias chain and required the answers to agree. These services can name another server in every answer, so their names were refused with `resolution_unverified`, often or every time. The resolver now asks for A and AAAA once each, judges every answer on its own and asks again only for an alias that the answer leaves without an address. As before, every address is checked, one forbidden address or one question without a valid answer refuses the request, and only checked addresses are used for the connection. The longest possible resolution falls from 81 to 54 seconds. An implementation of `DnsQueryInterface` of your own must name the aliases in its answers for A and AAAA, as a name server does.
- Send a DNS question again when its datagram or the answer is lost: after a quarter and after three quarters of the second that each name server has, on the same socket. A single loss cost this second and, with one name server, the request, which was refused with `resolution_unverified`.
- Keep waiting for a DNS answer when a signal arrives that the process handles, such as SIGTERM in a queue worker with `pcntl_async_signals(true)`. The request was refused with `resolution_unverified`.
- Accept an underscore in names inside DNS records, such as an alias to `_edge.provider.example`, and a DNAME record beside the alias that follows from it. Such answers were refused with `resolution_unverified`. The host of a URL must still not contain an underscore.
- Throw an exception of Guzzle in observe and disabled mode when the server redirects a Public Fetch to an invalid URL. With Guzzle 7, `fetch()` ended with an `InvalidArgumentException`, which code for `ClientExceptionInterface` does not catch.

### Changed

- **Breaking:** Code that catches `GuzzleHttp\Exception\GuzzleException` or `TransferException` now also catches a refusal of the policy. To treat a refusal differently, catch `OutboundPolicyExceptionInterface` first. Retry middleware that repeats every `GuzzleException` has to leave it out, because a repeated request is refused again.
- **Breaking:** Public Fetch refuses answers above its new default limits. Code that retrieves larger documents or waits longer has to pass `PublicFetchLimits` to `fetch()`. A class of your own that implements `PublicFetchClientInterface`, such as a test double, needs the new third parameter.
- Give all events that one request causes the same `correlationId` in the decision log, and likewise the events of one file transfer operation or one socket call. Every event had an ID of its own, so nobody could tell that an `allow` and a later refusal of the redirect belong to one request. A redirect that is followed is a request of its own, with an ID of its own.
- Drive only the requests of one client while code waits for one of them. Requests that several clients send with `requestAsync()` no longer progress at the same time; use one client for requests that should run in parallel, as with Guzzle without the guard.
- **Breaking:** Fail a synchronous wait for a transfer from its own preparation, such as from its resolver, decision reporter or log writer or from a request body stream that is read during preparation, with a `LogicException`, and stop the transfer before it is sent. Such a wait prepared the transfer a second time, which could send it twice, and then returned its response or, when the code waited on every call, failed with the `RejectionException` of the promise library. Handle the response in `$promise->then()`, or wait after the resolver, reporter, log writer or body stream has returned; code there that needs an HTTP answer of its own can send a separate guarded request. That request uses the same resolver and reporter, so they must not send another one for it.
- **Breaking:** Judge the requests of a log writer that sends the log entries with the HTTP client of the container. Such a writer often created the client before the guard was registered, so its requests were sent without any policy. In enforce mode a log server in the internal network now needs an endpoint profile, and the writer has to use the bound client of that profile. Such a writer asks for the bound client with the first entry instead of in its constructor, because the client exists only after booting, and it has to catch the exceptions of its requests: TYPO3 passes them on to the code that writes the log entry.
- Wait up to 10 ms for socket activity instead of polling every millisecond when a caller awaits a transfer synchronously and no other transfer of the client is pending at the time the transfer is prepared. Every other transfer keeps the 1 ms poll. The interval is fixed at preparation, so a transfer that a callback starts later is driven up to 10 ms later in each round. While the connection of such an awaited transfer is idle, its `progress` callback runs correspondingly less often.
- Parse each allocated IPv6 prefix once when the address classifier is built, and create the internal native-warning marker only when a native warning occurs.
- Give each view of the policy explorer, the browser simulation on GitHub Pages, an address and a page title of its own, link it to the manual, and build its output without assembling HTML from strings.
- In observe mode, mark the redirect default that enforce mode replaces by one that follows fewer redirects or none: a missing, `true` or Core default `HTTP.allow_redirects`, and the default of kernel-built clients, with `redirects.max` below 5, and the default of the clients of an endpoint profile without redirects. The mark is an additional key in the setting, whose values stay; Guzzle completes it with its defaults, including an `on_redirect` callback of the application, and follows redirects as before.
- **Breaking:** Stop TYPO3 with `configuration_invalid` when the policy changes after an extension has used a service of HTTP Guard, for example when one extension creates an endpoint client in its `ext_localconf.php` and the one of a site package then sets the policy. The decisions followed the policy from before the change, and nothing said so. The message names the cause.
- Restructure and extend the manual, the README and the contribution documents in English and German: developer guide, administrator guide, command, decision event and reason code references, compatibility page, FAQ and glossary. New recipes cover a check with two real requests, the move of an existing Guzzle client to the guard, extensions of other vendors, the rollback and the removal of the extension. The manual lists what differs in versions up to 0.1.5 and names 13.4.34 and 14.3.6 as the first TYPO3 packages that work without Composer. The descriptions for Packagist and the TYPO3 Extension Repository name SSRF protection, and the documentation link of the Composer package leads to docs.typo3.org. The documentation work does not change HTTP protection.

### Removed

- The alias for `Netresearch\HttpGuard\Client\GuardedClientFactory` in the service container. With it, TYPO3 injected this internal class into other extensions. Ask for `EndpointClientFactoryInterface` or `PublicFetchClientInterface` instead.
- `PolicyEngine::hostAllowed()`, `OutboundPolicyEvaluatorInterface` and `GuardedClientFactory::publicClient()`. Nothing used them, and no page of the manual named them. `PolicyEngine::evaluate()` answers the question of the first for a complete request, and `new Psr18Client($factory->createTransport())` is what the last returned.

## [0.1.5] - 2026-12-10

Alpha maintenance release that publishes the company rename and accepts more TYPO3 patch releases.

### Added

- Accept every TYPO3 13.4 release from 13.4.12 and every 14.3 release: Composer requires `typo3/cms-core` `^13.4.12 || ^14.3` and the classic metadata declares `13.4.12-14.3.99`, instead of the floors 13.4.36 and 14.3.8 of the qualified Core releases. Core 13.4.0 to 13.4.11 remain unsupported because their `RequestFactory::request()` lacks the fourth parameter `?string $context`. The runtime check of the Core parent API is unchanged.
- Publish a bilingual policy explorer, a browser simulation of the address rules, through GitHub Pages. It is not part of the extension package.

### Changed

- Name Lufox Digital GmbH, formerly Netresearch DTT GmbH, as author and company in `ext_emconf.php` and `composer.json`, with the contact address typo3@lufox.de in `ext_emconf.php`, the description suffix "- by Lufox" and links to the `lufox-digital` GitHub organization. Package name, PHP namespaces and extension key are unchanged.
- Replace the extension icon and the heading underline of both manual languages with the Lufox design.
- Run the CI test matrix on PHP 8.6 as well, and move the exact CI qualification pins to TYPO3 13.4.40 and 14.3.12 with their Guzzle, Promises and PSR-7 releases, because Composer's advisory blocking refuses the earlier pins.

### Fixed

- Retry the port of the DNS test responder when its TCP bind collides, which made a DNS wire test fail intermittently.

HTTP protection behavior is unchanged. The extension remains an alpha for evaluation.

## [0.1.4] - 2026-10-18

Alpha maintenance release with documentation updates and expanded regression coverage.

### Added

- Add 102 unit test cases covering configuration and policy boundaries, DNS validation and resolver fallback, TYPO3 registration, runtime checks and the transport lifecycle.
- Verify complete DNS-over-TCP responses when length-prefix and payload fragments become readable separately, with a deterministic readiness control.
- Add `.bestpractices.json` with source-backed OpenSSF proposals and explanations for individual criteria.

### Changed

- Make the project test runner executable for direct invocation.
- Align both manual languages with Netresearch cards, teal accents and footer branding; update links to the published manuals while preserving dated publication observations.
- Document four static-analysis false positives at the reviewed TYPO3 initialization calls in development and test fixtures.

HTTP protection behavior and dependency constraints are unchanged. The extension remains an alpha for evaluation.

## [0.1.3] - 2026-10-11

Alpha patch release aligning the installable package contents across delivery routes.

### Fixed

- Exclude the two documentation editor settings from canonical and Git source archives while retaining them in the documentation source, matching TER's package boundary.
- Read only their explicit development-file declarations from an immutable source when verifying that release; retain historical package contents.

## [0.1.2] - 2026-10-11

Alpha maintenance release with stricter input contracts and executable development checks.

### Fixed

- Reject bracketed IPv4/DNS authorities and malformed DNS address records before creating a connection plan.
- Validate configuration, policy data, request options and registration shapes with controlled fail-closed errors.
- Settle and clean up leases when runtime capabilities change or a transfer no longer has its request.
- Keep decision reporting bounded and redacted and preserve request/client/policy isolation.
- Map native coverage reports to measured repository sources and verify release provenance with the supported GitHub CLI options.

### Changed

- Permit Symfony Console 8 alongside 7.4 in compatible dependency graphs.
- Apply the shared TYPO3 extension coding style and separate MIT/GPL source scopes.
- Add executable style, level 10 analysis, architecture, fuzz, policy-performance and whole-file mutation checks, with maintained controls for build and security tooling.
- Keep the active manual, requirements and accepted decisions under Documentation, tests under Tests and support tools under Build. Preserve original specifications, obsolete runs and the nr-vault reference overlay in immutable Git history.
- Restore all fourteen original numbered ADRs in English and German, retaining their rationale, alternatives, consequences and evidence IDs. Record the accepted single-extension, public RequestFactory, controlled DNS wire and single-use cURL decisions as ADR-0015 through ADR-0018, with explicit relationships to the historical proposals.
- Include an English manual and its German localization in the single extension package. Default protection still applies to the registered TYPO3 RequestFactory path; Vault and unrelated clients require explicit integration.

This entry describes source changes. It does not assert a completed human security review, operator pilot, enterprise certification, OpenSSF badge level or hosted-manual publication. Recorded verification results retain their own sources and scopes.

## [0.1.1] - 2026-10-09

Alpha release with the same HTTP protection as 0.1.0.

### Fixed

- Run the shared DCO check only for pull requests or merge groups. The CI gate requires its success there and permits only that check to be skipped on main pushes or manual runs; PHP, documentation and workflow lint must still succeed. The original 0.1.0 tag remains unchanged. Its release was blocked before artifact and TER publication because the PR-only DCO workflow was invoked on main.

## [0.1.0] - 2026-10-09

Initial alpha for evaluation, distributed as one complete TYPO3 extension.

### Added

- One installable TYPO3 extension containing the HTTP policy kernel, controlled transport, typed clients and offline diagnostics.
- Automatic default SSRF protection for existing calls through TYPO3's registered RequestFactory, blocking private, loopback, cloud metadata and special-purpose destinations, including URLs from users, imports and external payloads.
- Explicit endpoint binding and public fetch behavior, complete DNS/address validation and per-attempt authorization.
- Genuine Composer and classic TYPO3 installation fixtures, isolated wire counters, targeted security mutations and a qualification ledger.
- An English extension manual with a separate German localization.
- Repository verification and security workflows, dependency update configuration and contributor/security guidance.
- Floating native CI checks for the latest compatible Core 13/14 and Guzzle 7/8 graphs, including weekly scheduled runs.
- Publication through the maintained Netresearch release and TER workflows, with matching package content, signed artifacts and provenance; documentation registration uses the official TYPO3 webhook.

### Changed

- Packaging combines the original kernel and TYPO3 integration while retaining both public PHP namespaces and the kernel's MIT attribution.
- Production dependencies use semantic ranges with security/API minima: Core `^13.4.36 || ^14.3.8`, PHP `^8.2`, Guzzle `^7.15.2 || ^8.2`, Promises `^2.5.1 || ^3.0.2`, and PSR-7 `^2.13.0 || ^3.1`. Compatible patches and minors require no new extension release.
- Runtime checks validate the actual Core parent API and SDK capabilities. Each lease uses a public single-use cURL factory to prevent hidden native retries from bypassing authorization.

### Production qualification

Independent human security review and a representative operator pilot remain outstanding for production acceptance. This alpha publication does not establish enterprise certification or SLSA level 3. The release workflow verifies artifacts and publication separately; registering the documentation webhook does not by itself confirm that an online manual has been approved and rendered.

[Unreleased]: https://github.com/lufox-digital/typo3_http_guard/compare/v0.1.5...HEAD
[0.1.5]: https://github.com/lufox-digital/typo3_http_guard/compare/v0.1.4...v0.1.5
[0.1.4]: https://github.com/lufox-digital/typo3_http_guard/compare/v0.1.3...v0.1.4
[0.1.3]: https://github.com/lufox-digital/typo3_http_guard/compare/v0.1.2...v0.1.3
[0.1.2]: https://github.com/lufox-digital/typo3_http_guard/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/lufox-digital/typo3_http_guard/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/lufox-digital/typo3_http_guard/tree/v0.1.0
