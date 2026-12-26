.. _control-center:

==============
Control center
==============

The backend module :guilabel:`HTTP Guard` shows what the guard decided about
outbound connections: which requests violated the policy, which extension
sent them, where they went and what to do about it. The module counts HTTP
requests and the connections of a :ref:`connection profile <connections>`
(FTP, SSH, TCP, TLS), and calls both a request.

Administrators find it in the module menu under
:guilabel:`System > HTTP Guard`. Editors do not see it. The module only shows:
it changes neither the policy nor a request.

.. figure:: /Images/ControlCenter/Overview.png
    :alt: Overview of an example site in observe mode with a notice that violations were sent anyway, the table Check this first and three open points
    :zoom: lightbox

    The upper part of the :guilabel:`Overview`, here of an example site.

.. list-table:: Which view answers which question
    :header-rows: 1

    *   - Question
        - Where to look
    *   - Are requests protected right now?
        - The box at the top of the :guilabel:`Overview`.
    *   - What do I have to do?
        - :guilabel:`Check this first` and :guilabel:`Open points` in the
          :guilabel:`Overview`.
    *   - What would break if I switched from observe to enforce mode?
        - :guilabel:`Policy violations` with the decision
          :guilabel:`Sent anyway (all)`. Requests that an extension sends before
          TYPO3 has booted are missing there; :ref:`admin-setup-evaluate` shows
          how to find them in the log.
    *   - Which hosts does an extension contact?
        - :guilabel:`Extensions`, open the row, then the button that shows
          its destinations.
    *   - Which extensions use a host?
        - :guilabel:`Destinations`, search for the host name.
    *   - Which requests are not encrypted?
        - :guilabel:`Extensions` or :guilabel:`Destinations`: the reason
          "Requests without encryption (http://, ftp://, tcp://)" stands below
          the level or, if another reason weighs at least as much, in the
          details of the row.
    *   - Which requests run without a profile?
        - :guilabel:`Extensions` or :guilabel:`Destinations` with the filter
          :guilabel:`Without profile`.
    *   - Which profiles expire or need a review?
        - :guilabel:`Open points` and :guilabel:`Profiles`.

.. toctree::
    :maxdepth: 1
    :titlesonly:

    Views
    Levels
    Statistics

.. _control-center-setup:

Set up the module
=================

The module needs the Core packages :literal:`typo3/cms-backend` and
:literal:`typo3/cms-fluid`. HTTP Guard does not require them: without them
the guard and the recording work as before and only the module is absent.

1.  Create the table :literal:`tx_nrhttpguard_decision_stat` after installing
    or updating the extension:

    .. code-block:: bash
        :caption: Create the statistics table and flush the caches

        vendor/bin/typo3 extension:setup
        vendor/bin/typo3 cache:flush

    Without the command line, use :guilabel:`Analyze Database Structure` in
    the Maintenance module (:guilabel:`System > Maintenance` on TYPO3 14.3,
    :guilabel:`Admin Tools > Maintenance` on TYPO3 13.4).
2.  Switch on :confval:`statisticsEnabled <control-center-statistics-enabled>`
    in the extension settings (:ref:`control-center-settings`). Until then
    nothing is recorded. TYPO3 shows the modules for maintenance and settings
    to system maintainers only.
3.  Decide whether the module may show where requests go. By default it does
    not: :ref:`control-center-destinations`.
4.  Run :literal:`http-guard:statistics-prune` every day
    (:ref:`control-center-retention`).
5.  Open :guilabel:`System > HTTP Guard`. The first figures appear when TYPO3
    or an extension sends a request through the guard.

Recording is off by default: an installation or an update stores nothing until
an administrator switches it on. Without the table, or with one that lacks a
column of this version, every process that sends a request while recording is on
writes one warning to the TYPO3 log and counts nothing. Requests and policy
decisions are not affected. :literal:`http-guard:doctor` reports both facts
under :literal:`statistics`: :literal:`enabled` and :literal:`tableAvailable`.

.. _control-center-scope:

What the figures say and what they do not
=========================================

Decisions, not requests
    The module counts each decision of the guard about a request that passes
    through a guarded client: the registered :php:`RequestFactory` path,
    bound endpoint clients, Public Fetch and the clients of a connection
    profile. One request can lead to several decisions, for example when a
    redirect is followed. With a connection profile every file operation and
    every socket is one decision; a refused SSH host key or FTP reply is a
    second one. :literal:`http-guard:policy-check` and
    :literal:`http-guard:connection-check` are not counted. Decisions on
    requests before the guard is registered at the end of TYPO3's boot process
    are not counted either; they are only in the decision log. A client that
    the guard refuses to create, for example because its profile is missing or
    has expired, sends no request and leaves no decision.

