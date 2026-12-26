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

Install the published 0.2 series from `Packagist
<https://packagist.org/packages/netresearch/nr-http-guard>`_:

.. code-block:: bash
    :caption: Installation in a TYPO3 project

    composer require netresearch/nr-http-guard:^0.2
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

Composer registers the extension automatically. :literal:`extension:setup`
creates the table of the :ref:`control-center`. After rebuilding caches,
ordinary RequestFactory calls use the protected default. Version 0.2.0
is an alpha for evaluation. Review the project's resolved dependencies
against :ref:`installation-requirements` before deployment. The extension
does not require an additional :literal:`netresearch/http-guard` package.

.. note::
    In a new project, versions up to 0.1.5 stop the command
    :literal:`typo3 setup` with
    :literal:`Outbound HTTP policy: configuration_invalid`. The stopped run has
    then already written :file:`config/system/settings.php` and created database
    tables. Repeat the setup without the extension. The setup needs an empty
    database, and :literal:`--force` overwrites the settings file:

    .. code-block:: bash
        :caption: Repeat a stopped setup

        composer remove netresearch/nr-http-guard
        vendor/bin/typo3 setup --force
        composer require netresearch/nr-http-guard:^0.2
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

1. Use TYPO3 13.4.34 or newer, or 14.3.6 or newer. The official packages of
   these releases are the first that contain a supported Guzzle version. In
   an older release from 13.4.12 or 14.3.0, HTTP Guard can be activated, but
   :literal:`http-guard:doctor` ends with exit code 3, and in
   :literal:`enforce` mode every request through :php:`RequestFactory` is
   denied with :literal:`transport_unsupported`. Do not activate it in TYPO3
   14.0 to 14.2, although the version range in :file:`ext_emconf.php` permits
   it: the activation stops with the same code, and TYPO3 starts again only
   after the entry :literal:`nr_http_guard` was removed from
   :file:`typo3conf/PackageStates.php`. The guard was
   tested with the official packages of 13.4.42 and 14.3.14, both with Guzzle
   8.6.0, Promises 3.2.0 and PSR-7 3.6.0. The packages of 13.4.36 to 13.4.40
   and 14.3.8 to 14.3.12 contain a Guzzle version with a weakness; see
   :ref:`compatibility-guzzle`.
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
    :caption: Table of the control center and diagnostics in a classic project

    php typo3/sysext/core/bin/typo3 cache:flush
    php typo3/sysext/core/bin/typo3 extension:setup
    php typo3/sysext/core/bin/typo3 http-guard:config-check
    php typo3/sysext/core/bin/typo3 http-guard:doctor

The official guides explain :ref:`classic TYPO3 installation using archives
<t3coreapi:manual-archive-installation>` and an extension's
:ref:`composer.json for classic compatibility
<t3coreapi:ext-composer-json-classic-compatible>`.

.. _installation-requirements:

Requirements
============

*   TYPO3 13.4 from 13.4.12 or TYPO3 14 from 14.3.0; without Composer, from
    13.4.34 or 14.3.6, see :ref:`installation-classic`. Versions up to 0.1.4
    need TYPO3 13.4.36 or 14.3.8.
*   PHP 8.2 or newer. The TYPO3 version in use may require more.
*   Guzzle 7 from 7.15.2 or Guzzle 8 from 8.5.5. Composer selects a matching
    version. Without Composer, the Guzzle of the TYPO3 package is accepted from
    8.2.0 on; see :ref:`compatibility-guzzle`.
*   The PHP extension :literal:`curl` with the function
    :literal:`curl_multi_exec` and libcurl 7.59.0 or newer.
*   DNS servers that the PHP processes can reach, or static host entries; see
    :ref:`configuration-resolver`.
*   No HTTP proxy for outbound requests; see the warning below.

:ref:`compatibility` lists the exact version ranges, what happens when a
requirement is not met, and the tested combinations. Compatible updates of
TYPO3, PHP or Guzzle within these ranges do not require a new HTTP Guard
release.

