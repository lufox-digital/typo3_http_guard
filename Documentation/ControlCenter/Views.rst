.. _control-center-views:

=================
Views and filters
=================

Every view covers a period: the last 24 hours, 7 days or 30 days. The module
remembers the period for each user. Times are shown in the time zone of the
server and in the date format of the installation.

.. _control-center-overview:

Overview
========

State
    The box at the top names the mode of the guard, whether requests are
    protected, and the violations of the last 24 hours and 7 days. In observe
    mode it also says what would make enforce mode block every request, for
    example a proxy variable of the PHP process.

Check this first
    The five policy violations with the highest level, of these the most
    frequent first. The arrow opens a row: it says what happened, what to do
    and where to look.

Open points
    What needs a decision of an administrator, the most urgent first: profiles
    that are expired, expire within 30 days or need a review, HTTP settings of
    TYPO3 with which enforce mode would refuse every request, proxy variables
    of the PHP process, a policy that permits requests without TLS
    verification, and destinations that are not recorded.

Decisions in this period
    The number of decisions, allowed, blocked and sent anyway, with one chart
    for violations and one for allowed decisions.
    :guilabel:`Show the figures as a table` lists the values.

Decisions by period
    The same figures for all three periods side by side.

Guard and recording
    Mode and revision of the policy, the size of the table, the oldest hour,
    the latest decision, and how destinations are recorded.

.. _control-center-lists:

Lists
=====

.. list-table:: The four lists
    :header-rows: 1

    *   - View
        - One row for
    *   - :guilabel:`Policy violations`
        - Each combination of reason, extension, destination and profile. The
          details explain the rule, name the next step and tell whether the
          requests are still sent.
    *   - :guilabel:`Extensions`
        - Each extension, Composer package or other caller, with its level.
    *   - :guilabel:`Destinations`
        - Each destination, with the extensions that contacted it. The details
          name the profiles whose origin or target it is.
    *   - :guilabel:`Profiles`
        - Each endpoint profile and each connection profile of the policy with
          owner, purpose, review date, expiry and use. Profiles that decisions
          name but the policy no longer contains are listed as well.

Every list shows 25 rows per page. A click on a column heading with a sort icon
sorts the list, a second click reverses the order. The buttons in the details
open another view that shows only what belongs to the row.

.. figure:: /Images/ControlCenter/PolicyViolations.png
    :alt: List of policy violations with filters and five rows, the first of them opened with the answers to What happened, What to do and Where
    :zoom: lightbox

    :guilabel:`Policy violations` with an opened row.

.. list-table:: Filters
    :header-rows: 1

    *   - Filter
        - What it does
    *   - Search
        - Searches the columns named below the field. With pseudonyms a search
          finds the complete host name or the first characters of the
          pseudonym (at least 6).
    *   - Decision
        - Rows with at least one such decision. Their figures still count all
          decisions, so a 0 always means that there was none.
    *   - Level
        - Rows with this level or a higher one.
    *   - Profile
        - With or without a profile. HTTP requests to public hosts need no
          profile: a missing one is no mistake. Internal targets work only
          with a profile, and so do FTP, SSH and other connections.
    *   - Extension
        - Only decisions of this extension. In :guilabel:`Profiles` only the
          profiles that it used in the period.
    *   - Profile name, Destination
        - Exactly one profile or one destination. The buttons in the details of
          a row set these filters; the form shows them only while they are set.
          The option :guilabel:`All` removes them.

Another tab keeps the filters that it has as well, but not search, sorting and
page.

The address of a filtered list contains the filters, so that it can be stored
as a bookmark. A host name in the search or in the filter for a destination
therefore also stands in the browser history and in the access log of the web
server.

.. _control-center-periods:

How a period is counted
=======================

*   Counters are kept per hour. A period begins at a full hour and includes
    the current one: "24 hours" is the current hour and the 23 hours before
    it.
*   The charts show hours for 24 hours and days for longer periods. The first
    and the last column often cover only a part of their day. A line below the
    chart names these columns and the time that they cover.
*   Times and figures concern the period only. "or earlier" stands next to the
    time of a first request that falls into the first hour with counters: such
    requests may have been sent before that hour as well.
*   Days before the retention period are drawn with a dashed outline: their
    counters have been removed. The table shows "not countable" for them.
*   In enforce mode the guard creates no client for an endpoint profile after its
    expiry. The list then shows what was counted before the expiry, and what
    processes with an older client still try to send, typically long-running
    workers. Without such a decision it shows "not countable". It does not tell
    whether the profile is still needed; ask its owner. In observe mode the use
    is counted after the expiry too, as is the use of a connection profile in
    both modes.

.. _control-center-export:

CSV export
==========

The button :guilabel:`Export` in the document header writes all rows of the
list with its filters and sorting to a file. The export of the overview holds
the policy violations of the period. If the counters cannot be read, the answer
is an error with status 503 instead of a file.

.. list-table:: Two formats
    :header-rows: 1

    *   - Format
        - Properties
    *   - :guilabel:`CSV (comma, UTF-8)`
        - For scripts and imports: comma, UTF-8 without a byte order mark.
    *   - :guilabel:`CSV for Excel (semicolon)`
        - For a double click in Excel with German regional settings:
          semicolon, UTF-8 with a byte order mark.

In both formats every field is quoted and lines end in CRLF. Names of columns
and codes are English in every backend language and do not change with the
interface texts; times are in UTC. A field that a spreadsheet would read as a
formula begins with an apostrophe.

The last columns are the same on every row, so that a file explains itself:

.. list-table:: Columns at the end of every export
    :header-rows: 1

    *   - Column
        - Content
    *   - :literal:`analysis_complete`
        - :literal:`no` when the analysis was shortened
          (:ref:`control-center-limits`), or when the counters do not cover the
          whole period (:ref:`coverage <control-center-coverage>`). The file
          name then ends in :file:`-incomplete.csv`: figures and rows may be
          missing.
    *   - :literal:`site`, :literal:`exported_at_utc`
        - Name of the installation and time of the export.
    *   - :literal:`period_start_utc`, :literal:`period_end_utc`,
          :literal:`filter`
        - What the file covers. The name of a filtered file contains
          :file:`-filtered`.
    *   - :literal:`guard_mode_now`, :literal:`policy_revision_now`
        - Mode and policy revision at the time of the export, not at the time
          of the decisions.

The export of :guilabel:`Profiles` holds both kinds; :literal:`profile_kind`
is :literal:`endpoint` or :literal:`connection`. An empty figure of an endpoint
profile means "not countable", not zero.
