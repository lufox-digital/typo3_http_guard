.. _start:

.. _http-guard:

=====================================
HTTP Guard: SSRF protection for TYPO3
=====================================

.. image:: /Images/lufox-underline.svg
    :alt:
    :width: 200px
    :class: no-border

HTTP Guard (extension key :literal:`lf_http_guard`, Composer package
:literal:`lufox/lf-http-guard`) is a TYPO3 extension that protects
outbound HTTP requests against server-side request forgery (SSRF). After
installation and activation it guards TYPO3's standard HTTP client,
:php:`RequestFactory`: existing calls through the registered factory are
checked automatically, without an application rewrite or a custom policy.

When an application fetches URLs from user input, imports or external
payloads, the default :literal:`enforce` mode blocks private, loopback,
cloud metadata and special-purpose destinations before a connection starts.
DNS results and redirects are checked too. Allowed connections are bound
to verified IP addresses, which closes the DNS rebinding gap between check
and connection.

Version 0.1.5 is an alpha release for evaluation; see :ref:`security-alpha`.
This manual describes the current state of the repository;
:ref:`security-versions` lists where the published versions differ. They have
the former name :literal:`nr_http_guard`; see :ref:`rename-lufox`.

.. important::
    The default mode after activation is :literal:`enforce`. Requests that
    the policy denies fail with an exception. This includes existing
    integrations that call internal hosts, follow redirects to another
    origin, run behind an HTTP proxy or use unsupported request options.
    Plan the rollout with :ref:`admin-setup`.

.. _http-guard-start:

Install and activate
====================

For a Composer project, install the published 0.1 series and rebuild caches:

.. code-block:: bash
    :caption: Installation in a TYPO3 project

    composer require lufox/lf-http-guard:^0.1
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 cache:flush

Composer registers the extension automatically. For a classic installation of
TYPO3 from 13.4.34 or 14.3.6, install :literal:`lf_http_guard` from `TER
<https://extensions.typo3.org/extension/lf_http_guard>`_, then activate it in
the Extension Manager and rebuild caches; no additional package is needed.
Default protection is active without endpoint configuration. See
:ref:`installation` for requirements, diagnostics and a check with two real
requests.

Internal integrations need an endpoint profile and a client explicitly
bound to that profile. Adding a profile does not grant ordinary
RequestFactory calls access to internal destinations.

.. _http-guard-next:

Which page do I need?
=====================

.. list-table:: Tasks and pages
    :header-rows: 1
    :widths: 50 50

    * - I want to …
      - Page
    * - install HTTP Guard and check that it works
      - :ref:`installation`
    * - introduce it without breaking existing integrations
      - :ref:`admin-setup`
    * - find out why a request was denied
      - :ref:`operations-reasons`, :ref:`developer-troubleshooting`
    * - connect an internal system
      - :ref:`developer-first-integration`
    * - connect over FTP, FTPS, SFTP, SSH or a socket
      - :ref:`connections`
    * - know what is protected and what is not
      - :ref:`security`
    * - see which extension contacts which destination
      - :ref:`control-center`
    * - look up an option, a command or an event field
      - :ref:`configuration`, :ref:`operations`
    * - find a short answer or a term
      - :ref:`faq`, :ref:`glossary`
    * - work on HTTP Guard
      - :ref:`development`

.. _http-guard-facts:

At a glance
===========

.. list-table:: Key facts about HTTP Guard
    :header-rows: 1
    :widths: 30 70

    * - Topic
      - Fact
    * - Purpose
      - Egress control and SSRF protection for outbound HTTP and HTTPS
        requests of a TYPO3 installation; bound clients for FTP, SSH, TCP
        and TLS.
    * - Protected paths
      - TYPO3 :php:`RequestFactory` after registration, bound PSR-18
        clients, Public Fetch and the clients of connection profiles. See
        also :ref:`security-coverage`.
    * - Supported versions
      - TYPO3 :literal:`^13.4.12 || ^14.3`, PHP :literal:`^8.2`, Guzzle
        :literal:`^7.15.2 || ^8.2`, :literal:`ext-curl`; without Composer,
        TYPO3 from 13.4.34 or 14.3.6. Details: :ref:`compatibility`.
    * - Modes
      - :literal:`enforce` (default), :literal:`observe` and
        :literal:`disabled`; see :ref:`configuration-mode`.
    * - Configuration
      - :php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard']`;
        optional for public requests, required for internal endpoints and
        for connections that are not HTTP.
    * - Public PHP API
      - :php:`Lufox\HttpGuard\EndpointClientFactoryInterface`,
        :php:`Lufox\HttpGuard\PublicFetchClientInterface`,
        :php:`Lufox\HttpGuard\ConnectionClientFactoryInterface` and
        :php:`Lufox\HttpGuard\OutboundPolicyExceptionInterface`;
        for raw URLs
        :php:`Lufox\HttpGuard\TargetNormalizer::assertRawUri()`, see
        :ref:`api-raw-uri`. :ref:`api-stability` lists all public types.
    * - Command line
      - :literal:`http-guard:doctor`, :literal:`http-guard:config-check`,
        :literal:`http-guard:policy-check`,
        :literal:`http-guard:connection-check`,
        :literal:`http-guard:legacy-report` and
        :literal:`http-guard:statistics-prune`; see :ref:`operations-cli`.
    * - Backend module
      - :guilabel:`System > HTTP Guard`, for administrators. It records
        nothing until that is switched on; see :ref:`control-center`.
    * - Not supported
      - HTTP proxies, the PHP stream handler and HTTP/3.
    * - License
      - GPL-2.0-or-later; the embedded security core is MIT licensed.
        See :ref:`licenses`.

.. card-grid::
    :columns: 1

    .. card:: A Lufox extension

        .. image:: /Images/lufox-underline.svg
            :alt:
            :width: 120px
            :class: no-border

        Developed and maintained by Lufox Digital GmbH.

        .. card-footer:: `lufox.de <https://www.lufox.de/>`__
            :button-style: btn btn-secondary stretched-link

.. toctree::
    :hidden:
    :maxdepth: 2

    Installation/Index
    AdministratorGuide/Index
    DeveloperGuide/Index
    Configuration/Index
    Connections/Index
    Operations/Index
    ControlCenter/Index
    Security/Index
    Faq/Index
    Glossary/Index
    Development/Index
    Changelog
