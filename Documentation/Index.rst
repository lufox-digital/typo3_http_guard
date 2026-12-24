.. _start:

.. _http-guard:

=====================================
HTTP Guard: SSRF protection for TYPO3
=====================================

.. image:: /Images/lufox-underline.svg
    :alt:
    :width: 200px
    :class: no-border

HTTP Guard (extension key :literal:`nr_http_guard`, Composer package
:literal:`netresearch/nr-http-guard`) is a TYPO3 extension that protects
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

Version 0.1.5 is an alpha release for evaluation. It includes the security
core, the TYPO3 adapter, the address rules and this manual in **one**
extension. A classic installation requires neither a Composer command nor
an additional HTTP Guard package. This manual describes the current state of
the repository; :ref:`security-versions` lists where the published versions
differ.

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
        requests of a TYPO3 installation.
    * - Protected paths
      - TYPO3 :php:`RequestFactory` after registration, bound PSR-18
        clients and Public Fetch. See :ref:`security-coverage` for
        everything that is **not** covered.
    * - Supported versions
      - TYPO3 :literal:`^13.4.12 || ^14.3`, PHP :literal:`^8.2`, Guzzle
        :literal:`^7.15.2 || ^8.2`, :literal:`ext-curl`. Details:
        :ref:`compatibility`.
    * - Modes
      - :literal:`enforce` (default), :literal:`observe` and
        :literal:`disabled`; see :ref:`configuration-mode`.
    * - Configuration
      - :php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']`;
        optional for public requests, required for internal endpoints.
    * - Public PHP API
      - :php:`Netresearch\HttpGuard\EndpointClientFactoryInterface`,
        :php:`Netresearch\HttpGuard\PublicFetchClientInterface` and
        :php:`Netresearch\HttpGuard\OutboundPolicyExceptionInterface`;
        for raw URLs
        :php:`Netresearch\HttpGuard\TargetNormalizer::assertRawUri()`, see
        :ref:`api-raw-uri`.
    * - Command line
      - :literal:`http-guard:doctor`, :literal:`http-guard:config-check`,
        :literal:`http-guard:policy-check` and
        :literal:`http-guard:legacy-report`; see :ref:`operations-cli`.
    * - Not supported
      - HTTP proxies, the PHP stream handler, HTTP/3 and protocols other
        than HTTP and HTTPS.
    * - License
      - GPL-2.0-or-later; the embedded security core is MIT licensed.
        See :ref:`licenses`.

.. _http-guard-how:

How it works in five steps
==========================

1.  **Register.** When TYPO3 has booted, the extension places one guard
    middleware before and one after the project's Guzzle middlewares and
    decorates :php:`RequestFactory`.
2.  **Normalize.** Every request target is parsed strictly. Only HTTP and
    HTTPS are accepted; credentials in the URL, fragments, backslashes,
    control characters and non-canonical IPv4 notations such as
    :literal:`127.1` are rejected. Other spellings of an IPv6 address and
    one trailing dot are normalized before the check.
3.  **Resolve and classify.** The hostname is resolved by the guard's own
    DNS resolver or from static policy entries. Every resulting address is
    classified with versioned address rules. One forbidden address rejects
    the whole request.
4.  **Pin and send.** An allowed request is sent with cURL and bound to
    the verified addresses. There is no fallback to another transport.
5.  **Re-check and report.** Redirect hops and new attempts pass the same
    checks again. Decisions are reported as redacted events with a stable
    reason code; see :ref:`operations-events`.

.. _http-guard-start:

Install and activate
====================

For a Composer project, install the published 0.1 series and rebuild caches:

.. code-block:: bash
    :caption: Installation in a TYPO3 project

    composer require netresearch/nr-http-guard:^0.1
    vendor/bin/typo3 cache:flush

Composer registers the extension automatically. For a classic installation,
install :literal:`nr_http_guard` from `TER
<https://extensions.typo3.org/extension/nr_http_guard>`_, then activate it in
the Extension Manager and rebuild caches. Default protection is active without
endpoint configuration. See :ref:`installation` for requirements and
diagnostics.

.. important::
    The default mode after activation is :literal:`enforce`. Requests that
    the policy denies fail with an exception. This includes existing
    integrations that call internal hosts, follow redirects to another
    origin, run behind an HTTP proxy or use unsupported request options.
    Plan the rollout with :ref:`admin-setup`.

Internal integrations need an endpoint profile and a client explicitly
bound to that profile. Adding a profile does not grant ordinary
RequestFactory calls access to internal destinations.

.. _http-guard-next:

Next steps
==========

.. card-grid::
    :columns: 1
    :columns-md: 2
    :gap: 4
    :card-height: 100

    .. card:: Installation

        Check requirements and install with Composer or from TER.

        .. card-footer:: :ref:`Install HTTP Guard <installation>`
            :button-style: btn btn-primary stretched-link

    .. card:: Configuration

        Review policy fields and configure profiles for internal endpoints.

        .. card-footer:: :ref:`Configure policies <configuration>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Developer guide

        Understand the model, build a first integration, test it and
        resolve typical errors.

        .. card-footer:: :ref:`Get started as a developer <developer-guide>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Client APIs

        Use bound PSR-18 clients and Public Fetch in your own project.

        .. card-footer:: :ref:`Explore the APIs <api>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Administrator guide

        Roll out to enforce mode, configure securely, audit the decision
        data and handle incidents.

        .. card-footer:: :ref:`Administer HTTP Guard <admin-guide>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Operations

        Run the diagnostic commands, read decision events and reason codes.

        .. card-footer:: :ref:`Operate HTTP Guard <operations>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Security

        Understand DNS, transport, redirect checks and coverage limits.

        .. card-footer:: :ref:`Read the security boundaries <security>`
            :button-style: btn btn-secondary stretched-link

    .. card:: FAQ

        Find short answers to the questions asked most often.

        .. card-footer:: :ref:`Read the frequently asked questions <faq>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Glossary

        Look up the terms used in this manual.

        .. card-footer:: :ref:`Look up a term <glossary>`
            :button-style: btn btn-secondary stretched-link

    .. card:: Development

        Set up the development environment and run the verification tools.

        .. card-footer:: :ref:`Contribute to HTTP Guard <development>`
            :button-style: btn btn-secondary stretched-link

.. _http-guard-manual:

Manual
======

.. toctree::
    :maxdepth: 2

    Installation/Index
    Configuration/Index
    DeveloperGuide/Index
    Api/Index
    AdministratorGuide/Index
    Operations/Index
    Security/Index
    Faq/Index
    Glossary/Index
    Development/Index
    Adr/Index
    Changelog

.. _http-guard-scope:

Scope
=====

The extension does not replace a network firewall. It controls the
documented TYPO3 HTTP path after registration and the clients created by its
factories. Incoming PSR-15 middleware, early bootstrap requests, third-party
SDK clients, direct cURL calls and custom socket connections require
separate integration. See :ref:`security-coverage` for the complete scope.

The optional nr-vault adaptation is a separate migration. The global
extension does not protect Vault automatically. The API chapter links the
recorded reference patch and its historical evidence under :ref:`api-vault`.
This manual is sufficient to install and operate the extension.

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
