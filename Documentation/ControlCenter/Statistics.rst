.. _control-center-storage:

==============================
Recorded data and its settings
==============================

The guard counts its decisions in the table
:literal:`tx_nrhttpguard_decision_stat`. One row holds, for one hour, the
number of decisions with the same caller, destination, scheme, port, guard
mode, decision, reason code, profile and address class, and the exact time of
the first and the last of them.

.. _control-center-destinations:

Show where requests go
======================

By default the module does not show destinations. The guard hashes hosts
(:literal:`logging.hostMode` is :literal:`hash`), and without a key it stores
none at all, neither in the decision log nor in the statistics. There are three
ways to change this:

.. list-table:: Three ways to record destinations
    :header-rows: 1

    *   - Setting
        - The module shows
        - Suitable when
    *   - :literal:`logging.hostMode` is :literal:`plain` in the policy
        - Host names in clear text, in the decision log as well
        - Host names are no personal data on this installation, or the
          processing is documented.
    *   - :literal:`logging.hostHmacKeyEnv` names an environment variable that
          holds a key
        - Pseudonyms. They equal those in the decision log.
        - Log and module are to be compared without storing host names.
    *   - :literal:`statisticsDeriveDestinationKey` is switched on
        - Pseudonyms from a key that is derived from the TYPO3 encryption key.
          The decision log still holds no destination.
        - A pseudonym is enough and no key is to be managed.

Every PHP process needs the variable that :literal:`logging.hostHmacKeyEnv`
names. PHP-FPM passes a variable of the server on only when the configuration of
its pool contains a line such as
:literal:`env[HTTP_GUARD_KEY] = $HTTP_GUARD_KEY`; see :ref:`admin-setup-hmac`. A
process without the variable counts its requests without their destination. The
module checks this for the PHP process that shows it and lists a missing key
among the open points.

A pseudonym is a keyed HMAC-SHA256 value. It cannot be turned back into a host
name, but whoever holds the key can test a name: the search of the module does
this when a complete host name is entered. New pseudonyms do not match earlier
ones after a change of the key.

.. _control-center-privacy:

Privacy
=======

Not stored: URLs, paths, query strings, headers, bodies, credentials, resolved
IP addresses, and who visited the site or used the backend.

Two properties can still relate a row to a person:

*   **Host names** can be personal data, for example a subdomain for each
    customer or the address of a webhook that a user entered.
*   **Times** are exact to the second. When an hour holds a single decision
    for an extension and a destination, the row tells when exactly this
    request was sent, for example right after a form was submitted.

Pseudonyms are not anonymous either. Name the table, its exports and the
retention period where you document the processing of personal data. The
statistics hold more destinations than the decision log: they count allowed
decisions too, and no sampling or rate limit applies.

A counter keeps the form in which it was recorded. Host names in clear text
stay after a switch to pseudonyms or after
:literal:`statisticsRecordDestinations` was switched off, until the retention
period removes them. The module says so in a notice. To remove them at once,
run :literal:`http-guard:statistics-prune --all`. It deletes all counters.

.. _control-center-settings:

Extension settings
==================

The statistics are configured in the extension settings, not in the policy of
the guard: :guilabel:`System > Settings > Extension Configuration` on TYPO3
14.3, :guilabel:`Admin Tools > Settings > Extension Configuration` on TYPO3
13.4. They never influence a policy decision.

A switch is on with :literal:`1`, :literal:`true`, :literal:`on` or
:literal:`yes`, in upper or lower case. Every other value switches it off, so
that a typing error never records more than intended. A setting that is missing
has its default.

.. confval:: statisticsEnabled
    :name: control-center-statistics-enabled
    :type: boolean
    :default: false

    Record policy decisions. Nothing is recorded until this is switched on.
    When it is switched off again, the module still shows what was recorded
    before, and a running worker keeps recording until it is restarted.

.. confval:: statisticsRecordDestinations
    :name: control-center-statistics-record-destinations
    :type: boolean
    :default: true

    Record destinations in the form that :ref:`control-center-destinations`
    describes. When switched off, no destination is recorded in any form.

.. confval:: statisticsDeriveDestinationKey
    :name: control-center-statistics-derive-destination-key
    :type: boolean
    :default: false

    Record pseudonyms with a key derived from the TYPO3 encryption key. It
    applies when :literal:`logging.hostMode` is :literal:`hash` and the key of
    :literal:`logging.hostHmacKeyEnv` is not set.

