.. _control-center:

==============
Control center
==============

The backend module :guilabel:`HTTP Guard` shows what the guard decided for
outbound HTTP requests: how many were allowed or blocked, which extension or
package started them, which destinations they were addressed to, why
requests failed the policy and which endpoint profiles are in use. A risk
indicator ranks what to look at first.

The module is read-only. It changes neither the policy nor a request. It is
available to backend administrators only and is found in the module menu
under :guilabel:`System > HTTP Guard`.

.. _control-center-scope:

What the module can and cannot know
===================================

Read this section before drawing conclusions from the figures.

Data source
    The module reads counters of **policy decisions**. A decision is counted
    each time the guard evaluates a request that passes through a guarded
    client: the registered :php:`RequestFactory` path, bound endpoint
    clients and Public Fetch. Every decision is counted. The sampling and
    rate limits of the decision log (:ref:`configuration-logging`) do not
    apply to the counters.

Decisions are not requests
    One request can lead to several decisions, for example when a redirect
    is followed. The module therefore speaks of "decisions" throughout.

Code that bypasses the guard is invisible
    Direct cURL calls, sockets, stream wrappers and HTTP clients of
    third-party SDKs that are not created by the guarded factories are not
    evaluated and therefore not counted. The module **cannot detect
    unguarded connections**. An extension that is missing from the list has
    either sent nothing or has sent it past the guard.
    :ref:`security-coverage` lists what is covered.

Nothing is recorded in disabled mode
    In :literal:`disabled` mode requests are not checked. In
    :literal:`observe` mode policy failures are recorded and the request is
    still sent; the module calls these decisions "not blocked".

Diagnostics are not counted
    Evaluations of :literal:`http-guard:policy-check` are diagnostics, not
    requests, and are left out.

Attribution is a heuristic
    The extension a decision is attributed to is derived from the PHP call
    stack. :ref:`control-center-attribution` explains the rules and where
    they are wrong.

The risk indicator is a ranking aid
    It is derived from the recorded decisions only. It does not prove a
    vulnerability, and a low value does not prove that an extension is
    safe. See :ref:`control-center-risk`.

The figures are a lower bound
    Counters are kept in memory and written when the web request or the
    command-line run ends. A process that is killed loses its counters,
    and counters beyond the documented limits are summarised or dropped.
    See :ref:`control-center-storage`.

.. _control-center-setup:

Requirements and activation
===========================

The module needs the Core packages :literal:`typo3/cms-backend` and
:literal:`typo3/cms-fluid`. HTTP Guard does not require them: without them
the guard and the recording work as before and only the module is absent.

After installing or updating the extension:

1.  Update the database schema, either with
    :guilabel:`Admin Tools > Maintenance > Analyze Database Structure` or
    with the command :literal:`extension:setup`. This creates the table
    :literal:`tx_nrhttpguard_decision_stat`.
2.  Flush all caches.
3.  Open :guilabel:`System > HTTP Guard` as an administrator.

Recording is switched on by default. Until the table exists, every web
request and every command-line run that causes a policy decision fails
once to store its counters, writes one warning to the TYPO3 log and
pauses recording for its remaining time. Requests and policy decisions
are not affected. The module then shows the notice "Statistics table not
available". Update the schema soon after the installation to keep these
warnings few.

.. _control-center-views:

Views
=====

All views share a period selector: the last 24 hours, 7 days or 30 days.
Times are shown in the time zone of the server.

.. list-table:: Views of the module
    :header-rows: 1

    *   - View
        - Content
    *   - :guilabel:`Overview`
        - State of the guard (mode, policy revision, warnings of the
          :literal:`doctor` diagnostic), decisions for the three periods,
          a chart of decisions over time, the five extensions and the
          five destinations with the highest risk indicator, the five most
          frequent reason codes, and the state of the statistics store.
    *   - :guilabel:`Extensions`
        - One row for each caller: risk indicator with its factors,
          decisions, blocked and not blocked decisions, decisions sent
          without TLS, decisions sent without an endpoint profile, number
          of destinations and the time of the last decision.
    *   - :guilabel:`Destinations`
        - One row for each destination host, as it is recorded (see
          :ref:`control-center-privacy`), with the same figures and the
          endpoint profiles that name the host.
    *   - :guilabel:`Denials`
        - Decisions that failed the policy, grouped by reason code, with
          the address classes and extensions involved. The reason codes
          are explained under :ref:`operations-reasons`.
    *   - :guilabel:`Endpoint profiles`
        - The configured endpoint profiles with owner, purpose, review
          date, expiry and the decisions recorded for them. Profiles that
          are unused in the period, expired, about to expire or overdue
          for review are marked, as are profile identifiers that were
          recorded but are no longer configured.

