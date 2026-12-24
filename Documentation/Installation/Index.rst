.. _installation:

============
Installation
============

Install and activate the extension to protect existing calls through
TYPO3's registered :literal:`RequestFactory` automatically. The default
:literal:`enforce` mode blocks private, loopback, cloud metadata and
special-purpose destinations, including URLs supplied by users, imports
or external payloads. No application rewrite or endpoint configuration
is required to enable this default protection.

.. important::
    Protection starts in :literal:`enforce` mode as soon as the extension
    is active. Existing integrations that call internal hosts, follow
    redirects to another origin, need an HTTP proxy or use unsupported
    request options are then denied. Install on a staging system first and
    follow :ref:`admin-setup` when an observation phase is required.

This chapter covers the installation itself. :ref:`compatibility` lists the
supported versions, :ref:`developer-guide` explains the concepts for
developers and :ref:`admin-guide` describes rollout, secure configuration
and auditing.

.. _installation-composer:

With Composer
=============

Install the published 0.1 series from `Packagist
<https://packagist.org/packages/netresearch/nr-http-guard>`_:

.. code-block:: bash
    :caption: Installation in a TYPO3 project

    composer require netresearch/nr-http-guard:^0.1
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

Composer registers the extension automatically. After rebuilding caches,
ordinary RequestFactory calls use the protected default. Version 0.1.5
is an alpha for evaluation. Review the project's resolved dependencies
against :ref:`installation-requirements` before deployment. The extension
does not require an additional :literal:`netresearch/http-guard` package.

.. note::
    In a new project, run :literal:`typo3 setup` before you install HTTP
    Guard. With versions up to 0.1.5 the command stops with
    :literal:`Outbound HTTP policy: configuration_invalid` while the
    extension is installed. The stopped run has then already written
    :file:`config/system/settings.php` and created database tables. Repeat
    the setup without the extension. It needs an empty database, and
    :literal:`--force` overwrites the settings file:

    .. code-block:: bash
        :caption: Repeat a stopped setup

        composer remove netresearch/nr-http-guard
        vendor/bin/typo3 setup --force
        composer require netresearch/nr-http-guard:^0.1
        vendor/bin/typo3 cache:flush

.. _installation-classic:

Classic installation without Composer
=====================================

Install :literal:`nr_http_guard` from the `TYPO3 Extension Repository
<https://extensions.typo3.org/extension/nr_http_guard>`_. Activate it in the
Extension Manager and rebuild caches. This enables default protection without
a custom policy.

The TER package contains extension files directly at its root. The source
archives from `GitHub releases
<https://github.com/lufox-digital/typo3_http_guard/releases>`_ contain one
:file:`nr-http-guard/` directory. Neither archive includes an additional
vendor directory. The official TYPO3 installation supplies Guzzle, PSR
components and Symfony.

1. Prepare a supported classic TYPO3 installation. The official Core
   archives tested at 13.4.36 and 14.3.8 contain Guzzle 8.2.0, Promises
   3.0.2 and PSR-7 3.1.0, within the supported ranges.
2. Install from TER or import its extension ZIP using the Extension
   Manager's upload function. For a manual installation from a GitHub
   release, extract the source archive and copy the **contents** of its
   :file:`nr-http-guard/` directory into
   :file:`typo3conf/ext/nr_http_guard/`. The extension's
   :file:`composer.json` must be directly inside that target directory.
   Activate the extension in the Extension Manager.
3. Rebuild the system and dependency injection caches. Retain the supplied
   :file:`composer.json`: TYPO3 needs its metadata even in classic mode
   and registers both embedded PHP namespaces itself.
4. Run diagnostics. Custom policy configuration is optional for public
   requests; internal integrations need explicitly bound endpoint clients.
   In classic projects, the CLI entry point is usually
   :file:`typo3/sysext/core/bin/typo3`. The actual path depends on how
   the project links the Core.

.. code-block:: bash
    :caption: Diagnostics for a classic installation

    php typo3/sysext/core/bin/typo3 cache:flush
    php typo3/sysext/core/bin/typo3 http-guard:config-check
    php typo3/sysext/core/bin/typo3 http-guard:doctor

The official guides explain :ref:`classic TYPO3 installation using archives
<t3coreapi:manual-archive-installation>` and an extension's
:ref:`composer.json for classic compatibility
<t3coreapi:ext-composer-json-classic-compatible>`.

