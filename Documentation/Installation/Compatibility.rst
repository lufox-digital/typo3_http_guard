.. _compatibility:

====================
Compatibility matrix
====================

HTTP Guard runs on TYPO3 13.4 from 13.4.12 and on TYPO3 14 from 14.3.0, with
PHP 8.2 or newer and Guzzle 7 or Guzzle 8. Versions up to 0.1.4 need TYPO3
13.4.36 or 14.3.8; see :ref:`compatibility-releases`. A classic installation
without Composer needs at least TYPO3 13.4.34 or 14.3.6. This page lists the
declared version constraints, the checks the extension performs at runtime and
the combinations that the project's continuous integration is configured to
test. The constraints come from :file:`composer.json` and
:file:`ext_emconf.php`; the test combinations come from the workflow files
under :file:`.github/workflows/`.

.. _compatibility-releases:

TYPO3 range by version
======================

The supported TYPO3 range grew with version 0.1.5.

.. list-table:: TYPO3 range by version
    :header-rows: 1
    :widths: 28 36 36

    * - Where
      - Versions 0.1.0 to 0.1.4
      - From version 0.1.5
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

On TYPO3 13.4.12 to 13.4.35 and 14.3.0 to 14.3.7, 0.1.5 is the oldest
version that can be installed. Versions 0.1.0 and 0.1.1 also limit
:literal:`symfony/console` to :literal:`^7.4`. The rest of this page
describes the current source.

.. _compatibility-constraints:

Declared version constraints
============================

.. list-table:: Composer requirements of netresearch/nr-http-guard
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
      - :literal:`^7.15.2 || ^8.5.5`
      - The matching Promises and PSR-7 majors are required. TYPO3 itself
        permits Guzzle 8 only from 13.4.35 and 14.3.7; with older releases
        Composer installs Guzzle 7. Guzzle 8.0.0 to 8.5.4 is excluded; see
        :ref:`compatibility-guzzle`.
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
      - :literal:`^1.1 || ^2.0`
      - PSR-7 interfaces. Guzzle 8 needs major 2.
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
      - :literal:`13.4.12-14.3.99`. The contiguous notation cannot express
        the separate TYPO3 14 minimum; the runtime rejects TYPO3 14.0 to
        14.2. The official packages of TYPO3 13.4.12 to 13.4.33 and 14.3.0
        to 14.3.5 contain Guzzle 7.14.1 or older, which the runtime rejects
        as well. The first usable packages are 13.4.34 and 14.3.6.
    * - PHP
      - :literal:`8.2.0-8.99.99`

Compatible patch and minor updates within these ranges do not require a
new HTTP Guard release. A constraint states what Composer may install. It
is not a statement that every combination inside the range has been
tested; see :ref:`compatibility-ci`.

.. _compatibility-guzzle:

Guzzle 8.0.0 to 8.5.4
---------------------

These versions can send a request to another host or port than an application
has read from the URI of another PSR-7 library
(`GHSA-2g6w-c7gx-fxj8 <https://github.com/advisories/GHSA-2g6w-c7gx-fxj8>`_).
HTTP Guard judges the server that Guzzle contacts, so its policy is not
bypassed. A check that an application makes itself before it sends the request
can be bypassed. For this reason Composer installs Guzzle 8 only from 8.5.5 on.

Without Composer, TYPO3 supplies Guzzle, and HTTP Guard accepts it from 8.2.0
on. The official packages of TYPO3 13.4.36 to 13.4.40 and 14.3.8 to 14.3.12
contain an affected version: update to 13.4.41 or 14.3.13 or newer. This
weakness does not concern Guzzle 7. Other advisories do, so keep TYPO3 up to
date in any case.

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
        15.0.0. Development versions such as :literal:`14.3.x-dev` are
        rejected.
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

The workflow :file:`.github/workflows/ci.yml` configures the Unit test and
static analysis jobs for the PHP versions 8.2, 8.3, 8.4, 8.5 and 8.6 with
each of these fixed dependency sets, 20 combinations in all. The code style
check runs once, in the job :literal:`quality` on PHP 8.5.

.. list-table:: Fixed dependency sets in ci.yml
    :header-rows: 1

    * - TYPO3 Core
      - Guzzle
      - Promises
      - PSR-7
    * - 13.4.42
      - 7.19.1
      - 2.6.2
      - 2.13.8
    * - 13.4.42
      - 8.8.1
      - 3.2.0
      - 3.6.2
    * - 14.3.14
      - 7.19.1
      - 2.6.2
      - 2.13.8
    * - 14.3.14
      - 8.8.1
      - 3.2.0
      - 3.6.2

The workflow :file:`.github/workflows/verification.yml` configures the native
transport tests. Two rows pin TYPO3 14.3.14 with Guzzle 7.19.1 and 8.8.1 on
PHP 8.5. Four further rows resolve the newest compatible versions: TYPO3
:literal:`^13.4.12` with Guzzle :literal:`^7.15.2` on PHP 8.2 and
:literal:`^8.5.5` on PHP 8.3, and TYPO3 :literal:`^14.3` with Guzzle
:literal:`^7.15.2` on PHP 8.4 and :literal:`^8.5.5` on PHP 8.6.

A workflow configuration describes what is tested, not that a particular
run passed. The results of the pipeline are shown on the repository's
pull requests and commits. :ref:`verification-report` records dated,
source-bound test runs and their limits.

.. _compatibility-unsupported:

Not supported
=============

* TYPO3 12 and older, TYPO3 13.0 to 13.4.11, TYPO3 14.0 to 14.2 and
  development versions of the Core.
* PHP 8.1 and older.
* Guzzle 6 and older, and Guzzle majors newer than 8.
* HTTP proxies, including corporate forward proxies; see
  :ref:`security-proxy`.
* The PHP stream handler and requests with :literal:`stream => true`.
* HTTP/3. HTTP/1.0, HTTP/1.1 and HTTP/2 are accepted.
* E-mail, database, LDAP and Redis connections. FTP, FTPS, SFTP, SSH, TCP
  and TLS are supported through a connection profile only; the versions of
  libcurl and the PHP extensions they need are listed in
  :ref:`connections-operations-requirements`.
