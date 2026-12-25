.. _rename-lufox:

==========================================
Switch from nr_http_guard to lf_http_guard
==========================================

HTTP Guard has a new name. The releases 0.1.0 to 0.1.5 were published as
:literal:`netresearch/nr-http-guard` with the extension key
:literal:`nr_http_guard`. Every later release is called
:literal:`lufox/lf-http-guard` and has the extension key
:literal:`lf_http_guard`.

For Composer and the TYPO3 Extension Repository (TER), the new name is another
extension. An installation of :literal:`nr_http_guard` therefore receives no
further update, security fixes included, and nothing switches on its own. This
page describes the switch. A new installation starts with :ref:`installation`.

.. _rename-lufox-names:

Old and new names
=================

.. list-table:: Names before and after the switch
    :header-rows: 1
    :widths: 28 36 36

    * - Name
      - Up to 0.1.5
      - Later releases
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

        grep -rnE 'nr[-_/]http[-_]guard|HttpGuard' composer.json config packages

3.  Store the policy under the new key, usually in
    :file:`config/system/additional.php`. Its content stays the same. Each
    version reads only its own key, so both keys can exist during the switch:

    .. code-block:: php
        :caption: config/system/additional.php during the switch

        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['lf_http_guard'] =
            $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'];

4.  Rename the log settings if the decision log has a writer of its own, and
    the component in the filters of your log analysis. A writer under
    :php:`['Netresearch']['HttpGuard']` receives **no more events**, and
    nothing reports this.

5.  Rename the namespaces in PHP code, :file:`Services.yaml` and tests that use
    the interfaces. The new package has no aliases for the old class names.

6.  Exchange the extension.

    In a Composer project, deploy the result together with steps 3 to 5:

    .. code-block:: bash
        :caption: Exchange the package in a Composer project

        composer remove --no-update netresearch/nr-http-guard
        composer require lufox/lf-http-guard:^0.1
        vendor/bin/typo3 extension:setup
        vendor/bin/typo3 cache:flush

    Composer does not install both packages. If it reports a conflict, another
    package still requires the old one;
    :literal:`composer why netresearch/nr-http-guard` names it.

    In a classic installation, use a maintenance window, because no request is
    checked between the first two steps: deactivate :literal:`nr_http_guard` in
    the Extension Manager, install and activate :literal:`lf_http_guard` from
    TER, then run :literal:`extension:setup` and :literal:`cache:flush`. TYPO3
    itself does not prevent that both extensions are active. Every page then
    ends with status 500, and neither of them can be deactivated: remove the
    entry :literal:`lf_http_guard` from :file:`typo3conf/PackageStates.php`,
    run :literal:`cache:flush` and start again with the old one.

7.  Restart PHP-FPM and all long-lived workers, then check the result:

    .. code-block:: bash
        :caption: After the switch

        vendor/bin/typo3 http-guard:config-check
        vendor/bin/typo3 http-guard:doctor

    :literal:`policyRevision` must have the value from step 1, and
    :literal:`doctor` must end with exit code 0 in :literal:`enforce` mode.
    Then :ref:`send two real requests <installation-check-request>` and look
    for the refused one in the decision log.

8.  Remove the old key from the configuration. Until then, both commands name it
    in the warning :literal:`misplacedPolicies`.

.. _rename-lufox-refusal:

TYPO3 does not start with the old key only
==========================================

If a policy exists only under :php:`['EXTCONF']['nr_http_guard']`, HTTP Guard
stops TYPO3 with :literal:`configuration_invalid`, and every page ends with
status 500. The TYPO3 log and the commands name the key to rename. The default
policy is no substitute: it has none of the profiles, :literal:`deniedCidrs` and
other rules of the project, and nobody would notice their loss.
:ref:`configuration-recovery` describes the way back.
