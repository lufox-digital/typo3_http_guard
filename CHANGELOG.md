# Changelog

All notable changes to HTTP Guard for TYPO3 are recorded here.

## [Unreleased]

### Security

- Require Guzzle `^8.5.5` on the 8.x line in Composer projects. Guzzle 8.0.0 to 8.5.4 can send a request to another host or port than an application has read from the URI of another PSR-7 library ([GHSA-2g6w-c7gx-fxj8](https://github.com/advisories/GHSA-2g6w-c7gx-fxj8)). The guard is not bypassed, because it judges the host and port of the finished request. A check that an application makes itself is exposed. Without Composer, TYPO3 supplies Guzzle, and the runtime still accepts it from 8.2.0 on, because the archives of TYPO3 13.4.36 and 14.3.8 contain that version. An update of TYPO3 to 13.4.42 or 14.3.14 brings Guzzle 8.6.0.
- Refuse a URL in the request options `verify`, `cert` and `ssl_key` and an FTP URL in `sink` in enforce mode with `option_forbidden`. To look at such a file, PHP logs in to the server of an `ftp://` URL, and nothing had judged that server. An extension that takes one of these options from foreign input could reach an internal server that way. No such URL ever worked there: libcurl reads certificates from local files only, and Guzzle cannot write to an FTP server.

### Fixed

- Run the command `language:update` as a scheduler task. On TYPO3 13.4, and on 14.3 before 14.3.8, it stopped with `configuration_invalid` in all three modes, because the Core boots a second container in the same process for it and the guard refused the handlers of the first one. The guard now recognizes the handlers that the same process registered for the same policy.
- Accept a URL with an anchor, such as `https://www.example.org/page#prices`, in a request, a redirect and `http-guard:policy-check`. The guard refused it with `invalid_target` or `redirect_forbidden`, so the link validator of TYPO3 reported working links as broken. The fragment is not part of the target and never leaves the client. The guard removes it before the check and requests exactly what it checked. `TargetNormalizer::assertRawUri()` still refuses every `#`; the new method `TargetNormalizer::withoutFragment()` returns the part that it accepts.
- Send a request only for the code that made it. TYPO3 creates a client for almost every request, and all of them shared one list of waiting requests. When code dropped the promise of a `requestAsync()` call, for example because an exception left the method before `wait()`, the next guarded request of any other code sent the dropped one as well. Each client now drives only its own requests.
- Resolve the names of all waiting requests before the first of them is sent. The lookup for the second of two parallel requests ran while the first one was already waiting for its answer, so a slow name server let the first request fail with a timeout although its server had answered. A request that a pool adds later still counts against the timeouts of the requests that are running then.
- Accept the option `delay`, which Guzzle's retry middleware sets for every further attempt. No retry worked, because the guard refused the repeated request with `option_forbidden`. The guard resolves and judges a delayed request when it is sent, not when it was planned.
- Accept three options that were refused although they cannot change the route of a request: the setting `allowed_hosts` in a client that an extension builds from the complete `HTTP` settings, the `sink` of the caller during a digest login with Guzzle 8, and `multiplex` with the value `none`.
- Allow the installation next to packages that still need `psr/http-message` 1.1. TYPO3 13.4 and 14.3 accept 1.1 and 2.0, but this package insisted on 2.0, so Composer refused to install it there. CI runs the unit suite with both.
- Do not call the log writers for each decision on a request that a log writer sends while it writes an event of the guard, whether it waits for the answer or not. Such decisions are only counted now, except for one refusal per minute. Every entry about a refusal caused a second one when the policy refused the log server. When the guard cannot tell whose request it is, because a promise callback gets a value made from the answer, such as a token, it logs a refusal once a minute for each server and reason. A decision reporter of your own recognizes the requests of the log writer by the new property `nested` of `DecisionEvent`. It receives the events of other requests that are judged while it runs after it has returned.
- Log a refusal of the application also while a log writer sends an entry, for example in a pool of requests. The log missed it when a promise callback started the request to the server named in that entry and the policy refused it for the same reason. It is logged like all others now, with the time of the decision.
- Accept the number `1.0` as HTTP version, as Guzzle does. With `HTTP.version` set to this number, `send()`, `sendRequest()`, bound clients and Public Fetch failed with `option_forbidden`. `RequestFactory::request()` worked, and so did the text `'1.0'` and the number `1.1`.
- Report in observe mode every request that enforce mode refuses because of a middleware between the two handlers of the guard: another host, port or scheme (`authority_mismatch`), replaced options or an option reserved for the guard (`grant_invalid`), and a method, body or header that Public Fetch does not permit (`option_forbidden`). Observe mode reported such requests as allowed, or an option as `unverifiable`, so they failed only after the switch to enforce mode. The requests are still sent.
- Report the redirect default of TYPO3 and Guzzle in observe mode only for a request that enforce mode would not send. With `redirects.max` from 1 to 4, every request caused an additional `unverifiable` event with `redirect_forbidden`, although enforce mode lowers that default itself and sends the request. Observe mode now reports only the requests beyond the maximum.
- Report the same reason and the same address class for every order of the addresses in a DNS answer. The check stopped at the first refused address, so the same name was reported once as `private_ipv4` and once as `mixed`, and with an endpoint profile once as `endpoint_mismatch` and once as `address_forbidden`. The decision itself did not depend on the order.
- Let a request whose server breaks off its answer within the headers fail with an exception of Guzzle that names this cause. Guzzle before 7.17.3 and 8.6.3 repeats such a request itself. The guard permits one attempt for each decision, so in enforce mode the request failed with `transport_unsupported`, although the policy allows the server. It is still sent once. In observe and disabled mode, Guzzle repeats it as before.
- Open guarded sockets on 32-bit PHP. `openSocket()` and `openSshSocket()` failed there with a `TypeError` before the first connection attempt, because PHP counts nanoseconds in a float on these systems.
- Complete downloads and directory lists over `ftps` with libcurl before 7.63.0, for example on RHEL 8. In 0.2.0, each of them ended with `transfer_failed` when the server was vsftpd or ProFTPD in its default setting: this libcurl does not resume a session in TLS 1.3, and such a server then refuses the data connection. These operations use TLS 1.2 there now. With a server that accepts only TLS 1.3 they end with `tls_failed` before the login.
- Report a file that the server refuses over `ftps` or `ftpes` as `remote_not_found` or `remote_denied` also when the server closes the data connection together with its refusal, as ProFTPD does. With libcurl 7.87.0 or later, 0.2.0 reported the download of a missing file as `tls_failed`, and a refused upload or a directory list refused with the code 550 as `transfer_failed`.
- Keep the timeout of a file transfer when the server sends the lines of a reply without end. With libcurl before 8.6.0, such a server could hold the client in 0.2.0 for as long as it sent, at full processor load.
- Let `http-guard:doctor` report a service container that comes from the files of 0.2.0 or earlier, with `protected: false` and `configuration_invalid`. After an update from 0.1.5 without Composer, 0.2.0 could answer `protected: true` until the flush although nothing judged the requests of the HTTP client in the container. This state also stayed after the flush when PHP-FPM built the new container from PHP files that OPcache still held. The manual names the order of the steps after an update.
- Accept a PSR-17 request factory of another package. When an extension pointed the service `Psr\Http\Message\RequestFactoryInterface` to a factory of its own, such as `GuzzleHttp\Psr7\HttpFactory`, TYPO3 did not start: every page and almost every command ended with `configuration_invalid`, in all three modes. Such a factory only creates request objects. A `RequestFactory` of the Core that is not the guarded one is still refused there.
- Follow no redirect when the TYPO3 setting `HTTP.allow_redirects` is `null`, as without the guard. Enforce mode replaced the value by a limit of five redirects.

### Changed

- Give all events that one request causes the same `correlationId` in the decision log, and likewise the events of one file transfer operation or one socket call. Every event had an ID of its own, so nobody could tell that an `allow` and a later refusal of the redirect belong to one request. A redirect that is followed is a request of its own, with an ID of its own.
- Drive only the requests of one client while code waits for one of them. Requests that several clients send with `requestAsync()` no longer progress at the same time; use one client for requests that should run in parallel, as with Guzzle without the guard.
- In observe mode, mark the redirect default also with `redirects.max` from 1 to 4, where enforce mode replaces it by one that follows fewer redirects: a missing, `true` or Core default `HTTP.allow_redirects`, and the default of kernel-built clients. The mark is an additional key in the setting, whose values stay.
- The manual says that services which use `ConnectionClientFactoryInterface` have to be changed or disabled before the way back to a version before 0.2.0.

### Removed

- `PolicyEngine::hostAllowed()`, `OutboundPolicyEvaluatorInterface` and `GuardedClientFactory::publicClient()`. Nothing used them, and no page of the manual named them. `PolicyEngine::evaluate()` answers the question of the first for a complete request, and `new Psr18Client($factory->createTransport())` is what the last returned.

## [0.2.0] - 2026-12-26

Security and feature release: it closes ways around the policy and binds FTP, FTPS and socket connections through connection profiles. Unless an entry names a narrower range, the weaknesses under *Security* affect every release from 0.1.0 to 0.1.5. The extension remains an alpha for evaluation.

A Composer project with a constraint such as `^0.1` does not get this version, and `composer update` does not say so: run `composer require netresearch/nr-http-guard:^0.2`. After an update without Composer, flush all caches at once. Until then TYPO3 keeps the service container of the former release, and the guard judges the HTTP client in the container only as that release did.

Breaking changes, described under *Security* and *Changed*: enforce mode refuses requests that an extension sends while TYPO3 boots. The policy also applies to a log writer that sends its entries with the HTTP client of the container. Code that catches `GuzzleException` or `TransferException` now also catches a refusal. Waiting for a transfer while it is being prepared fails with a `LogicException`.

### Added

- Add bound clients for outbound connections that are not HTTP. Connection profiles under the new `connections` configuration key name scheme, host, port and allowed networks. `ConnectionClientFactoryInterface` creates a file transfer client for `ftp`, `ftpes` and `ftps` and guarded sockets for `tcp`, `tls`, `ssh` and `sftp`. A socket of an `ssh` or `sftp` profile is returned only after the server key reported by the caller's SSH library matched a key pinned in the profile. The clients reuse host normalization, controlled DNS resolution, address classification, operator restrictions, address pinning, the three modes and decision events.
- The data connection of an FTP transfer goes only to the address of the control connection and, in enforce mode, to a port inside `dataPorts` of the profile. A `tls` profile needs its host name as a DNS entry of the certificate; the common name does not count.
- `http-guard:config-check` and `http-guard:doctor` list connection profiles whose review is overdue, and `config-check` counts the profiles.
- Add the `http-guard:connection-check` command, which lists connection profiles and evaluates one without opening a connection.
- Add ADR-0019 and a manual chapter on non-HTTP connections in English and German.

Without connection profiles this feature changes neither the behavior nor the policy revision of an installation. SFTP and SSH run through an SSH library on a guarded socket; HTTP Guard ships no SSH implementation. No automated test contacts a real FTP or SSH server; the clients ran by hand against vsftpd 3.0.5 and, with phpseclib 3.0.60, OpenSSH 10.0p2. To return to a release without connection profiles, remove the `connections` key first: such a release rejects the configuration.

### Security

- Apply the request option `force_ip_resolve` to the approved addresses before the connection is pinned, and refuse the request with `resolution_unverified` when the host, or the IP address in the URL, has no approved address of the chosen family. Depending on the libcurl version, such a request went to an approved address of the other family before. The option went to libcurl, which from 7.86.0 to 8.19.0 drops a `CURLOPT_RESOLVE` pin without an address of that family and asks the system resolver instead. When the DNS answer held only the other family, a guarded request could be sent to an address the policy never approved; the check of the connected address refused it only after it was sent, and only when the target answered; it now also covers a transfer without a response when libcurl names the address. This affects 0.1.0 to 0.1.5 where the option is set, for a request or for every request with `$GLOBALS['TYPO3_CONF_VARS']['HTTP']['force_ip_resolve']`. Observe mode reports such a request as `unverifiable`.
- Judge every redirect response that the installed Guzzle major follows. Guzzle 7 follows each 3xx response with a `Location` header, including 300, 304, 305 and unassigned codes, while the guard boundary judged only 301, 302, 303, 307 and 308. Such a response could leave the request origin, downgrade HTTPS to HTTP or bypass an endpoint profile without redirects. The address policy still applied to the following request. Guzzle 8 follows only those five statuses and was not affected.
- Prepare and send a transfer exactly once when code that runs while the transfer is prepared sends its own guarded request through the same client: a resolver, a decision reporter, a log writer or a request body stream that is read during preparation. The nested request re-entered the waiting transfer, which was then resolved and prepared a second time. With a resolver, a decision reporter or a log writer the transfer could then be sent a second time, also after its first send had finished; a request body stream was read twice, but the transfer was sent once. Nested requests from `on_headers`, `on_trailers`, `progress` and `on_stats` were not affected.
- Count a proxy variable only when the environment of the PHP process itself holds it. Under PHP-FPM the check also saw the variables of the current request, so an empty request variable hid a proxy variable of the process with the same name. PHP-FPM 8.2 from 8.2.17, 8.3 from 8.3.4 and every release from 8.4 on also list an incoming `Proxy` header there as `HTTP_PROXY`. A client that sent this header had every guarded request of its web request refused with `proxy_unsupported`, unless the web server dropped the header. Earlier PHP-FPM releases list a copy of `$_SERVER` or `$_ENV`, from which PHP removes the header, so `HTTP_PROXY` there is always that of the process. FastCGI parameters no longer count as proxy variables. Guzzle still turns `HTTPS_PROXY` and `NO_PROXY` from `$_SERVER` into a proxy option, which the guard refuses, but only for a client whose configuration has no `proxy` key, such as one built by the kernel without that option. TYPO3 passes its setting `HTTP.proxy`, null by default, to each client it creates, and the clients of this extension take it over. With that default the two parameters have no effect: a guarded request that was refused with `proxy_unsupported` when the web server set one of them is now sent without a proxy. `ALL_PROXY` and `http_proxy` as FastCGI parameters, which neither libcurl nor Guzzle reads, are no longer refused for any client.
- Switch the process-wide DNS cache of libcurl off on each native handle. PHP 8.2 and 8.3 without thread safety switch it on for every handle, and libcurl 7.59.x and 7.60.x, which the guard accepts, then dropped the `CURLOPT_RESOLVE` pin when the cache already held an entry for the host and port from an earlier curl request of the same process, with or without the guard. The connection used the address of an earlier guarded request, or libcurl asked the system resolver. A guarded request could be sent to an address the policy never approved; the check of the connected address refused it only after it was sent. A handle on which the option cannot be set is refused with `transport_unsupported`. libcurl 7.61.0 and later were not affected.
- Refuse a request of the TYPO3 request factory in enforce mode with `configuration_invalid` when the two handlers of the guard are not in place. An extension that replaces the whole array `HTTP.handler` after TYPO3 has booted also removes the handlers of the guard, for example when any extension is activated and every `ext_localconf.php` runs again. Until that request or command ended, requests of the factory were then sent without any policy and without an error, in every release from 0.1.0 to 0.1.5. A request of the factory before the guard is registered while TYPO3 boots is refused as well; it could be sent unguarded. If the code that sends it catches neither `GuzzleException` nor `TransferException`, TYPO3 does not start: `ConnectException` and `RequestException`, which code commonly catches for an unreachable server, do not cover a refusal. Send such a request after booting; a listener for the `BootCompletedEvent` that sends one needs the entry `after: 'nr-http-guard/register'`. Observe and disabled mode send all these requests; once TYPO3 has booted, observe mode reports a request without the handlers of the guard as `would_deny` with `configuration_invalid`. As before, the factory refuses its requests in every mode when an extension adds a handler before or behind those of the guard after booting.
- Judge every request of the HTTP client that TYPO3 keeps in its container, and refuse it in enforce mode with `configuration_invalid` while the two handlers of the guard are not in place. All services that ask the container for `Psr\Http\Client\ClientInterface` or `GuzzleHttp\ClientInterface` share this client, and it keeps the handlers that are registered when it is created. When something needed it before the guard was registered, such as a service that an `ext_localconf.php` uses, an earlier listener for the `BootCompletedEvent` or a log writer, all its requests were sent without any policy and without an error until the process ended, in every release from 0.1.0 to 0.1.5. The client now looks up the handlers of the guard with each request, and so does every client that a project defines in the container with the client factory of the Core. The other handlers are still those that were registered when the client was created. A request before the registration is refused as well; what the previous entry says about such a request applies here too. Observe and disabled mode send a request without the handlers of the guard, and once TYPO3 has booted, observe mode reports it as well. The guard now also gets its logger with the first event instead of during the registration, because TYPO3 creates the log writers together with the logger. Neither this check nor the previous one covers a client that code creates with the client factory of the Core, a request factory from `new RequestFactory()` or of an own subclass, one that code creates with an argument before TYPO3 loads HTTP Guard, a client in the container that a project creates with a factory of its own or with an expression, or the clients of a class that a project puts in place of the client factory of the Core.
- Refuse a request with `transport_unsupported` when all its approved addresses are IPv6 addresses and the installed libcurl was built without IPv6 support. Such a libcurl skips these addresses, and a release before 7.78.0 then drops the pin and asks the system resolver instead. A guarded request could be sent to an address the policy never approved; the check of the connected address refused it only after it was sent. This affects 0.1.0 to 0.1.5 with such a build of libcurl; the range comes from reading the code, not from a test with such a build.

### Fixed

- Let a refused request fail like an unreachable server for code that catches the exceptions of Guzzle. `PolicyException` now extends `GuzzleHttp\Exception\TransferException`. Before, a refusal passed the error handling of the TYPO3 Core: with a configured error page that the policy refuses, or whose host does not resolve, every missing page answered with status 500 instead of 404; the reports module answered with 500 when `get.typo3.org` did not resolve; and `GeneralUtility::getUrl()` threw instead of returning `false`.
- Guard a request factory that code creates itself with the one argument of the Core's class, as `GeneralUtility::makeInstance(RequestFactory::class, $guzzleClientFactory)` does. Every such call ended with an `ArgumentCountError`, in all three modes; the crawler and powermail contain such calls. When an extension that TYPO3 loads before HTTP Guard had already created a request factory in its `ext_localconf.php`, they got the factory of the Core instead, whose URLs were not checked strictly and which sent without any policy when an extension had replaced the array `HTTP.handler` or when the passed client factory left out the handlers of the guard. This affects 0.1.0 to 0.1.5. When the passed client factory is a class of its own that the container does not use, enforce mode refuses its requests with `configuration_invalid`, because such a class can leave out the handlers of the guard, and observe mode reports `would_deny`.
- Send a request that an extension makes in its `ext_localconf.php` in observe and disabled mode, also when TYPO3 loads this extension before HTTP Guard. The TYPO3 request factory refused it with `configuration_invalid`, depending on the order in which TYPO3 loads the extensions. In enforce mode the factory now refuses it in either order; up to 0.1.5 it sent it without any policy when TYPO3 loaded the extension after HTTP Guard. A request factory that code creates with an argument before TYPO3 loads HTTP Guard is the class of the Core. It sends without the guard until the handlers of the guard are registered, and later when another extension has replaced the array `HTTP.handler` or when its client factory leaves the handlers out.
- Do not fix the policy with a call of `forEndpoint()` or `fetch()` that comes before the guard is registered, for example from a log writer that gets an entry while TYPO3 loads the `ext_localconf.php` files. The guard refused such a call before, too, but it kept the policy and the log writers of that moment: what an `ext_localconf.php` set afterwards had no effect until the process ended.
- Start TYPO3 also when a log writer for the decisions of the guard cannot be created, for example because its log file belongs to another user. Every web request and almost every command ended with that error, in every mode and in every release from 0.1.0 to 0.1.5, because the guard created the log writers while TYPO3 booted. They are now created for the first entry. While that fails, the guard judges every request as usual but logs none of its decisions, and no message says so: check after each change of the log configuration that a refusal leaves an entry.
- Keep the reason of a refusal when a handler between the two handlers of the guard repeats the request, such as retry middleware. The repeated request failed with `grant_invalid` instead of, for example, `address_forbidden`, and caused further events in the decision log.
- Report the refusal of a request whose TYPO3 request factory is no longer the guarded one, for example because an extension has replaced its entry in `SYS.Objects`, as `deny` with `configuration_invalid`. The request failed without an event, in all three modes.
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
- Call the log writers of TYPO3 only once more for the request with which a log writer sends an entry of the guard to a log server, whether or not the writer waits for the answer. The guard judges this request too and logs the decision, which made the writer send the next request. Up to 0.1.5 one refusal caused up to 60 entries when the policy refused the log server, and an endless chain when the guard also logged the permitted requests (`logging.allowedSampleRate: 1`). A request that the writer sends later, such as from a promise callback or at the end of the web request, counts as one of the application. While the writer sends an entry, the log misses a refusal when a promise callback of the application starts a request to the server and port that the entry names, and the policy refuses it for the same reason; the request is refused and counted. For such a writer, permit the log server with an endpoint profile and leave `logging.allowedSampleRate` at 0.
- Report `configuration_invalid` in `http-guard:doctor`, with exit code 3, when a project has put a class of its own in place of the client factory of the Core and its clients leave out the handlers of the guard. Nothing judges the requests of the TYPO3 request factory and of the client in the container then, but the doctor answered with `protected: true`. It reports the same when Guzzle refuses the HTTP settings of TYPO3, such as a malformed `base_uri`, and creates no client: every request then fails.
- Apply the setting `HTTP.force_ip_resolve` of TYPO3 in `http-guard:policy-check`, as every request does. The command printed `allow` for a host without an approved address of that family, although its requests are refused with `resolution_unverified`.

### Changed

- **Breaking:** Code that catches `GuzzleHttp\Exception\GuzzleException` or `TransferException` now also catches a refusal of the policy. To treat a refusal differently, catch `OutboundPolicyExceptionInterface` first. Retry middleware that repeats every `GuzzleException` has to leave it out, because a repeated request is refused again.
- **Breaking:** Refuse in enforce mode a request that an extension sends with the TYPO3 request factory or the HTTP client of the container before the guard is registered, for example in its `ext_localconf.php`. Code that catches only `ConnectException` and `RequestException` does not catch this refusal, and TYPO3 then does not start. Send the request after booting; the entry about the request factory under Security says how.
- **Breaking:** Fail a synchronous wait for a transfer from its own preparation, such as from its resolver, decision reporter or log writer or from a request body stream that is read during preparation, with a `LogicException`, and stop the transfer before it is sent. Such a wait prepared the transfer a second time, which could send it twice, and then returned its response or, when the code waited on every call, failed with the `RejectionException` of the promise library. Handle the response in `$promise->then()`, or wait after the resolver, reporter, log writer or body stream has returned; code there that needs an HTTP answer of its own can send a separate guarded request. That request uses the same resolver and reporter, so they must not send another one for it.
- **Breaking:** Judge the requests of a log writer that sends the log entries with the HTTP client of the container. Such a writer often created the client before the guard was registered, so its requests were sent without any policy. In enforce mode a log server in the internal network now needs an endpoint profile, and the writer has to use the bound client of that profile. That client exists only after TYPO3 has booted, so the writer asks for it when an entry is written instead of in its constructor. It has to catch the exceptions of both calls: TYPO3 passes them on to the code that writes the log entry, and while TYPO3 boots, an uncaught one stops it. Each entry waits for the log server, and the client takes its time limits only from `HTTP.timeout` and `HTTP.connect_timeout`: without a short limit, a log server that does not answer can stop the website. The manual shows such a writer.
- Wait up to 10 ms for socket activity instead of polling every millisecond when a caller awaits a transfer synchronously and no other transfer of the client is pending at the time the transfer is prepared. Every other transfer keeps the 1 ms poll. The interval is fixed at preparation, so a transfer that a callback starts later is driven up to 10 ms later in each round. While the connection of such an awaited transfer is idle, its `progress` callback runs correspondingly less often.
- Name the current release line in the `User-Agent` of Public Fetch, `HTTP-Guard-PublicFetch/0.2`. The operator of a server may have a rule for the former value `HTTP-Guard-PublicFetch/0.1`.
- Parse each allocated IPv6 prefix once when the address classifier is built, and create the internal native-warning marker only when a native warning occurs.
- In observe mode, mark the redirect default that enforce mode replaces by one that follows no redirect: a missing, `true` or Core default `HTTP.allow_redirects` with `redirects.max: 0`, and the default of kernel-built clients of an endpoint profile without redirects or with `redirects.max: 0`. The mark is an additional key in the setting, whose values stay; Guzzle completes it with its defaults, including an `on_redirect` callback of the application, and follows redirects as before.

## [0.1.5] - 2026-12-09

Alpha maintenance release that publishes the company rename and accepts more TYPO3 patch releases.

### Added

- Accept every TYPO3 13.4 release from 13.4.12 and every 14.3 release: Composer requires `typo3/cms-core` `^13.4.12 || ^14.3` and the classic metadata declares `13.4.12-14.3.99`, instead of the floors 13.4.36 and 14.3.8 of the qualified Core releases. Core 13.4.0 to 13.4.11 remain unsupported because their `RequestFactory::request()` lacks the fourth parameter `?string $context`. The runtime check of the Core parent API is unchanged.
- Publish a bilingual policy explorer, a browser simulation of the address rules, through GitHub Pages. It is not part of the extension package.

### Changed

- Name Lufox Digital GmbH, formerly Netresearch DTT GmbH, as author and company in `ext_emconf.php` and `composer.json`, with the contact address typo3@lufox.de in `ext_emconf.php`, the description suffix "- by Lufox" and links to the `lufox-digital` GitHub organisation. Package name, PHP namespaces and extension key are unchanged.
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

[Unreleased]: https://github.com/lufox-digital/typo3_http_guard/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/lufox-digital/typo3_http_guard/compare/v0.1.5...v0.2.0
[0.1.5]: https://github.com/lufox-digital/typo3_http_guard/compare/v0.1.4...v0.1.5
[0.1.4]: https://github.com/netresearch/typo3_http_guard/compare/v0.1.3...v0.1.4
[0.1.3]: https://github.com/netresearch/typo3_http_guard/compare/v0.1.2...v0.1.3
[0.1.2]: https://github.com/netresearch/typo3_http_guard/compare/v0.1.1...v0.1.2
[0.1.1]: https://github.com/netresearch/typo3_http_guard/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/netresearch/typo3_http_guard/tree/v0.1.0
