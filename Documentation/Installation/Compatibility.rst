.. _compatibility:

====================
Compatibility matrix
====================

HTTP Guard runs on TYPO3 13.4 and TYPO3 14 with PHP 8.2 or newer and
Guzzle 7 or Guzzle 8. The lowest TYPO3 patch release depends on the
version: the published release 0.1.4 needs TYPO3 13.4.36 or 14.3.8, the
main branch, which is not released yet, accepts TYPO3 13.4.12 or 14.3.0;
see :ref:`compatibility-releases`. This page lists the declared version
constraints, the checks the extension performs at runtime and the
combinations that the project's continuous integration is configured to
test. The constraints come from :file:`composer.json` and
:file:`ext_emconf.php`; the test combinations come from the workflow files
under :file:`.github/workflows/`.

.. _compatibility-releases:

Published release and main branch
=================================

Only the TYPO3 range differs between the published releases and the main
branch. All other constraints and runtime checks on this page are the
same in both.

.. list-table:: TYPO3 range by version
    :header-rows: 1
    :widths: 28 36 36

    * - Where
      - Releases 0.1.0 to 0.1.4
      - Main branch, not released
    * - :literal:`typo3/cms-core` in :file:`composer.json`
      - :literal:`^13.4.36 || ^14.3.8`
      - :literal:`^13.4.12 || ^14.3`
    * - TYPO3 in :file:`ext_emconf.php`
      - :literal:`13.4.36-14.3.99`
      - :literal:`13.4.12-14.3.99`
    * - TYPO3 version accepted at runtime
      - From 13.4.36 up to, but not including, 14.0.0, or from 14.3.8 up
        to, but not including, 15.0.0.
      - From 13.4.12 up to, but not including, 14.0.0, or from 14.3.0 up
        to, but not including, 15.0.0.

:literal:`composer require netresearch/nr-http-guard:^0.1` and the TER
install 0.1.4, the newest published release, so on TYPO3 13.4.12 to
13.4.35 and 14.3.0 to 14.3.7 they find no installable version. Update
TYPO3 to 13.4.36 or 14.3.8 or later. The wider range applies from the
first release made from the main branch. Until then
:file:`ext_emconf.php` on the main branch still declares the version
number 0.1.4.

The tables in the rest of this page show the main branch.

.. _compatibility-constraints:

Declared version constraints
============================

.. list-table:: Composer requirements of netresearch/nr-http-guard on the main branch
    :header-rows: 1
    :widths: 30 30 40

    * - Component
      - Constraint
      - Note
    * - PHP
      - :literal:`^8.2`
      - The selected TYPO3 version may require a newer PHP release.
    * - :literal:`typo3/cms-core`
      - :literal:`^13.4.12 || ^14.3`
      - 13.4.12 is the first 13.4 release whose
        :php:`RequestFactory::request()` accepts the :literal:`$context`
        argument.
    * - :literal:`guzzlehttp/guzzle`
      - :literal:`^7.15.2 || ^8.2`
      - The matching Promises and PSR-7 majors are required.
    * - :literal:`guzzlehttp/promises`
      - :literal:`^2.5.1 || ^3.0.2`
      - Major 2 belongs to Guzzle 7, major 3 to Guzzle 8.
    * - :literal:`guzzlehttp/psr7`
      - :literal:`^2.13 || ^3.1`
      - Major 2 belongs to Guzzle 7, major 3 to Guzzle 8.
    * - :literal:`psr/http-client`
      - :literal:`^1.0`
      - PSR-18 interfaces of the bound clients.
    * - :literal:`psr/http-message`
      - :literal:`^2.0`
      - PSR-7 interfaces.
    * - :literal:`psr/log`
      - :literal:`^3.0`
      - Logger interface for decision events.
    * - :literal:`symfony/console`
      - :literal:`^7.4 || ^8.0`
      - Diagnostic commands.
    * - :literal:`ext-curl`
      - any version
      - See :ref:`compatibility-runtime` for the libcurl requirement.

.. list-table:: Classic installation constraints in ext_emconf.php
    :header-rows: 1
    :widths: 30 70

    * - Component
      - Constraint
    * - TYPO3
      - :literal:`13.4.12-14.3.99` on the main branch,
        :literal:`13.4.36-14.3.99` in 0.1.4. The contiguous notation
        cannot express the separate TYPO3 14 minimum; the runtime rejects
        TYPO3 14.0 to 14.2, and 0.1.4 also 14.3.0 to 14.3.7.
    * - PHP
      - :literal:`8.2.0-8.99.99`

Compatible patch and minor updates within these ranges do not require a
new HTTP Guard release. A constraint states what Composer may install. It
is not a statement that every combination inside the range has been
tested; see :ref:`compatibility-ci`.

.. _compatibility-runtime:

Checks at runtime
=================

The extension verifies its environment. In :literal:`enforce` mode a
failed check never leads to an unguarded request. What happens instead
depends on the requirement:

