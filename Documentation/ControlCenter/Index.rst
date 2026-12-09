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
    no decision attributed to it: it sent nothing through the guard, its
    requests were attributed to another package
    (:ref:`control-center-attribution`), they were not counted
    (:ref:`control-center-limits`), or it sent them past the guard.
    :ref:`security-coverage` lists what is covered.

Nothing is recorded in disabled mode
    In :literal:`disabled` mode requests are not checked; every view of
    the module then says so in a notice. In :literal:`observe` mode policy
    failures are recorded and the request is still sent; the module calls
    these decisions "not blocked". A view whose period contains decisions
    taken in observe mode shows their number in a notice.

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
    The module does not show how many decisions were lost. The TYPO3 log
    states their number for each process, except for a process that is
    killed, for decisions taken after a storage failure paused the
    recording, and for a process whose statistics recorder is only created
    after PHP ran its shutdown functions, for example when a destructor at
    the very end makes the first guarded request. See
    :ref:`control-center-storage`.

.. _control-center-setup:

Requirements and activation
===========================

The module needs the Core packages :literal:`typo3/cms-backend` and
:literal:`typo3/cms-fluid`. HTTP Guard does not require them: without them
the guard and the recording work as before and only the module is absent.

After installing or updating the extension:

1.  Update the database schema, which creates the table
    :literal:`tx_nrhttpguard_decision_stat`, either with
    :guilabel:`Analyze Database Structure` in the Maintenance module or
    with the command :literal:`extension:setup`. The Maintenance module is
    found under :guilabel:`System > Maintenance` on TYPO3 14.3 and under
    :guilabel:`Admin Tools > Maintenance` on TYPO3 13.4; only system
    maintainers can open it.
2.  Flush all caches.
3.  Open :guilabel:`System > HTTP Guard` as an administrator.

Recording is switched on by default. Until the table exists, every web
request and every command-line run that causes a policy decision fails
once to store its counters, writes one warning to the TYPO3 log and
pauses recording for its remaining time. Requests and policy decisions
are not affected. The module then shows the notice "Statistics table not
available". Update the schema soon after the installation to keep these
warnings few.

In the default configuration the module shows no destinations:
:literal:`logging.hostMode` is :literal:`hash` and no key is configured,
so neither the decision log nor the statistics keep a destination.
:ref:`control-center-privacy` lists the three ways to record them.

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
          recorded but are no longer configured. Whether a profile was used
          is judged from all decisions of the period, whatever extension
          the filter selects, also when the analysis was shortened. When
          the statistics table cannot be read, no profile is marked as
          unused.

The four list views are paged with 25 rows per page and can be sorted by
their figures and by name. Each offers the filters that apply to it: a
search term in every view, the decision in Extensions, Destinations and
Denials, the risk level in Extensions and Destinations, and the extension
in Destinations, Denials and Endpoint profiles.

The decision filter works differently per view. In Extensions and
Destinations it selects the rows with at least one decision of that kind,
and their figures still count all their decisions. In Denials it counts
only the decisions of that kind.

An expired endpoint profile is never marked as unused. After its expiry
no decision names the profile: in :literal:`enforce` mode a client for it
can no longer be created, and nothing is recorded, while the requests of a
client created before the expiry, and in :literal:`observe` mode all its
requests, are counted under the reason code :literal:`grant_invalid`
without the profile. Whether an expired profile is still in use can
therefore not be told from the statistics.

The chart of the overview has one column per hour for 24 hours and one
per day for 7 and 30 days. A period consists of the current hour and the
23 hours before it (167 for 7 days, 719 for 30 days); as the current hour
is still running, a period covers up to one hour less than its name says.
In the 24-hour chart only the last column, the current hour, covers part
of its time. In the 7- and 30-day charts the last column, the current day,
covers part of its day, and so does the first column unless the period
begins at midnight. Such a column is drawn lighter, and its tooltip and
the table below the chart name the time it covers. Days before the
retention period (:literal:`statisticsRetentionDays`) are drawn as a
dashed outline: their hours have been removed and nothing is counted for
them. When the selected period reaches back further than the retention
period, a notice says so, and every figure of the view covers only the
hours within the retention period. The table of decisions by period in
the overview shows all three periods whatever period is selected; a row
whose period reaches back further than the retention period says so in
its first column.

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

The last column, :literal:`analysis_complete`, says :literal:`yes` or
:literal:`no`. When the analysis of the period was shortened
(:ref:`control-center-limits`), every row says :literal:`no` and the file
name ends in :file:`-incomplete.csv`: figures and rows may then be
missing.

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
    *   - DNS answer with addresses of several classes, possibly a
          metadata address
        - Reason :literal:`address_forbidden` with address class
          :literal:`mixed`. The decision does not say which class the
          forbidden address had.
        - 50
        - 80
    *   - Internal network address as target
        - Reason :literal:`address_forbidden` with address class
          :literal:`loopback`, :literal:`unspecified_or_this_network`
          (:literal:`0.0.0.0` or :literal:`::`, which reach services of
          the local host), :literal:`link_local`, :literal:`private_ipv4`,
          :literal:`unique_local_ipv6` or :literal:`shared_cgnat`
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

