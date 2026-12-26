.. _operations-reasons:

============
Reason codes
============

Every denial of HTTP Guard carries one of thirteen stable reason codes.
The code appears in the exception message
(:literal:`Outbound HTTP policy: <code>`), where a sentence after it can
explain the cause, in
:php:`OutboundPolicyExceptionInterface::reasonCode()`, in decision events
and in the output of the diagnostic commands. This reference lists the
cause and the remedy for each code. The table is written for HTTP requests;
:ref:`connections-operations-reasons` lists what triggers the codes for a
connection over FTP, SSH or a socket.

Reason codes are fixed technical values. This mapping guides
investigation; never send a denied request through another HTTP client
automatically.

.. list-table:: PolicyException codes
    :header-rows: 1
    :widths: 25 38 37

    * - Code
      - Trigger
      - Next check
    * - :literal:`invalid_target`
      - Invalid URI, forbidden raw syntax or userinfo; a relative URL,
        also together with :literal:`base_uri`; a host
        name with an underscore or non-ASCII characters; a non-canonical
        IPv4 notation; an invalid port or method token; the method
        :literal:`CONNECT`.
      - Inspect the original string before PSR-7 construction. Write
        internationalized names in their :literal:`xn--` form.
    * - :literal:`scheme_forbidden`
      - Scheme other than HTTP or HTTPS.
      - Correct the URL in the calling code.
    * - :literal:`authority_mismatch`
      - Host header does not match the canonical URI authority, or a
        middleware changed the origin of a request after its check.
      - Remove host or port overrides from the calling code or the
        middleware.
    * - :literal:`address_forbidden`
      - Forbidden address class, a network in
        :literal:`deniedCidrs`, or a non-public address without a bound
        client. Loopback without :literal:`allowLoopback`.
      - The event names the address class and the port, and the host only
        with :literal:`logging.hostMode` :literal:`plain` or with a key;
        see :ref:`admin-auditing-hosts`. Find the calling code
        (:ref:`admin-auditing-caller`) and evaluate its URL with
        :literal:`http-guard:policy-check`. Internal targets need an
        endpoint profile and its bound client.
    * - :literal:`resolution_unverified`
      - DNS incomplete, invalid, empty, unreachable or unverifiable;
        no address of the family that :literal:`force_ip_resolve` chooses;
        no static entry during offline diagnostics.
      - Check DNS server configuration, static host data and that option.
    * - :literal:`resolution_limit`
      - Address or CNAME limit exceeded, or a cycle.
      - Fix the DNS chain; do not simply shorten the list of addresses.
    * - :literal:`endpoint_mismatch`
      - Origin or method differs from the bound profile, or a resolved
        address is outside the profile's :literal:`allowedCidrs`.
      - Compare service binding, target port, method and resolved
        addresses with the profile.
    * - :literal:`grant_invalid`
      - Unknown, foreign or expired binding.
      - Read the message: it names a missing or expired profile. Correct the
        profile or the ID and recreate the client.
        A worker keeps the policy that it loaded until it is restarted:
        it keeps applying removed profiles, and after a renewal it keeps
        reporting this code for a profile that has expired in its
        policy.
    * - :literal:`transport_unsupported`
      - Missing cURL or cURL-multi, unsupported dependency major or minimum,
        an incompatible API of TYPO3 or Guzzle, a host with only IPv6 addresses
        while libcurl was built without IPv6 support, or a connection to an
        address other than the checked ones.
      - Run :literal:`http-guard:doctor` and compare versions, APIs and PHP
        functions with :ref:`compatibility-runtime`.
    * - :literal:`proxy_unsupported`
      - Explicit proxy option, TYPO3 :literal:`HTTP.proxy` or actual
        proxy process variable.
      - Check the environment of the PHP process and, with the people who run
        the server, whether a proxy is needed.
    * - :literal:`option_forbidden`
      - A request option that the guard does not support;
        :literal:`verify=false` while the policy requires verification;
        an unreadable certificate, key or CA file; Public Fetch with a
        method other than GET or HEAD.
      - If every request fails, :literal:`doctor` names the HTTP setting of
        TYPO3; see :ref:`operations-http-settings`. The denial of a single
        call does not name the option: compare the options of the call with
        :ref:`api-sdk-options`.
    * - :literal:`redirect_forbidden`
      - Forbidden redirect origin, downgrade or invalid redirect option;
        a redirect limit above :literal:`redirects.max`.
      - Inspect the actual Location and profile rules. For the option,
        omit :literal:`allow_redirects` or set :literal:`max` to at most
        :literal:`redirects.max`; :literal:`true` counts as five. If every
        request fails, :literal:`doctor` names the setting of TYPO3; see
        :ref:`operations-http-settings`.
    * - :literal:`configuration_invalid`
      - An invalid policy, a missing or wrongly placed guard middleware, a
        request of :php:`RequestFactory` or of the container's HTTP client
        before the guard is registered, another extension that replaces the
        :php:`RequestFactory`, or a request factory that code created with a
        client factory class of its own. Only from :literal:`doctor`: the client
        factory in the container creates clients without the handlers of the
        guard, or none at all, or the service container still comes from the
        files of 0.2.0 or earlier.
      - Read the message: it names the cause; see
        :ref:`operations-invalid-configuration`. Send a request that comes too
        early after TYPO3 has booted; :ref:`security-coverage` names the entry
        that a listener for the :php:`BootCompletedEvent` needs. If only
        :literal:`typo3 setup` fails, the cause up to version 0.1.5 is HTTP
        Guard itself; see :ref:`installation-composer`. In later versions,
        check whether an :file:`ext_localconf.php` does not tolerate running
        twice, for example because it assigns the whole array
        :literal:`HTTP.handler` instead of adding a key, or changes the policy
        on the second run with :php:`array_merge_recursive()`. If the code
        appears right after an extension was activated, either the new
        extension added a handler behind the guard, which works from the next
        web request or command on, or an active extension replaces the whole
        array :literal:`HTTP.handler`. That extension has to add its own key
        instead, and only while TYPO3 boots, for example in its
        :file:`ext_localconf.php`. A key that is appended to the array later
        stands behind the last handler of the guard. The RequestFactory, bound
        clients and Public Fetch then refuse every request in every mode, the
        HTTP client of the container only in :literal:`enforce` mode. The guard
        accepts a later handler between its own two, but clients that already
        exist do not use it.

