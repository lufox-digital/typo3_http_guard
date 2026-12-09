.. _native-code-evaluation:

============================================
Evaluation: native code and Rust through FFI
============================================

This page holds the measurements and the reasoning behind the proposal in
:ref:`adr-0020`. The question was whether HTTP Guard should move CPU-intensive
operations, transformations or clients into Rust and call them from PHP
through FFI, or through another native route. A second study,
:ref:`native-code-payload`, asks the same of the work around a request:
building request bodies and reading responses.

The extension contains no native code. It does not build, ship or load the
prototype described here, and its runtime behavior is unchanged. The prototype
and its scripts are research material under :file:`Build/Research/RustFfi/`, a
directory that no package route includes. All numbers are exploratory
measurements on one machine. They are not qualification evidence in the sense
of :ref:`verification-report`.

.. _native-code-summary:

Findings in brief
=================

* **The prototype agrees with the PHP kernel and is faster.** In the
  differential test of its current revision, with 305,587 comparisons on
  135,210 distinct deterministic inputs, it returned what the security kernel
  in PHP returns. Like for like, with the conversion to PHP values included, it
  classified, decoded and grouped 3.3 to 8.3 times faster. Building the rule
  tables was 1.1× faster only because the native build skipped the schema
  validation of the PHP constructor; with that validation it was slower.
* **The gain depends on the number of addresses and on the addresses.** A
  guarded request over loopback took 656–715 µs. Its policy evaluation took
  20.5–24.2 µs and the classification of its address about 3 µs. Native
  classification would save 1.99–2.70 µs of that for an IPv4 address and, in
  the first series, 4.33–5.34 µs for a public IPv6 address; the third series
  gave 3.15 µs and 4.21–4.28 µs for its two IPv6 address forms. That is less
  than 1 % of the request's CPU time. A host can resolve to up to 64 addresses.
  For 64 public IPv6 addresses in the registries' /12 blocks the third series
  estimates classification in PHP at 28.7–30.9 % of the CPU time and the saving
  of native classification at 24.8–26.7 %; for addresses that the PHP
  classifier finds in its first pass, at 23.6–26.0 % and 19.5–21.5 %. When DNS
  resolves such a host, native classification and decoding together would save
  an estimated 21.6–22.4 %; see :ref:`native-code-request-share`.
* **The time goes into the PHP process around the transfer.** PHP's cURL
  extension needed 45.1–58.6 µs for the same request when called directly. The
  rest is Guzzle and the guard's transfer control. Of that, only the two
  checks of the runtime per request are measured, 15.6–17.7 µs; the rest is
  not broken down. Whether it can be reduced in PHP has to be profiled first.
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
* **Payload work gains little, and the vehicle decides.** Building request
  bodies gains nothing: PHP's encoders are C code. When reading responses,
  FFI pays a :literal:`json_decode()` for every result that PHP needs as
  arrays, a third of the time PHP's own XML reader took. The same Rust
  readers as a PHP extension read XML 2.0–2.5 times as fast as the fastest
  PHP, and CSV 2.4–3.8 times as fast as one :literal:`preg_match_all()`,
  the fastest PHP found for it. Whole jobs change less: TYPO3 Core's import
  of the extension list, with Core's transactions and its 50 rows per
  statement for a database server, ran 1.00–1.08 times as
  fast through FFI and 1.26–1.40 times as fast with the extension. On
  TextDB, batching the database writes made imports 18 and 33 times as
  fast; see :ref:`native-code-payload`.

The recommendation is to keep the request path in PHP and to optimise it there
first. This ADR opens native code only for offline bulk work on the command
line, once the stated criteria are met. In the request path native code stays
possible through Phase 3 and a new ADR, a question that the estimates for
hosts with many addresses keep open. :ref:`native-code-plan` has the
details. For imports and other payload work the order is: batch the database
writes, use PHP's C functions, and only then consider a reader as a PHP
extension in a separate package; see :ref:`native-code-payload-verdict`.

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
11:18 UTC on the same day. The second script runs all its variants in the same
21 rounds, in an order that rotates from round to round, and records the CPU
time of the process (:literal:`getrusage()`) and wall time. It checks every
result against the PHP kernel before it times anything. Its figures are medians
of CPU time. The 1-minute load average at the start of these runs was 1.6–3.8.
Two of the three runs were repeated because the CPU time of the guarded request
differed by a factor of 1.43 and 1.83 between its fastest and its slowest
round; a run counts as too noisy above 1.25. Both repeats gave the guarded
request a higher CPU time, 705 µs instead of 513 µs and 808 µs instead of
661 µs, which lowers every share computed from it. The payload series of
:ref:`native-code-payload` ran on the same machine at the same time: the series
with the JIT, its database share and the second plain series, one after the
other from 11:08 to 11:18 UTC. Both repeats ran while the second plain series
ran. The later series and every comparison with it carry that load. The runs of
the first series were not repeated, although two of them exceed the same limit:
their quotients were 1.089, 1.318 and 1.251.

A third series ran the same two scripts alternately three times between 13:55
and 14:02 UTC. Its revision of :file:`measure-like-for-like.php` adds a second
address form, a host resolved through a DNS server on loopback and the first
load of the library in a new process; see :ref:`native-code-request-share`.
It applies the limit itself: above 1.25 it writes its report and exits with
status 3. Two runs were repeated for that reason, at 1.32 and 1.38, and this
time the repeats gave the guarded request a lower CPU time, 639 µs instead of
648 µs and 545 µs instead of 631 µs. The published runs had quotients of
1.19–1.22, and the 1-minute load average at their start was 2.0–2.7. The
replaced reports of both series are published as well.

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
      - Branch :literal:`main` at commit :literal:`417121d`. The two later
        series ran on the branch of this proposal, which leaves the PHP kernel
        of that commit unchanged.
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
        it. Of the timings, only the two later series used it.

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

The third series ran the same two commands and wrote :file:`baseline-7.json`
to :file:`baseline-9.json` and :file:`like-for-like-4.json` to
:file:`like-for-like-6.json`.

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
time for the guarded request, and 46.1–82.5 µs for the direct cURL call; the
third series gave 568–668 µs, 545–639 µs and 77.5–82.4 µs.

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
* Only many addresses add up to a sum worth saving. With 64 addresses of the
  form :literal:`2001:4860:abcd:1::n` the evaluation takes 434–473 µs, and
  classifying them is 246–289 µs of it. Public IPv6 addresses in the
  registries' /12 blocks cost PHP more; :ref:`native-code-request-share`
  relates both to a whole request.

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
seed. The series made 171,701 comparisons, one per case, on 130,205 distinct
inputs; the other cases repeat an input, in another form or with another
parameter.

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
other, each with eight probes. Five further faults in these paths and one in
the adapter were introduced one at a time: a mapped address read with its
bytes reversed, a single packed call that ignores its input, a wrong address
family, a wrong flag bit in the batch record, a wrong record type for AAAA
answers and a separate binding for every adapter. The test reported each with
344 to 55,344 differences, and the Rust unit tests caught the five faults in
Rust.

