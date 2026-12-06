.. _adr-0021:

=======================================================================
ADR-0021: Aggregated decision statistics for the backend control center
=======================================================================

:Status: Proposed
:Date: 2026-12-06
:Relation: Supplements ADR-0012 and ADR-0015.

.. _adr-0021-context:

Context
=======

Operators want to see which extensions cause outbound requests, where the
requests go and which of them fail the policy. The decision log from
:ref:`adr-0012` does not answer this: allowed decisions are sampled,
denials are rate limited, an event does not name the calling extension and
a log is not queryable from the backend.

Whatever answers the question runs on the path of every outbound request.
It must not change a policy decision, must not make a request fail, must
not grow without bound and must not store more about a request than the
decision log is allowed to. The security core in
:file:`Classes/HttpGuard` stays free of TYPO3 code (:ref:`adr-0015`).

.. _adr-0021-decision:

Decision
========

The TYPO3 adapter counts decisions; the security core is not changed.

*   :php:`RecordingDecisionReporter` implements the core's
    :php:`DecisionReporterInterface`, passes every event unchanged to the
    existing decision log and then hands it to the recorder.
*   :php:`DecisionRecorder` counts in memory and writes once per
    process, which is one web request or one command-line run, in a
    shutdown function, or with the first decision after five minutes in a
    long-running process. It never throws. After the first storage failure
    it stops for the rest of the process and logs one warning.
*   The store is one table of hourly counters. A counter is identified by
    caller, destination identifier, scheme, port, guard mode, decision,
    reason code, endpoint profile and address class. URLs, paths, headers,
    bodies, resolved addresses and correlation identifiers are not stored.
*   The destination identifier follows :literal:`logging.hostMode`. In
    :literal:`hash` mode without a configured key, the key is derived from
    the TYPO3 encryption key instead of dropping the destination.
*   Every dimension is bounded: 200 counters with a destination per process
    and 400 in total between two writes, a configurable number of rows per
    hour, a retention period, and 20000 counters per analysis. Beyond a
    bound, destination and port are dropped first, then the counter.
*   The caller is derived from the call stack at decision time. This is a
    heuristic with documented limits.
*   The risk indicator is computed when a view is rendered, from fixed,
    documented weights. It is not stored.
*   The backend module is read-only, restricted to administrators, rendered
    on the server with Fluid, and loads neither JavaScript of its own nor
    external assets. The backend and Fluid packages stay optional.

.. _adr-0021-alternatives:

Alternatives considered
=======================

*   **Evaluate the decision log:** sampled and rate limited by design, not
    queryable, and without the caller.
*   **Store one row per decision:** grows with traffic, needs a write for
    each decision and keeps more detail than an overview needs.
*   **Write to the database with every decision:** puts database I/O and
    its failures on the request path.
*   **Add the caller to the core's decision event:** the package lookup is
    TYPO3-specific, and the event is a public contract of the core.
*   **Count in a cache backend:** not durable, cleared with the caches, and
    not available in every installation in a form that can be queried.
*   **Detect unguarded connections:** code that bypasses the guarded
    clients produces no decision. Finding it needs static analysis or
    network monitoring, which this extension does not do.
*   **Dashboard widgets:** left for a follow-up; they would add a
    dependency on :literal:`typo3/cms-dashboard`.

.. _adr-0021-consequences:

Consequences
============

The figures count decisions, not requests, and are a lower bound: a killed
process loses its counters and counters beyond a bound are summarised or
dropped. Requests that bypass the guard and requests in
:literal:`disabled` mode do not appear. The attribution can name the wrong
extension. The manual states these limits under
:ref:`control-center-scope`.

Installations need a database schema update for the new table. Until then
recording pauses for each process after one logged warning, so every web
request that causes a policy decision adds one warning to the TYPO3 log.

Each process that made outbound requests ends with a small batch of
statements: one :literal:`UPDATE` per counter, one :literal:`INSERT` for
each counter that is new, and one :literal:`COUNT` for each hour that
receives a new counter. The statements are not wrapped in a transaction,
so concurrent processes cannot deadlock on the order of their rows. For
the same reason nothing is written while the calling code has a
transaction open on that connection: the counters wait in memory, so
that they neither hold locks until that transaction ends nor can a
failing statement abort it.

.. _adr-0021-verification:

Sources and evidence
====================

The implementation is in :file:`Classes/Statistics/`,
:file:`Classes/Analysis/`, :file:`Classes/Backend/` and
:file:`Classes/Command/StatisticsPruneCommand.php`, the table in
:file:`ext_tables.sql`.

Unit tests are in :file:`Tests/Unit/Statistics/`,
:file:`Tests/Unit/Analysis/` and :file:`Tests/Unit/Backend/`. They use the
Core query builder on an in-memory SQLite database created from
:file:`ext_tables.sql`. :file:`Tests/Functional/Backend/` boots a TYPO3
instance and exercises the service wiring, module registration, access
control, route token, rendering and export; this suite has its own
configuration, :file:`Build/phpunit-backend.xml`, and is not part of the CI
workflows. No test ran against MySQL, MariaDB or PostgreSQL.

A micro-benchmark in the development container (PHP 8.3.6, 81 packages,
SQLite in memory) measured 5 to 7 microseconds for recording one decision
at call stack depths of 9 and 44 frames, and 16 to 20 milliseconds for
writing 200 new counters. These are not production figures.

.. _adr-0021-reassessment-trigger:

Reconsideration trigger
=======================

Reconsider this decision when single requests must be traceable in the
backend, when a second consumer needs the caller in the core's decision
event, or when the write batch at the end of a process becomes measurable
in production.
