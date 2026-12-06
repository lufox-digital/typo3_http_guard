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
- CI does not build the Rust crate and does not run these scripts.
- Build output (`target/`) and binaries are never committed.

The PHP kernel under `Classes/HttpGuard/` is the only reference. The prototype
exists to answer two questions with numbers: what would native code gain, and
what would it cost.

## Contents

| File | Purpose |
| --- | --- |
| `Cargo.toml`, `Cargo.lock`, `src/` | Rust `cdylib` without dependencies besides `std`: address classification, DNS response decoding and line grouping behind a C ABI. |
| `http_guard_native.h` | The C declarations, read by PHP with `FFI::cdef()`. |
| `NativeKernel.php` | The PHP adapter: what it takes to turn native results into the values the kernel returns. |
| `inputs.php` | Deterministic inputs of the differential test (fixed seed). |
| `compare-native.php` | Differential test against the PHP kernel, then timings of both. |
| `measure-php-baseline.php` | Timings of the PHP kernel alone; needs no native code. |
| `preload.php`, `web-sapi-probe.php` | Show what a web request may do with FFI, with and without preloading. |
| `support.php` | Timing, report and option helpers. |

## Requirements

- The development dependencies of the extension (`composer install`); the
  scripts load `Tests/bootstrap.php`.
- PHP on the command line with the FFI extension for `compare-native.php`.
- A Rust toolchain for the prototype. It was built and measured with
  `rustc 1.97.0` and `cargo 1.97.0` on x86-64 Linux with glibc 2.39 and
  PHP 8.3.6. Other compilers, CPUs, operating systems and C libraries were not
  tested.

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
scope. As root, PHP additionally requires `-d opcache.preload_user=root` for
this server:

```bash
php -d opcache.enable=1 -d opcache.preload="$PWD/Build/Research/RustFfi/preload.php" \
    -S 127.0.0.1:8099 Build/Research/RustFfi/web-sapi-probe.php
```

`-d ffi.enable=true` instead opens the FFI API to every script of the server.
The evaluation explains why the extension must never ask for that.

## Rules of the boundary

- Every exported function returns a status and never unwinds into PHP; a
  caught panic becomes status `-128`. Callers treat every negative status as
  a denial.
- The library hands out no pointers. Callers pass buffers with explicit
  lengths; classifiers are named by checked integer handles.
- `unsafe` appears only in `src/lib.rs`, each block with a `SAFETY` comment.
  The logic modules forbid it.
- PHP stays the only reader of the rule corpus. The rules are pushed through
  the C ABI; the crate embeds no data.
- There is no fallback in either direction. If the library is missing, has
  another ABI version or reports an internal failure, the scripts fail.

## Limits of this evidence

- One machine, one PHP version, one compiler; the numbers are exploratory
  measurements, not a qualification.
- The differential test compares deterministic inputs. It is not coverage
  guided fuzzing, and it ran against one C library only: PHP's address parsing
  delegates to the platform's `inet_pton()`.
- The grouping primitive stands in for bulk analysis. Real decision events
  would have to be decoded first, which PHP already does in C.
- No HTTP client, no resolver and no WebAssembly variant were built.
