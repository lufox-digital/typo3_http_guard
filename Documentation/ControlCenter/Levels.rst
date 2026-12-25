.. _control-center-risk:

======================
Levels and attribution
======================

Each policy violation, extension and destination has a level. It tells what to
check first and stands on the recorded decisions only. The list
:guilabel:`Profiles` shows a status instead.

A row has the level of its most serious reason. It is higher when at least one
such request was sent, which happens in observe mode, than when all of them
were blocked. The details of an extension or a destination list every reason
with the number of its requests.

.. list-table:: Level for each reason
    :header-rows: 1

    *   - Reason in the module
        - Recorded as
        - All blocked
        - At least one sent
    *   - Cloud metadata address
        - :literal:`address_forbidden`, address class
          :literal:`metadata_hard_deny` or :literal:`platform_hard_deny`
        - High
        - Critical
    *   - DNS answer contains a forbidden address
        - :literal:`address_forbidden`, address class :literal:`mixed`. The
          decision does not say which address was forbidden; it can be a
          metadata address.
        - High
        - Critical
    *   - This server itself (localhost)
        - :literal:`address_forbidden`, address class :literal:`loopback` or
          :literal:`unspecified_or_this_network`
        - Medium
        - High
    *   - Internal network address
        - :literal:`address_forbidden`, address class :literal:`link_local`,
          :literal:`private_ipv4`, :literal:`unique_local_ipv6` or
          :literal:`shared_cgnat`
        - Medium
        - High
    *   - Every other violation
        - All other reason codes and address classes, see
          :ref:`operations-reasons`
        - Low
        - Medium
    *   - Requests without encryption (http://, ftp://, tcp://)
        - Allowed or sent requests with the scheme :literal:`http`,
          :literal:`ftp` or :literal:`tcp`
        - –
        - Medium
    *   - Requests through a profile with overdue review
        - The :literal:`reviewAfter` date of the profile has passed
        - –
        - Low
    *   - Many different destinations
        - 20 or more recorded destinations
        - –
        - Low
    *   - HTTP requests to a port other than 80 or 443
        - Allowed or sent requests with the scheme :literal:`http` or
          :literal:`https` and another port. The port of a connection profile
          is no hint: the policy names it.
        - –
        - Low

A row without any of these reasons is "Unremarkable".

How to read a level:

*   A blocked request did not leave the server. A refused redirect, SSH host key
    or FTP reply differs: there the guard had connected to a permitted server
    and refused its answer.
*   A high level with blocked requests means that code tried to reach a
    forbidden address: because of an attack through user input, a wrong URL or a
    missing profile. The module cannot tell these apart.
*   Requests that were sent anyway deserve attention before the switch to
    enforce mode: the guard then blocks them. :ref:`operations-rollout`
    describes the steps.
*   A request without a profile is no violation and does not raise the level.
    The filter :guilabel:`Without profile` lists such requests.
*   The levels are fixed in :file:`Classes/Analysis/RiskAssessor.php`. They
    cannot be configured.

.. _control-center-attribution:

Which extension a request belongs to
====================================

The module names the code that called the HTTP client or used a connection
profile. For this, the guard reads the PHP call stack, at most 64 frames deep,
and passes over the HTTP code itself: this extension, Guzzle, the PSR HTTP
packages, the HTTP classes of the TYPO3 Core and
:php:`GeneralUtility::getUrl()`. The first remaining caller counts:

*   the TYPO3 extension that contains the file;
*   otherwise the Composer package below :file:`vendor/`;
*   otherwise "Project code".

A request of a Composer library is counted for the extension or the project
code that uses the library. The package itself appears only if the call stack
holds neither. If nothing but HTTP code is left, the caller is "Unknown caller".

The attribution is wrong or coarse in these cases:

*   Extension B uses an API service of extension A: the requests are counted
    for A, because A calls the HTTP client.
*   Asynchronous requests can be counted for the code that waits for the
    answer.
*   Code in :file:`config/` and other project files is not told apart.
*   A call stack deeper than 64 frames can end before the extension is
    reached.
