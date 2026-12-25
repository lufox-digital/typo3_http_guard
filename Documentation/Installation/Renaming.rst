.. _rename-lufox:

==========================================
Switch from nr_http_guard to lf_http_guard
==========================================

HTTP Guard has a new name. The 0.1 releases are called
:literal:`netresearch/nr-http-guard` and have the extension key
:literal:`nr_http_guard`. From version 0.2.0 on, the package is called
:literal:`lufox/lf-http-guard` and has the extension key
:literal:`lf_http_guard`.

For Composer and the TYPO3 Extension Repository (TER), the new name is another
extension. An installation of :literal:`nr_http_guard` therefore receives no
version from 0.2.0 on, security fixes included, until the project switches.
This page describes the switch. A new installation starts with
:ref:`installation`.

.. _rename-lufox-names:

Old and new names
=================

.. list-table:: Names before and after the switch
    :header-rows: 1
    :widths: 28 36 36

    * - Name
      - 0.1 releases
      - From 0.2.0 on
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

2.  Search the project for the old names. A classic installation has its
    settings and extensions below :file:`typo3conf/`:

    .. code-block:: bash
        :caption: Code and settings of the project that use an old name

        grep -rnE 'nr[-_/]http[-_]guard|Netresearch[^A-Za-z]+(Nr)?HttpGuard' \
            composer.json config packages
        grep -rn "'Netresearch'" config

3.  Store the policy under the new key, usually in
    :file:`config/system/additional.php`. Its content stays the same. Each
    version reads its own key, so both keys can exist during the switch:

    .. code-block:: php
        :caption: Below the policy in config/system/additional.php

        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] =
            $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'];

    If other files add a part to the policy, for example the
    :file:`ext_localconf.php` of an extension, store this part under both keys
    there. The new version does not start while the old key holds an option that
    the new one lacks; see :ref:`rename-lufox-refusal`.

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
    matches, or a replaced service has no effect. Also change a requirement for
    the old package in :file:`composer.json` and :file:`ext_emconf.php` of your
    extensions. Otherwise Composer reports a conflict, and the Extension Manager
    activates the old version again. In a classic installation, make these
    changes during step 6.

6.  Exchange the extension.

    In a Composer project, deploy the result together with steps 3 to 5:

    .. code-block:: bash
        :caption: Exchange the package in a Composer project

        composer remove --no-update netresearch/nr-http-guard
        composer require lufox/lf-http-guard:^0.2
        vendor/bin/typo3 extension:setup
        vendor/bin/typo3 cache:flush

    Composer does not install both packages. If it reports a conflict, another
    package still requires the old one, and
    :literal:`composer why netresearch/nr-http-guard` names it. Update that
    package in the same :literal:`composer require` command.

    In a classic installation, use a maintenance window, because no request is
    checked while neither version is active. Keep to this order in the Extension
    Manager:

    1.  Deactivate your own extensions that use the interfaces. TYPO3 cannot
        build its service container with them while HTTP Guard is missing.
    2.  Deactivate :literal:`nr_http_guard`.
    3.  Install :literal:`lf_http_guard` from TER and activate it.
    4.  Change your extensions as described in step 5 and activate them again.
    5.  Run :literal:`extension:setup` and :literal:`cache:flush`.

    In another order, every page can end with status 500, and the Extension
    Manager no longer opens: when one of your extensions misses HTTP Guard, or
    when both versions are active, which TYPO3 does not prevent. Then remove the
    entry of your extension or the entry :literal:`lf_http_guard` from
    :file:`typo3conf/PackageStates.php`, run :literal:`cache:flush` and continue
    in the right order.

7.  Restart PHP-FPM and all long-lived workers, then check the result:

    .. code-block:: bash
        :caption: After the switch

        vendor/bin/typo3 http-guard:config-check
        vendor/bin/typo3 http-guard:doctor

    :literal:`policyRevision` must have the value from step 1, and
    :literal:`doctor` must end with exit code 0 in :literal:`enforce` mode.
    Then :ref:`send two real requests <installation-check-request>` and look
    for the refused one in the decision log. Repeat the search from step 2:
    only the settings of steps 3 and 4 may still have an old name.

8.  Rename :literal:`nr_http_guard` to :literal:`lf_http_guard` in the policy
    itself, and delete the line from step 3, which only copies it. Remove the
    parts under the old key from other files and the old settings from step 4.
    Run :literal:`cache:flush`, because TYPO3 caches the
    :file:`ext_localconf.php` files, and then :literal:`http-guard:config-check`
    again:

    *   :literal:`policySource` must be :literal:`EXTCONF.lf_http_guard`.
    *   :literal:`policyRevision` must still have the value from step 1.
    *   :literal:`misplacedPolicies`, which named the old key until now, must be
        empty.

    In a classic installation, also remove the inactive extension
    :literal:`nr_http_guard` in the Extension Manager.

.. _rename-lufox-refusal:

The old key stops TYPO3
=======================

HTTP Guard stops TYPO3 with :literal:`configuration_invalid`, and every page
ends with status 500, in these two cases:

*   The old key holds an option that the new key lacks or sets differently.
*   The new key has no value, for example because the line from step 3 is still
    there and the old key is not.

The TYPO3 log and the commands name the cause. HTTP Guard does not start with
the rest of the policy or with the default policy: profiles,
:literal:`deniedCidrs` or other rules of the project would be missing, and
nobody would notice. Move all options to the new key as in step 3 or step 8. A
change of :file:`config/system/additional.php` takes effect at once, a change of
an :file:`ext_localconf.php` after :literal:`cache:flush`.