A later review found that no address text contained a byte from 0x80 up, so
that a parser which dropped such bytes passed the test and the Rust unit
tests. The test now adds 5,023 such texts with a seed of their own: 23
written by hand (spaces and invisible characters, full-width digits, letters,
colon and dot, lone bytes) and 5,000 mutations of valid spellings. The
address texts contain 40 byte values below 0x80 and 127 of the 128 from 0x80
up. The test of the current revision has 227,563 cases on 135,210 distinct
inputs and makes 305,587 comparisons: every text is compared twice, as
drop-in result and as record, and the two invalid batch calls once. It found
no difference; :file:`measurements/differential-current.json` is its report.
A parser that drops every byte from 0x80 up gave 9,430 differences and failed
a new Rust unit test. The faults were introduced in copies; these checks are
not part of the repository either.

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
* Estimate for 64 addresses: by the tables above, native classification would
  save 203–230 µs of an evaluation that takes 434–473 µs, about half of it.
  That holds for the form :literal:`2001:4860:abcd:1::n`, which the PHP
  classifier finds in the first of seven passes over the allocated prefixes.
  Public IPv6 addresses in the registries' /12 blocks need all seven. In the
  third series the evaluation of 64 addresses took 415–423 µs for the first
  form, of which native classification would save 202 µs, and 488–494 µs for
  the form :literal:`2600:4860:abcd:1::n`, of which it would save 269–274 µs.
* Without preloading, the library is loaded before its first call. On the
  command line the first load in a new process took 229–248 µs of CPU time in
  the third series, each further load in that process 56–58 µs; the
  53.8–55.3 µs of the table are such further loads. The first load costs as
  much as native classification saves on 73–79 addresses of the first form
  and on 54–59 of the second. In a web request with
  :literal:`ffi.enable=true` the first :literal:`FFI::cdef()` of the request
  took 112–230 µs, as much as 21–116 classifications save at 1.99–5.34 µs
  each; see :ref:`native-code-ffi`.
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
of a request resolves to, and on which addresses they are. The share of a
guarded request's CPU time for :literal:`n` addresses is an estimate:

.. code-block:: text

    share(n) = n × Δ / (G + E(n) − E(1))

* Δ is the CPU time saved per address: the PHP time for 64 addresses of one
  form, such as :literal:`2001:4860:abcd:1::1` to :literal:`::40`, minus the
  time of one native call per address that returns the kernel's objects,
  divided by 64.
* G is the CPU time of one guarded request over loopback whose host resolves
  to one address, from :file:`measure-php-baseline.php --end-to-end`. A fixed
  resolver answers there, so G contains no DNS work.
* E(n) is the CPU time of :literal:`PolicyEngine::evaluate()` with
  :literal:`n` addresses of the same form and 128 endpoint profiles, with the
  same fixed resolver. G + E(n) − E(1) estimates a guarded request whose host
  resolves to :literal:`n` addresses.

The share of classification in PHP uses the PHP time per address instead of
Δ. :file:`measure-like-for-like.php` computes both from its report and the
baseline report it is given.

The PHP classifier looks for a global IPv6 address among the allocated
prefixes, the longest first, in seven passes. The first two series used the
form :literal:`2001:4860:abcd:1::n`, which it finds in
:literal:`2001:4800::/23` in the first pass. Public addresses in the
registries' /12 blocks, such as :literal:`2606:2800:220:1:248:1893:25c8:1946`
of the comparison table, are found only in the seventh pass, like
:literal:`2600:4860:abcd:1::n` in :literal:`2600::/12`. The third series
measured both forms. In PHP the second form took 1.06–1.13 µs more per address;
the native call took 0.66–0.67 µs for either.

.. list-table:: Third series, addresses of the form 2001:4860:abcd:1::n
    :header-rows: 1

    * - Resolved addresses
      - Estimated CPU time of the request
      - Classification in PHP
      - Saved by native classification
    * - 1
      - 545–639 µs
      - 0.6–0.7 %
      - 0.5–0.6 %
    * - 4
      - 566–660 µs
      - 2.3–2.7 %
      - 1.9–2.2 %
    * - 16
      - 642–736 µs
      - 8.3–9.5 %
      - 6.9–7.9 %
    * - 64
      - 0.94–1.03 ms
      - 23.6–26.0 %
      - 19.5–21.5 %

.. list-table:: Third series, addresses of the form 2600:4860:abcd:1::n
    :header-rows: 1

    * - Resolved addresses
      - Estimated CPU time of the request
      - Classification in PHP
      - Saved by native classification
    * - 1
      - 545–639 µs
      - 0.8–0.9 %
      - 0.7–0.8 %
    * - 4
      - 569–663 µs
      - 3.0–3.4 %
      - 2.6–3.0 %
    * - 16
      - 658–754 µs
      - 10.5–11.9 %
      - 9.1–10.2 %
    * - 64
      - 1.01–1.11 ms
      - 28.7–30.9 %
      - 24.8–26.7 %

In the third series Δ was 3.15 µs of 3.82 µs per address for the first form
and 4.21–4.28 µs of 4.88–4.96 µs for the second. One native call for all
64 addresses with the same objects saved as much as one call per address. The
two replaced runs of the series gave 19.2 % and 19.7 % for 64 addresses of
the first form and 24.2 % and 24.7 % for the second.

The later series, with the first form only, gave Δ 2.99–3.07 µs of
3.62–3.72 µs per address and a guarded request of 607–808 µs of CPU time. For
1, 4, 16 and 64 addresses it estimated savings of 0.4–0.5 %, 1.5–1.9 %,
5.3–6.8 % and 16.3–19.5 %, with classification in PHP at 19.7–23.6 % for 64;
its two replaced runs gave 22.0 % and 19.1 % for 64. The same formula applied
to the series of the first revision gives 0.5–0.6 % for one address and
18.6–22.7 % for 64, with classification at 22.4–28.6 %. With the one native
call of that series, which returns no canonical text, the saving for
64 addresses would be 20.6–26.6 %.

A host that DNS resolves costs more. The resolver of the default wiring asks
for A, AAAA and CNAME records and decodes and checks every answer in PHP. In
the third series it queried a DNS server on loopback that answered with one
or 64 AAAA records of the second form and a TTL of 0, so nothing was cached.
The answer with 64 records has 1,830 bytes. The query carries no EDNS, so
that answer does not fit into a UDP response, and the resolver asks again
over TCP. The request is then G + E_dns(n) − E(1), where E_dns(n) is the
evaluation with that resolver and E(1) belongs to the second form.
Resolution is E_dns(n) − E(n), and decoding is the PHP time for the three
responses of one resolution with one record and the four with 64.

.. list-table:: Third series, a host resolved through DNS to addresses of the form 2600:4860:abcd:1::n
    :header-rows: 1

    * - Item
      - 1 record
      - 64 records
    * - Estimated CPU time of the request
      - 706–803 µs
      - 1.66–1.74 ms
    * - Resolution, decoding included
      - 20.4–22.9 %
      - 36.2–39.3 %
    * - Decoding in PHP
      - 1.1–1.2 %
      - 8.0–8.4 %
    * - Classification in PHP
      - 0.6–0.7 %
      - 18.3–18.9 %
    * - Saved by native classification
      - 0.5–0.6 %
      - 15.8–16.3 %
    * - Saved by native decoding
      - 0.6–0.7 %
      - 5.8–6.1 %
    * - Saved by both
      - 1.1–1.3 %
      - 21.6–22.4 %

Native decoding of the four responses with 64 records took 37.5–37.8 µs
against 138.7–139.2 µs in PHP, with the same PHP values, and saved
101–102 µs; with one record it saved 4.7–4.8 µs. The single response with a
CNAME, 64 AAAA records and OPT of the comparison table took 150–166 µs in PHP
in the first series, of which native code saved 113–130 µs. In the replaced
runs of the third series both together saved 21.1 % for 64 records.

