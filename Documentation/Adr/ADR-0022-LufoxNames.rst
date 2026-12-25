.. _adr-0022:

===============================================
ADR-0022: Lufox names for package, key and code
===============================================

:Status: Accepted
:Date: 2026-12-24
:Relation: Replaces the names in ADR-0002 and ADR-0015. Their decisions stay.

.. _adr-0022-context:

Context
=======

Lufox Digital GmbH is the former Netresearch DTT GmbH. Release 0.1.5 names
Lufox as author, but package, extension key and PHP namespaces still have
the former name.

Composer, Packagist and the TYPO3 Extension Repository (TER) identify an
extension by its name. For them a renamed extension is another one, and every
installation has to change its configuration and code once. The effort grows
with the number of installations. HTTP Guard is an alpha release; on 24 December
2026 Packagist counted seven downloads and no package that requires it.

.. _adr-0022-decision:

Decision
========

The extension has the names of Lufox in every place where it chooses the name:

.. list-table:: Names
    :header-rows: 1
    :widths: 34 33 33

    * - Name
      - Before
      - Now
    * - Composer package
      - :literal:`netresearch/nr-http-guard`
      - :literal:`lufox/lf-http-guard`
    * - Extension key
      - :literal:`nr_http_guard`
      - :literal:`lf_http_guard`
    * - Namespace of the TYPO3 adapter
      - :php:`Netresearch\NrHttpGuard`
      - :php:`Lufox\LfHttpGuard`
    * - Namespace of the security core
      - :php:`Netresearch\HttpGuard`
      - :php:`Lufox\HttpGuard`
    * - Component in the decision log
      - :literal:`Netresearch.HttpGuard`
      - :literal:`Lufox.HttpGuard`
    * - Keys in :literal:`HTTP.handler`
      - :literal:`nr/http-guard-…`
      - :literal:`lf/http-guard-…`

*   Commands, options of the policy, reason codes and the fields of a decision
    event stay the same. They contain no company name.
*   A policy that exists only under the former key is refused with
    :literal:`configuration_invalid`. The guard does not use its default policy
    instead, because the rules of the project would then be lost, and nobody
    would notice.
*   :file:`composer.json` and :file:`ext_emconf.php` declare a conflict with
    the former package, because two guards in one installation register
    themselves for the same requests, and TYPO3 then no longer starts. Composer
    respects the entry. TYPO3 without Composer does not, so the manual gives the
    order for the exchange.
*   The package has no class aliases and does not declare that it replaces the
    former package.
*   Records keep the names of their time: ADR-0001 to ADR-0018, the dated
    evidence in this manual and below :file:`Build/Reports/`, and the changelog
    of the published releases.

:ref:`rename-lufox` describes the switch for an existing installation.

.. _adr-0022-alternatives:

Alternatives considered
=======================

*   **Keep the former names:** no effort for existing installations, but package
    and extension key would contain the name of a company that is no longer
    called so, and a later switch would affect more installations.
*   **Rename the Composer package only:** configuration, namespaces and TER
    would keep a second name for the same product.
*   **Ship class aliases for the former namespaces:** old code would continue to
    work, but every type of the security core would have two names, which need
    tests with and without Composer. No known package depends on the extension,
    so the benefit is too small.
*   **Replace the former package with** :literal:`replace`\ **:** Composer would
    accept the new package where code requires the former one, and this code
    would fail at runtime because its classes are missing.
*   **Read the former key as well:** the policy would continue to work, but
    nothing would show that it still has the old name. When the support ends,
    the policy would be lost.

.. _adr-0022-consequences:

Consequences
============

The first release with the new name is a breaking change. Neither Composer nor
TER announces it to an installation of :literal:`nr_http_guard`. The former
package therefore has to be marked as abandoned on Packagist, and its TER entry
has to name the new key.

Settings that nothing checks, such as a log writer for the former component,
lose their effect without a message. The page about the switch names them.
