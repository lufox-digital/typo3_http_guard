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

The TYPO3 adapter counts decisions; the security core decides as before.

*   :php:`RecordingDecisionReporter` implements the core's
    :php:`DecisionReporterInterface`, passes every event unchanged to the
    existing decision log and then hands it to the recorder.
*   :php:`DecisionRecorder` counts in memory and writes once per process, which
    is one web request or one command-line run, in a shutdown function that it
    registers when it is created, or with the first decision after five minutes
    in a long-running process. A decision that is taken after the shutdown
    function ran is written at once, and decisions that the final write itself
    causes are written by up to two further writes. The recorder never throws.
    After a storage failure it pauses for 15 minutes and logs one warning. A
    worker that waits for messages takes no decision, so a listener stores its
    counters between two messages. The recorder logs the number of decisions it
    could not count: the first loss with the next write, later ones when the
    process ends.
*   Recording is off until an administrator switches on the extension setting
    :literal:`statisticsEnabled`. The counters can relate to persons, so an
    installation or an update must not start to store them by itself.
*   The store is one table of hourly counters. A counter is identified by
    caller, destination identifier, scheme, port, guard mode, decision,
    reason code, profile and address class. URLs, paths, headers, bodies,
    resolved addresses and correlation identifiers are not stored.
*   Connections of a connection profile (:ref:`adr-0019`) are counted in the
    same table, with the scheme and the profile that the policy names. They
    need no column of their own: the IDs of endpoint and connection profiles
    never coincide, and their schemes tell the two apart. The evaluations of
    :literal:`http-guard:policy-check` and
    :literal:`http-guard:connection-check` are not counted, because nothing
    is sent.
*   The destination identifier follows :literal:`logging.hostMode`. In
    :literal:`hash` mode without a configured key the decision log keeps
    no destination, and neither do the statistics. The extension setting
    :literal:`statisticsDeriveDestinationKey`, off by default, derives a
    key from the TYPO3 encryption key instead; the statistics then hold a
    pseudonym that the log does not hold. The statistics keep the
    destination of every decision, also of the allowed decisions that the
    log does not sample and of the denials beyond its rate limit. A
    counter keeps the form it was recorded in: host names recorded in
    clear text stay after a switch to :literal:`hash` until the retention
    period removes them. The module says so in a notice, and the prune
    command removes all counters with :literal:`--all`.
*   Every dimension is bounded. Allowed decisions are bounded separately from
    all other decisions, so that allowed requests cannot use up the room of
    decisions that failed the policy. Each of the two kinds has 200 counters
    with a destination per process and 400 in total between two writes, and a
    configurable number of rows with a destination per hour and twice that
    number in total. Counters without a destination do not use up the room of
    the counters with one. All counters share a retention period and the limit
    of 20000 counters per analysis. Beyond a bound, destination and port are
    dropped first, then the counter.
*   The caller is derived from the call stack at decision time. This is a
    heuristic with documented limits.
*   The recorder asks for the database connection only when it writes. TYPO3
    creates no connections while the :file:`ext_localconf.php` files and the
    TCA are loaded, and an extension can already send a request then.
*   The risk level is determined when a view is rendered, from the documented
    table of findings and levels (:ref:`control-center-risk`): the most
    serious finding decides. It is not stored.
*   The backend module only displays: it changes neither the policy nor a
    counter. The one thing it stores is the period a user has chosen, with the
    other module settings of that user. It is restricted to administrators,
    rendered on the server with Fluid, and loads neither JavaScript of its own
    nor external assets. The backend and Fluid packages stay optional.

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
*   **A risk score of added points:** many harmless requests would outweigh one
    serious finding, and nobody could tell from the number what to do.
*   **Dashboard widgets:** left for a follow-up; they would add a
    dependency on :literal:`typo3/cms-dashboard`.

.. _adr-0021-consequences:

Consequences
============

The figures count decisions, not requests, and are a lower bound: a killed
process loses its counters and counters beyond a bound are summarised or
dropped. The TYPO3 log states how many decisions a process lost, except
for a killed process, for decisions taken after a storage failure and for
a process whose recorder is only created after PHP ran its shutdown
functions. Requests that bypass the guard and requests in
:literal:`disabled` mode do not appear. The attribution can name the wrong
extension. The manual states these limits under
:ref:`control-center-scope`.

Installations need a database schema update for the new table, for example
with :literal:`vendor/bin/typo3 extension:setup`. If recording is on without the
table, it pauses for each process after one logged warning, so every web
request that causes a policy decision adds one warning to the TYPO3 log.

Each process that caused policy decisions ends with a few statements. One
counter that exists, the usual case of a web request, takes one
:literal:`UPDATE`. Otherwise each hour takes one lookup of the counters that
exist, one :literal:`UPDATE` for up to 50 of them, one :literal:`COUNT` if a
counter is new, and one :literal:`INSERT` for up to 50 new counters; a single
counter that turns out to be new costs the first :literal:`UPDATE` as well.
The process that stores the first counter of an hour then reads the oldest
stored hour and deletes at most six expired hours. New counters are inserted
in the order of their keys. A counter that another process created in the
meantime is added to instead. Nothing is written while the calling code has a
transaction open on that connection: the counters wait in memory, so that they
neither hold locks until that transaction ends nor can a failing statement
abort it. Doctrine knows only the transactions that were begun through it. PDO
also reports one that the code began with plain SQL: always on PostgreSQL, MySQL
and MariaDB, on SQLite from PHP 8.4 on. The driver :literal:`mysqli` does not
report it.