Guarded requests to hosts with many addresses were not measured end to end: the
loopback server answered under one address, and the evaluations with
:literal:`n` addresses ran without a request over the network. For one address
the gain is negligible, and for 16 or fewer it stays below 11 %. For 64
addresses the estimates reach both thresholds of Phase 3 in
:ref:`native-code-plan`, a stage of at least 20 % and a gain of at least 20 %,
in every run only for public addresses in the /12 blocks with the fixed
resolver: classification in PHP takes 28.7–30.9 % of the CPU time there, and
native classification would lower it by 24.8–26.7 %. For the first form the
stage is 23.6–26.0 %, and the gain straddles 20 %: 19.5–21.5 %, 19.2 % and
19.7 % in the replaced runs, 16.3–19.5 % in the later series. When DNS
resolves the host, as the default wiring does, classification alone is
18.3–18.9 %, below the stage threshold, and would save 15.8–16.3 %; native
classification and decoding together would save 21.6–22.4 %. The requests used
loopback without TLS; a TLS handshake adds CPU time to every request and lowers
every share. Whether real requests resolve to that many addresses is for the
profile of Phase 1 to show; Phase 3 decides with measurements of such requests.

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
  that a stale handle is not a use after free. It is not always refused,
  though. Handles are small process-wide numbers, and predictable: the first
  of a load is :literal:`0x100000000`. Any code in the process that may call
  the library can use them. The 32-bit generation of a slot wraps after
  2^32 − 1 creations in that slot; a handle released that long before then
  names the classifier that holds the slot. A function also checks its other
  arguments before the handle, so a released handle with invalid text gives
  :literal:`-2`, not :literal:`-1`.
  The table of classifiers belongs to the loaded library and is not released
  when PHP unloads it. A library loaded again starts its numbering anew, so a
  handle kept from before names a classifier of the new load, and classifiers
  that were not freed stay allocated. Native memory is outside
  :literal:`memory_limit`, and Rust's default reaction to a failed allocation
  is to end the process.
* **Bindings.** PHP caches the lookup of a struct field in the opcode that
  reads it and compares only the address of the C type. A binding created
  after an earlier one was released can get its type at the same address;
  field reads through it then returned other fields, and the adapter threw on
  them. With PHP 8.3.6 that happened to 1,096 of 6,000 adapters created one
  after the other, each with a binding of its own and with allocations of
  changing size between them, as :file:`compare-native.php` makes them. In a
  later rerun of that probe no adapter was affected without those
  allocations, and 1,123 were with them. The probe was a script of a review
  and is not part of the repository; the differential test keeps the case
  with 256 adapters. :file:`NativeKernel.php` therefore shares one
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

.. _native-code-payload:

Payload work: request bodies and responses
==========================================

The measurements above concern the guard's own kernel. Around an outgoing
request, an application does other CPU work as well: it builds a JSON, XML
or form body from objects, arrays, table rows or CSV, and it turns JSON, XML
or HTML responses, error responses included, into arrays, objects or table
rows. A second study asked whether native code pays off there. It has three
parts: a survey of what real code sends and receives, a second prototype
measured against the fastest PHP that does the same work, and the Rust work
that TextDB recorded earlier. The prototype, its scripts and all tables are
in :file:`Build/Research/RustFfi/payload/`; its :file:`RESULTS.md` reads the
series workload by workload.

.. _native-code-payload-survey:

What real code sends and receives
---------------------------------

The survey read 165 flows in the code of eight groups on 2026-12-06. A flow
is one body that one piece of code builds or reads, with its trigger, its
wire format, the PHP functions on both sides, and sizes where code, fixtures
or documentation state them. The code was read, not run. 83 flows parse a
body, 24 build one and 58 do both. Not every flow is an outgoing HTTP
exchange: the XLIFF imports of TextDB, JSON that TER stores in its database,
its mails, l10nmgr over FTP and in2publish over SSH are flows too. The list
of flows is a working record of the survey and not part of the repository,
so the counts on this page cannot be rechecked from the repository; the
sources cited below, at the commits named, can.

.. list-table::
    :header-rows: 1

    * - Group
      - Code read
      - Flows
    * - TYPO3 Core
      - :literal:`TYPO3/typo3`, branch main at :literal:`9da8f0d`
        (15.0.0-dev)
      - 16
    * - The code of the TYPO3 Extension Repository (TER)
      - :literal:`extensions.typo3.org/ter` on git.typo3.org, branch develop
        at :literal:`99ab26f`; the upload tool :literal:`TYPO3/tailor`; the
        SOAP-era TER
      - 25
    * - Search and import
      - ext-solr, ext-tika, ke_search, external_import with svconnector,
        news with news_importicsxml, kitodo.presentation
      - 25
    * - API clients
      - powermail, tt_address, deepltranslate-core, sentry_client,
        rx-shariff, recaptcha, typo3-matomo-widgets, cart, oauth2,
        aus_driver_amazon_s3, tinyimg, filefill, varnish, and the SDKs they
        call
      - 20
    * - Crawling and rendering
      - crawler, typo3-warming with cache-warmup, staticfilecache, Yoast SEO,
        in2publish_core, web2pdf, l10nmgr, t3monitoring_client
      - 22
    * - TYPO3 extensions and applications under :literal:`lufox-digital`
      - 20 public repositories, among them nr-llm, nr-vault, Universal
        Messenger and timetracker
      - 25
    * - PHP SDKs under :literal:`lufox-digital`
      - 12 public PHP SDKs and one TypeScript monorepo
      - 21
    * - TextDB and its XLIFF library, also under :literal:`lufox-digital`
      - :literal:`t3x-nr-textdb` on five branches and
        :literal:`t3x-nr-xliff-streaming`
      - 11

The code of TER is at
`git.typo3.org <https://git.typo3.org/services/t3o-sites/extensions.typo3.org/ter>`__;
every other repository is public on GitHub, except rx-shariff and varnish,
which are on GitLab.

.. list-table:: Workload classes of the survey
    :header-rows: 1

    * - Class
      - Where, for example
      - Size in the sources
      - Measured here as
    * - JSON in both directions, as arrays or objects
      - Core's clients for the TER API and FAIR, oEmbed, the version check;
        six scheduled JSON pulls and the REST API of TER; 26 PSR-18 call
        sites in the SDKs; LLM and API clients in extensions
      - 0.3–122 kB; agent histories up to about 1 MB (derived)
      - JSON to arrays, one value, error responses
    * - Paged lists to rows
      - Jira and Personio in timetracker, OAI-PMH in kitodo.presentation
      - about 10 kB to 1 MB per page (derived)
      - Some members of every object
    * - A large XML file to rows
      - Core's import of the TER extension list; the XLIFF imports of
        TextDB
      - several MB of gzip; XLIFF of 1.7–130 MB with 10,000–419,428 units
      - Extension index, XLIFF, imports with a database
    * - An XML document to objects
      - SOAP in sdk-eu-vat, METS in kitodo.presentation, RSS in Core's
        dashboard, S3 listings in aus_driver_amazon_s3, sitemaps in
        cache-warmup
      - SOAP 57 kB to 1.6 MB, METS 43–176 kB, RSS up to 1.07 MB, up to
        1,000 keys per S3 page, up to 45,920 URLs per sitemap file
      - XML to rows; the object mappers were not measured
    * - HTML to text or tagged XML
      - Yoast SEO, ext-solr, deepltranslate-core, nr-llm
      - pages up to 5 MiB; rich-text fields up to 128 KiB per request
      - HTML to fields
    * - Rows to a body
      - Core's webhooks, a pages row as signed JSON; the Solr documents of
        ext-solr and kitodo.presentation; the extension index of TER, a file
        that Core downloads, not a request
      - Solr about 14 kB per document and at most 20 per request; the TER
        index about 92 MB of XML from about 50,000 rows (derived)
      - Arrays to JSON, rows to XML, form and multipart bodies, CSV to
        NDJSON
    * - Binary data as base64 inside JSON or XML
      - images and PDFs in nr-llm, labels in the parcel SDKs; TER encodes
        uploaded files internally, the upload itself is multipart with a
        binary file part
      - up to 27 MB for an image of 20 MB; TER uploads up to 30 MiB
      - Not measured: base64, hashing and zlib are C code in PHP
    * - Many small label files to arrays, locally
      - Core's label cache, language packs, every extension
      - Core: 213 label files with a median of 1.8 kB, and 117 files of ISO
        lists
      - Label files