.. confval:: statisticsRetentionDays
    :name: control-center-statistics-retention-days
    :type: integer
    :default: 30

    Days after which counters are removed, from 1 to 730. A whole number
    outside this range is raised or lowered to it, any other value falls back
    to the default. The module shows at most 30 days; older counters can only
    be read from the table.

.. confval:: statisticsMaxRowsPerHour
    :name: control-center-statistics-max-rows-per-hour
    :type: integer
    :default: 500

    Rows of one hour that keep their destination, from 50 to 20000: once for
    allowed decisions and once for all others. See
    :ref:`control-center-limits`.

.. _control-center-retention:

Remove expired counters
=======================

Run this command every day, with cron or with the Scheduler task
:guilabel:`Execute console commands`:

.. code-block:: bash
    :caption: Remove counters that are older than the retention period

    vendor/bin/typo3 http-guard:statistics-prune

Without it, expired counters are removed only while new ones are recorded, and
at most six hours of them per hour. That suffices for regular operation. After
the retention period was shortened from 30 days to one, it takes about six
days.

The command also removes counters that lie more than a day in the future. Such
counters come from a server whose clock was ahead. No view counts them, and
nothing else removes them.

.. list-table:: Options and results
    :header-rows: 1

    *   - Call
        - Meaning
    *   - :literal:`--days 7`
        - Use 7 days instead of the setting for this run, from 1 to 730.
    *   - :literal:`--all`
        - Remove every counter, the current hour included.
    *   - Exit code 0
        - Done. The command prints one line of JSON;
          :literal:`removedCounters` holds the number of removed rows.
    *   - Exit code 2
        - :literal:`--days` is no whole number from 1 to 730, or was combined
          with :literal:`--all`.
    *   - Exit code 3
        - The table could not be changed, for example because it does not exist
          yet.

Before the extension is removed or replaced by a version without the control
center, run the command with :literal:`--all`. Afterwards the database analyzer
offers to drop the table.

.. _control-center-limits:

Limits
======

Limits keep the table small when someone makes the site send requests to many
hosts. When one is reached, further decisions are counted without host name
and port as "Further destinations". The limits apply separately to allowed
decisions and to all others, so that many allowed requests cannot displace a
violation.

.. list-table:: Upper limits
    :header-rows: 1

    *   - Limit
        - Effect
    *   - 200 counters with a destination per process and kind
        - Further ones are summed up. From 400 counters on, new ones are not
          counted until the next write.
    *   - :literal:`statisticsMaxRowsPerHour` rows with a destination per hour
          and kind
        - Further ones are summed up. From twice this number on, new rows are
          not stored. Processes that write at the same moment do not see each
          other's new rows and can exceed the limit by these.
    *   - 20000 counters per view
        - A view reads requests that were sent anyway first, then blocked,
          then allowed ones, the largest counters first. If there are more,
          the view and the export say that the analysis was shortened.

.. _control-center-size:

Size of the table
-----------------

An hour holds at most four times :literal:`statisticsMaxRowsPerHour` rows. Only
processes that write at the same moment can exceed that. With the defaults this
is 1.44 million rows for 30 days; usual are a few rows per hour. Lower
:literal:`statisticsMaxRowsPerHour` or :literal:`statisticsRetentionDays` if the
table has to stay smaller.

.. _control-center-writes:

When counters are written
=========================

*   A process, that is one web request or one command, collects its counters in
    memory and writes them when it ends. A process that runs longer writes
    them every five minutes, with the next decision; a Messenger worker writes
    them between two messages as well. A process that is killed or exceeds its
    memory limit loses what it has not written. No log entry states that loss.
*   In the usual case a web request ends with one :literal:`UPDATE`. A new
    counter takes four statements.
*   Processes that add to the same counters at the same moment wait for each
    other for a short time. If the database ends a statement because of a
    deadlock, it is repeated once.
*   Counters are never written inside an open database transaction of the
    calling code. A process that ends with the transaction open loses them. The
    exception is a transaction that the code began with plain SQL: the driver
    :literal:`mysqli` does not report it, and SQLite does so only from PHP 8.4
    on.
*   A lock on the table, for example during a backup, delays the end of the
    request until the database grants the lock or gives up.
*   If a write fails, recording pauses for 15 minutes, which for a web request
    means until its end. One warning in the TYPO3 log names the exception class
    and the number of decisions that this write lost. Decisions taken during the
    pause are not counted, and no log entry states their number. A request never
    fails because of the statistics.
*   Decisions that could not be counted for another reason are reported with
    the warning "HTTP Guard decision statistics are incomplete" and their
    number.