The destination host is stored in the form that
:literal:`logging.hostMode` (:ref:`configuration-logging`) prescribes for
the decision log. Unless :literal:`statisticsDeriveDestinationKey` is
switched on, the statistics use no other form than the log. They keep the
destination of every decision, however: also of allowed decisions, which
the log does not sample by default, and of denials beyond its rate limit.
When destinations are recorded, the statistics therefore name more
destinations than the log:

.. list-table:: Destination identifiers
    :header-rows: 1

    *   - Configuration
        - Stored value
    *   - :literal:`logging.hostMode` is :literal:`plain`
        - The canonical host of the request URL in clear text. This is a
          host name or, if the URL contained one, an IP address.
    *   - :literal:`hash` with a key in the environment variable named by
          :literal:`logging.hostHmacKeyEnv`
        - A keyed HMAC-SHA256 identifier. It equals the identifier in the
          decision log, so both can be compared.
    *   - :literal:`hash` without such a key. This is the default
          configuration.
        - No destination, as in the decision log.
    *   - :literal:`hash` without such a key, and
          :literal:`statisticsDeriveDestinationKey` switched on
        - A keyed HMAC-SHA256 identifier whose key is derived from the
          TYPO3 encryption key. The decision log still keeps no
          destination in this configuration, so the statistics then hold
          more than the log. The identifier changes when the encryption
          key changes.
    *   - An invalid guard configuration, or
          :literal:`statisticsRecordDestinations` switched off
        - No destination.

To see destinations in the module, choose one of three ways: configure a
key with :literal:`logging.hostHmacKeyEnv`, switch on
:literal:`statisticsDeriveDestinationKey`
(:ref:`control-center-settings`), or set :literal:`logging.hostMode` to
:literal:`plain`. The first two store pseudonyms, the third stores host
names in clear text in the decision log and in the statistics.

A counter keeps its destination in the form it was recorded in. After a
switch from :literal:`plain` to :literal:`hash`, or after
:literal:`statisticsRecordDestinations` was switched off, host names
recorded in clear text stay in the table until the retention period
removes them. The list views mark every destination with its form, and a
notice says when the period still holds host names in clear text. To
remove them at once, delete all counters with
:literal:`http-guard:statistics-prune --all`
(:ref:`control-center-retention`).

The list of destinations shows a host recorded in both forms twice, once
in clear text and once as a pseudonym. In the destinations counted for an
extension or a reason code, and so in the risk factor for many
destinations, a host recorded in clear text counts under the pseudonym
it has now, as long as a key is available. Values recorded with an
earlier key, or as pseudonyms before a switch back to :literal:`plain`,
cannot be matched: until the retention period removes them, such a host
counts twice.

A pseudonymised identifier cannot be read back. Anyone who knows the key
can test whether a given host name matches an identifier; the module uses
this for its search, so an administrator can confirm a host name that
they guess. The address class, for example :literal:`private_ipv4`, is
stored in every mode.

Host names can be personal data, for example a subdomain for each
customer or the address of a webhook that a user entered. In
:literal:`plain` mode such names are stored in clear text for the
retention period; every backend administrator can read them in the module
and in the CSV export. A pseudonym is not anonymous either. Take the table
and its exports into account where you document the processing of
personal data.

The filter form of a list view is sent with POST. The links for paging,
sorting, the period and the CSV export repeat the filters in their
address, including the search term. A host name that is typed into the
search therefore appears in the browser history and in the access log of
the web server, in :literal:`hash` mode as well.

.. _control-center-limits:

Limits
------

*   **Per process:** a process is one web request or one command-line
    run here. Counters are collected in memory and written once, when the
    process ends; the shutdown function for this write is registered when
    the statistics recorder is created, before the first decision. A
    process that runs longer writes them with the first decision after
    five minutes. A process that is killed loses the counters it has not
    written. A decision that is taken after that write, for example for a
    request that a later shutdown function or a destructor sends, is
    written at once. Decisions that the final write itself causes, for
    example through a log writer that sends a guarded request, are written
    by up to two further writes; what is still held after the third write
    is lost and counted as lost. A process whose recorder is only created
    after PHP ran its shutdown functions neither stores nor counts its
    decisions.
