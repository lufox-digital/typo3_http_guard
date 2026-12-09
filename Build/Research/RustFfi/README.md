<!-- SPDX-License-Identifier: GPL-2.0-or-later -->
<!-- SPDX-FileCopyrightText: Lufox Digital GmbH -->

# Rust/FFI research prototype (ADR-0020)

This directory holds the measurements behind
[ADR-0020](../../../Documentation/Adr/ADR-0020-NativeCodeAndRustFfi.rst) and its
[evaluation](../../../Documentation/Development/NativeCode.rst).

It is research material, not a feature:

- The extension does not load, build or reference anything here.
- `Build/` is excluded from every package route, so none of it reaches TER,
  Composer or the release archives.
- CI lints the PHP files here and checks their coding style, because both
  checks scan `Build/`. The Security workflow runs its static analysis
  (Opengrep) and its secret scan (Betterleaks) on every pull request, and
  neither excludes this directory. Eleven findings of the analysis are
  suppressed inline with a reason: in `measure-php-baseline.php` two process
  starts and one file deletion, in `measure-like-for-like.php` two process
  starts, in `payload/` four process starts, one file deletion and one
  `unserialize()` call that admits no objects, as Core's parser of the
  extension index makes it. The scripts delete files only in
  work directories they made themselves. CI does not build the Rust crates
  and runs neither their tests nor these scripts.
- Build output (`target/`) and binaries are never committed.

The PHP kernel under `Classes/HttpGuard/` is the only reference. The prototype
exists to answer two questions with numbers: what would native code gain, and
what would it cost.

A second prototype in [`payload/`](payload/README.md) asks the same of the
work around a request: building request bodies from rows, turning JSON, XML,
CSV and HTML responses into PHP arrays or table rows, and the label files of
TYPO3 Core. Its [results](payload/RESULTS.md) are read on their own page.

## Contents

| File | Purpose |
| --- | --- |
| `Cargo.toml`, `Cargo.lock`, `src/` | Rust `cdylib` without dependencies besides `std`: address classification, DNS response decoding and line grouping behind a C ABI. |
| `http_guard_native.h` | The C declarations, read by PHP with `FFI::cdef()`. |
| `NativeKernel.php` | The PHP adapter: what it takes to turn native results into the values the kernel returns. |
| `inputs.php` | Deterministic inputs of the differential test (fixed seed), and the answers of `dns-stub.php`. |
| `compare-native.php` | Differential test against the PHP kernel, then timings of both. |
| `measure-php-baseline.php` | Timings of the PHP kernel alone; needs no native code. |
| `measure-like-for-like.php` | Comparisons in which both sides return the same PHP values, timed in CPU time, and the share of a guarded request that native classification and decoding could save: two address forms, a host resolved by DNS, and the first load of the library in a new process. |
| `dns-stub.php` | DNS server on loopback for `measure-like-for-like.php`: UDP and TCP on one port, fixed answers. |
| `ffi-first-load.php` | Child process of `measure-like-for-like.php`: times the first load of the library in a process and further loads. |
| `preload.php`, `web-sapi-probe.php` | Show what a web request may do with FFI, with and without preloading. |
| `support.php` | Timing, report and option helpers. |
| `measurements/` | JSON reports of the runs that the documentation quotes, and how its derived figures are computed. |
| `payload/` | The second prototype: request bodies, response readers and label files, with its own README and results. |

## Requirements

- The development dependencies of the extension (`composer install`); the
  scripts load `Tests/bootstrap.php`.
- PHP on the command line with the FFI extension for `compare-native.php`.
- A Rust toolchain for the prototype. It was built and measured with
  `rustc 1.97.0` and `cargo 1.97.0` on x86-64 Linux with glibc 2.39 and
  PHP 8.3.6. Other compilers, CPUs, operating systems and C libraries were not
  tested.
- The toolchain is not pinned. `Cargo.toml` declares `rust-version = "1.97"`,
  the oldest compiler the crate was built with, and no `rust-toolchain.toml`
  fixes the exact one. Another compiler produces a different binary.

## Build and check the prototype

```bash
cd Build/Research/RustFfi
```

```bash
cargo build --release --locked
```

```bash
cargo test --release --locked
```

```bash
cargo fmt --check
```

```bash
cargo clippy --release --all-targets --locked -- -D warnings
```

## Compare with the PHP kernel

Run from the extension directory. The script exits with status 1 if any input
produces a different result in PHP and through FFI; status 2 means that
nothing was compared.

```bash
php Build/Research/RustFfi/compare-native.php
```

Only the differential test, with five times as many random inputs:

```bash
php Build/Research/RustFfi/compare-native.php --skip-timings --scale=5
```

