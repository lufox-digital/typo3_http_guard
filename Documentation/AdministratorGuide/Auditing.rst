.. _admin-auditing:

=============================
Auditing with decision events
=============================

HTTP Guard logs its decisions about outbound requests as decision events:
denials up to a limit per minute, allowed requests only as the sample that
you configure. This chapter shows how to collect these events, how to
correlate hashed host names, how to answer typical audit questions with
standard tools and what the data cannot prove. The field reference is
:ref:`operations-events`. All commands were executed against log files
that HTTP Guard wrote; :ref:`admin-guide` names the versions.

For an overview without a command line, use the :ref:`control-center`: it counts
every decision by hour, extension and destination, but keeps no single event.

.. contents:: On this page
    :local:

.. _admin-auditing-routing:

Collecting the events
=====================

Events go to TYPO3's logging framework under the component
:literal:`Netresearch.HttpGuard`. Denials have the level
:literal:`warning`, allowed decisions the level :literal:`info`.

With TYPO3's default log configuration, warnings are written to
:file:`var/log/typo3_<hash>.log` together with all other TYPO3 messages.
Allowed decisions are discarded there, because the default writer starts
at the level :literal:`warning`.

These paths are those of a Composer project. A classic installation
writes its log files to :file:`typo3temp/var/log/` instead of
:file:`var/log/` and usually starts TYPO3 commands with
:literal:`php typo3/sysext/core/bin/typo3` instead of
:literal:`vendor/bin/typo3`; adapt the commands of this chapter.

The following configuration writes all decision events to their own
file. Add it to :file:`config/system/additional.php`, in a classic
installation to :file:`typo3conf/system/additional.php`. If the file
already exists, add it without the lines :literal:`<?php` and
:php:`declare(strict_types=1);`; see :ref:`configuration`.

.. literalinclude:: _LogRouting.php
    :language: php
    :caption: Route decision events to var/log/typo3_http_guard_<hash>.log

Allowed decisions appear only when
:literal:`logging.allowedSampleRate` is greater than zero. Any other
TYPO3 log writer can be used in the same way, for example a syslog
writer that feeds a central log system. On installations with several
servers, collect the events centrally: each server only knows its own
requests.

To send the events to a log server over HTTP, prefer a file writer and a log
shipper that reads the file. With a log writer that sends its records itself,
each entry waits for the answer of the log server: without short time limits, a
log server that does not answer can stop the website. Such a writer is also a
client like any other, so the policy judges its requests. An ordinary client
reaches no internal log server in :literal:`enforce` mode; the writer needs a
bound client, or a protocol that does not use HTTP. When the policy refuses the
log server, only a second log writer, for example a file, can show it: the guard
logs one such refusal per minute. :ref:`api-nested-requests-send` shows a writer
and the limits to set. Check the address with :literal:`http-guard:policy-check`
first.

The web server user and the command line user must both be able to write the
log file, also when a command or the log rotation creates the file first. If
TYPO3 cannot open the file, the guard decides as before, but the event is lost;
with the next event TYPO3 tries again. No command reports this. Check the log
after every change of its configuration: trigger a denied request through the
website and find its event; see :ref:`developer-testing-staging`. Versions up to
0.1.5 stop TYPO3 instead; see :ref:`security-versions`.

.. _admin-auditing-hosts:

Correlating hashed host names
=============================

With :literal:`logging.hostMode` :literal:`hash`, the :literal:`host`
field contains the HMAC-SHA256 of the canonical host name, keyed with
the value of the environment variable from
:literal:`logging.hostHmacKeyEnv`. The same host always yields the same
value, so events can be grouped without storing the name.

To find out whether an event belongs to a known host, compute the value
for that host with the same key. Load the key from the secret store into
the shell first and export it. :literal:`read -rs` waits for the key and
neither shows it nor writes it to the shell history:

.. code-block:: bash
    :caption: Load the key into the shell

    read -rs HTTP_GUARD_LOG_HMAC_KEY && export HTTP_GUARD_LOG_HMAC_KEY

Then compute the hash:

.. code-block:: bash
    :caption: Compute the hash of a known host name

    printf '%s' 'erp.internal.example' | openssl dgst -sha256 -hmac "${HTTP_GUARD_LOG_HMAC_KEY:?is not set}"

    php -r 'echo hash_hmac("sha256", "erp.internal.example", getenv("HTTP_GUARD_LOG_HMAC_KEY") ?: throw new RuntimeException("HTTP_GUARD_LOG_HMAC_KEY is not set")), PHP_EOL;'

