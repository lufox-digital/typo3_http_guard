.. _operations-logging:
.. _operations-events:

========================
Decision event reference
========================

A decision event is the record that HTTP Guard writes when it evaluates
an outbound request or a connection of a :ref:`connection profile
<connections>`. Events are sent to TYPO3's logging framework with
the component :literal:`Netresearch.HttpGuard` and the message
:literal:`Outbound HTTP policy decision`. The fields below form the data
of the log record. This page describes event version 1. How to route,
analyze and retain the events is described in :ref:`admin-auditing`.

.. _operations-events-example:

Examples
========

The examples are real events, written by TYPO3's :php:`FileWriter`. The
writer adds the timestamp, the log level, TYPO3's request ID and the
component in front of the JSON data. The request ID in the first example is
a placeholder.

.. code-block:: text
    :caption: A denied request to a metadata address (one line)

    Sun, 06 Dec 2026 00:27:36 +0000 [WARNING] request="a1b2c3d4e5f67" component="Netresearch.HttpGuard": Outbound HTTP policy decision - {"version":1,"time":"2026-12-06T00:27:36.442+00:00","mode":"enforce","decision":"deny","reasonCode":"address_forbidden","profileId":null,"policyRevision":"0aee8c94190a539cb3abbaf2abd709df4fbe295982ccda656f6bb45b5b301cb2","addressClass":"metadata_hard_deny","scheme":"http","port":80,"resolverSource":"literal","correlationId":"359d4f961607fdb56801950c","host":"771750c67029a57d87d07506f4beb75b47e375adc18acaf903aa8e317db070a1"}

.. code-block:: json
    :caption: Data of an allowed request of a bound client

    {"version":1,"time":"2026-12-06T00:27:36.446+00:00","mode":"enforce","decision":"allow","reasonCode":null,"profileId":"erp-orders","policyRevision":"0aee8c94190a539cb3abbaf2abd709df4fbe295982ccda656f6bb45b5b301cb2","addressClass":"loopback","scheme":"http","port":18081,"resolverSource":"static","correlationId":"dd66854a7280b420bb8a84c4","host":"36f38db715bb2661e6d87c28c4dff63aedd5741399a231b13b14b2b811530147"}

.. _operations-events-fields:

Fields
======

.. list-table:: Fields of a decision event, version 1
    :header-rows: 1
    :widths: 22 18 60

    * - Field
      - Type
      - Meaning
    * - :literal:`version`
      - integer
      - Version of the event format, currently :literal:`1`.
    * - :literal:`time`
      - string
      - Time of the decision with milliseconds and UTC offset.
    * - :literal:`mode`
      - string
      - :literal:`enforce`, :literal:`observe` or :literal:`disabled`.
    * - :literal:`decision`
      - string
      - :literal:`allow`, :literal:`deny`, :literal:`would_deny` or
        :literal:`unverifiable`.
    * - :literal:`reasonCode`
      - string or null
      - :literal:`null` for :literal:`allow`, otherwise a code from
        :ref:`operations-reasons`.
    * - :literal:`profileId`
      - string or null
      - ID of the endpoint profile of a bound client or of the connection
        profile, :literal:`null` for ordinary requests and Public Fetch.
    * - :literal:`policyRevision`
      - string
      - Revision of the policy that made the decision.
    * - :literal:`addressClass`
      - string
      - Class of all addresses of the target: :literal:`mixed` when they
        belong to several classes, :literal:`unknown` when no address was
        classified.
    * - :literal:`scheme`
      - string or null
      - :literal:`http` or :literal:`https`; for a connection the scheme of
        its profile, for example :literal:`ftpes` or :literal:`ssh`.
    * - :literal:`port`
      - integer or null
      - Target port, including default ports.
    * - :literal:`resolverSource`
      - string
      - :literal:`literal` for an IP address in the URL,
        :literal:`static` for a :literal:`resolver.staticHosts` entry,
        :literal:`dns` for a DNS answer, :literal:`none` when nothing
        was resolved.
    * - :literal:`correlationId`
      - string
      - Random identifier that all events of one request share, for example
        its :literal:`allow` and the later refusal of its redirect, and
        likewise all events of one file transfer operation or one socket
        call. A redirect that is followed is a request of its own, with an
        identifier of its own. The guard generates the value and never takes
        it from the request. The identifier has 24 hexadecimal digits. The one
        of a request that a log writer sends while it writes such an event has
        26, and one of 28 digits belongs to a request that may be one of these;
        see :ref:`api-nested-requests-send`.
    * - :literal:`host`
      - string, optional
      - Target host: an HMAC-SHA256 value with
        :literal:`logging.hostMode` :literal:`hash` and a key, the
        canonical host name with :literal:`plain`. The field is absent
        without a key and for decisions made before the target was
        parsed.

