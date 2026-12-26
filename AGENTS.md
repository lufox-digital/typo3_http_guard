<!-- Last Updated: 2026-12-26 | Last verified: 2026-12-26 -->
# HTTP Guard agent guide

## Overview

HTTP Guard is one TYPO3 extension, `lf_http_guard`. It checks the outbound HTTP requests of TYPO3 and refuses internal targets (SSRF protection); its embedded security kernel does not depend on TYPO3.
Read the nearest scoped instruction and the user's request before changing a file.
Explicit user authorization takes precedence over repository guidance.

## Setup

Use PHP within the range in [composer.json](composer.json), Composer, Git, Python 3 with virtual-environment support and Bash.
Install development dependencies with `composer install`; CaptainHook installs the enabled hooks.
Use an isolated branch. Keep environment credentials outside Git. Unit tests need no database server; the control center and statistics tests use an in-memory SQLite database, and `composer ci:test:php:backend` uses SQLite by default. Both need the PHP extension `pdo_sqlite`.
Install Python build requirements in an isolated environment as described in [CONTRIBUTING.md](CONTRIBUTING.md).

## Commands

| Task | Command |
| --- | --- |
| Agent guidance, documented commands and hook/CI consistency | `composer check:harness` |
| Staged secret detection | `composer check:secrets` |
| Local deterministic quality checks | `composer check:local` |
| PHP style, without rewriting | `composer ci:test:php:cgl` |
| Curated static analysis | `composer ci:test:php:phpstan` |
| Offline extension and kernel Unit tests | `composer ci:test:php:unit` |
| Native controlled transport tests | `composer ci:test:php:functional` |
| Booted TYPO3 with the guard and the backend module | `composer ci:test:php:backend` |
| Build scripts, workflows, changelogs and packaging, with the Python requirements from above | `python3 -m unittest discover -s Tests/Build -p 'test_*.py'` |
| Deterministic extension archive | `python3 Build/Scripts/build-extension.py --output .Build/lf_http_guard.zip` |

```bash
composer check:harness
composer check:local
```

See [development commands](Documentation/Development/Index.rst) and [real Core fixtures](Build/Fixtures/README.md).
The [Makefile](Makefile) imports the shared extension targets; `make help` lists them all. Use `make quality`,
`make test-unit`, `make test-functional`, `make rector`, `make architecture`,
`make fuzz`, `make mutation` and `make performance` for the corresponding checks and `make package` for the archive.
Do not claim tests passed from command existence; retain actual results and source bindings.

## Architecture

The adapter supplies TYPO3 configuration, middleware registration and diagnostics.
The embedded kernel has no TYPO3 globals or Vault secrets. It owns policy, DNS and native transport controls.
See [ADR-0015: one installable extension](Documentation/Adr/ADR-0015-SingleExtension.rst), the [ADR index](Documentation/Adr/Index.rst) and [security boundaries](Documentation/Security/Index.rst).

## File Map

| Area | Entry point |
| --- | --- |
| TYPO3 integration | [Classes/Http/RawRequestFactoryRegistration.php](Classes/Http/RawRequestFactoryRegistration.php) |
| Kernel policy and transport | [Classes/HttpGuard/](Classes/HttpGuard/) |
| Decision statistics: recording and storage | [Classes/Statistics/](Classes/Statistics/), [ADR-0021](Documentation/Adr/ADR-0021-DecisionStatistics.rst) |
| Control center: figures and risk levels, backend module | [Classes/Analysis/](Classes/Analysis/), [Classes/Backend/](Classes/Backend/) |
| Services and registry | [Configuration/Services.yaml](Configuration/Services.yaml) |
| English manual and German localization | [Documentation/](Documentation/) |
| Source-bound qualification | [Documentation/Development/Verification.rst](Documentation/Development/Verification.rst) |
| Scoped PHP instructions | [.github/instructions/php.instructions.md](.github/instructions/php.instructions.md) |
| Scoped test instructions | [.github/instructions/tests.instructions.md](.github/instructions/tests.instructions.md) |

## Golden Samples

| Change | Read first |
| --- | --- |
| Endpoint policy | [Classes/HttpGuard/PolicyEngine.php](Classes/HttpGuard/PolicyEngine.php) |
| Core compatibility | [Classes/Http/RequestFactoryCompatibility.php](Classes/Http/RequestFactoryCompatibility.php) |
| Native I/O | [Classes/HttpGuard/NativeOperation.php](Classes/HttpGuard/NativeOperation.php) |
| Native security regressions | [Tests/HttpGuard/Integration/](Tests/HttpGuard/Integration/) |

## Utilities

Reuse the policy/normalization code and `NativeOperation`; avoid alternative request or DNS paths.
See `Build/Scripts/check-composer-qualification.py` for support-range and fixture checks.
See `Build/Scripts/check-synthetic-fixtures.py` for exact synthetic TLS fixture validation.

## Heuristics

Preserve semantic dependency ranges and supported security floors. A successful solver does not prove native behavior.
Use source comparison and real Core/native qualification for new API shapes, supported majors or transport changes.
Keep English project metadata; extend both manual languages when changing documented behavior. Update the German `.de.md` counterparts of `README.md`, `CONTRIBUTING.md` and `SECURITY.md` in the same change.
A sentence about a refusal, a pinned address or a report names the mode it holds in (enforce, observe, disabled); check each new sentence against all three.

## Workflow

Read [CONTRIBUTING.md](CONTRIBUTING.md), make a focused change, and run the relevant tests.
Use Conventional Commits, a cryptographic signature and a matching DCO sign-off.
**Changelog:** Every `feat` or `fix` that users of the extension can notice adds an entry under "Unreleased" to [CHANGELOG.md](CHANGELOG.md) (at the end of the list Added, Security, Fixed, Changed or Removed), [Documentation/Changelog.rst](Documentation/Changelog.rst) and its [German page](Documentation/Localization.de_DE/Changelog.rst) in the same pull request. Changes to the build, the tests and the website add none.
Hooks enforce local checks; CI and protected branch gates remain authoritative.
Resolve review findings and repeat independent review before merging with green applicable checks.
User-approved alpha work can proceed without a separate human acceptance gate; never describe agent review as human security review.

## Testing

Unit tests are offline. Native tests use dedicated Docker TCP/HTTP counters and must run serially per shared target.
`HTTP_GUARD_TEST_AUTOLOAD` selects the installed SDK/Core loader; do not substitute mocks for real ABI proof.
`-f` or `HTTP_GUARD_FIXTURE` selects a prepared genuine Core fixture for the
[Functional entry points](Tests/Functional/); integration, classic and mode routes
validate the actual fixture Core before execution.
Selected Functional containers use the official `suite_http_guard_functional`
hook with the pinned image, bounded project mount and separately prepared Core
witnesses. These suites and the native suite use ephemeral host-network containers; generic
suites retain the shared runner. The probe may load only the installed Semver
tool namespace when a production fixture omits it, never a second dev Core
autoload graph. Keep the 27 routing controls separate from real Core/wire proof.
The recorded Functional routes used PHP 8.5.11 on host and 8.5.10 in containers.
Preserve historical evidence as history. Record actual versions, exit codes, counts and limits for fresh runs.

## Boundaries

Preserve denial before send, endpoint binding, immutable snapshots, DNS pinning and single-use native handles.
Do not add fallback handlers, suppress dependency advisories or weaken tests to turn a failure green.
Do not edit vendor trees, generated artifacts, captured originals or archived fixture locks.
Do not commit credentials, bypass hooks, push directly to protected main or merge with unresolved findings.
Publication and deployment require the user's authorization; do not infer it from implementation work.
