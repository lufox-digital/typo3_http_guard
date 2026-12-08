<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->

# Measurement reports (ADR-0020)

These are the JSON reports of the runs that
[ADR-0020](../../../../Documentation/Adr/ADR-0020-NativeCodeAndRustFfi.rst) and
its [evaluation](../../../../Documentation/Development/NativeCode.rst) quote.
They are exploratory measurements on one shared virtual machine on
2026-12-06 and no qualification evidence. The scripts that wrote them are in
the parent directory; its `README.md` has the commands. The reports of the
payload study (`payload-*`) have a section of their own at the end.

## Files

| File | Written by | Run |
| --- | --- | --- |
| `native-1.json` to `native-3.json` | `compare-native.php` | The series: three consecutive runs, started 01:17 to 01:19 UTC. |
| `baseline-1.json` to `baseline-3.json` | `measure-php-baseline.php --end-to-end` | The series: three consecutive runs, started 01:21 to 01:23 UTC. |
| `baseline-opcache.json` | `measure-php-baseline.php` with `opcache.enable_cli=1` | One run. |
| `baseline-jit.json` | The same with the tracing JIT | One run. |
| `policy-1.json` to `policy-3.json` | `Build/Scripts/benchmark-policy.php` | Three runs. |
| `web-sapi-series.json` | Summary of `web-sapi-probe.php` responses | 15 requests per configuration with PHP's built-in web server. |
| `rerun-native.json`, `rerun-baseline.json` | The two measurement scripts | One later run, started 02:42 and 02:43 UTC during an automated review of the proposal. |
| `differential-current.json` | `compare-native.php --skip-timings` | The differential test with the current revision of the prototype and the address texts with bytes from 0x80 up. |
| `baseline-4.json` to `baseline-6.json` | `measure-php-baseline.php --end-to-end` | The later series with the current revision, 11:11 to 11:17 UTC; each run directly before the like-for-like run with the same position. |
| `like-for-like-1.json` to `like-for-like-3.json` | `measure-like-for-like.php --rounds=21 --baseline=baseline-N.json` | The later series: comparisons with the same PHP values and the shares of a guarded request, 11:12 to 11:18 UTC. The payload series `jit`, its database share and `plain-2` ran on the same machine at the same time; `baseline-5.json` and `baseline-6.json` were taken while `plain-2` ran. |
| `baseline-7.json` to `baseline-9.json` | `measure-php-baseline.php --end-to-end` | The third series, 13:55 to 14:00 UTC; each run directly before the like-for-like run with the same position. |
| `like-for-like-4.json` to `like-for-like-6.json` | `measure-like-for-like.php --rounds=21 --baseline=baseline-N.json` (`schemaVersion` 2) | The third series, 13:56 to 14:01 UTC: as the later series, plus a second address form, a host resolved through a DNS server on loopback and the first load of the library in a new process. |
| `replaced/` | The same two scripts | The runs that the noise limit replaced, as the scripts wrote them: `baseline-5-attempt-1.json`, `baseline-6-attempt-1.json`, `like-for-like-2-attempt-1.json` and `like-for-like-3-attempt-1.json` of the later series, `baseline-7-attempt-1.json`, `baseline-8-attempt-1.json`, `like-for-like-4-attempt-1.json` and `like-for-like-5-attempt-1.json` of the third. |
| `web-sapi-helper.json` | One response of `web-sapi-probe.php` | Request code that uses the library through the two methods of the preloaded helper, with `opcache.preload_user=root`. |

`web-sapi-series.json` is not written by a script of this repository. A shell
loop requested the probe 15 times per configuration and collected two values
per response, in nanoseconds: `*_first` is the first FFI call of a request,
`*_repeated` the mean of 200 further calls in the same request. `true_*`
belongs to `ffi.enable=true`, `preload_*` to the preload script with
`opcache.preload_user=root`. `leak_handles` and `leak_first_refused` come from
20 requests to a router that created a classifier per request and never
released it; that router is not part of the repository.

