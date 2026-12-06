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
the method, all figures and their limits. The ranges below are those of three
consecutive runs; a later run under different load lay outside several of
them. In short:

* In 171,701 comparisons on 130,205 distinct deterministic inputs the
  prototype returned what the PHP kernel returns. Like for like it
  classified, decoded and grouped 3.3 to 8.3 times faster. Building the rule
  tables gained 1.1× only without the schema validation of the PHP
  constructor; with it the native build was slower.
* A guarded request over loopback took 656–715 µs. Its policy evaluation took
  20.5–24.2 µs and the classification of its address about 3 µs. PHP's cURL
  extension, called directly, needed 45.1–58.6 µs for the same request. The
  remainder is spent in the PHP process around the transfer. The later run
  gave 512 µs for the guarded request and 78.5 µs for the direct call.
* The saving of native classification grows with the number of addresses a
  host resolves to. With one address it is about 0.5 % of the guarded
  request's CPU time. With 64 addresses, the most a resolution carries, it is
  an estimated 16–23 %, and classification in PHP takes 20–29 %. Requests
  with many addresses were not measured end to end.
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
#. Every native component is opt-in, and the PHP kernel stays the reference.
   An offline component makes no policy decisions. A native stage in the
   request path would take part in them; Phase 3 states what it has to show
   for that. A missing, incompatible or failing component makes its feature
   unavailable. Nothing falls back silently to a weaker check. The extension
   never requires :literal:`ffi.enable=true`.
#. Every native component is compared with the PHP reference by a differential
   test on every supported platform, is fuzzed, is built reproducibly with a
   pinned toolchain, and carries a signature and provenance for each binary.
#. The prototype stays under :file:`Build/Research/RustFfi/` as evidence. No
   package includes it. CI lints its PHP scripts and checks their coding
   style, and the static analysis and secret scan of the Security workflow
   cover it; three findings of the analysis in
   :file:`measure-php-baseline.php` are suppressed inline with a reason. CI
   builds and runs nothing of it.

.. _adr-0020-alternatives:

Alternatives considered
=======================

* **Rust policy primitives through FFI in the request path:** would save
  about 0.5 % of a guarded request's CPU time with one address and an
  estimated 16–23 % with 64, cannot run in web requests with PHP's defaults,
  and adds a second implementation of security-critical parsing.
* **Rust DNS codec or resolver:** would save an estimated 7.16–8.49 µs per
  ordinary response; the resolver itself waits for the network.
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
* **A helper process per request:** starting a process took 816–912 µs, more
  than a guarded request in every run.
* **WebAssembly:** PHP ships no runtime for it, so a native runtime would have
  to be loaded first.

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

The figures come from three consecutive runs in one session on one shared
virtual machine on 2026-12-06 with PHP 8.3.6, glibc 2.39 and rustc 1.97.0, on
branch :literal:`main` at commit :literal:`417121d`. A later run on the same
machine gave several values outside their ranges. The reports of all runs are
in :file:`Build/Research/RustFfi/measurements/`. The figures are exploratory
and no qualification evidence. Most timings were taken with the first
revision of the prototype. An automated review found that its batch call
could end the PHP process; the current revision refuses such a call. It was
compared with the PHP kernel again and timed in a later series on the same
day for the comparisons with the same PHP values and for the shares of a
guarded request, with :file:`Build/Research/RustFfi/measure-like-for-like.php`.
The differential test compares deterministic inputs against one C library; it
is no proof of equivalence.
That TYPO3 creates the classifier at boot was read from the service wiring and
not measured in a running instance. PHP-FPM, thread-safe PHP, long-running
workers, aarch64 and musl were not tested. Licence questions and loading
restrictions such as :literal:`noexec` mounts and SELinux were not examined;
see :ref:`native-code-open-points`. No HTTP client, resolver or PHP extension
was built. CI lints the research PHP scripts and scans them with the static
analysis and the secret scan of the Security workflow; it does not run them
and does not build the prototype.

.. _adr-0020-reassessment-trigger:

Reconsideration trigger
=======================

A real offline workload above the stated thresholds, a profile after the PHP
optimisations that shows a CPU-bound kernel stage of at least 20 % of the CPU
time of guarded requests as a real installation sends them, a change of PHP's
FFI defaults, or a distribution channel for TYPO3 extensions that carries
platform binaries requires a new assessment against the criteria of this
record.
