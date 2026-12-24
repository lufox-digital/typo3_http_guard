.. _faq:

==========================
Frequently asked questions
==========================

Short answers to the questions that are asked most often about HTTP
Guard for TYPO3. Every answer names the chapter with the details.

.. _faq-general:

General
=======

.. _faq-what-is-http-guard:

What is HTTP Guard for TYPO3?
-----------------------------

HTTP Guard is a TYPO3 extension (extension key :literal:`nr_http_guard`,
Composer package :literal:`netresearch/nr-http-guard`) that protects
TYPO3's HTTP client against server-side request forgery (SSRF). It
checks the requests that :php:`RequestFactory` sends through TYPO3's
handler stack before a connection is opened and denies targets in private,
loopback, link-local, cloud metadata and other special-purpose networks.
With Guzzle 7, a request with its own :literal:`handler` option is not
checked; see :ref:`security-coverage`. The steps are described in
:ref:`http-guard-how`.

.. _faq-ssrf:

What is SSRF?
-------------

Server-side request forgery is an attack in which somebody makes a
server send a request to a target of the attacker's choice, typically an
internal system or the metadata service of a cloud platform that is not
reachable from the internet. Every function that fetches a URL from user
input, an import or external data is a possible entry point. See
:ref:`security` and the :ref:`glossary`.

.. _faq-versions:

Which TYPO3 and PHP versions are supported?
-------------------------------------------

TYPO3 13.4.12 or a later 13.4 release, and TYPO3 14.3.0 or a later 14
release. Versions up to 0.1.4 need TYPO3 13.4.36 or 14.3.8. All versions
need PHP 8.2 or later, the PHP cURL extension and Guzzle 7 (from 7.15.2)
or Guzzle 8 (from 8.2). TYPO3 itself permits Guzzle 8 only from 13.4.35 and
14.3.7; with older releases Composer installs Guzzle 7. The exact
constraints and the combinations that the continuous integration runs are
listed in :ref:`compatibility`.

.. _faq-production:

Is the extension ready for production?
--------------------------------------

Version 0.1.5 is an alpha release for evaluation. No independent human
security review and no pilot with an operator's real endpoints are
claimed. Assess it on a staging system before production use; see
:ref:`security-alpha`.

.. _faq-firewall:

Does it replace a firewall?
---------------------------

No. HTTP Guard controls TYPO3's HTTP client inside the PHP process. It
does not see connections that bypass this client and it cannot contain
code that an attacker executes on the server. Use it in addition to
egress filtering and network segmentation; see :ref:`security-coverage`.

.. _faq-license:

Which license does it have?
---------------------------

The extension is licensed under GPL-2.0-or-later. The embedded security
core keeps its MIT license. The repository's :file:`LICENSES.md`
describes the mapping; see :ref:`licenses`.

.. _faq-setup:

Installation and configuration
==============================

.. _faq-install:

How do I install it?
--------------------

Run :literal:`composer require netresearch/nr-http-guard:^0.1` in a
Composer project, or install :literal:`nr_http_guard` from the TYPO3
Extension Repository in a classic installation. Then rebuild the caches
and run :literal:`vendor/bin/typo3 http-guard:doctor`, in a classic
installation usually
:literal:`php typo3/sysext/core/bin/typo3 http-guard:doctor`. See
:ref:`installation` and :ref:`installation-classic`.

.. _faq-configure:

Do I have to configure anything?
--------------------------------

No. Without configuration the extension works in :literal:`enforce`
mode: requests to public targets are sent, requests to internal targets
are denied. Configuration is needed only for internal integrations, for
additional deny rules and for logging; see :ref:`configuration`.

.. _faq-internal-system:

How do I allow a request to an internal system?
-----------------------------------------------

With two steps: an administrator adds an endpoint profile with the exact
origin, the methods and the network of the target, and a developer
injects a client that is bound to this profile. See
:ref:`configuration-endpoints` and :ref:`developer-first-integration`.

.. _faq-denied-with-profile:

