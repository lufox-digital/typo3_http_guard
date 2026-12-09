.. _adr-0020:

=======================================================================
ADR-0020: PHP remains the request path; native code only by measurement
=======================================================================

:Status: Proposed
:Date: 2026-12-06
:Relation: Concerns ADR-0009, ADR-0015 and ADR-0017; changes none of them.

.. _adr-0020-context:

Context
=======

The question is whether HTTP Guard should run CPU-intensive operations,
transformations or clients in Rust and call them from PHP through FFI, or
through another native route.

The security kernel parses targets, classifies addresses and decodes DNS
responses in PHP; see :ref:`adr-0009` and :ref:`adr-0017`. Its transport is
PHP's cURL extension. The extension is delivered as one installable package of
PHP source without a build step; see :ref:`adr-0015`.

A research prototype implements address classification, DNS response decoding
and a grouping of lines in Rust behind a C interface. It was compared with the
PHP kernel and measured on one machine. :ref:`native-code-evaluation` records
the method, all figures and their limits. Each range of this first study
spans the three consecutive runs of one series, the first unless another is
named; a later run under different load lay outside several ranges of the
first series. In short:

* In the differential test of its current revision, with 305,587 comparisons
  on 135,210 distinct deterministic inputs, the prototype returned what the
  PHP kernel returns. Like for like it classified, decoded and grouped 3.3 to
  8.3 times faster. Building the rule tables gained 1.1× only without the
  schema validation of the PHP constructor; with it the native build was
  slower.
* A guarded request over loopback took 656–715 µs. Its policy evaluation took
  20.5–24.2 µs and the classification of its address about 3 µs. PHP's cURL
  extension, called directly, needed 45.1–58.6 µs for the same request. The
  remainder is spent in the PHP process around the transfer. The later run
  gave 512 µs for the guarded request and 78.5 µs for the direct call.
* The saving of native classification grows with the number of addresses a
  host resolves to and depends on the addresses. With one address it is less
  than 1 % of the guarded request's CPU time. With 64 addresses, the most a
  resolution carries, the third series estimates 24.8–26.7 % for public IPv6
  addresses in the registries' /12 blocks, with classification in PHP at
  28.7–30.9 %, and 19.5–21.5 % for addresses that the PHP classifier finds in
  its first pass, with classification at 23.6–26.0 %. For a host resolved
  through DNS, native classification and decoding together would save an
  estimated 21.6–22.4 %. Requests with many addresses were not measured end
  to end.
* The classifier builds its tables in 401–434 µs. The service wiring creates
  it while TYPO3 boots. A bare :literal:`require` of the tables as a
  precompiled PHP file took 53–95 ns with the opcode cache, in two single
  runs.
* With PHP's default :literal:`ffi.enable=preload` the web SAPI refused FFI.
  FFI works from preloaded code after a :file:`php.ini` change and a restart.
  Request code may then call C functions and use C data that preloaded code
  created, but may not create C data itself. A preloaded helper with two
  methods was enough for request code to use the library; it serves every
  script of the server alike. :literal:`FFI::load()` failed where the server
  started as root and preloaded as another user; :literal:`ffi.preload`
  worked there. The other way is :literal:`ffi.enable=true`, which gives every
  PHP script of the server direct access to the C library.
* Native code needs one binary per CPU architecture and C library. The release
  proof covers source archives.

A second study asked the same of the work around a request: building JSON,
XML or form bodies from arrays, table rows or CSV, and reading JSON, XML or
HTML responses, error responses included, into arrays or rows. It read 165
flows in TYPO3 Core, the code of TER, community extensions and public
repositories, measured a second prototype against the fastest PHP for each
workload, and read the Rust work that the repository of TextDB records.
:ref:`native-code-payload` has the method, the figures and their limits. Its
ranges span the series named there, mostly the five plain series of the
workloads, and the workloads and sizes named; the TextDB figures are two
imports of that repository. In short:

* Building request bodies gains nothing: the encoders for JSON, forms and XML
  are C code, and making the string is the work. The exception, CSV read and
  written as NDJSON, ran 2.56–6.82× as fast through FFI as the fastest PHP,
  one :literal:`preg_match_all()` over the text, and 8.25–11.2× as fast as
  :literal:`fgetcsv()`.
* FFI cannot create PHP arrays. Every result that PHP needs as arrays costs a
  :literal:`json_decode()`, so XML readers through FFI reached 0.97–1.35×
  and CSV rows 0.83–1.48× against the regular expression. The same Rust
  readers as a PHP extension reached 2.0–2.5× for XML and 2.39–3.81× for
  CSV, faster than FFI wherever both were measured. simdjson, an existing
  extension, decoded large JSON 1.5–2.8× as fast as :literal:`json_decode()`.
* Whole jobs change less. With decompression and a transfer at 100 Mbit/s
  computed from the byte count, the best native reader made JSON and XML jobs
  1.03–1.35× as fast. Core's import of the extension index, with Core's
  transactions and its 50 rows per statement for a database server, ran
  1.00–1.08× as fast through FFI and 1.26–1.40× with the extension.
* In the records of TextDB every large gain came from batching the database
  writes, 18× and 33× in PHP. In its import written entirely in Rust, parsing
  was 1.5–4.0 % of the time.
* One pass over Core's 213 label files took 16.9 ms in PHP. Native readers
  would save 6.5–10.8 ms of it, and only while the label cache is cold.

.. _adr-0020-decision:

Decision
========

This record proposes the following. Apart from the research material, nothing
of it is implemented.

#. The installable extension contains no native code and loads none. Policy
   evaluation, DNS decoding and transfer control remain PHP. The transport
   remains PHP's cURL extension.
#. Performance work on the request path happens in PHP first: profile a
   guarded request, create the classifier on first use or load its tables
   precompiled, avoid validating an unchanged configuration again, and review
   the work that repeats per request.
#. Native code for offline bulk work on the command line may be proposed only
   when every criterion of Phase 2 in :ref:`native-code-plan` is met. The
   vehicle is an optional stand-alone program that PHP starts as a process and
   that is distributed outside the extension package. Among the criteria: a
   real offline workload for which the PHP implementation needs more than ten
   seconds, and a native implementation that is at least five times faster
   end to end. No such workload exists today, so no helper is built. Of the
   workloads measured here, the grouping reached 3.6–4.1× and would miss the
   factor; the classification of many addresses reached 4.9–5.9× like for
   like.
#. Native code in the request path needs a new ADR and has to meet every
   criterion of Phase 3 in :ref:`native-code-plan`. A profile, taken after
   the PHP optimisations, that shows a CPU-bound kernel stage of at least 20 %
   of the CPU time of guarded requests is the reason to write one. What
   decides is a measured reduction of that CPU time by at least 20 %, end to
   end, for requests as a real installation sends them, including the number
   of addresses their hosts resolve to. The vehicle is a PHP extension
   instead of FFI.
#. The thresholds in the two preceding points are policy choices. They state
   how much gain justifies the cost of a binary and are not derived from the
   measurements.
#. Native code for building request bodies or reading responses is no part
   of this extension. For imports of large documents the order is: batch the
   database writes, use the fastest PHP, such as ext/xml with SAX handlers,
   one :literal:`preg_match_all()` for CSV and :literal:`json_decode()`, and
   only then consider a reader as a PHP extension in a separate package,
   such as simdjson for JSON, under criteria like those of
   :ref:`native-code-plan`. For results that PHP needs as arrays the vehicle
   is a PHP extension, not FFI: the extension beat FFI wherever both were
   measured, FFI's gains against the fastest PHP stayed small for rows
   (0.83–1.48× for CSV, 0.97–1.35× for XML), and FFI is closed to web
   requests by default. This order follows from the measurements of
   :ref:`native-code-payload` and sets no threshold of its own.
#. Every native component is opt-in, and the PHP kernel stays the reference.
   An offline component makes no policy decisions. A native stage in the
   request path would take part in them; Phase 3 states what it has to show
   for that. A missing, incompatible or failing component makes its feature
   unavailable. Nothing falls back silently to a weaker check. The extension
   never requires :literal:`ffi.enable=true`.
