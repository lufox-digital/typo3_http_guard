<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->

<p align="center">
  <a href="https://www.lufox.de/">
    <img src="Resources/Public/Icons/Extension.svg" alt="Lufox Digital GmbH" width="80" height="80">
  </a>
</p>

<h1 align="center">HTTP Guard for TYPO3</h1>

<p align="center">
  Default SSRF protection for TYPO3's HTTP client.<br>
  Install, activate and protect existing RequestFactory calls.
</p>

<p align="center"><strong>English</strong> · <a href="https://github.com/lufox-digital/typo3_http_guard/blob/main/README.de.md">Deutsch</a></p>

<!-- Row 1: CI and coverage -->
<p align="center">
  <a href="https://github.com/lufox-digital/typo3_http_guard/actions/workflows/ci.yml"><img src="https://github.com/lufox-digital/typo3_http_guard/actions/workflows/ci.yml/badge.svg?branch=main" alt="CI status on main"></a>
  <a href="https://app.codecov.io/gh/netresearch/typo3_http_guard"><img src="https://codecov.io/gh/netresearch/typo3_http_guard/graph/badge.svg" alt="Codecov service status"></a>
</p>

<!-- Row 2: Verified security report and release provenance -->
<p align="center">
  <a href="https://securityscorecards.dev/viewer/?uri=github.com/lufox-digital/typo3_http_guard"><img src="https://api.securityscorecards.dev/projects/github.com/lufox-digital/typo3_http_guard/badge" alt="OpenSSF Scorecard report"></a>
  <a href="https://github.com/lufox-digital/typo3_http_guard/actions/runs/37964411091"><img src="https://img.shields.io/badge/provenance-v0.1.1%20verified-blue.svg" alt="v0.1.1 archive provenance and signature verification"></a>
</p>

<!-- Row 3: Supported ranges, license and release state -->
<p align="center">
  <a href="Documentation/Installation/Index.rst"><img src="https://img.shields.io/badge/status-0.1.5%20alpha-orange.svg" alt="Status: 0.1.5 alpha"></a>
  <a href="Documentation/Development/Index.rst"><img src="https://img.shields.io/badge/PHP-%5E8.2-blue.svg?logo=php" alt="PHP constraint: ^8.2"></a>
  <a href="Documentation/Installation/Index.rst"><img src="https://img.shields.io/badge/TYPO3-13%20%7C%2014-orange.svg?logo=typo3" alt="Supported TYPO3 majors: 13 and 14"></a>
  <a href="LICENSE.txt"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg" alt="License: GPL-2.0-or-later"></a>
</p>

<!-- Row 4: Published TYPO3 Extension Repository metadata -->
<p align="center">
  <a href="https://packagist.org/packages/netresearch/nr-http-guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/composer/shields.svg" alt="Composer package"></a>
  <a href="https://extensions.typo3.org/extension/nr_http_guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/downloads/shields.svg" alt="TER downloads"></a>
  <a href="https://extensions.typo3.org/extension/nr_http_guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/extension/shields.svg" alt="Extension key"></a>
  <a href="https://extensions.typo3.org/extension/nr_http_guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/stability/shields.svg" alt="TER stability"></a>
  <a href="https://extensions.typo3.org/extension/nr_http_guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/typo3/shields.svg" alt="TER TYPO3 majors"></a>
  <a href="https://extensions.typo3.org/extension/nr_http_guard"><img src="https://typo3-badges.dev/badge/nr_http_guard/version/shields.svg" alt="Published TER version"></a>
</p>

