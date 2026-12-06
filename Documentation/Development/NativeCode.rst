.. _native-code-evaluation:

============================================
Evaluation: native code and Rust through FFI
============================================

This page holds the measurements and the reasoning behind the proposal in
:ref:`adr-0020`. The question was whether HTTP Guard should move CPU-intensive
operations, transformations or clients into Rust and call them from PHP
through FFI, or through another native route.

The extension contains no native code. It does not build, ship or load the
prototype described here, and its runtime behavior is unchanged. The prototype
and its scripts are research material under :file:`Build/Research/RustFfi/`, a
directory that no package route includes. All numbers are exploratory
measurements on one machine. They are not qualification evidence in the sense
of :ref:`verification-report`.

.. _native-code-summary:

Findings in brief
=================

* **The prototype agrees with the PHP kernel and is faster.** In 171,701
  comparisons on 130,205 distinct deterministic inputs it returned what the
  security kernel in PHP returns. Like for like, with the conversion to PHP
  values included, it classified, decoded and grouped 3.3 to 8.3 times faster.
  Building the rule tables was 1.1× faster only because the native build
  skipped the schema validation of the PHP constructor; with that validation
  it was slower.
* **The gain depends on the number of addresses.** A guarded request over
  loopback took 656–715 µs. Its policy evaluation took 20.5–24.2 µs and the
  classification of its address about 3 µs. Native classification would save
  1.99–2.70 µs of that for an IPv4 address and about 3 µs for an IPv6
  address, about 0.5 % of the request's CPU time. A host can resolve to up to
  64 addresses. Then classification in PHP takes an estimated 20–29 % of the
  CPU time, and native classification would save 16–23 %; see
  :ref:`native-code-request-share`.
* **The time goes into the PHP process around the transfer.** PHP's cURL
  extension needed 45.1–58.6 µs for the same request when called directly. The
  rest is Guzzle and the guard's transfer control. That code can be optimised
  where it is.
* **A fixed cost disappears without native code.** The classifier builds its
  tables in 401–434 µs. The service wiring creates it while TYPO3 boots, so
  every request pays for it, with or without outgoing HTTP. A
  :literal:`require` of the same tables as a precompiled PHP file took
  53–95 ns with the opcode cache. That figure comes from two single runs and
  times the :literal:`require` alone.
* **PHP FFI is closed to web requests by default.** The web SAPI refused
  :literal:`FFI::cdef()` and :literal:`FFI::scope()`. They work from preloaded
  code, which needs :file:`php.ini` changes and a restart. Request code may
  then call C functions and use C data that preloaded code created, but may
  not create C data itself. A preloaded helper with two methods was enough for
  request code to use the library, and it serves every script of the server
  alike. The other way is :literal:`ffi.enable=true`, which gives every PHP
  script of that server direct access to the C library.
* **A binary changes what the extension is.** Today the same source files
  serve every platform. Native code needs one binary per CPU architecture and
  C library, each built reproducibly, signed and compared with the PHP
  reference.

The recommendation is to keep the request path in PHP, to optimise it there
first, and to consider native code only for offline bulk work on the command
line once the stated criteria are met. :ref:`native-code-plan` has the
details.

.. _native-code-method:

Method and environment
======================

Four scripts produced the numbers:

* :file:`measure-php-baseline.php` times the PHP kernel alone, including
  requests over loopback. It needs no native code.
* :file:`compare-native.php` runs a differential test of the PHP kernel
  against the prototype and then times both.
* :file:`measure-like-for-like.php` times the comparisons in which both sides
  return the same PHP values, and the parts of the estimate in
  :ref:`native-code-request-share`.
* :file:`web-sapi-probe.php` reports what a web request may do with FFI.

A timing is the median of seven rounds after a warm-up. The two measurement
scripts ran three times in a row, in one session on a shared virtual machine.
The tables give the lowest and the highest of the three medians; a single
value means that all three agree after rounding. Such a range shows the spread
within that session. It is no confidence interval: a later run under different
load gave several values outside the ranges; see :ref:`native-code-rerun`. The
figures of :file:`measure-php-baseline.php` include one closure call per
operation, which took 11–18 ns.

A later series with the current revision of the prototype ran
:file:`measure-php-baseline.php --end-to-end` and
:file:`measure-like-for-like.php` alternately three times, between 11:11 and
11:18 UTC on the same day. The second script runs all its variants in the
same 21 rounds, in an order that rotates from round to round, and records the
CPU time of the process (:literal:`getrusage()`) and wall time. It checks
every result against the PHP kernel before it times anything. Its figures are
medians of CPU time. The 1-minute load average at the start of these runs was
1.6–3.8. Two of the three series were run again because the CPU time of the
guarded request differed by a factor of 1.43 and 1.83 between its fastest and
its slowest round; a series counts as too noisy above 1.25. The repeated
series are the published ones.

Differences, shares and factors are computed within each run and then given as
the lowest and the highest of the three results. They cannot be recomputed
from the ends of two published ranges. Figures marked as estimates are derived
from measurements and were not measured themselves. The reports of every
quoted run are in :file:`Build/Research/RustFfi/measurements/`, together with
the formulas of the derived figures.

.. list-table:: Measurement environment on 2026-12-06
    :header-rows: 1

    * - Item
      - Value
    * - Source
      - Branch :literal:`main` at commit :literal:`417121d`. The later series
        ran on the branch of this proposal, which leaves the PHP kernel of
        that commit unchanged.
    * - Machine
      - KVM guest with 4 virtual CPUs, Intel Xeon at 2.30 GHz, 16 GB of
        memory. Other jobs ran on the same machine; the 1-minute load average
        at the start of the six runs was between 3.0 and 4.3.
    * - Operating system
      - Linux 6.18.44 on x86-64, glibc 2.39
    * - PHP
      - 8.3.6, command line, not thread-safe; opcode cache off for the command
        line and JIT off unless stated; :literal:`ffi.enable=preload`
    * - Transport
      - libcurl 8.5.0; TYPO3 Core 14.3.12, Guzzle 8.6.2, Promises 3.2.0, PSR-7
        3.6.0
    * - Rust
      - rustc 1.97.0 and cargo 1.97.0; release profile with link-time
        optimisation, one codegen unit, unwinding panics and overflow checks
    * - Prototype as timed
      - :file:`libhttp_guard_native.so`, 469,792 bytes, SHA-256
        :literal:`b8c088360ef979d6162d247fcca788d811403058b7b3118ced882f1acd4eef43`,
        built from the first revision of the prototype
    * - Prototype, current revision
      - 472,352 bytes, SHA-256
        :literal:`e5d6c0a96f7915ffb027ed57eee63d1059fec7ca5b879a3eb46cf98d31735420`.
        This revision checks more at the boundary; see
        :ref:`native-code-boundary`. The differential test was repeated with
        it. Of the timings, only the later series used it.

