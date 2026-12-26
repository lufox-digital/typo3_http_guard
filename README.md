<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/lufox_horizontal_blau-weiss.svg">
  <img src=".github/assets/lufox_horizontal_schwarz-blau.svg" alt="Lufox" height="32">
</picture>

# HTTP Guard for TYPO3

[![CI](https://github.com/lufox-digital/typo3_http_guard/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/lufox-digital/typo3_http_guard/actions/workflows/ci.yml)
[![Codecov](https://codecov.io/gh/lufox-digital/typo3_http_guard/graph/badge.svg)](https://app.codecov.io/gh/lufox-digital/typo3_http_guard)
[![OpenSSF Scorecard](https://api.securityscorecards.dev/projects/github.com/lufox-digital/typo3_http_guard/badge)](https://securityscorecards.dev/viewer/?uri=github.com/lufox-digital/typo3_http_guard)
[![PHP ^8.2](https://img.shields.io/badge/PHP-%5E8.2-2563EB?style=flat&logo=php&logoColor=white)](Documentation/Installation/Compatibility.rst)
[![TYPO3 13 | 14](https://img.shields.io/badge/TYPO3-13%20%7C%2014-2563EB?style=flat&logo=typo3&logoColor=white)](Documentation/Installation/Compatibility.rst)
[![TER version](https://typo3-badges.dev/badge/lf_http_guard/version/shields.svg)](https://extensions.typo3.org/extension/lf_http_guard)
[![TER stability](https://typo3-badges.dev/badge/lf_http_guard/stability/shields.svg)](https://extensions.typo3.org/extension/lf_http_guard)
[![TER downloads](https://typo3-badges.dev/badge/lf_http_guard/downloads/shields.svg)](https://extensions.typo3.org/extension/lf_http_guard)
[![Composer package](https://typo3-badges.dev/badge/lf_http_guard/composer/shields.svg)](https://packagist.org/packages/lufox/lf-http-guard)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-2563EB?style=flat)](LICENSE.txt)

HTTP Guard is a TYPO3 extension that protects TYPO3's HTTP client against
server-side request forgery (SSRF), by
[Lufox Digital GmbH](https://www.lufox.de/).

**English** · [Deutsch](https://github.com/lufox-digital/typo3_http_guard/blob/main/README.de.md)

The extension (key `lf_http_guard`, Composer package
`lufox/lf-http-guard`) checks the requests that TYPO3's `RequestFactory`
sends through TYPO3's handler stack, including DNS results and redirects, and
denies connections to private, loopback, cloud metadata and other non-public
addresses before they are opened. Existing calls are protected without changes
to the code or a configuration. With Guzzle 7, a request that passes its own
`handler` option is not checked; see [Limitations](#limitations).

For FTP, FTPS, SFTP, SSH and sockets, HTTP Guard offers clients that are bound
to a configured [connection profile](#ftp-ssh-and-sockets-connection-profile).

**Interactive policy explorer:**
[Deutsch](https://lufox-digital.github.io/typo3_http_guard/?lang=de) ·
[English](https://lufox-digital.github.io/typo3_http_guard/?lang=en).
Explore URL/IP classifications, scoped endpoint grants and deny rules in your
browser. The simulator uses the extension's versioned address corpus and never
contacts entered targets. See [explorer development](Website/README.md).

## Contents

- [How do I protect TYPO3 against SSRF?](#how-do-i-protect-typo3-against-ssrf)
- [Key facts](#key-facts)
- [Quick start](#quick-start)
- [Control center](#control-center)
- [Developer example](#developer-example)
- [Documentation](#documentation)
- [Limitations](#limitations)
- [Requirements](#requirements)
- [Security and release status](#security-and-release-status)
- [Contributing](#contributing)
- [Development](#development)
- [Credits and contributors](#credits-and-contributors)
- [License](#license)

## How do I protect TYPO3 against SSRF?

Server-side request forgery (SSRF) is an attack in which somebody makes a server
send a request to a destination of the attacker's choice, typically an internal
service, `localhost` or a cloud metadata address such as `169.254.169.254`.
Typical entry points are URL fields, imports and redirects.

Three measures together protect the outbound HTTP requests of TYPO3:

1. **Check the target of each request.** HTTP Guard does this for requests
   through TYPO3's `RequestFactory`.
2. **Limit the host names where the targets are known**, for example for
   webhooks, with TYPO3's setting `HTTP.allowed_hosts`.
3. **Filter outbound connections in the network.** Only a firewall or an egress
   filter also covers code that does not use TYPO3's HTTP client.

The [FAQ of the manual](Documentation/Faq/Index.rst) compares the three and
answers further questions, for example on proxies, tests and production use. The
[security chapter](Documentation/Security/Index.rst) lists the attacks that HTTP
Guard stops and describes how it checks a request.

## Key facts

| Topic | Fact |
| --- | --- |
| Purpose | Egress control and SSRF protection for outbound HTTP and HTTPS requests of a TYPO3 installation; bound clients for FTP, SSH, TCP and TLS |
| Extension key and package | `lf_http_guard`, Composer package `lufox/lf-http-guard` |
| Former name | `nr_http_guard`, Composer package `netresearch/nr-http-guard`, for the 0.1 and 0.2 releases; see [how to switch](Documentation/Installation/Renaming.rst) |
| Release status | Version 0.2.0, an alpha for evaluation. This page describes the current state of the repository; the manual says [what is different up to 0.2.0](Documentation/Security/Index.rst#security-versions) |
| Supported versions | TYPO3 13.4 LTS and 14.3 LTS, PHP 8.2 or newer, Guzzle 7 and 8; see [Requirements](#requirements) |
| Protected paths | TYPO3's `RequestFactory` after registration, bound PSR-18 clients, Public Fetch and the clients of connection profiles |
| Modes | `enforce` (default, blocks), `observe` (reports, sends denied requests anyway) and `disabled` |
| Configuration | `$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']`; optional for public requests, required for internal endpoints and for connections that are not HTTP |
| Public PHP API | `EndpointClientFactoryInterface`, `PublicFetchClientInterface`, `ConnectionClientFactoryInterface` and `OutboundPolicyExceptionInterface` in the namespace `Lufox\HttpGuard`; for raw URLs `TargetNormalizer::assertRawUri()`. The code marks every public type with `@api`; [the manual lists them](Documentation/Api/Index.rst) |
| Command line | `http-guard:doctor`, `http-guard:config-check`, `http-guard:policy-check`, `http-guard:connection-check`, `http-guard:legacy-report`, `http-guard:statistics-prune` |
| Backend module | System > HTTP Guard, for administrators; it records nothing until that is switched on, see [Control center](#control-center) |
| Decision log | TYPO3 logging framework, component `Lufox.HttpGuard`, with stable reason codes |
| Not supported | HTTP proxies, the PHP stream handler and HTTP/3 |
| License | GPL-2.0-or-later; the embedded security core is MIT licensed |

## Quick start

> [!WARNING]
> Protection starts in `enforce` mode as soon as the extension is active.
> Existing integrations that call internal hosts, follow redirects to another
> origin, need an HTTP proxy or use unsupported request options are then denied.
> Install on a staging system first; the
> [rollout guide](Documentation/AdministratorGuide/Setup.rst) describes an
> observation phase.

### Composer projects

Install the extension from
[Packagist](https://packagist.org/packages/lufox/lf-http-guard):

```bash
composer require lufox/lf-http-guard:^0.3
```

Composer registers the extension automatically. An installation of
`nr_http_guard`, the former name of the 0.1 and 0.2 releases, is not updated to
the new name: [Switch from nr_http_guard to
lf_http_guard](Documentation/Installation/Renaming.rst).

### Classic TYPO3

In TYPO3 13.4.34 or newer, or 14.3.6 or newer, install `lf_http_guard` from the
[TYPO3 Extension Repository](https://extensions.typo3.org/extension/lf_http_guard),
activate it in the Extension Manager and rebuild the system and dependency
injection caches. Older TYPO3 packages contain a Guzzle version that HTTP Guard
does not support.

For a manual installation from
[GitHub releases](https://github.com/lufox-digital/typo3_http_guard/releases),
extract the source archive and copy the contents of its `lf-http-guard/`
directory into `typo3conf/ext/lf_http_guard/`, then activate and rebuild caches.
Keep the `composer.json` of the extension: TYPO3 needs it in classic mode too.
No separate library is needed.

### Verify the installation

In a Composer project, create the table of the [control center](#control-center),
rebuild the caches and run the diagnostics. A classic installation uses
`php typo3/sysext/core/bin/typo3` instead of `vendor/bin/typo3`:

```bash
vendor/bin/typo3 extension:setup
vendor/bin/typo3 cache:flush
vendor/bin/typo3 http-guard:config-check
vendor/bin/typo3 http-guard:doctor
```

`doctor` exits with code 0 and reports `"protected":true` when the supported
protected mode is active. Exit code 2 marks an explicitly unprotected mode,
exit code 3 an invalid configuration, a configured proxy, an unsupported
capability or an HTTP setting of TYPO3 with which every request fails.

Evaluate a URL against the policy without sending a request:

```bash
vendor/bin/typo3 http-guard:policy-check http://169.254.169.254/latest/meta-data/
```

```json
{"mode":"enforce","decision":"deny","reasonCode":"address_forbidden","profileId":null,"policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","httpSent":false,"diagnosticOnly":true}
```

The command exits with code 2 for a denial. The output above belongs to the
default policy; the value of `policyRevision` changes with the policy.

None of these commands sends a request to a target. The
[script with two requests](Documentation/Installation/Index.rst#installation-check-request)
from the installation guide shows how the guard treats real requests.

## Control center

The backend module **HTTP Guard** (System > HTTP Guard) shows administrators
which outbound requests violated the policy and why, which extension sent them,
where they went and what to do about it. It covers HTTP requests and the
connections of connection profiles. Its lists give the figures per extension,
destination and profile, for extensions and destinations with a risk level and
the reasons for it, and can be exported as CSV. Versions up to 0.2.0 do not
contain the module.

- **Off by default.** The module records nothing until an administrator switches
  on the extension setting `statisticsEnabled`.
- **Counters, not requests.** It stores hourly totals without URL, path, header
  or body. In the default configuration it stores no destination either; the
  manual names three ways to record destinations.
- **Hints, not verdicts.** The calling extension is derived from the call stack,
  which is a heuristic. A risk level says what to check first.
- **Only what passes the guard.** Code that bypasses the guarded clients leaves
  no decision, so the module cannot show unguarded connections.

The [control center chapter](Documentation/ControlCenter/Index.rst) describes
the setup, the views, the risk levels, the stored data and the limits.

## Developer example

The [developer guide](Documentation/DeveloperGuide/Index.rst) and its
[how-to recipes](Documentation/DeveloperGuide/HowTo.rst) explain these examples
in full. They were last run on 2026-12-26 with the code of commit `032554d`, on
TYPO3 13.4 with Guzzle 7 and on TYPO3 14.3 with Guzzle 8. GitHub's preview of
the manual shows only the file names of the complete classes:
[`_PublicApiClient.php`](Documentation/DeveloperGuide/_PublicApiClient.php),
[`_ErpOrderService.php`](Documentation/DeveloperGuide/_ErpOrderService.php) and
[`_RemoteDocumentFetcher.php`](Documentation/DeveloperGuide/_RemoteDocumentFetcher.php).

### Public destinations: existing code keeps working

An ordinary `RequestFactory` call is guarded automatically and may reach public
internet addresses only. Code that catches Guzzle's exceptions handles a denial
like a server that cannot be reached. To treat a denial differently, catch it
first.

```php
use GuzzleHttp\Exception\GuzzleException;
use Lufox\HttpGuard\OutboundPolicyExceptionInterface;
use RuntimeException;

try {
    $response = $this->requestFactory->request(
        'https://api.example.org/v1/status',
        'GET',
        ['timeout' => 10, 'connect_timeout' => 3, 'http_errors' => false],
    );
} catch (OutboundPolicyExceptionInterface $exception) {
    // Denied by the policy, for example "address_forbidden". A host name that
    // the guard cannot resolve arrives here as "resolution_unverified".
    throw new RuntimeException('Request denied: ' . $exception->reasonCode(), 1765000021, $exception);
} catch (GuzzleException $exception) {
    // Connection, TLS or timeout error.
    throw new RuntimeException('The status API could not be reached.', 1765000022, $exception);
}
```

### Internal systems: endpoint profile and bound client

An internal destination needs an endpoint profile in the project configuration,
for example in `config/system/additional.php`:

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']['endpoints']['erp-orders'] = [
    'origin' => 'https://erp.internal.example:8443',
    'allowedCidrs' => ['10.23.4.12/32'],
    'methods' => ['GET', 'POST'],
    'purpose' => 'Order reconciliation with the internal ERP',
    'owner' => 'ERP team',
];
```

The [configuration chapter](Documentation/Configuration/Index.rst) shows a
complete policy with a static host entry, required TLS verification and a review
date.

Bind a PSR-18 client to the profile in `Configuration/Services.yaml` of your
extension. The profile ID is written once in trusted configuration and is never
taken from a request:

```yaml
services:
  _defaults:
    autowire: true
    autoconfigure: true

  vendor.site_package.erp_client:
    class: Psr\Http\Client\ClientInterface
    # Bind at the first request: a missing or expired profile then fails inside the service's try block.
    lazy: Psr\Http\Client\ClientInterface
    factory: ['@Lufox\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
    arguments: ['erp-orders']

  Vendor\SitePackage\Service\ErpOrderService:
    arguments:
      $erpClient: '@vendor.site_package.erp_client'
```

The service then sends requests with `$this->erpClient->sendRequest($request)`.
The profile does not open the internal address for ordinary `RequestFactory`
calls: the same URL without the bound client is denied with
`address_forbidden`.

### Untrusted URLs: Public Fetch

For a URL that a user, an editor or an import supplied, inject
`Lufox\HttpGuard\PublicFetchClientInterface` and call `fetch()`. Public
Fetch sends GET and HEAD requests only, without credentials, cookies or custom
headers, and may follow redirects to other public origins. By default, a fetch
ends at 10 MiB or after 30 seconds. Remove a fragment from the URL string and
validate the rest before creating a PSR-7 URI object;
[`_RemoteDocumentFetcher.php`](Documentation/DeveloperGuide/_RemoteDocumentFetcher.php)
shows the complete class.

### FTP, SSH and sockets: connection profile

A connection that is not HTTP is guarded only when code obtains it for a
configured connection profile, which names the scheme, host, port and allowed
networks. Without such a profile nothing changes. Inject
`Lufox\HttpGuard\ConnectionClientFactoryInterface`:

- `fileTransfer()` returns a client for files over `ftp`, `ftpes` (explicit TLS)
  and `ftps` (implicit TLS). It checks paths, uses passive mode only and opens
  the data connection to the address of the control connection.
- `openSocket()` returns a connected stream for `tcp` or `tls`.
- `openSshSocket()` returns one for `ssh` or `sftp`, once the host key that the
  SSH library reports is one of the keys pinned in the profile. A library such
  as phpseclib 3 runs SFTP and remote commands on that stream; HTTP Guard
  contains no SSH implementation.

`http-guard:connection-check` lists the profiles and evaluates one without
opening a connection. The chapter
[Other outbound connections](Documentation/Connections/Index.rst) contains the
configuration, complete classes and the limits.

## Documentation

Read the [English manual](https://docs.typo3.org/p/lufox/lf-http-guard/main/en-us/)
or the [German translation](https://docs.typo3.org/p/lufox/lf-http-guard/main/de-de/)
on docs.typo3.org. English is the primary language.

Both manuals are also included in [Documentation](Documentation/Index.rst)
and the extension ZIP.

| Goal | Chapter |
| --- | --- |
| Install the extension and check supported versions | [Installation](Documentation/Installation/Index.rst), [compatibility](Documentation/Installation/Compatibility.rst) |
| Understand the concepts and integrate an extension | [Developer guide](Documentation/DeveloperGuide/Index.rst), [how-to recipes](Documentation/DeveloperGuide/HowTo.rst), [testing](Documentation/DeveloperGuide/Testing.rst), [troubleshooting](Documentation/DeveloperGuide/Troubleshooting.rst) |
| Roll out, configure securely and audit | [Administrator guide](Documentation/AdministratorGuide/Index.rst), [rollout](Documentation/AdministratorGuide/Setup.rst), [secure configuration](Documentation/AdministratorGuide/SecureConfiguration.rst), [auditing](Documentation/AdministratorGuide/Auditing.rst), [pitfalls](Documentation/AdministratorGuide/Pitfalls.rst), [incident response](Documentation/AdministratorGuide/IncidentResponse.rst) |
| Look up an option or an endpoint profile field | [Policy configuration](Documentation/Configuration/Index.rst), [options](Documentation/Configuration/Options.rst), [endpoint profiles](Documentation/Configuration/Endpoints.rst) |
| Look up a command, an event field or a reason code | [Commands](Documentation/Operations/Cli.rst), [decision events](Documentation/Operations/DecisionEvents.rst), [reason codes](Documentation/Operations/Reasons.rst) |
| See which extension contacts which destination | [Control center](Documentation/ControlCenter/Index.rst), [views](Documentation/ControlCenter/Views.rst), [risk levels](Documentation/ControlCenter/Levels.rst), [recorded data and settings](Documentation/ControlCenter/Statistics.rst) |
| Look up an interface or a request option | [Client API](Documentation/Api/Index.rst) |
| Connect over FTP, FTPS, SFTP, SSH, TCP or TLS | [Other outbound connections](Documentation/Connections/Index.rst), [connection profiles](Documentation/Connections/Configuration.rst), [usage](Documentation/Connections/Usage.rst), [SFTP and SSH](Documentation/Connections/Ssh.rst), [operation](Documentation/Connections/Operations.rst) |
| Know what is protected and what is not | [Security](Documentation/Security/Index.rst) |
| Find a short answer or a term | [FAQ](Documentation/Faq/Index.rst), [glossary](Documentation/Glossary/Index.rst) |
| Work on the extension itself | [Development and tests](Documentation/Development/Index.rst), [architecture decision records](Documentation/Adr/Index.rst) |

## Limitations

- **Alpha status.** Every published version is intended for evaluation.
- **TYPO3's HTTP path only.** The guard covers the registered `RequestFactory`
  path, the HTTP client in TYPO3's container, factory-created clients, bound
  clients and Public Fetch. While TYPO3 boots, `enforce` mode refuses the
  requests of the first two, and the other modes send them. Clients created with
  `new \GuzzleHttp\Client()`, other clients that code creates while TYPO3 boots,
  direct cURL or socket calls and third-party SDKs with their own HTTP stack are
  outside the guard; a
  [recipe](Documentation/DeveloperGuide/HowTo.rst#developer-howto-migrate)
  describes how to bring an existing Guzzle client under the guard. With
  Guzzle 7, a request that passes its own `handler` request option replaces the
  handler stack and is not covered.
- **A replaced handler list.** Once code has replaced the whole `HTTP.handler`
  array after the start of TYPO3, `RequestFactory` and the HTTP client of the
  container refuse their requests in `enforce` mode. A client that code creates
  afterwards with TYPO3's `GuzzleClientFactory` sends without the guard. In
  versions up to 0.1.5, `RequestFactory` sends without it too.
- **Other protocols only through connection profiles.** FTP, SSH and socket
  connections that code opens itself are not checked, and there is no client for
  SMTP, LDAP, databases or Redis.
- **No proxy support.** Requests through an HTTP proxy are denied.
- **Size and duration limits only for Public Fetch.** For all other HTTP
  requests, HTTP Guard limits neither the response size nor the total duration.
  Set `timeout` and `connect_timeout`; TYPO3's default `HTTP.timeout` of `0`
  means no limit.
- **Restricted redirects.** Ordinary requests follow redirects only within the
  same scheme, host and port. Bound clients never follow redirects. Versions
  up to 0.1.5 enforce the limit for ordinary requests with Guzzle 7 only for
  the status codes 301, 302, 303, 307 and 308; they follow any other 3xx
  response with `Location` to another origin too. The [security
  chapter](Documentation/Security/Index.rst) lists all differences of the
  published versions.
- **Own DNS resolution.** Host names that exist only in `/etc/hosts` or need a
  search domain are not resolved. Add them to `resolver.staticHosts`.
- **New connection per request.** The controlled transport does not reuse
  connections.
- **`observe` and `disabled` do not protect.** `http-guard:doctor` reports these
  modes with exit code 2.
- **No metrics endpoint and no dashboard widget.** The figures of the
  [control center](#control-center) are only in its module and its exports. A
  monitoring system has to read the decision log.
- **A running process keeps its policy.** After a policy change, rebuild the
  caches and restart long-running workers.

The [security chapter](Documentation/Security/Index.rst) has the complete list.

## Requirements

| Component | Version |
| --- | --- |
| TYPO3 | 13.4 from 13.4.12 or 14 from 14.3.0; without Composer from 13.4.34 or 14.3.6 |
| PHP | 8.2 or newer; the TYPO3 version in use may require more |
| Guzzle | 7 from 7.15.2 or 8 from 8.5.5; without Composer, TYPO3 supplies it, 8 from 8.2.0 |
| PHP extension `curl` | with `curl_multi_exec` and libcurl 7.59.0 or newer; for file transfers 7.60.0 with FTP support, for `ftpes` 7.79.0 |
| PHP extension `openssl` | only for `tls` sockets |
| DNS | servers that the PHP processes can reach, or static host entries in the policy |
| HTTP proxy | not supported; no proxy variables in the environment of PHP |

Versions up to 0.1.4 need at least TYPO3 13.4.36 or 14.3.8. The
[compatibility matrix](Documentation/Installation/Compatibility.rst) lists the
exact version ranges, the checks at runtime and the tested combinations.

## Security and release status

Version 0.2.0 is an alpha for evaluation. Neither a human security review nor an
operator pilot has been completed; both are recommended before production use.
[SECURITY.md](SECURITY.md) describes how changes are reviewed during the alpha
phase.

Test and release records:
[Development and tests](Documentation/Development/Index.rst). The page
[Release provenance](Documentation/Development/ReleaseProvenance.rst) has the
commands that check the signatures, attestations, SBOMs and checksums of a
release.

Report vulnerabilities privately through
[GitHub's vulnerability reporting form](https://github.com/lufox-digital/typo3_http_guard/security/advisories/new).

## Contributing

Follow [CONTRIBUTING.md](CONTRIBUTING.md) for development setup, local hooks,
review and signed Conventional Commits with DCO sign-off. Report vulnerabilities
through [SECURITY.md](SECURITY.md), using the private reporting channel.

## Development

Install the development tools with `composer install`; they live under
`.Build/vendor/`. CaptainHook installs a commit-message hook, a pre-commit hook
for staged secrets and quality checks, and a pre-push hook that runs the unit
tests. Use `composer check:harness`, `composer check:secrets` and
`composer check:local` for the corresponding repository checks. CI remains the
authoritative merge gate.

The TYPO3 adapter is under `Classes/`, its embedded security core under
`Classes/HttpGuard/`. Both namespaces belong to this one extension. The chapter
[Development and tests](Documentation/Development/Index.rst) describes the test
suites, the architecture and the recorded results.

Use [GitHub issues](https://github.com/lufox-digital/typo3_http_guard/issues) for bugs
and feature requests. Changes to supported versions, transport options or policy
permissions require the relevant source review and test evidence.

## Credits and contributors

Maintained by [Lufox Digital GmbH](https://www.lufox.de/).
[GitHub contributors](https://github.com/lufox-digital/typo3_http_guard/graphs/contributors)
records the actual project contributions. See [CONTRIBUTING.md](CONTRIBUTING.md)
for participation and review.

## License

The extension is licensed under [GPL-2.0-or-later](LICENSE.txt), its embedded
security core under the [MIT license](LICENSE-HttpGuard.txt);
[LICENSES.md](LICENSES.md) maps the licenses to the files.

The Lufox icon at Resources/Public/Icons/Extension.svg is distributed under the
license of the extension, GPL-2.0-or-later. Lufox and its logo are trademarks of
Lufox Digital GmbH; the license grants no trademark rights.

Copyright (c) 2026 [Lufox Digital GmbH](https://www.lufox.de/)