Code that bypasses the guard is invisible
    Direct cURL calls, sockets, stream wrappers and HTTP clients of
    third-party SDKs are not checked and therefore not counted. The same
    applies to FTP and SSH without a connection profile. The module
    **cannot detect unguarded connections**. An extension that is missing in
    the list may still open connections. :ref:`security-coverage` lists what
    is covered.

Observe mode and disabled mode
    In :literal:`observe` mode a request that violates the policy is sent
    nevertheless; the module calls this "sent anyway". Some checks of a
    connection profile block in this mode as well, for example that of the SSH
    host key. In :literal:`disabled` mode nothing is checked and nothing is
    recorded, with one exception: if another extension has changed the request
    handlers of the guard, the guard refuses requests in this mode too, and
    these refusals are recorded.

The extension is derived from the call stack
    The rules and the cases in which they are wrong stand in
    :ref:`control-center-attribution`.

A level is a hint
    It tells what to check first. It proves no vulnerability, and a low level
    proves no safety. See :ref:`control-center-risk`.

The figures are a lower bound
    Counters are written when a web request or a command ends. A process that
    is killed loses its counters, and :ref:`limits <control-center-limits>`
    bound how many are kept. The TYPO3 log states how many decisions a process
    could not count. It does not state the losses of a killed process, nor how
    many decisions were taken while recording paused after a failed write. See
    :ref:`control-center-writes`.

No figures is not a figure of zero
    The overview leaves its charts and totals out as long as nothing was
    recorded, and when the counters cannot be read. The other pages name the
    cause instead of an empty list. If the counters cannot be read, an export
    ends with an error instead of a file without rows.

.. _control-center-coverage:

No counter does not mean no request
    The counters can only speak for the time in which recording was on. When
    recording is off, or when more than a tenth of the period lies before its
    first counter, the module does not call a profile unused and an
    export is marked as incomplete. A notice names the first counter. A later
    pause of recording cannot be recognised.

The module is not available with an invalid policy
    TYPO3 answers every page with an error then, the backend included. Use
    :literal:`http-guard:config-check` on the command line.

.. _control-center-troubleshooting:

Troubleshooting
===============

.. list-table:: Symptoms and causes
    :header-rows: 1

    *   - Symptom
        - Cause
    *   - The module is missing in the menu.
        - The user is no administrator, the caches were not flushed after the
          update, or :literal:`typo3/cms-backend` or
          :literal:`typo3/cms-fluid` is not installed.
    *   - "HTTP Guard is not set up correctly"
        - An extension or the project has changed the request handlers of the
          guard or replaced its RequestFactory or TYPO3's client factory, TYPO3
          cannot create an HTTP client with its HTTP settings, or its service
          container still comes from the files of 0.2.0 or earlier; see
          :ref:`installation-update`. The box names the handler, the class, the
          settings or the steps to take. The check runs in the web request of
          the module. The command :literal:`http-guard:doctor` finds nothing if
          an extension changes the handlers only in web requests.
    *   - "Statistics table not available"
        - The table was not created, or an update added a column and
          :literal:`extension:setup` did not run after it. See
          :ref:`control-center-setup`.
    *   - "The figures could not be read"
        - The database refused or aborted a query although the table is
          complete. The TYPO3 log holds the entry "The decision statistics
          could not be read." with the message of the database.
    *   - No decisions although requests were sent.
        - Recording is off, which is the default, or it pauses after a failed
          write, which the TYPO3 log states. Or the counters of a running
          process are not written yet, the guard mode is :literal:`disabled`, or
          the requests bypass the guard.
    *   - The destination is "Not recorded".
        - This is the default. See :ref:`control-center-destinations`.
    *   - The destination is "Unknown".
        - The guard refused the URL itself: it is invalid, or its scheme is
          neither HTTP nor HTTPS.
    *   - The destination is "Further destinations", or figures are lower than
          expected.
        - A limit was reached. See :ref:`control-center-limits` and look for
          the warnings of the statistics in the TYPO3 log.
    *   - Destinations show characters such as :literal:`3f9a1c20b7de` instead
          of host names.
        - The module records pseudonyms. See
          :ref:`control-center-destinations`.
    *   - Host names are shown although pseudonyms are configured or
          destinations are switched off.
        - They were recorded in clear text before the change. The module
          replaces them with pseudonyms only if :literal:`logging.hostMode`
          is :literal:`hash` and there is a key. See
          :ref:`control-center-privacy`.
    *   - An extension is listed with requests that it does not send itself.
        - See :ref:`control-center-attribution`.

To examine a single request, use the decision log and
:literal:`http-guard:policy-check` (:ref:`operations-diagnostics`).