.. code-block:: bash
    :caption: Commands of the measurement series, run in the extension directory

    (cd Build/Research/RustFfi && cargo build --release --locked)
    php Build/Research/RustFfi/compare-native.php
    env -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u NO_PROXY \
        -u http_proxy -u https_proxy -u all_proxy -u no_proxy \
        php Build/Research/RustFfi/measure-php-baseline.php --end-to-end
    php -d opcache.enable_cli=1 Build/Research/RustFfi/measure-php-baseline.php
    php -d opcache.enable_cli=1 -d opcache.jit_buffer_size=64M -d opcache.jit=tracing \
        Build/Research/RustFfi/measure-php-baseline.php
    php Build/Scripts/benchmark-policy.php

.. code-block:: bash
    :caption: First series of the later run; the other two wrote baseline-5 and like-for-like-2, baseline-6 and like-for-like-3

    env -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u NO_PROXY \
        -u http_proxy -u https_proxy -u all_proxy -u no_proxy \
        php Build/Research/RustFfi/measure-php-baseline.php --end-to-end \
        --report=Build/Research/RustFfi/measurements/baseline-4.json
    php Build/Research/RustFfi/measure-like-for-like.php --rounds=21 \
        --baseline=Build/Research/RustFfi/measurements/baseline-4.json \
        --report=Build/Research/RustFfi/measurements/like-for-like-1.json

The comparison and the baseline with :literal:`--end-to-end` ran three times,
the two baseline variants with the opcode cache once each and the policy
reference three times. The run with the opcode cache on the command line
changed the per-call figures little: 2.90 µs for a public IPv4 address instead
of 3.07–3.41 µs. The run with the tracing JIT is reported in
:ref:`native-code-alternatives`.

.. _native-code-rerun:

Spread between sessions
-----------------------

Both measurement scripts ran once more on the same machine at 02:42 UTC, about
80 minutes after the series, during an automated review of this proposal. The
load average was 2.3 then. The differential test reported the same counts and
no difference. Several timings lie outside the ranges of the series:

.. list-table:: The series of three runs and the later run
    :header-rows: 1

    * - Figure
      - Three runs
      - Later run
    * - Guarded request over loopback
      - 656–715 µs
      - 512 µs
    * - Guzzle client without the guard
      - 192–349 µs
      - 169 µs
    * - What the guard adds to a Guzzle request
      - 344–464 µs
      - 344 µs
    * - PHP's cURL extension called directly
      - 45.1–58.6 µs
      - 78.5 µs
    * - Share of the direct cURL call in the guarded request
      - 7–8 %
      - 15 %
    * - Policy evaluation for that request
      - 20.5–24.2 µs
      - 19.4 µs
    * - Share of the policy evaluation in the guarded request
      - 3.0–3.4 %
      - 3.8 %
    * - Start of a helper process
      - 816–912 µs
      - 732 µs
    * - Classify a public IPv6 address in PHP
      - 5.01–6.07 µs
      - 4.75 µs
    * - Speed-up of that classification
      - 7.3–8.3×
      - 6.9×
    * - Group 200,000 text lines in PHP
      - 325–369 ms
      - 235 ms
    * - Speed-up of the grouping
      - 3.6–4.1×
      - 3.7×
    * - Speed-up like for like, lowest and highest
      - 3.3–8.3×
      - 3.7–6.9×

Most times of the later run are lower; the direct cURL call is higher. The
findings do not depend on which run is used: policy evaluation is a few per
cent of the guarded request, most of the request is spent in the PHP process
around the transfer, and the grouping stays below a factor of five. Shares
that this page states to a tenth of a per cent describe the three runs and
nothing more. The later series of the current revision, see
:ref:`native-code-method`, gave 625–858 µs of wall time and 607–808 µs of CPU
time for the guarded request, and 46.1–82.5 µs for the direct cURL call.

.. _native-code-php-cost:

Where the PHP kernel spends time
================================

.. list-table:: Fixed work
    :header-rows: 1

    * - Operation
      - Time
    * - :literal:`GuardConfig::fromArray()` with the default configuration
      - 97–101 µs
    * - :literal:`GuardConfig::fromArray()` with 128 endpoints
      - 3.38–3.74 ms
    * - :literal:`new AddressClassifier()`
      - 401–434 µs
    * - of which reading :file:`address-rules.json` (26 KB)
      - 3.11–3.19 µs
    * - of which :literal:`json_decode()`
      - 75.7–76.7 µs
    * - of which 129 calls of :literal:`Cidr::parse()` for 93 networks
      - 246–258 µs
    * - What-if: :literal:`require` of the precompiled tables, no opcode cache
      - 165–186 µs
    * - What-if: the same with the opcode cache (two single runs)
      - 53–95 ns

The two what-if rows time a bare :literal:`require` of a PHP file that returns
the classifier's two lookup tables. The row with the opcode cache gives two
single runs on the command line: 95 ns with the opcode cache and 53 ns with
the tracing JIT as well. A classifier that loads such a file was not built.

With PHP-FPM, Apache's PHP module or CGI, PHP keeps no objects between web
requests. The extension registers its middleware when TYPO3 has booted:
:literal:`RegisterGuardListener` handles :literal:`BootCompletedEvent` and
resolves the policy engine, whose factory creates the classifier and needs the
validated configuration. According to this wiring every TYPO3 request and
every command pays the fixed work once, whether or not it sends HTTP. This was
read from the code. It was not measured in a running TYPO3 instance. A server
that keeps the booted application in a long-running worker would pay the fixed
work once per worker; no such setup was examined.

.. list-table:: Work done per call
    :header-rows: 1

    * - Operation
      - Time
    * - :literal:`AddressClassifier::classify()`, public IPv4
      - 3.07–3.41 µs
    * - :literal:`AddressClassifier::classify()`, private IPv4
      - 2.89–2.94 µs
    * - :literal:`AddressClassifier::classify()`, public IPv6
      - 5.17–5.57 µs
    * - :literal:`AddressClassifier::classify()`, IPv4-mapped IPv6
      - 3.16–3.35 µs
    * - :literal:`Cidr::address()`, IPv4
      - 1.02–1.10 µs
    * - of which :literal:`inet_pton()` itself
      - 44–52 ns
    * - :literal:`inet_pton()` inside :literal:`NativeOperation::attempt()`
      - 578–592 ns
    * - :literal:`AddressClassifier::contains()`
      - 1.02–1.12 µs
    * - :literal:`Cidr::parse()`
      - 2.77–3.75 µs
    * - :literal:`TargetNormalizer::normalize()`
      - 6.52–6.74 µs
    * - :literal:`DnsPacketCodec::query()`
      - 0.97–1.21 µs
    * - :literal:`DnsPacketCodec::decode()`, CNAME, two A records and OPT
      - 10.3–11.9 µs
    * - :literal:`hash_hmac('sha256', …)` of a host name
      - 1.10–1.20 µs
    * - :literal:`DecisionReporter::report()` with hashed host and one log row
      - 3.31–3.49 µs
    * - :literal:`RuntimeSupport::assertSupported()`
      - 7.78–8.85 µs