.. list-table:: Runtime requirements
    :header-rows: 1
    :widths: 18 44 38

    * - Requirement
      - Detail
      - If it is not met
    * - TYPO3 version
      - A release version in the form :literal:`X.Y.Z` from 13.4.12 up to,
        but not including, 14.0.0, or from 14.3.0 up to, but not including,
        15.0.0; in 0.1.4 from 13.4.36 and from 14.3.8. Development versions
        such as :literal:`14.3.x-dev` are rejected.
      - TYPO3 stops with :literal:`transport_unsupported` while it loads
        the extension, in every mode. No request is handled and no
        command runs, including :literal:`http-guard:doctor`.
    * - RequestFactory API
      - :php:`TYPO3\CMS\Core\Http\RequestFactory` must have the expected
        :php:`request()` signature with the four parameters
        :literal:`$uri`, :literal:`$method`, :literal:`$options` and
        :literal:`$context`.
      - The same as for the TYPO3 version.
    * - cURL
      - :literal:`ext-curl` with :php:`curl_multi_exec()` and the options
        :literal:`CURLOPT_RESOLVE`, :literal:`CURLOPT_FRESH_CONNECT` and
        :literal:`CURLOPT_FORBID_REUSE`; libcurl 7.59.0 or newer.
      - In :literal:`enforce` mode every guarded request is denied with
        :literal:`transport_unsupported`. :literal:`http-guard:doctor`
        reports this reason code with exit code 3.
    * - Guzzle packages
      - Guzzle 7 with at least Guzzle 7.15.2, Promises 2.5.1 and PSR-7
        2.13.0, or Guzzle 8 with at least Guzzle 8.2.0, Promises 3.0.2 and
        PSR-7 3.1.0. The installed versions are read from Composer's
        runtime metadata.
      - The same as for cURL.
    * - DNS
      - A readable :file:`/etc/resolv.conf` with one to three numeric
        name servers, or :literal:`resolver.staticHosts` entries for every
        host name that is called. See :ref:`security-dns`.
      - In :literal:`enforce` mode a request to a host name without a
        static entry is denied with :literal:`resolution_unverified`.
        :literal:`http-guard:doctor` performs no DNS query and does not
        report the fault; :literal:`http-guard:policy-check` for such a
        host name ends with exit code 4.
    * - Proxy
      - No :literal:`HTTP_PROXY`, :literal:`HTTPS_PROXY`,
        :literal:`ALL_PROXY` or :literal:`NO_PROXY` process variable in
        any letter case and no TYPO3 :literal:`HTTP.proxy` setting.
      - In :literal:`enforce` mode every guarded request is denied with
        :literal:`proxy_unsupported`. :literal:`http-guard:doctor`
        reports this reason code with exit code 3.

The libcurl minimum is a functional requirement, not a security
assessment. Install operating system and PHP security updates according
to the respective vendor's guidance.

.. _compatibility-ci:

Combinations in continuous integration
======================================

The workflow :file:`.github/workflows/ci.yml` configures the Unit test,
static analysis and code style jobs for the PHP versions 8.2, 8.3, 8.4,
8.5 and 8.6 with these fixed dependency sets. PHP 8.2 is excluded for
TYPO3 14.3.12.

.. list-table:: Fixed dependency sets in ci.yml
    :header-rows: 1

    * - TYPO3 Core
      - Guzzle
      - Promises
      - PSR-7
    * - 13.4.40
      - 7.16.3
      - 2.6.1
      - 2.13.5
    * - 13.4.40
      - 8.3.0
      - 3.1.0
      - 3.2.0
    * - 14.3.12
      - 7.16.3
      - 2.6.1
      - 2.13.5
    * - 14.3.12
      - 8.3.0
      - 3.1.0
      - 3.2.0

The workflow :file:`.github/workflows/verification.yml` configures the
native transport tests on PHP 8.5. Four rows pin TYPO3 14.3.12 with
Guzzle 7.16.0, 7.16.1, 7.16.3 and 8.3.0. Four further rows resolve the
newest compatible versions for TYPO3 :literal:`^13.4.12` and
:literal:`^14.3`, each with Guzzle :literal:`^7.15.2` and :literal:`^8.2`.

A workflow configuration describes what is tested, not that a particular
run passed. The results of the pipeline are shown on the repository's
pull requests and commits. :ref:`verification-report` records dated,
source-bound test runs and their limits.

.. _compatibility-unsupported:

Not supported
=============

* TYPO3 12 and older, TYPO3 13.0 to 13.4.11, TYPO3 14.0 to 14.2 and
  development versions of the Core. Release 0.1.4 also does not support
  TYPO3 13.4.12 to 13.4.35 and 14.3.0 to 14.3.7.
* PHP 8.1 and older.
* Guzzle 6 and older, and Guzzle majors newer than 8.
* HTTP proxies, including corporate forward proxies; see
  :ref:`security-proxy`.
* The PHP stream handler and requests with :literal:`stream => true`.
* HTTP/3. HTTP/1.0, HTTP/1.1 and HTTP/2 are accepted.
* Protocols other than HTTP and HTTPS. FTP, SFTP, SSH and similar
  connections are neither guarded nor provided by this version.
