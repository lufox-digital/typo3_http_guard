# Security policy

**English** · [Deutsch](SECURITY.de.md)

## Supported scope

HTTP Guard 0.2.0 is an alpha for evaluation; there is no stable release yet.
The 0.1 and 0.2 releases have the former name `nr_http_guard`
(`netresearch/nr-http-guard`). From 0.3.0 on, releases are published only as
`lf_http_guard` on [TER](https://extensions.typo3.org/extension/lf_http_guard)
and as `lufox/lf-http-guard` on
[Packagist](https://packagist.org/packages/lufox/lf-http-guard); the manual
describes [how to switch](Documentation/Installation/Renaming.rst). The
[compatibility matrix](Documentation/Installation/Compatibility.rst) lists the
supported versions of PHP, TYPO3 and Guzzle. Compatible patch and minor
versions can run without a new extension release when all installed
dependencies fit together and the checks of TYPO3, Guzzle and cURL at runtime
succeed.

The registered TYPO3 RequestFactory path, the HTTP client in the TYPO3 container
and guard-created clients are protected. While TYPO3 boots, enforce mode refuses
the requests of the first two. Direct cURL/socket calls, clients of other SDKs and
other clients that code creates while TYPO3 boots require their own integration.
See [security boundaries](Documentation/Security/Index.rst).
The [administrator guide](Documentation/AdministratorGuide/Index.rst) describes
rollout, secure configuration, auditing and incident response.

During the alpha phase, development and merging require independent agent review,
resolved findings and green applicable checks. No additional human approval or
operator pilot is required. Neither a human security review nor a representative
operator pilot has been completed; both are recommended for assessing production
use, together with the
[checklists for operation](Documentation/AdministratorGuide/Pitfalls.rst).

## Reporting a vulnerability

Report vulnerabilities through
[GitHub private vulnerability reporting](https://github.com/lufox-digital/typo3_http_guard/security/advisories/new).
Do not put exploit details, private endpoints, credentials or customer data in a
public issue. Include the exact source commit, the versions of PHP, TYPO3 and
Guzzle, the policy mode, a minimal redacted configuration and a reproducible
request or test.

The [Lufox security policy](https://github.com/lufox-digital/.github/blob/main/SECURITY.md)
defines acknowledgment and coordinated disclosure. It states acknowledgment
within two business days and a fix or mitigation target of ten business days,
depending on severity. This alpha does not advertise a stable-version support
commitment. If a real secret has been exposed, arrange rotation through its owner
rather than merely deleting the visible value.

## Dependency and verification policy

Audit fresh production graphs separately for both supported Core majors. Fail
on any vulnerability advisory or an unavailable audit service. Core 13's upstream
abandoned `doctrine/annotations` warning is reported separately under the explicit
`--abandoned=report` policy; it is not an advisory ignore. Historical fixture locks
and their recorded exceptions live in byte-preserving archives and are never
current installation inputs. See [Dependencies](Documentation/Development/Dependencies.rst).

Known exploitable findings block release. Any justified exception must identify
the exact rule/advisory, affected scope, exploitability, owner and review date.
Never use a blanket ignore or rewrite old evidence to turn a finding green.

Use the applicable complete matrix for URI/address/DNS changes, middleware order,
resource lifetime, API changes or dependency minima/majors. Fixed rows preserve
exact snapshots; floating rows resolve latest compatible graphs. Real native
contacts, no-contact witnesses and ordinary Unit/coverage reports remain distinct
measurements. Each lease admits at most one native handle independently of
Guzzle's private retry counters.

## Secrets and findings

CaptainHook checks changed staged blobs before local quality checks. Its typed
token/PEM detectors are a local guard, not a guarantee of detecting every secret.
CI runs Betterleaks for broader history scanning and Opengrep at WARNING/ERROR;
CodeQL findings and workflow findings are triaged under the organization policy.
Modern PHP parser limitations and exact-rule exceptions must remain visible in
source-bound reports. A zero tool result is not a whole-repository security claim.

Synthetic TLS private keys are restricted to isolated test fixtures with exact
path/hash validation and no production trust. Do not commit runtime credentials,
private endpoints, caches or fresh test secrets. The source of downloaded research
originals stays documented. The `Set-Cookie` values in the response headers
captured with them, the files `*.headers.txt` in
`Resources/Private/HttpGuard/data/security-corpus/sources/`, are redacted; the
review-loop evidence records this.

## Release integrity and publication

The release workflow can publish GitHub artifacts, TER and Packagist packages and
request a TYPO3 documentation build. A successful signature check does not prove
registry or manual publication. The signed v0.1.1 archives, payload signatures,
checksums and archive provenance were independently verified by
[run 37964411091](https://github.com/lufox-digital/typo3_http_guard/actions/runs/37964411091).
This verification-only run did not republish or replace the release assets.

The release SBOMs list the GitHub Actions of the workflows, but neither the extension
nor a PHP package. Separate production security jobs generate SBOMs of the resolved
dependencies, which GitHub deletes after 14 days. The archive provenance does not
attest the release SBOMs. No SLSA level 3 certification or OpenSSF badge level is
claimed. The [English manual](https://docs.typo3.org/p/lufox/lf-http-guard/main/en-us/)
and [German manual](https://docs.typo3.org/p/lufox/lf-http-guard/main/de-de/)
are published on docs.typo3.org; both sources are also included in the extension.