Two processes that change several rows can block each other if the database
locks these rows in a different order for each of them. MariaDB and MySQL find
the rows by the primary key, which always gives the order of the keys, and
SQLite lets only one process write at a time. PostgreSQL chooses for every
:literal:`UPDATE` and :literal:`DELETE` how it finds the rows. It often takes
them as they lie in the table, and every :literal:`UPDATE` changes that order. On
PostgreSQL a statement that adds to several counters or removes counters
therefore first locks them in the order of their keys: it begins with
:literal:`WITH locked AS (SELECT … FOR UPDATE)`. It is one statement, because a
transaction of the recorder could get in the way of one of the calling code. A
single counter, the usual case of a web request, needs no such lock.

If the database still ends a statement because of a deadlock and rolls it back,
the statement runs once more. A second deadlock is treated like any storage
failure: one warning, and recording pauses; the command
:literal:`http-guard:statistics-prune` ends with exit code 3. In trials with 16
processes and 6,400 writes each, eight statements ended that way in four trials
on MySQL 8.4.13 and six in two trials on MariaDB 12.3.4. After the repetition all
156,567 decisions of each trial were stored.

A lock on the table still delays the write and with it the end of the request
or, in a long-running process, the outbound request that triggered the write.
Output that PHP still buffers reaches the client only after the write, so a
client or proxy with a shorter timeout gives up on the request. The write sets
no lock timeout of its own, because that setting differs between databases and
would change the connection that the application shares.

Expired hours are removed by the command
:literal:`http-guard:statistics-prune` and, at most six at a time, by the
process that stores the first counter of an hour. A request never
runs a :literal:`DELETE` without a bound. With :literal:`--all` the
command removes every counter, for example host names that were recorded
in clear text before a switch to :literal:`hash`.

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
control, route token, rendering, export and a request that an extension sends
while its :file:`ext_localconf.php` is loaded. This suite has its own
configuration, :file:`Build/phpunit-backend.xml`. CI runs it on SQLite after
the unit suite, with every PHP and TYPO3 version of its matrix, and once each on
the MySQL and the PostgreSQL server of its runner. In one of the tests eight
processes add to the same counters. Another one shows on PostgreSQL that a
process which waits for a counter, to add to it or to remove it, holds none that
comes later in the order of the keys.

The same suite passed on local servers: MariaDB 10.11.14, MySQL 8.0.46 and
PostgreSQL 16.15. Load trials on these servers let many processes write into the
same hour without a pause, three times each: 48 processes 40 times with 50 of
4,000 counters, while another process removed 9,600 expired rows; 16 processes
20 times with 300 of 3,000 counters against a limit of 200 rows; and 24
processes 200 times with three of six counters. The first two stored about
287,000 decisions in each run and the third 42,789. No write failed. In one run
66 decisions were dropped because the hour was full. PostgreSQL ended no
statement because of a deadlock, MariaDB and MySQL two each. In a fourth trial
eight processes added to 30 of 500 counters at a time for ten seconds while
another one removed all counters 15 times. None of the 135 removals in three
runs on each server failed.

Without the lock in the order of the keys the first three trials had failed on
PostgreSQL. It ended up to 139 statements in a run, each only after the second
that the server waits before it looks for a deadlock, and up to 11,721 decisions
of a run were lost. The third trial did not finish within 280 seconds; with the
lock it takes 2 to 3 seconds. Earlier trials on PostgreSQL 16.15 and 17.11 had
recorded no deadlock.

Concurrent processes check the limit per hour without a lock. In the trial
against a limit of 200 the hour therefore ended with up to 2,339 rows instead of
at most 800. No test ran against a database cluster or under production load.

A micro-benchmark in the development container (PHP 8.3.6, 81 packages)
measured 5 to 7 microseconds for recording one decision at call stack
depths of 9 and 44 frames. Writing 200 new counters took about 2
milliseconds on SQLite in memory and about 9 on the local PostgreSQL;
with one statement per counter it took about 17 and 60. Adding to 200
existing counters took about 7 milliseconds on SQLite, as long as with
single statements, and about 10 instead of 27 on PostgreSQL. Adding to
one existing counter, the usual case of a web request, became slower,
because it uses the statement that also serves several counters: about
0.09 milliseconds instead of 0.04 on SQLite and about 0.4 instead of 0.14
on PostgreSQL. The lock on PostgreSQL was added later and takes about 2
milliseconds more for 200 counters and about 0.3 for three. Removing one
million counters at once takes 4.5 seconds with it instead of 0.5, removing
six hours with 500 counters each about 20 milliseconds instead of 15. The
PostgreSQL server ran on the same machine without synchronous disk writes. These
are not production figures.

.. _adr-0021-reassessment-trigger:

Reconsideration trigger
=======================

Reconsider this decision when single requests must be traceable in the
backend, when a second consumer needs the caller in the core's decision
event, or when the write batch at the end of a process becomes measurable
in production.
