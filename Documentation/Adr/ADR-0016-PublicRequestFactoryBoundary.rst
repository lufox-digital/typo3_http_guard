.. _adr-0016:

===================================================
ADR-0016: Public RequestFactory as the URI boundary
===================================================

:Status: Accepted
:Date: 2026-10-10
:Relation: Supplements ADR-0003; its middleware and transport boundaries remain.

.. _adr-0016-context:

Context
=======

A PSR-7 URI object may already have lost information from the original
string. Middleware cannot recover that information to distinguish forbidden
raw syntax. The registered TYPO3 path therefore needs validation before
Core processes the raw URI. The public
:literal:`TYPO3\CMS\Core\Http\RequestFactory` is the entry point for this
boundary; the internal :literal:`GuzzleClientFactory` is not replaced.

Core 13 and Core 14 differ in :literal:`readonly` inheritance. A version
number alone does not establish a compatible parent class. A conflicting
object mapping or different factory instances would also change the
qualified entry point.

.. _adr-0016-decision:

Decision
========

:file:`ext_localconf.php` registers :literal:`GuardedRequestFactory13` or
:literal:`GuardedRequestFactory14` according to the actual supported Core
shape, when no existing mapping is present. Registration is validated on
every request, including Disabled mode. Conflicts are neither overwritten
nor silently accepted. The Core factory must resolve to the expected
instance. So must the PSR-17 alias
:php:`Psr\Http\Message\RequestFactoryInterface` while it belongs to a factory
of the Core. Another package may take that alias over with a factory of its own:
such a factory only creates request objects and sends nothing.

While TYPO3 loads the :file:`ext_localconf.php` files, the mapping can still be
missing for an extension that TYPO3 loads before HTTP Guard. Observe and
Disabled mode send its request, like every other request before the guard is
registered, and Observe mode reports it; Enforce mode refuses it. A factory that
such an extension creates with an argument is the class of the Core, which sends
in every mode; see :ref:`security-coverage`. Once the guard is registered, its
handlers refuse a request without the mapping in every mode. When nothing leads
the request through these handlers either, Enforce mode refuses it, Observe mode
sends it and reports :literal:`would_deny`, and Disabled mode sends it.

:literal:`RequestFactoryCompatibility` validates the supported version,
inheritance, visibility, return type, parameter names, types and defaults,
and constructor before loading the replacement class. The parent's
:literal:`readonly` shape must match its Core branch. The public request
signature remains intact.

:literal:`RawRequestGuardTrait` validates the raw URI before PSR-7
processing in Enforce mode. Observe reports a denial and continues to
delegate; Disabled skips raw policy validation. In Enforce mode the two
handlers of the guard also have to be in place, first and last in
:literal:`HTTP.handler`. That array is global, and an extension can replace
it after booting. Each handler asks the registry that registered it on every
request, so the factory does not compare instances: a second container of
the same process, as Core uses to activate an extension, sends through the
handlers of the first one. The replacement then delegates to the exact
original Core factory, preserving method, options and context. Middleware
ordering, Core context restrictions and the controlled terminal transport
from :ref:`adr-0003` remain additional boundaries.

.. _adr-0016-callers:

Supplement: code that already uses the factory
==============================================

Added on 2026-12-24. The TYPO3 Core and extensions use the factory in ways that
the first version of this boundary broke. The following decisions keep these
calls working without opening a path around the policy.

* **A refusal is a failed transfer.** :php:`PolicyException` extends Guzzle's
  :php:`TransferException`, which the Core catches where a server can be
  unreachable: a missing error page, a report or a language pack that cannot be
  loaded. It is no :php:`ConnectException`, because retry middleware repeats
  that one, and it holds no copy of the refused request. Converting the
  exception only inside the request factory was rejected: the page error
  handler of the Core creates a client and sends with it, without calling
  :php:`request()`.
* **A factory that code creates with** :php:`GeneralUtility::makeInstance()`
  **is guarded.** The constructor of the replacement accepts the one argument of
  the Core's class and takes the guard from the service of the container. A
  client factory of a class that the container does not use is refused in
  enforce mode, because nothing shows whether its clients contain the handlers
  of the guard. TYPO3 replaces a class only in this method: a factory from
  :php:`new RequestFactory()` or of an own subclass stays the class of the Core,
  which only the registered handlers guard.
* **A second container in the same process uses the registered handlers.** In
  TYPO3 13.4, and in 14.3 before 14.3.8, the command :literal:`language:update`
  boots TYPO3 a second time with a container of its own when the scheduler runs
  it. The guard recognizes the handlers that this process registered for the
  same policy. Handlers of any other origin, a missing or replaced handler and
  a changed policy are still refused.
* **A fragment is not part of the target.** RFC 9110, section 7.1, excludes it,
  and no client sends it. The guard removes everything from the first number
  sign on before it checks a target, and it requests exactly what it checked.
  The parser itself and its corpus are unchanged and still refuse a number
  sign, so an application cannot check one string and request another by
  mistake.

.. _adr-0016-alternatives:

Alternatives considered
=======================

* **PSR-7 middleware alone:** cannot validate raw information already lost.
* **Replace the internal GuzzleClientFactory:** couples the extension to an
  internal Core API and replaces more than the required URI boundary.
* **One replacement class for both Core branches:** ignores incompatible
  :literal:`readonly` inheritance rules.
* **Accept only a version number or any existing mapping:** establishes
  neither the actual ABI nor the active factory identity.

.. _adr-0016-consequences:

Consequences
============

The registered Core factory gains an earlier validation boundary without
a second HTTP stack. Incompatible APIs or conflicting registration produce
a controlled failure. Projects with their own factory replacement need an
explicit integration. Independent clients, also those that code creates while
TYPO3 boots, and direct sockets remain outside this boundary. For an already
constructed PSR-18 request, raw URI validation remains the caller's
responsibility; see :ref:`api-raw-uri` and :ref:`security-coverage`.

.. _adr-0016-verification:

Sources and evidence
====================

The implementation is in :file:`Classes/Http/RequestFactoryCompatibility.php`,
:file:`Classes/Http/RawRequestFactoryRegistration.php`,
:file:`Classes/Http/RawRequestGuardTrait.php` and the two replacement
classes. Wiring is in :file:`Configuration/Services.yaml` and
:file:`ext_localconf.php`.

:file:`Tests/Unit/RequestFactoryCompatibilityTest.php`,
:file:`Tests/Unit/RequestFactoryAbiContractTest.php`,
:file:`Tests/Unit/RawRequestFactoryModeTest.php` and
:file:`Tests/Unit/CoreConfigurationShapeTest.php` maintain compatibility,
mode and configuration controls. The genuine Core bootstrap probe in
:file:`Tests/Functional/production-bootstrap.php` checks factory identity
and raw syntax rejection with separate contact counters. Previously
executed results are recorded under :ref:`verification-report`.
Authoring this ADR inspected the current sources; it did not execute these
tests again or produce a new Native mutation measurement.

.. _adr-0016-reassessment-trigger:

Reconsideration trigger
=======================

Changes to the public Core signature, inheritance, object registration or
PSR alias wiring require renewed ABI and bootstrap qualification. An
expanded coverage promise needs evidence for each additional entry path.
