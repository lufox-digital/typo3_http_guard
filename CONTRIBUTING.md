# Contributing

**English** · [Deutsch](CONTRIBUTING.de.md)

HTTP Guard is one TYPO3 extension with an embedded security kernel.

## Where to start

| Goal | Start here |
| --- | --- |
| Use HTTP Guard in a project or an extension | [Developer guide](Documentation/DeveloperGuide/Index.rst) |
| Roll out and operate HTTP Guard | [Administrator guide](Documentation/AdministratorGuide/Index.rst) |
| Change the extension itself | This document and the [Development](Documentation/Development/Index.rst) chapter |
| Report a vulnerability | [SECURITY.md](SECURITY.md), through the private reporting channel only |

## Commits and review

Use an isolated branch and pull request. Resolve review findings, repeat
independent review and merge only after the applicable protected checks pass.
Alpha work does not require an additional human acceptance. An agent review is
recorded as agent review; it is never evidence of a human security review or a
completed operator pilot.

Use Conventional Commits and cryptographically signed commits. Include a
matching `Signed-off-by:` trailer under the
[Developer Certificate of Origin](https://developercertificate.org/), for example
with `git commit -S -s`. Describe the problem, resulting behavior, meaningful
validation and remaining limitations. Keep captured originals and historical
reports unchanged.

A change that users of the extension can notice needs an entry in three files, in
the same pull request: `CHANGELOG.md`, `Documentation/Changelog.rst` and
`Documentation/Localization.de_DE/Changelog.rst`. Add it under "Unreleased" (German:
"Unveröffentlicht"), in `CHANGELOG.md` at the end of the fitting list. Changes to
the build, the tests and the website get no entry. The three files list the same
releases with the same dates; a build test compares them.

The [Lufox code of conduct](https://github.com/lufox-digital/.github/blob/main/CODE_OF_CONDUCT.md)
applies. Use [GitHub issues](https://github.com/lufox-digital/typo3_http_guard/issues)
for bugs and feature requests. Report vulnerabilities privately through
[SECURITY.md](SECURITY.md). Ownership routing is defined in
[CODEOWNERS](.github/CODEOWNERS); the current verified maintainer is
[@CybotTM](https://github.com/CybotTM). AI contributors also read
[AGENTS.md](AGENTS.md) and the applicable scoped instructions.

## Development setup

Use PHP and dependencies within [the supported ranges](Documentation/Installation/Index.rst),
Composer, Git, Bash and Python 3 with virtual-environment support:

```bash
git clone https://github.com/lufox-digital/typo3_http_guard.git
cd typo3_http_guard
composer install
```

Development tools are installed in `.Build/vendor/`; they are excluded
from the extension package. The library root does not track `composer.lock`.
Disposable qualification fixtures keep their own reproducible graphs.

Python build controls and coverage normalization also require `jq` and the
development dependencies in `Build/requirements.txt`. Install the latter in an
isolated environment:

```bash
python3 -m venv .Build/python
.Build/python/bin/python -m pip install --requirement Build/requirements.txt
source .Build/python/bin/activate
python3 -m unittest discover -s Tests/Build -p 'test_*.py'
```

These Python dependencies are excluded from the TER package. CI creates its own
temporary environment before running the same build controls.

Normal development installs activate CaptainHook. The commit-message hook
checks Conventional Commits and DCO; the pre-commit hook checks staged blobs for
secrets before deterministic local quality checks; the pre-push hook runs the
Unit tests (`composer ci:test:php:unit`). Missing required tools or a
failed check produces a failure. Each isolated checkout needs its own dependency
installation and hook setup: without `.Build/vendor` it refuses commits and pushes.
`composer install` keeps existing hooks. Renew older ones, which ignored missing
tools, with
`bash Build/Scripts/captainhook.sh install --force --only-enabled --configuration=Build/captainhook.json`.
CI fixture installs may explicitly disable scripts or plugins for their disposable
purpose; that is not a passing local-hook test.

```bash
composer check:harness
composer check:secrets
composer check:local
```

`composer check:harness` also starts the commands that this guide, `AGENTS.md`, the
README, the fixture guide and the development page of the manual name, up to the
point where a command has accepted its arguments. It fails when a script, an option,
a make target or a Composer script that they name does not exist.

The staged secret checker reads changed Git index blobs, including renames and
unusual filenames. It uses the installed typed token detectors and a PEM private
key check. It does not guarantee detection of every secret format. Exact
synthetic fixture exceptions are path- and hash-bound; an altered or copied key
is rejected. CI also runs the broader history scanner.

## Local verification

| Command | Scope | Needs |
| --- | --- | --- |
| `composer ci:test:php:cgl` | PHP style, dry run | – |
| `composer ci:test:php:rector` | PHP modernization, dry run | – |
| `composer ci:test:php:phpstan` | Curated kernel and actual Core static profiles | – |
| `composer ci:test:php:unit` | Offline adapter and kernel Unit tests | No proxy variables in the environment; see [pitfalls in test environments](Documentation/DeveloperGuide/Testing.rst) |
| `composer ci:test:php:functional` | Controlled native transport tests | Docker, `flock`, `openssl`, `curl`, Python 3, IPv6 on the loopback interface and the free ports 18090, 18091, 18443 and 18444 |
| `composer ci:test:php:backend` | Guard and backend module in a booted TYPO3 on SQLite | PHP extension `pdo_sqlite` |
| `composer ci:test:php:architecture` | Declared architecture boundaries | – |
| `composer ci:test:php:mutation` | Infection mutation analysis of all of `Classes/` | Xdebug or PCOV |
| `composer ci:test:php:fuzz` | Deterministic input/property checks | – |
| `composer ci:test:php:performance` | Recorded normalization/classification/policy benchmark | – |

See [Development](Documentation/Development/Index.rst),
[genuine Core fixtures](Build/Fixtures/README.md) and
[source-bound verification](Documentation/Development/Verification.rst) for inputs and actual reproduction.
A command's existence is not an execution result. Keep tests, coverage,
architecture controls, targeted security mutants, Infection scores and
performance measurements separate.

Native tests require dedicated Docker targets and must run serially when
sharing TCP/HTTP counters. They must not contact production endpoints. Offline
Unit tests need no database server; the tests of the control center's read
model and recorder use an in-memory SQLite database and need the PHP extension
`pdo_sqlite`, which `require-dev` declares. The suite that boots TYPO3 uses
SQLite too, and CI also runs it on MySQL and PostgreSQL. The comment in
`Build/phpunit-backend.xml` names the variables for another database server.

Render the English and German manuals with the
[documented renderer](Documentation/Development/Index.rst). Build the extension
ZIP twice and compare the archives. Development tools, agent instructions,
evidence and synthetic private keys must stay outside the installable package.

## Documentation changes

The manual lives in `Documentation/` (English, the primary language) and in
`Documentation/Localization.de_DE/` (German). Change both languages in the same
pull request and give new or changed pages the same place in the page tree and
the same reference labels in both languages. Dated evidence pages under
`Documentation/Development/` are historical records and are not rewritten; the
German manual condenses them, has no `VerificationSnapshots` page and lacks
three of their labels. `README.md`, `CONTRIBUTING.md` and `SECURITY.md` have German
counterparts with the suffix `.de.md`; update them together. `AGENTS.md`,
`CHANGELOG.md`, `LICENSES.md` and tool-bound files are maintained in English
only.

Complete example files of the English manual are stored next to the page as
`_Name.php` or `_Name.yaml` and included with `literalinclude`. The German
pages carry the same examples inline as `code-block` instead of a second
file: SonarCloud analyses `Documentation/` as source code and reports a
copied example file as duplicated new code. Translate only comments and
descriptive values such as `purpose` and `owner`; keep the rest of the code
identical in both languages.

State only what the code on the branch does: verify commands, option names,
defaults and reason codes against the source or by running them, and do not
describe unreleased or planned features as available. German terminology
follows the [glossary](Documentation/Localization.de_DE/Glossary/Index.rst).

## Security-sensitive changes

Preserve endpoint binding, immutable policy snapshots, fail-closed capability
checks, controlled per-attempt transports and denial before native send. A lease
must allocate at most one native handle, including hidden SDK retries and
reentrant body preparation. Do not weaken controls or add transport fallbacks.

Compatible patches and minors within the semantic ranges require no extension
release. Changes to minima, supported majors, transport behavior, address data
or public APIs require source comparison and the applicable policy, wire, Core
and mutation tests. A successful Composer solver alone does not prove native
behavior. Retain exact source/version bindings for new results.

Renovate owns Composer and Actions updates. GitHub vulnerability alerts remain
enabled; a separate Dependabot version-update configuration is not used.
Historical evidence and frozen fixture locks are excluded from update discovery.
Core/SDK and vulnerability updates require dashboard approval and qualification;
their automated merge is disabled. Fixed fixtures retain reproducible snapshots.
Four floating Core 13/14 and Guzzle 7/8 native rows run on pull requests and weekly
schedules, separately from historical measurements.

Renovate also moves the exact TYPO3, Guzzle, Promises and PSR-7 versions in
`ci.yml`, `verification.yml` and `security.yml`, after the same approval and in one
pull request for all three files. Composer refuses such a version as soon as an
advisory names it. Every pull request then fails until the versions have moved, so
approve that update first.

Raise the manifests in `Build/Fixtures` by hand, as [its README](Build/Fixtures/README.md)
describes. The weekly Security run fails when Composer refuses one of them.

The same run compares the bundled address registers of IANA with those of today and
fails when a block was added, removed or changed. A new special-purpose block counts
as public until the bundled copy contains it. Treat such a failure like an advisory:
[the README of the corpus](Resources/Private/HttpGuard/data/security-corpus/README.md)
describes how to renew the registers.

## Publication and production use

Prepare a release with a pull request of its own. It sets the new version in
`composer.json` and in the other files that name it, which the Python tests
compare, and it gives the section of the unreleased changes in `CHANGELOG.md`
and in both changelog pages of the manual the version and the date. The release
workflow stops when `composer.json` names another version than the tag;
Packagist offers the tag all the same.

Tag only the commit that a push to `main` ended with, and only after CI,
Verification, Security and CodeQL have succeeded for that push. Packagist offers
a tag as soon as it is pushed and waits for no workflow. `release.yml` and
`ter-publish.yml` refuse every other commit; runs of pull requests, of the merge
queue and of the schedule do not count. If a run failed for a reason outside the
code, run its failed jobs again and then the release workflow.

Before a release, compare what `.bestpractices.json` says about settings and
releases with GitHub, and renew the dates of these entries.

The first release with the Lufox names, version 0.2.0, needs further steps on
Packagist, in TER and on docs.typo3.org, some of them before the names reach
`main`. [ADR-0022](Documentation/Adr/ADR-0022-LufoxNames.rst#adr-0022-consequences)
lists them.

Contributions do not authorize a new release or deployment. Published alpha
artifacts and their verification are documented in
[Release provenance](Documentation/Development/ReleaseProvenance.rst).
Signature/provenance validation, registry publication and hosted documentation
are distinct outcomes. Independent human review and a representative operator
pilot are recommended when assessing production use; neither has been completed,
and neither is an additional approval condition for alpha work.