.. list-table:: Policy evaluation with 128 endpoint profiles; no DNS, network or log sink
    :header-rows: 1

    * - Resolved addresses
      - :literal:`PolicyEngine::evaluate()`
    * - 1
      - 21.4–23.7 µs
    * - 4
      - 43.5–45.3 µs
    * - 16
      - 124–148 µs
    * - 64
      - 434–473 µs

A resolution carries at most 64 addresses; that is the default and the upper
limit of :literal:`resolver.maxAddresses`. The repository's policy reference
:file:`Build/Scripts/benchmark-policy.php` uses this worst case. Three local
runs gave a median of 0.40–0.41 ms and a 95th percentile of 0.44–0.48 ms
against its target of 2 ms. The recorded GitHub reference is a 95th
percentile of 0.604912 ms, measured with PHP 8.5.11 on other hardware; see
:ref:`assessment-reconciliation`.

.. list-table:: One HTTP request over loopback, new connection per request
    :header-rows: 1

    * - Client
      - Wall time
      - CPU time of the PHP process
    * - PHP's cURL extension called directly
      - 45.1–58.6 µs
      - 28.3–35.9 µs
    * - Guzzle client without the guard
      - 192–349 µs
      - 162–297 µs
    * - Guzzle client without the guard, rebuilt with a new multi handler for
        every request
      - 287–370 µs
      - 247–329 µs
    * - Guarded endpoint client
      - 656–715 µs
      - 601–647 µs
    * - Guarded endpoint client, created anew for every request
      - 0.65–1.09 ms
      - 0.60–1.00 ms

The server is PHP's built-in web server on the same machine. There is no TLS,
and a fixed resolver answers instead of DNS. A real request adds network
latency, a TLS handshake and DNS queries to every row. One guarded request
built one connection plan: the script counted one decision event and one
resolver call. :literal:`PolicyEngine::evaluate()` for that request took
20.5–24.2 µs.

What the numbers say:

* Policy evaluation was 3.0–3.4 % of a guarded request and 4.4–6.1 % of what
  the guard adds to a Guzzle request. In the later run it was 3.8 % and 5.6 %.
  Classifying one IPv4 address is about 0.4 % of the guarded request.
* The protocol work is native already. The direct cURL call was 7–8 % of the
  guarded request in the three runs and 15 % in the later run. The rest is
  spent in the PHP process around the transfer: PSR-7 objects, promises and
  middleware in Guzzle, then option checks, the transfer lease and its own
  multi handler in the guard. These measurements do not break that part down
  further.
* One part of it is known. :literal:`RuntimeSupport::assertSupported()` ran
  twice per guarded request, which is 15.6–17.7 µs. The calls were counted
  once with an instrumented copy of the class; that check is not part of the
  repository.
* The fixed work is larger than the policy work of a request. Building the
  classifier costs as much as 17–20 policy evaluations with one address.
* Only many addresses add up to a sum worth saving. With 64 addresses the
  evaluation takes 434–473 µs, and classifying 64 IPv6 addresses is 246–289 µs
  of it. :ref:`native-code-request-share` relates that to a whole request.

.. _native-code-prototype:

The PHP kernel against the Rust prototype
=========================================

The prototype is a Rust library without dependencies besides the standard
library. It implements address classification, DNS response decoding and a
grouping of text lines behind 12 C functions. PHP stays the only reader of the
rule corpus and passes the rules through the C interface.
:file:`NativeKernel.php` turns native results back into the values the PHP
kernel returns, so that both can be compared and timed like for like.

.. _native-code-differential:

Differential test
-----------------

Every run compares the same deterministic inputs, generated with a fixed
seed. The figures count comparisons. The series made 171,701 of them on
130,205 distinct inputs; the others repeat an input, in another form or with
another parameter.

* 73,002 address texts, 68,869 of them distinct: the corpus cases, the first
  and last address of every corpus network and their neighbours in several
  spellings, hand-written syntax edge cases, random addresses and random
  mutations. The PHP kernel accepts 39,356 and rejects 33,646.
* 33,467 packed addresses, classified in one call per family. They are the
  canonical addresses of the accepted texts in binary form and add no input
  of their own.
* 65,196 DNS responses, 61,324 of them distinct: valid ones, every prefix of
  them, bit flips in every byte, pointer chains around the limit, oversized
  packets and random mutations. The PHP codec returns records for 8,670,
  reports 6 as truncated and rejects the rest with
  :literal:`resolution_unverified` (54,824) or :literal:`resolution_limit`
  (1,696).
* 36 groupings: 12 inputs, among them 200,000 generated event lines, each
  with three values for the number of reported entries. The kernel has no
  grouping; the reference is a PHP implementation written for the test, in
  :file:`inputs.php`.

All three runs reported no difference. As a one-off check of the test itself,
20 deliberate faults were introduced into the Rust code one at a time. The
test reported 19. The remaining change left the behavior unchanged, because a
second check rejects the same input. That check is not automated and not part
of the repository.

An automated review then found paths that the test did not reach. The test of
the current revision therefore also compares the address family of every text
result, classifies every IPv4 address once more as an IPv4-mapped IPv6
address in the batch call, classifies every packed address with a call of its
own, makes two invalid batch calls and creates 256 adapters one after the
other, each with eight probes. It made 222,540 comparisons and found no
difference; :file:`measurements/differential-current.json` is its report. Five
further faults in these paths and one in the adapter were introduced one at a
time: a mapped address read with its bytes reversed, a single packed call
that ignores its input, a wrong address family, a wrong flag bit in the batch
record, a wrong record type for AAAA answers and a separate binding for every
adapter. The test reported each with 344 to 55,344 differences, and the Rust
unit tests caught the five faults in Rust. This check is not part of the
repository either.

The test establishes agreement on these inputs with one C library. It is not
coverage-guided fuzzing and no proof of equivalence.

.. _native-code-timings:

Timings
-------