#. Every native component is compared with the PHP reference by a differential
   test on every supported platform, is fuzzed, is built reproducibly with a
   pinned toolchain, and carries a signature and provenance for each binary.
#. The prototypes stay under :file:`Build/Research/RustFfi/` as evidence, the
   one of the payload study in :file:`Build/Research/RustFfi/payload/`. No
   package includes them. CI lints their PHP scripts and checks their coding
   style, and the static analysis and secret scan of the Security workflow
   cover them; eleven findings of the analysis are suppressed inline with a
   reason, three in :file:`measure-php-baseline.php`, two in
   :file:`measure-like-for-like.php` and six in the scripts of the payload
   study. CI builds and runs nothing of them.

.. _adr-0020-alternatives:

Alternatives considered
=======================

* **Rust policy primitives through FFI in the request path:** would save less
  than 1 % of a guarded request's CPU time with one address and, in the third
  series, an estimated 19.5–26.7 % with 64, depending on the addresses, cannot
  run in web requests with PHP's defaults, and adds a second implementation of
  security-critical parsing.
* **Rust DNS codec or resolver:** would save 7.16–8.49 µs per ordinary response
  and 113–130 µs for a response with 64 records. In the third series it would
  save 101–102 µs of the resolution of a host with 64 addresses, an estimated
  5.8–6.1 % of such a request. The resolver itself waits for the network. Its
  gain counts only together with the classifier.
* **Rust HTTP or API client through FFI:** the protocol work is native
  already. A second HTTP and TLS implementation needs the transport
  qualification again, and a client that does not implement the policy is an
  unguarded way out.
* **Requiring ffi.enable=true:** gives every PHP script of the server the C
  library, past :literal:`disable_functions`, :literal:`open_basedir` and
  :literal:`memory_limit`.
* **A PHP extension written in Rust, now:** avoids the limits of FFI but needs
  a binary for every PHP minor version, thread-safety mode, CPU architecture
  and C library, without a benefit that justifies them.
* **A sidecar or egress proxy instead of the guard:** infrastructure of the
  operator. It is useful defense in depth, but the guard rejects proxy routes
  today and the extension cannot supply it.
* **A helper process per request:** starting a process and waiting for it took
  732–923 µs of wall time in the published runs, 0.95–1.48 times the wall
  time of a whole guarded request in the same run (512–858 µs), longer in
  eight of ten runs.
* **WebAssembly:** PHP ships no runtime for it, so a native runtime would have
  to be loaded first.
* **Payload transformations through FFI:** request bodies gain nothing,
  because PHP's encoders are C code. Readers lose most of their gain to the
  :literal:`json_decode()` of their result and reached 0.97–1.35× for XML
  rows and 0.83–1.48× for CSV rows against the fastest PHP. Results that
  stay text or shrink gained more: CSV to NDJSON 2.56–6.82×, a projection
  of JSON lists 2.5–3.1×, and the HTML fields 2.0–3.3× against
  :literal:`DOMDocument`. An extension, simdjson for JSON or the same
  readers built as one, gained more wherever it was measured.
* **An import written entirely in native code**, as on a branch of TextDB:
  the library parses and writes over a connection pool of its own, ten MySQL
  connections with the defaults of its database crate. It
  leaves TYPO3's database layer, its connection settings and its
  transactions, and brings a database client of its own; in the recorded
  import, parsing was 1.5–4.0 % of the time, and batching the writes gave
  the gain.

.. _adr-0020-consequences:

Consequences
============

The extension stays installable from source without a compiler, a binary, a
:file:`php.ini` change or a restart. Supported platforms and the release proof
are unaffected.

The measured overhead of the guard remains for now. The PHP optimisations are
follow-up work with their own changes and measurements; this record promises
no results for them.

The prototype shows that the kernel's primitives can be reproduced in Rust,
and at what cost. It is not maintained as a second implementation and may be
removed once this proposal is rejected or superseded.