Sources, as repository, commit, file and lines:

* JSON: :literal:`TYPO3/typo3` :literal:`9da8f0d`,
  :file:`typo3/sysext/extensionmanager/Classes/Remote/AbstractJsonApiClient.php`
  54–88; TER :literal:`99ab26f`,
  :file:`extensions/ter_rest/Classes/Middleware/RouteDispatcher.php` 63, which
  decodes the OpenAPI schema of 118,186 bytes on every request.
* Paged lists: :literal:`lufox-digital/timetracker` :literal:`b1b401f`,
  :file:`src/Service/Integration/Jira/JiraOAuthApiService.php` 700–770.
* Large XML file: :literal:`TYPO3/typo3` :literal:`9da8f0d`,
  :file:`typo3/sysext/extensionmanager/Classes/Parser/ExtensionXmlParser.php`
  149–236 and
  :file:`typo3/sysext/extensionmanager/Classes/Domain/Repository/BulkExtensionRepositoryWriter.php`
  173–252.
* XML document: :literal:`lufox-digital/sdk-eu-vat` :literal:`8b1c2ac`,
  :file:`src/Client/SoapVatRetrievalClient.php` 189;
  :literal:`andersundsehr/aus_driver_amazon_s3` :literal:`b33689f`,
  :file:`Classes/Driver/AmazonS3Driver.php` 1571–1632;
  :literal:`eliashaeussler/cache-warmup` :literal:`2bcb1b2`,
  :file:`src/Xml/SitemapXmlParser.php` 98–136.
* HTML: :literal:`web-vision/deepltranslate-core` :literal:`4885d0b`,
  :file:`Classes/Service/HtmlXmlConverter.php` 83–145;
  :literal:`TYPO3-Solr/ext-solr` :literal:`6a47e45`,
  :file:`Classes/HtmlContentExtractor.php` 120–139.
* Rows to a body: :literal:`TYPO3/typo3` :literal:`9da8f0d`,
  :file:`typo3/sysext/webhooks/Classes/Message/PageModificationMessage.php`
  43–63; :literal:`kitodo/kitodo-presentation` :literal:`88e8872`,
  :file:`Classes/Common/Indexer.php` 120–170; TER :literal:`99ab26f`,
  :file:`extensions/ter_fe2/Classes/Service/ExtensionIndexService.php` 67.
* Base64: :literal:`lufox-digital/t3x-nr-llm` :literal:`ccd3b07`,
  :file:`Classes/Specialized/Document/DocumentAnalysisService.php` 268–330;
  TER :literal:`99ab26f`,
  :file:`extensions/ter_fe2/Classes/Utility/ArchiveUtility.php` 172.
* Label files: :literal:`TYPO3/typo3` :literal:`9da8f0d`,
  :file:`typo3/sysext/core/Classes/Localization/Loader/XliffLoader.php`
  71–191 and :file:`typo3/sysext/core/Classes/Localization/CacheWarmer.php`
  37–79.

What the survey shows:

* **By count, small exchanges dominate.** In the SDKs and the API clients,
  most flows send a few parameters or a small JSON object and decode a JSON
  answer into arrays or objects, often through a mapper. Core's outgoing
  flows are mostly GETs of binary or XML documents, with three small JSON
  clients. The SDKs have 26 PSR-18 call sites against six SOAP call sites;
  eleven of the twenty flows of the API clients send flat parameters or a
  small JSON object and read a few keys of the answer.
* **By weight, bulk jobs dominate.** Indexing loops, imports and exports run
  in the scheduler or on the command line and process a whole source per
  run. 61 of the 88 bulk flows read from a database or write to one.
* **TYPO3 Core** has 15 outgoing flows and one incoming. The only bulk
  transformation of an HTTP payload is the import of the TER extension
  list: gzip-compressed XML through the SAX parser of ext/xml, 4 kB at a
  time, into rows of 25 columns, 50 per INSERT on MySQL and PostgreSQL and
  39 on SQLite, whose limit of 999 bound parameters Core respects. Every
  installation also parses label files, locally; the survey listed that as
  a gap, and this study measured it.
* **The code of TER** sends little HTTP. Its heavy work builds the
  extension index, about 92 MB of XML from every version row (DOM, gzip at
  level 9), and processes uploads of up to 30 MiB (base64, md5, serialize,
  gzcompress, SHA).
* **Measurements are rare.** Besides TextDB and its XLIFF library, one surveyed
  repository records how long a transformation itself takes: TYPO3 Core at
  :literal:`9da8f0d` replaced masterminds/html5 by PHP's native
  :literal:`Dom\HTMLDocument` in its HTML transformation and records that
  parsing and serialising about 510 KB of HTML took about 8 ms instead of about
  130 ms on PHP 8.5, 12 to 16 times as fast
  (:file:`typo3/sysext/core/Documentation/Changelog/15.0/Important-111440-HtmlTransformationUsesNativeHtml5Parser.rst`
  29–32). deepltranslate-core still parses with masterminds/html5. The release
  notes of ext-solr give 493.9 s and later 431.3 s for 59 pages without
  separating rendering from transformation.

.. _native-code-payload-method:

The second prototype and how it was measured
--------------------------------------------

* **Native code.** A Rust library behind a C interface with a reader of XML
  records (quick-xml), a CSV reader, a projection of JSON members, a
  conversion of JSON to XML, an HTML extraction (html5ever) and functions
  that only measure the boundary. PHP calls it through FFI. It returns
  strings, JSON where PHP needs arrays.
* **The same readers as a PHP extension**, built with ext-php-rs 0.17.1,
  that returns PHP arrays, and the third-party extension simdjson for JSON.
  A TYPO3 extension can install neither; they show what the same native
  code achieves without the FFI boundary.
* **PHP.** For every workload the fastest PHP implementation whose result
  equals the native one, including ports of Core's parser for the extension
  index and of its XLIFF loader. For CSV the series of 2026-12-06 had only
  :literal:`fgetcsv()`; one anchored :literal:`preg_match_all()` over the
  whole text, which returns the same rows, is 2.3–4.4 times as fast and was
  measured in three later series.