The test also makes two invalid batch calls, with an unknown handle and with
an output buffer that is too small for the stated count, and expects a status
instead of an abort.

The command line may use FFI while `ffi.enable` keeps its default `preload`.
The JSON report is written to `.Build/reports/native-research.json`;
`--report=PATH` selects another file and `--library=PATH` another build.

## Measure the PHP kernel

```bash
php Build/Research/RustFfi/measure-php-baseline.php
```

The JSON report is written to `.Build/reports/php-baseline-research.json`;
`--report=PATH` selects another file.

With the opcode cache on the command line, which changes the cost of the
precompiled-table variant:

```bash
php -d opcache.enable_cli=1 Build/Research/RustFfi/measure-php-baseline.php
```

With the tracing JIT:

```bash
php -d opcache.enable_cli=1 -d opcache.jit_buffer_size=64M -d opcache.jit=tracing \
    Build/Research/RustFfi/measure-php-baseline.php
```

`--end-to-end` additionally starts PHP's built-in web server on a loopback
port and times the same request five ways: PHP's cURL extension called
directly, a plain Guzzle client, a Guzzle client rebuilt with a new multi
handler, a guarded endpoint client, and a guarded client that is created anew.
It records wall time and the CPU time of the PHP process, and it counts the
decision events and resolver calls of one guarded request. The guard refuses
to work in a process with proxy variables, so remove them for this command:

```bash
env -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u NO_PROXY -u http_proxy -u https_proxy -u all_proxy -u no_proxy \
    php Build/Research/RustFfi/measure-php-baseline.php --end-to-end
```

## Compare like for like and estimate the share of a request

`measure-like-for-like.php` times the variants whose results are the same PHP
values on both sides: 64 IPv6 addresses classified by PHP, by one native call
per address and by one native call for all with the canonical text, and the
rule tables built by PHP and natively after PHP's validation of the corpus. It
also times the variants that `compare-native.php` publishes without these
values, and `PolicyEngine::evaluate()` with 1, 4, 16 and 64 addresses.

The addresses come in two forms of the same text shape. The PHP kernel looks
for an IPv6 address in the allocated prefixes, longest first, and stops at the
first that contains it. `2001:4860:abcd:1::n`, the form of the repository's
policy benchmark, lies in `2001:4800::/23` and is found in the first of seven
passes; `2600:4860:abcd:1::n` lies in `2600::/12`, as most public IPv6
addresses lie in a `/12` block, and is found only in the seventh. The script
classifies and evaluates both forms.

It also evaluates a host that the default resolver (`StaticThenDnsResolver`
with `WireDnsQuery`) resolves to 1 and to 64 AAAA records of the second form.
The answers come from `dns-stub.php` on loopback with TTL 0, so nothing is
cached: no records for A and CNAME, and for 64 records first a UDP answer
with the truncation flag, then the TCP answer, as from a server without EDNS.
The responses of one such resolution are decoded by the PHP codec and by the
native one. Once per round `ffi-first-load.php` loads the library in a new
process and reports the first load and the median of 200 further loads.

The script checks every result against the PHP kernel first, runs all
variants in the same rounds in a rotating order and records the CPU time of
the process and wall time:

```bash
php Build/Research/RustFfi/measure-like-for-like.php --rounds=21
```

With `--baseline=PATH`, the report of a `measure-php-baseline.php
--end-to-end` run, it adds the estimated share of a guarded request's CPU time
for 1, 4, 16 and 64 addresses of each form and for the host resolved by DNS.
`measurements/README.md` has the formulas. If the CPU time of the guarded
request in the baseline report differs by more than a factor of 1.25 between
its fastest and its slowest round, the report says so and the script ends with
status 3: the series is too noisy and is repeated. The JSON report is written
to `.Build/reports/native-like-for-like.json`; `--report=PATH` selects another
file and `--library=PATH` another build.

The repository's own policy reference stays the gate for the kernel:

```bash
php Build/Scripts/benchmark-policy.php
```

## FFI in a web request

Start the probe with the default configuration and request it. Both
`FFI::cdef()` and `FFI::scope()` are refused:

```bash
php -S 127.0.0.1:8099 Build/Research/RustFfi/web-sapi-probe.php
```

```bash
curl --noproxy '*' http://127.0.0.1:8099/
```

With the library bound by a preload script, preloaded code can obtain the
scope. Started as an unprivileged user, this is enough:

```bash
php -d opcache.enable=1 -d opcache.preload="$PWD/Build/Research/RustFfi/preload.php" \
    -S 127.0.0.1:8099 Build/Research/RustFfi/web-sapi-probe.php
```

