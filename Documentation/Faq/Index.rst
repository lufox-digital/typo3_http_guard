.. _faq:

==========================
Frequently asked questions
==========================

Short answers to the questions that are asked most often about HTTP
Guard for TYPO3. Every answer names the chapter with the details.

.. contents:: On this page
    :local:

.. _faq-general:

General
=======

.. _faq-what-is-http-guard:

What is HTTP Guard for TYPO3?
-----------------------------

HTTP Guard is a TYPO3 extension (extension key :literal:`lf_http_guard`,
Composer package :literal:`lufox/lf-http-guard`) that protects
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

.. _faq-protect-ssrf:

How do I protect TYPO3 against SSRF?
------------------------------------

Three measures together protect the outbound HTTP requests of TYPO3. Each
one covers what the others do not see:

1.  **Check the target of the request.** HTTP Guard does this for requests
    through TYPO3's :php:`RequestFactory`: it resolves the host name, denies
    private, loopback, link-local and cloud metadata addresses and connects
    only to the addresses that it has checked. The protection is active
    after the installation; see :ref:`installation`.
2.  **Limit the host names where the targets are known.** TYPO3 has the
    setting :literal:`HTTP.allowed_hosts` for this, for example for
    webhooks; see :ref:`faq-outbound-allowlist`.
3.  **Filter outbound connections in the network.** Only a firewall or an
    egress filter also covers code that does not use TYPO3's HTTP client,
    such as direct cURL calls or :php:`file_get_contents()` with a URL, and,
    with Guzzle 7, requests with their own :literal:`handler` option; see
    :ref:`security-coverage`.

HTTP Guard is an alpha version for evaluation. Test it on a staging system
first; see :ref:`admin-setup`.

.. _faq-outbound-allowlist:

Does TYPO3 have an allowlist for outbound HTTP requests?
--------------------------------------------------------

Yes, for single purposes:
:php:`$GLOBALS['TYPO3_CONF_VARS']['HTTP']['allowed_hosts']` lists the
permitted host names per context, for example for webhooks. Your own code
names its context in the fourth argument of :php:`RequestFactory::request()`.
TYPO3 compares only the host name; it does not check to which IP address
the name resolves. See :ref:`the TYPO3 reference of this setting
<t3coreapi:typo3confvars-http-allowed-hosts>`.

.. list-table:: Allowlist, HTTP Guard and firewall compared
    :header-rows: 1
    :widths: 22 26 26 26

    * - Question
      - :literal:`HTTP.allowed_hosts`
      - HTTP Guard
      - Firewall or egress filter
    * - What is checked?
      - The host name in the URL, also of a redirect
      - The URL, every resolved IP address and redirects
      - Usually the IP address and the port of the connection
    * - Which requests?
      - Requests with a context that has a list
      - Requests through TYPO3's :php:`RequestFactory`
      - All connections of the server
    * - What applies without configuration?
      - Every host is permitted.
      - Public addresses are permitted, internal addresses are denied.
      - This depends on the network.

With HTTP Guard installed, both checks apply. An entry in
:literal:`HTTP.allowed_hosts` does not permit an internal address; see
:ref:`faq-internal-system`.

.. _faq-block-internal:

How do I block requests from TYPO3 to internal IP addresses?
------------------------------------------------------------

Install HTTP Guard and keep the default mode :literal:`enforce`. A request
through :php:`RequestFactory` to a private, loopback, link-local or cloud
metadata address then fails with the reason code
:literal:`address_forbidden`, also when a public host name resolves to such
an address. This command shows the decision without sending a request:

.. code-block:: bash
    :caption: Check an internal address against the policy

    vendor/bin/typo3 http-guard:policy-check http://10.0.0.5/

It prints :literal:`"decision":"deny","reasonCode":"address_forbidden"` and
ends with exit code 2. Requests that do not use TYPO3's HTTP client and, with
Guzzle 7, requests with their own :literal:`handler` option need a network
filter; see :ref:`security-coverage`.