.. list-table:: One operation per call
    :header-rows: 1

    * - Operation
      - PHP kernel
      - Native, call only
      - Native, same PHP result
      - Speed-up
    * - Classify a public IPv4 address
      - 2.81–3.24 µs
      - 261–264 ns
      - 527–538 ns
      - 5.3–6.0×
    * - Classify a private IPv4 address
      - 2.76–2.88 µs
      - 243–371 ns
      - 513–885 ns
      - 3.3–5.4×
    * - Classify a public IPv6 address
      - 5.01–6.07 µs
      - 407–411 ns
      - 683–733 ns
      - 7.3–8.3×
    * - Classify an IPv4-mapped IPv6 address
      - 2.95–3.77 µs
      - 295–300 ns
      - 561–578 ns
      - 5.3–6.7×
    * - Decode a DNS response with CNAME, two A records and OPT
      - 9.9–11.4 µs
      - 1.41–1.46 µs
      - 2.70–2.88 µs
      - 3.6–3.9×
    * - Decode a DNS response with CNAME, 64 AAAA records and OPT
      - 150–166 µs
      - 9.8–10.0 µs
      - 35.8–37.7 µs
      - 4.0–4.6×

"Call only" is the FFI call that writes the result into a C structure. "Same
PHP result" also builds the object or array the PHP kernel returns; the
speed-up compares that column with PHP.

.. list-table:: Many operations
    :header-rows: 1

    * - Workload
      - PHP kernel
      - Native
      - Speed-up
    * - 64 IPv6 addresses, one native call per address
      - 246–289 µs
      - 42.3–59.5 µs
      - 4.9–5.9×
    * - 64 IPv6 addresses, one native call for all, packing included, no
        canonical text
      - 246–289 µs
      - 19.8–20.2 µs
      - 12.3–14.3×
    * - 10,000 IPv4 addresses, one native call for all, input already packed
      - 30.0–37.4 ms
      - 1.96–2.09 ms
      - 14.7–19.1×
    * - Group 200,000 text lines and report the 20 most frequent
      - 325–369 ms
      - 89.6–90.4 ms
      - 3.6–4.1×
    * - Build the rule tables from the corpus
      - 387–388 µs
      - 351–353 µs
      - 1.1×

Three rows are not like for like:

* With one native call for 64 addresses the adapter returns arrays without
  the canonical text that :literal:`PolicyEngine` reads. With the same objects
  as the PHP kernel, one call for all was no faster than one call per address:
  5.6–5.7× against 5.7–5.8× in the later series.
* The row with 10,000 addresses: PHP classifies address texts, while the
  native call receives the same addresses as packed bytes, as a tool that
  reads binary records would have them.
* The table build: the native build skips the schema validation that
  :literal:`new AddressClassifier()` performs. With that validation the native
  build took 406–421 µs against 357–367 µs in PHP in the later series, which
  is 0.87–0.88×.

The speed-ups like for like are therefore 3.3–8.3× in the series.

.. list-table:: The boundary itself
    :header-rows: 1

    * - Operation
      - Time
    * - Empty loop iteration
      - 2 ns
    * - PHP built-in function call (:literal:`abs()`)
      - 8 ns
    * - PHP closure call
      - 15–17 ns
    * - FFI call of a function that returns its argument
      - 53–56 ns
    * - :literal:`FFI::cdef()`: parse the declarations, load and unload the
        library
      - 46.2–47.8 µs
    * - The same with version check and buffer allocation
      - 53.8–55.3 µs

What the numbers say:

* Compiled code is several times faster on these operations. The PHP manual
  warns that "it makes no sense to use the FFI extension for speed". That
  sentence is about reading FFI data structures; it does not describe calls
  into compiled code that does the work.
* About half of the remaining time is PHP again: the call alone takes
  261–264 ns, the same result as a PHP object 527–538 ns.
* Estimate for one request: for a host with one address a native classifier
  would save 3.18–3.59 µs of an evaluation that takes 21.4–23.7 µs. Both
  figures are for addresses of the form :literal:`2001:4860:abcd:1::n`, which
  the evaluation uses; the saving is a sixty-fourth of the difference in the
  row with one native call per address. For an IPv4 address the saving is
  1.99–2.70 µs, for the public IPv6 address of the table above 4.33–5.34 µs.
  This was not measured inside the engine, because :literal:`PolicyEngine`
  accepts only the final PHP class.
* Estimate for the worst case: with 64 addresses native classification would
  save 204–230 µs of 434–473 µs, about half of that evaluation.
* Without preloading, a request would first pay 53.8–55.3 µs for
  :literal:`FFI::cdef()` on the command line; the first call of a web request
  took longer, see :ref:`native-code-ffi`. That is as much as the saving of
  10–28 classifications.
* Building the tables through the C interface is not faster. The 1.1× of the
  table holds only without the schema validation of the PHP constructor; with
  it the native build was slower. Reading, validating and parsing the corpus
  stay in PHP by design, and every rule then crosses the boundary on its own.
* Bulk work shows the largest factors, but small sums: 10,000 addresses cost
  PHP 30.0–37.4 ms. Extrapolated from the grouping figure, PHP needs ten
  seconds for about 5–6 million lines.

.. _native-code-request-share:

Native classification in a guarded request
------------------------------------------

What native classification could save depends on how many addresses the host
of a request resolves to. The share of a guarded request's CPU time for
:literal:`n` addresses is an estimate:

.. code-block:: text

    share(n) = n × Δ / (G + E(n) − E(1))

* Δ is the CPU time saved per address: the PHP time for the 64 addresses
  :literal:`2001:4860:abcd:1::1` to :literal:`::40` minus the time of one
  native call per address that returns the kernel's objects, divided by 64.
* G is the CPU time of one guarded request over loopback whose host resolves
  to one address, from :file:`measure-php-baseline.php --end-to-end`.
* E(n) is the CPU time of :literal:`PolicyEngine::evaluate()` with
  :literal:`n` addresses and 128 endpoint profiles. G + E(n) − E(1) estimates
  a guarded request whose host resolves to :literal:`n` addresses.

The share of classification in PHP uses the PHP time per address instead of
Δ. :file:`measure-like-for-like.php` computes both from its report and the
baseline report it is given.

.. list-table:: Estimated shares of a guarded request's CPU time, later series with the current revision
    :header-rows: 1

    * - Resolved addresses
      - Estimated CPU time of the request
      - Classification in PHP
      - Saved by native classification
    * - 1
      - 607–808 µs
      - 0.5–0.6 %
      - 0.4–0.5 %
    * - 4
      - 627–828 µs
      - 1.8–2.3 %
      - 1.5–1.9 %
    * - 16
      - 699–901 µs
      - 6.5–8.3 %
      - 5.3–6.8 %
    * - 64
      - 0.98–1.18 ms
      - 19.7–23.6 %
      - 16.3–19.5 %

In this series Δ was 2.99–3.07 µs of 3.62–3.72 µs per address. One native
call for all 64 addresses with the same objects saved as much as one call per
address. The same formula applied to the series of the first revision gives
0.5–0.6 % for one address and 18.6–22.7 % for 64, with classification at
22.4–28.6 %. With the one native call of that series, which returns no
canonical text, the saving for 64 addresses would be 20.6–26.6 %.