As root, PHP refuses to start this server without `opcache.preload_user`.
With `-d opcache.preload_user=root` the command above works. With another
user, for example `nobody`, PHP runs the preload script in a child process
and refuses `FFI::load()` there. The library then has to be bound with
`ffi.preload` and a header that names the scope and the library:

```bash
{ printf '#define FFI_SCOPE "nr_http_guard_research"\n#define FFI_LIB "%s"\n' \
    "$PWD/Build/Research/RustFfi/target/release/libhttp_guard_native.so"; \
    cat Build/Research/RustFfi/http_guard_native.h; } > .Build/research-ffi-preload.h
```

```bash
php -d opcache.enable=1 -d opcache.preload_user=nobody \
    -d ffi.preload="$PWD/.Build/research-ffi-preload.h" \
    -d opcache.preload="$PWD/Build/Research/RustFfi/preload.php" \
    -S 127.0.0.1:8099 Build/Research/RustFfi/web-sapi-probe.php
```

That user must be able to read the preload script. PHP reads the header and
the library as the user it is started as: the binding also worked when only
root could read them.

With a preloaded binding the probe also reports under `requestCode` what the
request script itself may do with the object it was given. Calling a C
function and reading or writing given C data are allowed. `$ffi->new()`,
`$ffi->type()`, `$ffi->cast()`, `FFI::addr()`, `FFI::string()` and
`FFI::sizeof()` are refused.

Under `requestCodeWithHelper` the request script then uses the library with
nothing but the two methods of the preloaded class `PreloadedBinding`:
`scope()` and `data()`, which allocates C data of a given type. It builds a
classifier, classifies four addresses, reads their canonical text byte by
byte, runs a batch call and frees the classifier. One-element arrays stand in
for `FFI::addr()`. `measurements/web-sapi-helper.json` is the response with
`opcache.preload_user=root`. So only such a helper has to be preloaded, not a
whole adapter; `NativeKernel.php` as written calls the restricted API itself.
Every script of the server that can reach the helper gets the same access to
the library.

`-d ffi.enable=true` instead opens the FFI API to every script of the server.
The evaluation explains why the extension must never ask for that.

## Rules of the boundary

- No exported function unwinds into PHP. Nine of the twelve return a status,
  and a caught panic there becomes status `-128` and invalidates the
  classifier it ran on. `hg_classifier_new` returns a handle, or 0 when it
  fails; `hg_abi_version` and `hg_noop` cannot fail. Callers treat every
  negative status and the handle 0 as a denial.
- The batch call checks the handle and the capacity of the output buffer
  before it reserves memory, and it reserves with a call that can fail. It
  then reserves the four bytes per address that the caller's buffer has room
  for, so a batch needs its output size twice. A caller that states a count
  and a capacity it does not own breaks the contract of the call, which the
  library cannot detect. The first revision reserved before these checks and
  could end the PHP process; an automated review found that. Memory for real
  input comes from Rust's default allocator, which ends the process when the
  system refuses it.
- The library hands out no pointers. Callers pass buffers with explicit
  lengths; classifiers are named by checked integer handles. Handles are
  process-wide and predictable. They are no boundary between callers inside
  one process.
- The table of classifiers is not released when PHP unloads the library. A
  library loaded again numbers its handles anew, so a handle kept from before
  names a classifier of the new load, and classifiers that were not freed
  stay allocated. `NativeKernel.php` keeps one binding per library and
  declarations for the whole process; the binding also avoids a stale field
  cache of PHP FFI, which mixed up struct fields when every adapter had a
  binding of its own.
- Rules that the PHP kernel would read differently are refused: a 16-byte
  rule inside `::ffff:0:0/96` and class identifiers above 65535.
- `unsafe` appears only in `src/lib.rs`, each block with a `SAFETY` comment.
  The logic modules forbid it.
- PHP stays the only reader of the rule corpus. The rules are pushed through
  the C ABI; the crate embeds no data.
- There is no fallback in either direction. If the library is missing, has
  another ABI version or reports an internal failure, the scripts fail.

## Limits of this evidence

- One machine, one PHP version, one compiler; the numbers are exploratory
  measurements, not a qualification. The published ranges are those of three
  consecutive runs in one session; a later run lay outside several of them.
- Most published timings were taken with the first revision of the
  prototype. The current revision was compared with the PHP kernel again and
  timed only by `measure-like-for-like.php`.
- The differential test compares deterministic inputs. It is not coverage
  guided fuzzing, and it ran against one C library only: PHP's address parsing
  delegates to the platform's `inet_pton()`.
- The grouping primitive stands in for bulk analysis. Real decision events
  would have to be decoded first, which PHP already does in C.
- No HTTP client, no resolver and no WebAssembly variant were built. The
  payload prototype has limits of its own, listed in its README.
