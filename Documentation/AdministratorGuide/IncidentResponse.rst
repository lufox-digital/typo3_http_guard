.. _admin-incident:

===========================================
Incident response: a sudden rise in denials
===========================================

A sudden rise in denied outbound requests has one of two causes: an
attacker tries to abuse the server for requests to internal systems
(SSRF), or a change broke a legitimate integration. This runbook helps
to tell the two apart quickly and to react without giving up the
protection. Adapt it to the organization's incident process.

.. _admin-incident-facts:

Step 1: get the facts
=====================

Extract the events and look at reason codes, time and targets. The
commands are explained in :ref:`admin-auditing-analysis`. They read the
separate log file from :ref:`admin-auditing-routing`. If it is not set up,
read :file:`var/log/typo3_*.log` instead: TYPO3 writes denials there by
default. In a classic installation, replace :file:`var/log/` with
:file:`typo3temp/var/log/`.

.. code-block:: bash
    :caption: Denials by reason code, by hour and by address class

    sed -n 's/^.*Outbound HTTP policy decision - //p' var/log/typo3_http_guard_*.log > events.jsonl

    jq -r 'select(.decision == "deny") | .reasonCode' events.jsonl | sort | uniq -c | sort -rn

    jq -r 'select(.decision == "deny") | .time[0:13]' events.jsonl | sort | uniq -c

    jq -r 'select(.decision == "deny") | [(.addressClass // "-"), (.resolverSource // "-"), (.host // "-")] | @tsv' events.jsonl \
        | sort | uniq -c | sort -rn | head -20

Also note:

*   the time of the first denial of the series,
*   the last deployments, policy changes, DNS changes and
    infrastructure changes before that time,
*   the output of :literal:`http-guard:doctor` and
    :literal:`http-guard:config-check` on an affected server.

.. _admin-incident-classify:

Step 2: classify
================

.. list-table:: Signs of a regression and of an attack
    :header-rows: 1
    :widths: 50 50

    * - Rather a broken integration
      - Rather an attack or a scan
    * - The series starts right after a deployment or an infrastructure
        change.
      - No change preceded the series.
    * - One host or one profile is affected.
      - Many different hosts or addresses are affected.
    * - Reason codes :literal:`grant_invalid`,
        :literal:`endpoint_mismatch`,
        :literal:`resolution_unverified`,
        :literal:`proxy_unsupported`,
        :literal:`transport_unsupported`,
        :literal:`configuration_invalid`.
      - Reason codes :literal:`address_forbidden`,
        :literal:`invalid_target`, :literal:`scheme_forbidden`,
        :literal:`redirect_forbidden`; for a connection profile also
        :literal:`endpoint_mismatch`.
    * - The target is a known internal system.
      - Address classes :literal:`metadata_hard_deny`,
        :literal:`platform_hard_deny`, :literal:`loopback`,
        :literal:`link_local` or :literal:`private_ipv4`;
        :literal:`resolverSource` is :literal:`literal`.
    * - The rate follows the normal use of a function.
      - The rate follows requests of single clients in the web server
        log.

The signs are indications, not proof. A new deployment can also contain
a new vulnerability, and a broken integration can produce
:literal:`address_forbidden`.

The metadata check of a release pipeline (see
:ref:`developer-testing-pipeline`) logs
:literal:`metadata_hard_deny` with :literal:`resolverSource`
:literal:`literal` at every deployment. Compare such events with the times of
the deployments before treating them as an attack.

.. list-table:: First measure by reason code
    :header-rows: 1
    :widths: 35 65

    * - Dominant reason code
      - First measure
    * - :literal:`grant_invalid`
      - Check :literal:`expiresAt` of the profile and the profile ID in the
        service configuration. The message of the exception in the TYPO3 log
        names an expired or missing profile, and events name an expired one in
        :literal:`profileId`. Renew the profile only after its review. After a
        renewal, workers that still run with the old policy keep producing
        this code until they are restarted; find them by their
        :literal:`policyRevision`.
    * - :literal:`resolution_unverified`
      - Check the name servers from the PHP host and
        :file:`/etc/resolv.conf`. A failure of DNS affects all host
        names at once.
    * - :literal:`proxy_unsupported`
      - Find the source: a proxy variable in the environment of PHP-FPM
        or of the command line, TYPO3's :literal:`HTTP.proxy` setting or
        a :literal:`proxy` request option in the code.
        :literal:`http-guard:doctor` lists only the variables of its own
        command-line process; check the PHP-FPM pool separately. Under
        plain CGI, and with a version up to 0.1.5 also under the PHP-FPM
        releases named in :ref:`admin-pitfalls-network`, a client's
        :literal:`Proxy` request header causes the same denial.
    * - :literal:`configuration_invalid`,
        :literal:`transport_unsupported`
      - Read the message in the TYPO3 log and run
        :literal:`http-guard:doctor`: they name the cause of
        :literal:`configuration_invalid`. If this command does not start
        either, an extension sends a request too early;
        :ref:`developer-troubleshooting-configuration-invalid` shows how to find
        it. Compare the installed versions and the policy with the last working
        release; roll back the change.
    * - :literal:`endpoint_mismatch`
      - For an HTTP request: the target system moved or the code calls
        another origin or method. Compare with the profile. For a connection
        profile (:literal:`scheme` neither :literal:`http` nor
        :literal:`https`) with :literal:`addressClass` :literal:`unknown`:
        an SSH server showed a host key that is not pinned, an FTP server
        named another address or port for the data connection, or the code
        uses the wrong client type. In the first two cases treat the event as
        a possible attack until the operator of the server confirms the
        change through a second channel; do not pin the new key before.
    * - :literal:`address_forbidden`, :literal:`invalid_target`,
        :literal:`scheme_forbidden`, :literal:`redirect_forbidden`
      - Treat as a possible attack until a legitimate caller is
        identified.

