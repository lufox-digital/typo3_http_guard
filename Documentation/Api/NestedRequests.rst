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

The guard only counts the decisions on requests that a log writer sends while it
writes a decision event of the guard, and on the requests that follow from their
answers, such as a redirect. Otherwise each event would cause the next one. Once
a minute it logs a refusal of such a request, so that the log shows when the
policy refuses the log system.

A request with which a log writer sends an entry of other code is an ordinary
one. The log holds each refusal of it, up to
:literal:`logging.denyRateLimitPerMinute`. When a refused log system uses up
this limit, further refusals of that minute are missing in the log. Check the
address of the log system with :literal:`http-guard:policy-check` first.

While the log writer waits for its request, promise callbacks of the application
can send further requests. Their refusals are logged. The guard recognizes whose
request a callback sends when the callback gets the response or the failure
itself. It cannot tell when the callback gets a value made from them, such as a
token or the list of :php:`Utils::settle()`. Then it only counts a permission,
and it logs a refusal once a minute for each server and reason.

A log writer that collects its records and sends them later, for example at the
end of the process, sends requests like any other code: the guard logs the
decisions on them. The same holds for a request that such a callback sends after
the writer has returned. Such a writer should send once and not until nothing is
left, because with :literal:`logging.allowedSampleRate` set to 1 each request
causes the next record.

A log writer that sends the log entries to a server in the internal network
needs the client that is bound to an endpoint profile; see :ref:`api-endpoint`.
This client exists only after TYPO3 has booted, in every mode: ask for it when
an entry is written, not in the constructor of the writer. An entry can also
come earlier, for example for a PHP warning in an :file:`ext_localconf.php`;
:php:`forEndpoint()` then throws. TYPO3 passes every exception of a writer on to
the code that writes the log entry, and while TYPO3 boots, an uncaught one stops
it. Therefore catch the exceptions of both calls:

.. literalinclude:: _LogServerWriter.php
    :language: php
    :caption: Classes/Log/LogServerWriter.php in a sitepackage

Such a writer suits few entries. Each entry waits for the answer of the log
server, several entries of one page add up, and the PHP processes that wait are
missing for all other visitors. For more entries, write a file and let a log
shipper send it.

The client takes its time limits only from the HTTP settings of TYPO3, and the
default of :literal:`HTTP.timeout` is no limit. A log server that accepts the
connection but does not answer can then stop the whole website. Set
:literal:`HTTP.timeout` and :literal:`HTTP.connect_timeout` to one or two
seconds. These values apply to every HTTP client of TYPO3 that sets none of its
own.

Configure a file writer of TYPO3 beside it: it keeps the entries that the guard
writes but that do not reach the log server. It does not name the cause when the
profile is missing or, in :literal:`enforce` mode, has expired:
:php:`forEndpoint()` refuses it before there is a request, so there is no
decision to log. When the log server gets nothing, check the profile:

.. code-block:: bash
    :caption: In a classic installation, replace the path of the command

    vendor/bin/typo3 http-guard:policy-check \
        https://logs.internal.example/entries --endpoint log-server

:literal:`grant_invalid` means that the profile is missing or has expired. The
command checks a GET request, so it answers :literal:`endpoint_mismatch` for a
profile that permits only :literal:`POST`. This confirms that the profile
exists and has not expired. A wrong scheme, host or port in the profile gives
the same answer, and the command resolves no address then. Compare the three and
:literal:`allowedCidrs` with the log server, and test the writer with a real log
entry.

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