Guzzle checks some input itself before the guard runs. Guzzle 8 rejects
options of a wrong type, for example :php:`'max' => '3'`,
:php:`'timeout' => '5'` or :php:`'proxy' => false`, unknown values of
:literal:`force_ip_resolve` and invalid method tokens with an
:php:`InvalidArgumentException`. Guzzle 7 does so for a string in
:literal:`allow_redirects` and for an empty method. These requests are not
sent and have neither a reason code nor an event.

Several kinds of DNS errors share the code
:literal:`resolution_unverified`. A reason code does not replace a diagnosis of
the network and deliberately contains no secrets.

.. _operations-reasons-exit:

Reason codes and exit codes
===========================

:literal:`http-guard:policy-check` maps the reason code to its exit
code: :literal:`configuration_invalid` and
:literal:`transport_unsupported` yield exit code 3,
:literal:`resolution_unverified` yields exit code 4 and every other
denial yields exit code 2. The command does not evaluate proxy settings
and never reports :literal:`proxy_unsupported`;
:literal:`http-guard:doctor` reports a proxy with exit code 3. See
:ref:`operations-cli-exit-codes`.

.. _operations-reasons-first-step:

Where to start
==============

.. list-table:: First step by group of reason codes
    :header-rows: 1
    :widths: 40 60

    * - Reason codes
      - First step
    * - :literal:`configuration_invalid`,
        :literal:`transport_unsupported`, :literal:`proxy_unsupported`
      - Run :literal:`http-guard:doctor`. If it reports the code, the
        fault lies in the installation. If it reports no fault, the code
        belongs to a single request or to another process:
        :literal:`proxy_unsupported` to a request with its own
        :literal:`proxy` option, :literal:`transport_unsupported` for
        example to a transfer whose connected address did not match the
        checked addresses. :literal:`doctor` describes the process that
        runs it, not the web server; see :ref:`operations-cli-doctor`.
    * - :literal:`address_forbidden`, :literal:`endpoint_mismatch`,
        :literal:`grant_invalid`
      - Find the calling code; see :ref:`admin-auditing-caller`. Run
        :literal:`http-guard:policy-check` for its URL with and without
        :literal:`--endpoint` and compare with the profile.
    * - :literal:`resolution_unverified`, :literal:`resolution_limit`
      - Check DNS from the PHP host; see :ref:`security-dns`.
    * - :literal:`invalid_target`, :literal:`scheme_forbidden`,
        :literal:`authority_mismatch`, :literal:`option_forbidden`,
        :literal:`redirect_forbidden`
      - Inspect the calling code and the request options; see
        :ref:`developer-troubleshooting`.
