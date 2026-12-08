.. _configuration:

=============
Configuration
=============

HTTP Guard needs no configuration to protect public requests: without
any entry it runs in :literal:`enforce` mode with the defaults from
:ref:`configuration-options`. A policy is required to permit internal
endpoints, to tighten the defaults or to select another mode.

The policy is configured exclusively in
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']`.
It is loaded as an immutable snapshot. Changes to
:literal:`HTTP.allowed_hosts` or Vault's legacy host lists do not
create an HTTP Guard endpoint permission.

Add the examples to the project configuration. TYPO3 reads
:file:`config/system/additional.php` in a Composer project with a
separate public directory and :file:`typo3conf/system/additional.php`
otherwise, for example in a classic installation. It does not read the
former :file:`typo3conf/AdditionalConfiguration.php` once
:file:`typo3conf/system/additional.php` exists. To confirm that the
policy was loaded, run :literal:`http-guard:config-check`: it prints the
mode and the number of profiles; see :ref:`operations-cli-config-check`.
HTTP Guard does not provide a backend editor for security permissions.

Each example is a complete file that starts with :literal:`<?php` and
:php:`declare(strict_types=1);`. When several examples go into one
:file:`additional.php`, keep these two lines once at the top of the file
and copy only the lines that follow them. A second opening tag or
:php:`declare` statement is a PHP error that stops every page and every
command of TYPO3, including the HTTP Guard diagnostics.

Each policy example in this manual is a complete policy: it assigns the
whole array
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard'] = [...]`.
A later assignment of the whole array replaces an earlier one without
an error, so two complete examples in one file leave only the last
policy. Start from one example and merge further keys, for example
additional :literal:`endpoints` or :literal:`resolver.staticHosts`
entries, into that one array. Lines that set a single key, such as
:php:`$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['nr_http_guard']['endpoints']['local-mock'] = [...]`,
must come after the assignment of the whole array.

.. warning::
    An invalid policy fails closed. TYPO3 then stops during boot with
    :literal:`configuration_invalid`: web requests and all commands except
    the four :literal:`http-guard:*` diagnostic commands fail until the
    policy is corrected. Run :literal:`http-guard:config-check` in the
    deployment pipeline before a release receives traffic; see
    :ref:`operations-cli-config-check`.

.. _configuration-structure:

Structure of the policy
=======================

.. list-table:: Top-level keys of EXTCONF.nr_http_guard
    :header-rows: 1
    :widths: 25 50 25

    * - Key
      - Purpose
      - Reference
    * - :literal:`schemaVersion`
      - Version of the policy schema; always :literal:`1`.
      - :ref:`configuration-mode`
    * - :literal:`mode`
      - :literal:`enforce`, :literal:`observe` or :literal:`disabled`.
      - :ref:`configuration-mode`
    * - :literal:`deniedCidrs`
      - Additional networks that are always denied (deny list).
      - :ref:`configuration-mode`
    * - :literal:`endpoints`
      - Named endpoint profiles for internal integrations.
      - :ref:`configuration-endpoints`
    * - :literal:`resolver`
      - Static host entries and DNS limits.
      - :ref:`configuration-resolver`
    * - :literal:`redirects`
      - Upper limit for redirect hops.
      - :ref:`configuration-redirect-tls`
    * - :literal:`tls`
      - Whether callers may disable TLS verification.
      - :ref:`configuration-redirect-tls`
    * - :literal:`logging`
      - Sampling, rate limit and host representation of decision events.
      - :ref:`configuration-logging`

Every key is optional. Unknown keys are rejected, so a typing error
cannot silently weaken the policy.

.. _configuration-example:

Internal endpoint example
=========================

Replace the example host and address with the approved production
integration. The profile applies only to a client that trusted service
wiring binds to :literal:`erp-orders`.

.. literalinclude:: _Policy.php
    :language: php
    :caption: Project configuration for a bound ERP client

Static resolution is optional. Without it, the controlled DNS resolver
is used. Every resolved address must match the permitted network. A
valid public candidate alongside a forbidden private candidate does
not make the response acceptable.

Further complete examples: an observation policy and a hardened
production policy are part of :ref:`admin-setup` and
:ref:`admin-configuration`. The matching service wiring for the client is
shown in :ref:`developer-first-integration`.

.. _configuration-schema:

Schema and validation
=====================

Unknown fields, incorrect types, invalid origins and invalid CIDRs
produce :literal:`configuration_invalid`. Strings such as
:literal:`"5"` or :literal:`"true"` do not substitute for integers or
booleans. :literal:`CONNECT` is forbidden as an endpoint method.
Profile IDs contain at most 64 ASCII characters: letters, digits,
dots, underscores and hyphens, starting with a letter or digit. An ID
that PHP stores as an integer array key, such as :literal:`'42'`, is
rejected as well; see :ref:`configuration-endpoints`.

The normalized policy and the SHA-256 hash of the supplied address rules
determine the revision. The normalization covers the order of the
sections, options and profiles, the letter case and default port of an
origin, the order of methods, CIDRs and static addresses, and the letter
case and trailing dot of a static host name. It does not cover the order
of the fields within a profile or the spelling of the time in
:literal:`expiresAt`: :literal:`2027-04-01T00:00:00Z` and
:literal:`2027-04-01T02:00:00+02:00` are the same instant but give
different revisions. Generate the policy of every server from the same
file. Changing the rule file produces a different revision. To use a new
revision, recreate the registry, engine and clients. This does not
automatically revoke clients in existing workers.

The revision is a 64-character hexadecimal value. It appears as
:literal:`policyRevision` in the successful output of
:literal:`doctor`, :literal:`config-check` and :literal:`policy-check`
and in every decision event, which makes it possible to verify that all
servers and workers run the same policy; see
:ref:`admin-auditing-revision`.

.. toctree::
    :maxdepth: 1

    Options
    Endpoints