The four list views are paged with 25 rows per page and can be sorted by
their figures and by name. Each offers the filters that apply to it: a
search term in every view, the decision in Extensions, Destinations and
Denials, the risk level in Extensions and Destinations, and the extension
in Destinations, Denials and Endpoint profiles.

A search for a destination matches part of the host name. For
pseudonymised destinations it matches the exact host name, the first six
or more characters of the identifier, or part of the identifier of an
endpoint profile that names the host.

.. _control-center-export:

CSV export
----------

Each list view exports all rows of the current filter and sorting as CSV:
UTF-8 without a byte order mark, every field quoted, lines ending in
CRLF, column names in English regardless of the backend language. A field
that a spreadsheet would read as a formula (it starts with :literal:`=`,
:literal:`+`, :literal:`-` or :literal:`@`, or with a tab, carriage return
or line feed) is prefixed with an apostrophe. The export is a GET request that is
protected by the backend route token like every module link.

.. _control-center-risk:

Risk indicator
==============

Each extension and each destination gets a value from 0 to 100 and a level.
The value is the sum of the factors that apply, capped at 100. A factor
counts once, however many decisions back it; the decisions are shown next
to the factor as evidence. A factor weighs more when at least one such
request was sent, which happens in observe mode, than when every one was
blocked.

.. list-table:: Risk factors and their points
    :header-rows: 1

    *   - Factor
        - Based on
        - Points if all were blocked
        - Points if one or more were sent
    *   - Cloud metadata or platform address as target
        - Reason :literal:`address_forbidden` with address class
          :literal:`metadata_hard_deny` or :literal:`platform_hard_deny`
        - 50
        - 80
    *   - Internal network address as target
        - Reason :literal:`address_forbidden` with address class
          :literal:`loopback`, :literal:`link_local`,
          :literal:`private_ipv4`, :literal:`unique_local_ipv6`,
          :literal:`shared_cgnat` or :literal:`mixed`
        - 30
        - 55
    *   - Other forbidden address as target
        - Reason :literal:`address_forbidden` with any other address class
        - 15
        - 30
    *   - Endpoint profile or redirect rule violated
        - Reasons :literal:`endpoint_mismatch`, :literal:`grant_invalid`,
          :literal:`redirect_forbidden`, :literal:`authority_mismatch`
        - 15
        - 30
    *   - Invalid target or forbidden scheme
        - Reasons :literal:`invalid_target`, :literal:`scheme_forbidden`
        - 15
        - 25
    *   - Unsupported request option, proxy or transport
        - Reasons :literal:`option_forbidden`, :literal:`proxy_unsupported`,
          :literal:`transport_unsupported`
        - 10
        - 20
    *   - DNS resolution not verifiable
        - Reasons :literal:`resolution_unverified`,
          :literal:`resolution_limit`
        - 10
        - 20
    *   - Guard configuration invalid
        - Reason :literal:`configuration_invalid`
        - 10
        - 20
    *   - Requests sent without TLS
        - Decisions for :literal:`http://` targets after which the request
          was sent
        - none
        - 20
    *   - Requests sent without an endpoint profile
        - Decisions under the general policy only after which the request
          was sent
        - none
        - 10
    *   - Many different destinations
        - 20 or more recorded destinations, whatever the decisions were
        - 10
        - 10
    *   - Endpoint profile with overdue review in use
        - Any decision for a profile whose :literal:`reviewAfter` date has
          passed
        - 10
        - 10
    *   - Requests to a port other than 80 or 443
        - Decisions with another port after which the request was sent
        - none
        - 5

.. list-table:: Levels
    :header-rows: 1

    *   - Level
        - Value
    *   - Low
        - 0 to 19
    *   - Medium
        - 20 to 49
    *   - High
        - 50 to 79
    *   - Critical
        - 80 to 100

