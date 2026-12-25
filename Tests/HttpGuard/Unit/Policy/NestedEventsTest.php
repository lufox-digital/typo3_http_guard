<?php

/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * SPDX-FileCopyrightText: 2026 Lufox Digital GmbH
 */

declare(strict_types=1);

namespace Netresearch\HttpGuard\Tests\Unit\Policy;

use Closure;
use Netresearch\HttpGuard\AddressClassifier;
use Netresearch\HttpGuard\DecisionEvent;
use Netresearch\HttpGuard\DecisionReporterInterface;
use Netresearch\HttpGuard\GuardConfig;
use Netresearch\HttpGuard\PolicyEngine;
use Netresearch\HttpGuard\PolicyRegistry;
use Netresearch\HttpGuard\Resolution;
use Netresearch\HttpGuard\ResolverInterface;
use Netresearch\HttpGuard\SystemClock;
use Netresearch\HttpGuard\TargetNormalizer;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** What a decision reporter receives while it handles an event, for example because it sends a request itself. */
final class NestedEventsTest extends TestCase
{
    private PolicyEngine $engine;

    private PolicyRegistry $registry;

    /** @var list<string> */
    private array $received = [];

    private ?Closure $duringReport = null;

    protected function setUp(): void
    {
        $config = GuardConfig::fromArray(['connections' => ['archive' => [
            'target'       => 'tls://files.example:6514',
            'allowedCidrs' => ['8.8.8.8/32'],
            'purpose'      => 'Nested events',
            'owner'        => 'tests',
        ]]]);
        $this->registry = new PolicyRegistry($config, new SystemClock());
        $this->engine   = new PolicyEngine(
            new TargetNormalizer(),
            new AddressClassifier(),
            new class implements ResolverInterface {
                public function resolve(string $canonicalHost): Resolution
                {
                    return new Resolution(['8.8.8.8'], 'static');
                }
            },
            $this->registry,
            new SystemClock(),
            new class (function (DecisionEvent $event): void {
                $this->received[] = '> ' . $event->reasonCode . ($event->nested ? ' (nested)' : '');
                try {
                    if ($this->duringReport instanceof Closure) {
                        ($this->duringReport)($event);
                    }
                } finally {
                    $this->received[] = '< ' . $event->reasonCode;
                }
            }) implements DecisionReporterInterface {
                public function __construct(private readonly Closure $receive) {}

                public function report(DecisionEvent $event): void
                {
                    ($this->receive)($event);
                }
            },
        );
    }

    /** Its own request gives an event at once. The event of an older request follows when the reporter has returned. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOnlyTheEventsOfItsOwnRequestsReachTheReporterInsideItsCall(bool $fails): void
    {
        $older              = $this->engine->newCorrelationId();
        $this->duringReport = function (DecisionEvent $event) use ($older, $fails): void {
            if ($event->reasonCode !== 'address_forbidden') {
                return;
            }
            $this->engine->reportDiagnostic($this->registry->newContext(), 'deny', 'redirect_forbidden', correlationId: $older);
            $this->engine->reportConnectionDiagnostic($this->registry->newConnectionContext('archive'), 'deny', 'endpoint_mismatch', correlationId: $older);
            $own = $this->engine->newCorrelationId();
            $this->engine->reportDiagnostic($this->registry->newContext(), 'deny', 'option_forbidden', correlationId: $own);
            $this->engine->reportConnectionDiagnostic($this->registry->newConnectionContext('archive'), 'deny', 'invalid_target', correlationId: $own);
            $this->engine->reportDiagnostic($this->registry->newContext(), 'deny', 'proxy_unsupported');
            $this->engine->reportConnectionDiagnostic($this->registry->newConnectionContext('archive'), 'deny', 'grant_invalid');
            if ($fails) {
                throw new RuntimeException('A reporter that fails loses only its own event');
            }
        };
        $this->report('address_forbidden');
        $this->duringReport = null;
        $this->report('resolution_unverified');
        self::assertSame(
            [
                '> address_forbidden',
                '> option_forbidden (nested)',
                '< option_forbidden',
                '> invalid_target (nested)',
                '< invalid_target',
                '> proxy_unsupported (nested)',
                '< proxy_unsupported',
                '> grant_invalid (nested)',
                '< grant_invalid',
                '< address_forbidden',
                '> redirect_forbidden',
                '< redirect_forbidden',
                '> endpoint_mismatch',
                '< endpoint_mismatch',
                '> resolution_unverified',
                '< resolution_unverified',
            ],
            $this->received,
        );
    }

    /** An asynchronous request of the reporter is judged later. A process that runs for months must not collect their identifiers. */
    public function testTheLatestThousandRequestsOfTheReporterStayRecognizable(): void
    {
        $started            = [];
        $this->duringReport = function () use (&$started): void {
            for ($i = 0; $i < 1001; ++$i) {
                $started[] = $this->engine->newCorrelationId();
            }
        };
        $this->report('address_forbidden');
        $this->duringReport = null;
        $this->received     = [];
        foreach ([$started[0], $started[1], $started[1000], $this->engine->newCorrelationId()] as $correlationId) {
            $this->engine->reportDiagnostic($this->registry->newContext(), 'deny', 'redirect_forbidden', correlationId: $correlationId);
        }
        self::assertSame(
            ['> redirect_forbidden', '> redirect_forbidden (nested)', '> redirect_forbidden (nested)', '> redirect_forbidden'],
            array_values(array_filter($this->received, static fn (string $line): bool => $line[0] === '>')),
        );
    }

    private function report(string $reason): void
    {
        $this->engine->reportDiagnostic($this->registry->newContext(), 'deny', $reason);
    }
}