.. _installation-requirements:

Requirements
============

Composer supports TYPO3 :literal:`^13.4.12 || ^14.3` and PHP :literal:`^8.2`.
Core 13.4.12 is the first 13.4 release whose
:literal:`RequestFactory::request()` accepts the :literal:`$context` argument
that the guarded factory requires. Versions up to 0.1.4 need TYPO3
:literal:`^13.4.36 || ^14.3.8`, and their runtime check rejects older Core
patch releases; see :ref:`compatibility-releases`. PHP must also meet the
selected Core's requirements. Compatible updates within these ranges do not
require a new HTTP Guard release. The runtime checks the actual Core parent
API and SDK capabilities and rejects incompatible APIs before a native send.

.. list-table:: Supported transport dependency ranges
    :header-rows: 1

    * - Guzzle
      - Promises
      - PSR-7
    * - :literal:`^7.15.2`
      - :literal:`^2.5.1`
      - :literal:`^2.13.0`
    * - :literal:`^8.2`
      - :literal:`^3.0.2`
      - :literal:`^3.1`

The minima provide the required transport APIs. Composer must resolve a
compatible complete graph within the supported majors. Each transfer
lease allocates at most one native handle; hidden SDK retries cannot
bypass the per-attempt policy boundary.

The fixed Core/SDK fixtures record reproducible tests at specific versions,
not the full set of installable dependencies. Current compatibility checks are
described in :ref:`verification-semantic-support`. Historical kernel coverage
spans PHP 8.2–8.5; future compatible PHP versions are permitted but are not
claimed as already tested. Classic extension metadata permits TYPO3
13.4.12–14.3.99 and PHP 8.2.0–8.99.99. The classic TYPO3 upper bound is
narrower than the Composer ranges and currently targets the 13.4/14.3 LTS
branches. The contiguous TER notation cannot express the separate Core 14
minimum: the runtime rejects Core 14.0–14.2. Core's own PHP requirements and
the same runtime checks apply.

The controlled transport requires :literal:`ext-curl`, the
:literal:`curl_multi_exec` function and, for its functionality, at least
libcurl 7.59.0. This minimum version is not a security assessment.
Install operating system and PHP security updates according to the
respective vendor's guidance. The process needs access to its controlled
DNS servers or explicitly configured static host entries.

