.. _operations:

============================================
Referenz: Befehle, Ereignisse, Ursachencodes
============================================

Dieses Kapitel nennt, was HTTP Guard ausgibt, protokolliert und in Exceptions
meldet. Vorgehensweisen beschreiben :ref:`admin-guide` und
:ref:`developer-guide`.

*   :ref:`operations-cli`: die Diagnosebefehle mit ihren Optionen, ihren
    Ausgaben und den Exitcodes.
*   :ref:`operations-events`: die Felder, Entscheidungen und Adressklassen der
    Ereignisse im Log und die Fälle, die kein Ereignis hinterlassen.
*   :ref:`operations-reasons`: die Ursache und die nächste Prüfung zu jedem der
    dreizehn Codes, die eine Ablehnung haben kann.

Verbindungen über FTP, SSH und Sockets verwenden dieselben Ereignisse und Codes.
Ihre Besonderheiten, etwa ihren Diagnosebefehl und ihre Fehlerkategorien,
beschreibt :ref:`connections-operations`.

.. toctree::
    :hidden:
    :maxdepth: 1

    Cli
    DecisionEvents
    Reasons