.. _faq-incoming:

Does HTTP Guard filter incoming requests like a web application firewall?
-------------------------------------------------------------------------

No. HTTP Guard checks requests that TYPO3 sends to other servers. It does
not inspect requests that browsers or bots send to the website. A web
application firewall or rules of the web server do that.

.. _faq-versions:

Which TYPO3 and PHP versions are supported?
-------------------------------------------

TYPO3 13.4.12 or a later 13.4 release, and TYPO3 14.3.0 or a later 14 release.
Without Composer, at least TYPO3 13.4.34 or 14.3.6 is needed, because older
packages contain an unsupported Guzzle version. Versions up to 0.1.4 need
TYPO3 13.4.36 or 14.3.8. HTTP Guard also needs PHP 8.2 or later, the PHP cURL
extension and Guzzle 7 (from 7.15.2) or Guzzle 8 (from 8.5.5 with Composer, from
8.2.0 in the TYPO3 package; see :ref:`compatibility-guzzle`). TYPO3 itself
permits Guzzle 8 only from 13.4.35 and 14.3.7; with older releases Composer
installs Guzzle 7. The exact constraints and the combinations that the
continuous integration runs are listed in :ref:`compatibility`.

.. _faq-production:

Is HTTP Guard ready for production?
-----------------------------------

Version 0.2.0 is an alpha release for evaluation. No independent human
security review and no pilot with an operator's real endpoints are
claimed. Assess it on a staging system before production use; see
:ref:`security-alpha`.

.. _faq-firewall:

Does HTTP Guard replace a firewall?
-----------------------------------

No. HTTP Guard controls TYPO3's HTTP client inside the PHP process. It
does not see connections that bypass this client and it cannot contain
code that an attacker executes on the server. Use it in addition to
egress filtering and network segmentation; see :ref:`security-coverage`.

.. _faq-license:

Which license does HTTP Guard have?
-----------------------------------

The extension is licensed under GPL-2.0-or-later. The embedded security
core keeps its MIT license. The repository's :file:`LICENSES.md`
describes the mapping; see :ref:`licenses`.

.. _faq-setup:

Installation and configuration
==============================

.. _faq-install:

How do I install HTTP Guard?
----------------------------

Run :literal:`composer require lufox/lf-http-guard:^0.3` in a Composer
project, or install :literal:`lf_http_guard` from the TYPO3 Extension
Repository in a classic installation. Then run
:literal:`vendor/bin/typo3 extension:setup`, which creates the table of the
:ref:`control-center`, :literal:`cache:flush` and :literal:`http-guard:doctor`;
a classic installation usually starts them with
:literal:`php typo3/sysext/core/bin/typo3`. See :ref:`installation` and
:ref:`installation-classic`.

.. _faq-renamed:

What became of nr_http_guard?
-----------------------------

It is the same extension under its former name. The 0.1 and 0.2 releases of HTTP
Guard are called :literal:`nr_http_guard`, and from version 0.3.0 on the
extension is called :literal:`lf_http_guard`. An installation with the former
name receives no version from 0.3.0 on until the project switches; see
:ref:`rename-lufox`.

.. _faq-configure:

Do I have to configure anything?
--------------------------------

No. Without configuration the extension works in :literal:`enforce`
mode: requests to public targets are sent, requests to internal targets
are denied. Configuration is needed for internal integrations, for
connections over FTP, SSH or a socket, for stricter defaults or another mode
and for logging; see :ref:`configuration`.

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

No. There is no global allowlist. Public targets need no entry, and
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

Does HTTP Guard work behind an HTTP proxy?
------------------------------------------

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

Does HTTP Guard protect every outbound connection of TYPO3?
-----------------------------------------------------------

No. It guards requests through TYPO3's :php:`RequestFactory`, through
clients of TYPO3's :php:`GuzzleClientFactory`, through bound clients and
through Public Fetch, and connections that code opens for a
:ref:`connection profile <connections>`. Clients that code creates itself,
direct cURL calls, PHP stream functions and libraries with their own
transport are not covered; see :ref:`security-coverage`.