Guarded requests to hosts with many addresses were not measured end to end:
the loopback server answered under one address, and the evaluation with
:literal:`n` addresses ran without network. For one address the gain is
negligible. For 64 it is close to the thresholds of Phase 3 in
:ref:`native-code-plan`, which is why that phase asks for a profile of the
requests a real installation sends.

.. _native-code-ffi:

What PHP FFI requires
=====================

The `PHP manual on FFI configuration
<https://www.php.net/manual/en/ffi.configuration.php>`_ documents
:literal:`ffi.enable` with the default :literal:`preload`: the FFI API is
available to the command line and to preloaded files only. The setting can
only be changed in :file:`php.ini` or the server configuration
(:literal:`INI_SYSTEM`), not by an extension at run time. The `introduction to
FFI <https://www.php.net/manual/en/book.ffi.php>`_ calls FFI dangerous, "since
it allows to interface with the system on a very low level", and names
:literal:`ffi.enable` as the way to limit that risk. `Preloading
<https://www.php.net/manual/en/opcache.preloading.php>`_ is not supported on
Windows, and preloaded code stays loaded until the PHP process restarts.

.. list-table:: Observed with PHP 8.3.6 and its built-in web server, 15 requests per configuration
    :header-rows: 1

    * - Configuration
      - Request script
      - Preloaded code
    * - Default
      - :literal:`FFI::cdef()` and :literal:`FFI::scope()` are refused with
        :literal:`FFI API is restricted by "ffi.enable" configuration directive`.
      - None exists.
    * - :literal:`ffi.enable=false`
      - Refused in the same way.
      - None exists.
    * - :literal:`ffi.enable=true`
      - :literal:`FFI::cdef()` works. The first call of a request took
        112–230 µs, every further one 46–115 µs.
      - None exists.
    * - Default, with a preload script that binds the library
      - Still refused, :literal:`FFI::scope()` included.
      - A preloaded class may call :literal:`FFI::scope()`. The first call of
        a request took 1.05–1.54 µs, every further one 47–71 ns. Request code
        may then call C functions on the returned object and do nothing else
        with it; see below.

Further observations:

* Request code is limited to calls and to C data it is given. Given the
  preloaded object, a request script could call C functions and could read
  and write C data that preloaded code had created. :literal:`$ffi->new()`,
  :literal:`$ffi->type()`, :literal:`$ffi->cast()`, :literal:`FFI::addr()`,
  :literal:`FFI::string()` and :literal:`FFI::sizeof()` were refused with the
  message quoted in the table.
* That limit is narrow. Every useful function of the prototype needs a buffer
  or an output parameter, but a one-element array serves as the pointer that
  :literal:`FFI::addr()` would return, and reading the bytes one by one
  replaces :literal:`FFI::string()`. The preload script of the research
  directory has a class with two methods: one returns the scope, the other
  allocates C data of a given type. With nothing else, a request script that
  was not preloaded built a classifier, classified four addresses, read their
  canonical text, ran a batch call and released the classifier. The section
  :literal:`requestCodeWithHelper` of :file:`web-sapi-probe.php` does that;
  :file:`measurements/web-sapi-helper.json` is its response. Only such a
  helper has to be preloaded. :file:`NativeKernel.php` as written calls the
  restricted API itself and would have to be preloaded as a whole. A helper
  gives every script of the server that can reach it the same access to the
  library.
* As root, the web server refuses to start with a preload script unless
  :literal:`opcache.preload_user` is set; the command line does not. The
  timings in the table were taken as root with
  :literal:`opcache.preload_user=root`.
* :literal:`FFI::load()` in the preload script did not work when the server
  started as root and preloaded as another user. With
  :literal:`opcache.preload_user=nobody` PHP stopped at start with
  :literal:`FFI::load() doesn't work in conjunction with "opcache.preload_user". Use "ffi.preload" instead.`
  Binding the library through :literal:`ffi.preload` and a header that names
  the scope and the library worked in that configuration. With PHP started as
  an unprivileged user and without :literal:`opcache.preload_user`,
  :literal:`FFI::load()` worked. These cases were checked for function and not
  timed.
* The preload user needs to read the preload script, not the library or the
  header. With :literal:`opcache.preload_user=nobody` and
  :literal:`ffi.preload` the binding worked while the header and the library
  lay in a directory that only root could read. PHP reads both as the user it
  was started as.
* A preloaded library keeps its state between requests. Classifier handles
  that requests never released accumulated: 16 requests received a handle and
  the following ones none, because the prototype allows 16 classifiers. A real
  component needs an explicit lifecycle for such state.
* With :literal:`ffi.enable=true` the FFI API reaches the C library from any
  script. A probe with :literal:`disable_functions=system,…`,
  :literal:`open_basedir=/tmp` and :literal:`memory_limit=16M` ran a shell
  command through :literal:`system()` of the C library, read a file outside
  :literal:`open_basedir` and wrote to 256 MiB of native memory while PHP
  reported a peak of 2 MiB. The probe ran on the command line, where FFI is
  enabled by default; it shows what the setting hands to web scripts. The
  probe is not part of the repository.

Consequences:

* The extension must never ask for :literal:`ffi.enable=true`. It would weaken
  the host to speed up a guard.
* The preload route needs the FFI extension, an opcode cache, a preloaded
  helper that hands out the scope and C data, a :file:`php.ini` change and a
  restart for every update of the library, its declarations or the helper.
  The rest of an adapter can be ordinary request code. Where the server starts
  as root and preloads as another user, it also needs a header for
  :literal:`ffi.preload`. An operator without access to :file:`php.ini` and to
  restarts cannot provide that, and neither installation route of a TYPO3
  extension has a step for it.
* The helper is no boundary. Every script of the server that can reach the
  preloaded class can call the library through it, as the extension could.
* On the command line FFI works with the defaults. That is the only place
  where an optional native helper could run without touching server settings.
* Only the built-in web server was tested. PHP-FPM and Apache were not; the
  manual describes the restriction for everything but the command line.

.. _native-code-distribution:

Building, shipping and trusting a binary
========================================

Platforms
---------

The extension is PHP source. It declares PHP 8.2 or newer and no CPU
architecture or C library. A native library has to exist for each combination
of the two, at least x86-64 and aarch64 with glibc and with musl. The
project's own recorded PHP test images are Alpine images, which use musl; see
:ref:`dependency-report-platform`.

Observed here:

* The library built on glibc 2.39 requires symbol versions up to
  :literal:`GLIBC_2.34`. Systems with an older glibc cannot load it. It
  depends on :file:`libc.so.6`, :file:`libgcc_s.so.1` and the dynamic loader
  and exports 12 functions.
* For the target :literal:`x86_64-unknown-linux-musl` the compiler reported
  that it drops the crate type :literal:`cdylib`; that target links statically
  by default. The build then stopped, because the standard library of that
  target is not installed here. A dynamic library for musl needs the C runtime
  linked dynamically; the `Rust reference
  <https://doc.rust-lang.org/reference/linkage.html#static-and-dynamic-c-runtimes>`__
  names :literal:`-C target-feature=-crt-static` for that. It was not tried,
  so musl is untested.