How to read it:

*   Ordinary public requests through :php:`RequestFactory` have no endpoint
    profile. An extension that only calls public HTTPS APIs therefore shows
    the factor "Requests sent without an endpoint profile" with 10 points
    and, if nothing else applies, stays at the level "Low". This is an
    inventory hint, not a finding.
*   A blocked request did not leave the server. A high value built from
    blocked decisions means that code tried to reach a forbidden
    destination, for example because of a server-side request forgery
    attempt, a misconfigured URL or a missing endpoint profile. The
    module cannot tell these apart.
*   Decisions that were "not blocked" were sent although they failed the
    policy. They only occur in observe mode and deserve attention before
    switching to enforce mode.
*   The weights and thresholds are fixed in
    :file:`Classes/Analysis/RiskAssessor.php` and are not configurable.

.. _control-center-attribution:

How decisions are attributed to extensions
==========================================

When a decision is recorded, the PHP call stack is read, at most 64 frames
deep. Frames of the HTTP plumbing are passed over: the classes of this
extension, Guzzle, the PSR HTTP packages, the HTTP classes of the TYPO3
Core and the forwarding frame of :php:`GeneralUtility::getUrl()`. The
first remaining frame that calls an HTTP client names the caller. If there
is none, the innermost remaining frame is used.

The file of that frame is mapped to a label:

*   the key of the active TYPO3 package that contains the file (the longest
    matching package path wins, symbolic links are resolved);
*   otherwise the Composer package name taken from the
    :file:`vendor/<vendor>/<package>/` path;
*   otherwise "Project code".

A Composer library that is neither a TYPO3 package nor project code is
attributed to the nearest TYPO3 package or project code that called it.
If the stack holds nothing but plumbing, the caller is "Unknown caller".

Where the attribution is wrong or coarse:

*   A request is attributed to the code that calls the HTTP client, not to
    the code that asked for it. If extension A offers an API service and
    extension B uses it, the decisions are counted for A.
*   For asynchronous requests the decision can be taken while other code
    waits for a promise. The decision is then attributed to the waiting
    code.
*   Code in :file:`config/` or other project files counts as "Project
    code" without further distinction.
*   Call stacks deeper than 64 frames can end before the calling package
    is reached.

.. _control-center-storage:

Stored data, limits and retention
=================================

The counters are stored in the table
:literal:`tx_nrhttpguard_decision_stat`. One row counts, for one hour, all
decisions that share the same caller, destination, scheme, port, guard
mode, decision, reason code, endpoint profile and address class. A row
holds the number of decisions and the times of the first and the last one.

.. _control-center-privacy:

What is stored and what is not
------------------------------

Not stored: URLs, paths, query strings, headers, bodies, credentials,
resolved IP addresses, correlation identifiers, and anything about the
visitor or backend user on whose behalf a request was made.

The destination host is stored as :literal:`logging.hostMode`
(:ref:`configuration-logging`) prescribes for the decision log:

.. list-table:: Destination identifiers
    :header-rows: 1

    *   - Configuration
        - Stored value
    *   - :literal:`logging.hostMode` is :literal:`plain`
        - The canonical host of the request URL in clear text. This is a
          host name or, if the URL contained one, an IP address.
    *   - :literal:`hash` (default) with a key in the environment variable
          named by :literal:`logging.hostHmacKeyEnv`
        - A keyed HMAC-SHA256 identifier. It equals the identifier in the
          decision log, so both can be compared.
    *   - :literal:`hash` without such a key
        - A keyed HMAC-SHA256 identifier whose key is derived from the
          TYPO3 encryption key. It cannot be compared with the decision
          log, and it changes when the encryption key changes.
    *   - No key at all, an invalid guard configuration, or
          :literal:`statisticsRecordDestinations` switched off
        - No destination.

A pseudonymised identifier cannot be read back. Anyone who knows the key
can test whether a given host name matches an identifier; the module uses
this for its search. The address class, for example
:literal:`private_ipv4`, is stored in every mode.

.. _control-center-limits:

Limits
------