Why is my request still denied after I added a profile?
-------------------------------------------------------

A profile takes effect only through a client that is bound to it.
Existing :php:`RequestFactory` calls to the same target stay denied.
Replace the call with a bound client from
:php:`EndpointClientFactoryInterface`; see :ref:`developer-howto-internal`.

.. _faq-global-allow:

Can I permit a host name for all requests?
------------------------------------------

No. There is no global allow list. Public targets need no entry, and
internal targets are reachable only through a bound client. TYPO3's
:literal:`HTTP.allowed_hosts` setting is not a permission for HTTP
Guard; see :ref:`configuration`.

.. _faq-block-networks:

How do I block additional networks?
-----------------------------------

List them in :literal:`deniedCidrs`. These networks are denied for all
requests, including requests through bound clients; see
:ref:`configuration-options`.

.. _faq-proxy:

Does it work behind an HTTP proxy?
----------------------------------

No. HTTP Guard does not support proxies. A proxy variable in the
environment or TYPO3's :literal:`HTTP.proxy` setting makes guarded
requests fail with :literal:`proxy_unsupported`; see
:ref:`admin-pitfalls-network`.

.. _faq-localhost:

Why is a request to localhost denied?
-------------------------------------

Loopback addresses are internal targets. A request to
:literal:`127.0.0.1` needs an endpoint profile with
:literal:`allowLoopback` and a bound client. The name
:literal:`localhost` additionally needs an entry in
:literal:`resolver.staticHosts`, because the guard's resolver does not
read :file:`/etc/hosts`. See :ref:`developer-howto-local`.

.. _faq-scope:

Scope
=====

.. _faq-coverage:

Does it protect every outbound connection of TYPO3?
---------------------------------------------------

No. It guards requests through TYPO3's :php:`RequestFactory`, through
clients of TYPO3's :php:`GuzzleClientFactory`, through bound clients and
through Public Fetch. Clients that code creates itself, direct cURL
calls, PHP stream functions and libraries with their own transport are
not covered; see :ref:`security-coverage`.

.. _faq-other-protocols:

Does it cover FTP, SFTP, SSH, e-mail or database connections?
-------------------------------------------------------------

No. HTTP Guard evaluates HTTP and HTTPS requests only. See
:ref:`security-coverage` for the paths that are not covered and
:ref:`admin-pitfalls-coverage` for closing the gaps.

.. _faq-backend-module:

Is there a backend module or a dashboard?
-----------------------------------------

No. HTTP Guard has no backend module, no dashboard and no stored
statistics. Policies are PHP configuration, and evaluations are made
with the decision events in the log; see :ref:`admin-auditing`.

.. _faq-guzzle:

Does it work with Guzzle 7 and Guzzle 8?
----------------------------------------

Yes, within the ranges in :ref:`compatibility`. One difference matters
for the coverage: with Guzzle 7, a request that passes its own
:literal:`handler` request option is sent without the guard; see
:ref:`admin-pitfalls-coverage`.

.. _faq-operation:

Operation
=========

.. _faq-denial:

What happens when a request is denied?
--------------------------------------

The calling code receives a
:php:`Netresearch\HttpGuard\PolicyException` with a stable reason code.
For a request, a decision event is written to the log as well, at most
:literal:`logging.denyRateLimitPerMinute` denials per minute and PHP
process. Two calls throw before a request exists and write no event:
:php:`forEndpoint()` with an unknown profile, in :literal:`enforce` mode
also with an expired one, and Public Fetch with a method other than
:literal:`GET` or :literal:`HEAD`; see :ref:`operations-events-missing`.
The target is checked before a connection is opened. A forbidden
redirect is refused when its response arrives, an
:literal:`allow_redirects` option above :literal:`redirects.max` before
the request is sent. See :ref:`operations-reasons` for the thirteen
reason codes.

.. _faq-where-denials:

Where do I see which requests were denied?
------------------------------------------