* **Inputs.** Generated from a fixed seed and sized after the survey, except
  the label files of TYPO3 Core. The extension index is synthetic, because
  the real one could not be downloaded here.
* **Timing.** CPU time of the process per call, implementations interleaved
  round by round, cached memory returned to the system before each batch.
  Five plain series of the workloads and three of the database share, both
  once more with OPcache and the tracing JIT, one series without returning
  memory, one of peak memory, one of the bytes on the wire and three of the
  label files, between 11:01 and 12:41 UTC on 2026-12-06, with PHP 8.3.6 on
  the machine described above. The CSV workloads with the regular
  expression, their database share, their peak memory and the first load of
  the library in a new process were measured on 2026-12-08 on another
  machine, a Xeon at 2.10 GHz, while other jobs ran on it; only ratios
  within those series are used.
* **The job.** Each transformation is set beside decompression and the
  transfer of the compressed bytes at 100 Mbit/s and at 1 Gbit/s. The
  transfer time is computed from the byte count, without latency, TLS or
  server time, so every share of the transformation is an upper estimate.
  Two imports were measured end to end into SQLite in the same process.

.. _native-code-payload-results:

Results
-------

The speed-up is the CPU time of the fastest PHP divided by that of the
native path, as the range over the series. The job factor applies the change
to transformation, decompression and the computed transfer at 100 Mbit/s.
The CSV rows give the ranges of the three series of 2026-12-08 against the
regular expression, and those of 2026-12-06 against :literal:`fgetcsv()`.

.. list-table::
    :header-rows: 1

    * - Work
      - Fastest PHP
      - Native path, speed-up
      - Effect on the job
    * - Arrays to JSON, 288 bytes to 20 MB
      - :literal:`json_encode()`, C code
      - None built: making the string is the work
      - Encoding is 2–4 % of the job
    * - Rows to XML, 10,000 and 100,000 rows
      - :literal:`XMLWriter` or concatenation, whichever was faster in the
        series
      - FFI with :literal:`json_encode()` 0.72–0.99×, once 1.03× against
        :literal:`XMLWriter`; from JSON text that exists 1.37–1.54×
      - 0.98–1.03×
    * - Form body of 14 fields; with 1,000 line items
      - :literal:`http_build_query()`
      - FFI floor 0.44–0.49×; 1.54–1.58×
      - The body is 1–2 % of the job
    * - Multipart body with a file of 1 or 10 MiB
      - Concatenation with :literal:`file_get_contents()`
      - PHP comes within 1.1–1.5× of the FFI floor
      - 1.00×
    * - CSV to NDJSON, 10,000 and 200,000 records
      - One :literal:`preg_match_all()` and :literal:`json_encode()` per
        record, into a string or a file
      - FFI 2.56–6.82×; against :literal:`fgetcsv()` 8.25–11.2×
      - 1.08–1.28×, at 1 Gbit/s 1.53–2.88×
    * - Error response of 288 bytes
      - :literal:`json_decode()`, 840 ns
      - An FFI call that only copies it takes 537 ns;
        :literal:`FFI::cdef()` takes 148 µs again in a process, 2.0–3.9
        times as much the first time
      - Below 0.1 % of a job with a round trip of 1 ms
    * - JSON to arrays, 20 kB to 20 MB
      - :literal:`json_decode()`
      - FFI cannot return arrays; simdjson 1.5–2.8×
      - simdjson 1.08–1.11×
    * - One member of a JSON document
      - :literal:`json_decode()` and array access
      - simdjson 4.8–10×
      - 1.04–1.19×
    * - 3 of 30 members of every object, 5,000 and 50,000 objects
      - :literal:`json_decode()` and :literal:`array_column()`
      - FFI 2.5–3.1×; peak memory 31 MiB instead of 294 MiB
      - 1.13–1.16×
    * - Extension index to rows, 3,200 and 32,000 versions
      - ext/xml with SAX handlers, as in Core
      - FFI with :literal:`json_decode()` 0.97–1.13×; extension 2.0–2.5×
      - Extension 1.22–1.26×
    * - XLIFF to rows, 10,000 and 419,428 units
      - ext/xml with SAX handlers
      - FFI 1.25–1.35×; extension 2.2–2.4×
      - Extension 1.30–1.35×
    * - Core's 213 label files, one pass
      - Port of Core's XLIFF loader with SimpleXML, 16.9 ms
      - FFI 1.67–1.76×; extension 2.52–2.67×
      - Saves 6.5–10.8 ms per cold label cache; the cache write takes
        22.7 ms
    * - CSV to rows, 10,000 and 200,000 records
      - One :literal:`preg_match_all()`, 2.3–4.4× as fast as
        :literal:`fgetcsv()`
      - FFI 0.83–1.48×; extension 2.39–3.81×; against :literal:`fgetcsv()`
        FFI 2.9–3.7×, extension 7.5–11×
      - FFI 0.94–1.18×, extension 1.23–1.53×
    * - HTML to fields, pages of 101 kB and 1 MB
      - Regular expressions and :literal:`strip_tags()`, no parser
      - html5ever through FFI 0.22–0.26×; against :literal:`DOMDocument`
        2.0–3.3×
      - 0.59–0.61× against regular expressions

Beside the table:

* **Imports with a database**, end to end into SQLite in the same process. Core
  writes the extension index without an explicit transaction, so every
  statement commits; there the database took about half of the import. FFI made
  the import 1.00–1.08× as fast, the extension 1.26–1.40×, and a parser that
  took no time at all would reach 1.75–2.18×. With one transaction around the
  import, parsing is two thirds to four fifths of it: the extension reached
  1.5–1.9× for the index. For a CSV table it reached 2.2–3.3× and FFI 1.8–2.3×
  against :literal:`fgetcsv()`, but against a reader with
  :literal:`preg_match_all()` the extension reached 0.98–1.65× and FFI
  0.76–1.06× in one transaction. The time inside the database differed between
  paths that issue the same statements by up to 23 %, so the upper ends of
  these ranges include database noise; some measured factors exceed what
  parsing in no time would allow. A database server costs more per statement
  than SQLite in the process, so these shares of parsing are upper estimates.
* **Memory.** The FFI path to arrays holds the JSON text and the arrays at the
  same time and peaks above PHP's own readers: 162 MiB against 112 MiB for the
  extension index, 375 MiB against 291 MiB for CSV. The extension peaks below
  them, at 91 MiB and 239 MiB. The CSV reader with :literal:`preg_match_all()`
  peaked highest, at 441 MiB. Memory that libxml2 or a native library allocates
  does not count against :literal:`memory_limit`: SimpleXML held the XLIFF
  document of 102 MB in 949 MiB, of which PHP saw 272 MiB.
* **Core's label files.** A label file is parsed only when its entry in the
  label cache is missing: after the caches are flushed, in
  :literal:`typo3 cache:warmup`, and for a language and file that nobody
  requested since. For the 213 label files, writing the results to the
  cache took longer than the native parse, 22.4–23.7 ms per pass, and Core
  builds a message catalogue from each file on top, which was not measured.

.. _native-code-payload-vehicles:

What decides: the vehicle
-------------------------