*   **Per process:** a process is one web request or one command-line
    run here. Counters are collected in memory and written once, when the
    process ends. A process that runs longer writes them with the first
    decision after five minutes. A process keeps at most 200
    different counters with their destination; further ones lose
    destination and port, and beyond 400 counters decisions are no longer
    counted until the next write. A process that is killed loses the
    counters it has not written.
*   **Transactions:** counters are never written while the calling code
    has a database transaction open on the connection of the statistics
    table. They stay in memory until the next decision outside the
    transaction or until the process ends. A process that ends with an
    open transaction loses them.
*   **Per hour:** an hour keeps at most
    :literal:`statisticsMaxRowsPerHour` rows with a destination. Further
    new counters of that hour lose destination and port and appear as
    "Further destinations". Beyond twice the limit new counters of that
    hour are not stored.
*   **Per analysis:** a view reads at most 20000 counters of the selected
    period, policy failures first. If there are more, the view says that
    the analysis was shortened.
*   **Failure:** if storing fails, recording stops for the rest of that
    process and one warning with the exception class is written to the
    TYPO3 log. As long as the cause remains, each further process that
    causes a policy decision writes one such warning. No request fails
    because of the statistics.

.. _control-center-retention:

Retention
---------

Counters older than :literal:`statisticsRetentionDays` days
(:ref:`control-center-settings`) are removed. About
one write in a hundred removes expired hours as a side effect, so a site
with little outbound traffic can keep older rows for a while. To remove
them reliably, run the command regularly, for example daily from cron or
with the scheduler task :guilabel:`Execute console commands`:

.. code-block:: bash
    :caption: Remove counters older than the retention period

    vendor/bin/typo3 http-guard:statistics-prune
    vendor/bin/typo3 http-guard:statistics-prune --days 30

The command prints one line of JSON. :literal:`--days` accepts 1 to 730
and replaces the configured period for that run. The hour that contains
the cut-off is kept completely.

.. list-table:: Exit codes of :literal:`http-guard:statistics-prune`
    :header-rows: 1

    *   - Code
        - Meaning
    *   - 0
        - Done; :literal:`removedCounters` holds the number of removed rows.
    *   - 2
        - :literal:`--days` is not a whole number from 1 to 730.
    *   - 3
        - The table could not be changed, for example because it does not
          exist yet.

.. _control-center-settings:

Extension settings
==================

The statistics are configured in the extension configuration
(:guilabel:`Admin Tools > Settings > Extension Configuration`), not in the
guard policy. An invalid value falls back to its default and never affects
a policy decision.

.. confval:: statisticsEnabled
    :type: boolean
    :default: true

    Record policy decisions for the control center. When switched off,
    nothing new is recorded; the module still shows what was recorded
    before.

.. confval:: statisticsRecordDestinations
    :type: boolean
    :default: true

    Record the destination host with each counter, in the form described
    under :ref:`control-center-privacy`. When switched off, the
    Destinations view only shows decisions without destination.

.. confval:: statisticsRetentionDays
    :type: integer
    :default: 90

    Days after which counters are removed. Values from 1 to 730; other
    numbers are limited to that range.

.. confval:: statisticsMaxRowsPerHour
    :type: integer
    :default: 1000

    Rows of one hour that keep their destination. Values from 50 to 20000;
    other numbers are limited to that range.

.. _control-center-troubleshooting:

Troubleshooting
===============

.. list-table:: Symptoms and causes
    :header-rows: 1

    *   - Symptom
        - Cause
    *   - The module is missing in the menu.
        - The user is not an administrator, the caches were not flushed
          after the update, or :literal:`typo3/cms-backend` or
          :literal:`typo3/cms-fluid` is not installed.
    *   - "Statistics table not available"
        - The database schema was not updated. See
          :ref:`control-center-setup`.
    *   - No decisions although requests were sent.
        - The counters of a running process are not written yet, recording
          is switched off, the guard mode is :literal:`disabled`, or the
          requests do not pass through a guarded client.
    *   - Destinations show identifiers instead of host names.
        - :literal:`logging.hostMode` is :literal:`hash`. See
          :ref:`control-center-privacy`.
    *   - An extension shows requests it does not send itself.
        - See the limits of the attribution under
          :ref:`control-center-attribution`.

For a single request, use the decision log and
:literal:`http-guard:policy-check` (:ref:`operations-diagnostics`). The
control center holds counters, not individual events.