An expired or unknown profile does not always produce an event.
:php:`forEndpoint()` throws :literal:`grant_invalid` without writing one
for an unknown profile in every mode and for an expired profile in
:literal:`enforce` mode. With the service configuration from
:ref:`developer-first-integration` this happens at the first request of the
service, which logs the reason code itself. Without the line
:literal:`lazy` of that example it happens when TYPO3 creates the service:
every page that needs the service then fails, even if it sends no request.
Only bound HTTP clients created before the expiry, typically in long-running
workers, write an event with this code; for an expired connection profile
every attempt writes one. Watch the TYPO3 log for
:literal:`grant_invalid` as well, and check :literal:`expiresAt` before it
is reached; see :ref:`admin-setup-after`.

.. _admin-incident-attack:

Step 3a: contain a suspected attack
===================================

The denied requests were not sent to the denied target. Three codes need a
closer look. With :literal:`endpoint_mismatch` for a connection profile, the
guard may already have been connected: it compares an SSH host key after the key
exchange and before the login, and the address and port of an FTP data
connection after the login. With :literal:`redirect_forbidden`, either the
original request was sent and answered and only the redirect was not followed,
or the request was refused before it was sent because its
:literal:`allow_redirects` option is invalid or exceeds
:literal:`redirects.max`; the event does not show which.
:literal:`transport_unsupported` can be raised after a response when the
connected address does not match the checked addresses. The task is to find the
function that accepts the attacker's input, because the same function may reach
permitted targets or use an unguarded path.

1.  Keep the mode :literal:`enforce`. Do not change the policy.
2.  Secure the evidence: copy the decision log, the TYPO3 log and the
    web server log of the period before rotation deletes them.
3.  Find the entry point. The log line of TYPO3's file writer contains
    a request ID that is identical for all log entries of one PHP
    request. Compare the times of the events with the web server log:
    which URLs were requested in the same seconds, and by which client?
    Typical candidates are functions that fetch a URL from user input,
    for example imports, feeds, link checks, previews or webhooks. While
    the requests continue, let TYPO3 add the calling code to the events;
    see :ref:`admin-auditing-caller`.
4.  Disable or restrict that function until it is corrected.
5.  Check what else the client did: allowed decisions in the same
    period, if they were sampled, and requests to other functions.
6.  Check the unguarded paths of the affected function; see
    :ref:`admin-pitfalls-coverage`.
7.  Report the incident according to the organization's rules. If the behavior
    points to a vulnerability in HTTP Guard itself, report it privately
    through `GitHub private vulnerability reporting
    <https://github.com/lufox-digital/typo3_http_guard/security/advisories/new>`_,
    not in a public issue. The repository's :file:`SECURITY.md` describes the
    procedure; :ref:`developer-troubleshooting-report` lists what a report
    should contain.

.. _admin-incident-regression:

Step 3b: repair a broken integration
====================================

1.  Identify the change that preceded the series and roll it back, or
    correct it: the policy, the extension version, the dependency lock,
    DNS or the environment.
2.  For an expired profile, review the integration and set a new
    :literal:`expiresAt`.
3.  For a moved target, correct :literal:`origin`,
    :literal:`allowedCidrs` and :literal:`resolver.staticHosts`
    together.
4.  Run :literal:`http-guard:config-check`,
    :literal:`http-guard:policy-check` and, for a connection profile,
    :literal:`http-guard:connection-check`, then restart PHP-FPM and all
    workers.
5.  Verify with a real request.

.. warning::
    :literal:`disabled` removes the evaluation and the events, and
    :literal:`observe` stops blocking. Both leave the server unprotected
    while the cause is unknown. Prefer rolling back the change. If an
    unprotected mode is unavoidable, use :literal:`observe` so that
    events are still written, limit the period and record the decision.
    Neither mode helps when an invalid policy, a foreign class in place of the
    request factory or a handler that is not callable stops TYPO3 with
    :literal:`configuration_invalid`: these causes stop it in every mode. A
    request that an extension sends too early stops TYPO3 only in
    :literal:`enforce` mode. In the other modes TYPO3 starts, but this request
    goes out without the guard: correct the extension, then switch back; see
    :ref:`developer-troubleshooting-configuration-invalid`.

.. _admin-incident-avoid:

What not to do
==============

*   Do not widen :literal:`allowedCidrs` or add a profile for a target
    that nobody can explain.
*   Do not switch off TLS verification to make an integration work
    again.
*   Do not delete or truncate the logs to regain disk space before they
    are secured.
*   Do not rely on the absence of events as proof that nothing happened:
    events are rate limited and unguarded paths write none.

.. _admin-incident-followup:

Step 4: follow up
=================

*   Record the cause, the time line and the measures.
*   Add a test for the corrected function; see
    :ref:`developer-testing`.
*   Adjust the alert threshold if the alert came too late or too often.
*   Update the inventory and the profiles; see
    :ref:`admin-setup-inventory`.
*   Check whether network measures would have limited the incident
    independently of HTTP Guard.