* **FFI, one call per document.** A string goes into the library without a
  copy, and a result comes back as one copy. A call costs 41 ns; loading
  the library costs 148 µs again in a process and 2.0–3.9 times as much
  the first time. FFI cannot create PHP arrays, so
  every result that PHP needs as arrays costs a :literal:`json_decode()`,
  0.30–0.38 of the time PHP's own XML reader took for the same records,
  while the native reader before it was only 1.6–2.2× as fast as that
  reader. Through FFI, native code gained most where its result is text
  or much smaller than its input: CSV to NDJSON (2.56–6.82× against the
  fastest PHP), a few members of a JSON list (2.5–3.1×). Where PHP needs
  arrays it gained less: CSV rows 0.83–1.48× against the fastest PHP, XML
  rows 0.97–1.35×, the HTML fields 2.0–3.3× against
  :literal:`DOMDocument`.
* **FFI for many small documents.** The cost of the call is small against a
  parse: copying a label file through FFI and back took 0.8 µs, parsing it
  in PHP 79 µs. What remains is the JSON text of the rows and its
  :literal:`json_decode()`, 3.2–3.4 ms of the 9.8 ms that one pass over
  Core's labels took through FFI.
* **A PHP extension** builds the arrays itself. The same Rust readers were
  2.0–2.5× as fast as PHP for XML, 2.39–3.81× for CSV and 2.52–2.67× for the
  label files, and faster than FFI wherever both were measured. An extension
  needs a binary for every PHP minor version, thread-safety mode, CPU
  architecture and C library, an operator who installs it and a channel outside
  TER and Composer; see :ref:`native-code-alternatives`.
* **An all-native pipeline**, as on the TextDB branch below, hands a file path
  and the database credentials to the library, which parses and writes over a
  connection pool of its own. No PHP array is built, but the import leaves
  TYPO3's database layer, its connection settings and its transactions, and the
  library brings a database client of its own.
* **In a web request** FFI needs a preloaded helper or
  :literal:`ffi.enable=true`; see :ref:`native-code-ffi`. Imports and index
  builds run in the scheduler or on the command line, where FFI works with
  the defaults.

.. _native-code-payload-failures:

What failed and where the implementations disagree
--------------------------------------------------

* One :literal:`xml_parse()` call with a whole document of more than
  10,000,000 bytes fails on PHP 8.3 with "No memory", after the handlers
  have seen the whole document. libxml2 refuses such a chunk without
  :literal:`XML_PARSE_HUGE`, which ext/xml offers only from PHP 8.4 on as
  :literal:`XML_OPTION_PARSE_HUGE`. Core feeds its parser 4 kB at a time and
  is not affected; the measurements do the same.
* :literal:`str_getcsv()` per line, a common shortcut, cannot read CSV whose
  quoted fields hold line breaks.
* On 46 of 120 small inputs at least one PHP implementation returns
  something else than the native path: entities of a DOCTYPE, ISO-8859-1
  and control characters in XML; escapes, byte order marks and line ends in
  CSV; float formatting and invalid UTF-8 when rows become XML; character
  sets and parse rules in HTML. Each difference needs a decision before a
  native reader may replace a PHP one.
* For Core's label files the native mapping is narrower than Core's loader:
  it refuses plural groups and units inside groups; it returns the text of
  every descendant of :literal:`source` and :literal:`target`, where
  SimpleXML returns only the element's own text; it takes
  :literal:`xml:space` only from the unit, where Core reads it from
  :literal:`source` or :literal:`target` first; and it reads the units of
  every :literal:`file` element, where Core reads only the first. No file of
  Core has any of these, so the results were equal for all 330 files. Label
  files of other extensions can differ.
* The native readers were neither fuzzed nor reviewed. The XML reader is no
  conforming XML processor: it reads UTF-8 without a DTD and does not
  resolve namespaces.
* An automated review after the series found defects in the prototype,
  reproduced on 2026-12-08 and listed with their inputs under "Known
  defects" in :file:`Build/Research/RustFfi/payload/README.md`: an HTML page
  of 37 kB made the HTML tree take 614 MiB, and a larger one ended the PHP
  process; repeated names are compared with every earlier name, so one XML
  record with 40,000 distinct children or a CSV header of 40,000 names took
  2–3 s; the extension sizes every row like the widest row before it, so a
  document of 29 kB held 39 MiB of PHP memory; the file variant of the CSV
  reader holds the longest record; the same path as source and target
  empties the source; and character references in attribute values are not
  checked. They are not fixed, because a fix changes the code whose timings
  are published; the generated inputs do not have these shapes.

.. _native-code-payload-textdb:

Earlier Rust work: TextDB
-------------------------

The TYPO3 extension TextDB imports XLIFF files into a translation table. Its
public repository `lufox-digital/t3x-nr-textdb
<https://github.com/lufox-digital/t3x-nr-textdb>`__ records several
approaches on branches, with the repository's own measurements on other
machines and databases. They are quoted as recorded and were not repeated
here.

* **Main ships PHP.** The import reads the file with Core's XLIFF loader and
  writes the translations in chunks of 1,000 entries without Extbase, in one
  database transaction. For a file of 10 MB with 48,500 units the
  repository records 10 s on SQLite, 44 s on MariaDB 10.11 and 31 s on
  PostgreSQL 16, against 33 s, 175 s and 270 s before bulk writes. Of the
  44 s of a backend upload on MariaDB, 25 s were CPU time, not broken down
  further (:file:`Documentation/KnownProblems/Index.rst` and
  :file:`CHANGELOG.md` on main at :literal:`8124fde`).
* **Batching in PHP** gave the largest factors: 19.9 s became 1.1 s for a
  file of 1 MB and 188.9 s became 5.8 s for 10 MB, 18× and 33×, and 6.18×
  and 24.18× in a second environment
  (:file:`Documentation/TechnicalAnalysis/ADR-001-DBAL-Bulk-Import.rst` on
  the branch :literal:`feature/async-import-queue`).
* **All in Rust**, on the branch :literal:`feature/rust-ffi-bulk-optimization`
  at :literal:`014969e`: one FFI call hands the file path and the database
  credentials to a Rust library, which parses with quick-xml and writes over a
  connection pool of its own: with the defaults of the mysql crate 25.0.1,
  which the committed library contains, the pool opens ten MySQL connections
  and the import uses one of them (:file:`Build/Rust/src/db_import.rs`
  486–501). For 100 MB with 419,428 records it records 68.21 s with one UPDATE
  per record, of which parsing took 1.05 s and the database 66.54 s, and 11.88
  s after the 419,428 UPDATEs became 839 batched ones: parsing 0.48 s (4.0 %),
  conversion 0.18 s, database 11.19 s (94.2 %)
  (:file:`PERFORMANCE_OPTIMIZATION_JOURNEY.md`).
* **A streaming parser** in PHP, the XMLReader library
  :literal:`t3x-nr-xliff-streaming`, was integrated on the branch
  :literal:`feature/streaming-xliff-parser` and reverted one day later. The
  revert, commit :literal:`e33b424`, records 1.23 s for SimpleXML and
  7.13 s for the streaming parser on a file of 130 MB, and "XML parsing is
  NOT the bottleneck". The library itself records 0.42 s for SimpleXML
  against 3.96 s for streaming on 56.6 MB.

What the record teaches:

* Every large gain came from batching database writes: 18× and 33× in PHP,
  and 68.21 s to 11.88 s in Rust, where the database time fell from
  66.54 s to 11.19 s.
* Parsing was a small part, 1.5–4.0 % of the Rust import. Set beside its
  11.19 s in the database, this study's figures for the same number of
  records (1.20 s for PHP's SAX reader, 0.52 s for the extension, 0.96 s
  for FFI with :literal:`json_decode()`) make parsing in PHP about a tenth
  of that import; the extension would shorten it by about 5 %, FFI by about
  2 %. Two machines and two databases: an order of magnitude, nothing more.
