.. _admin-guide:

===================
Administrator guide
===================

This guide is written for administrators, DevOps engineers and security
officers who operate HTTP Guard in a TYPO3 installation. It leads from
the first installation to the enforce mode, explains how to configure
every security-relevant option, shows how to audit outbound connections
with the decision data and lists the pitfalls that matter in operation.
All commands of the guide were last executed on 2026-12-25 with the code of
commit :literal:`de52552`, on TYPO3 13.4.42 with Guzzle 7.19.1 and on
TYPO3 14.3.14 with Guzzle 8.8.1, with equal results.

.. list-table:: Chapters of the administrator guide
    :header-rows: 1
    :widths: 35 65

    * - Chapter
      - Question it answers
    * - :ref:`admin-setup`
      - How do I roll out HTTP Guard step by step without breaking
        existing integrations?
    * - :ref:`admin-configuration`
      - Which values should the security-relevant options have, and why?
    * - :ref:`admin-auditing`
      - Where do the decision events go, what do they contain and how do
        I analyze them?
    * - :ref:`admin-pitfalls`
      - What must I watch out for, and what does a go-live checklist
        look like?
    * - :ref:`admin-incident`
      - What do I do when denials suddenly increase?

.. _admin-guide-capabilities:

What the extension does for operations
======================================

*   It evaluates every guarded outbound HTTP request and denies requests
    to internal, special-purpose and metadata addresses.
*   It gives code a client for FTP, FTPS, SSH, TCP and TLS that connects
    only for a configured connection profile; see :ref:`connections`.
*   It writes a redacted decision event with a stable reason code to
    TYPO3's logging framework.
*   It provides five diagnostic commands that send no request and open no
    connection to a target; see :ref:`operations-cli`.
*   Its backend module shows administrators which requests violated the policy
    and which extension sent them, once recording is switched on; see
    :ref:`control-center`.
*   It fails closed: an invalid policy or an unsupported runtime denies
    requests instead of sending them unguarded.

.. _admin-guide-limits:

What the extension does not do
==============================

State these limits in an operating concept, so that nobody relies on a
function that does not exist:

*   Its policy cannot be changed in the backend. It is PHP configuration, and
    the module only shows. Only the recording of the control center is set in
    the backend; see :ref:`control-center-settings`.
*   It has no dashboard widget and no metrics endpoint. A monitoring system
    reads the decision log; see :ref:`admin-auditing`.
*   It does not support HTTP proxies. A proxy in the environment makes
    guarded requests fail.
*   It does not cover connections that bypass TYPO3's HTTP client and the
    clients of HTTP Guard, for example e-mail, databases or FTP code of
    another library; see :ref:`security-coverage`.
*   It does not replace a network firewall, egress filtering or network
    segmentation. Use it in addition to them.
*   Version 0.1.5 is an alpha release for evaluation. Neither an
    independent human security review nor an operator pilot has been
    completed; see :ref:`security-alpha`.

.. toctree::
    :maxdepth: 1

    Setup
    SecureConfiguration
    Auditing
    Pitfalls
    IncidentResponse
