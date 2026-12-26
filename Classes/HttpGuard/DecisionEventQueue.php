<?php

/*
 * SPDX-License-Identifier: MIT
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard;

use Fiber;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\TaskQueueInterface;
use SensitiveParameterValue;
use Throwable;
use WeakMap;

/**
 * Hands the decision events to the reporter, one after the other, and tells its own requests from the others.
 *
 * The reporter may send requests while it handles an event, for example with a log writer that sends its records to a
 * central log system. If each decision about such a request were logged as well, the records would never end. Waiting
 * for this request also drives the requests of the application, whose refusals must not be missing in the log.
 *
 * @internal
 */
final class DecisionEventQueue
{
    /**
     * The number of random bytes in its identifier says whose request it is. The origin then stays with the request
     * through every handler and callback, however many requests are open and however long they take.
     */
    private const OF_THE_APPLICATION = 12;
    private const OF_THE_REPORTER    = 13;
    private const OF_EITHER          = 14;

    private bool $reporting = false;

    /** Until the reporter has sent a request, all requests outside its call are those of the application. */
    private bool $reporterSends = false;

    /** @var list<DecisionEvent> events that wait until the reporter has returned */
    private array $waiting = [];

    /** @var WeakMap<object, self::OF_*> the responses and failures that requests ended with, and whose requests these were */
    private WeakMap $outcomes;

    public function __construct(private readonly DecisionReporterInterface $reporter)
    {
        $this->outcomes = new WeakMap();
    }

    /** An identifier for the events of one request or operation, taken when it starts. */
    public function newCorrelationId(): string
    {
        $origin              = $this->origin();
        $this->reporterSends = $this->reporterSends || $origin !== self::OF_THE_APPLICATION;

        return bin2hex(random_bytes($origin));
    }

    /**
     * Notes the response or the failure that a request ended with. Whatever receives it may send the next request, such
     * as the redirect middleware of Guzzle, a pool or a log writer that has a second log server.
     */
    public function ended(mixed $outcome, ?string $correlationId): void
    {
        if (is_object($outcome) && $correlationId !== null) {
            $this->outcomes[$outcome] = $this->originOf($correlationId);
        }
    }

    /**
     * Whether the reporter only counts the event. A permission of unclear origin belongs to these events, because
     * logging it could go on for ever. A refusal of unclear origin is logged; the limit per minute ends such a chain.
     */
    public function isNested(string $correlationId, string $decision): bool
    {
        $origin = $this->originOf($correlationId);

        return $origin === self::OF_THE_REPORTER || $origin === self::OF_EITHER && $decision === 'allow';
    }

    /** Whether the guard cannot tell if the application or the reporter has sent the request. */
    public static function isUnclear(string $correlationId): bool
    {
        return strlen($correlationId) === 2 * self::OF_EITHER;
    }

    /**
     * An event of the reporter's own request reaches it at once. All others follow when it has returned, so that no log
     * writer runs a second time inside itself.
     */
    public function report(DecisionEvent $event): void
    {
        if ($this->reporting && $event->nested) {
            $this->pass($event);

            return;
        }
        $this->waiting[] = $event;
        if ($this->reporting) {
            return;
        }
        $this->reporting = true;
        try {
            while (($next = array_shift($this->waiting)) instanceof DecisionEvent) {
                $this->pass($next);
            }
        } finally {
            // PHP ends a fiber that nobody resumes, for example one in which a log writer waits, without an exception.
            $this->reporting = false;
        }
    }

    private function pass(DecisionEvent $event): void
    {
        try {
            $this->reporter->report($event);
        } catch (Throwable) {
            // The report only records the decision. A failing reporter must not change it, nor what the
            // caller of the decision receives: an allowed request proceeds and a refusal keeps its reason.
        }
    }

    /**
     * A request that a promise callback sends follows from the outcome which the callback received. Without one the
     * callbacks of all clients look the same, because whoever waits for a promise runs them all.
     *
     * @return self::OF_*
     */
    private function origin(): int
    {
        if (!$this->reporting && !$this->reporterSends) {
            return self::OF_THE_APPLICATION;
        }
        $origin = self::OF_THE_REPORTER;
        foreach (debug_backtrace(0) as $frame) {
            foreach ($frame['args'] ?? [] as $argument) {
                $known = $this->originOfOutcome($argument);
                if ($known !== null) {
                    return $known;
                }
            }
            $class = $frame['class'] ?? '';
            if ($class === self::class && $frame['function'] === 'pass') {
                return $origin;
            }
            $othersRun = match ($frame['function']) {
                'wait'  => is_a($class, PromiseInterface::class, true),
                'run'   => is_a($class, TaskQueueInterface::class, true),
                default => $class === Fiber::class,
            };
            $origin = $othersRun ? self::OF_EITHER : $origin;
        }

        // The reporter can also rest in a fiber while the application sends requests in others.
        return $this->reporting ? self::OF_EITHER : self::OF_THE_APPLICATION;
    }

    /** @return self::OF_*|null */
    private function originOfOutcome(mixed $value): ?int
    {
        // Guzzle 8 marks its parameters, so that a stack trace holds no request and no response.
        $value = $value instanceof SensitiveParameterValue ? $value->getValue() : $value;
        // For a status of 400 and above Guzzle replaces the response by an exception that holds it.
        $response = $value instanceof GuzzleException && method_exists($value, 'getResponse') ? $value->getResponse() : null;
        foreach ([$value, $response] as $outcome) {
            if (is_object($outcome) && isset($this->outcomes[$outcome])) {
                return $this->outcomes[$outcome];
            }
        }

        return null;
    }

    /** @return self::OF_* */
    private function originOf(string $correlationId): int
    {
        $bytes = intdiv(strlen($correlationId), 2);

        return in_array($bytes, [self::OF_THE_REPORTER, self::OF_EITHER], true) ? $bytes : self::OF_THE_APPLICATION;
    }
}
