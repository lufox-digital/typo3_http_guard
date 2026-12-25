.. _api-nested-requests:

==========================================
Nested requests and waits inside callbacks
==========================================

This page concerns code that runs while a guarded request is being prepared or
sent: a custom resolver, decision reporter or log writer, a promise callback,
or a transfer callback such as :literal:`on_headers` or :literal:`progress`.
Code that sends one request after the other does not need it.

.. _api-nested-requests-send:

Sending another request
=======================

A callback, resolver, decision reporter or log writer may send another
guarded request through the same client. That nested request runs as its
own attempt. The transfer that triggered it is neither prepared nor sent
a second time, and it continues once the nested request has finished.
The nested request uses the same resolver, decision reporter and log writer.

The guard does not call the log writer for the decisions on requests that the
log writer itself sends, whether it waits for them or not; it only counts them.
When the policy refuses the log system, this refusal therefore appears in no
entry of that writer. Check the address of the log system with
:literal:`http-guard:policy-check` first. The guard recognizes these requests
because they start while the log writer runs. A request that a promise callback
of the application starts while the log writer waits for its own is therefore
only counted as well. A redirect that a request follows after the log writer has
returned is a new request, so the log system should answer without one.

A decision reporter of your own that sends a request for every event has to skip
the events whose property :php:`nested` is :php:`true`. A resolver of your own
that sends a request for every call has to skip the calls that its own request
causes. Otherwise the requests nest without end. The events of other requests
that are judged in the meantime reach the reporter after it has returned.

A promise callback may also wait for another pending transfer of the same
client, unless that transfer is being prepared or inside one of its callbacks
at that moment; see :ref:`api-nested-requests-wait`.

Versions up to 0.1.5 can send the waiting transfer twice; see
:ref:`security-versions`.

.. _api-nested-requests-wait:

Waiting for a transfer
======================

A transfer cannot progress while it is being prepared, which includes its
resolver, decision reporter and log writer, or while one of its
:literal:`on_headers`, :literal:`on_trailers`, :literal:`progress` or
:literal:`on_stats` callbacks runs. A synchronous wait for that transfer
during such a frame can never be satisfied, whether it comes from the frame
itself or from code that runs inside it. A promise callback of another
transfer, for example, runs inside it when the decision reporter or log
writer of the awaited transfer sends a nested request; whether it does
depends on timing. The guard fails the wait with a :php:`LogicException`,
rejects the transfer and stops it like a cancellation instead of blocking
the PHP process. A transfer that fails this way while it is being prepared
is never sent. Versions up to 0.1.5 have no such check; see
:ref:`security-versions`.

Three cases are outside this check:

*   A second :php:`wait()` on a promise that is already being awaited: the
    promise library rejects that promise with a :php:`RejectionException`,
    which every wait for it then throws, the first one included. This does
    not stop the transfer: if the code that waited catches the exception and
    carries on, the request is still sent and its response is discarded. A
    caller that repeats the request after this failure may therefore send it
    twice. The guard itself always catches the exceptions of a decision
    reporter.
*   A wait from a method of a caller-supplied body or sink stream that the
    native handler calls while it runs, to stream the request body or to
    write the response: it is not detected and does not return. A request
    body that is read while the transfer is prepared, as Guzzle does with a
    body of known size below 1,000,000 bytes, is covered by the check.
*   With Guzzle 8, a wait from a caller-supplied PSR-17
    :literal:`response_factory` or from the response it creates: the native
    handler calls them as well while it runs; the wait is not detected and
    does not return.

.. _api-nested-requests-promises:

Failures in the promise queue
=============================

Versions of :literal:`guzzlehttp/promises` before 2.6.2 and 3.1.2, which
Composer still allows, let the failure of a promise callback that cancels
or waits for its own promise escape from the promise queue; the library
fixed this in those versions. Such a failure ends the transfer that the
guard is driving or awaiting at that moment, which need not be the one
whose callback failed. The guard rejects that transfer and stops it, and a
synchronous wait for it throws the library's :php:`LogicException`.