.. _faq-other-protocols:

Does HTTP Guard cover FTP, SFTP, SSH, e-mail or database connections?
---------------------------------------------------------------------

FTP, FTPS, SFTP, SSH, TCP and TLS: only connections that code opens with
the clients of HTTP Guard. Each of them needs a connection profile, and for
SFTP and SSH the project brings its own SSH library; see :ref:`connections`.
FTP or SSH code that opens its connection itself is not covered. Neither are
e-mail and database connections. :ref:`admin-pitfalls-coverage` describes how
to close the gaps. Versions up to 0.1.5 evaluate HTTP and HTTPS requests only.

.. _faq-backend-module:

Is there a backend module or a dashboard?
-----------------------------------------

There is a backend module. :guilabel:`System > HTTP Guard` shows
administrators which requests violated the policy, which extension sent them
and where they went; see :ref:`control-center`. It records nothing until an
administrator switches that on, and it changes neither the policy nor a
request: policies remain PHP configuration. For a single request, use the
decision events in the log; see :ref:`admin-auditing`. There is no widget for
the TYPO3 dashboard. Versions up to 0.2.0 do not contain the module.

.. _faq-guzzle:

Does HTTP Guard work with Guzzle 7 and Guzzle 8?
------------------------------------------------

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

The calling code receives a :php:`Lufox\HttpGuard\PolicyException` with
a stable reason code. For a request, a decision event is written to the log as
well, at most :literal:`logging.denyRateLimitPerMinute` denials per minute and
PHP process. Some calls throw before a request or a connection exists and
write no event, for example :php:`forEndpoint()` with an unknown profile; see
:ref:`operations-events-missing`. The target is checked before a connection is
opened. A forbidden redirect is refused when its response arrives, an
:literal:`allow_redirects` option above :literal:`redirects.max` before the
request is sent. See :ref:`operations-reasons` for the thirteen reason codes.

.. _faq-where-denials:

Where do I see which requests were denied?
------------------------------------------

In TYPO3's log, under the component :literal:`Lufox.HttpGuard`.
Denials have the level :literal:`warning`. See
:ref:`admin-auditing-routing` for a separate log file and
:ref:`operations-events` for the fields. Once recording is switched on, the
:ref:`control-center` also lists them under :guilabel:`Policy violations`,
except for requests that are sent before TYPO3 has booted.

.. _faq-typo3-news:

Why do the dashboard widgets with TYPO3 news show an error?
-----------------------------------------------------------

The widgets :guilabel:`TYPO3 news` and :guilabel:`TYPO3 security advisories`
request an address at typo3.org, which redirects to news.typo3.com. An
ordinary request follows no redirect to another host, so in :literal:`enforce`
mode it ends with :literal:`redirect_forbidden`. TYPO3 14.3 then shows "Feed
error", TYPO3 13.4 "An error occurred while retrieving information for this
widget". Give the widgets the final addresses:

.. code-block:: php
    :caption: Configuration/Services.php of the site package

    <?php

    declare(strict_types=1);

    use Symfony\Component\DependencyInjection\ContainerBuilder;
    use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

    return static function (ContainerConfigurator $configurator, ContainerBuilder $container): void {
        $feeds = [
            'dashboard.widget.t3news' => 'https://news.typo3.com/rss',
            'dashboard.widget.t3securityAdvisories' => 'https://news.typo3.com/security/rss-security',
        ];
        foreach ($feeds as $widget => $url) {
            $container->getDefinition($widget)->setArgument('$options', ['feedUrl' => $url]);
        }
    };

The Core update in the Install Tool, which only installations without Composer
have, fails for the same reason. Download the release from
`get.typo3.org <https://get.typo3.org/>`__ by hand instead.

.. _faq-observe:

Can I test without blocking anything?
-------------------------------------