In the later and the third series, `measure-like-for-like.php` runs all its
variants in the same rounds in a rotating order and records, per variant, the
CPU time of the process (`getrusage()`) and wall time per iteration. Its
`timings` give the median, the 25th and 75th percentile and the extremes of
21 rounds. Each run started `measure-php-baseline.php --end-to-end` first and
then `measure-like-for-like.php` with that report as `--baseline`. A run was
repeated when the CPU time of the guarded request in the baseline report
differed by more than a factor of 1.25 between its fastest and its slowest
round. In the later series that held for the second and third run of the
first attempt, with factors of 1.43 and 1.83 and medians of 513 µs and
661 µs; both repeats raised the median, to 705 µs and 808 µs. In the third
series the script applied the limit itself (`noise` in its report, exit
status 3). It held for the first and second run, with 1.32 and 1.38 and
medians of 648 µs and 631 µs, and both repeats lowered the median, to 639 µs
and 545 µs. The replaced reports are in `replaced/`. The first series was not
held to this limit: its baseline reports give factors of 1.089, 1.318 and
1.251. The 1-minute load average at the start of the published runs was
1.6 to 3.8 in the later series and 2.0 to 2.7 in the third; every report
records it, the like-for-like reports as the whole line of `/proc/loadavg` at
the start and at the end.

## What was edited

The record was renumbered from 0019 to 0020 after the series. In
`native-1.json` to `native-3.json`, `baseline-1.json` to `baseline-3.json`,
`baseline-opcache.json` and `baseline-jit.json` the text `ADR-0019 research`
in the field `purpose` was replaced with `ADR-0020 research`. Nothing else was
changed in any file.

## Which library was measured

| Revision | Size | SHA-256 | Used for |
| --- | --- | --- | --- |
| First revision of the prototype | 469,792 bytes | `b8c088360ef979d6162d247fcca788d811403058b7b3118ced882f1acd4eef43` | The series and the run at 02:42 UTC, timings and differential test. |
| Current revision | 472,352 bytes | `e5d6c0a96f7915ffb027ed57eee63d1059fec7ca5b879a3eb46cf98d31735420` | `differential-current.json` and the later two series (`like-for-like-*.json` and those in `replaced/`). |

The current revision checks the handle and the output capacity before the
batch call reserves memory, refuses a classification result whose text does
not fit, and drops a classifier after a caught panic. It classifies a packed
IPv4-mapped address as IPv4, as the PHP kernel does, refuses rules inside
`::ffff:0:0/96` and class identifiers above 65535. Its differential test also
compares the address family of the text result, every IPv4 address once more
as a mapped address in the batch call, every packed address in a call of its
own, two invalid batch calls and 256 adapters created one after the other.

## How the documentation computes its figures

A timing in a report of the first series is `timings.<label>.median_ns`, the
median of seven rounds. In `like-for-like-*.json` it is
`timings.<label>.cpu.median_ns`, the median CPU time of 21 rounds. A published
range is the lowest and the highest of these medians over the three reports of
a series. Speed-ups are taken from `ratios`, in `like-for-like-*.json` from
`ratios.cpu`.

Differences, shares and factors are computed inside each run first; the
published range is the lowest and the highest of the three results. Each
figure uses values of one report only. Such a figure cannot be recomputed
from the ends of two published ranges.