.. warning::
    If one of the process variables :literal:`HTTP_PROXY`,
    :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` or :literal:`NO_PROXY`
    has a value, the guard refuses every guarded request in
    :literal:`enforce` mode, regardless of the case of the name. This
    includes :literal:`NO_PROXY=*`. A corporate proxy requires a separate
    adapter that was tested for it; this version does not support proxy
    operation.

.. _installation-check:

Verify the installation
=======================

:literal:`config-check` validates the schema and reports the policy
revision. :literal:`doctor` checks the mode, registry, Core and SDK
versions, cURL capabilities and proxy settings. Neither command sends
HTTP to a target. Exit code 0 from :literal:`doctor` confirms the
supported protected mode. Exit code 2 identifies an explicitly
unprotected mode; exit code 3 indicates invalid configuration, a
configured proxy or an unsupported capability. See :ref:`operations-cli`
for every command, argument and exit code.

A healthy default installation reports :literal:`"protected":true` and
no reason code. The following output is shortened; the version numbers
depend on the installation:

.. code-block:: json
    :caption: Shortened output of http-guard:doctor on a protected system

    {
        "eventVersion": 1,
        "versions": {"php": "8.3.6", "curl": "8.5.0", "guzzlehttp/guzzle": "8.6.2", "typo3/cms-core": "14.3.12"},
        "proxy": {"processVariablesPresent": [], "serverHttpProxyPresent": false, "valuesRedacted": true},
        "mode": "enforce",
        "registryValid": true,
        "warnings": {"overdueEndpointReviews": [], "tlsVerificationPolicyNotRequired": true},
        "protected": true,
        "reasonCode": null
    }

The warning :literal:`tlsVerificationPolicyNotRequired` is expected with
the default policy. When :literal:`tls.requireVerification` is set to
:literal:`true`, the key stays in the output and its value becomes
:literal:`false`; see :ref:`configuration-redirect-tls` and
:ref:`admin-configuration`.

.. _installation-check-request:

Send two real requests
----------------------

The commands above send no request. To see the protection at work, send two
requests through TYPO3's :php:`RequestFactory`. In a Composer project, save
this file as :file:`check-http-guard.php` next to :file:`composer.json`, run
:literal:`php check-http-guard.php` and delete the file afterwards:

.. code-block:: php
    :caption: check-http-guard.php

    <?php

    declare(strict_types=1);

    use TYPO3\CMS\Core\Core\Bootstrap;
    use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
    use TYPO3\CMS\Core\Http\RequestFactory;
    use TYPO3\CMS\Core\Utility\GeneralUtility;

    $classLoader = require __DIR__ . '/vendor/autoload.php';
    SystemEnvironmentBuilder::run(0, SystemEnvironmentBuilder::REQUESTTYPE_CLI);
    Bootstrap::init($classLoader);

    $requestFactory = GeneralUtility::makeInstance(RequestFactory::class);
    foreach (['https://www.example.org/', 'http://169.254.169.254/latest/meta-data/'] as $url) {
        try {
            $status = $requestFactory->request($url, 'GET', ['timeout' => 10])->getStatusCode();
            echo $url, ' -> HTTP ', $status, PHP_EOL;
        } catch (Throwable $exception) {
            echo $url, ' -> ', $exception->getMessage(), PHP_EOL;
        }
    }

.. code-block:: text
    :caption: Output of a protected installation

    https://www.example.org/ -> HTTP 200
    http://169.254.169.254/latest/meta-data/ -> Outbound HTTP policy: address_forbidden

Without the extension the second request is sent. The script checks the
command line; for the web server and the code of the project see
:ref:`developer-testing-staging`. It says nothing about clients that do not
use TYPO3's HTTP path; see :ref:`security-coverage`.

.. _installation-update:

Updating the extension
======================

Update the project dependency lock within the supported ranges. A compatible
dependency patch or minor does not require updating the extension. Review
extension and address-rule updates separately when those components change.

Update the extension in a Composer project with:

.. code-block:: bash
    :caption: Update within the installed release series

    composer update netresearch/nr-http-guard
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

The constraint :literal:`^0.1` from :ref:`installation-composer` permits
0.1.x releases only: with it, Composer does not install 0.2.0 or a
later version and does not report one during the update.
:literal:`composer outdated netresearch/nr-http-guard` shows whether a
later version exists. To change to another release series, read its
changelog first and then change the constraint with
:literal:`composer require`.

In a classic installation, update the extension in the Extension Manager,
from the TER or by uploading the new archive with the option
:guilabel:`Overwrite`. Then rebuild the caches and run the diagnostics as
shown in :ref:`installation-classic`.

Rebuild caches and restart long-lived workers after each policy or
package change. Existing clients retain their immutable configuration
snapshot until they are replaced.

:ref:`admin-pitfalls-update-checklist` lists the steps of an update,
:ref:`operations-rollback` describes the way back.

.. _installation-removal:

Removing the extension
======================

Without the extension, TYPO3's HTTP client sends every request without these
checks. Prepare the code of the project first:

1.  In :file:`Configuration/Services.yaml`, replace the factory of every bound
    client by TYPO3's own and delete its :literal:`arguments` line. Otherwise
    TYPO3 cannot build its service container and stops:

    .. code-block:: yaml
        :caption: The bound client of the developer guide after the change

        vendor.site_package.erp_client:
          class: Psr\Http\Client\ClientInterface
          lazy: Psr\Http\Client\ClientInterface
          factory: ['@TYPO3\CMS\Core\Http\Client\GuzzleClientFactory', 'getClient']

2.  Classes that use :php:`PublicFetchClientInterface` or
    :php:`TargetNormalizer` need a replacement of their own. :php:`catch`
    blocks for :php:`OutboundPolicyExceptionInterface` may stay.
3.  Deploy step 1 together with the removal: while the extension is still
    active, the changed client is denied with :literal:`address_forbidden`.
    In a classic installation, deactivate the extension in the Extension
    Manager; in a Composer project, run:

    .. code-block:: bash
        :caption: Remove the extension from a Composer project

        composer remove netresearch/nr-http-guard
        vendor/bin/typo3 cache:flush

.. toctree::
    :maxdepth: 1

    Compatibility