* The "~25x faster" of the journey document sets the measured 11.88 s
  against an estimated baseline. No PHP run of the same file with batched
  writes is recorded.
* No branch reached main, which ships the PHP writer with chunks.

.. _native-code-payload-gaps:

Not measured
------------

* **E-mail.** Form mails and newsletters are MIME messages built in PHP:
  Fluid rendering, CSS inlining with a CSS parser in PHP, HTML turned into
  text with regular expressions, and the MIME assembly; base64 is C code.
  The loop over the recipients of a newsletter is the pattern of many small
  calls that the per-call cost of FFI punishes.
* **Protobuf and CBOR**, used by the OpenTelemetry export, a protocol of the
  AWS SDK and a format of Solarium, are usually encoded in userland PHP.
  Protobuf also has a C extension, a ready comparison of userland and native
  code that was not run.
* **Bulk bodies of thousands of documents**, such as NDJSON for
  Elasticsearch or OpenSearch and buffered Solr updates. In the survey a
  request carries at most 20 Solr documents, 30 shipments, 50 texts or 128
  documents to rerank. From PHP arrays the encoding is
  :literal:`json_encode()`; only CSV to NDJSON was measured.
* **Spreadsheets.** The XLSX exports of powermail and timetracker use
  PhpSpreadsheet, which keeps one object per cell and writes ZIP-packed XML
  in userland: one of the few purely userland transformations where a
  native writer could win clearly while the result stays bytes.
* **E-invoices** under EN 16931, XRechnung as UBL or CII and ZUGFeRD or
  Factur-X in PDF/A-3. No surveyed group covers them, and the survey has no
  size evidence.
* **TYPO3 as the producer**: headless JSON, JSON-LD, sitemaps and feeds on
  the frontend path. It was left out on purpose: it lies outside the
  outgoing requests that this page concerns.
* **Cached results.** Several surveyed clients, Core's TER client and its
  RSS widget among them, cache the decoded result and read it back on every
  hit, so the measured transformations run on a cache miss, not on every
  request; rx-shariff caches the JSON text and decodes it again on every
  hit. What TYPO3 caches has to be a PHP value, and a native handle cannot
  be cached, so cacheable results end as arrays in any case.
* A real network, a database server, the real extension index, PHP 8.4 with
  :literal:`Dom\HTMLDocument` and :literal:`XML_OPTION_PARSE_HUGE`, a web
  server and another machine.

.. _native-code-payload-verdict:

Verdict per class
-----------------

* **Building request bodies: nothing to gain.** The encoders for JSON, forms
  and XML are C code. Through FFI the data has to become a string first,
  and making that string is the work. The exception is CSV read and written
  as NDJSON: 2.56–6.82× through FFI against the fastest PHP, which makes
  the job 1.08–1.28× as fast at 100 Mbit/s.
* **Small JSON and error responses: the cost of the call dominates.** An FFI
  call that only copies a problem document costs two thirds of decoding it,
  and loading the library costs as much as 175 decodes again in a
  process and 350–700 the first time.
* **Large CSV and XML imports: batch the database writes first.** With a
  commit per statement, as Core writes, the database took about half of the
  index import, and the extension made it 1.26–1.40× as fast, FFI
  1.00–1.08×. For CSV, read with one :literal:`preg_match_all()` instead of
  :literal:`fgetcsv()` first: that alone made the reading 2.3–4.4× as fast.
  After that, a reader as a PHP extension in a separate package can be
  considered: 1.5–1.9× for the index import in one transaction, and
  0.98–1.65× for the CSV import against the regular expression. FFI helped
  neither import against the fastest PHP, because its rows have to be
  decoded again.
* **Large JSON to arrays: an existing extension.** FFI cannot return
  arrays. simdjson, an extension that exists, decoded 1.5–2.8× as fast as
  :literal:`json_decode()` and made the job 1.08–1.11× as fast; for one
  member of a document 4.8–10×, the job 1.04–1.19×.
* **Paged lists of which few members are needed: projection.** Picking 3
  of 30 members from every object through FFI was 2.5–3.1× as fast as
  :literal:`json_decode()` with :literal:`array_column()`, the job
  1.13–1.16×, and peaked at 31 MiB instead of 294 MiB.
* **Many small label files: a factor without weight.** 2.52–2.67× with an
  extension and 1.67–1.76× through FFI, which saves 6.5–10.8 ms per pass,
  and only while the label cache is cold.
* **HTML: correctness first.** Regular expressions are the fastest but no
  parser, and :literal:`DOMDocument` uses the HTML 4 parser of libxml2,
  which builds other trees than browsers do. What matters is an HTML5
  parser: html5ever through FFI was 2.0–3.3× as fast as
  :literal:`DOMDocument`, and PHP 8.4 brings an HTML5 parser of its own.
* **None of it belongs in this extension.** HTTP Guard decides whether a
  request may go out; it does not transform bodies. A native reader or
  writer belongs in a separate package with criteria like those of
  :ref:`native-code-plan`.

.. _native-code-candidates:

Candidates and verdicts
=======================

Policy kernel primitives in Rust
--------------------------------

Normalization, address classification and CIDR matching.

* **Benefit:** 3.3–8.3× per classification, which is 1.99–5.34 µs depending
  on the address. With one address that is less than 1 % of a guarded
  request's CPU time. With 64 addresses, the most a resolution carries, the
  third series estimates 19.5–21.5 % for addresses that the PHP classifier
  finds in its first pass and 24.8–26.7 % for public IPv6 addresses in the
  registries' /12 blocks; see :ref:`native-code-request-share`.
* **Cost:** FFI is closed to web requests by default. Binaries are needed for
  every platform, and :literal:`PolicyEngine` needs a seam for another
  classifier.
* **Risk:** two implementations of the rules that decide whether an address
  may be contacted.
* **Verdict:** no, not through FFI. Part of that time is available in PHP:
  the wrapper around :literal:`inet_pton()` alone accounts for 527–548 ns of
  every classification, and the six further passes of the prefix loop for
  the 1.06–1.13 µs that an address in a /12 block costs more. Only hosts with
  many addresses bring the saving near the thresholds of Phase 3, above both
  only for public addresses in the /12 blocks with the fixed resolver;
  whether real requests have them is for the profile of Phase 1 to show, and
  the vehicle would be a PHP extension.

DNS wire codec or resolver in Rust
----------------------------------

* **Benefit:** 3.6–4.6× for decoding, which is 7.16–8.49 µs for an ordinary
  response and 113–130 µs for the response with 64 AAAA records of the
  comparison table. For a host resolved to 64 addresses native decoding saved
  101–102 µs in the third series, an estimated 5.8–6.1 % of the request's CPU
  time, and 21.6–22.4 % together with native classification; see
  :ref:`native-code-request-share`. A resolver itself waits for the network;
  its socket calls are C code in PHP already.
* **Cost and risk:** as above, for a parser of untrusted network input whose
  acceptance rules are part of :ref:`adr-0017`.
* **Verdict:** no, not on its own. Its gain counts only for hosts with many
  addresses and together with the classifier, so it would belong to the same
  proposal under Phase 3.

Bulk and offline analysis of decision logs
------------------------------------------

