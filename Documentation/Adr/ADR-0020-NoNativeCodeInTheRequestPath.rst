.. _adr-0020:

=========================================================
ADR-0020: The request path stays PHP, without native code
=========================================================

:Status: Accepted
:Date: 2026-12-23
:Relation: Concerns ADR-0009, ADR-0015 and ADR-0017; changes none of them.

.. _adr-0020-context:

Context
=======

The question was whether HTTP Guard should run CPU-intensive work in Rust and
call it from PHP through FFI or another native route. The kernel parses
targets, classifies addresses and decodes DNS responses in PHP; see
:ref:`adr-0009` and :ref:`adr-0017`. The transport is PHP's cURL extension. The
extension is one package of PHP source without a build step; see
:ref:`adr-0015`.

A prototype was built and measured on one shared virtual machine on 6 December
2026 with PHP 8.3.6. The figures are exploratory. The ones that decide:

* A guarded request over loopback took 656 to 715 µs. The policy evaluation
  took 20.5 to 24.2 µs of it, including about 3 µs for classifying its IPv4
  address.
* With the same results, the prototype classified, decoded and grouped 3.3 to
  8.3 times as fast as PHP. For a host with one address, native classification
  saves less than 1 % of the CPU time of a guarded request. For a host with 64
  addresses, the most a resolution carries, the estimate is 19.5 to 26.7 %
  without DNS, depending on the addresses. When DNS resolves the host, it is
  15.8 to 16.3 %, or 21.6 to 22.4 % together with native decoding; this was
  measured with IPv6 addresses of one form, nothing cached and a second query
  over TCP.
* With PHP's defaults, FFI works in web requests only from preloaded code.
  Enabling it in general gives every PHP script of the server access to C
  functions.
* Native code needs a binary for each CPU architecture and C library, and a PHP
  extension also one for each PHP minor version and thread-safety mode.

.. _adr-0020-decision:

Decision
========

#. The request path stays PHP: policy evaluation, DNS decoding and transfer
   control. The transport stays PHP's cURL extension.
#. The extension contains no native code, loads none and never requires
   :literal:`ffi.enable=true`.
#. Performance work on the request path happens in PHP.

.. _adr-0020-alternatives:

Alternatives considered
=======================

* **Rust through FFI in the request path:** saves almost nothing for ordinary
  hosts, needs preloading or a wider FFI setting on the server and adds a
  second implementation of security-critical parsing.
* **A PHP extension written in Rust:** avoids the limits of FFI, but needs a
  binary for every combination of PHP version, thread-safety mode, architecture
  and C library without a gain that justifies it.
* **An HTTP client in Rust:** the protocol work of cURL is native already. A
  second HTTP and TLS implementation would need the qualification of the
  transport again.
* **Native code for building request bodies or reading responses:** no part of
  this extension. PHP's encoders are C code, and readers through FFI lose most
  of their gain when PHP needs the result as arrays.

.. _adr-0020-consequences:

Consequences
============

The extension stays installable from source, without a compiler, a binary, a
change of :file:`php.ini` or a restart. The measured overhead of the guard
remains until it is reduced in PHP. The prototype is not maintained.

.. _adr-0020-verification:

Sources and evidence
====================

The prototype, the measurement reports, the method and the evaluation are on
the branch `research/rust-ffi-2026-12
<https://github.com/lufox-digital/t3x-lf-http-guard/tree/research/rust-ffi-2026-12>`_,
in the state of commit `f64bd50
<https://github.com/lufox-digital/t3x-lf-http-guard/blob/f64bd5055b36d9830d610014f985b862e4e6d1b5/Documentation/Development/NativeCode.rst>`_.
They are not part of the extension, and its CI does not build or run them.
PHP-FPM, thread-safe PHP, aarch64 and musl were not measured, and no real
request was profiled for the number of addresses its host resolves to.

.. _adr-0020-reassessment-trigger:

Reconsideration trigger
=======================

The decision is reopened with a new ADR in one of these cases:

* **Request path:** a profile of guarded requests as a real installation sends
  them, taken after the work in PHP, shows a CPU-bound stage of the kernel with
  at least 20 % of their CPU time. Native code then has to reduce the CPU time
  of these whole requests by at least 20 %, measured end to end and confirmed
  on a second machine. Its form is a PHP extension, not FFI.
* **Offline work on the command line:** a real workload takes more than ten
  seconds in the best PHP implementation, built and measured, and a stand-alone
  native program is at least five times as fast end to end, decoding and
  conversion included.

These thresholds are policy choices and do not follow from the measurements. In
both cases the native part is optional, agrees with the PHP kernel in a
differential test on every supported platform, passes coverage-guided fuzzing,
comes as a reproducibly built, signed binary with named maintainers, and never
falls back silently to a weaker check.