An event never contains the path, the query, the complete URL, headers,
cookies, the body, credentials, the paths of certificates or keys, or the
resolved IP addresses.

.. _operations-events-decisions:

Decisions and log levels
========================

.. list-table:: Decision values
    :header-rows: 1
    :widths: 20 15 65

    * - Decision
      - Log level
      - Meaning
    * - :literal:`allow`
      - info
      - The policy permitted the attempt. This does not mean that the
        request succeeded: a connection, TLS or timeout error can
        follow. Logged only according to
        :literal:`logging.allowedSampleRate`.
    * - :literal:`deny`
      - warning
      - The request was denied and not sent to the denied target. With
        :literal:`redirect_forbidden`, either a redirect was received and
        not followed, so the preceding request had been sent and
        answered, or the request was refused before it was sent because
        its :literal:`allow_redirects` option is invalid or exceeds
        :literal:`redirects.max`. The event does not show which.
        :literal:`transport_unsupported` can follow a response when the
        connected address does not match the checked addresses; versions up
        to 0.1.5 log at most the :literal:`allow` event of such a request.
    * - :literal:`would_deny`
      - warning
      - Mode :literal:`observe`: the request would be denied in
        :literal:`enforce` mode. It was sent. With
        :literal:`redirect_forbidden`, a redirect response was received
        that :literal:`enforce` mode would refuse; whether it is followed
        is left to Guzzle. Also a request that a middleware between the two
        handlers of the guard changes in a way that :literal:`enforce` mode
        refuses: another origin (:literal:`authority_mismatch`), replaced
        options (:literal:`grant_invalid`), or a method, body or header that
        Public Fetch does not permit (:literal:`option_forbidden`). Also a
        request that was sent without the guard, because it came before the
        guard was registered or because an extension has changed the list of
        handlers (:literal:`configuration_invalid`); see
        :ref:`security-coverage`. Versions up to 0.1.5 report none of the three;
        version 0.2.0 reports the redirect, and the request without the guard
        only after TYPO3 has booted.
    * - :literal:`unverifiable`
      - warning
      - The decision could not be completed. Mode :literal:`observe`:
        the host name could not be resolved, the request uses options
        that the controlled transport does not support, or it follows more
        redirects than :literal:`redirects.max`.
        :literal:`http-guard:policy-check` logs this decision in every
        mode when the name resolution fails. A request in
        :literal:`enforce` mode never gets this decision: an
        unresolvable host name is logged as :literal:`deny` with
        :literal:`resolution_unverified`.

Every attempt is evaluated separately. A request that is redirected produces
one event per hop. In :literal:`observe` mode one hop can produce more than
one event: a second, :literal:`unverifiable` event about its request options,
a :literal:`would_deny` event about the redirect it was answered with, and for
a RequestFactory call whose URL fails the raw URL check a second decision. For
credentials in the URL or a scheme other than HTTP or HTTPS it is the same
:literal:`would_deny` event again. For a URL that parsing repairs, such as a
backslash, a space or a port with a leading zero, it is the decision for the
repaired URL, for example :literal:`would_deny` with
:literal:`address_forbidden`. The raw URL check runs before the request exists,
so its event has another :literal:`correlationId`. Counts from an
observation phase therefore include such calls more than once. In
:literal:`enforce` mode, a project middleware that waits synchronously for the
request can cause two events for one refusal. Events other than
:literal:`allow` are limited by :literal:`logging.denyRateLimitPerMinute` per
PHP process; see :ref:`configuration-logging`.

The table above describes HTTP requests. Which operations of a file transfer
client or a socket produce an event, and with which decision, is described in
:ref:`connections-operations-events`.

.. _operations-events-address-classes:

Address classes
===============

.. list-table:: Values of addressClass
    :header-rows: 1
    :widths: 40 60

    * - Value
      - Addresses
    * - :literal:`ordinary_global_unicast`
      - Public internet addresses.
    * - :literal:`private_ipv4`
      - :literal:`10.0.0.0/8`, :literal:`172.16.0.0/12`,
        :literal:`192.168.0.0/16`.
    * - :literal:`shared_cgnat`
      - :literal:`100.64.0.0/10`.
    * - :literal:`unique_local_ipv6`
      - :literal:`fc00::/7`.
    * - :literal:`loopback`
      - :literal:`127.0.0.0/8`, :literal:`::1`.
    * - :literal:`link_local`
      - :literal:`169.254.0.0/16`, :literal:`fe80::/10`.
    * - :literal:`metadata_hard_deny`
      - :literal:`169.254.169.254`, :literal:`fd00:ec2::254`,
        :literal:`100.100.100.200`.
    * - :literal:`platform_hard_deny`
      - :literal:`168.63.129.16`.
    * - :literal:`multicast`
      - :literal:`224.0.0.0/4`, :literal:`ff00::/8`.
    * - :literal:`documentation`, :literal:`benchmark`,
        :literal:`discard`, :literal:`special_purpose`,
        :literal:`transition_or_translation`,
        :literal:`reserved_or_broadcast`,
        :literal:`unspecified_or_this_network`
      - Special-purpose ranges from the IANA registries.
    * - :literal:`unallocated_or_non_global_ipv6`
      - IPv6 addresses outside the allocated global unicast prefixes.
    * - :literal:`mixed`
      - The addresses of the target belong to more than one class.
    * - :literal:`unknown`
      - No address was classified before the decision.

