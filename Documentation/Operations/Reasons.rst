.. _operations-reasons:

=======================
Understanding denials
=======================

Reason codes are fixed technical values. This mapping guides
investigation; it does not permit an automatic replacement transport.

.. list-table:: PolicyException codes
    :header-rows: 1
    :widths: 25 38 37

    * - Code
      - Trigger
      - Next check
    * - :literal:`invalid_target`
      - Invalid URI, forbidden raw syntax or userinfo.
      - Inspect the original string before PSR-7 construction.
    * - :literal:`scheme_forbidden`
      - Scheme other than HTTP or HTTPS.
      - Correct the actual application path.
    * - :literal:`authority_mismatch`
      - Host header does not match the canonical URI authority, or a
        middleware changed the origin of a request after its check.
      - Remove host or port overrides from the calling code or the middleware.
    * - :literal:`address_forbidden`
      - Forbidden address class, operator restriction or candidate outside
        a bound network.
      - Check the complete IP list and exact profile.
    * - :literal:`resolution_unverified`
      - DNS incomplete, invalid, empty, unreachable or unverifiable;
        no address of the family that :literal:`force_ip_resolve` chooses;
        no static entry during offline diagnostics.
      - Check DNS server configuration, static host data and that option.
    * - :literal:`resolution_limit`
      - Address or CNAME limit exceeded, or a cycle.
      - Fix the DNS chain; do not truncate candidates.
    * - :literal:`endpoint_mismatch`
      - Origin or method differs from the bound profile.
      - Compare service binding, target port and method.
    * - :literal:`grant_invalid`
      - Unknown, foreign or expired binding.
      - Check profile validity and recreate the client correctly.
    * - :literal:`transport_unsupported`
      - Missing cURL or cURL-multi, unsupported dependency major or minimum,
        incompatible Core/SDK API, a host with only IPv6 addresses while
        libcurl has no IPv6 support, a second native attempt in one lease, or a
        connection to an address other than the checked ones.
      - Check :literal:`doctor`, supported ranges, APIs and PHP functions.
    * - :literal:`proxy_unsupported`
      - Explicit proxy option or actual proxy process variable.
      - Review the deployment environment and proxy needs with the operator.
    * - :literal:`option_forbidden`
      - Unknown or uncontrolled SDK or transport option.
      - Check RequestFactory defaults and request options.
    * - :literal:`redirect_forbidden`
      - Forbidden redirect origin, downgrade or invalid redirect option.
      - Inspect the actual Location and profile rules.
    * - :literal:`configuration_invalid`
      - Schema error, inconsistent registry or middleware position, a request
        factory that code created with a client factory class of its own, or a
        request of the RequestFactory or of the container's HTTP client before
        the guard is registered. In :literal:`http-guard:doctor` also a service
        container from the files of 0.2.0 or earlier after an update.
      - Check :literal:`config-check`, :literal:`doctor` and service wiring;
        correct the invalid deployment configuration. After an update, first
        take the steps in :ref:`installation-update`. If only
        :literal:`typo3 setup` fails, check whether an
        :file:`ext_localconf.php` does not tolerate running twice, for
        example because it assigns the whole array :literal:`HTTP.handler`
        instead of adding a key, or changes the policy on the second run
        with :php:`array_merge_recursive()`. If it occurs right after an
        extension was activated, either the new extension added a handler
        behind the guard, which works from the next request on, or an active
        extension replaces the whole array :literal:`HTTP.handler`. That
        extension has to add its own key instead, and only while TYPO3 boots,
        for example in its :file:`ext_localconf.php`. A key that is appended
        to the array later stands behind the last handler of the guard.
        The RequestFactory, bound clients and Public Fetch then refuse every
        request in every mode, the HTTP client of the container only in enforce
        mode. The guard accepts a later handler between its own two, but clients
        that already exist do not use it. A request that code sends while TYPO3
        boots has to be sent later; :ref:`security-coverage` names the entry
        that a listener for the :php:`BootCompletedEvent` needs.

Internal DNS errors may be summarized as
:literal:`resolution_unverified` at the resolver boundary. A reason
code is not a complete network diagnostic report and deliberately
contains no secrets.