| Figure | Formula per run |
| --- | --- |
| What the guard adds to a Guzzle request | `guarded endpoint client (wall)` minus `plain Guzzle client (wall)` |
| Share of the policy evaluation in the guarded request | `PolicyEngine::evaluate() for the same request` divided by `guarded endpoint client (wall)` |
| Share of the policy evaluation in what the guard adds | The same evaluation divided by the difference in the first row |
| Share of the direct cURL call | `ext-curl directly, new handle (wall)` divided by `guarded endpoint client (wall)` |
| Share of one IPv4 classification | `AddressClassifier::classify(IPv4 private)` divided by `guarded endpoint client (wall)` |
| Classifier build in policy evaluations | `new AddressClassifier() (read, decode, validate, index)` divided by `PolicyEngine::evaluate(), 1 address(es), 128 profiles` |
| `assertSupported()` per request | Two times `RuntimeSupport::assertSupported()` |
| Cost of the `inet_pton()` wrapper | `  NativeOperation::attempt(inet_pton)` minus `  inet_pton() alone` |
| Saving per classification | `classify/<kind>/php` minus `classify/<kind>/native-drop-in`, for the four kinds |
| Saving for the address of the evaluation | (`batch64/php` minus `batch64/native-per-address`) divided by 64; the evaluation and this batch use addresses of the form `2001:4860:abcd:1::n` |
| Saving per DNS response | `dns/cname+2a/php` minus `dns/cname+2a/native-drop-in` |
| Saving for 64 addresses | `batch64/php` minus `batch64/native-per-address` |
| One call for 64 addresses without canonical text | `batch64/native-batch-from-text`; not like for like |
| Classifications that pay for `FFI::cdef()` | `cdef+abi` divided by the saving per classification |
| Classifications that pay for the first `FFI::cdef()` of a web request | Not a figure per run: the lowest `true_first` of `web-sapi-series.json` divided by the highest saving per classification of the first series, and the highest divided by the lowest |
| Helper process against a guarded request | `start a helper process and wait for it (/bin/true)` and `guarded endpoint client (wall)` of `baseline-1.json` to `baseline-9.json` and `rerun-baseline.json`, each range over these ten runs |
| Lines that PHP groups in ten seconds | Ten seconds divided by (`aggregate/php` divided by 200,000) |
| Speed-up like for like | Lowest and highest of `ratios` without `tables`, `batch64 one call` and `bulk10k one call` |
| Comparisons of the series | Sum of `cases` of the four domains in `native-*.json`; that test compared each case once |
| Distinct inputs of the series | `distinct` of `classify-text` in `native-*.json` plus `distinct` of `dns-decode` in `differential-current.json` (the same DNS inputs), plus the 12 grouping inputs; the packed addresses repeat accepted texts |
| Cases and comparisons of the current test | `differential.cases` and `differential.comparisons` of `differential-current.json`; its distinct inputs are `distinct` of `classify-text` plus `distinct` of `dns-decode`, plus the 12 grouping inputs |
| Like for like in the later and the third series | `ratios.cpu` of `like-for-like-*.json`: `batch64 per address`, `batch64 one call` and `tables after the validation of the corpus`; `batch64 one call as published` and `tables as published` repeat the variants of `compare-native.php` |
| Share of a guarded request with `n` addresses, later series | `shares.<n>` of `like-for-like-1.json` to `-3.json` (`schemaVersion` 1): `n` times the saving per address, divided by G + E(n) − E(1). The saving per address is `perAddress.savingDropInNs`, (`batch64/php` minus `batch64/native-per-address`) divided by 64; G is `guarded endpoint client (CPU of this process)` of the baseline report; E(n) is `evaluate/<n>`. `classification` uses `perAddress.phpNs` instead of the saving |
| The same share for the first series | The same formula with `native-N.json` for the saving, `baseline-N.json` for G and `PolicyEngine::evaluate(), n address(es), 128 profiles` for E(n), within each N |
| Share with `n` addresses of a form, third series | `forms.<form>.shares.<n>` of `like-for-like-4.json` to `-6.json` (`schemaVersion` 2): `n` times `forms.<form>.perAddress.savingDropInNs`, divided by G + E(n) − E(1). E(n) is `evaluate/<n>` for the form `2001:4860:abcd:1::n` and `evaluate/<n> 2600::/12` for `2600:4860:abcd:1::n`; the saving per address is (`batch64/php` minus `batch64/native-per-address`) divided by 64, with the suffix ` 2600::/12` for the second form. `classification` uses `perAddress.phpNs` |
| Share for a host resolved by DNS, third series | `dns.shares.<n>` for 1 and 64 records of the second form: the request is G + `evaluate-dns/<n>` − `evaluate/1 2600::/12`; `resolution` is (`evaluate-dns/<n>` minus `evaluate/<n> 2600::/12`) divided by the request, `decoding` is `decode/<n>/php` divided by it, `savingDecoding` is `decode/<n>/php` minus `decode/<n>/native-drop-in`, and `savingBoth` adds `n` times the saving per address of the second form |
| First load of the library, third series | `ffi/first-load in a new process` (one load per round in a new process) and `ffi/further loads in that process` (median of 200 loads in it); `forms.<form>.perAddress.addressesPayingTheFirstLoad` is the median first load divided by the saving per address of the form |
| Noise of a run | `noise.baselineSpread` of `like-for-like-4.json` to `-6.json` and of the third series' reports in `replaced/`: `max_ns` divided by `min_ns` of `guarded endpoint client (CPU of this process)` in the baseline report; above `noise.limit` (1.25) the run is too noisy. For earlier baseline reports the same quotient of their values |

