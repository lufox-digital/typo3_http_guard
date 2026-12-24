.. _operations:

=========================================
Reference: commands, events, reason codes
=========================================

This chapter lists what HTTP Guard prints, logs and throws. For procedures,
see :ref:`admin-guide` and :ref:`developer-guide`.

*   :ref:`operations-cli`: the diagnostic commands with their options, their
    output and the exit codes.
*   :ref:`operations-events`: the fields, decisions and address classes of the
    events in the log, and the cases that leave no event.
*   :ref:`operations-reasons`: the cause and the next check for each of the
    thirteen codes that a denial can carry.

Connections over FTP, SSH and sockets use the same events and codes. What is
specific to them, such as their diagnostic command and their failure
categories, is described in :ref:`connections-operations`.

.. toctree::
    :hidden:
    :maxdepth: 1

    Cli
    DecisionEvents
    Reasons