Yes, with :literal:`'mode' => 'observe'`. The extension then evaluates the
target and the options of every request, logs what it would deny and sends the
request anyway. A redirect that enforce mode would refuse is logged as well,
but not by versions up to 0.1.5; see :ref:`admin-setup-evaluate`. Two HTTP
calls and some operations of the clients for connection profiles fail in
every mode; see :ref:`configuration-mode` and
:ref:`connections-operations-modes`. This mode does not protect
and must be deployed together with the extension, because the default is
:literal:`enforce`; see :ref:`admin-setup`.

.. _faq-switch-off:

How do I switch the protection off?
-----------------------------------

Set :literal:`'mode' => 'disabled'` or deactivate the extension. In
:literal:`disabled` mode requests are neither evaluated nor logged, and
:literal:`http-guard:doctor` returns exit code 2. Prefer correcting the
cause of a denial; see :ref:`admin-incident`.

:literal:`disabled` does not help against every
:literal:`configuration_invalid`: an invalid policy, a foreign class in place of
the request factory or a handler that is not callable stops TYPO3 in every mode,
including the backend and :literal:`extension:deactivate`. Correct the cause, or
remove the extension with
:literal:`composer remove lufox/lf-http-guard`. In a classic
installation, delete the folder :file:`typo3conf/ext/lf_http_guard/` and run
:literal:`php typo3/sysext/core/bin/typo3 cache:flush`: without this command,
web requests keep the cached list of extensions and still stop. If another
active extension requires HTTP Guard, first move the folder of that extension
out of :file:`typo3conf/ext/` as well. TYPO3 does not start while an extension
that another one requires is missing.

A request that an extension sends before TYPO3 has booted stops TYPO3 only in
:literal:`enforce` mode. The other modes let TYPO3 start and send this request
without the guard; see :ref:`developer-troubleshooting-configuration-invalid`.

.. _faq-personal-data:

Does HTTP Guard log URLs or personal data?
------------------------------------------

A decision event contains no path, no query string, no headers, no body
and no credentials. By default it contains no host name either: the host
is written as a keyed hash only when a key is configured, and in clear
text only with :literal:`hostMode` :literal:`plain`. See
:ref:`admin-auditing-retention`.

.. _faq-which-extension:

How can I find out which extension sent a request?
--------------------------------------------------

The :ref:`control-center` shows it once recording is switched on: its list
:guilabel:`Extensions` names the callers.

The decision event does not name the caller. Neither does TYPO3's log in
production: its entry for an uncaught denial names the URL of the page and a
file of HTTP Guard. Let TYPO3 add the call stack to the denials while you
search; :ref:`admin-auditing-caller` shows the setting and a command that
lists the callers. For a command, the option :literal:`-v` prints the call
stack of an uncaught denial. If the denial stops TYPO3 while it boots, only
:literal:`cache:flush -v` prints it. For an overview of all HTTP clients, search
the code; see :ref:`admin-setup-inventory`.

.. _faq-performance:

Does HTTP Guard slow requests down?
-----------------------------------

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
automatically, and a :php:`catch` for :php:`GuzzleException` also catches a
denial. Code that calls internal systems must use a bound client; see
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

Catch :php:`Lufox\HttpGuard\OutboundPolicyExceptionInterface` and
read :php:`reasonCode()`. The exception is also a Guzzle exception and a PSR-18
:php:`ClientExceptionInterface`, so catch it before these two. See
:ref:`developer-howto-denial`.

.. _faq-address-forbidden:

What does "Outbound HTTP policy: address_forbidden" mean?
---------------------------------------------------------

The target resolves to an address that ordinary requests must not reach,
for example a private or loopback address or an address in a network listed in
:literal:`deniedCidrs`. See :ref:`developer-troubleshooting` for this and
other messages.

.. _faq-test-integration:

How do I test my integration?
-----------------------------

With unit tests against the PSR-18 interface, a TYPO3 functional test
with a test policy, and :literal:`http-guard:policy-check` in the
pipeline. See :ref:`developer-testing`.