* aarch64, macOS and Windows were not built.

Packaging
---------

TER and Composer deliver the same source files, and neither runs a build step
for an extension. `Composer runs only the scripts of the root package
<https://getcomposer.org/doc/articles/scripts.md>`_, and a `Composer plugin
must be allowed by the project
<https://getcomposer.org/doc/06-config.md#allow-plugins>`_. A library would
therefore have to be shipped for every platform inside the one package, or be
installed by the operator through another channel. The first inflates the
package and puts executable code into a PHP source archive. The second gives
up the single installation step.

The package builder of this repository writes every file with mode 0644. An
executable program could not ship in the package as it is built today.

Reproducibility and provenance
------------------------------

Three clean builds in different directories on this machine produced
bit-identical libraries. That holds for one toolchain on one host. The binary
contains no path of the build directory. Builds with another compiler version
or on another host were not compared. The toolchain is not pinned:
:file:`Cargo.toml` names 1.97 as the oldest compiler the crate was built with,
and nothing fixes the exact one.

The release proof covers source archives today: a signed tag, two archives,
two SBOMs, checksums, signatures and provenance for the archives; see
:ref:`release-provenance`. Each binary would need the same: a pinned
toolchain, an independent rebuild, a signature and a provenance statement in
the sense of `SLSA <https://slsa.dev/spec/v1.0/>`_, and an SBOM entry.
Renovate watches Composer and GitHub Actions only, and CodeQL analyses
workflows and Python only. Rust would need both extended.

The prototype has no third-party dependencies. That does not hold for a
client. Resolving on 2026-12-06 locked 51 packages for ureq 3.6.0 and 172 for
reqwest 0.13.5, each with default features. Of these, 26 and 94 are normal
dependencies for this platform, that is without build and development
dependencies. :file:`Build/Research/RustFfi/measurements/README.md` has the
commands. A client built directly on hyper was not counted, because the number
depends on the chosen features.

.. _native-code-boundary:

The boundary
------------

* **Panics.** A panic that leaves an :literal:`extern "C"` function ends the
  PHP process; in a test that is not part of the repository, PHP exited with
  status 134. With :literal:`panic = "abort"` this also happens when the code
  tries to catch the panic. The prototype therefore keeps unwinding and
  catches panics in every function that can fail. Nine of the twelve
  functions then return status -128, which callers treat as a denial;
  :literal:`hg_classifier_new` returns the invalid handle 0, and
  :literal:`hg_abi_version` and :literal:`hg_noop` cannot fail. A caught panic
  also invalidates the classifier it ran on. The lock around the
  classifiers is held while the panic is caught and is not poisoned by it. If
  it were poisoned, every later call would return -128 until the process ends.
  The `Rust reference
  <https://doc.rust-lang.org/reference/panic.html#unwinding-across-ffi-boundaries>`_
  describes the rules.
* **Memory.** The prototype hands out no pointers. Callers pass buffers with
  explicit lengths, and classifiers are named by checked integer handles, so
  that a stale handle is an error and not a use after free. Handles are small
  process-wide numbers: any code in the process that may call the library can
  use them, and the generation counter of a slot wraps after 2^32 reuses.
  The table of classifiers belongs to the loaded library and is not released
  when PHP unloads it. A library loaded again starts its numbering anew, so a
  handle kept from before names a classifier of the new load, and classifiers
  that were not freed stay allocated. Native memory is outside
  :literal:`memory_limit`, and Rust's default reaction to a failed allocation
  is to end the process.
* **Bindings.** PHP caches the lookup of a struct field in the opcode that
  reads it and compares only the address of the C type. A binding created
  after an earlier one was released can get its type at the same address;
  field reads through it then returned other fields or threw. With PHP 8.3.6
  that happened to 1,096 of 6,000 adapters created one after the other, each
  with a binding of its own. :file:`NativeKernel.php` therefore shares one
  binding per library and declarations for the lifetime of the process, which
  also keeps the library loaded.
* **Rules.** The current revision refuses rules that the PHP kernel would read
  differently or that could never work: a 16-byte rule inside
  :literal:`::ffff:0:0/96`, because the library classifies mapped addresses
  as IPv4 like the kernel, and class identifiers above 65535, which do not fit
  the two bytes of a batch record. A canonical text that does not fit the
  result structure is an internal failure and is never cut off.
* **Stated sizes.** The first revision of the prototype reserved the result
  buffer of the batch call for the stated count before it had checked the
  handle. A call with an unknown handle and a count of 2^60 ended PHP with
  status 134. The current revision checks handle and capacity first and
  reserves memory with a call that can fail; a unit test and the differential
  test cover both refusals. An automated review found the fault. The
  differential test had not, because it made no invalid calls.
* **Unsafe code.** Every exported function has to trust the pointers and
  lengths that PHP passes. The prototype confines :literal:`unsafe` to the
  entry points; the logic modules forbid it.
* **Two implementations.** A second parser for addresses and DNS responses is
  a second place for a security bug. PHP's address parsing delegates to the
  :literal:`inet_pton()` of the C library, so the reference itself can differ
  between glibc and musl. The comparison ran on glibc only.
* **Fuzzing.** A production parser in Rust needs coverage-guided fuzzing, for
  example with `cargo-fuzz
  <https://rust-fuzz.github.io/book/cargo-fuzz.html>`_, in addition to the
  differential test. The prototype was not fuzzed, and CI runs neither.

.. _native-code-open-points:

Not examined
------------

The following points bear on any native component. None of them was examined
or tested here. A later proposal has to answer them.

* **Licence.** The security kernel is under the MIT licence; the TYPO3 adapter
  and this prototype are under GPL-2.0-or-later. A native part of the kernel
  needs a licence decision. A PHP extension is built against PHP's headers and
  the Zend API, whose licence terms have to be checked as well.
* **Mounts and security policies.** Loading a library needs a file that the
  process may map as executable. A file system mounted with :literal:`noexec`,
  a read-only image and SELinux or AppArmor rules for the web server can each
  prevent that.
* **Thread-safe PHP.** The prototype keeps its classifiers behind one
  process-wide lock, which all threads of a thread-safe build would share.
* **Long-running workers.** A server that keeps PHP workers and their state
  between requests changes how often the fixed work is paid and how long
  native state lives. Handles that are never released accumulate there, as
  observed with preloading.
* **PIE.** `PIE <https://github.com/php/pie>`__ installs PHP extensions. It is
  a possible channel for a PHP extension, not for an FFI library or a helper
  program. Whether it can build or deliver an extension written in Rust was
  not examined.

.. _native-code-candidates:

Candidates and verdicts
=======================

Policy kernel primitives in Rust
--------------------------------

Normalization, address classification and CIDR matching.

* **Benefit:** 3.3–8.3× per classification, which is 1.99–5.34 µs depending
  on the address. With one address that is about 0.5 % of a guarded request's
  CPU time. With 64 addresses, the most a resolution carries, it is an
  estimated 16–23 %; see :ref:`native-code-request-share`.
* **Cost:** FFI is closed to web requests by default. Binaries are needed for
  every platform, and :literal:`PolicyEngine` needs a seam for another
  classifier.
* **Risk:** two implementations of the rules that decide whether an address
  may be contacted.
* **Verdict:** no, not through FFI. Part of that time is available in PHP:
  the wrapper around :literal:`inet_pton()` alone accounts for 527–548 ns of
  every classification. Only hosts with many addresses bring the saving near
  the thresholds of Phase 3; whether real requests have them is for the
  profile of Phase 1 to show, and the vehicle would be a PHP extension.

DNS wire codec or resolver in Rust
----------------------------------

* **Benefit:** 3.6–4.6× for decoding, which is 7.16–8.49 µs for an ordinary
  response. A resolver itself waits for the network; its socket calls are C
  code in PHP already.
* **Cost and risk:** as above, for a parser of untrusted network input whose
  acceptance rules are part of :ref:`adr-0017`.
* **Verdict:** no.

Bulk and offline analysis of decision logs
------------------------------------------

Classifying or grouping large numbers of recorded decisions outside a request,
for reports or audits.

* **Benefit:** 3.6–4.1× for grouping, below the factor of five that
  :ref:`native-code-plan` requires. Classifying many addresses reached
  4.9–5.9× like for like and 14.7–19.1× for packed input without a PHP value
  per address, which meets that factor. What decides today is the first
  criterion: the extension has no such workload, and PHP classifies 10,000
  addresses in 30.0–37.4 ms. The sums stay small until inputs reach millions
  of records. The command line may use FFI with the defaults.
* **Cost:** a separately built and distributed binary; the extension package
  cannot carry an executable program today. Real events must be decoded before
  they can be grouped, and PHP does that in C already.
* **Risk:** low for the guard, because the path makes no policy decisions.
* **Verdict:** defer. It is the only plausible place for native code, and only
  as a separate, optional command-line helper once the criteria in
  :ref:`native-code-plan` are met. A stand-alone program is preferable to an
  FFI library: starting a process took 816–912 µs here, which is irrelevant
  for a job that runs for seconds.

CPU-heavy transformations unrelated to policy
---------------------------------------------

Image, document, compression, hashing or serialization work.

* **Benefit:** unknown; no such workload exists in this extension. PHP's own
  hashing, compression, JSON and regular expressions are C code already;
  hashing a host name took 1.10–1.20 µs.
* **Cost and risk:** a general native toolbox inside a security extension
  enlarges its attack surface and its release process for something that is
  not its purpose.
* **Verdict:** no, not here. A concrete need belongs in a separate package and
  has to meet the same criteria.

A Rust HTTP or API client through FFI
-------------------------------------

Not built and not measured.

* **Benefit:** at most the time spent in the PHP process around the transfer.
  That time is not protocol work: PHP's cURL extension needs 45.1–58.6 µs of
  the 656–715 µs. A client behind TYPO3's RequestFactory still has to accept
  Guzzle options and return PSR-7 objects, so those layers would stay.
* **Cost:** a second HTTP and TLS implementation with its own trust store,
  protocol behavior and dependency tree, for the common asynchronous clients a
  runtime inside PHP worker processes, and request and response bodies copied
  or streamed across the boundary.
* **Risk:** the guard's guarantees rest on libcurl features: addresses pinned
  with :literal:`CURLOPT_RESOLVE` and a check of the address that was actually
  contacted. A new client needs that qualification again. A client that does
  not implement the policy is an unguarded way out; the same holds for API
  clients built on it.
* **Verdict:** no.

.. _native-code-alternatives:

Alternatives to FFI
-------------------

* **A native PHP extension written in Rust.** `ext-php-rs
  <https://crates.io/crates/ext-php-rs>`_ provides bindings to the Zend API;
  version 0.17.1 was published on 2026-12-05 and the project has not reached
  1.0. An extension avoids :literal:`ffi.enable`, is called like a built-in
  function and returns PHP values directly; a built-in call took 8 ns here, an
  FFI call 53–56 ns. It needs a binary for every PHP minor version,
  thread-safety mode, CPU architecture and C library, and an installation
  route outside TER and Composer. Verdict: the right vehicle if native code in
  the request path is ever justified. Not now.
* **A sidecar or egress proxy.** A filtering proxy such as `Smokescreen
  <https://github.com/stripe/smokescreen>`_ enforces address rules outside the
  PHP process. When all outgoing traffic is forced through it, it also covers
  clients that bypass the guard. It is infrastructure that an operator runs,
  and the guard rejects proxy routes today; see :ref:`security-proxy`.
  Verdict: useful defense in depth at the operator's level, no replacement for
  the guard and not part of this extension.
* **A helper process.** A separate program isolates crashes and memory from
  PHP. Starting one costs more than a whole guarded request, and it does not
  work where :literal:`proc_open()` is disabled. Verdict: suitable for offline
  work only.
* **WebAssembly.** One portable module would solve the platform matrix. PHP
  ships no WebAssembly runtime, so a runtime has to be loaded as a native
  extension or through FFI, and the deployment problem returns one level
  lower. Not measured. Verdict: no.
* **PHP's JIT.** One run with the tracing JIT measured 2.14 µs for a public
  IPv4 address and 312 µs for the evaluation with 64 addresses, against
  3.07–3.41 µs and 434–473 µs without. The JIT is an operator's setting and no
  dependency of the extension.
* **Optimising the PHP code.** This is the recommended route; see below.

.. _native-code-matrix:

Recommendation matrix
---------------------

.. list-table::
    :header-rows: 1

    * - Candidate
      - Benefit
      - Cost and risk
      - Verdict
    * - Policy primitives through FFI
      - About 0.5 % of a request's CPU time with one address, an estimated
        16–23 % with 64
      - High
      - No
    * - DNS codec or resolver through FFI
      - 7.16–8.49 µs per response
      - High
      - No
    * - Offline bulk analysis
      - Grouping 3.6–4.1×, below the required factor of five; classification
        4.9–5.9× like for like; no workload today
      - Medium
      - Defer; criteria below
    * - Unrelated transformations
      - Unknown
      - High for this extension
      - No; separate package
    * - Rust HTTP or API client
      - Not measured; the Guzzle and PSR-7 layers would stay
      - Very high
      - No
    * - Rust PHP extension
      - As for the primitives, without the FFI limits
      - High
      - Only on new evidence
    * - Egress proxy
      - Covers unguarded clients
      - Operator's infrastructure
      - Outside this extension
    * - Helper process
      - Isolation
      - 816–912 µs per start
      - Offline only
    * - WebAssembly
      - Portability
      - Needs a native runtime
      - No
    * - Optimised PHP
      - Fixed work and transfer overhead
      - Low
      - Yes, first