Developed by [Lufox Digital GmbH](https://www.lufox.de/).

**HTTP Guard** (extension key `nr_http_guard`, Composer package
`netresearch/nr-http-guard`) is a TYPO3 extension that protects outbound HTTP
requests against server-side request forgery (SSRF). It checks the requests that
TYPO3's `RequestFactory` sends through TYPO3's handler stack, including DNS
results and redirects, and denies connections to private, loopback, cloud
metadata and other non-public addresses before they are opened. With Guzzle 7, a
request that passes its own `handler` option is not checked; see
[Limitations](#limitations).

**Interactive policy explorer:**
[Deutsch](https://lufox-digital.github.io/typo3_http_guard/?lang=de) ·
[English](https://lufox-digital.github.io/typo3_http_guard/?lang=en).
Explore URL/IP classifications, scoped endpoint grants and deny rules in your
browser. The simulator uses the extension's versioned address corpus and never
contacts entered targets. See [explorer development](Website/README.md).


## Contents

- [What HTTP Guard does](#what-http-guard-does)
- [Key facts](#key-facts)
- [How it works in five steps](#how-it-works-in-five-steps)
- [Features](#features)
- [Quick start](#quick-start)
- [Developer example](#developer-example)
- [Documentation](#documentation)
- [Frequently asked questions](#frequently-asked-questions)
- [Limitations](#limitations)
- [Requirements](#requirements)
- [Security and release status](#security-and-release-status)
- [Contributing](#contributing)
- [Development](#development)
- [Credits and contributors](#credits-and-contributors)
- [License](#license)

## What HTTP Guard does

Install and activate **HTTP Guard** to add server-side request forgery (SSRF)
protection to TYPO3's standard HTTP client
(`TYPO3\CMS\Core\Http\RequestFactory`). Existing calls through the registered
factory are protected automatically. No application rewrite or custom policy
configuration is needed to enable the default protection.

When your application fetches URLs from user input, imports or external
payloads, the default `enforce` mode blocks private, loopback, cloud metadata
and special-purpose destinations before a connection starts. DNS results and
redirects are checked too; allowed connections are pinned to verified IP
addresses.

Internal integrations need endpoint profiles and clients explicitly bound to
those profiles. Adding a profile does not grant ordinary RequestFactory calls
internal access; a user-supplied endpoint ID does not grant that permission.

The extension key is `nr_http_guard` and its Composer package name is
`netresearch/nr-http-guard`. The security core, policy data and manual are included
in this one extension.

## Key facts

| Topic | Fact |
| --- | --- |
| Purpose | Egress control and SSRF protection for outbound HTTP and HTTPS requests of a TYPO3 installation |
| Extension key and package | `nr_http_guard`, Composer package `netresearch/nr-http-guard` |
| Release status | Version 0.1.5, an alpha for evaluation |
| Supported versions | TYPO3 `^13.4.12` or `^14.3`, PHP `^8.2`, Guzzle `^7.15.2` or `^8.2`, `ext-curl` |
| Protected paths | TYPO3's `RequestFactory` after registration, bound PSR-18 clients and Public Fetch |
| Modes | `enforce` (default, blocks), `observe` (reports, sends denied requests anyway) and `disabled` |
| Configuration | `$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']`; optional for public requests, required for internal endpoints |
| Public PHP API | `Netresearch\HttpGuard\EndpointClientFactoryInterface`, `Netresearch\HttpGuard\PublicFetchClientInterface`, `Netresearch\HttpGuard\OutboundPolicyExceptionInterface`; for raw URLs `Netresearch\HttpGuard\TargetNormalizer::assertRawUri()` |
| Command line | `http-guard:doctor`, `http-guard:config-check`, `http-guard:policy-check`, `http-guard:legacy-report` |
| Decision log | TYPO3 logging framework, component `Netresearch.HttpGuard`, with stable reason codes |
| Not supported | HTTP proxies, the PHP stream handler, HTTP/3 and protocols other than HTTP and HTTPS |
| License | GPL-2.0-or-later; the embedded security core is MIT licensed |

## How it works in five steps

1. **Register.** When TYPO3 has booted, the extension places one guard
   middleware before and one after the project's Guzzle middlewares and
   decorates `RequestFactory`.
2. **Normalize.** Every request target is parsed strictly. Only HTTP and HTTPS
   are accepted; credentials in the URL, fragments, backslashes, control
   characters and non-canonical IPv4 notations such as `127.1` or `0x7f.0.0.1`
   are rejected. Other spellings of an IPv6 address and one trailing dot are
   normalized before the check.
3. **Resolve and classify.** The hostname is resolved by the guard's own DNS
   resolver or from static policy entries. Every resulting address is
   classified with versioned address rules. One forbidden address rejects the
   whole request.
4. **Pin and send.** An allowed request is sent with cURL and bound to the
   verified addresses. There is no fallback to another transport.
5. **Re-check and report.** Redirect hops and new attempts pass the same checks
   again. Decisions are reported as redacted events with a stable reason code.

## Features

- Strict target normalization and IPv4/IPv6 address classification, including
  mapped IPv6 addresses and metadata denials.
- Controlled DNS resolution with complete CNAME evaluation, address-set checks,
  bounded queries and TCP retry for truncated responses.
- cURL destination pinning and policy checks for redirects, retries and transfer
  startup; unsupported proxies and transport options fail closed.
- Bound PSR-18 endpoint clients and a credential-free Public Fetch API.
- `enforce`, `observe` and `disabled` modes, configuration validation, offline
  diagnostics and redacted decision events.
- Classic TYPO3 installation from an extension ZIP without a Composer command
  or a separate HTTP Guard library.

## Quick start

> **Important:** Protection starts in `enforce` mode as soon as the extension is active.
> Existing integrations that call internal hosts, follow redirects to another
> origin, need an HTTP proxy or use unsupported request options are then denied.
> Install on a staging system first; the
> [rollout procedure](Documentation/AdministratorGuide/Setup.rst) describes an
> observation phase.

### Composer projects

Install the published 0.1 series from
[Packagist](https://packagist.org/packages/netresearch/nr-http-guard):

```bash
composer require netresearch/nr-http-guard:^0.1
```

Composer registers the extension automatically. In a new project, run
`typo3 setup` first: versions up to 0.1.5 stop this command while the extension
is installed. Version 0.1.5 is an alpha for evaluation; see
[the installation guide](Documentation/Installation/Index.rst) for the supported
Core and transport requirements.

### Classic TYPO3

Install `nr_http_guard` from the
[TYPO3 Extension Repository](https://extensions.typo3.org/extension/nr_http_guard).
Activate the extension in the Extension Manager and rebuild the system and
dependency injection caches.

For a manual installation from [GitHub releases](https://github.com/lufox-digital/typo3_http_guard/releases),
extract the source archive and copy the contents of its `nr-http-guard/`
directory into `typo3conf/ext/nr_http_guard/`, then activate and rebuild caches.
Use the TER package for the Extension Manager's ZIP import.

The supported official TYPO3 archive supplies the third-party runtime
dependencies. Keep the extension's `composer.json`: TYPO3 uses its class-loading
metadata in classic mode too. No separate HTTP Guard library is needed.

### Verify the installation

Default SSRF protection is active after installation and activation. No endpoint
configuration is required for ordinary public HTTP requests.

Validate the installation and runtime in a Composer project:

```bash
vendor/bin/typo3 cache:flush
vendor/bin/typo3 http-guard:config-check
vendor/bin/typo3 http-guard:doctor
```

`doctor` exits with code 0 and reports `"protected":true` when the supported
protected mode is active. Exit code 2 marks an explicitly unprotected mode,
exit code 3 an invalid configuration, a configured proxy or an unsupported
capability.

Evaluate a URL against the policy without sending a request:

```bash
vendor/bin/typo3 http-guard:policy-check http://169.254.169.254/latest/meta-data/
```

```json
{"mode":"enforce","decision":"deny","reasonCode":"address_forbidden","profileId":null,"policyRevision":"9462136eeb9d6458b2fe960c900ff528c8173346a23568e1855ef079ce7da988","httpSent":false,"diagnosticOnly":true}
```

The command exits with code 2 for a denial. The output above belongs to the
default policy; the value of `policyRevision` changes with the policy.

Classic installations use their Core CLI entry point instead. These diagnostic
commands send no destination HTTP request. Follow the
[rollout guide](Documentation/AdministratorGuide/Setup.rst) and test both a public
destination and a rejected internal destination through your application's
actual client path.

## Developer example

The examples are taken from the
[developer guide](Documentation/DeveloperGuide/Index.rst) and its
[how-to recipes](Documentation/DeveloperGuide/HowTo.rst). They were last run on
2026-12-24 with the code of commit `b6454cd`, on TYPO3 13.4 with Guzzle 7 and on
TYPO3 14.3 with Guzzle 8. The complete classes are stored as separate files:
[`_PublicApiClient.php`](Documentation/DeveloperGuide/_PublicApiClient.php),
[`_ErpOrderService.php`](Documentation/DeveloperGuide/_ErpOrderService.php) and
[`_RemoteDocumentFetcher.php`](Documentation/DeveloperGuide/_RemoteDocumentFetcher.php).
GitHub's preview of the English manual pages shows only these file names in
place of the classes; the rendered manual includes them.

### Public destinations: existing code keeps working

An ordinary `RequestFactory` call is guarded automatically and may reach public
internet addresses only. Catch the policy denial separately: it implements the
PSR-18 `ClientExceptionInterface`, but it is not a Guzzle exception.

```php
use GuzzleHttp\Exception\GuzzleException;
use Netresearch\HttpGuard\OutboundPolicyExceptionInterface;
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
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [
    'schemaVersion' => 1,
    'mode' => 'enforce',
    'resolver' => ['staticHosts' => ['erp.internal.example' => ['10.23.4.12']]],
    'tls' => ['requireVerification' => true],
    'endpoints' => [
        'erp-orders' => [
            'origin' => 'https://erp.internal.example:8443',
            'allowedCidrs' => ['10.23.4.12/32'],
            'methods' => ['GET', 'POST'],
            'redirects' => 'none',
            'allowLoopback' => false,
            'purpose' => 'Order reconciliation with the internal ERP',
            'owner' => 'ERP team',
            'reviewAfter' => '2027-01-15',
            'expiresAt' => '2027-04-01T00:00:00Z',
        ],
    ],
];
```

This example assigns the whole policy array. A later assignment of the whole
array replaces it without an error, so if `additional.php` already contains a
policy, add the `endpoints` and `resolver.staticHosts` entries to that array
instead of appending a second one.

Bind a PSR-18 client to the profile in the service configuration. The profile
ID is written once in trusted configuration and is never taken from a request:

```yaml
services:
  vendor.site_package.erp_client:
    class: Psr\Http\Client\ClientInterface
    factory: ['@Netresearch\HttpGuard\EndpointClientFactoryInterface', 'forEndpoint']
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
`Netresearch\HttpGuard\PublicFetchClientInterface` and call `fetch()`. Public
Fetch sends GET and HEAD requests only, without credentials, cookies or custom
headers, and may follow redirects to other public origins. Validate the
unchanged URL string before creating a PSR-7 URI object;
[`_RemoteDocumentFetcher.php`](Documentation/DeveloperGuide/_RemoteDocumentFetcher.php)
shows the complete class.

## Documentation

Read the [English manual](https://docs.typo3.org/p/netresearch/nr-http-guard/main/en-us/)
or the [German translation](https://docs.typo3.org/p/netresearch/nr-http-guard/main/de-de/)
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
| Use the client APIs | [Client APIs and raw URL handling](Documentation/Api/Index.rst) |
| Operate, change policy and roll back | [Diagnostics, operations and rollback](Documentation/Operations/Index.rst) |
| Understand the protection model and its limits | [Security boundaries and limitations](Documentation/Security/Index.rst) |
| Find a short answer or a term | [FAQ](Documentation/Faq/Index.rst), [glossary](Documentation/Glossary/Index.rst) |
| Work on the extension itself | [Development and verification](Documentation/Development/Index.rst), [architecture decision records](Documentation/Adr/Index.rst) |

## Frequently asked questions

### What is SSRF?

Server-side request forgery: an attacker makes the server send a request to a
destination of the attacker's choice, typically an internal service,
`localhost` or a cloud metadata address such as `169.254.169.254`. Typical
entry points are URL fields, imports and redirects.

### Do I have to change existing code?

Not for requests to public destinations through `RequestFactory`. In `enforce`
mode, calls to internal hosts, redirects to another origin, proxies and
unsupported request options such as `stream`, `curl` or `debug` are denied and
need a change.

### How do I allow a request to an internal system?

Define an endpoint profile with the origin, the methods and a narrow address
range, and inject a client bound to it with
`EndpointClientFactoryInterface::forEndpoint()`. A profile never opens the
internal address for ordinary requests.

### Does it work behind an HTTP proxy?

No. A configured TYPO3 `HTTP.proxy` setting, a `proxy` request option or a proxy
variable in the process environment (`HTTP_PROXY`, `HTTPS_PROXY`, `ALL_PROXY`
or `NO_PROXY` in any letter case) ends in `proxy_unsupported`.

### Does it protect every outbound connection of TYPO3?

No. It protects TYPO3's registered HTTP path. See [Limitations](#limitations).

### Can I test without blocking anything?

Yes. In `observe` mode the guard evaluates the target and the options of each
request and sends the request anyway. It logs `would_deny` for a request that
`enforce` would deny, and `unverifiable` for a proxy, an unsupported request
option or runtime and a host name that cannot be resolved; both fail in
`enforce` mode. A redirect that `enforce` would refuse is logged as
`would_deny` with `redirect_forbidden` and followed; versions up to 0.1.5 do not
report redirects in this mode. The mode provides no protection and no address
pinning. Step 3 of the
[rollout guide](Documentation/AdministratorGuide/Setup.rst) explains how to
evaluate the events.

### Is there a backend module or a dashboard?

No. Decisions are written as log events; statistics are derived from these
logs. See [auditing](Documentation/AdministratorGuide/Auditing.rst).

### Is it ready for production?

HTTP Guard is an alpha for evaluation. Neither a human security review nor
a representative operator pilot has been completed. See
[Security and release status](#security-and-release-status).

More questions are answered in the [manual's FAQ](Documentation/Faq/Index.rst).

## Limitations

- **Alpha status.** Every published version is intended for evaluation.
- **TYPO3's HTTP path only.** The guard covers the registered `RequestFactory`
  path, factory-created clients, bound clients and Public Fetch. Clients created
  with `new \GuzzleHttp\Client()`, direct cURL or socket calls, third-party SDKs
  with their own HTTP stack and requests during early bootstrap are outside the
  guard. With Guzzle 7, a request that passes its own `handler` request option
  replaces the handler stack and is not covered. The same applies to requests
  sent after code has replaced the whole `HTTP.handler` array once TYPO3 has
  booted.
- **HTTP and HTTPS only.** Other protocols such as FTP, SFTP, SSH, SMTP or
  database connections are not checked.
- **No proxy support.** Requests through an HTTP proxy are denied.
- **No size or duration limits.** HTTP Guard limits neither the response size
  nor the total duration. Set `timeout` and `connect_timeout`; TYPO3's default
  `HTTP.timeout` of `0` means no limit.
- **Restricted redirects.** Ordinary requests follow redirects only within the
  same scheme, host and port. Bound clients never follow redirects. With
  Guzzle 7, versions up to 0.1.5 apply this only to the status codes 301, 302,
  303, 307 and 308. The [security chapter](Documentation/Security/Index.rst)
  lists all differences of the published versions.
- **Own DNS resolution.** Host names that exist only in `/etc/hosts` or need a
  search domain are not resolved. Add them to `resolver.staticHosts`.
- **New connection per request.** The controlled transport does not reuse
  connections.
- **`observe` and `disabled` do not protect.** `http-guard:doctor` reports these
  modes with exit code 2.
- **No statistics interface.** There is no backend module, dashboard or metrics
  endpoint; counters exist only in the memory of the PHP process.
- **Immutable policy snapshots.** After a policy change, rebuild caches and
  restart long-lived workers.

The complete list is in
[security boundaries and limitations](Documentation/Security/Index.rst).

## Requirements

The Composer ranges are **TYPO3 `^13.4.12 || ^14.3`** and **PHP `^8.2`**.
Core 13.4.12 is the first 13.4 release whose `RequestFactory::request()` accepts
the `$context` argument that the guarded factory requires.
Versions up to 0.1.4 need TYPO3 `^13.4.36 || ^14.3.8`, and their runtime check
rejects older Core patch releases; see the
[compatibility matrix](Documentation/Installation/Compatibility.rst).
PHP must also meet the chosen Core's requirements. Compatible updates within
these ranges can install and run without a new HTTP Guard release. The runtime
checks the actual Core parent API, middleware storage and cURL capabilities;
incompatible APIs or unsupported transport paths fail before a native send.

The protected transport supports these dependency ranges:

| Guzzle | Promises | PSR-7 |
|---|---|---|
| `^7.15.2` | `^2.5.1` | `^2.13.0` |
| `^8.2` | `^3.0.2` | `^3.1` |

These minima provide the required transport APIs. Each lease can create only one
native handle, independently of Guzzle's private retry counters. Composer must
resolve a compatible complete graph within the supported majors. TYPO3 itself
permits Guzzle 8 only from 13.4.35 and 14.3.7; with older releases Composer
installs Guzzle 7.

The [verification report](Documentation/Development/Verification.rst) separates
fixed source-bound test runs from the current compatibility checks. Historical
kernel coverage spans PHP 8.2–8.5; that does not claim that every future PHP
version or framework/PHP combination has already been tested. Classic extension
metadata allows TYPO3 13.4.12–14.3.99 and PHP 8.2.0–8.99.99. Its TYPO3 upper bound
is narrower than Composer's caret ranges. The contiguous TER notation cannot
express the separate Core 14 minimum; the runtime rejects Core 14.0–14.2. Core's own PHP requirements and runtime
capability checks still apply.

The recorded semantic-contract snapshot passes five complete Unit/native
executions on PHP 8.5.10: **201 tests and 2,405 assertions each**, covering four distinct SDK
version tuples including both supported SDK minima. The verification report
records the actual versions, source hashes and separate Core process results.

The host also needs `ext-curl`, `curl_multi_exec`, a supported libcurl and access
to controlled DNS servers or configured static host entries. Process proxy
variables are not supported. See [the installation requirements](Documentation/Installation/Index.rst)
for the complete runtime contract.

## Security and release status

Version 0.1.5 is an alpha for evaluation. Alpha development and merging
proceed after independent agent review, resolved findings and green applicable
checks; no additional human approval or operator-pilot gate applies at this
stage. Neither a human security review nor a representative operator pilot is
claimed completed. They remain recommendations when assessing production use.
See the [assessment reconciliation](Documentation/Development/Reconciliation.rst)
for every frozen checkpoint, source-bound remediation and external
publication limits. Its measured scopes distinguish full-source Infection
runs from focused contract tests; a passing focused result does not establish
the full 90% mutation targets.

The public Codecov report for main commit `27a958a` is complete: **82.06% line
coverage**, with 2,141 hits among 2,609 measured lines in 63 files. Branch
coverage is not established by that report. The public Scorecard result keeps
its own source binding. OpenSSF Best Practices/Baseline registration remains
an external access gap: the exact public searches return no project ID, and
authenticated registration access is currently unavailable.
Project metadata and evidence-backed answers are prepared; no attained badge
level is claimed.

The [v0.1.1 release](https://github.com/lufox-digital/typo3_http_guard/releases/tag/v0.1.1)
provides signed archives, supplemental SBOMs and checksums. Its
[verification-only run](https://github.com/lufox-digital/typo3_http_guard/actions/runs/37964411091)
verified the existing signatures and archive provenance without republishing.
See [release provenance](Documentation/Development/ReleaseProvenance.rst) for
verification commands and scope; this is no SLSA level 3 certification.

The guard covers the documented registered TYPO3 path and factory-created
clients. Direct cURL calls, custom sockets, early bootstrap requests and unrelated
SDK clients require separate integration. The optional nr-vault migration is
documented in the [API guide](Documentation/Api/Index.rst) with an immutable
reference patch; the extension does not automatically protect Vault. Policy snapshots are immutable,
so changes require rebuilding clients and restarting long-lived workers.

Report vulnerabilities privately through
[GitHub's vulnerability reporting form](https://github.com/lufox-digital/typo3_http_guard/security/advisories/new).

## Contributing

Follow [CONTRIBUTING.md](CONTRIBUTING.md) for development setup, local hooks,
review and signed Conventional Commits with DCO sign-off. Report vulnerabilities
through [SECURITY.md](SECURITY.md), using the private reporting channel.

## Development

Install development tools with `composer install`; they live under `.Build/vendor/`.
CaptainHook installs a commit-message hook, a pre-commit hook for staged secrets
and quality checks, and a pre-push hook that runs the Unit tests. Use
`composer check:harness`, `composer check:secrets` and `composer check:local` for
the corresponding repository checks. CI remains the authoritative merge gate.

The following figures are the record of 2026-10-10 (commit `45273b9`); later
changes added tests. The integrated offline Unit suite passed **1,535 tests and
7,199 assertions** on each genuine Core 13/Guzzle 7 and Core 14/Guzzle 8 graph on
PHP 8.5.11. Kernel and actual Core 13/14 level 10 analysis, architecture and
Rector passed. The recorded style dry run proposed no changes in **196 files**
across the separate extension/test/tool and embedded-kernel scopes. These local
results retain their source bindings and are separate from final remote checks.
The complete local quality run and 118 Build-tool controls passed against
850 unchanged working files and 21,601 unchanged installed dependency files.
This freeze precedes generated reports/manuals and checksum guard and baseline
corrections; those later corrections retain separate current validation.

The completed native all-source run passed the unchanged 90%/90% targets:
**90.43% MSI and 91.54% Covered MSI** across 3,794 mutants, with no skipped
or ignored mutants. All 263 measured inputs and 21,601 installed dependency
files remain unchanged; 3,424 mutants are killed by tests. Earlier scores
retain their historical source scopes. The named GitHub policy reference measures
**0.604912 ms p95** against 2 ms on its separately recorded source and runtime.
The per-ID report preserves all 940 original IDs and historical outcomes.
See the [reconciliation](Documentation/Development/Reconciliation.rst).

The TYPO3 adapter is under `Classes/`; its embedded security core is under
`Classes/HttpGuard/`. Both namespaces belong to this one extension. Unit tests,
controlled wire fixtures and reproduction runners are documented in the
chapter [Development and tests](Documentation/Development/Index.rst).

The manual contains [current verification](Documentation/Development/Verification.rst)
and the [original requirement IDs](Documentation/Development/Requirements.rst).
Maintained source-bound summaries live under `Build/Reports/Assessment/`;
the manual links immutable historical specifications and execution records.

Use [GitHub issues](https://github.com/lufox-digital/typo3_http_guard/issues) for bugs
and feature requests. Changes to supported versions, transport options or policy
permissions require the relevant source review and test evidence.

## Credits and contributors

Maintained by [Lufox Digital GmbH](https://www.lufox.de/).
[GitHub contributors](https://github.com/lufox-digital/typo3_http_guard/graphs/contributors)
records the actual project contributions. See [CONTRIBUTING.md](CONTRIBUTING.md)
for participation and review.

## License

The extension is licensed under [GPL-2.0-or-later](LICENSE.txt). The embedded
security core retains its [MIT license](LICENSE-HttpGuard.txt) and copyright
notices. See [LICENSES.md](LICENSES.md) for the package's license mapping.

The Lufox icon at Resources/Public/Icons/Extension.svg is distributed under the
license of the extension, GPL-2.0-or-later. Lufox and its logo are trademarks of
Lufox Digital GmbH; the license grants no trademark rights.

Copyright (c) 2026 [Lufox Digital GmbH](https://www.lufox.de/).