.. warning::
    If one of the process variables :literal:`HTTP_PROXY`,
    :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` or :literal:`NO_PROXY`
    has a value, the guard refuses every guarded request in
    :literal:`enforce` mode, regardless of the case of the name. This
    includes :literal:`NO_PROXY=*`. This version does not support proxies;
    see :ref:`admin-pitfalls-network`.

.. _installation-check:

Verify the installation
=======================

:literal:`config-check` validates the policy and reports its revision.
:literal:`doctor` checks the mode, the registration of the guard in TYPO3, the
versions of TYPO3 and Guzzle, cURL and the proxy settings. Neither command
sends HTTP to a target. Exit code 0 from :literal:`doctor` confirms the
supported protected mode. Exit code 2 identifies an explicitly unprotected
mode; exit code 3 indicates invalid configuration, a configured proxy, an
unsupported capability or an HTTP setting of TYPO3 with which every request
fails. :literal:`message` then names the cause. For an unsupported capability
there is only :literal:`reasonCode` with :literal:`transport_unsupported`;
compare the values in :literal:`versions` with :ref:`compatibility-runtime`. See
:ref:`operations-cli` for every command, argument and exit code.

A healthy default installation reports :literal:`"protected":true` and
no reason code. The following output is shortened: it leaves out some fields and
the warnings without an entry. The version numbers depend on the installation.

.. code-block:: json
    :caption: Shortened output of http-guard:doctor on a protected system

    {
        "eventVersion": 1,
        "versions": {"php": "8.3.6", "curl": "8.5.0", "guzzlehttp/guzzle": "8.8.1", "typo3/cms-core": "14.3.14"},
        "proxy": {"processVariablesPresent": [], "serverHttpProxyPresent": false, "valuesRedacted": true},
        "mode": "enforce",
        "registryValid": true,
        "warnings": {"tlsVerificationPolicyNotRequired": true},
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

A classic installation has no :file:`vendor/` directory beside the script. Save
the file outside the web root there, load the libraries of the TYPO3 source and
name the directory of the site, which contains :file:`typo3conf/`:

.. code-block:: php
    :caption: check-http-guard.php, other line for a classic installation

    $classLoader = require getenv('TYPO3_PATH_ROOT') . '/typo3_src/vendor/autoload.php';

.. code-block:: bash
    :caption: Run the script for a classic installation

    TYPO3_PATH_ROOT=/path/to/the/site php check-http-guard.php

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
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

The constraint :literal:`^0.2` from :ref:`installation-composer` permits
0.2.x releases only: with it, Composer does not install 0.3.0 or a
later version and does not report one during the update.
:literal:`composer outdated netresearch/nr-http-guard` shows whether a
later version exists. To change to another release series, read its
changelog first and then change the constraint with
:literal:`composer require`.

Up to version 0.1.5 this manual named the constraint :literal:`^0.1`. With it,
Composer never installs 0.2.0. A project that has this constraint changes it
once:

.. code-block:: bash
    :caption: Change from 0.1.x to 0.2.x

    composer require netresearch/nr-http-guard:^0.2

In a classic installation, update the extension in the Extension Manager, from
the TER or by uploading the new archive with the option :guilabel:`Overwrite`.
:ref:`installation-classic` shows how to run the commands there.

When the files of the extension change in a running installation, PHP-FPM and
the caches of TYPO3 still hold the former state. Take these steps in this order;
with Composer, :literal:`extension:setup` may also run first, as above:

1.  Reload PHP-FPM. OPcache can still hold the former PHP files. TYPO3 would
    build its new service container from them and keep it until the next flush.
2.  Flush all caches with the command :literal:`cache:flush`.
3.  If OPcache does not check the files
    (:literal:`opcache.validate_timestamps=0`), reload PHP-FPM once more. It can
    still hold the former service container.
4.  Open a page and run :literal:`http-guard:doctor`. If the page answers with
    HTTP 500, or if the command says that the service container comes from the
    files of 0.2.0 or earlier, repeat the steps.
5.  Run :literal:`extension:setup`. It adds to the table of the
    :ref:`control-center` what a new version needs.

If you replace the folder :file:`typo3conf/ext/nr_http_guard` by hand, stop the
cron job of the TYPO3 scheduler first. If you have just flushed the caches, open
a page before you remove the old folder. Run no command and do not use the
Install Tool until the new folder is complete. Otherwise TYPO3 can remove the
extension from :file:`typo3conf/PackageStates.php` for good, and the site then
runs without the guard. Step 4 shows this, because the command
:literal:`http-guard:doctor` does not exist then. The Extension Manager lists
the extension as inactive in this state.

Without Composer, TYPO3 keeps its former service container until the flush, also
after an update in the Extension Manager. After an update from 0.1.5 or 0.2.x
the site keeps running with it, but the guard then judges the HTTP client in the
container only as that version did.

The Extension Manager can update HTTP Guard together with another extension that
needs the new version. If that extension sends a request with the HTTP client in
the container during its own setup, the installation can end with the error
:literal:`Call to undefined method`. The request is not sent then and the site
keeps running, but the setup of the other extension is incomplete. Flush all
caches, then deactivate the other extension in the Extension Manager and
activate it again, together with the extensions that depend on it. The command
:literal:`extension:setup` does not repeat all steps of an activation. To avoid
the error, update HTTP Guard on its own first, flush the caches and then install
the other extension.

The way back to a version without the control center needs steps 1 to 4. Until
the flush, the website and the backend answer with HTTP 500. The command
:literal:`cache:flush` works in this state as well. Replace the whole folder
:file:`typo3conf/ext/nr_http_guard`: upload the former version in the Extension
Manager with the option :guilabel:`Overwrite`, or delete the folder and copy the
former files. If files of the newer version stay, the module of the control
center and its command stay as well. They then count no decision any more or end
with an error.

If the policy has :ref:`connection profiles <connections>`, remove the key
:literal:`connections` before you return to a version before 0.2.0, with and
without Composer. Such a version rejects the key: every page and almost every
command then ends with :literal:`configuration_invalid`, :literal:`cache:flush`
included. Before you remove the key, change or disable each service that uses
:php:`ConnectionClientFactoryInterface`, such as the example in
:ref:`connections-usage`. Without its profile a service gets no client, and a
version before 0.2.0 does not have this interface.

Without a command line or access to PHP-FPM, use the backend and the Install
Tool:

1.  In the cache menu at the top of the backend, choose
    :guilabel:`Flush all caches`. This empties OPcache, but not the service
    container. If the backend answers with HTTP 500, go on with step 2.
2.  Open the Install Tool. It also opens while the website answers with
    HTTP 500: create the file :file:`typo3conf/ENABLE_INSTALL_TOOL`, open
    :literal:`/?__typo3_install` on TYPO3 14.3 or :literal:`/typo3/install.php`
    on TYPO3 13.4 and log in with the password of the Install Tool.
3.  Choose :guilabel:`Maintenance > Flush cache` twice. The button empties
    OPcache last, so the first time TYPO3 can still build its service container
    from the former files.
4.  In place of :literal:`extension:setup`, use
    :guilabel:`Analyze Database Structure` there.
5.  Open a page and the :ref:`control-center`. The box at the top says whether
    requests are protected.

If step 3 ends with an error, OPcache still holds former PHP files, and TYPO3
cannot build the service container from them. Wait as long as
:literal:`opcache.revalidate_freq` says, 2 seconds by default, and choose
:guilabel:`Flush cache` again. With :literal:`opcache.validate_timestamps=0`,
PHP has to be reloaded then. If the Install Tool does not open, the last resort
is to delete the folder :file:`typo3temp/var/cache/`.

Rebuild the caches and restart long-running workers after each policy or
package change: a client keeps the policy with which it was created.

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

2.  Classes that inject :php:`EndpointClientFactoryInterface`,
    :php:`ConnectionClientFactoryInterface` or
    :php:`PublicFetchClientInterface`, or that use :php:`TargetNormalizer`,
    need a replacement of their own. An injected interface of the extension
    also keeps TYPO3 from building its service container. Replace
    :php:`before('nr/http-guard-terminal', ...)`: Guzzle throws an exception
    when this handler is missing. :php:`catch` blocks for
    :php:`OutboundPolicyExceptionInterface` may stay.
3.  If the :ref:`control-center` has recorded decisions, delete its counters
    with :literal:`http-guard:statistics-prune --all`. After the removal,
    :guilabel:`Analyze Database Structure` in the Maintenance module offers to
    drop the table. Also delete the scheduler tasks that run a
    :literal:`http-guard:*` command: without the extension they fail, or TYPO3
    switches them off.
4.  Deploy steps 1 and 2 together with the removal: while the extension is
    still active, a changed client for an internal address is denied with
    :literal:`address_forbidden`. In a classic installation, deactivate the
    extension in the Extension Manager; in a Composer project, run:

    .. code-block:: bash
        :caption: Remove the extension from a Composer project

        composer remove netresearch/nr-http-guard
        vendor/bin/typo3 cache:flush

.. toctree::
    :maxdepth: 1

    Compatibility