*   **Two kinds of decisions:** the limits per process and per hour apply
    twice, once to the counters of allowed decisions and once to the
    counters of all other decisions, the blocked and the not blocked
    ones. Many allowed requests to different hosts can therefore not
    displace the destinations of decisions that failed the policy.
*   **Per process and kind:** between two writes a process keeps at most
    200 different counters with a destination. Further ones lose
    destination and port and appear as "Further destinations". Counters
    without destination and port, for example of a denial of a URL that
    could not be read, do not use up this room and are never shown as
    "Further destinations". Beyond 400 counters, with or without
    destination, decisions that need a new counter are not counted until
    the next write.
*   **Transactions:** counters are never written while the calling code
    has a database transaction open on the connection of the statistics
    table. They stay in memory for a later write outside the transaction.
    A process that ends with the transaction still open loses them; they
    are counted as lost decisions.
*   **Per hour and kind:** an hour keeps at most
    :literal:`statisticsMaxRowsPerHour` rows with a destination. Further
    new counters of that hour lose destination and port and appear as
    "Further destinations"; rows without a destination do not count
    towards this limit. Beyond twice the limit, counting all rows of the
    kind, new counters of that hour are not stored. The limit is checked
    without a lock: processes that write at the same moment can exceed it
    by the counters they write at that moment.
*   **Writes:** a web request whose counter exists already, which is the
    usual case, ends with one :literal:`UPDATE`. A single new counter
    takes four statements: that :literal:`UPDATE`, which finds no row, a
    lookup, a count of the rows of its hour and an :literal:`INSERT`.
    Several counters are written together: for each hour one lookup for up
    to 500 counters, one count when new counters are among them, one
    :literal:`UPDATE` for up to 50 existing counters and one
    :literal:`INSERT` for up to 50 new ones. The process that stores the
    first counter of an hour also queries the oldest stored hour and, if
    hours have expired, deletes at most six of them
    (:ref:`control-center-retention`).
*   **Locks:** the statements run at the end of the request and set no
    lock timeout of their own. A lock on the table, for example during a
    backup that locks tables or during a schema change, delays that end
    until the database grants the lock or ends the statement when its
    lock timeout expires; some databases set no such timeout by default.
    Output that PHP still holds in its output buffer (setting
    :literal:`output_buffering`, 4096 bytes in the :file:`php.ini` files
    that PHP ships) reaches the client only after the write, and a client
    or proxy whose timeout runs out first gives up on the request. In a
    long-running process the lock delays the outbound request that
    triggered the write.
*   **Per analysis:** a view reads at most 20000 counters of the selected
    period: first the policy failures whose request was sent
    (:literal:`would_deny`, :literal:`unverifiable`), then the blocked
    ones, then the allowed decisions, each with the most decisions first.
    If there are more, the view says that the analysis was shortened, and
    its CSV export says so on every row and in its file name
    (:ref:`control-center-export`). The observe-mode and clear-text
    notices and whether an endpoint profile was used still take every
    counter of the period into account.
*   **Failure:** if storing fails, recording stops for the rest of that
    process and one warning with the exception class and the number of
    lost decisions is written to the TYPO3 log. Decisions taken after the
    failure are neither recorded nor counted. As long as the cause
    remains, each further process that causes a policy decision writes
    one such warning. If only the removal of expired hours fails, a
    warning of its own says so; the counters were stored and recording
    goes on. An error of the statistics never makes a request fail; a
    write that waits for a lock delays it as described under
    **Locks**.
*   **Lost decisions:** decisions that a process could not count, because
    a limit was reached, because a transaction was still open at its end
    or because the final writes left them behind, are reported to the
    TYPO3 log with the warning "HTTP Guard decision statistics are
    incomplete" and their number: the first time with the write that
    follows the first loss, and once more at the end of the process if
    further decisions were lost. A failed write reports its losses in its
    own warning. Together these warnings give the number of decisions
    the process lost, except in the cases named under "The figures are a
    lower bound" (:ref:`control-center-scope`). The module does not show
    these numbers.

.. _control-center-size:

Size of the table
-----------------

An hour holds at most four times :literal:`statisticsMaxRowsPerHour` rows:
twice the setting for allowed decisions and twice for all other
decisions. With the defaults, 500 rows and 30 days, that is at most 2000
rows per hour and 1.44 million rows in the table. The highest settings,
20000 rows and 730 days, allow about 1.4 billion rows.

An hour only fills up when that many different destinations or ports
occur in it. Someone who can make the site send requests to hosts of
their choice, for example through a public function that fetches a URL,
can cause this on purpose. Plan for the maximum, and lower
:literal:`statisticsMaxRowsPerHour` or
:literal:`statisticsRetentionDays` if the table must stay small.

.. _control-center-retention:

Retention
---------

Counters older than :literal:`statisticsRetentionDays` days
(:ref:`control-center-settings`) are removed in two ways.