Classifying or grouping large numbers of recorded decisions outside a request,
for reports or audits.

* **Benefit:** 3.6–4.1× for grouping, below the factor of five that
  :ref:`native-code-plan` requires. Classifying many addresses reached 4.9–5.9×
  like for like in the first series and 5.7–5.8× in the later two, so like for
  like the factor straddles five. For packed input without a PHP value per
  address it reached 14.7–19.1×, but that row leaves out the parsing and the
  conversion that criterion 2 includes, and it does not compare with the best
  PHP implementation; it does not show criterion 2. What decides today is the
  first criterion: the extension has no such workload, and PHP classifies
  10,000 addresses in 30.0–37.4 ms. The sums stay small until inputs reach
  millions of records. The command line may use FFI with the defaults.
* **Cost:** a separately built and distributed binary; the extension package
  cannot carry an executable program today. Real events must be decoded before
  they can be grouped, and PHP does that in C already.
* **Risk:** low for the guard, because the path makes no policy decisions.
* **Verdict:** defer. It is the only place this ADR opens for native code,
  and only as a separate, optional command-line helper once the criteria in
  :ref:`native-code-plan` are met. Native code in the request path needs
  Phase 3 and a new ADR. A stand-alone program is preferable to an FFI
  library: starting a process took 732–923 µs in the published runs, which
  is irrelevant for a job that runs for seconds.

CPU-heavy transformations unrelated to policy
---------------------------------------------

Building request bodies and reading responses; image, document,
compression, hashing or serialization work.

* **Benefit:** measured for request and response bodies in
  :ref:`native-code-payload`. Building a body gains nothing, because PHP's
  encoders are C code. Reading XML and CSV into rows was 0.83–1.48× as
  fast as the fastest PHP through FFI and 2.0–3.81× with the same readers
  as a PHP extension. With gzip and a computed transfer at 100 Mbit/s, the best
  native reader made JSON and XML jobs 1.03–1.35× as fast. Images,
  documents, compression and hashing were not measured; PHP's own hashing,
  compression, JSON and regular expressions are C code already, and hashing
  a host name took 1.10–1.20 µs. This extension has no such workload.
* **Cost and risk:** a general native toolbox inside a security extension
  enlarges its attack surface and its release process for something that is
  not its purpose. Through FFI every result that PHP needs as arrays is
  decoded a second time; a PHP extension needs a binary for every platform.
* **Verdict:** no, not here. A concrete need belongs in a separate package and
  has to meet the same criteria; for imports, batched database writes come
  first.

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
  route outside TER and Composer. The payload study built its readers with it:
  they returned PHP arrays 2.0–2.5× as fast as PHP's fastest XML reader, where
  the same code through FFI reached 0.97–1.35×; see
  :ref:`native-code-payload-vehicles`. Verdict: the right vehicle if native
  code in the request path is ever justified. Not now.
* **A sidecar or egress proxy.** A filtering proxy such as `Smokescreen
  <https://github.com/stripe/smokescreen>`_ enforces address rules outside the
  PHP process. When all outgoing traffic is forced through it, it also covers
  clients that bypass the guard. It is infrastructure that an operator runs,
  and the guard rejects proxy routes today; see :ref:`security-proxy`.
  Verdict: useful defense in depth at the operator's level, no replacement for
  the guard and not part of this extension.
* **A helper process.** A separate program isolates crashes and memory from
  PHP. Starting one and waiting for it took 732–923 µs of wall time in the
  published runs, 0.95–1.48 times the wall time of a whole guarded request
  in the same run (512–858 µs); it was longer in eight of the ten runs, and
  it does not work where :literal:`proc_open()` is disabled. Verdict:
  suitable for offline work only.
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
      - Less than 1 % of a request's CPU time with one address, an
        estimated 19.5–26.7 % with 64, depending on the addresses
      - High
      - No
    * - DNS codec or resolver through FFI
      - 7.16–8.49 µs per ordinary response; with 64 records an estimated
        5.8–6.1 % of the request
      - High
      - No
    * - Offline bulk analysis
      - Grouping 3.6–4.1×, below the required factor of five; classification
        4.9–5.9× like for like; no workload today
      - Medium
      - Defer; criteria below
    * - Request bodies built in native code
      - None: the encoders are C code. CSV to NDJSON 2.56–6.82× is the
        exception
      - High for this extension
      - No
    * - Response readers through FFI
      - Rows 0.83–1.48×, then decoded again with :literal:`json_decode()`;
        Core's index import 1.00–1.08×
      - High for this extension
      - No
    * - Response readers as a PHP extension
      - Rows 2.0–3.81×; Core's index import 1.26–1.40× with a commit per
        statement; in one transaction the index import 1.5–1.9×, the CSV
        import 0.98–1.65×
      - High: a binary per platform, installed by the operator
      - Not here; a separate package, after batching the database writes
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
      - 732–923 µs per start
      - Offline only
    * - WebAssembly
      - Portability
      - Needs a native runtime
      - No
    * - Optimised PHP
      - Fixed work; the transfer overhead after a profile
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
   classification is less than 1 % of that time; with 64 addresses the third
   series estimates 18.3–30.9 %, depending on the addresses and on whether
   DNS resolves the host; see
   :ref:`native-code-request-share`.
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
  was shared, so absolute figures vary. Each range shows the spread of three
  consecutive runs of one series; a later run lay outside several ranges of
  the first series, see :ref:`native-code-rerun`.
* Most timings were taken with the first revision of the prototype. The
  current revision adds checks at the boundary and was timed only in the two
  later series, for the comparisons with the same PHP values, the shares of
  a guarded request and, in the third, the first load of the library.
* The end-to-end figures use loopback without TLS and without DNS; only the
  estimate for a host resolved through DNS used a DNS server on loopback.
  They show CPU overhead, not the latency of a real request.
* The savings inside :literal:`PolicyEngine` and the shares of a guarded
  request with several addresses are estimates.
* That TYPO3 creates the classifier at boot was read from the service wiring
  and not measured in a running TYPO3 instance.
* PHP-FPM, Apache, thread-safe PHP, long-running workers, aarch64, musl, macOS
  and Windows were not tested. The points under :ref:`native-code-open-points`
  were not examined.
* No HTTP client, resolver or WebAssembly module was built, and no PHP
  extension of the policy kernel; the payload study built its readers as one.
  The verdicts on them rest on the measurements of the existing path and on
  the cited documentation.
* The payload study used generated inputs except Core's label files, among
  them a synthetic extension index. Its transfer times are computed from
  byte counts, and its database is SQLite in the same process, not a
  database server. The survey read code and ran none of it, and the figures
  of TextDB are that repository's own. :ref:`native-code-payload-gaps` lists
  what was not measured.
* CI lints the PHP files of the research directory and checks their coding
  style, because both checks scan :file:`Build/`. The Security workflow runs
  its static analysis (Opengrep) and its secret scan (Betterleaks) on every
  pull request, and neither excludes this directory. Eleven findings of the
  static analysis are suppressed inline with a reason: in
  :file:`measure-php-baseline.php` two process starts and one file deletion,
  in :file:`measure-like-for-like.php` two process starts, in the scripts of
  the payload study four process starts, one file
  deletion and one call of :literal:`unserialize()` that admits no objects,
  as Core's parser of the extension index makes it. The scripts delete files
  only in work directories they made themselves. CI does not build the
  prototypes and runs neither the Rust tests nor the research scripts.