Both hash commands stop with an error if the variable is empty or not
set. Without this check they would print a hash computed with an empty key.
The extension never logs such a value, because without a key it writes no
:literal:`host` field, so the result would match no event. The
:literal:`openssl` variant passes the key as a command-line argument,
which other users of the machine can see in the process list while it
runs; on a shared machine use the PHP variant.

Use the canonical form of the host: lower case, without a trailing dot
and, for IPv6, without square brackets. :literal:`EXAMPLE.org.` is
hashed as :literal:`example.org`, an IP address as its canonical text.
The port is not part of the hash; it is a separate field.

*   Anyone who knows the key can test guesses of host names against the
    log. Protect the key like a credential.
*   A new key produces new values. Keep the old key as long as old
    events must be correlated.
*   Without a readable key the events contain no :literal:`host` field.
    The key is read from the environment of the PHP process, not from
    values that the web server passes with each request; see
    :ref:`admin-setup-hmac`. Check an event from a real web request
    after every change of the web server or PHP-FPM configuration.

.. _admin-auditing-analysis:

Answering audit questions
=========================

The examples read the file from the routing example. The first command
extracts the JSON data of each event; the others reuse it.

.. code-block:: bash
    :caption: Extract the event data as JSON lines

    sed -n 's/^.*Outbound HTTP policy decision - //p' var/log/typo3_http_guard_*.log > events.jsonl

.. code-block:: bash
    :caption: How many decisions of each kind were made?

    jq -r '[.decision, (.reasonCode // "-"), (.profileId // "-")] | @tsv' events.jsonl \
        | sort | uniq -c | sort -rn

.. code-block:: bash
    :caption: Which hosts were denied most often, and why?

    jq -r 'select(.decision != "allow" and .host != null) | [.host, .reasonCode] | @tsv' events.jsonl \
        | sort | uniq -c | sort -rn | head

For a refused redirect the host is the server that sent it, not the target of
the redirect. In versions up to 0.2.0, events of HTTP requests about redirects,
request options, a proxy and the transport carry no host and are missing from
this list; see :ref:`operations-events-missing`.

.. code-block:: bash
    :caption: How many denials occurred per hour?

    jq -r 'select(.decision == "deny") | .time[0:13]' events.jsonl | sort | uniq -c

.. code-block:: bash
    :caption: Did anything try to reach a cloud metadata address?

    jq -c 'select(.addressClass == "metadata_hard_deny" or .addressClass == "platform_hard_deny")
        | {time, decision, reasonCode, addressClass, host, port}' events.jsonl

The two address classes cover the metadata addresses
:literal:`169.254.169.254`, :literal:`fd00:ec2::254` and
:literal:`100.100.100.200` and the platform address
:literal:`168.63.129.16`; see :ref:`operations-events-address-classes`.
The query does not find every attempt:

*   A host name with several addresses is logged with the address class
    :literal:`mixed` when a metadata address stands beside an address of
    another class.
*   In :literal:`enforce` mode a redirect that leads from a
    RequestFactory request to a metadata address is refused with
    :literal:`redirect_forbidden`, like every redirect to another
    origin, before the target is evaluated. The event names the server
    that sent the redirect and has the address class :literal:`unknown`.
*   A bound client does not follow redirects: it returns the redirect
    response to the calling code. If the code requests the redirect target
    through the same client, the request is denied with
    :literal:`endpoint_mismatch` before the target is resolved. The
    event carries the host and the address class :literal:`unknown`.

The following query lists these events. For
:literal:`redirect_forbidden` the log does not show whether a
metadata address was involved. For :literal:`endpoint_mismatch` compare the
host with the metadata addresses, also in the form
:literal:`::ffff:169.254.169.254`, hashed as described in
:ref:`admin-auditing-hosts`. Review the events separately.

.. code-block:: bash
    :caption: Denials with mixed address classes, refused redirects and profile mismatches

    jq -c 'select(.addressClass == "mixed" or .reasonCode == "redirect_forbidden"
            or .reasonCode == "endpoint_mismatch")
        | {time, decision, reasonCode, addressClass, host, port}' events.jsonl

.. code-block:: bash
    :caption: Which endpoint profiles are in use?

    jq -r 'select(.decision == "allow" and .profileId != null) | .profileId' events.jsonl \
        | sort | uniq -c | sort -rn

Without :literal:`jq`, simple counts work on the log file directly:

.. code-block:: bash
    :caption: Counts with grep and awk

    grep -c '"decision":"deny"' var/log/typo3_http_guard_*.log

    grep -o '"reasonCode":"[a-z_]*"' var/log/typo3_http_guard_*.log | sort | uniq -c | sort -rn

    awk -F'[][]' '/Netresearch.HttpGuard/ { count[$2]++ } END { for (level in count) print count[level], level }' \
        var/log/typo3_http_guard_*.log