While decisions are recorded, the process that stores the first counter
of an hour also removes expired hours: at most six of them, counted from
the oldest stored hour. This bounds what a request deletes to the rows
of six hours, and it keeps up as long as decisions are recorded
regularly. It removes nothing while no decisions are recorded, and it
needs several hours to work off a backlog, for example after the
retention period was shortened.

To remove expired counters reliably, run the command regularly, for
example daily from cron or with the scheduler task
:guilabel:`Execute console commands`. It removes all expired hours in
one statement:

.. code-block:: bash
    :caption: Remove counters older than the retention period, or all of them

    vendor/bin/typo3 http-guard:statistics-prune
    vendor/bin/typo3 http-guard:statistics-prune --days 30
    vendor/bin/typo3 http-guard:statistics-prune --all

The command prints one line of JSON. :literal:`--days` accepts 1 to 730
and replaces the configured period for that run. The hour that contains
the cut-off is kept completely. :literal:`--all` removes every counter,
the current hour included, for example to delete host names that were
recorded in clear text before destinations were pseudonymised or switched
off (:ref:`control-center-privacy`). It cannot be combined with
:literal:`--days`.

.. list-table:: Exit codes of :literal:`http-guard:statistics-prune`
    :header-rows: 1

    *   - Code
        - Meaning
    *   - 0
        - Done; :literal:`removedCounters` holds the number of removed rows.
    *   - 2
        - :literal:`--days` is not a whole number from 1 to 730, or
          :literal:`--all` was combined with :literal:`--days`.
    *   - 3
        - The table could not be changed, for example because it does not
          exist yet.

.. _control-center-settings:

Extension settings
==================

The statistics are configured in the extension configuration, not in the
guard policy: :guilabel:`System > Settings > Extension Configuration` on
TYPO3 14.3 and :guilabel:`Admin Tools > Settings > Extension
Configuration` on TYPO3 13.4, which only system maintainers can open. An
invalid value falls back to its default and never affects a policy
decision.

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
    under :ref:`control-center-privacy`. When switched off, new decisions
    are counted without a destination. Counters recorded before keep
    theirs until the retention period removes them or
    :literal:`http-guard:statistics-prune --all` deletes all counters.

.. confval:: statisticsDeriveDestinationKey
    :type: boolean
    :default: false

    Applies when :literal:`logging.hostMode` is :literal:`hash` and the
    key named by :literal:`logging.hostHmacKeyEnv` is not set. The decision
    log keeps no destination in that case. When switched on, the
    statistics keep a keyed pseudonym of each destination, with a key
    that is derived from the TYPO3 encryption key. When switched off, the
    statistics keep no destination either. Only the values
    :literal:`1`, :literal:`true`, :literal:`on` and :literal:`yes` switch
    it on.

.. confval:: statisticsRetentionDays
    :type: integer
    :default: 30

    Days after which counters are removed. Values from 1 to 730. A whole
    number outside this range is raised or lowered to it; any other value
    falls back to the default, also text such as :literal:`-5` or a
    number with more than nine digits. The module shows at most the last
    30 days. Counters that are kept longer can only be read from the
    table itself. With a retention period shorter than the selected
    period, every figure of a view covers only the retained hours; the
    view says so in a notice, and the chart marks the days before.

.. confval:: statisticsMaxRowsPerHour
    :type: integer
    :default: 500

    Rows of one hour that keep their destination, counted separately for
    allowed decisions and for all other decisions; rows without a
    destination do not count. Values from 50 to 20000, read like
    :literal:`statisticsRetentionDays`: a whole number outside the range is
    raised or lowered to it, any other value falls back to the default.
    See :ref:`control-center-size` for the size of the table that results.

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
    *   - The Destinations view only shows "No destination".
        - No destination is recorded. This is the default configuration:
          :literal:`logging.hostMode` is :literal:`hash` and no key is
          set. See :ref:`control-center-privacy`.
    *   - Destinations show identifiers instead of host names.
        - :literal:`logging.hostMode` is :literal:`hash`. See
          :ref:`control-center-privacy`.
    *   - Destinations show host names although :literal:`logging.hostMode`
          is :literal:`hash` or destinations are switched off.
        - They were recorded before the switch and stay until the retention
          period removes them. See :ref:`control-center-privacy`.
    *   - Many decisions appear as "Further destinations", or figures are
          lower than expected.
        - A limit was reached. See :ref:`control-center-limits` and look
          for the warnings of the statistics in the TYPO3 log.
    *   - An extension shows requests it does not send itself.
        - See the limits of the attribution under
          :ref:`control-center-attribution`.

For a single request, use the decision log and
:literal:`http-guard:policy-check` (:ref:`operations-diagnostics`). The
control center holds counters, not individual events.