The figure for precompiled tables with the opcode cache is the value
`what-if: require precompiled tables (opcache on)` of `baseline-opcache.json`
and of `baseline-jit.json`: two single runs.

## Dependency counts of Rust HTTP clients

The evaluation quotes how many packages two clients lock. The counts were
taken on 2026-12-06 in an empty crate, once per client:

```bash
cargo add ureq@=3.6.0
```

```bash
cargo add reqwest@=0.13.5
```

then, in each crate:

```bash
cargo generate-lockfile
```

```bash
grep -c '^\[\[package\]\]' Cargo.lock
```

```bash
cargo tree -e normal --target x86_64-unknown-linux-gnu --prefix none | sed 's/ (\*)$//' | sort -u | wc -l
```

Both results include the crate itself, so one is subtracted: 51 locked
packages and 26 normal dependencies for the target with ureq, 172 and 94 with
reqwest. The crates and lock files are not kept.

## Reports of the payload study

The second prototype in `../payload/` wrote these reports. Its `README.md`
has the commands, its `RESULTS.md` reads the figures, and
`payload-summary.md` holds every figure series by series.

| File | Written by | Run |
| --- | --- | --- |
| `payload-plain-1.json` to `payload-plain-5.json` | `compare-payload.php` | Five plain series of the workloads, started 11:01 to 11:37 UTC. |
| `payload-jit.json` | `compare-payload.php` with OPcache and the tracing JIT | One series, 11:08 UTC. |
| `payload-unsettled.json` | `compare-payload.php` without returning memory between implementations | One series, 11:29 UTC. |
| `payload-db-plain-1.json` to `payload-db-plain-3.json`, `payload-db-jit.json` | `measure-db-share.php` | The database share, each directly after the workload series of the same name, 11:04 to 11:25 UTC. |
| `payload-memory.json` | `measure-payload-memory.php` | Peak memory, one process per implementation, 11:32 UTC. |
| `payload-wire.json` | `measure-wire-sizes.php` | Bytes on the wire and decompression, 12:00 UTC. |
| `payload-labels-1.json` to `payload-labels-3.json` | `measure-label-files.php` | The label files of TYPO3 Core at commit `9da8f0d`, three series from 12:39 to 12:41 UTC. |
| `payload-summary.md` | `summarize-payload.php` | Generated from all `payload-*.json` reports; not edited by hand. |
| `csv-pcre-1.json` to `csv-pcre-3.json` | `compare-payload.php --only=csv --csv-pcre` | The CSV workloads with one `preg_match_all()` as a further PHP reader, 2026-12-08, 09:09 to 09:22 UTC, on another machine (Xeon at 2.10 GHz) while other jobs ran on it; only ratios within these series are compared. |
| `csv-pcre-db-1.json` to `csv-pcre-db-3.json` | `measure-db-share.php --ter-versions=none --csv-pcre` | The CSV import with that reader as a fourth feed, each directly after the series of the same name, 09:11 to 09:29 UTC. |
| `csv-pcre-memory.json` | `measure-payload-memory.php --only=csv.rows` | Peak memory of the CSV rows with that reader, 09:29 UTC. |
| `ffi-first-load-payload.json` | `measure-first-load.php` | The first `FFI::cdef()` of the payload library with the ABI check in 15 new processes, and further loads in them, 2026-12-08 on the same machine. |

After these series the comments of `http_guard_payload.h` changed; its
declarations did not, so the sha256 of the header in the reports of
2026-12-06 and 2026-12-08 differs from the committed file.

The workload and label reports record the native library they loaded:
1,686,856 bytes, SHA-256
`45d9dcf19979edc8eac84825a302be9311613a2d7d0d8fa08f7e8dab796bcb2e`.
