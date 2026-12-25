.. _developer-testing:

========================
Testing your integration
========================

An integration with HTTP Guard can be tested on three levels: unit tests
of the service with a substitute PSR-18 client, functional tests with a
booted TYPO3 that prove the policy decision, and policy assertions in
the deployment pipeline. None of these tests needs a connection to the
real target system. The test classes on this page were executed with
PHPUnit 11.5; :ref:`developer-guide` names the other versions.

.. _developer-testing-unit:

Unit tests with a substitute client
===================================

A service that receives :php:`Psr\Http\Client\ClientInterface` can be
tested without HTTP Guard. The test covers the two outcomes that matter
for application code: a successful response and a denial by the policy.
An anonymous class that implements
:php:`OutboundPolicyExceptionInterface` stands in for the real exception.

.. literalinclude:: _ErpOrderServiceTest.php
    :language: php
    :caption: Tests/Unit/Service/ErpOrderServiceTest.php

The test belongs to the service from :ref:`developer-first-integration`.
Result of the run: :literal:`OK (2 tests, 5 assertions)`.

.. _developer-testing-functional:

Functional tests with a booted TYPO3
====================================

A functional test with :literal:`typo3/testing-framework` boots TYPO3
with the extension and a test policy. It proves four things without
network traffic: an ordinary request cannot reach the internal endpoint,
the container delivers a bound client, an unknown profile is rejected, and
the service configuration of the site package uses the profile. The first
request is denied before a connection is opened, because the host name
resolves statically to a private address.

.. literalinclude:: _OutboundPolicyTest.php
    :language: php
    :caption: Tests/Functional/OutboundPolicyTest.php

In :php:`$testExtensionsToLoad`, replace :literal:`vendor/site-package` by the
Composer name of your site package and add the other extensions that it needs.
In :file:`Configuration/Services.yaml`, set :literal:`public: true` for
:literal:`vendor.site_package.erp_client`: a test can fetch a private service
only if a public service uses it. The example passed with
typo3/testing-framework 9.7.0 and SQLite on TYPO3 13.4.42 and 14.3.14, started
with the framework's functional test configuration:

.. code-block:: bash
    :caption: Run the functional test with SQLite; adjust the vendor path

    typo3DatabaseDriver=pdo_sqlite vendor/bin/phpunit \
        --configuration vendor/typo3/testing-framework/Resources/Core/Build/FunctionalTests.xml \
        Tests/Functional/OutboundPolicyTest.php

Result of the run: :literal:`OK (4 tests, 4 assertions)`.

.. _developer-testing-pipeline:

Policy assertions in the pipeline
=================================

The diagnostic commands return exit codes that a deployment pipeline can
evaluate. They send no HTTP request to the target. The following commands fail
the pipeline when the policy is invalid, when an endpoint profile has expired or
expires within 30 days, when HTTP Guard does not protect the process (a mode
other than :literal:`enforce`, an unsupported runtime, a proxy or an HTTP
setting with which every request fails), when the bound endpoint would be denied
or when the metadata address would be allowed. For connection profiles, add
:literal:`--fail-on-warning=expiredConnections` and
:literal:`--fail-on-warning=expiringConnections`.

.. code-block:: bash
    :caption: Shell steps for a release pipeline

    set -e
    vendor/bin/typo3 http-guard:config-check --fail-on-warning=expiredEndpoints --fail-on-warning=expiringEndpoints
    vendor/bin/typo3 http-guard:doctor
    vendor/bin/typo3 http-guard:policy-check https://erp.internal.example:8443/orders --endpoint erp-orders

    if vendor/bin/typo3 http-guard:policy-check http://169.254.169.254/latest/meta-data/; then
        echo "The metadata address must be denied." >&2
        exit 1
    fi

:literal:`doctor` is the only step that checks the mode: it ends with
exit code 0 in :literal:`enforce` mode only. :literal:`config-check` and
:literal:`policy-check` return the same exit codes in :literal:`observe`
and :literal:`disabled` mode, where denied requests are sent.
:literal:`doctor` describes the process that runs it. A proxy variable
in the environment of the pipeline fails the step; the environment of
the web server is not examined.

In the observation phase of the rollout, :literal:`doctor` ends with
exit code 2 as well (see :ref:`admin-setup-observe`), so the steps fail
until the policy is switched to :literal:`enforce`. Add the
:literal:`doctor` step to the pipeline together with that switch; see
:ref:`admin-setup-enforce`.

:literal:`policy-check` evaluates the request as :literal:`GET`. It
cannot prove that another method of the profile is permitted, and for a
profile without :literal:`GET` it answers with
:literal:`endpoint_mismatch` and exit code 2, which fails the step.
Check such a profile with a request on the staging system instead. A
host name without a static entry is resolved with DNS unless
:literal:`--no-dns` is given; see :ref:`operations-cli-policy-check`.

The metadata check logs :literal:`metadata_hard_deny` at every deployment. Keep
these runs out of the alerts; see :ref:`admin-auditing-analysis`.

.. _developer-testing-staging:

End-to-end check on a staging system
====================================

Diagnostics and substitute clients do not prove that the real client
path is guarded. Before a release, exercise the application's own code
path on a staging system:

1.  Trigger a request to a permitted public destination and confirm
    that the feature works.
2.  Trigger a request to a forbidden internal destination through the
    same feature, for example by entering
    :literal:`http://169.254.169.254/` where the application accepts a
    URL. The request must fail.
3.  Confirm that the decision event with :literal:`"decision":"deny"`
    appears in the log; see :ref:`admin-auditing-routing`.
4.  Where the target system offers access logs or counters, confirm that
    the denied request did not arrive there.

.. _developer-testing-pitfalls:

Pitfalls in test environments
=============================

Proxy variables
    A process environment with :literal:`HTTP_PROXY`,
    :literal:`HTTPS_PROXY`, :literal:`ALL_PROXY` or :literal:`NO_PROXY`
    makes every guarded request fail with :literal:`proxy_unsupported`.
    The functional test above then reports this reason code instead of
    :literal:`address_forbidden`. The names are matched in any letter
    case. Start the tests without these variables. The following command
    removes the upper-case and the lower-case spelling of each name:

    .. code-block:: bash
        :caption: Start PHPUnit without proxy variables

        env -u HTTP_PROXY -u HTTPS_PROXY -u ALL_PROXY -u NO_PROXY \
            -u http_proxy -u https_proxy -u all_proxy -u no_proxy \
            vendor/bin/phpunit

DNS
    Tests should not depend on a DNS server. Give every host name of a
    test a :literal:`resolver.staticHosts` entry.

Test doubles on localhost
    An HTTP server on :literal:`127.0.0.1` is a loopback destination. It
    is reachable for a bound client only, with a profile that sets
    :literal:`allowLoopback` and lists single loopback addresses (/32 or
    /128) in :literal:`allowedCidrs`; see
    :ref:`developer-howto-local`.

Weakened test policies
    A test policy with :literal:`mode` set to :literal:`observe` or
    :literal:`disabled` does not test what production enforces. Keep the
    mode of the test instance at :literal:`enforce`.