.. _native-code-plan:

Phased and reversible plan
==========================

Phase 0: research only
----------------------

This change. It adds the proposal, this page and the research directory. No
code is shipped or loaded. Reverting it removes documentation and research
files only.

Phase 1: optimise in PHP
------------------------

No native code. Each step is an internal change that the existing unit,
mutation and wire gates cover, and each can be reverted on its own.

#. Profile guarded requests, and record how many addresses their hosts
   resolve to. The guard adds 344–464 µs to a Guzzle request here, and
   20.5–24.2 µs of it is policy evaluation with one address. Most of the rest
   is not broken down yet.
#. Create the classifier when a request first needs it, or load its tables
   precompiled: 401–434 µs against 53–95 ns for a bare :literal:`require` with
   the opcode cache. The corpus and its validation stay the source; a compiled
   file is generated and verified against them.
#. Avoid validating an unchanged configuration again: 3.38–3.74 ms for 128
   endpoints.
#. Review what repeats per request without changing what is accepted:
   :literal:`RuntimeSupport::assertSupported()` twice,
   :literal:`NativeOperation::attempt()` around :literal:`inet_pton()` and the
   prefix loop in :literal:`AddressClassifier::classify()`.

Every step is measured before and after with the scripts of this research.

Phase 2: optional offline helper
--------------------------------

The thresholds of this phase and the next (ten seconds, a factor of five,
20 %) are policy choices. They state how much gain justifies the cost of a
binary and are not derived from the measurements. Measured against them today,
the helper would not be built, because criterion 1 fails: no offline workload
exists. Criterion 2 alone would not settle it. The grouping of this research
ran 3.6–4.1× as fast as its PHP counterpart, below the factor of five; the
classification of many addresses reached 4.9–5.9× like for like and
14.7–19.1× for packed input.

The helper is a stand-alone command-line program that PHP starts as a process.
It is distributed separately from the extension package. An FFI library is not
the vehicle.

Only when all of the following hold:

#. **Need.** A real offline workload exists, and the PHP implementation needs
   more than ten seconds for a realistic input.
#. **PHP first.** The best PHP implementation was built and measured, and the
   native one is at least five times faster end to end, decoding and
   conversion included.
#. **Agreement.** The differential test reports no difference on every
   supported platform, x86-64 and aarch64 with glibc and musl, and
   coverage-guided fuzzing of the native parsers found nothing within an
   agreed budget.
#. **Opt-in.** The default installation contains and starts no native code.
   The helper runs on the command line with PHP's defaults and needs no FFI.
#. **Failure.** A missing, incompatible or failing helper makes the feature
   unavailable. Nothing falls back silently to a weaker check, and the PHP
   kernel remains the only implementation that makes policy decisions.
#. **Supply chain.** Pinned toolchain, locked dependencies, a reproducible
   build confirmed by an independent rebuild, a signature and provenance per
   binary, an SBOM entry, and dependency updates and static analysis for Rust
   in CI.
#. **Ownership.** Named maintainers who review Rust and the C interface.
#. **Open points.** The points under :ref:`native-code-open-points` are
   answered for the platforms concerned.

If one criterion fails, the helper is not built. Removing it later removes the
feature and nothing else.

Phase 3: native code in the request path
----------------------------------------

Only on new evidence, and only through a new ADR. The reason to write one is
a profile after Phase 1 that shows a CPU-bound kernel stage of at least 20 %
of the CPU time of guarded requests. That threshold does not decide: a stage
with the share :literal:`s` that becomes :literal:`k` times faster lowers the
CPU time by :literal:`s × (1 − 1/k)`, so a stage of exactly 20 % never yields
a reduction of 20 %. The proposal has to meet all of the following:

#. **Reference requests.** The profile and every measurement use guarded
   requests as a real installation sends them, and state how many addresses
   their hosts resolve to and whether connections are reused. Times are CPU
   times of the PHP process, measured end to end. With one address the
   classification is about 0.5 % of that time, with 64 addresses an estimated
   20–29 %; see :ref:`native-code-request-share`.
#. **Gain.** A native implementation lowers the CPU time of these requests by
   at least 20 %, confirmed on a second machine. This is the condition that
   decides.
#. **Vehicle.** A PHP extension, not FFI. The default installation contains
   and loads no native code. The operator installs and enables the extension,
   and the guard works without it as it does today.
#. **Agreement.** The PHP kernel stays the reference. A native stage in the
   request path takes part in policy decisions, so the differential test
   reports no difference on every supported platform, x86-64 and aarch64 with
   glibc and musl, and coverage-guided fuzzing of the native parsers found
   nothing within an agreed budget.
#. **Failure.** A missing or incompatible extension leaves the PHP kernel in
   charge, and the guard reports which implementation runs. A failing call
   denies the request. Nothing falls back silently to a weaker check.
#. **Supply chain, ownership and open points.** Criteria 6 to 8 of Phase 2
   hold for the extension.

.. _native-code-limits:

Limits of this evidence
=======================

* One machine, one PHP version, one compiler and one C library. The machine
  was shared, so absolute figures vary. The ranges show the spread of three
  consecutive runs; a later run lay outside several of them, see
  :ref:`native-code-rerun`.
* Most timings were taken with the first revision of the prototype. The
  current revision adds checks at the boundary and was timed only in the
  later series, for the comparisons with the same PHP values and the shares
  of a guarded request.
* The end-to-end figures use loopback without TLS and without DNS. They show
  CPU overhead, not the latency of a real request.
* The savings inside :literal:`PolicyEngine` and the shares of a guarded
  request with several addresses are estimates.
* That TYPO3 creates the classifier at boot was read from the service wiring
  and not measured in a running TYPO3 instance.
* PHP-FPM, Apache, thread-safe PHP, long-running workers, aarch64, musl, macOS
  and Windows were not tested. The points under :ref:`native-code-open-points`
  were not examined.
* No HTTP client, resolver, PHP extension or WebAssembly module was built. The
  verdicts on them rest on the measurements of the existing path and on the
  cited documentation.
* CI lints the PHP files of the research directory and checks their coding
  style, because both checks scan :file:`Build/`. The Security workflow runs
  its static analysis (Opengrep) and its secret scan (Betterleaks) on every
  pull request, and neither excludes this directory. Three findings of the
  static analysis in :file:`measure-php-baseline.php`, two process starts and
  one file deletion, are suppressed inline with a reason. CI does not build
  the prototype and runs neither the Rust tests nor the research scripts.