In TYPO3's log, under the component :literal:`Netresearch.HttpGuard`.
Denials have the level :literal:`warning`. See
:ref:`admin-auditing-routing` for a separate log file and
:ref:`operations-events` for the fields.

.. _faq-observe:

Can I test without blocking anything?
-------------------------------------

Yes, with :literal:`'mode' => 'observe'`. The extension then evaluates
the target and the options of every request, logs what it would deny and
sends the request anyway. A redirect that enforce mode would refuse is
logged as well, but not by versions up to 0.1.5; see
:ref:`admin-setup-evaluate`. Two calls fail in every
mode; see :ref:`admin-setup-observe`. This mode does not protect and must
be deployed together with the extension, because the default is
:literal:`enforce`; see :ref:`admin-setup`.

.. _faq-switch-off:

How do I switch the protection off?
-----------------------------------

Set :literal:`'mode' => 'disabled'` or deactivate the extension. In
:literal:`disabled` mode requests are neither evaluated nor logged, and
:literal:`http-guard:doctor` returns exit code 2. Prefer correcting the
cause of a denial; see :ref:`admin-incident`.

:literal:`disabled` does not help against :literal:`configuration_invalid`:
an invalid policy or a conflicting registration stops TYPO3 in every mode,
including the backend and :literal:`extension:deactivate`. Correct the
cause, or remove the extension with
:literal:`composer remove netresearch/nr-http-guard`, in a classic
installation by deleting the folder :file:`typo3conf/ext/nr_http_guard/`.

.. _faq-personal-data:

Does it log URLs or personal data?
----------------------------------

A decision event contains no path, no query string, no headers, no body
and no credentials. By default it contains no host name either: the host
is written as a keyed hash only when a key is configured, and in clear
text only with :literal:`hostMode` :literal:`plain`. See
:ref:`admin-auditing-retention`.

.. _faq-which-extension:

How can I find out which extension sent a request?
--------------------------------------------------

The decision event does not name the caller. For a denied request, the
stack trace of the exception in the application's error log shows the
calling code. For an overview, search the code for HTTP clients; see
:ref:`admin-setup-inventory`.

.. _faq-performance:

Does it slow requests down?
---------------------------

Every guarded request is evaluated first; for a host name the guard
performs its own DNS lookup, whose result is kept for at most five
seconds per PHP process. Every request uses a new connection;
connections are not reused. No benchmark with real workloads is
published. Measure the integrations that send many requests to the same
host. See :ref:`developer-troubleshooting-slow-requests`.

.. _faq-development:

Development
===========

.. _faq-existing-code:

Do I have to change existing code?
----------------------------------

Not for public targets. Existing :php:`RequestFactory` calls are guarded
automatically. Code that calls internal systems must use a bound client,
and code must handle the policy exception; see
:ref:`developer-existing-code`.

.. _faq-which-api:

Which API do I use for which case?
----------------------------------

:php:`RequestFactory` for fixed public targets,
:php:`EndpointClientFactoryInterface` for a configured internal system,
and :php:`PublicFetchClientInterface` for a public URL that comes from
untrusted input. See :ref:`developer-which-api`.

.. _faq-catch-denial:

How do I catch a denial?
------------------------

Catch :php:`Netresearch\HttpGuard\OutboundPolicyExceptionInterface` and
read :php:`reasonCode()`. The exception implements the PSR-18
:php:`ClientExceptionInterface`, but it is not a Guzzle exception. See
:ref:`developer-howto-denial`.

.. _faq-address-forbidden:

What does "Outbound HTTP policy: address_forbidden" mean?
---------------------------------------------------------

The target resolves to an address that ordinary requests must not reach,
for example a private or loopback address, or to a network in
:literal:`deniedCidrs`. See :ref:`developer-troubleshooting` for this and
other messages.

.. _faq-test-integration:

How do I test my integration?
-----------------------------

With unit tests against the PSR-18 interface, a TYPO3 functional test
with a test policy, and :literal:`http-guard:policy-check` in the
pipeline. See :ref:`developer-testing`.
