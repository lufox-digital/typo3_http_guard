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

.. _installation-composer:

With Composer
=============

Install the published 0.2 series from
`Packagist <https://packagist.org/packages/netresearch/nr-http-guard>`_:

.. code-block:: bash
    :caption: Installation in a TYPO3 project

    composer require netresearch/nr-http-guard:^0.2
    vendor/bin/typo3 extension:setup
    vendor/bin/typo3 cache:flush
    vendor/bin/typo3 http-guard:config-check
    vendor/bin/typo3 http-guard:doctor

:literal:`extension:setup` creates the table of the :ref:`control-center`. Run
it after every update as well. Composer registers the extension automatically.
After rebuilding caches,
ordinary RequestFactory calls use the protected default. Version 0.2.0
is an alpha for evaluation. Review the project's resolved dependencies
against :ref:`installation-requirements` before deployment. The extension
does not require an additional :literal:`netresearch/http-guard` package.

.. _installation-classic:

Classic installation without Composer
=====================================

Install :literal:`nr_http_guard` from the
`TYPO3 Extension Repository
<https://extensions.typo3.org/extension/nr_http_guard>`_.
Activate it in the Extension Manager and rebuild caches. This enables
default protection without a custom policy.

The TER package contains extension files directly at its root.
The source archives from
`GitHub releases <https://github.com/lufox-digital/typo3_http_guard/releases>`_
contain one :file:`nr-http-guard/` directory. Neither archive includes an
additional vendor directory. The official TYPO3 installation supplies
Guzzle, PSR components and Symfony.

1. Prepare a supported classic TYPO3 installation. The official Core
   archives tested at 13.4.36 and 14.3.8 contain Guzzle 8.2.0, Promises
   3.0.2 and PSR-7 3.1.0. The runtime accepts these versions; the Composer
   range for Guzzle starts later, see :ref:`installation-requirements`.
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

The official guides explain
`classic TYPO3 installation using archives
<https://docs.typo3.org/m/typo3/reference-coreapi/14.3/en-us/Administration/Installation/ClassicMode/TarballZip.html>`_
and an extension's
`composer.json for classic compatibility
<https://docs.typo3.org/permalink/t3coreapi:ext-composer-json-classic-compatible>`_.

.. _installation-requirements:

Requirements
============

Composer supports TYPO3 :literal:`^13.4.12 || ^14.3` and PHP
:literal:`^8.2`. Core 13.4.12 is the first 13.4 release whose
:literal:`RequestFactory::request()` accepts the :literal:`$context` argument that
the guarded factory requires. PHP must also meet the selected Core's
requirements.
Compatible updates within these ranges do not require a new HTTP Guard
release. The runtime checks the actual Core parent API and SDK capabilities
and rejects incompatible APIs before a native send.

.. list-table:: Supported transport dependency ranges
    :header-rows: 1

    * - Guzzle
      - Promises
      - PSR-7
    * - :literal:`^7.15.2`
      - :literal:`^2.5.1`
      - :literal:`^2.13.0`
    * - :literal:`^8.5.5`
      - :literal:`^3.0.2`
      - :literal:`^3.1`

Guzzle 8.0.0 to 8.5.4 can send to another host than an application has read
from the URI of another PSR-7 library
(`GHSA-2g6w-c7gx-fxj8 <https://github.com/advisories/GHSA-2g6w-c7gx-fxj8>`_),
so Composer installs 8.5.5 or later. The guard judges the server that Guzzle
contacts, but it does not repeat a check of the application. Without Composer,
TYPO3 supplies Guzzle, and the runtime accepts it from 8.2.0 on.

The other minima provide the required transport APIs. Composer must resolve a
compatible complete graph within the supported majors. Each transfer
lease allocates at most one native handle; hidden SDK retries cannot
bypass the per-attempt policy boundary.

The fixed Core/SDK fixtures record reproducible tests at specific versions,
not the full set of installable dependencies. Current compatibility checks
are described in :ref:`verification-semantic-support`. Historical kernel
coverage spans PHP 8.2–8.5; future compatible PHP versions are permitted
but are not claimed as already tested. Classic extension metadata permits
TYPO3 13.4.12–14.3.99 and PHP 8.2.0–8.99.99. The classic TYPO3 upper bound
is narrower than the Composer ranges and currently targets the 13.4/14.3
LTS branches. The contiguous TER notation cannot express the separate
Core 14 minimum: the runtime rejects Core 14.0–14.2. Core's own PHP requirements and the same runtime checks apply.

The controlled transport requires :literal:`ext-curl`, the
:literal:`curl_multi_exec` function and, for its functionality, at least
libcurl 7.59.0. This minimum version is not a security assessment.
Install operating system and PHP security updates according to the
respective vendor's guidance. The process needs access to its controlled
DNS servers or explicitly configured static host entries.

.. warning::
    HTTP, HTTPS, ALL and NO_PROXY process variables are conservatively
    rejected regardless of case. This includes :literal:`NO_PROXY=*`.
    A corporate proxy requires a separately qualified adapter; this
    version does not support proxy operation.

.. _installation-check:

Verify the installation
=======================

:literal:`config-check` validates the schema and reports the policy
revision. :literal:`doctor` checks the mode, registry, service container, Core
and SDK versions, cURL capabilities and proxy variables. Neither command sends
HTTP to a target. Exit code 0 from :literal:`doctor` confirms the
supported protected mode. Exit code 2 identifies an explicitly
unprotected mode; exit code 3 indicates invalid configuration or an
unsupported capability. See :ref:`operations-diagnostics` for details.

After activation, test a controlled public target followed by a forbidden
internal target. The latter must leave the target's TCP and HTTP counters
unchanged. Project tests must call the actual RequestFactory or bound
client in use. Successful diagnostics do not qualify an arbitrary SDK path.

.. _installation-update:

Updates and removal
===================

The constraint decides which versions of the extension Composer installs. With
:literal:`^0.1`, which the manual named up to version 0.1.5,
:literal:`composer update` stays on that version and does not name a later one;
:literal:`composer outdated netresearch/nr-http-guard` does. Read the
:ref:`changelog` first and then change the constraint:

.. code-block:: bash
    :caption: Change from 0.1.x to 0.2.x

    composer require netresearch/nr-http-guard:^0.2

Update the other packages in the project dependency lock within the supported
ranges. A compatible dependency patch or minor does not require updating the
extension. Review extension and address-rule updates separately when those
components change.
Rebuild caches and restart long-lived workers after each policy or
package change. Existing clients retain their immutable configuration
snapshot until they are replaced.

When the files of the extension change in a running installation, take these
steps in this order:

1.  Reload PHP-FPM. OPcache can still hold the former PHP files. TYPO3 would
    build its new service container from them and keep it until the next flush.
2.  Flush all caches with the command :literal:`cache:flush`.
3.  If OPcache does not check the files
    (:literal:`opcache.validate_timestamps=0`), reload PHP-FPM once more. It can
    still hold the former service container.
4.  Open a page and run :literal:`http-guard:doctor`. If the page answers with
    HTTP 500, or if the command reports :literal:`protected: false` and
    :literal:`configuration_invalid` because the service container still comes
    from the files of 0.2.0 or earlier, repeat the steps.
5.  Run :literal:`extension:setup`. It creates the table of the
    :ref:`control-center`.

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

Before removing the extension, adjust bound clients and service aliases
in the project. Deactivation removes the additional protection from the
TYPO3 HTTP path. Deployment and rollback steps are described in
:ref:`operations-rollout` and :ref:`operations-rollback`.