For alerting, count events with :literal:`"decision":"deny"` per time
interval in the log system and alert on a threshold that fits the
installation. Events with :literal:`metadata_hard_deny` or
:literal:`platform_hard_deny` deserve an alert of their own: no
legitimate TYPO3 function requests these addresses. Such an alert does
not cover the cases described above; they are only part of the count of
denials.

A run of :literal:`http-guard:policy-check` logs the same event as a real
request, without a marker; see :ref:`operations-cli-policy-check`. The metadata
check of the release pipeline in :ref:`developer-testing-pipeline` therefore
logs :literal:`metadata_hard_deny` at every deployment if the pipeline writes
to the monitored log. Exclude these runs from the alerts by the time of
the deployment, or run the checks where their log does not feed the
alerts.

.. _admin-auditing-caller:

Finding the calling code
========================

An event names neither the extension nor the class that sent the request.
While you analyze denials, TYPO3 can add the call stack to them. Append
these lines to :file:`config/system/additional.php`; if the file already
exists, without the lines :literal:`<?php` and
:php:`declare(strict_types=1);`:

.. literalinclude:: _CallStack.php
    :language: php
    :caption: config/system/additional.php: call stack for denials

The following command then lists the denials under the current policy: the
number of events, the decision, the reason code, the host, the port and the
first file outside HTTP Guard, Guzzle and TYPO3's HTTP classes:

.. literalinclude:: _ListDenials.sh
    :language: bash
    :caption: Which code sent the denied requests?

It reads TYPO3's default log and the separate file from
:ref:`admin-auditing-routing`. :ref:`admin-setup-evaluate` shows an example
result. A run of :literal:`http-guard:policy-check` appears with a file of
the Symfony Console.

With the call stack, one event takes several kilobytes. Remove the lines
after the analysis.

.. _admin-auditing-revision:

Verifying the active policy
===========================

Every event and the successful output of :literal:`doctor`,
:literal:`config-check`, :literal:`policy-check` and
:literal:`connection-check` carry the :literal:`policyRevision`. All servers
and workers of one release must report the same value.

.. code-block:: bash
    :caption: Revisions seen in the events and on this server

    jq -r '.policyRevision' events.jsonl | sort | uniq -c

    vendor/bin/typo3 http-guard:config-check | jq -r '.policyRevision'

Events from before the deployment still carry the old revision; compare only
the later ones. More than one revision then means that a server was not
updated, that a long-running worker still holds the old policy, or that the
servers do not use the same policy file. Restart a server or worker that
reports an old revision. If two servers still report different revisions after
a restart, compare their policy files: the order of the fields within an
endpoint profile and the spelling of :literal:`expiresAt` change the revision;
see :ref:`configuration-schema`. The revision changes with every change of the
policy and with every change of the address rules that ship with the
extension.

.. _admin-auditing-retention:

Retention and data protection
=============================

A decision event contains the time, the decision, the reason, the
profile ID, the policy revision, the address class, the scheme, the port
and, depending on the configuration, a hashed or clear host name. It
contains no URL path, no query, no headers, no body, no credentials, no
resolved IP address and no information about the visitor or backend
user who triggered the request.

*   TYPO3's file writer adds its own request ID to each line. It groups
    the events of one PHP request, but is not linked to a person by
    HTTP Guard.
*   Host names can be sensitive, for example names of internal systems
    or of business partners. This is the reason for the default
    :literal:`hash`.
*   Define the retention period with the organization's logging policy.
    HTTP Guard neither rotates nor deletes log files; configure rotation
    in the log system or the operating system.
*   Restrict read access to the log files and the HMAC key.

.. _admin-auditing-limits:

What the data cannot prove
==========================

*   **Not every request appears.** Allowed decisions are sampled, other
    events are rate limited per PHP process, and a log writer that fails
    while writing loses events without affecting the decision.
*   **Only guarded paths appear.** Connections that bypass TYPO3's HTTP
    client leave no event; see :ref:`security-coverage`.
*   :literal:`allow` **is not success.** It states that the policy
    permitted the attempt, not that the target answered.
*   **No caller.** An event does not name the extension, class or user
    that sent the request. For an analysis, TYPO3 can add the calling
    code; see :ref:`admin-auditing-caller`. The :ref:`control-center` derives
    the extension from the call stack.
*   **No complete totals.** Because of the sample and the rate limit, the number
    of log entries is not the number of decisions. The control center applies
    neither, but its figures are a lower bound too; see
    :ref:`control-center-scope`.
*   **No tamper protection.** The events are ordinary log entries.
    Forward them to a system with its own integrity protection if audit
    requirements demand it.