The complete list of networks is the versioned rule file
:file:`Resources/Private/HttpGuard/data/security-corpus/address-rules.json`.

.. _operations-events-missing:

When fields or events are missing
=================================

*   Denials with the following reason codes carry
    :literal:`"addressClass":"unknown"` and
    :literal:`"resolverSource":"none"`: :literal:`invalid_target`,
    :literal:`scheme_forbidden`, :literal:`proxy_unsupported`,
    :literal:`option_forbidden`, :literal:`authority_mismatch`,
    :literal:`redirect_forbidden`, :literal:`grant_invalid`,
    :literal:`transport_unsupported`, :literal:`configuration_invalid`, and
    :literal:`endpoint_mismatch` for a wrong origin or method. The
    :literal:`correlationId` leads to the event of the same request that names
    the address class, if there is one.
*   Scheme, host and port name the server of the request; for a refused
    redirect, this is the server that sent it. They are missing when the guard
    refuses the URL itself, with :literal:`invalid_target` or
    :literal:`scheme_forbidden`. In versions up to 0.2.0 they are also missing
    whenever the guard middlewares or the transport refuse a request, for
    example with :literal:`redirect_forbidden` or :literal:`option_forbidden`.
*   A :literal:`grant_invalid` event for an expired endpoint profile names the
    profile in :literal:`profileId`; versions up to 0.2.0 write
    :literal:`null` there. Events of the clients for connection profiles
    always name the profile, its scheme and its port, also when the profile
    has expired.
*   No event is written for an error that occurs before a request or a
    connection exists:

    *   :php:`forEndpoint()` rejects an unknown profile, or in
        :literal:`enforce` mode an expired one, with :literal:`grant_invalid`.
    *   :php:`forEndpoint()` or Public Fetch cannot create its client because
        TYPO3 has not completed booting or the handler list was changed
        (:literal:`configuration_invalid`).
    *   Public Fetch rejects a method other than :literal:`GET` or
        :literal:`HEAD`.
    *   The connection factory rejects an unknown profile, or
        :php:`TransferCredentials` refuses a user name or password with
        :literal:`option_forbidden`.

*   No event is written in mode :literal:`disabled`, except for
    :literal:`http-guard:policy-check` and
    :literal:`http-guard:connection-check` and for a request that is denied
    with :literal:`configuration_invalid` because the handler list was changed
    or :php:`RequestFactory` replaced after TYPO3 had booted.
*   A request that Guzzle itself rejects, for example because an option has
    the wrong type, never reaches the guard and leaves no event; see
    :ref:`operations-reasons`. The same applies to a request that TYPO3
    refuses because of :literal:`HTTP.allowed_hosts`: the caller receives a
    :php:`GuzzleHttp\Promise\RejectionException`.
*   Events other than :literal:`allow` beyond
    :literal:`logging.denyRateLimitPerMinute` per minute and PHP process
    are dropped. The counters still include them; see
    :ref:`operations-events-counters`.
*   The guard only counts the decisions on requests that a log writer sends
    while it writes an event: the writer would otherwise call itself without
    end. When the policy refuses the log server, one refusal per minute is
    logged. Another limit applies when the guard cannot tell whether a request
    belongs to the log writer; see :ref:`api-nested-requests-send`.
*   A log writer that fails never changes a decision, neither while it writes an
    event nor if TYPO3 cannot create it, for example because the log file
    belongs to another user. The event is lost, the error is only counted inside
    the reporter, and the next event is tried again. No message names the cause:
    check after the setup that a refused request leaves an entry; see
    :ref:`admin-auditing-routing`. In versions up to 0.1.5, a log writer that
    cannot be created stops TYPO3; see :ref:`security-versions`.

.. _operations-events-counters:

Counters
========

The reporter counts every decision by mode, decision, reason code and profile
ID, including decisions that are not logged because of sampling or the rate
limit. These counters exist only in the memory of the PHP process and end with
it; HTTP Guard neither stores nor exposes them. To collect them centrally, a
project needs a metrics integration of its own.

Figures over time come from two other sources: the :ref:`control-center` counts
every decision in the database once an administrator has switched that on, and
:ref:`admin-auditing-analysis` evaluates the logged events.