For payload work the record sets an order instead of a component: batched
database writes first, PHP's C functions second, a reader as a PHP extension
in a separate package last. :ref:`native-code-payload-verdict` gives the
verdict for the workload classes that were measured, among them large JSON
(simdjson) and paged lists (a projection).

Accepting this record does not rule out native code for good. It states what a
later proposal has to show.

.. _adr-0020-verification:

Sources and evidence
====================

:ref:`native-code-evaluation` holds the measurements, the observed behavior of
PHP FFI, the packaging and supply-chain analysis, the verdict for every
candidate and the phased plan. The prototype is in
:file:`Build/Research/RustFfi/src/` with its C declarations in
:file:`Build/Research/RustFfi/http_guard_native.h`.
:file:`Build/Research/RustFfi/compare-native.php` is the differential test and
the comparison, :file:`Build/Research/RustFfi/measure-php-baseline.php` the
PHP baseline, and :file:`Build/Research/RustFfi/README.md` lists the commands.

The figures of the first study come from series of three consecutive runs on
one shared virtual machine on 2026-12-06 with PHP 8.3.6, glibc 2.39 and rustc
1.97.0. The first series ran on branch :literal:`main` at commit
:literal:`417121d`. The research scripts are on the branch of this proposal,
and the two later series ran there, with the PHP kernel of that commit
unchanged. A later run on the same machine gave several values outside the
ranges of the first series, and the later series ran while the payload series
ran on the same machine. The reports of all
runs are in :file:`Build/Research/RustFfi/measurements/`. The figures are
exploratory and no qualification evidence. Most timings were taken with the
first revision of the prototype. An automated review found that its batch call
could end the PHP process; the current revision refuses such a call. It was
compared with the PHP kernel again and timed in two later series on the same
day for the comparisons with the same PHP values and for the shares of a
guarded request, with :file:`Build/Research/RustFfi/measure-like-for-like.php`;
the third series added a second address form, a host resolved through a DNS
server on loopback and the first load of the library. The differential test
compares deterministic inputs against one C library; it is no proof of
equivalence. That TYPO3 creates the classifier at boot was read from the
service wiring and not measured in a running instance. PHP-FPM, thread-safe
PHP, long-running workers, aarch64 and musl were not tested. Licence questions
and loading restrictions such as :literal:`noexec` mounts and SELinux were not
examined; see :ref:`native-code-open-points`. No HTTP client or resolver was
built, and no PHP extension of the policy kernel; the payload study built its
readers as one. CI lints the research PHP scripts and scans them with the
static analysis and the secret scan of the Security workflow; it does not run
them and does not build the prototypes.

The payload study is in :file:`Build/Research/RustFfi/payload/`. Its
:file:`RESULTS.md` reads the series; the reports are the files
:file:`payload-*.json` in :file:`Build/Research/RustFfi/measurements/`, and
:file:`payload-summary.md` there sums them up. The series ran between 11:01 and
12:41 UTC on 2026-12-06 on the same machine with PHP 8.3.6; the reports record
no commit of this repository. The CSV series against a reader with
:literal:`preg_match_all()` (:file:`csv-pcre-*.json`) and the first load of the
library in a new process (:file:`ffi-first-load-payload.json`) were measured on
2026-12-08 on another machine, a Xeon at 2.10 GHz, while other jobs ran on it;
only ratios within those series are used. The inputs are generated, except the
label files of TYPO3 Core at commit :literal:`9da8f0d`, and the extension index
is synthetic. Transfer times are computed from byte counts, and the database is
SQLite in the same process, not a database server. The survey read code at the
commits it names and ran none of it. The figures of TextDB are that
repository's own and were not repeated.

.. _adr-0020-reassessment-trigger:

Reconsideration trigger
=======================

A real offline workload above the stated thresholds, a profile after the PHP
optimisations that shows a CPU-bound kernel stage of at least 20 % of the CPU
time of guarded requests as a real installation sends them, a change of PHP's
FFI defaults, a distribution channel for TYPO3 extensions that carries
platform binaries, or measurements of payload work with real documents, a
real network or a database server that contradict the stated order requires
a new assessment against the criteria of this record.
