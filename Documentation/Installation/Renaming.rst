.. _rename-lufox:

==========================================
Switch from nr_http_guard to lf_http_guard
==========================================

HTTP Guard has a new name. The 0.1 and 0.2 releases are called
:literal:`netresearch/nr-http-guard` and have the extension key
:literal:`nr_http_guard`. From version 0.3.0 on, the package is called
:literal:`lufox/lf-http-guard` and has the extension key
:literal:`lf_http_guard`.

For Composer and the TYPO3 Extension Repository (TER), the new name is another
extension. An installation of :literal:`nr_http_guard` therefore receives no
version from 0.3.0 on, security fixes included, until the project switches.
This page describes the switch. A new installation starts with
:ref:`installation`.

.. _rename-lufox-names:

Old and new names
=================

.. list-table:: Names before and after the switch
    :header-rows: 1
    :widths: 28 36 36

    * - Name
      - 0.1 and 0.2 releases
      - From 0.3.0 on
    * - Composer package
      - :literal:`netresearch/nr-http-guard`
      - :literal:`lufox/lf-http-guard`
    * - Extension key
      - :literal:`nr_http_guard`
      - :literal:`lf_http_guard`
    * - Policy, below :php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']`
      - :php:`['nr_http_guard']`
      - :php:`['lf_http_guard']`
    * - Log settings, below :php:`$GLOBALS['TYPO3_CONF_VARS']['LOG']`
      - :php:`['Netresearch']['HttpGuard']`
      - :php:`['Lufox']['HttpGuard']`
    * - Host list for the clients of HTTP Guard, below
        :php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['allowed_hosts']`
      - :php:`['nr_http_guard']`
      - :php:`['lf_http_guard']`
    * - Component in the decision log
      - :literal:`Netresearch.HttpGuard`
      - :literal:`Lufox.HttpGuard`
    * - Namespace of the public PHP interfaces
      - :php:`Netresearch\HttpGuard`
      - :php:`Lufox\HttpGuard`
    * - Namespace of the TYPO3 adapter
      - :php:`Netresearch\NrHttpGuard`
      - :php:`Lufox\LfHttpGuard`
    * - Keys in :literal:`HTTP.handler`
      - :literal:`nr/http-guard-boundary`, :literal:`nr/http-guard-terminal`
      - :literal:`lf/http-guard-boundary`, :literal:`lf/http-guard-terminal`
    * - Identifier of the event listener
      - :literal:`nr-http-guard/register`
      - :literal:`lf-http-guard/register`

The options of the policy, the reason codes, the fields of a decision event and
the :literal:`http-guard:*` commands keep their names. The same policy has the
same policy revision under both names.

.. _rename-lufox-steps:

Switch an installation
======================

The first release with the new name also behaves differently in some points.
Read :ref:`security-versions` and the :ref:`changelog` first, and switch a
staging system before the live system. In a classic installation the entry point
of the commands is usually :file:`typo3/sysext/core/bin/typo3`.

1.  Note the :literal:`policyRevision` that the old version reports:

    .. code-block:: bash
        :caption: Before the switch

        vendor/bin/typo3 http-guard:config-check

2.  Search the project for the old names:

    .. code-block:: bash
        :caption: Code and settings of a Composer project that use an old name

        grep -rnE 'nr[-_/]http[-_]guard|Netresearch[^A-Za-z]+(Nr)?HttpGuard' \
            composer.json config packages
        grep -rnE "['\"]Netresearch['\"]" config packages

    A classic installation has its settings and extensions below
    :file:`typo3conf/`. Leave out HTTP Guard itself, which contains old names in
    both versions:

    .. code-block:: bash
        :caption: The same search in a classic installation

        grep -rnE 'nr[-_/]http[-_]guard|Netresearch[^A-Za-z]+(Nr)?HttpGuard' \
            --exclude-dir=nr_http_guard --exclude-dir=lf_http_guard \
            typo3conf/system typo3conf/ext
        grep -rnE "['\"]Netresearch['\"]" \
            --exclude-dir=nr_http_guard --exclude-dir=lf_http_guard \
            typo3conf/system typo3conf/ext

3.  Store the policy under the new key, usually in
    :file:`config/system/additional.php`. Its content stays the same. Each
    version reads its own key, so both keys can exist during the switch:

    .. code-block:: php
        :caption: Below the policy in config/system/additional.php

        if (isset($GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'])) {
            $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] =
                $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'];
        }

    These lines have no effect in a project without a policy of its own. Until
    step 8, change a policy only above them, under the old key.

    If other files add or change a part of the policy, for example the
    :file:`ext_localconf.php` of an extension, store this part under both keys
    there. The new version does not start while the old key holds an option that
    the new one lacks or sets differently; see :ref:`rename-lufox-refusal`.

4.  Store these settings under the new name as well. The new version ignores the
    old ones, and **nothing reports this**:

    *   Log settings, if the decision log has a writer of its own. A writer
        under :php:`['LOG']['Netresearch']['HttpGuard']`, or under
        :php:`['LOG']['Netresearch']` for all extensions of the vendor, receives
        no more events.
    *   A host list under :php:`['HTTP']['allowed_hosts']['nr_http_guard']`. It
        no longer restricts the clients of HTTP Guard.
    *   The component in the filters of your log analysis.

5.  Rename the namespaces in PHP code, :file:`Services.yaml` and tests that use
    the interfaces. The new package has no aliases for the old class names, and
    a forgotten name often causes no error: a :php:`catch` block no longer
    matches, or a replaced service has no effect.

    Also change the keys from :literal:`HTTP.handler` and the identifier of the
    event listener where your code names them, for example in
    :php:`before('nr/http-guard-terminal', ...)` or in :php:`after` of a
    listener of your own. With the old key every request of this client fails,
    and a listener that sends a request before the registration can stop every
    page.

    Change a requirement for the old package in :file:`composer.json` and
    :file:`ext_emconf.php` of your extensions too. Otherwise Composer reports a
    conflict, and the Extension Manager activates the old version again. In a
    classic installation, make these changes during step 6.

6.  Exchange the extension.

    In a Composer project, deploy the result together with steps 3 to 5:

    .. code-block:: bash
        :caption: Exchange the package in a Composer project

        composer remove --no-update netresearch/nr-http-guard
        composer require lufox/lf-http-guard:^0.3
        vendor/bin/typo3 extension:setup
        vendor/bin/typo3 cache:flush

    Composer does not install both packages. If it reports a conflict, another
    package still requires the old one, and
    :literal:`composer why netresearch/nr-http-guard` names it. Update that
    package in the same :literal:`composer require` command.

    In a classic installation, use a maintenance window, because no request is
    checked while neither version is active. Keep to this order:

    1.  Stop the cron job of the TYPO3 scheduler. TYPO3 can switch off a due
        task whose command or class is missing, and nothing reports this after
        the switch.
    2.  In the Extension Manager, deactivate your own extensions that use the
        interfaces. TYPO3 cannot build its service container with them while
        HTTP Guard is missing.
    3.  Deactivate :literal:`nr_http_guard`.
    4.  Install :literal:`lf_http_guard` from TER and activate it.
    5.  Change your extensions as described in step 5, reload PHP-FPM and
        activate them again. Without the reload, OPcache can still hold the
        former :file:`ext_emconf.php` of your extension, and TYPO3 then
        activates :literal:`nr_http_guard` again.
    6.  Run :literal:`extension:setup` and :literal:`cache:flush`.
    7.  Start the cron job again. If it ran in the meantime, look in the
        :guilabel:`Scheduler` module for tasks that are switched off.

    Without a command line or access to PHP-FPM, use the backend and the Install
    Tool, also on the way back. In place of each reload or restart of PHP-FPM,
    choose :guilabel:`Flush all caches` in the cache menu at the top of the
    backend, which empties OPcache. In place of the two commands, use
    :guilabel:`Analyze Database Structure` and :guilabel:`Flush cache` in the
    Install Tool; :ref:`installation-update` shows how to open it. The
    :ref:`control-center` then says at the top whether requests are protected.

    If the live system gets its files from a staging system on which the switch
    is done, copy the files in place of these steps:
    :file:`typo3conf/ext`, :file:`typo3conf/autoload`, the settings of steps 3
    and 4 and, **last of all**, :file:`typo3conf/PackageStates.php`. Then reload
    PHP-FPM and run both commands. If TYPO3 starts while
    :file:`PackageStates.php` names an extension whose folder is missing, also
    for a command or a cron job, it removes the extension from the file for
    good, and the site then runs without it. Without :file:`PackageStates.php`,
    the site can run without any guard after :literal:`cache:flush`. Without
    :file:`typo3conf/autoload`, every page ends with status 500 until the
    command :literal:`dumpautoload` has run.

    :file:`PackageStates.php` also holds the list of active extensions. If other
    extensions are active on the live system than on the staging system, keep
    the file of the live system and the folders of these extensions. When all
    other files are in place, replace only the entry :literal:`nr_http_guard` by
    :literal:`lf_http_guard` in this file, both the key and the path. Then run
    :literal:`dumpautoload`, reload PHP-FPM and run the two commands.

    In another order, every page can end with status 500, and the Extension
    Manager no longer opens: when one of your extensions misses HTTP Guard, or
    when both versions are active, which TYPO3 does not prevent. Then remove the
    entries of your extensions from :file:`typo3conf/PackageStates.php`, and
    also the entry :literal:`lf_http_guard` if both versions stand there. Reload
    PHP-FPM, run :literal:`cache:flush` and continue in the right order.

7.  Restart PHP-FPM and all long-lived workers, then open a page and check the
    result. If the page ends with status 500, run :literal:`cache:flush` and
    restart PHP-FPM once more:

    .. code-block:: bash
        :caption: After the switch

        vendor/bin/typo3 http-guard:config-check
        vendor/bin/typo3 http-guard:doctor

    :literal:`policyRevision` must have the value from step 1. With another
    value, a file still changes the policy only under the old key, for example
    by removing a profile. :literal:`doctor` must end with exit code 0 in
    :literal:`enforce` mode. Then
    :ref:`send two real requests <installation-check-request>` and look for the
    refused one in the decision log. Repeat the search from step 2: only the
    settings of steps 3 and 4 may still have an old name.

8.  Rename :literal:`nr_http_guard` to :literal:`lf_http_guard` in the policy
    itself, and delete the lines from step 3, which only copy it. Remove the
    parts under the old key from other files and the old settings from step 4.
    Run :literal:`cache:flush`, because TYPO3 caches the
    :file:`ext_localconf.php` files, and then :literal:`http-guard:config-check`
    again:

    *   :literal:`policySource` must be :literal:`EXTCONF.lf_http_guard`, or
        :literal:`default` in a project without a policy of its own.
    *   :literal:`policyRevision` must still have the value from step 1.
    *   :literal:`misplacedPolicies`, which named the old key until now, must be
        empty.

    In a classic installation, also remove the inactive extension
    :literal:`nr_http_guard` in the Extension Manager.

To return to the old version, restore the extension, your code and the
dependency lock together, as :ref:`operations-rollback` describes. Until step 8
the old settings are still there, and the old version reads them. In a classic
installation, stop the cron job of the scheduler and go through step 6 backwards
in the Extension Manager: deactivate your own extensions, deactivate
:literal:`lf_http_guard`, activate :literal:`nr_http_guard`, restore your code,
reload PHP-FPM, activate your extensions again, run :literal:`cache:flush` and
start the cron job again.

If you copy the files back instead, take them from a backup of the live system,
because other extensions can be active on another system. Also copy
:file:`typo3conf/autoload` and, last of all,
:file:`typo3conf/PackageStates.php`, as in step 6. Then reload PHP-FPM and run
:literal:`cache:flush`. If one of the two is missing, every page ends with
status 500. After :literal:`cache:flush`, a site without the former
:file:`PackageStates.php` can then run without any guard. If only
:file:`typo3conf/autoload` is missing, run the command :literal:`dumpautoload`.

At the end, restart PHP-FPM and all workers.
:literal:`http-guard:config-check` must show the :literal:`policyRevision` from
step 1.

.. _rename-lufox-refusal:

The old key stops TYPO3
=======================

HTTP Guard stops TYPO3 with :literal:`configuration_invalid`, and every page
ends with status 500, in these two cases:

*   The old key holds an option that the new key lacks or sets differently. The
    order of a list does not count, and neither does an option that repeats its
    default.
*   The new key has no value, for example because a line copies the old key
    although it no longer exists.

What only the new key holds, for example a further profile, does not stop TYPO3.
Only :literal:`policyRevision` shows it, which step 7 compares.

In two rare cases TYPO3 also starts although a rule of the project is missing,
and only :literal:`policyRevision` shows it:

*   The policy was moved to the new key instead of being copied, and another
    file still shortens a list of a profile only under the old key.
*   The new key has no value, and an extension adds its own part under it.

The message stands in the TYPO3 log, and the commands show it. It names the
first three options with their path, for example
:literal:`endpoints.acme-feed`; :literal:`http-guard:config-check` lists all of
them. HTTP Guard does not start with the rest of the policy or with the default
policy: profiles, :literal:`deniedCidrs` or other rules of the project would be
missing, and nobody would notice.

Store the named options under the new key as well, in the file that sets them:
:file:`config/system/additional.php` or the :file:`ext_localconf.php` of an
extension. If the policy under the new key is already complete, remove the old
key instead. A change of :file:`config/system/additional.php` takes effect at
once, a change of an :file:`ext_localconf.php` after :literal:`cache:flush`. If
TYPO3 has to start again before the cause is found, use the
:ref:`emergency policy <configuration-recovery>`.
